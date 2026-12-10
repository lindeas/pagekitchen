<?php

/**
 * Base HTML shell. All dynamic text is escaped at output; `$content` is the
 * one deliberate exception because it is HTML already rendered by a view.
 */

$site = $site ?? ['name' => 'PageKitchen', 'slogan' => '', 'language' => 'en'];
$meta = $meta ?? [];
$navigation = is_array($navigation ?? null) ? $navigation : [];
$footerNavigation = is_array($footer_navigation ?? null) ? $footer_navigation : [];
$siteName = (string)($site['name'] ?? 'PageKitchen');
$siteSlogan = (string)($site['slogan'] ?? '');
$footerText = trim((string)($site['footer_text'] ?? 'Powered by PageKitchen.'));
$footerCredit = trim((string)($site['footer_credit'] ?? ''));
$footerCreditUrl = trim((string)($site['footer_credit_url'] ?? ''));
if (!preg_match('#^https?://#i', $footerCreditUrl)) {
    $footerCreditUrl = '';
}
$seoTitle = trim((string)($meta['seo_title'] ?? ''));
if ($seoTitle === '' && ($meta['slug'] ?? '') === 'home') {
    // The homepage title is normally the site name, not the content title.
    $seoTitle = $siteName;
}
$titleText = $seoTitle !== '' ? $seoTitle : trim((string)($title ?? ''));
$fullTitle = $titleText === '' || $titleText === $siteName
    ? $siteName
    : $titleText . ' — ' . $siteName;
$description = trim((string)($meta['description'] ?? ''));
if ($description === '') {
    $description = $siteSlogan;
}
$robots = trim((string)($meta['robots'] ?? ''));
if ($robots === '') {
    $robots = 'index,follow';
}
$basePath = rtrim((string)($base_path ?? ''), '/');
$homeUrl = $url_for('');
$currentPath = trim((string)($current_path ?? ''), '/');
$basePathEscaped = htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8');
$favicon = trim((string)($site['favicon'] ?? ''), '/');
$logoIcon = trim((string)($site['logo_icon'] ?? ''), '/');
$siteImage = trim((string)($meta['image'] ?? $site['image'] ?? ''));
$ogImage = '';
if ($siteImage !== '') {
    if (preg_match('#^https?://#i', $siteImage)) {
        $ogImage = $siteImage;
    } else {
        $siteBaseUrl = rtrim((string)($site['base_url'] ?? ''), '/');
        $ogImage = $siteBaseUrl === '' ? $siteImage : $siteBaseUrl . '/' . ltrim($siteImage, '/');
    }
}
$twitterCard = $ogImage !== '' ? 'summary_large_image' : 'summary';
$extensionStyles = is_array($extension_styles ?? null) ? $extension_styles : [];
$extensionScripts = is_array($extension_scripts ?? null) ? $extension_scripts : [];
$buildNavigationItems = static function (array $items) use ($url_for, $currentPath): array {
    $navigationItems = [];
    foreach ($items as $item) {
        $itemLabel = trim((string)($item['label'] ?? ''));
        $itemPath = trim((string)($item['path'] ?? ''), '/');
        $itemUrl = trim((string)($item['url'] ?? ''));
        if ($itemLabel === '') {
            continue;
        }
        $hasPath = array_key_exists('path', $item);
        if ($hasPath) {
            // A top-level path also owns its nested section, while the empty
            // homepage path stays exact so it is not current everywhere.
            $href = $url_for($itemPath);
            if ($itemPath === '') {
                $current = $currentPath === '' ? 'page' : false;
            } elseif ($currentPath === $itemPath) {
                $current = 'page';
            } else {
                $current = str_starts_with($currentPath, $itemPath . '/') ? 'location' : false;
            }
        } elseif (preg_match('#^https?://#i', $itemUrl)) {
            // `url` is reserved for absolute external links. Internal links must
            // use `path` so routing mode and subdirectory base paths stay correct.
            $href = $itemUrl;
            $current = false;
        } else {
            continue;
        }
        $navigationItems[] = [
            'label' => $itemLabel,
            'url' => $href,
            'current' => $current,
        ];
    }
    return $navigationItems;
};
$navigationItems = $buildNavigationItems($navigation);
$footerNavigationItems = $buildNavigationItems($footerNavigation);
?><!doctype html>
<html lang="<?= htmlspecialchars($site['language'] ?? 'en', ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($fullTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="robots" content="<?= htmlspecialchars($robots, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($favicon !== ''): ?>
    <link rel="icon" href="<?= $basePathEscaped ?>/<?= htmlspecialchars($favicon, ENT_QUOTES, 'UTF-8') ?>" type="image/svg+xml">
<?php endif; ?>
<?php if (!empty($meta['canonical'])): ?>
    <link rel="canonical" href="<?= htmlspecialchars($meta['canonical'], ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
    <meta property="og:site_name" content="<?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:title" content="<?= htmlspecialchars($fullTitle, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:type" content="<?= htmlspecialchars($meta['og_type'] ?? 'website', ENT_QUOTES, 'UTF-8') ?>">
<?php if (!empty($meta['canonical'])): ?>
    <meta property="og:url" content="<?= htmlspecialchars($meta['canonical'], ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if ($ogImage !== ''): ?>
    <meta property="og:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
    <meta name="twitter:card" content="<?= htmlspecialchars($twitterCard, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= $basePathEscaped ?>/assets/base.css">
<?php foreach ($extensionStyles as $styleUrl): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($styleUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
<?php foreach ($extensionScripts as $scriptUrl): ?>
    <script src="<?= htmlspecialchars($scriptUrl, ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php endforeach; ?>
</head>
<body>
    <a class="skip-link" href="#content">Skip to content</a>
    <header class="site-header">
        <a class="brand" href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($logoIcon !== ''): ?>
            <img class="brand-icon" src="<?= $basePathEscaped ?>/<?= htmlspecialchars($logoIcon, ENT_QUOTES, 'UTF-8') ?>" width="28" height="28" alt="">
<?php endif; ?>
            <span><?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?></span>
        </a>
        <nav aria-label="Main navigation">
<?php foreach ($navigationItems as $item): ?>
            <a href="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>"<?= $item['current'] ? ' aria-current="' . htmlspecialchars($item['current'], ENT_QUOTES, 'UTF-8') . '"' : '' ?>><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
        </nav>
    </header>
    <main id="content">
        <?= $content ?? '' ?>
    </main>
    <footer class="site-footer">
<?php if ($footerNavigationItems): ?>
        <nav class="footer-nav" aria-label="Footer navigation">
<?php foreach ($footerNavigationItems as $item): ?>
            <a href="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>"<?= $item['current'] ? ' aria-current="' . htmlspecialchars($item['current'], ENT_QUOTES, 'UTF-8') . '"' : '' ?>><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
        </nav>
<?php endif; ?>
<?php if ($footerText !== '' || $footerCredit !== ''): ?>
        <p>
<?php if ($footerText !== ''): ?>
            <span><?= htmlspecialchars($footerText, ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
<?php if ($footerCredit !== '' && $footerCreditUrl !== ''): ?>
            <a href="<?= htmlspecialchars($footerCreditUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($footerCredit, ENT_QUOTES, 'UTF-8') ?></a>
<?php elseif ($footerCredit !== ''): ?>
            <span><?= htmlspecialchars($footerCredit, ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
        </p>
<?php endif; ?>
    </footer>
</body>
</html>
