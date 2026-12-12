<article class="content-page">
<?php // Breadcrumb HTML comes from an enabled extension and is already escaped there. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1><?= htmlspecialchars($page['meta']['title'], ENT_QUOTES, 'UTF-8') ?></h1>
<?php // Markdown output is already escaped and sanitized by Markdown::toHtml(). ?>
    <?= $page['html'] ?>
</article>
