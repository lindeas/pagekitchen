<section class="content-page">
  <h1>Resources</h1>
  <?php if (!$resources): ?>
    <p>No resources are published yet.</p>
  <?php else: ?>
    <ul class="resource-list">
      <?php foreach ($resources as $resource): ?>
        <li><a href="<?= htmlspecialchars($base_path ?? '', ENT_QUOTES, 'UTF-8') ?>/resources/<?= htmlspecialchars($resource['meta']['slug'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($resource['meta']['title'], ENT_QUOTES, 'UTF-8') ?></a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
