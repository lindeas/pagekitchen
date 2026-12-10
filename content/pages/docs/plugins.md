---
title: Plugins
description: Build PageKitchen features as explicit plugins with routes, hooks, views, and source-folder assets.
slug: docs/plugins
template: page
status: published
robots: index,follow
---

Plugins own behavior. A plugin can register routes, hooks, filters, controllers, services, views, and assets while keeping the static core usable without it.

## Structure

Each plugin lives in `plugins/<plugin-name>/` and provides `plugin.json` plus an optional `bootstrap.php`:

```text
plugins/example/
    plugin.json
    bootstrap.php
    Controllers/
    Services/
    Views/
    assets/
```

The manifest declares the plugin name and required capabilities such as `database` or `auth`. Plugins load only when listed in `plugins.enabled`.

## Routes

`pk_register_plugin_route()` gives a plugin one first path segment:

```php
pk_register_plugin_route('example', 'example');
```

That plugin then owns `/example/<action>/<param...>`. The `assets` and `resources` first path segments are reserved for core routes.

Core filters include `site.metadata`, `navigation.items`, `footer.navigation`, `assets.styles`, `assets.scripts`, and `security.headers`.

## Views and assets

Render plugin templates through `View::renderPlugin()` so a theme can override them. Public files stay below the plugin and are served through:

```text
/assets/plugins/<plugin>/<asset-path>
```

Only enabled plugins can serve assets. The route validates paths and does not expose PHP source or `plugin.json`.

## Reference plugin

The bundled `contact` plugin shows the intended boundary: it owns its route, form template, validation, CSRF protection, honeypot behavior, and configurable delivery while the core remains independent of contact-specific logic.
