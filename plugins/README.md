# PageKitchen plugins

Plugins own behavior. Themes own presentation. A plugin registers routes,
hooks, filters, views, and assets without touching core files, and ships a
neutral default presentation so its feature works and looks complete before
any theme knows it exists. Plugins are optional and are never required for a
static website.

Eight bundled plugins are the reference implementations. `breadcrumbs` is the
small complete example: one filter, one asset, no state. `contact` is the
full example: a route with a controller, services, views, configuration, and
private runtime state. `antispam` is the protection-service example: no routes
and no pages, a hook contract other plugins consume without coupling.
`database` is the infrastructure-service example: a lazy shared connection
contract with no schema and no bootstrap-time side effects. `auth` is the
identity-service example: optional authentication, shared feature sessions,
account provider filters, and route access integration without a database
dependency. `email` is the delivery-service example: transactional mail
behind the `email.send` contract with transport abstraction, a file-backed
retry spool, and the shared transactional template inventory. `users` is the
account-provider example: a database-backed mutable account store behind
public-safe service filters, owning its schema and migrations. `account` is
the lifecycle-consumer example: self-service registration with email
verification that composes the provider, delivery, and protection contracts
without coupling to any of their implementations.

## Authoring principles

The canonical statements live in `docs/architecture.md` under "Design principles". What they mean for plugin authors in practice:

- **A feature must be reachable out of the box.** Advertise plugin pages where visitors expect them — usually through `navigation.items` — but never duplicate entries the owner already configured, and never claim owner-curated space such as the footer unless the plugin's pages would otherwise be unreachable.
- **A feature must look complete out of the box.** Ship a neutral default stylesheet through `assets.styles`; themes enhance it, they are never a required implementation step. Keep defaults theme-neutral: colors `inherit`, emphasis through structure and weight — never muting a theme does not know to reset.
- **Behavior differences belong in the plugin's configuration.** Plugin configuration lives in the plugin's own file `config/plugins/<name>.conf.php`, never in the main config file. Secure behavior must be the code default: a deployment that never configures the plugin must still be safe.

## Directory layout

```
plugins/<name>/
    plugin.json         manifest — required
    bootstrap.php       registrations — runs when the plugin loads
    Controllers/        request handlers, PageKitchen\Plugins\<Name>\Controllers
    Services/           domain logic, PageKitchen\Plugins\<Name>\Services
    Views/              templates, overridable by themes
    assets/             css/js/images, served through the asset route
    scripts/            command-line tools the plugin ships
    database/           schema ownership: migrations/ and canonical schema.sql
    config.example.php  copy-paste starting point for config/plugins/<name>.conf.php
    README.md           what the plugin does and how to configure it
```

Every entry except `plugin.json`, `bootstrap.php`, and `README.md` is
optional — ship only what the plugin uses. `scripts/` is the one home for
CLI entry points, matching the repo-level `scripts/` name; the `bin/`
variant is retired. Plugin scripts read deployment configuration through
the kernel like any other tooling and honor `PAGEKITCHEN_ROOT`.

A plugin that owns tables keeps its timestamped SQL files in
`database/migrations/` and its canonical shape in `database/schema.sql` (or
the driver variants `schema.mysql.sql` / `schema.sqlite.sql`). The neutral
`scripts/migrate.php` tool discovers enabled plugins automatically; the full
contract lives in `docs/migrations.md`. Plugins without schema need no
`database/` directory at all.

The plugin name is lowercase kebab-case. Its namespace root is the same name
in PascalCase: `site-contact` → `PageKitchen\Plugins\SiteContact`. The first
namespace segment maps to the plugin directory; class autoloading does not
enable a plugin by itself. Naming detail lives in `docs/naming-conventions.md`.

## The manifest

```json
{
  "name": "example",
  "version": "1.0.0",
  "description": "What the plugin does",
  "requires": {
    "database": false,
    "auth": false,
    "plugins": []
  },
  "suggests": []
}
```

`requires` declares capabilities the plugin cannot work without. A plugin
that requires a capability the deployment has disabled is skipped — the
static core must never grow a hard database or auth dependency because a
plugin exists on disk. An unreadable or invalid manifest fails loudly
instead: silent partial plugin state is worse than no plugin.

`requires.plugins` names hard plugin dependencies. They load automatically
before the dependent — they do not need to be listed in `plugins.enabled` —
and the dependent is skipped when one of them cannot load. `suggests` is
informational only: it documents an optional integration for whoever reads
the manifest and has no effect on loading. A database-backed plugin normally
hard-requires the provider with `"plugins": ["database"]`; the provider's own
manifest carries the database capability requirement, so disabling that
capability skips the whole dependency chain.

## Plugin independence

Plugins are independent of each other and of core. A plugin must not
reference another plugin's classes or assume its presence unless the
relationship is declared in its manifest — and even then, optional
integration belongs behind hooks, not class references: fire a documented
filter and accept the pass-through default when nothing listens. The bundled
contracts are the reference pattern: `contact` fires the `antispam.*`
contract at its decision points and works unprotected when no antispam
plugin answers, and fires `email.send` for delivery and reports honestly
when no email provider answers; `antispam` and `email` implement their
contracts without knowing anything about contact.
Core files never mention a plugin by name either — integration points are
generic hooks, filters, and placeholders.

Plugins load when listed in `plugins.enabled` in configuration or pulled in
as declared hard dependencies. Presence in the `plugins/` directory means
nothing by itself:

```php
'plugins' => ['enabled' => ['example']],
```

## The bootstrap contract

`bootstrap.php` runs inside the plugin-loading phase of every request, and
also when CLI tooling loads plugins explicitly through
`$kernel->loadPlugins()` — there is no request in that context. It is
registration code, not application logic: register routes and filters, define
nothing that depends on the request having been routed yet. Heavy work
belongs in controllers and services that run only when their feature is
actually used — a plugin that costs every page load for a feature one page
uses is a tax on the whole site. Bootstrap must not start sessions, open
database connections, or mutate schema: CLI loading must stay side-effect-free,
and schema changes belong to explicit migration tooling with owner-specific
migration locations.

Hook and route registration is process-global in tests, CLI tools, and any
long-running PHP process. Core refuses to dispatch a route unless the owning
plugin is loaded for the current kernel, but hook callbacks receive no such
automatic isolation. Every plugin callback that uses a kernel must therefore
check `$kernel->plugins()?->isLoaded('<plugin>') === true` before acting.
This guard is part of the plugin boundary, not an optimization.

## Shared feature sessions

The static core never starts a session speculatively. A feature that truly
needs one must use `$kernel->session()` rather than choosing its own session
name, cookie path, or cookie flags. The returned object describes one neutral
installation-scoped session shared by features such as contact flashes,
antispam nonces, and authentication; calling `start()` is still the feature's
explicit decision. Features keep their data below their own session keys.
This contract prevents independent plugin cookie parameters from fragmenting
or erasing each other's state.

## The `pk_` API

Procedural helpers exposed to bootstraps, defined in `app/plugin-api.php`:

| Function                                                  | Purpose                       |
|-----------------------------------------------------------|-------------------------------|
| `pk_register_hook($hook, $callback)`                      | listen to an action event     |
| `pk_do_hook($hook, $context)`                             | dispatch an action event      |
| `pk_register_filter($hook, $callback)`                    | transform a filtered value    |
| `pk_apply_filter($hook, $value, $context)`                | apply a filter chain          |
| `pk_register_plugin_route($plugin, $prefix, $definition)` | own a URL prefix              |
| `pk_plugin_asset_path($plugin, $path)`                    | route path for a plugin asset |
| `pk_theme_asset_path($theme, $path)`                      | route path for a theme asset  |

Filters receive `(value, context)` and return the modified value. Listeners
receive `(context)` and return nothing. Context arrays carry what the hook
point offers; most front-end hooks offer `kernel` and `request`.

## Hook reference

### Actions

| Hook                    | When it fires                                  | Context   |
|-------------------------|------------------------------------------------|-----------|
| `kernel.plugins_loaded` | after plugins boot, before view data is shared | `manager` |
| `kernel.request`        | immediately before the router dispatches       | `request` |

### Filters — page furniture

All of these receive the configured value and may adjust it per request.
Context carries `kernel` and `request`.

| Hook                | Value                              | Controls                             |
|---------------------|------------------------------------|--------------------------------------|
| `site.metadata`     | `site` config array                | site name, slogan, branding metadata |
| `navigation.items`  | list of `label`/`path` items       | main navigation                      |
| `footer.navigation` | list of items                      | footer link row                      |
| `footer.license`    | single `label`/`path` item         | footer license link                  |
| `footer.copyright`  | `owner`/`from`/`to` array          | copyright notice                     |
| `footer.meta`       | `text`/`credit`/`credit_url` array | powered-by line                      |
| `social.links`      | list of external links             | footer social profiles               |

A plugin whose pages are user-facing should advertise them in
`navigation.items`. Never duplicate an entry the owner already configured:
check existing items for your path before appending. The contact plugin is
the reference pattern.

### Filters — assets

| Hook             | Value                        | Controls                         |
|------------------|------------------------------|----------------------------------|
| `assets.styles`  | list of internal asset paths | stylesheets loaded on every page |
| `assets.scripts` | list of internal asset paths | scripts loaded on every page     |

Both filters receive an empty list; theme assets are appended after all
plugin assets, because the theme is the final cascade layer and must win at
equal specificity. Entries are internal route paths built with
`pk_plugin_asset_path()`, never filesystem paths or URLs. Because they load
on every page, keep plugin assets small and neutral.

```php
pk_register_filter('assets.styles', static function (array $styles, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof \PageKitchen\Core\Kernel
        || $kernel->plugins()?->isLoaded('example') !== true) {
        return $styles;
    }
    $styles[] = pk_plugin_asset_path('example', 'assets/example.css');
    return $styles;
});
```

### Filters — services

| Hook                            | Value                    | Controls                 |
|---------------------------------|--------------------------|--------------------------|
| `database.connection`           | `PDO`/`null`             | shared lazy PDO          |
| `database.connection.pdo_class` | `PDO::class` or subclass | PDO implementation       |
| `auth.user`                     | user array/`null`        | current identity         |
| `auth.access`                   | decision array           | protected route decision |
| `auth.account.find`             | account/`null`           | username lookup          |
| `auth.account.find_id`          | account/`null`           | session revalidation     |

`database.connection` is a service contract rather than a page-rendering
hook. Call it only inside code paths that truly need a database, passing the
current kernel in context. When no provider is loaded the value stays `null`;
optional integrations must accept that pass-through result. Hard-dependent plugins
declare the database provider in `requires.plugins` instead of assuming it.
The connection is lazy: requesting it may connect and may throw, so static
rendering and bootstrap code must not call it speculatively.
`database.connection.pdo_class` is the construction-time seam for extensions
that need a constructor-compatible `PDO` subclass; because construction is
lazy, even a later-bootstrapped extension can register it before first use.

`auth.user` is the neutral identity contract. Call it only in code paths that
truly need identity, because an authentication provider may start a session to
answer it. `auth.access` is the decision refinement point core applies to
non-public plugin routes; features do not call it directly. The two account
lookup filters are extension seams for database-backed account providers. They
are internal authentication contracts, carry password hashes only inside the
server process, and must never be exposed as page output. The bundled `auth`
plugin README defines the normalized account shape and login lifecycle hooks.

### Filters — layout and security

| Hook                 | Value                        | Controls                       |
|----------------------|------------------------------|--------------------------------|
| `layout.breadcrumbs` | HTML string, initially empty | breadcrumb insertion point     |
| `security.headers`   | response header array        | CSP and other security headers |

`layout.breadcrumbs` is a deliberately unusual contract: core owns nothing
but the insertion point, and whichever extension provides the trail owns the
whole HTML string. The result is shared with templates as `$breadcrumbs`; the
layout never emits it, because the layout receives content as
already-rendered HTML and could never place the trail inside it. Page
templates echo `$breadcrumbs` where their design wants it.

`security.headers` exists so a feature that legitimately needs a wider
policy — an embedded third-party widget — can widen exactly what it
requires. Never use it to weaken a policy for convenience; the widening must
be as narrow as the feature allows.

## Plugin routes

```php
pk_register_plugin_route('contact', 'contact', [
    'methods' => ['GET', 'POST'],
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'];
        return (new ContactController($kernel))->handle($action);
    },
]);
```

A plugin owns everything below one first path segment — `contact` owns
`/contact`, `/contact/anything`. The first segment after the prefix is passed
to the dispatcher as `$action`; deeper segments arrive as
`$context['params']` and are the plugin's own input to validate. The
dispatcher must return a `PageKitchen\Core\Response`. Segments `assets` and
`resources` are reserved for core and cannot be registered.

The registry carries an `access` key defaulting to `public`. The only string
alternative is `authenticated`; role and redirect policy use the validated
array form documented in the bundled auth plugin README. Unknown strings or
array keys are rejected at registration instead of silently meaning “any
authenticated user”. Core enforces non-public routes through the neutral
`auth.user` and `auth.access` filters: with no authentication provider the
route denies cleanly rather than failing open. Plugins must use this central
contract instead of inventing plugin-local session checks.

A registered prefix also dispatches only when its owning plugin is loaded for
the current kernel. This matters in tests, CLI tooling, and long-running PHP
processes where registration is process-global: one kernel enabling a plugin
must not make its routes live in another kernel where the plugin is disabled.

Routing precedence across the whole application: configured redirects first,
exact routes second, registered plugin prefixes third, `{slug}` content
placeholders last. A plugin prefix therefore beats a content page that
happens to share its first segment — choose prefixes that cannot collide
with the site's content. A deliberate collision is the one exception: a
content page may sit at a plugin's address as the fallback shown while the
plugin is disabled, the way the shipped `contact` page yields to the contact
form. Extension features that read content by path — breadcrumbs, for one —
treat plugin-owned addresses as content-free for exactly this reason.

## Views

Controllers render plugin templates through `$kernel->view()->renderPlugin($plugin, $template, $data)`:

1. `themes/<active-theme>/views/plugins/<plugin>/<template>.php` — theme override wins
2. `plugins/<plugin>/Views/<template>.php` — the plugin's own default

Templates receive their data explicitly and must not read globals. The
kernel already shares `site`, `navigation`, the footer values, `url_for`,
`breadcrumbs`, and the extension asset lists into every view; a plugin view
additionally receives exactly what its controller passes. Plugin templates
that render a full page should wrap themselves in the base layout the same
way the contact controller does, so the page carries the site's furniture.
Plugins must not require or duplicate theme templates directly.

Theme overrides are full copies of the template, so they freeze the data
contract of the version they were copied from. When a plugin's controller
starts passing new data the override does not render, the feature silently
breaks in exactly the way a missing insertion point does: the page renders,
the behavior is gone. Overrides must be re-checked against the plugin's own
template at every upstream sync, and a submission-level smoke test beats a
page-load check because rendering alone does not reveal a stale contract.

## Assets

Public CSS, JavaScript, images, and fonts stay inside the plugin, normally
below `assets/`. They are served through the core route:

```text
/assets/plugins/<plugin-name>/<asset-path>
```

No copying into `public_html`. Only enabled plugins can serve assets. The
route validates the path and only exposes known browser asset types; it
cannot download PHP source or manifest files. Inside templates, build URLs
with `$url_for(pk_plugin_asset_path('name', 'assets/file.css'))`.

## Configuration ownership

A plugin's configuration lives in its own file, never in the main config.
The deployment file is `config/plugins/<name>.conf.php` — a PHP file
returning the plugin's section array, loaded under the top-level config key
named after the plugin. The plugin ships a `config.example.php` documenting
every key, and every key carries a secure code default so a deployment
without the file is still safe. The main `pagekitchen.conf.php` and its
example stay free of plugin sections; a same-named section there still
merges underneath the plugin file as a backward-compatible override path,
nothing more.

Core capability switches such as `database.enabled` and `auth.enabled` are a
separate contract: they tell the plugin manager whether a kind of optional
subsystem is permitted. They are not connection, delivery, or behavior
settings. Those service details always belong to the providing plugin's own
configuration file even when capability and plugin share the same top-level
name.

Private runtime state (spools, logs, throttle stores) belongs in private
storage: `data/` by default or an explicitly configured private absolute
path. It must never resolve inside `public_html`, including through a
symlink. The auth plugin's `AuthPaths` guard is the reference boundary
check; the email plugin's `EmailPaths` applies the same discipline to spool
and outbox directories.

## Operational state

When a plugin accumulates state a site owner or a future admin interface
must inspect — quarantined submissions, throttle counters, spool contents —
that state lives behind service read APIs, never only in files an interface
would have to parse. Write the read API when the state is born; retrofitting
means an admin UI has to reverse-engineer file formats.

Administrative pages plug in through the admin extension contract in
`docs/admin-extension.md`: plugin-owned route prefixes with role-protected
access declarations, panel registration through the `admin.panels` and
`admin.overview.sections` slot filters, and the standing rule that core
itself ships no admin UI.

## Testing

Plugin behavior belongs in standalone tests under
`tests/plugins/<plugin>/`. Tests are verification infrastructure rather than
runtime plugin code, so they do not live inside the plugin directory itself.
The contact test shows the full pattern: boot a fixture kernel in a temp tree,
symlink the plugin into it, and drive requests through `Kernel::handle`.
Injectable clocks and transports keep time-based and network-facing code
testable without network access. The test contract itself is in
`docs/testing.md`.

## Bundled plugins

- `contact` — optional public contact form with validation and configurable `mail` or development `file` delivery. Spam protection arrives through the antispam hook contract. See [contact/README.md](contact/README.md).
- `antispam` — layered anti-spam protection any form can use through its hook contract: single-use nonces, throttling, honeypot, content scoring with a quarantine log, optional captcha. See [antispam/README.md](antispam/README.md).
- `breadcrumbs` — Home › section › page trail derived from the URL hierarchy, with a theme-neutral default stylesheet. See [breadcrumbs/README.md](breadcrumbs/README.md).
- `database` — optional lazy PDO connection provider for database-backed plugins, with explicit SQLite/MySQL/MariaDB configuration and no schema of its own. See [database/README.md](database/README.md).
- `auth` — optional password authentication with configuration-backed or externally provided accounts, shared feature sessions, login throttling, and protected-route integration. See [auth/README.md](auth/README.md).
- `users` — optional database-backed account provider: mutable accounts with stable ids, roles, activation state, owned schema and migrations, safe account-management service filters, and operator provisioning. See [users/README.md](users/README.md).
