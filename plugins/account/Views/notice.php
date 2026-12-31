<section class="content-page account-page">
    <?= $breadcrumbs ?? '' ?>
    <h1><?= htmlspecialchars($title ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($message ?? '', ENT_QUOTES, 'UTF-8') ?></p>
<?php foreach ((array)($links ?? []) as $link): ?>
    <p><a href="<?= htmlspecialchars((string)($link['url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($link['label'] ?? ''), ENT_QUOTES, 'UTF-8') ?></a></p>
<?php endforeach; ?>
</section>
