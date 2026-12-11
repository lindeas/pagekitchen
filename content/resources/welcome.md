---
title: Resource articles
description: How the PageKitchen resources collection differs from normal pages.
slug: welcome
template: page
status: published
robots: index,follow
---

The `resources` collection is for articles and material that belongs below a common `/resources/` prefix.

Normal pages describe the site structure: about, installation, documentation, features, and similar destinations. Resources are better for guides, release notes, examples, and dated material that can grow over time without crowding the top-level navigation.

## File placement

A resource file such as `content/resources/welcome.md` is available at `/resources/welcome` in path mode or `?page=resources/welcome` in query mode. Nested filenames below `content/resources/` create nested resource slugs.

## Authoring

Resources use the same frontmatter and safe Markdown subset as pages. Set `status: draft` while an article is not ready for public output or the sitemap.
