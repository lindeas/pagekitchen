# Deployment

PageKitchen is static-first and only requires PHP 8.1+. In the default query route mode, no rewrite rules are required: exposing `public_html` as a document root or subdirectory is sufficient. Front-controller rewrites are optional and only needed when `routing.mode` is set to `path`.

## PHP built-in server

```bash
php -S localhost:8000 -t public_html scripts/router.php
```

## Apache

`public_html/.htaccess` contains a minimal optional front-controller rewrite for `path` route mode. It is not needed in the default `query` route mode. Point the virtual host document root at `public_html/` or expose it through a symlink/alias.

Debian's default Apache configuration often has `AllowOverride None` for `/var/www/`; in that case `.htaccess` is ignored. Query-mode URLs still work, but pretty path URLs do not. To enable path mode, either enable overrides for the deploy path or put the rewrite rules in the virtual host. Example for a symlinked subdirectory deployment:

```apache
<Directory /var/www/html/pagekitchen>
    AllowOverride All
</Directory>
```

Equivalent server-level alternative:

```apache
<Directory /var/www/html/pagekitchen>
    RewriteEngine On
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^ index.php [L]
</Directory>
```

## Nginx

Query route mode needs only ordinary PHP execution. The `try_files` fallback shown here is optional and is needed only for path route mode:

```nginx
root /srv/pagekitchen/public_html;
index index.php;

location / {
    # Optional; required only when routing.mode is path.
    try_files $uri /index.php$is_args$args;
}

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

Set `site.base_url` in `config/pagekitchen.conf.php`. `/sitemap.xml` and `/robots.txt` are then generated dynamically. `scripts/generate-sitemap.php` is optional for deliberate static exports.

Site presentation is also configuration-driven: `site.name`, `site.slogan`, `site.language`, `site.favicon`, optional `site.logo_icon`, and optional `site.image` feed the base layout, while the top-level `navigation` and `social_links` settings plus the grouped `footer` section (`text`, `credit`, `credit_url`, `navigation`, `license`, `copyright`) control header links, external profile links, and everything the footer renders. Navigation entries use `path` for internal pages or an absolute `url` for external links; social entries always require an absolute `http` or `https` URL plus a `label`, a validated local `icon`, or both. Content frontmatter may override page-specific SEO fields such as `title`, `seo_title`, `description`, `robots`, `status`, `image`, and `og_type`.

## Theme and plugin assets

Theme and plugin assets stay in their source folders and are served by PageKitchen through `/assets/themes/<theme>/<path>` and `/assets/plugins/<plugin>/<path>`. No publishing step is required. Plugin assets are available only while the plugin is enabled, and the route only serves known browser asset types.

## Database plugin deployment

Database-backed extensions are optional. The static site needs neither SQLite nor a database server. When a feature needs the bundled database provider, enable the core capability with `'database' => ['enabled' => true]`, copy `plugins/database/config.example.php` to `config/plugins/database.conf.php`, and configure the connection there. SQLite files must already exist and live outside `public_html`; create the initial empty file explicitly during provisioning because the plugin never creates a missing database file during a web request. Features that write also need the file and its directory writable by PHP because SQLite creates journal files beside the database. MySQL/MariaDB use the `pdo_mysql` extension. See `plugins/database/README.md` for the access and schema-ownership contract.

Schema is never created during a web request. After enabling database-backed plugins, install or upgrade the schema explicitly with `php scripts/migrate.php --apply` — fresh databases bootstrap from the canonical schemas, existing ones upgrade through the migration files — and re-run it on every update that ships schema changes. `--status` shows pending, applied, failed, and drifted files per owner. The full operator contract, including failure recovery with `--resolve` and adoption of pre-existing databases with `--baseline`, lives in `docs/migrations.md`.

### SQLite file ownership in production

A SQLite deployment always has two writers: the web server (logins, account changes, every runtime write) and the shell operator (migrations, provisioning, maintenance scripts). Both must be able to write the database file *and* its directory, because SQLite creates journal files beside the database during every write transaction. A file owned by one of them alone locks the other out with a read-only-database or permission error, and the failure surfaces only when the excluded side first writes — which is the worst possible time to discover it.

The standard arrangement is a shared group: put both the web server user and the operator account in one group (the web server's own group usually works), then make the directory and file group-writable:

```bash
sudo chmod g+w data
touch data/pagekitchen.sqlite
chgrp www-data data/pagekitchen.sqlite   # use the web server's group
chmod g+w data/pagekitchen.sqlite
```

Operators who prefer not to share a group can instead run the CLI as the web server user (`sudo -u www-data php scripts/migrate.php --apply`), which keeps single-owner semantics; pick one arrangement and use it consistently, because alternating owners without group access recreates the lockout. MariaDB and MySQL deployments never face this problem — the server owns the storage and every client connects over the network — which is one reason to prefer them when several operator accounts or automation writers share a database.

## Email spool ownership and cron

The email plugin's retry spool has the same two-writer shape as SQLite: the web server writes entries when sends fail and drains a few opportunistically on successful sends, while the cron worker (`php plugins/email/scripts/spool-drain.php`) retries the rest. Run the cron job as the web server user — the single-owner arrangement from the SQLite section — or share a group exactly as documented there. A root-run cron that claims entries creates files the web process cannot write, and the failure surfaces as spooled mail that web-side drains can no longer touch. See `plugins/email/README.md` for the worker contract, dead letters, and the `--stats` inspection mode.

## Authentication plugin deployment

Password authentication is optional and database-independent. The static site does not start an authentication session. When a feature needs the bundled provider, enable the core capability with `'auth' => ['enabled' => true]`, enable `auth` in `plugins.enabled`, copy `plugins/auth/config.example.php` to `config/plugins/auth.conf.php`, and configure accounts or an external account-provider plugin there. Configuration-managed accounts store password hashes only, never plain passwords. Login throttling writes below `data/`, so that directory must be writable by the web server while remaining outside `public_html`. See `plugins/auth/README.md` for the account, session, hook, and protected-route contract.

## Users plugin deployment

Database-backed accounts are optional. When a feature needs them, enable the database capability and connection first, then list `users` in `plugins.enabled`, apply migrations, and provision the initial administrator with `php plugins/users/scripts/users.php create-admin --username=<name>`. The command prompts for the password interactively; never pass passwords as command arguments. `set-password` on the same CLI is the account-recovery path. See `plugins/users/README.md` for the account shape, service filters, and provider integration contract.

## Contact plugin deployment

The contact page is supplied by the optional `contact` plugin rather than the static core. Enable `contact` in `plugins.enabled` and configure delivery in `config/plugins/contact.conf.php` — the plugin ships `config.example.php` as the template. Use `mail` only when the host has working outgoing mail through PHP; otherwise use `file` during development and inspect the configured spool directory. The default spool below `data/` is runtime data and is ignored by git.

Production forms should also enable the `antispam` plugin; without it the form delivers completely unprotected. Its configuration lives in `config/plugins/antispam.conf.php` and needs nothing to start — the code defaults are secure. A deployment behind a reverse proxy or CDN must configure the core trusted-proxy list described below or the per-IP throttle keys on one shared proxy address. The throttle and quarantine stores also live below `data/`, so the directory must be writable by the web server; the quarantine log is the review trail for rejected spam and is worth a look after tuning thresholds. See `plugins/antispam/README.md` for the exact configuration shape.

## Reverse proxy deployments

A site behind a reverse proxy, load balancer, or CDN sees every request arrive from the proxy's address. Client-supplied `X-Forwarded-*` headers then carry the real client, but they are just as easily supplied by an attacker talking to the site directly, so PageKitchen ignores them entirely unless the direct peer is trusted. The trust decision is one core configuration key:

```php
'request' => ['trusted_proxies' => ['10.0.0.2', '2001:db8:1::1']],
```

List exactly the addresses or CIDR ranges of the proxies in front of the site — no more. One proxy means its exact addresses; use a range only for a genuinely dynamic pool, sized to the pool. Requests arriving through a trusted peer resolve the real client by walking the forwarded chain right-to-left to the first non-trusted hop, and a trusted `X-Forwarded-Proto: https` counts toward secure-cookie decisions. Every consumer shares this one resolution: login and form throttling, failure audit data, access lists, and session transport security, so the features can never disagree about who the client is. Leaving the list empty is always safe — the worst outcome behind a proxy is that throttles key on the shared proxy address — but listing a proxy that is not actually in front, or a range wider than the proxy's real addresses, lets direct clients spoof their identity past every throttle and audit trail. A malformed chain entry ends the walk at the direct peer, so garbled headers degrade to the conservative answer.

The standardized RFC 7239 `Forwarded` header is not consulted yet; the de-facto `X-Forwarded-For` and `X-Forwarded-Proto` pair covers current proxy software.
Revisit: honor RFC 7239 `Forwarded` when a deployment actually fronts the site with a proxy that emits only the standardized header.

## Web-server neutrality rule

PageKitchen must not depend on a particular web server or on rewrite support for basic operation. The default route mode is query-compatible URLs such as:

```text
/?page=about
/pagekitchen/?page=about
```

Those URLs work when `public_html` is exposed directly as a document root or through a subdirectory symlink/alias. Pretty path URLs such as `/about` are an optional enhancement and may be enabled only when the server configuration provides front-controller rewrites.

Core public assets such as `base.css` and the icons remain ordinary files below `public_html`. Theme and plugin assets use the validated extension-asset routes and must not be copied into `public_html`.
