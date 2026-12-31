<?php
declare(strict_types=1);

/**
 * Markdown renderer tests.
 *
 * Covers the supported formatting subset and the safety boundary: source text
 * is escaped first, raw HTML never passes through, and unsafe link or image
 * schemes degrade to visible text instead of active HTML.
 *
 * Run: php tests/MarkdownTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use PageKitchen\Core\Markdown;

$passed = 0;
$failed = 0;

function ok(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS  {$name}\n";
    } else {
        $failed++;
        echo "FAIL  {$name}\n";
    }
}

$html = Markdown::toHtml("# Hello World\n\nA **bold** paragraph with `code`.\n\n- one\n- two\n");
ok(str_contains($html, '<h1 id="hello-world">Hello World</h1>'), 'heading renders with stable anchor id');
ok(str_contains($html, '<strong>bold</strong>'), 'bold inline markup renders');
ok(str_contains($html, '<code>code</code>'), 'inline code renders');
ok(str_contains($html, '<ul><li>one</li><li>two</li></ul>'), 'simple unordered list renders');

$unsafe = Markdown::toHtml("[click](javascript:alert(1))\n\n<script>alert(1)</script>\n\n![x](data:text/html;base64,AAAA)");
ok(!str_contains($unsafe, 'javascript:alert'), 'javascript link is not emitted as HTML');
ok(!str_contains($unsafe, '<script>'), 'raw script tag never reaches output');
ok(str_contains($unsafe, '&lt;script&gt;'), 'raw HTML remains visible as escaped text');
ok(!str_contains($unsafe, '<img src="data:'), 'data URL image is not emitted');

$safe = Markdown::toHtml("[site](https://example.com)\n\n[local](/about)\n\n[query](?page=docs/installation)\n\n[index](index.php?page=docs)\n\n[mail](mailto:test@example.com)");
ok(str_contains($safe, 'href="https://example.com"'), 'https link is allowed');
ok(str_contains($safe, 'href="/about"'), 'local path link is allowed');
ok(str_contains($safe, 'href="?page=docs/installation"'), 'query-mode internal link is allowed');
ok(str_contains($safe, 'href="index.php?page=docs"'), 'index query-route link is allowed');
ok(str_contains($safe, 'href="mailto:test@example.com"'), 'mailto link is allowed');

$resolver = fn(string $url): string => '/base' . $url;
$resolved = Markdown::toHtml("[page](/docs/installation)\n\n![img](/assets/x.png)", $resolver);
ok(str_contains($resolved, 'href="/base/docs/installation"'), 'site-relative link resolves through link resolver');
ok(str_contains($resolved, 'src="/base/assets/x.png"'), 'site-relative image resolves through link resolver');

$untouched = Markdown::toHtml("[ext](//cdn.example.com/x.js)\n\n[q](?page=a)\n\n[f](#frag)", $resolver);
ok(str_contains($untouched, 'href="//cdn.example.com/x.js"'), 'protocol-relative URL bypasses resolver');
ok(str_contains($untouched, 'href="?page=a"'), 'query link is unchanged');
ok(str_contains($untouched, 'href="#frag"'), 'fragment link is unchanged');

$relative = Markdown::toHtml("[rel](docs/content)\n\n[dot](./about)\n\n[idx](index.php?page=b)", $resolver);
ok(str_contains($relative, 'href="/basedocs/content"'), 'bare relative path reaches the resolver');
ok(str_contains($relative, 'href="/base./about"'), 'dot-relative path reaches the resolver');
ok(str_contains($relative, 'href="/baseindex.php?page=b"'), 'index.php link reaches the resolver');

$ordered = Markdown::toHtml("1. first\n2. second\n\n- a\n- b");
ok(str_contains($ordered, '<ol><li>first</li><li>second</li></ol>'), 'ordered list renders as ol');
ok(str_contains($ordered, '<ul><li>a</li><li>b</li></ul>'), 'unordered list still renders as ul');

$switched = Markdown::toHtml("- one\n1. two");
ok(strpos($switched, '</ul>') < strpos($switched, '<ol>'), 'switching list types closes the first list');

$table = Markdown::toHtml("| Service | Price |\n|---|---:|\n| Installation | €350 |\n| Audit | €500 |\n\nafter");
ok(str_contains($table, '<table>'), 'table block renders as table element');
ok(str_contains($table, '<th>Service</th>'), 'table header row renders as th');
ok(str_contains($table, '<td>Installation</td>'), 'table body cell renders as td');
ok(str_contains($table, 'text-align:right'), 'right-aligned delimiter produces right alignment');
ok(str_contains($table, '</table>'), 'table closes before following content');
ok(!str_contains($table, '|---|'), 'delimiter row is not rendered as content');

$tableInline = Markdown::toHtml("| Name |\n|---|\n| **bold** [link](/x) |");
ok(str_contains($tableInline, '<strong>bold</strong>'), 'inline markup renders inside table cells');
ok(str_contains($tableInline, '<a href="'), 'links render inside table cells');

$notTable = Markdown::toHtml("a | b\nno delimiter row");
ok(!str_contains($notTable, '<table>'), 'pipe text without delimiter row stays a paragraph');

$classes = Markdown::toHtml("[Talk to us](/contact/){.button}\n\n[plain](/x)");
ok(str_contains($classes, '<a href="/contact/" class="button">Talk to us</a>'), 'link class suffix renders class attribute');
ok(str_contains($classes, '<a href="/x">plain</a>'), 'link without suffix has no class attribute');
$multi = Markdown::toHtml("[x](/y){.button .arrow}");
ok(str_contains($multi, 'class="button arrow"'), 'multiple suffix classes render space-separated');

$div = Markdown::toHtml("::: note\nhello **there**\n:::");
ok(str_contains($div, '<div class="note">'), 'fenced div opens with class');
ok(str_contains($div, '<p>hello <strong>there</strong></p>'), 'markdown renders inside fenced div');
ok(str_contains($div, '</div>'), 'fenced div closes');

$nested = Markdown::toHtml("::: outer\n::: inner\nx\n:::\n:::");
ok(substr_count($nested, '<div class=') === 2, 'nested fenced divs both render');
ok(strpos($nested, 'class="outer"') < strpos($nested, 'class="inner"'), 'outer div wraps inner div');

$multi2 = Markdown::toHtml("::: cards grid\nx\n:::");
ok(str_contains($multi2, '<div class="cards grid">'), 'multiple div classes render space-separated');

$unclosed = Markdown::toHtml("::: open\ncontent here");
ok(str_contains($unclosed, '</div>'), 'unclosed div auto-closes at end of input');

$inCode = Markdown::toHtml("```\n::: notadiv\n```");
ok(!str_contains($inCode, '<div'), 'fence syntax inside code block stays literal');

$code = Markdown::toHtml("```\n<strong>literal</strong>\n```\n");
ok(str_contains($code, '&lt;strong&gt;literal&lt;/strong&gt;'), 'code block contents stay escaped');

$brVariants = Markdown::toHtml("a<br>b<br/>c<BR />d");
ok(substr_count($brVariants, '<br>') === 3, 'br, br/, and uppercase br tag variants all render as line breaks');

$brAttr = Markdown::toHtml("a<br class=\"x\">b");
ok(!str_contains($brAttr, '<br>'), 'br tag carrying attributes is not honored');
ok(str_contains($brAttr, '&lt;br'), 'br tag carrying attributes stays visible escaped text');

$brCode = Markdown::toHtml("use `<br />` for a break");
ok(str_contains($brCode, '<code>&lt;br /&gt;</code>'), 'br inside inline code stays literal text');
ok(substr_count($brCode, '<br>') === 0, 'br inside inline code does not become a break');

$hardSpace = Markdown::toHtml("line one  \nline two");
ok(str_contains($hardSpace, 'line one<br>'), 'two trailing spaces render a hard break');

$hardSlash = Markdown::toHtml("line one\\\nline two");
ok(str_contains($hardSlash, 'line one<br>'), 'trailing backslash renders a hard break');
ok(!str_contains($hardSlash, 'one\\'), 'the backslash hard-break marker itself is not rendered');

$soft = Markdown::toHtml("line one\nline two");
ok(!str_contains($soft, '<br>'), 'a plain newline stays a soft wrap without a break');

$codeLiteral = Markdown::toHtml("`[link](/x)`");
ok(str_contains($codeLiteral, '<code>[link](/x)</code>'), 'link markup inside inline code stays literal text');

// The \x1a code-span delimiter byte is stripped from source: spelling it
// literally must not collide with the restore pass and duplicate span content.
$out = Markdown::toHtml("before `secret` after \x1a0\x1a end");
ok(substr_count($out, 'secret') === 1, 'literal delimiter bytes cannot duplicate code-span content');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
