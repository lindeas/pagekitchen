<?php
$site = $site ?? ['name' => 'PageKitchen', 'slogan' => '', 'language' => 'en'];
$meta = $meta ?? [];
$description = $meta['description'] ?? ($site['slogan'] ?? '');
$robots = $meta['robots'] ?? 'index,follow';
$basePath = rtrim((string)($base_path ?? ''), '/');
$homeUrl = $basePath === '' ? '/' : $basePath;
$basePathEscaped = htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="<?= htmlspecialchars($site['language'] ?? 'en', ENT_QUOTES, 'UTF-8') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(($title ?? 'Page') . ' — ' . ($site['name'] ?? 'PageKitchen'), ENT_QUOTES, 'UTF-8') ?></title>
<meta name="description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
<meta name="robots" content="<?= htmlspecialchars($robots, ENT_QUOTES, 'UTF-8') ?>">
<?php if (!empty($meta['canonical'])): ?>
<link rel="canonical" href="<?= htmlspecialchars($meta['canonical'], ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<meta property="og:title" content="<?= htmlspecialchars(($title ?? 'Page') . ' — ' . ($site['name'] ?? 'PageKitchen'), ENT_QUOTES, 'UTF-8') ?>">
<meta property="og:description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
<meta property="og:type" content="website">
<?php if (!empty($meta['canonical'])): ?>
<meta property="og:url" content="<?= htmlspecialchars($meta['canonical'], ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= $basePathEscaped ?>/assets/base.css">
</head>
<body>
<header class="site-header">
  <a class="brand" href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($site['name'] ?? 'PageKitchen', ENT_QUOTES, 'UTF-8') ?></a>
  <nav aria-label="Main navigation">
    <a href="<?= $basePathEscaped ?>/about">About</a>
    <a href="<?= $basePathEscaped ?>/services">Services</a>
    <a href="<?= $basePathEscaped ?>/pricing">Pricing</a>
    <a href="<?= $basePathEscaped ?>/resources">Resources</a>
    <a href="<?= $basePathEscaped ?>/contact">Contact</a>
  </nav>
</header>
<main>
<?= $content ?? '' ?>
</main>
<footer class="site-footer">
  <p>Powered by PageKitchen.</p>
</footer>
</body>
</html>
