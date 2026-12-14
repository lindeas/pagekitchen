<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * Content scoring for form submissions.
 *
 * The protocol layers (throttle, nonces, fill time) stop bots that play the
 * protocol badly. This layer looks at what a submission actually says, for
 * the bots that play it well. The heuristics are deliberately few and
 * conservative: bulk form spam is link-drop advertising, so links are the
 * strongest signal, backed by a configurable keyword list. Scores and reason
 * codes are returned together so every discard can be explained in the
 * quarantine log and the thresholds can be tuned against real data.
 *
 * Language, length, and formatting heuristics are intentionally absent:
 * legitimate submissions vary too much for them to be safe defaults.
 */

final class Scorer
{
    // The first link in the long-text content field is free — humans share
    // links. Additional links are the classic bulk-spam shape and cost
    // accordingly.
    public const EXTRA_LINK_COST = 3;
    // Nobody genuine puts a URL in a short field such as a name or subject.
    public const FIELD_LINK_COST = 3;
    public const KEYWORD_COST = 2;

    /**
     * @param array $keywords Case-insensitive substring list from configuration.
     * @param string $contentField The field holding the long free-text content;
     *   links anywhere else are always suspect.
     */
    public function __construct(private array $keywords = [], private string $contentField = 'message') {}

    /**
     * Score one validated submission.
     *
     * Returns the total score and the reason codes behind it, so callers can
     * log exactly why a submission was discarded instead of just that it was.
     */
    public function score(array $values): array
    {
        $score = 0;
        $reasons = [];
        $haystack = [];

        foreach ($values as $field => $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }
            $haystack[] = $value;
            $links = $this->linkCount($value);
            if ($field === $this->contentField) {
                if ($links > 1) {
                    $score += ($links - 1) * self::EXTRA_LINK_COST;
                    $reasons[] = 'content_links:' . $links;
                }
            } elseif ($links > 0) {
                $score += $links * self::FIELD_LINK_COST;
                $reasons[] = 'field_links:' . $links;
            }
        }

        $haystack = implode("\n", $haystack);
        foreach ($this->keywords as $keyword) {
            $keyword = trim((string)$keyword);
            if ($keyword === '') {
                continue;
            }
            $found = function_exists('mb_stripos')
                ? mb_stripos($haystack, $keyword) !== false
                : stripos($haystack, $keyword) !== false;
            if ($found) {
                $score += self::KEYWORD_COST;
                $reasons[] = 'keyword:' . $keyword;
            }
        }

        return ['score' => $score, 'reasons' => $reasons];
    }

    /** Count explicit URLs; bare domains without a scheme stay free. */
    private function linkCount(string $text): int
    {
        return preg_match_all('~(?:https?://|www\.)\S+~i', $text);
    }
}
