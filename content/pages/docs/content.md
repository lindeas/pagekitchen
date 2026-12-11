---
title: Content
description: Create Markdown pages and resource articles in PageKitchen.
template: page
status: published
robots: index,follow
---

PageKitchen stores content as Markdown files. The file path is the routing source of truth, so a page's public URL cannot be changed by frontmatter.

## Pages

Files below `content/pages/` become normal site pages:

- `content/pages/about.md` becomes `/about` in path mode or `?page=about` in query mode.
- `content/pages/docs/installation.md` becomes `/docs/installation` in path mode or `?page=docs/installation` in query mode.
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

Useful fields include `title`, optional `seo_title`, `description`, `template`, `status`, `robots`, `image`, and `og_type`. A `draft` status excludes the file from public pages and the sitemap. There is no `slug` field — the file path decides the public URL, and a `slug` line in frontmatter is ignored.

## Safe Markdown

The bundled renderer supports headings, paragraphs, ordered and unordered lists, pipe tables with column alignment, fenced code blocks, inline code, emphasis, links, and images. Raw HTML is escaped rather than executed.

The page template already renders the frontmatter `title` as the page's only `<h1>`. Do not use `#` headings in the Markdown body — start body headings at `##` so every page has exactly one top-level heading.

Write internal links as site-relative `/` paths, for example `[Installation](/docs/installation)`. The renderer resolves them through the active URL builder, so the same source produces `?page=` links in query mode and clean links in path mode, including from a subdirectory deployment. A `/` path that matches a real file below `public_html` — such as `/assets/logo.svg` — links straight to the file. Bare paths such as `docs/installation` and `./`/`../` forms resolve the same site-relative way; they never become current-page-relative links. Legacy `?page=` and `index.php?page=` destinations still work.

A link may carry CSS classes for presentation variants — write `{.button}` directly after it: `[Contact us](/contact/){.button}` renders with `class="button"` so themes can style it as a call-to-action. Multiple classes are allowed: `{.button .arrow}`.

Blocks can be grouped for presentation with fenced divs. A line containing `:::` followed by class names opens a `<div>`, and a bare `:::` line closes it; Markdown inside renders normally and divs may nest. Unclosed divs close automatically at the end of the document. Themes use this for card grids, note boxes, and layout sections:

```text
::: cards
::: card
### Installation
Text and [links](/services/installation/) render normally.
:::
:::
```
