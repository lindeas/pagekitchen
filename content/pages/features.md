---
title: Features
description: The main capabilities included in the PageKitchen core.
slug: features
template: page
status: published
robots: index,follow
---

PageKitchen provides the pieces needed for a maintainable PHP site without requiring a large framework.

## Content and routing

- Markdown pages and resource articles with frontmatter
- Nested content slugs and method-aware routes
- Query-compatible URLs with optional clean-path mode
- Redirects and dynamic `sitemap.xml` and `robots.txt`

## Presentation

- Theme view overrides
- Theme overrides for plugin templates
- Configured header/footer navigation, metadata, icons, social cards, social links, license display, and copyright display
- Safe Markdown output and neutral security headers

## Extension system

- Explicit plugin manifests and opt-in loading
- Plugin route prefixes, hooks, and filters
- Plugin and theme views inside their own source folders
- Routed plugin and theme assets without copying files into `public_html`

## Operations

- Static-first defaults
- Optional database and auth capabilities declared by plugins
- Standalone PHP tests with no Composer requirement
- Apache and nginx deployment support
