<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Email\Services;

/**
 * Transactional email template rendering.
 *
 * Templates are plain files: `<name>.txt` is required and `<name>.html` is
 * optional. Resolution checks the sender-supplied directory first so a
 * consuming plugin owns its own templates, then falls back to this plugin's
 * neutral transactional inventory. Substitution uses `{{variable}}`
 * placeholders and `{{#key}}...{{/key}}` conditionals, the proven shape
 * from the reference implementation.
 *
 * Escaping differs by format on purpose, because the danger differs: text
 * templates substitute raw since there is no markup to break, while HTML
 * templates escape every `{{variable}}` — user-controlled names and
 * subjects flow through these templates, and a raw injection into the HTML
 * part is script in every webmail client. The rare trusted-HTML variable
 * opts out explicitly with triple braces `{{{variable}}}`.
 */
final class Templates
{
    /**
     * Render one template. Returns ['text' => string, 'html' => ?string].
     * The HTML part is null when no `.html` template exists; the mailer
     * then sends a plain-text message rather than pretending rich content.
     *
     * @param array $dirs Template directories in priority order.
     */
    public function render(string $template, array $variables, array $dirs): array
    {
        $template = trim($template);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $template)) {
            throw new EmailException('Email template name is not a plain file stem');
        }
        // The pair resolves as a unit from the first directory holding the
        // text template: mixing one sender's text with another directory's
        // HTML would render a message whose two parts tell different stories.
        $text = null;
        $html = null;
        foreach ($dirs as $dir) {
            $base = rtrim((string)$dir, '/');
            if (!is_file($base . '/' . $template . '.txt')) {
                continue;
            }
            $rawText = (string)file_get_contents($base . '/' . $template . '.txt');
            $this->assertVariablesProvided($template, $rawText, $variables);
            $text = $this->interpolate($rawText, $variables, false);
            // Collapsed conditionals leave their surrounding blank lines
            // behind, and three or more in a row is never intentional
            // typography in plain-text mail — two separate paragraphs, the
            // rest is artifact.
            $text = preg_replace('/\n{3,}/', "\n\n", trim($text)) . "\n";
            if (is_file($base . '/' . $template . '.html')) {
                $rawHtml = (string)file_get_contents($base . '/' . $template . '.html');
                $this->assertVariablesProvided($template, $rawHtml, $variables);
                $html = $this->interpolate($rawHtml, $variables, true);
            }
            break;
        }
        if ($text === null) {
            throw new EmailException("Email template '{$template}' not found in any configured template directory");
        }

        // The static analysis cannot see conditional blocks that render:
        // when the guard variable is present the block appears, and a
        // variable used only inside it may still be missing. Catch that
        // residue here — but only for names the template actually uses and
        // the caller did not provide. Brace text arriving inside user
        // content can only collide with a name the caller forgot, in which
        // case the mail is broken either way and failing is correct.
        preg_match_all('/\{\{\{?\s*([a-zA-Z0-9_-]+)\s*\}\}?\}/', $rawText . (string)($rawHtml ?? ''), $authorNames);
        foreach (array_unique($authorNames[1]) as $name) {
            if (self::isSubstitutable($variables[$name] ?? null)) {
                continue;
            }
            $escaped = preg_quote($name, '/');
            if (preg_match('/\{\{\{?\s*' . $escaped . '\s*\}\}?\}/', $text . (string)$html)) {
                throw new EmailException("Template '{$template}' requires variable '{$name}' which the caller did not provide");
            }
        }
        return ['text' => $text, 'html' => $html];
    }

    /**
     * Fail loudly when the caller forgot a variable the template needs. The
     * check reads the raw template, never the output: scanning rendered
     * output cannot tell a forgotten variable apart from user content that
     * legitimately contains brace text, and the false positive would reject
     * genuine mail. Placeholders guarded by a same-named conditional are the
     * optional-by-design mechanism, so absence there is correct, never a bug.
     */
    private function assertVariablesProvided(string $template, string $rawTemplate, array $variables): void
    {
        // Conditional spans come first: a placeholder whose every occurrence
        // lives inside a block collapses with it, so absence is correct
        // there. The guard names themselves are optional by design.
        $spans = [];
        preg_match_all('/\{\{#([a-zA-Z0-9_-]+)\}\}.*?\{\{\/(\1)\}\}/s', $rawTemplate, $blocks, PREG_OFFSET_CAPTURE);
        $guarded = [];
        foreach ($blocks[0] as $index => $whole) {
            $spans[] = [$whole[1], $whole[1] + strlen($whole[0])];
            $guarded[$blocks[1][$index][0]] = true;
        }

        preg_match_all('/\{\{\{?\s*([a-zA-Z0-9_-]+)\s*\}\}?\}/', $rawTemplate, $plain, PREG_OFFSET_CAPTURE);
        $required = [];
        foreach ($plain[0] as $index => $whole) {
            $name = $plain[1][$index][0];
            // Conditional markers themselves are not placeholders.
            if (str_contains($whole[0], '#') || str_contains($whole[0], '/')) {
                continue;
            }
            if (isset($guarded[$name])) {
                continue;
            }
            $position = $whole[1];
            $insideBlock = false;
            foreach ($spans as [$start, $end]) {
                if ($position >= $start && $position < $end) {
                    $insideBlock = true;
                    break;
                }
            }
            if (!$insideBlock) {
                $required[$name] = true;
            }
        }
        foreach (array_keys($required) as $name) {
            if (!self::isSubstitutable($variables[$name] ?? null)) {
                throw new EmailException("Template '{$template}' requires variable '{$name}' which the caller did not provide");
            }
        }
    }

    /**
     * A variable counts as provided only when substitution will actually use
     * it: arrays and objectless resources pass an array_key_exists check but
     * are silently skipped during substitution, which is the same broken
     * mail as a missing key wearing a disguise.
     */
    private static function isSubstitutable($value): bool
    {
        return is_scalar($value) || (is_object($value) && method_exists($value, '__toString'));
    }

    /**
     * Interpolate conditionals first, then variables. A conditional renders
     * its inner content only when the variable is present and not empty —
     * the one construct every transactional template needs for optional
     * blocks, and deliberately nothing more powerful.
     */
    private function interpolate(string $content, array $variables, bool $escapeHtml): string
    {
        $content = preg_replace_callback(
            '/\{\{#([a-zA-Z0-9_-]+)\}\}(.*?)\{\{\/\1\}\}/s',
            static function (array $matches) use ($variables): string {
                return !empty($variables[$matches[1]]) ? $matches[2] : '';
            },
            $content
        );

        // Triple braces first so the raw opt-out is settled before the
        // escaping pass can mangle the markers. The token prefix is random
        // per render: a fixed format is predictable, and user input spelling
        // it with literal null bytes would collide with the restore pass and
        // pull trusted raw markup into positions meant for escaped content.
        $rawTokens = [];
        $tokenPrefix = "\x00" . bin2hex(random_bytes(8)) . '-';
        $content = preg_replace_callback(
            '/\{\{\{\s*([a-zA-Z0-9_-]+)\s*\}\}\}/',
            static function (array $matches) use ($variables, &$rawTokens, $tokenPrefix): string {
                $token = $tokenPrefix . count($rawTokens) . "\x00";
                $rawTokens[$token] = (string)($variables[$matches[1]] ?? '');
                return $token;
            },
            $content
        );

        // One single-pass replacement map: sequential str_replace would
        // re-scan earlier replacements, so a user-controlled value containing
        // the literal text of another placeholder would inject that variable
        // a second time. strtr never re-scans what it replaced.
        $map = [];
        foreach ($variables as $key => $value) {
            if (!is_scalar($value) && !(is_object($value) && method_exists($value, '__toString'))) {
                continue;
            }
            $replacement = (string)$value;
            if ($escapeHtml) {
                $replacement = htmlspecialchars($replacement, ENT_QUOTES, 'UTF-8');
            }
            $map['{{' . $key . '}}'] = $replacement;
        }
        $content = strtr($content, $map);

        return strtr($content, $rawTokens);
    }

    /**
     * Wrap a rendered HTML body in the neutral transactional layout: site
     * name header, content card, automated-message footer. Inline styles
     * only — email clients strip everything else.
     */
    public function layout(string $bodyHtml, string $siteName): string
    {
        $siteName = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
        $year = gmdate('Y');
        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f7;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#222222">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 0"><tr><td align="center">'
            . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.08)">'
            . '<tr><td style="background:#33546d;padding:20px 28px"><span style="font-size:18px;font-weight:bold;color:#ffffff">' . $siteName . '</span></td></tr>'
            . '<tr><td style="padding:28px">' . $bodyHtml . '</td></tr>'
            . '<tr><td style="padding:20px 28px;background:#f8fafc;border-top:1px solid #eef1f4;text-align:center;font-size:12px;color:#94a3b8">'
            . '<p style="margin:0">This is an automated message from <strong>' . $siteName . '</strong>.</p>'
            . '<p style="margin:0">&copy; ' . $year . ' ' . $siteName . '</p>'
            . '</td></tr></table></td></tr></table></body></html>';
    }
}
