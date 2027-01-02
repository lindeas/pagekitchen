# PageKitchen

![PageKitchen logo](public_html/assets/logo.svg)

PageKitchen is a lightweight, static-first PHP foundation for websites and web applications.

It is designed to run a basic public website without SQLite, a database server, sessions, authentication, or plugins. Optional database, authentication, plugin, and administrative layers can be added by downstream applications.

## Current state

The initial kernel now includes:

- query-compatible routing with optional clean-path mode
- explicit MVC structure (`Controllers`, `Views`, core services)
- file-backed Markdown content with frontmatter
- theme-aware view resolution, including theme overrides for plugin templates
- neutral security headers
- hooks and filters
- method-aware routing
- capability-aware plugin loading
- routed theme/plugin asset serving
- optional contact-form plugin with delivery through the neutral mail contract
- optional antispam plugin with layered, database-free submission protection
- optional email plugin with transport abstraction and a retrying delivery spool
- optional database plugin with lazy shared PDO connections
- optional authentication plugin with hardened shared sessions and no database dependency
- optional users plugin providing database-backed accounts to authentication
- optional breadcrumbs plugin building path-based trails from content titles
- dynamic sitemap and robots endpoints
- bundled documentation and starter content
- fast standalone core smoke tests

## Downstream products

PageKitchen is the neutral upstream core. Product repositories build on it through downstream configuration, content, themes, and plugins. Core changes are upstream-first; downstream updates are coordinated through the documented workflow rather than an automatic file-sync system. The operating contract is documented in [docs/downstream-development.md](docs/downstream-development.md).

## Quick start

```bash
php -S localhost:8000 -t public_html scripts/router.php
```

Then open `http://localhost:8000`. The default query route mode uses URLs such as `http://localhost:8000/?page=about` and does not require rewrite rules.

SEO endpoints are available at `?page=sitemap.xml` and `?page=robots.txt`; in optional path mode they are `/sitemap.xml` and `/robots.txt`.

Copy and edit local configuration when needed:

```bash
cp config/pagekitchen.conf.php.example config/pagekitchen.conf.php
```

The contact page is optional and is enabled through the bundled contact plugin; see [plugins/contact/README.md](plugins/contact/README.md). Transactional mail delivery is the email plugin's neutral contract; see [plugins/email/README.md](plugins/email/README.md). Database-backed extensions can use the optional database plugin; see [plugins/database/README.md](plugins/database/README.md). Password authentication is optional and database-independent; see [plugins/auth/README.md](plugins/auth/README.md).

## Testing

```bash
php tests/run.php
```

The suite uses standalone PHP test scripts and does not require PHPUnit,
Composer, a database server, or network access. Static-core tests need no
database; the database plugin coverage uses temporary SQLite data and
therefore needs `pdo_sqlite`. Live MySQL/MariaDB checks activate automatically
when test-only access is configured. See [docs/testing.md](docs/testing.md).

## Documentation

- [docs/architecture.md](docs/architecture.md) — design principles and layers
- [docs/admin-extension.md](docs/admin-extension.md) — the admin extension contract for plugin administration surfaces
- [plugins/README.md](plugins/README.md) — writing plugins: manifest, hooks, routes, views
- [docs/content-authoring.md](docs/content-authoring.md) — pages, resources, frontmatter, Markdown
- [themes/README.md](themes/README.md) — writing themes: overrides, assets, template data
- [docs/deployment.md](docs/deployment.md) — running a site in production
- [docs/downstream-development.md](docs/downstream-development.md) — the upstream/downstream contract
- [docs/testing.md](docs/testing.md) — test conventions
- [docs/versioning.md](docs/versioning.md) — version scheme, bump rules, release procedure

## License

PageKitchen is licensed under the GNU General Public License, version 2 or, at your option, any later version.

SPDX-License-Identifier: `GPL-2.0-or-later`

See [LICENSE](LICENSE), [NOTICE](NOTICE), [COMMERCIAL-LICENSING.md](COMMERCIAL-LICENSING.md), and [THIRD-PARTY-LICENSES.md](THIRD-PARTY-LICENSES.md).
