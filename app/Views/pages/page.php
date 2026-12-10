<article class="content-page">
    <h1><?= htmlspecialchars($page['meta']['title'], ENT_QUOTES, 'UTF-8') ?></h1>
<?php // Markdown output is already escaped and sanitized by Markdown::toHtml(). ?>
    <?= $page['html'] ?>
</article>
