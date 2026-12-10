# PageKitchen architecture

PageKitchen is a static-first, database-optional PHP foundation.

## Layers

- **Controllers** handle HTTP input and return responses.
- **Models/Services** contain domain and infrastructure logic.
- **Views** render explicit data; they must not depend on arbitrary globals.
- **Core** contains routing, configuration, content, rendering, hooks, and response machinery.

## Boot model

Public static requests do not initialize a database, auth session, migrations, or cron services. Optional modules must declare and enforce their own requirements.

## Plugins and themes

Themes may override views. Plugins may register routes, hooks, assets, and optional capabilities. Product-specific behavior must remain downstream.

## SEO/content

Markdown files use simple frontmatter for title, description, template, publication state, and robots metadata. The file path is the routing slug source of truth; a frontmatter `slug` value cannot contradict it. `/sitemap.xml` and `/robots.txt` are generated dynamically from configuration. `scripts/generate-sitemap.php` remains available when a static sitemap export is explicitly wanted; because that file shadows the dynamic endpoint, use it only for deliberate static deployments.

## Routing and plugins

Routes are method-aware. Exact routes win first, registered plugin prefixes second, and `{slug}` placeholders last. Slugs may contain nested path segments.

The default `query` route mode accepts legacy-compatible query URLs such as `?page=about` and `?page=resources/welcome`; it requires no rewrite rules and is the baseline for Apache/nginx portability. `path` route mode generates clean URLs such as `/about` and requires optional front-controller rewrites. Query normalization remains available in both modes as a compatibility path.

Plugins are discovered from `plugins/<name>/plugin.json`, loaded only when listed in `plugins.enabled`, and skipped when declared capabilities such as database or auth are disabled.

Plugin bootstrap helpers use the `pk_` prefix. Legacy TotalMeet helper names are a downstream compatibility concern and are not part of the neutral core contract.

## Testing

Core tests are standalone PHP scripts run by `tests/run.php`. They use no PHPUnit, Composer, database, or network dependency. Each test runs in its own process and reports a machine-readable summary line. This matches the static-first design and keeps core verification fast. Details live in `docs/testing.md`.
