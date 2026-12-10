---
title: Downstream products
description: Build private sites and products on the neutral PageKitchen core without forking core behavior.
slug: docs/downstream
template: page
status: published
robots: index,follow
---

PageKitchen is the public upstream core. A downstream product keeps its own content, configuration, branding, themes, plugins, assets, redirects, and product-specific tests.

## Repository model

A downstream repository may start as a PageKitchen clone so the projects keep shared git history and deployment remains simple. The product then changes only downstream-owned areas. Core-owned paths are updated upstream-first and received through reviewed PageKitchen updates.

## Downstream-owned areas

- `config/pagekitchen.conf.php` and redirects
- `content/pages/` and `content/resources/`
- product themes below `themes/`
- product plugins below `plugins/`
- product public assets below `public_html/assets/`
- product deployment files and private documentation

## Upstream-first changes

When a downstream feature reveals a missing core extension point or a core bug, fix it in PageKitchen first. Add tests and documentation upstream, then update the downstream copy. Do not carry unexplained downstream-only changes in core-owned paths.

## No asset publishing

Plugin and theme assets stay in their source folders. PageKitchen serves them through validated routes, so downstream deployment does not need a copy or publish step. This keeps a product plugin or theme self-contained.

## Product boundary

Private SaaS behavior belongs in private plugins and product code, not in the public core. Reusable behavior may move upstream only when it is genuinely neutral, documented, tested, and useful beyond one product.
