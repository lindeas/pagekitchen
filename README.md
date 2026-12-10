# PageKitchen

PageKitchen is a lightweight, static-first PHP foundation for websites and web applications.

It is designed to run a basic public website without SQLite, a database server, sessions, authentication, or plugins. Optional database, authentication, plugin, and administrative layers can be added by downstream applications.

## Current state

The initial kernel now includes:

- path-based routing
- explicit MVC structure (`Controllers`, `Views`, core services)
- file-backed Markdown content with frontmatter
- theme-aware view resolution
- neutral security headers
- hooks/filters
- method-aware routing
- capability-aware plugin loading
- dynamic sitemap and robots endpoints
- neutral placeholder content

## Quick start

```bash
php -S localhost:8000 -t public_html scripts/router.php
```

Then open `http://localhost:8000`.

SEO endpoints are available at `/sitemap.xml` and `/robots.txt`.

Copy and edit local configuration when needed:

```bash
cp config/pagekitchen.conf.php.example config/pagekitchen.conf.php
```

## Architecture

See:

- [docs/architecture.md](docs/architecture.md)
- [docs/extraction-manifest.md](docs/extraction-manifest.md)
- [docs/retrofit-totalmeet.md](docs/retrofit-totalmeet.md)

## License

PageKitchen is licensed under the GNU General Public License, version 2 or, at your option, any later version.

SPDX-License-Identifier: `GPL-2.0-or-later`

See [LICENSE](LICENSE), [NOTICE](NOTICE), [COMMERCIAL-LICENSING.md](COMMERCIAL-LICENSING.md), and [THIRD-PARTY-LICENSES.md](THIRD-PARTY-LICENSES.md).
