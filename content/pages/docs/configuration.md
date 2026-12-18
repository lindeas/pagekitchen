---
title: Configuration
description: Configure PageKitchen site metadata, navigation, routing mode, and enabled plugins.
template: page
status: published
robots: index,follow
---

PageKitchen loads safe defaults from `config/pagekitchen.defaults.php`, then applies local overrides from `config/pagekitchen.conf.php`. The local file is ignored by git so deployment values and secrets stay out of the repository.

## Site metadata

The `site` section controls the base layout and generated metadata:

- `name` and `slogan`
- `base_url` for absolute canonical, sitemap, and social URLs
- `language`
- `favicon`, `logo_icon`, and optional social `image`

Paths such as `assets/favicon.svg` are relative to the application base path, not to the repository root. `favicon` and `logo_icon` may also point at theme or plugin source-folder assets — paths starting with `assets/themes/` or `assets/plugins/` are served through the extension asset route, like social icons.

## Navigation

Navigation entries use `path` for internal pages:

```php
'navigation' => [
    ['label' => 'Docs', 'path' => 'docs'],
    ['label' => 'Install', 'path' => 'docs/installation'],
],
```

An absolute `url` may be used for external links. Internal links must use `path` so query mode and subdirectory deployments keep working.

## Footer

Everything the footer renders lives in one `footer` section whose keys mirror the `footer.*` hooks:

```php
'footer' => [
    'text' => 'Powered by',
    'credit' => 'PageKitchen',
    'credit_url' => 'https://github.com/lindeas/pagekitchen',
    'navigation' => [
        ['label' => 'Docs', 'path' => 'docs'],
    ],
    'license' => ['label' => 'GPL-2.0-or-later', 'path' => 'license'],
    'copyright' => ['owner' => 'Lindeas', 'from' => 2026, 'to' => null],
],
```

The `text`, `credit`, and optional `credit_url` render as one continuous phrase, with the credit linked when the URL is a safe external address. Set both strings to empty for no footer line at all. `navigation` uses the same entry format as the main navigation.

The `license` item uses `label`, with optional `path` for an internal page or `url` for an external link. Set it to `[]` to hide it. It renders beside the footer credit rather than inside the general footer navigation.

The `copyright` item uses `from`, optional `to`, and optional `owner`. Set `to` to `null` to use the current year. A matching start and end year renders once; an empty list or invalid `from` hides the notice.

External social or profile links use the separate `social_links` list. Each entry needs an absolute `http` or `https` `url` plus either a `label`, a validated `icon`, or both. Icon-only links use the icon filename as their accessible name, so choose a meaningful filename. An `icon` may point to a public asset such as `assets/icons/github.svg` or an extension asset route such as `assets/plugins/example/assets/icon.svg`. Bundled starter icons live under `public_html/assets/icons/` and switch to their service color on hover. They render between footer navigation and the footer credit.

## Routing mode

The default mode is `query`, which supports URLs such as `/docs/installation` without rewrite rules. `path` mode is optional and requires front-controller rewrites.

## Plugins

Plugins are enabled explicitly:

```php
'plugins' => ['enabled' => ['contact']],
```

A plugin is skipped when its declared database or auth requirement is disabled. See [plugins](/docs/plugins) for the plugin contract.
