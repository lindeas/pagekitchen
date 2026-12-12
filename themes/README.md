# PageKitchen themes

Themes own presentation. They must not become a hidden place for product behavior; routes, services, and business logic belong in plugins.

## Structure

A theme lives in `themes/<theme-name>/`:

```text
themes/example/
├── assets/
│   ├── css/theme.css
│   └── js/theme.js
└── views/
    ├── layouts/base.php
    ├── pages/page.php
    └── plugins/contact/form.php
```

Keep public assets below `assets/` and use portable relative paths.

## Activation

Select the theme in configuration:

```php
'theme' => 'example',
```

The view renderer checks the active theme first and then falls back to core views. A theme therefore only needs to override templates whose markup it actually changes.

## Plugin template overrides

A theme may override a plugin template without copying the plugin code. Put the override below `views/plugins/<plugin>/` using the same template name:

```text
themes/example/views/plugins/contact/form.php
```

If no override exists, the plugin's own template is used.

## Assets

Theme files stay inside `themes/<theme-name>/` and are served through the core route:

```text
/assets/themes/<theme-name>/<asset-path>
```

A theme layout links to them through the shared `url_for` helper so query mode and subdirectory deployments keep working:

```php
<link rel="stylesheet" href="<?= htmlspecialchars($url_for(pk_theme_asset_path('example', 'assets/css/theme.css'))) ?>">
```

The route validates the path and only exposes known browser asset types; it cannot download PHP templates or other source files. Do not copy theme assets into `public_html`.

## Branding

Branding belongs to the theme. When `site.favicon` and `site.logo_icon` are empty in configuration — the default — the layout uses the active theme's conventional files:

- `assets/favicon.svg` (or `.png`, `.ico`, `.jpg`) — the browser favicon
- `assets/logo.svg` (or `.png`, `.ico`, `.jpg`) — the brand icon in the header

A theme with only a logo needs no favicon file: the favicon falls back to the logo. Explicit configuration values still win over theme conventions, so a deployment may override without editing the theme.
