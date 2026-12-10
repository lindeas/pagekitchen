---
title: Themes
description: Customize PageKitchen presentation with theme views and source-folder assets.
slug: docs/themes
template: page
status: published
robots: index,follow
---

A theme owns presentation. It can replace layouts, page templates, error templates, and plugin templates without changing plugin or core code.

## Activate a theme

Set the theme directory name in local configuration:

```php
'theme' => 'my-theme',
```

Theme files live below `themes/my-theme/`.

## View lookup

For a normal view, the active theme is checked first and the core view is the fallback:

```text
themes/my-theme/views/pages/page.php
app/Views/pages/page.php
```

Plugin templates use a namespaced theme path:

```text
themes/my-theme/views/plugins/contact/form.php
plugins/contact/Views/form.php
```

The first existing file wins.

## Theme assets

Public CSS, JavaScript, images, and fonts stay inside the theme, normally below `assets/`. They are served through:

```text
/assets/themes/<theme>/<asset-path>
```

Use `pk_theme_asset_path()` together with the shared `url_for` helper so the URL works in query mode, path mode, and subdirectory deployments. The route rejects traversal and only serves known browser asset types.

## Boundary

A theme should not hide product behavior in templates. If a feature needs routes, services, state, validation, or delivery logic, put it in a plugin and let the theme override only its presentation.
