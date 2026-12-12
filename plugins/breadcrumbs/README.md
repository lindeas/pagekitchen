# Breadcrumbs plugin

The `breadcrumbs` plugin renders a Home › section › page trail above the page content. It is optional, static-first, and requires no database or authentication.

## Enable it

```php
'plugins' => ['enabled' => ['breadcrumbs']],
```

No other configuration exists. The trail is derived entirely from the request path and the content repository.

## Behavior

- The trail follows the URL hierarchy: `/services/installation` becomes Home › Jitsi Meet services › Jitsi Meet installation (titles depend on content).
- Crumb titles come from each content item's `title` frontmatter. A segment without a content item falls back to a humanized slug (`scaling-high-availability` becomes "Scaling high availability").
- The current page is rendered as text with `aria-current="page"`, never as a link. Intermediate crumbs link through the active routing mode, so they stay correct when pretty URLs are enabled or the site lives in a subdirectory.
- Every rendered page gets a trail, including top-level pages and plugin routes: a contact page shows "Home › Contact" even though no content item exists for it. Only the homepage renders no trail, since it is the root of the hierarchy.

## Placement

Templates own placement. Core page templates echo the shared `$breadcrumbs` variable at the top of the content column; a theme may echo it anywhere in its own page templates — after a title band, inside a hero, wherever the design wants it. The layout itself never emits it. Custom or plugin templates that skip the variable simply render no trail.

## Theming

Core emits only semantic markup:

```html
<nav class="breadcrumbs" aria-label="Breadcrumb">
  <ol>
    <li><a href="...">Home</a></li>
    <li aria-current="page">Current page</li>
  </ol>
</nav>
```

All presentation belongs to the theme. Style the `.breadcrumbs` block in the theme stylesheet; no template override is needed because the markup carries no presentation decisions beyond structure.
