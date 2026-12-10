---
title: Content
description: Create Markdown pages and resource articles in PageKitchen.
slug: docs/content
template: page
status: published
robots: index,follow
---

PageKitchen stores content as Markdown files. The file path is the routing source of truth, so a page's public URL cannot be changed by frontmatter.

## Pages

Files below `content/pages/` become normal site pages:

- `content/pages/about.md` becomes `/about` or `index.php?page=about`.
- `content/pages/docs/installation.md` becomes `/docs/installation` or `index.php?page=docs/installation`.
- `content/pages/home.md` is the homepage.

## Resources

Files below `content/resources/` stay under the `/resources/` collection prefix. They are useful for articles, guides, release notes, and dated material that should not compete with top-level pages.

## Frontmatter

Each file starts with simple `key: value` metadata:

```text
---
title: Installation
description: Install and run PageKitchen.
template: page
status: published
robots: index,follow
---
```

Useful fields include `title`, optional `seo_title`, `description`, `template`, `status`, `robots`, `image`, and `og_type`. A `draft` status excludes the file from public pages and the sitemap.

## Safe Markdown

The bundled renderer supports headings, paragraphs, unordered lists, fenced code blocks, inline code, emphasis, links, and images. Raw HTML is escaped rather than executed. Internal links may use root paths in path mode or `index.php?page=...` links that also work in query mode.
