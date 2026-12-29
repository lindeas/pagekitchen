# PageKitchen architecture

PageKitchen is a static-first, database-optional PHP foundation.

## Design principles

These principles govern presentation and feature behavior. They exist so that the same questions never need re-deciding.

**No hidden presentation defaults.** Core never renders presentation the owner did not configure — no fallback credit lines, no assumed copyright holders, no implied navigation. An installation that empties a key gets a clean result, and deleting a key behaves identically to emptying it. Defaults live in the example config as visible, working examples: the example config is the file every installation starts from, so whatever it contains is owner-visible and owner-editable from line one.

**Attribution is a social contract, never a mechanism.** Credit for PageKitchen is appreciated and suggested through the example config, but nothing in core forces it, smuggles it in, or punishes its removal. A CMS that requires visible credit is not free software in practice regardless of its license.

**Features are reachable out of the box.** A plugin whose output cannot be found is not a feature. Plugins therefore advertise their pages where a visitor expects them — the contact plugin appends its navigation entry, for example — but never duplicate an entry the owner already configured, and never claim space where duplication is a design choice, such as the footer. The footer is owner-curated design space: plugins touch it only when their pages would otherwise be entirely unreachable.

**Features look complete out of the box.** A plugin ships its own neutral default presentation through the asset pipeline, as the breadcrumbs stylesheet does. Themes enhance and brand; they are never a required implementation step for a working feature. Default presentation is theme-neutral by construction: colors `inherit` from the surrounding page and emphasis comes from structure and weight, so it reads correctly on light and dark themes alike without knowing anything about them. Muting through `opacity` or lightened fixed colors is not neutral: a theme that only sets colors would inherit the muting with no obvious way to know it must be reset.

**Owner effort goes to owner intent.** Configuration keys are added only when they express something the owner cannot already say as plainly in existing config. A key that saves no work over the plain form it abbreviates is machinery without purpose, and every key carries a documentation cost forever.

**Database access is an opt-in service, never boot machinery.** The core capability flag only permits a database provider; it is not connection configuration. Connection details belong to the provider plugin, connections are lazy, and consumers use the generic `database.connection` filter rather than making core depend on a database class. Static rendering must never connect, migrate, or fail merely because an enabled database is unused or broken.

**Authentication is an opt-in service, never boot machinery.** Core owns neutral identity and access decision points, but it does not know users, passwords, account storage, or login policy. Authentication details belong to the explicitly enabled provider plugin; sessions start only when identity is actually needed, and protected routes must deny cleanly when no provider exists rather than failing open.

**Client identity resolves through one trusted-proxy boundary.** `X-Forwarded-*` headers are client-supplied, so they are honored only when the direct peer is a configured trusted proxy (`request.trusted_proxies`, empty by default). Every feature resolves client addresses and transport security through the shared core resolution — never by reading `REMOTE_ADDR` or forwarded headers directly — because throttles, audits, access lists, and secure-cookie decisions that disagree about who the client is are each separately exploitable. Address-chain walks go right-to-left to the first non-trusted hop; the leftmost entry is always spoofable.

**Feature sessions are shared, narrow, and explicit.** Core never starts a PHP session for static rendering, but when an optional feature truly needs one it uses the neutral `$kernel->session()` contract rather than inventing cookie parameters. One installation-scoped session can hold separate feature keys for contact flashes, antispam nonces, and authentication. This avoids competing plugin session names and cookie paths while preserving the rule that no session exists until a feature asks for one.

## Layers

- **Controllers** handle HTTP input and return responses.
- **Models/Services** contain domain and infrastructure logic.
- **Views** render explicit data; they must not depend on arbitrary globals.
- **Core** contains routing, configuration, content, rendering, hooks, and response machinery.

## Boot model

Public static requests do not initialize a database, auth session, migrations, or cron services. Optional modules and plugins must declare and enforce their own requirements. A plugin may start the shared feature session, as the contact and antispam plugins do for flash messages and nonces, without making sessions a static-core dependency.

Plugins load once per kernel: web requests load them during dispatch, while CLI tooling — migration runners, maintenance scripts — loads them explicitly through `$kernel->loadPlugins()` before using plugin-provided services. This is safe outside a request only because plugin bootstrap files are registration-only by contract; bootstrap must never start sessions, open connections, or mutate state.

## Database and schema ownership

`database.enabled` is a core capability switch and defaults to false. It permits a database provider; it does not describe a server or file. The bundled provider is the optional database plugin, configured in its own plugin configuration file. Runtime access goes through the `database.connection` filter: absent or disabled providers leave the value `null`, while a loaded provider returns a shared lazy `PDO` connection or throws at the point of use.

The static core owns zero database tables, and the connection provider owns zero application tables. The migration runner owns only its ledger table. Every other table has exactly one documented owner. Plugin-owned schema lives in `plugins/<name>/database/migrations/` with its canonical `plugins/<name>/database/schema.sql`; application/product-owned schema lives in `database/migrations/` with `database/schema.sql`. A migration may create or change only tables owned by the same source. Cross-plugin table references require a declared hard dependency and a target table documented as stable schema API.

Schema mutation is never part of plugin bootstrap or a web request. Migrations are forward-only, explicit CLI work through `scripts/migrate.php`; the full contract lives in `docs/migrations.md`. The runner records checksums, states, and owner names in its ledger, applies each owner's files in timestamp order, and iterates owners in plugin load order, so hard dependencies migrate before their dependents. Driver-variant files (`.mysql.sql`, `.sqlite.sql`) carry the changes the two engines cannot share, because no honest portable SQL exists for auto-increment columns or index creation. The ledger's owner scoping means existing downstream migration history can be adopted as additional owners without rerunning completed migrations.

## Authentication and account ownership

`auth.enabled` is a core capability switch and defaults to false. It permits an authentication provider; it is not account, password, session, or login configuration. Those details belong to the provider plugin's own configuration file. Static rendering must never start an authentication session merely because the capability or provider is enabled.

Core owns two neutral boundaries: the `auth.user` service filter answers with the current public user array or `null`, and non-public plugin route access is enforced through that value plus the `auth.access` decision filter. Identity resolution is engagement-aware everywhere: a request with no active session and no session cookie cannot carry authentication state, so probing it must never start a session. Any feature that authenticates without a session — persistent remember-me tokens are the planned example — must extend the engagement check when it arrives. Core does not know how identity is established. With no provider, protected routes deny cleanly. Providers may refine redirection, role, or policy decisions through `auth.access` without changing core.

The bundled `auth` plugin is the reference provider. It owns password verification, login/logout transport, CSRF protection, throttling, and authenticated state inside the shared feature session. Its dependency-free account directory reads owner-managed password hashes from plugin configuration. Database-backed products replace account lookup through `auth.account.find` and `auth.account.find_id`; their account schema and migrations remain product-owned, so authentication itself has no mandatory database dependency. Registration, password reset, profiles, notifications, two-factor methods, invitations, and user administration are separate plugin concerns with documented lifecycle hooks and completion APIs rather than hidden core behavior. Feature forms compose through trusted HTML slot filters rather than template overrides: the login form is the reference, with input-field, control, and link slots whose output is trusted plugin markup, never escaped by the renderer. Slot placement is the safety design: input and control slots sit inside the form among the feature's own controls, while the link slot sits outside it, so extensions extend the form rather than replace it.

## Plugins and themes

Themes own the site's presentation and may override core or plugin views. Plugins own behavior — including the neutral default presentation of their own output — and may register routes, hooks, filters, services, views, and assets. Product-specific behavior must remain downstream in product plugins, product themes, content, and configuration.

Theme and plugin assets remain in their source folders and are exposed through validated asset routes. Enabled plugins may add stylesheets or scripts through `assets.styles` and `assets.scripts`; themes may link their own source-folder assets through `url_for(pk_theme_asset_path(...))`. Plugin assets load before the theme's own stylesheet and script: the theme is the final cascade layer, so plugin-shipped defaults lose to theme enhancements at equal specificity. The routes reject traversal and non-asset file types, so PHP source is not downloadable. Plugins may also adjust header/footer navigation, the footer license, social links, and site metadata through documented filters.

## Downstream ownership

PageKitchen is the upstream core. Downstream repositories may keep a full copy for simple deployment, but core changes are upstream-first. The ownership and workflow contract lives in `docs/downstream-development.md`; updates are coordinated there rather than by an automatic file-sync system.

## SEO/content

Markdown files use simple frontmatter for title, optional `seo_title`, description, template, publication state, robots metadata, and optional social image/type overrides. The base layout uses the site name as the homepage title unless `seo_title` says otherwise. The file path is the routing slug source of truth; frontmatter has no `slug` field and any value written there is ignored. The page template renders the frontmatter title as the page's only `<h1>`, so Markdown bodies start their headings at `##`. Safe Markdown links may target site-relative `/` paths, fragments, `?page=`/`index.php?page=` query routes, and approved external schemes. Site-relative `/` destinations are resolved through the URL builder: real files below `public_html` link directly with the base path, and every other path routes through the application, so the same Markdown works in both routing modes and from subdirectory deployments. `/sitemap.xml` and `/robots.txt` are generated dynamically from configuration. `scripts/generate-sitemap.php` remains available when a static sitemap export is explicitly wanted; because that file shadows the dynamic endpoint, use it only for deliberate static deployments.

## Routing and plugins

Routes are method-aware. Exact routes win first, registered plugin prefixes second, and `{slug}` placeholders last. Slugs may contain nested path segments. The `assets` and `resources` first path segments are reserved for core routes, so a plugin cannot shadow extension assets or the resource collection.

The default `query` route mode accepts legacy-compatible query URLs such as `?page=about` and `?page=resources/welcome`; it requires no rewrite rules and is the baseline for Apache/nginx portability. `path` route mode generates clean URLs such as `/about` and requires optional front-controller rewrites. Query normalization remains available in both modes as a compatibility path.

Plugins are discovered from `plugins/<name>/plugin.json`, load when listed in `plugins.enabled` or pulled in as hard dependencies, and are skipped when declared capabilities such as database or auth are disabled. Hard plugin dependencies declared as `requires.plugins` load automatically ahead of the dependent, and the dependent is skipped when one cannot load. Plugin classes use `PageKitchen\Plugins\<Name>\...` and map to the plugin directory, so plugins can keep their own controllers, services, and views instead of placing feature code in core.

Hook and route registration is process-global in tests, CLI tooling, and long-running PHP processes. Kernel ownership is therefore explicit at runtime: core dispatches a plugin prefix only when the owning plugin is loaded for the current kernel, and plugin hook callbacks must make the same `isLoaded` check before acting. Process-global registration is an implementation constraint, never permission for one kernel's enabled plugins to leak into another kernel.

**Plugins are independent of each other and of core.** Core files never mention a plugin by name; integration points are generic hooks, filters, and placeholders. Cross-plugin coupling exists only when a manifest declares it, and optional integration belongs behind hooks — fire a documented filter and accept the pass-through default when nothing listens — never behind class references that break in the other plugin's absence. The bundled pair demonstrates the pattern: `contact` fires the `antispam.*` hook contract at its decision points and works unprotected when nothing answers, while `antispam` implements the contract without knowing contact exists. Reusable protection therefore serves every future form — and eventually core itself — without being copied into each consumer.

**Plugin configuration is plugin-owned.** A deployment configures a plugin in `config/plugins/<name>.conf.php`, never in the main config file, and each plugin ships a `config.example.php` documenting its keys. Every key carries a secure code default so protection does not depend on configuration existing. The layered reader merges the plugin file under the top-level key named after the plugin, so code reads `antispam.min_fill_seconds` regardless of which file supplied it.

The bundled `contact` plugin is the reference feature plugin. It owns the contact route and form implementation, starts the shared feature session only when the contact page is used — the static core itself still does not require sessions — and delivers through PHP `mail()` or a development file spool. The bundled `antispam` plugin is the reference protection service plugin: no routes, no pages, a documented hook contract implementing layered spam protection. The bundled `database` plugin is the reference infrastructure service plugin: it supplies only the lazy shared PDO connection contract and owns no schema. The bundled `auth` plugin is the reference identity service plugin: optional password authentication and route access integration with no mandatory database. The service plugins are documented in their own READMEs.

Plugin bootstrap helpers use the `pk_` prefix. Legacy downstream helper names are a downstream compatibility concern and are not part of the neutral core contract. The full authoring contract — manifest, bootstrap, hooks, routes, views, assets, configuration ownership — lives in `plugins/README.md`; content authoring in `docs/content-authoring.md`; theme authoring in `themes/README.md`.

## Configuration-facing presentation

`site.name`, `site.slogan`, `site.language`, `site.base_url`, `site.favicon`, optional `site.logo_icon`, and optional `site.image` drive the base layout. `navigation` is a top-level list of `label`/`path` items for internal pages; an absolute `url` may be used instead for external links. The grouped `footer` section owns everything the footer renders: `text`/`credit`/`credit_url` for the powered-by line, `navigation` for footer links, `license` as an optional single `label` item with optional `path` or `url`, and `copyright` as an optional `owner`/`from`/`to` notice. `social_links` is a separate top-level list of external `url` profile links, each with a `label`, a validated `icon`, or both, rendered in the footer. Plugins can adjust these through `navigation.items`, `footer.navigation`, `footer.license`, `footer.copyright`, `footer.meta`, and `social.links`. Pages and resources still own their titles, descriptions, robots directives, and canonical paths.

## Testing

Core tests are standalone PHP scripts run recursively by `tests/run.php`. Core behavior tests live directly in `tests/`; plugin tests live in `tests/plugins/<plugin>/`. Test suites do not live inside runtime plugin directories: tests are verification infrastructure, not plugin behavior, and central ownership lets one runner enforce isolation, cleanup, reporting, and ordering. The portable suite uses no PHPUnit, Composer, database server, or network dependency. Static-core tests use no database; database-plugin coverage uses temporary SQLite data. Live MySQL/MariaDB integration activates only from explicit test-only configuration and uses temporary tables. Each test runs in its own process and reports a machine-readable summary line. This matches the static-first design and keeps core verification fast. Details live in `docs/testing.md`.
