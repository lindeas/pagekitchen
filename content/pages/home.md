---
title: PageKitchen
description: A lightweight PHP foundation for content websites and maintainable downstream products.
slug: home
template: page
status: published
robots: index,follow
---

PageKitchen is a small PHP application core for file-backed websites and products that need a clean core, plugin, and theme separation.

- Markdown pages and resource articles
- Explicit plugins with routes, hooks, views, and source-folder assets
- Themes with view and plugin-template overrides
- Query-compatible URLs for Apache and nginx without mandatory rewrites
- Static-first defaults with optional database and auth capabilities

Start with [installation](index.php?page=docs/installation), then use the [documentation](index.php?page=docs) to configure content, themes, plugins, and deployment.

## Design goals

PageKitchen keeps the shared core neutral. Product-specific behavior belongs downstream in configuration, content, product plugins, and product themes. That makes the same core usable by different sites without copying product code into the public upstream project.

## Built for small teams

The core avoids package-manager requirements for basic operation. Tests are standalone PHP scripts, configuration is plain PHP, and Markdown content lives directly in the repository.
