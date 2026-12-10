---
title: About PageKitchen
description: What PageKitchen is and which projects it is designed to support.
slug: about
template: page
status: published
robots: index,follow
---

PageKitchen is a lightweight PHP foundation for websites and web applications that want a small, understandable core instead of a large framework.

It is designed as a neutral upstream project. Downstream sites and SaaS products can keep their own content, branding, configuration, themes, and private plugins while continuing to receive core improvements.

## Core principles

- Keep the public core reusable and product-neutral.
- Let plugins own behavior and themes own presentation.
- Keep assets in extension source folders instead of publishing duplicate files.
- Support simple PHP hosting without requiring Composer, a database, or a JavaScript build step.
- Make core changes upstream-first so downstream products do not drift.

## Current scope

The core includes routing, configuration, Markdown content, views, themes, hooks, plugins, security headers, dynamic SEO endpoints, and a bundled optional contact plugin. Larger product concerns such as authentication, billing, meetings, and domain data belong in downstream plugins or future optional modules.
