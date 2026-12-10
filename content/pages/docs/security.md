---
title: Security model
description: The main safety boundaries built into PageKitchen.
slug: docs/security
template: page
status: published
robots: index,follow
---

PageKitchen keeps the static core small and puts validation at the boundary that owns the data. These are the main built-in protections.

## Output and content

- Markdown source is escaped before supported formatting is rendered.
- Raw HTML is displayed as text instead of being executed.
- Links and images are limited to safe URL schemes.
- Content file reads stay below the configured content root.
- Views escape dynamic text by default.

## Requests and assets

- Routes are method-aware and reject unsupported request methods.
- Content slugs cannot traverse outside `content/`.
- Theme and plugin asset paths reject traversal, hidden segments, and unknown file types.
- PHP source, manifests, and plugin metadata are not downloadable through asset routes.
- Plugin assets are public only while the plugin is enabled.

## Forms and plugins

The bundled contact plugin uses server-side validation, CSRF protection, a honeypot field, header-injection defenses, and a post/redirect/get flow. Other plugins must own their own validation and capability checks instead of relying on the static core for product behavior.

## Configuration and deployment

Local configuration is intentionally ignored by git. Keep recipients, transport settings, keys, and other secrets out of the public repository. Responses include conservative security headers, and plugins may adjust them through the documented `security.headers` filter when they have a real need.
