<section class="content-page">
<?php // Links go through `$url_for` so query-mode and path-mode deployments share this template. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Resources</h1>
<?php if (!$resources): ?>
    <p>No resources are published yet.</p>
<?php else: ?>
    <ul class="resource-list">
<?php foreach ($resources as $resource): ?>
        <li>
            <a href="<?= htmlspecialchars($url_for('resources/' . $resource['meta']['slug']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($resource['meta']['title'], ENT_QUOTES, 'UTF-8') ?></a>
<?php if (trim((string)($resource['meta']['description'] ?? '')) !== ''): ?>
            <p><?= htmlspecialchars($resource['meta']['description'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
</section>
