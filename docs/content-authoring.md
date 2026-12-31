# Content authoring

Pages and resources are Markdown files with frontmatter. The file path is
the URL slug; there is no admin interface, no database, and no separate
routing table for content.

## Where content lives

| Location                            | Becomes              | Purpose                             |
|-------------------------------------|----------------------|-------------------------------------|
| `content/pages/home.md`             | the homepage         | exactly one file, the site root     |
| `content/pages/about.md`            | `/about`             | top-level pages                     |
| `content/pages/services/install.md` | `/services/install`  | nested pages                        |
| `content/resources/welcome.md`      | `/resources/welcome` | articles below the resources prefix |

Nested filenames create nested slugs. Pages describe the site's structure —
about, services, pricing. Resources are articles and material that grows over
time: guides, examples, reference material. The resources index page at
`/resources` lists every published resource automatically.

The slug always comes from the file path. A `slug` key in frontmatter carries
no meaning and is ignored.

## Frontmatter

Simple `key: value` lines between `---` fences at the top of the file. Only
single-line scalar values exist; richer YAML is deliberately out of scope.

| Key           | Default            | Controls                                                |
|---------------|--------------------|---------------------------------------------------------|
| `title`       | humanized filename | the page's only `<h1>` and its `<title>` fallback       |
| `seo_title`   | empty              | `<title>` override when the visible title should differ |
| `description` | empty              | meta description                                        |
| `template`    | `page`             | which `pages/<template>` view renders the body          |
| `status`      | `published`        | any other value excludes the page everywhere            |
| `robots`      | `index,follow`     | robots meta directive                                   |
| `image`       | site default       | social sharing image for this page                      |
| `og_type`     | `website`          | Open Graph type                                         |

Drafts are honest: a non-`published` page does not render, does not appear in
the resources index, and does not enter the sitemap.

A `template` value names a view below `pages/`, so it is lowercase letters,
digits, dashes, and slashes only. Anything else — dots above all — is not a
template name at all, and the page renders through the standard `page`
template instead.

The document `<title>` combines the page title with the site name as
`Page title — Site name`. The exception is a title of just the bare site
name — normally the homepage, which is too thin for search results and
browser tabs on its own: then the slogan joins it as `Site name — Slogan`,
or the title stays the plain site name when no slogan is configured.

## The single-H1 rule

The page template renders the frontmatter `title` as the document's only
`<h1>`. Bodies therefore start at `##` — a leading `#` line duplicates the
title and breaks the heading hierarchy. Custom templates must keep this
contract: one `<h1>`, owned by the template, never by the body.

## Markdown

The renderer is a deliberate subset, not a full Markdown implementation. Raw
HTML is escaped — formatting below is the whole vocabulary, and that is a
security property, not a limitation. The single exception is `<br>`, which
is honored because it can carry neither attributes nor content.

**Blocks:** headings `#` through `####` (each gets a slugified `id` for
fragment links), paragraphs, bulleted and numbered lists, fenced code blocks
with triple backticks, and pipe tables. Table alignment comes from delimiter
colons: `:---` left, `:---:` center, `---:` right. Inline markup works inside
cells.

**Inline:** `**bold**`, `*italic*`, `` `code` ``, links, and images
`![alt](src)`.

**Line breaks:** inside a paragraph, a literal `<br>` (or `<br/>`, `<br />`)
renders a line break — it is the only HTML tag the renderer honors, and it
cannot carry attributes. The standard Markdown hard breaks work too: end a
line with two spaces or with a backslash. A plain newline stays a soft wrap,
and a `<br>` written inside inline `` `code` `` stays literal text.

**Fenced divs** group blocks for presentation:

```
::: cards
...card content...
:::
```

`::: cards` opens `<div class="cards">`, a bare `:::` closes it. Divs nest,
and unclosed divs close automatically at end of input. This is how card
grids, split layouts, and call-to-action bands are built without raw HTML —
the classes mean whatever the active theme says they mean.

**Link classes:** `[Get in touch](/contact){.button .arrow}` renders the
classes on the anchor, so themes can style call-to-action variants.

## Link destinations

Internal links should use site-relative `/` paths: `[pricing](/pricing)`.
The renderer resolves them through the URL builder, so the same Markdown
produces correct URLs in query mode, in path mode, and from a subdirectory
deployment. A path that exists as a real file below `public_html` — a
favicon, a download — links directly instead of routing through the
application.

Allowed destinations: `/` paths, `#` fragments, `?page=` query routes,
schemeless relative paths, and `http`, `https`, `mailto` URLs. Everything
else — `javascript:` and friends — is not emitted as a link at all.

## Custom templates

A page's `template` key selects `pages/<template>` from the active theme or
core. When neither provides it, the page falls back to the standard template
rather than failing — a theme switch must never take a published page down.
Theme authors therefore treat custom templates as progressive enhancement,
and content authors treat the standard template as the reliable baseline.
