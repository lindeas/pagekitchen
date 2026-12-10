<section class="content-page">
  <?php // Links go through `$url_for` so query-mode and path-mode deployments share this template. ?>
  <h1>Resources</h1>
  <?php if (!$resources): ?>
    <p>No resources are published yet.</p>
  <?php else: ?>
    <ul class="resource-list">
      <?php foreach ($resources as $resource): ?>
        <li><a href="<?= htmlspecialchars($url_for('resources/' . $resource['meta']['slug']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($resource['meta']['title'], ENT_QUOTES, 'UTF-8') ?></a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
