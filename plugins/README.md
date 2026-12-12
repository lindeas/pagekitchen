# PageKitchen plugins

Plugins are optional and are never required for a static website.

## Manifest

Each plugin lives in `plugins/<plugin-name>/` and provides `plugin.json`:

```json
{
  "name": "example",
  "version": "1.0.0",
  "requires": {
    "database": false,
    "auth": false
  }
}
```

Enable plugins explicitly in `config/pagekitchen.conf.php`:

```php
'plugins' => ['enabled' => ['example']],
```

A plugin whose declared capabilities are disabled is skipped rather than partially initialized.

## Bootstrap API

`bootstrap.php` may use:

- `pk_register_hook($hook, $callback)`
- `pk_do_hook($hook, $context)`
- `pk_register_filter($hook, $callback)`
- `pk_apply_filter($hook, $value, $context)`
- `pk_register_plugin_route($plugin, $prefix, $definition)`
- `pk_plugin_asset_path($plugin, $path)`
- `pk_theme_asset_path($theme, $path)`

Plugin routes are path-first: `/<prefix>/<action>/<param...>`. Dispatchers receive structured context and must return `PageKitchen\Core\Response`. The `assets` and `resources` first path segments are reserved for core routes and cannot be registered by plugins.

Core extension filters currently include `site.metadata`, `navigation.items`, `footer.navigation`, `footer.license`, `footer.copyright`, `social.links`, `assets.styles`, `assets.scripts`, and `layout.breadcrumbs`. The `layout.breadcrumbs` filter receives the current breadcrumb HTML (empty by default) plus `kernel` and `request` context. Its result is shared with templates as `$breadcrumbs`; the layout never emits it, because the layout receives content as already-rendered HTML and could never place the trail inside it. Page templates echo `$breadcrumbs` where their design wants it — core templates render it at the top of the content column, themes may place it anywhere. Asset filters receive internal route paths built with `pk_plugin_asset_path()` or `pk_theme_asset_path()`; the core converts those paths through the active routing mode.

Plugin classes may use the `PageKitchen\Plugins\<Name>\...` namespace. The first namespace segment maps to the lowercase kebab-case plugin directory; for example, `PageKitchen\Plugins\Contact\Controllers\ContactController` maps to `plugins/contact/Controllers/ContactController.php`. Class autoloading does not enable a plugin by itself.

Plugins must not run migrations or mutate schema while bootstrapping. Database migrations belong to the future explicit migration module.

## Views and theme overrides

Plugin HTML templates live in `Views/` inside the plugin. Render them through `View::renderPlugin($plugin, $template, $data)` so the active theme may provide an override at:

```text
themes/<theme>/views/plugins/<plugin>/<template>.php
```

Plugins must not require or duplicate theme templates directly.

## Assets

Public CSS, JavaScript, images, and fonts stay inside the plugin, normally below `assets/`. They are served through the core route:

```text
/assets/plugins/<plugin-name>/<asset-path>
```

A plugin chooses when to load a stylesheet or script through `assets.styles` or `assets.scripts`:

```php
pk_register_filter('assets.styles', static function (array $styles): array {
    $styles[] = pk_plugin_asset_path('example', 'assets/example.css');
    return $styles;
});
```

Only enabled plugins can serve assets. The route validates the path and only exposes known browser asset types; it cannot download PHP source or manifest files.

## Bundled plugins

- `contact` — optional public contact form with validation, CSRF protection, honeypot bot filtering, and configurable `mail` or development `file` delivery. See [contact/README.md](contact/README.md).
