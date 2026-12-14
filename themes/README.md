# PageKitchen themes

Themes own presentation. They must not become a hidden place for product behavior; routes, services, and business logic belong in plugins.

## Structure

A theme lives in `themes/<theme-name>/`:

```text
themes/example/
├── assets/
│   ├── css/theme.css
│   ├── js/theme.js
│   ├── favicon.svg
│   └── logo.svg
└── views/
    ├── layouts/base.php
    ├── pages/page.php
    └── plugins/contact/form.php
```

The theme name is lowercase kebab-case and becomes part of asset URLs.

## Activation

Select the theme in configuration:

```php
'theme' => 'example',
```

The view renderer checks the active theme first and then falls back to core views. A theme therefore only needs to override templates whose markup it actually changes — a partial theme is a complete theme.

## Conventional assets

Two files load automatically on every page when present, with no layout override and no hook:

- `assets/css/theme.css` — the theme's stylesheet
- `assets/js/theme.js` — the theme's script

They load after all plugin-registered assets, because the theme is the final cascade layer: plugin-shipped default presentation must lose to theme enhancement at equal specificity. Link additional files (a print stylesheet, a page-specific script) manually through the layout.

## Branding

Branding belongs to the theme. When `site.favicon` and `site.logo_icon` are empty in configuration — the default — the layout uses the active theme's conventional files:

- `assets/favicon.svg` (or `.png`, `.ico`, `.jpg`) — the browser favicon
- `assets/logo.svg` (or `.png`, `.ico`, `.jpg`) — the brand icon in the header

A theme with only a logo needs no favicon file: the favicon falls back to the logo. Explicit configuration values still win over theme conventions, so a deployment may override without editing the theme.

## View overrides

Any core view can be replaced by supplying the same template path below `views/`:

```text
themes/example/views/pages/page.php        overrides app/Views/pages/page.php
themes/example/views/layouts/base.php      overrides app/Views/layouts/base.php
```

A theme may also override a plugin template without copying plugin code, namespaced below `views/plugins/<plugin>/`:

```text
themes/example/views/plugins/contact/form.php
```

If no override exists, the plugin's own template is used. A page whose frontmatter names a custom template falls back to the standard page template when neither theme nor core provides it — a theme switch must never take a published page down.

## What templates receive

Templates never read globals. The kernel shares these values into every view:

| Variable            | Contents                        |
|---------------------|---------------------------------|
| `site`              | filtered site metadata          |
| `navigation`        | filtered main navigation items  |
| `footer_navigation` | footer link row items           |
| `footer_license`    | footer license link item        |
| `footer_copyright`  | copyright notice values         |
| `footer_meta`       | powered-by line values          |
| `social_links`      | external profile links          |
| `url_for`           | URL builder closure             |
| `breadcrumbs`       | breadcrumb HTML or empty string |
| `extension_styles`  | resolved extension style URLs   |
| `extension_scripts` | resolved extension script URLs  |
| `base_path`         | deployment base path            |
| `current_path`      | active request path             |
| `theme`             | active theme name               |
| `app_root`          | filesystem root                 |

Details: always build internal links through `url_for`, never by hand. The
`breadcrumbs` string is whatever the providing extension emitted — the theme
decides where it goes, not what it contains. The extension asset lists carry
the fully resolved URLs of everything plugins and the theme registered for
the page head. Controllers add their own data on top — a page template
receives `page` and `meta`, for example.

## Assets

Theme files stay inside `themes/<theme-name>/` and are served through the core route:

```text
/assets/themes/<theme-name>/<asset-path>
```

Additional asset URLs beyond the conventional two are built through the shared `url_for` helper so query mode and subdirectory deployments keep working:

```php
<link rel="stylesheet" href="<?= htmlspecialchars($url_for(pk_theme_asset_path('example', 'assets/css/print.css'))) ?>">
```

The route validates the path and only exposes known browser asset types; it cannot download PHP templates or other source files. Stylesheet-relative `url()` references are rewritten into routed URLs when served, so images and fonts referenced from CSS resolve correctly in every deployment shape. Do not copy theme assets into `public_html`.

## The neutrality contract

Plugins ship their own default presentation, themes enhance and brand. A theme is never a required implementation step for a working feature — but it is the final authority on how everything looks. When overriding plugin output, prefer enhancing the plugin's markup over replacing it: overrides freeze a copy of the template at one point in time and stop receiving upstream improvements.
