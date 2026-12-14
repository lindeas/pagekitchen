<?php

/**
 * Base HTML shell. All dynamic text is escaped at output; `$content` is the
 * one deliberate exception because it is HTML already rendered by a view.
 */

$site = $site ?? ['name' => 'PageKitchen', 'slogan' => '', 'language' => 'en'];
$meta = $meta ?? [];
$navigation = is_array($navigation ?? null) ? $navigation : [];
$footerNavigation = is_array($footer_navigation ?? null) ? $footer_navigation : [];
$footerLicenseConfig = is_array($footer_license ?? null) ? [$footer_license] : [];
$socialLinksConfig = is_array($social_links ?? null) ? $social_links : [];
$siteName = (string)($site['name'] ?? 'PageKitchen');
$siteSlogan = (string)($site['slogan'] ?? '');
// No hidden credit default: the powered-by line is opt-in through the
// config. The example config ships it as a visible, removable suggestion.
$footerMeta = is_array($footer_meta ?? null) ? $footer_meta : [];
$footerText = trim((string)($footerMeta['text'] ?? ''));
$footerCredit = trim((string)($footerMeta['credit'] ?? ''));
$footerCreditUrl = trim((string)($footerMeta['credit_url'] ?? ''));
if (!preg_match('#^https?://#i', $footerCreditUrl)) {
    $footerCreditUrl = '';
}
// Text and credit form one continuous phrase ("Powered by PageKitchen"),
// built here from escaped parts so the template can emit it directly.
$footerCreditHtml = '';
if ($footerCredit !== '' && $footerCreditUrl !== '') {
    $footerCreditHtml = '<a href="' . htmlspecialchars($footerCreditUrl, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($footerCredit, ENT_QUOTES, 'UTF-8') . '</a>';
} elseif ($footerCredit !== '') {
    $footerCreditHtml = htmlspecialchars($footerCredit, ENT_QUOTES, 'UTF-8');
}
$poweredParts = array_filter([
    htmlspecialchars($footerText, ENT_QUOTES, 'UTF-8'),
    $footerCreditHtml,
], fn(string $part): bool => $part !== '');
$footerPoweredHtml = implode(' ', $poweredParts);
$seoTitle = trim((string)($meta['seo_title'] ?? ''));
if ($seoTitle === '' && ($meta['slug'] ?? '') === 'home') {
    // The homepage title is normally the site name, not the content title.
    $seoTitle = $siteName;
}
$titleText = $seoTitle !== '' ? $seoTitle : trim((string)($title ?? ''));
if ($titleText !== '' && $titleText !== $siteName) {
    $fullTitle = $titleText . ' — ' . $siteName;
} else {
    // A title of just the bare site name — normally the homepage — is too
    // thin for search results and browser tabs, so the slogan joins it when
    // one is configured. Any other title already carries its own context.
    $fullTitle = trim($siteSlogan) !== '' ? $siteName . ' — ' . trim($siteSlogan) : $siteName;
}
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
// Branding belongs to the active theme: when config leaves these empty,
// conventional files inside the theme are used. A theme with only a logo
// needs no favicon file — the favicon falls back to the logo. Explicit
// config values always win over theme conventions.
$themeName = (string)($theme ?? '');
$appRootPath = (string)($app_root ?? '');
if ($themeName !== '' && $appRootPath !== '' && ($favicon === '' || $logoIcon === '')) {
    $themeAsset = static function (string $stem) use ($themeName, $appRootPath): string {
        foreach (['svg', 'png', 'ico', 'jpg'] as $ext) {
            $file = "themes/$themeName/assets/$stem.$ext";
            if (is_file("$appRootPath/$file")) {
                return "assets/$file";
            }
        }
        return '';
    };
    if ($logoIcon === '') {
        $logoIcon = $themeAsset('logo');
    }
    if ($favicon === '') {
        $favicon = $themeAsset('favicon');
        if ($favicon === '') {
            $favicon = $logoIcon;
        }
    }
}
// Theme and plugin asset paths must go through the asset route; plain public
// files resolve directly below the base path. Same rule as social icons.
$extensionAssetUrl = static function (string $path) use ($url_for, $basePath): string {
    if ($path === '') {
        return '';
    }
    return str_starts_with($path, 'assets/themes/') || str_starts_with($path, 'assets/plugins/')
        ? $url_for($path)
        : $basePath . '/' . $path;
};
$faviconUrl = $extensionAssetUrl($favicon);
$logoIconUrl = $extensionAssetUrl($logoIcon);
$faviconType = match (pathinfo($favicon, PATHINFO_EXTENSION)) {
    'png' => 'image/png',
    'ico' => 'image/x-icon',
    'jpg', 'jpeg' => 'image/jpeg',
    default => 'image/svg+xml',
};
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
$footerLicenseItems = $buildNavigationItems($footerLicenseConfig);
$footerLicenseItem = $footerLicenseItems[0] ?? null;
$footerLicenseLabel = trim((string)($footerLicenseConfig[0]['label'] ?? ''));
$footerCopyrightConfig = is_array($footer_copyright ?? null) ? $footer_copyright : [];
$footerCopyrightOwner = trim((string)($footerCopyrightConfig['owner'] ?? ''));
$footerCopyrightFrom = trim((string)($footerCopyrightConfig['from'] ?? ''));
$footerCopyrightTo = $footerCopyrightConfig['to'] ?? null;
$footerCopyrightText = '';
if (preg_match('/^\d{4}$/', $footerCopyrightFrom)) {
    $fromYear = (int)$footerCopyrightFrom;
    $toYear = is_numeric($footerCopyrightTo) && preg_match('/^\d{4}$/', (string)$footerCopyrightTo)
        ? (int)$footerCopyrightTo
        : (int)date('Y');
    $toYear = max($fromYear, $toYear);
    $years = $fromYear === $toYear ? (string)$fromYear : $fromYear . '–' . $toYear;
    $footerCopyrightText = '© ' . $years . ($footerCopyrightOwner !== '' ? ' ' . $footerCopyrightOwner : '');
}
$socialBundledIcons = array_fill_keys([
    'bluesky',
    'code',
    'discord',
    'facebook',
    'git',
    'github',
    'gitlab',
    'globe',
    'instagram',
    'linkedin',
    'mail',
    'mastodon',
    'rss',
    'telegram',
    'whatsapp',
    'x',
    'youtube',
], true);
$socialLinks = [];
foreach ($socialLinksConfig as $item) {
    if (!is_array($item)) {
        continue;
    }
    $itemLabel = trim((string)($item['label'] ?? ''));
    $itemUrl = trim((string)($item['url'] ?? ''));
    // Social entries are deliberately external-only; internal pages belong in
    // the regular navigation lists where `url_for` can preserve routing mode.
    if (!preg_match('#^https?://#i', $itemUrl)) {
        continue;
    }

    $iconPath = trim((string)($item['icon'] ?? ''), '/');
    $iconName = strtolower(pathinfo($iconPath, PATHINFO_FILENAME));
    $iconExtension = strtolower(pathinfo($iconPath, PATHINFO_EXTENSION));
    $iconUrl = '';
    $iconValid = $iconPath !== ''
        && preg_match('/^[A-Za-z0-9_.\/-]+$/', $iconPath)
        && !str_contains($iconPath, '..')
        && in_array($iconExtension, ['svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico'], true);
    if ($iconValid) {
        foreach (explode('/', $iconPath) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                $iconValid = false;
                break;
            }
        }
    }
    if ($iconValid) {
        // Public icons resolve directly below the app base path. Extension
        // icons use the routed assets/plugins|themes paths instead.
        $iconUrl = str_starts_with($iconPath, 'assets/plugins/') || str_starts_with($iconPath, 'assets/themes/')
            ? $url_for($iconPath)
            : $basePath . '/' . $iconPath;
        if (!preg_match('#^[A-Za-z0-9_.~\/:?&=%-]+$#', $iconUrl)) {
            $iconUrl = '';
        }
    }

    $iconLabel = trim(str_replace(['-', '_'], ' ', $iconName));
    if ($itemLabel === '' && ($iconUrl === '' || $iconLabel === '')) {
        continue;
    }
    $socialLinks[] = [
        'label' => $itemLabel,
        'url' => $itemUrl,
        'icon' => $iconUrl,
        'icon_name' => $iconName,
        'icon_mode' => str_starts_with($iconPath, 'assets/icons/') && isset($socialBundledIcons[$iconName]) ? 'mask' : 'image',
        'accessible_label' => $itemLabel !== '' ? $itemLabel : $iconLabel,
    ];
}
?><!doctype html>
<html lang="<?= htmlspecialchars($site['language'] ?? 'en', ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($fullTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="robots" content="<?= htmlspecialchars($robots, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($favicon !== ''): ?>
    <link rel="icon" href="<?= htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8') ?>" type="<?= $faviconType ?>">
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
            <img class="brand-icon" src="<?= htmlspecialchars($logoIconUrl, ENT_QUOTES, 'UTF-8') ?>" width="28" height="28" alt="">
<?php endif; ?>
            <span class="brand-text">
                <span class="brand-name"><?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?></span>
<?php if ($siteSlogan !== ''): ?>
<?php // Themes style or hide this; core only guarantees it is present. ?>
                <span class="brand-slogan"><?= htmlspecialchars($siteSlogan, ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
            </span>
        </a>
        <nav aria-label="Main navigation">
<?php foreach ($navigationItems as $item): ?>
            <a href="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>"<?= $item['current'] ? ' aria-current="' . htmlspecialchars($item['current'], ENT_QUOTES, 'UTF-8') . '"' : '' ?>><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
        </nav>
    </header>
    <main id="content">
<?php // Breadcrumbs are intentionally not emitted here: the layout receives
// content as already-rendered HTML, so it could never place the trail inside
// it. Page templates echo the shared `$breadcrumbs` where their design wants it. ?>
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
<?php if ($socialLinks): ?>
        <nav class="social-links" aria-label="Social links">
<?php foreach ($socialLinks as $item): ?>
            <a href="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>"<?php if ($item['label'] === ''): ?> class="social-icon-only" aria-label="<?= htmlspecialchars($item['accessible_label'], ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>>
<?php if ($item['icon'] !== '' && $item['icon_mode'] === 'mask'): ?>
                <span class="social-icon social-icon-<?= htmlspecialchars($item['icon_name'], ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></span>
<?php elseif ($item['icon'] !== ''): ?>
                <img class="social-raster-icon" src="<?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>" width="20" height="20" alt="">
<?php endif; ?>
<?php if ($item['label'] !== ''): ?>
                <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
            </a>
<?php endforeach; ?>
        </nav>
<?php endif; ?>
<?php if ($footerCopyrightText !== '' || $footerLicenseItem || $footerLicenseLabel !== '' || $footerText !== '' || $footerCredit !== ''): ?>
        <ul class="footer-meta">
<?php if ($footerCopyrightText !== '' || $footerLicenseItem || $footerLicenseLabel !== ''): ?>
            <li class="footer-meta-group">
<?php if ($footerCopyrightText !== ''): ?>
                <span class="footer-copyright"><?= htmlspecialchars($footerCopyrightText, ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
<?php if ($footerLicenseItem): ?>
                <a class="footer-license" href="<?= htmlspecialchars($footerLicenseItem['url'], ENT_QUOTES, 'UTF-8') ?>"<?= $footerLicenseItem['current'] ? ' aria-current="' . htmlspecialchars($footerLicenseItem['current'], ENT_QUOTES, 'UTF-8') . '"' : '' ?>><?= htmlspecialchars($footerLicenseItem['label'], ENT_QUOTES, 'UTF-8') ?></a>
<?php elseif ($footerLicenseLabel !== ''): ?>
                <span class="footer-license"><?= htmlspecialchars($footerLicenseLabel, ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
            </li>
<?php endif; ?>
<?php if ($footerPoweredHtml !== ''): ?>
            <li class="footer-meta-group">
                <span class="footer-powered"><?= $footerPoweredHtml ?></span>
            </li>
<?php endif; ?>
        </ul>
<?php endif; ?>
    </footer>
</body>
</html>
