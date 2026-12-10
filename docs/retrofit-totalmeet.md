# Retrofitting TotalMeet onto PageKitchen

Living document. Update it whenever PageKitchen architecture, naming, APIs, configuration, routing, schemas, or plugin contracts change.

## Compatibility-first extraction rule

The existing TotalMeet codebase is working production code. PageKitchen extraction must prefer adapting proven TotalMeet behavior over reinventing it. Improvements are allowed during migration, but drastic API or deployment changes require a demonstrated need and must be recorded here with their downstream consequences. PageKitchen must not become so incompatible that existing TotalMeet features cannot be restored during retrofit.

Basic deployment must remain consistent with the legacy model: exposing `public_html` as a web root or subdirectory is sufficient according to configuration. Server-specific rewrite configuration may add prettier URLs but must not be required for baseline operation.

## Goal

TotalMeet should eventually consume PageKitchen as its neutral core and retain only product-specific features as downstream plugins, configuration, themes, content, and schema extensions.

## MVC rename contract

The legacy codebase used these names differently:

| Legacy name      | Actual role       | PageKitchen name         |
|------------------|-------------------|--------------------------|
| `app/pages`      | request handlers  | `app/Controllers`        |
| `app/templates`  | HTML rendering    | `app/Views`              |
| `app/classes`    | domain logic/data | `app/Models` or services |

Do not carry the old names into PageKitchen. During retrofit, move TotalMeet request handlers to controllers, templates to views, and domain classes to models/services according to responsibility.

## Current PageKitchen baseline

- Static-first kernel: no database, session, auth, or migration is required for public content.
- Query-compatible routing is the baseline: `?page=about` and nested values such as `?page=resources/example` work without rewrite rules.
- Clean path routing such as `/about` is optional path mode and requires rewrite support.
- Compatibility work for the full legacy `?page=x&action=y` controller mapping remains a required retrofit task.
- Views receive explicit data; legacy `extract($GLOBALS)` behavior must not be reintroduced.
- Hooks are synchronous actions/filters.
- Content is file-backed Markdown with frontmatter.
- Core security headers are product-neutral and hook-extensible.
- Core tests use standalone PHP scripts rather than adding a PHPUnit or Composer dependency.

## Required TotalMeet retrofit tracks

### 1. Bootstrap and configuration

- Replace `totalmeet.conf.php` assumptions with neutral PageKitchen configuration plus a TotalMeet downstream overlay.
- Keep secrets out of the repository and out of PageKitchen.
- Split immutable deployment configuration from mutable runtime settings.
- Map legacy keys explicitly; do not rely on silent fallback chains.

### 2. Routing

- Introduce a PageKitchen compatibility router for legacy `?page=x&action=y` URLs.
- Move billing/payment authentication exceptions out of core and into billing plugins.
- Move `?room=` normalization into the meetings/Jitsi downstream integration.
- Add canonical redirects from legacy URLs to clean URLs where practical.

### 3. MVC migration

- Convert `app/pages/*.php` into controller classes with explicit dependencies.
- Convert `app/templates/*.php` into views receiving explicit data.
- Split `app/classes` into models, services, and infrastructure adapters.
- Remove hidden global dependencies incrementally; document any temporary legacy bridge here before introducing it.

### 4. Database and migrations

- Define the core schema owned by PageKitchen.
- Move tenant, billing, meeting, contacts, calls, booking, and plugin tables into downstream migration ownership.
- Make plugin migrations explicit and transactional; no implicit schema mutation during plugin bootstrap.
- Preserve existing migration history mapping so live TotalMeet installs can upgrade without re-running completed migrations.

### 5. Authentication and sessions

- Retain the hardened session concepts: stable install-specific names, secure cookies, fingerprinting, timeout, remember-me, 2FA pending flow.
- Replace hardcoded user ID semantics (`1` superuser, `2` demo) with explicit rights.
- Move tenant selection/provisioning out of PageKitchen auth into TotalMeet plugins.

### 6. Security middleware

- Move webhook CSRF exemptions to owning downstream plugins through a generic exemption hook.
- Move Jitsi media/iframe CSP and Permissions-Policy rules into the Jitsi plugin through capability hooks.
- Preserve nonce-based CSP, strict asset path validation, rate limiting, and prepared-statement practices.

### 7. Plugins

Initial PageKitchen plugins: `register`, `notifications`, `email`, `logs`.

Retrofit requirements:

- Remove tenant columns/scopes or generalize ownership metadata.
- Remove product copy and hardcoded `totalmeet` paths.
- Declare plugin capabilities such as database/auth requirements.
- Store mutable plugin settings outside source-controlled `plugin.json` files.

### 8. Themes and views

- Extract neutral theme machinery into PageKitchen.
- Move TotalMeet navigation, menus, dashboard links, branding, meeting assets, and tenant footer branding downstream.
- Replace global-dependent templates with explicit view-data contracts.
- Keep downstream legacy templates only behind a documented temporary compatibility layer.

### 9. Content and branding

- Never migrate TotalMeet marketing copy, domains, logos, legal copy, or static landing HTML into PageKitchen.
- Recreate them as TotalMeet downstream content/configuration.
- Keep PageKitchen placeholders neutral.

### 10. Operational tooling

Retrofit cron, backup, maintenance, migration, deployment, and diagnostics only after static-first boot is stable. Remove TotalMeet naming from core commands and use downstream configuration for paths, database names, retention, and schedules.

## Retrofit constraints

- PageKitchen core must remain GPL-compatible, neutral, and free of proprietary TotalMeet behavior.
- TotalMeet-specific behavior must be expressed through configuration, hooks, plugins, downstream views, or downstream schema.
- Do not reintroduce database-first bootstrapping.
- Do not reintroduce runtime writes into source-controlled plugin manifests.
- Do not weaken CSP/CSRF/session protections while adapting legacy behavior.

## Public document-root decision

PageKitchen keeps the legacy `public_html/` document-root name instead of renaming it to `public/`. The newer name is common in framework-oriented projects, but keeping `public_html/` avoids unnecessary downstream breakage in TotalMeet/Jilo deployment documentation, scripts, server configuration, and developer muscle memory. There is no functional benefit sufficient to justify a rename during retrofit.

## Naming and file-layout retrofit decision

PageKitchen uses the naming rules in `docs/naming-conventions.md`:

- PHP class files are `PascalCase.php` and match their class names.
- Namespace directories are `PascalCase` and PSR-4-compatible.
- Procedural scripts, views, content, assets, and migrations use lowercase kebab-case or snake_case as documented.

TotalMeet/Jilo retrofit work must rename files while preserving behavior. This will break direct includes that rely on legacy lowercase paths, so migration must use a mechanical mapping and a temporary downstream include bridge only when unavoidable. New code must reference the PSR-4 names directly; do not make PageKitchen depend on legacy filenames.

## Plugin and routing contract added

The core now has method-aware routes, a `PluginManager`, a `PluginRouteRegistry`, and namespaced procedural helpers prefixed with `pk_` for bootstrap-time integration. This affects TotalMeet in these ways:

- legacy `register_hook`, `do_hook`, and `register_plugin_route_prefix` cannot simply be assumed forever;
- downstream migration needs either plugin rewrites to `pk_*`/namespaced APIs or a deliberately temporary compatibility bridge;
- route handlers must declare methods instead of inspecting every request inside a GET-accessible controller;
- plugin route dispatch receives structured action/params/request context;
- collection routes such as `/resources/{slug}` are first-class path routes rather than query-string actions;
- nested paths such as `/services/example` are valid content slugs; plugin prefixes resolve before the content catch-all, so downstream plugin routes cannot be shadowed by nested pages;
- plugins are skipped when required capabilities such as database/auth are disabled;
- query-compatible routing is part of the core baseline because legacy deployment does not require rewrite rules; pretty path routing is an optional mode rather than a hard dependency;
- root-relative configured redirects are treated as internal application paths and generated through the active routing mode, so query-mode deployments must not emit rewrite-dependent clean URLs.

## Open retrofit decisions

- Exact repository consumption/synchronization mechanism for TotalMeet.
- Whether the complete legacy `?page=x&action=y` controller mapping becomes a core compatibility adapter or a TotalMeet plugin.
- Final migration-history mapping format.
- How long legacy globals need a downstream compatibility bridge.

## Change log

- Initial document created with the static-first PageKitchen skeleton.
- Naming convention locked and documented; future downstream retrofit must use PSR-4-style class filenames and lowercase procedural filenames.
- Method-aware routing, plugin manager, plugin route registry, and `pk_*` plugin bootstrap API added; TotalMeet hook/route compatibility must be planned rather than copied silently.
- MVC naming fixed: controllers under `app/Controllers`, views under `app/Views`, future domain/data code under `app/Models` or `app/Services`; legacy `pages/templates/classes` names must not be copied forward.
- Query-compatible routing became the baseline to preserve the legacy Apache/nginx deployment model; clean path URLs are optional and must not be required for basic operation.
- Lightweight standalone core tests were adopted instead of requiring PHPUnit or Composer; downstream applications may keep richer test tooling, but PageKitchen core verification must remain dependency-free.
- Internal redirect generation was corrected to respect query routing and subdirectory base paths; TotalMeet redirect migration must preserve this behavior.
