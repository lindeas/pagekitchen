# Downstream development

PageKitchen is the upstream core. Custom sites and applications are downstream products. Downstream products may be private, proprietary, or SaaS-only; upstream remains neutral FLOSS code.

## Repository model

A downstream repository may start as a clone or copy of PageKitchen so deployment stays simple. The product then changes only downstream-owned areas:

- configuration and redirects;
- Markdown content;
- product themes;
- product plugins;
- product public assets;
- product documentation and tests outside upstream-owned paths.

The full-copy model is allowed because it is easy to run. Its cost is discipline: upstream owns core files, and upstream wins every core conflict when a downstream copy is updated.

## Setting up a new downstream site

The exact command sequence, using `mysite` as the example product name. The product repository must exist on the git host first — create it empty, with no initial commit, or the first push meets unrelated history.

```bash
# 1. Clone upstream into a directory named after the product.
git clone <pagekitchen-repo-url> mysite
cd mysite

# 2. Point the remotes the right way: upstream is the core, origin is the
#    product repo. Shared history with upstream is what makes later merges
#    work, so keep every commit — never reinitialize the repository.
git remote rename origin upstream
git remote add origin <product-repo-url>

# 3. Create the local configuration. It is gitignored even downstream,
#    because it carries per-deployment secrets and addresses.
cp config/pagekitchen.conf.php.example config/pagekitchen.conf.php
```

Then edit `config/pagekitchen.conf.php` — at minimum the site name, slogan, and `base_url` — and replace the demo content in `content/` with the product's own pages. Optional pieces, as needed:

```bash
# Plugin configuration, one file per plugin, only for the plugins you enable.
cp plugins/contact/config.example.php config/plugins/contact.conf.php
cp plugins/antispam/config.example.php config/plugins/antispam.conf.php
cp plugins/database/config.example.php config/plugins/database.conf.php
cp plugins/auth/config.example.php config/plugins/auth.conf.php

# The sync tooling, renamed after the deployment — the scripts derive the
# product name from their file name, so the rename is functional, not cosmetic.
cp docs/downstream-sync.sh.example mysite-sync.sh
cp docs/downstream-sync-local.sh.example mysite-sync-local.sh
cp docs/downstream-overlay-core.sh.example mysite-overlay-core.sh
chmod +x mysite-sync.sh mysite-sync-local.sh mysite-overlay-core.sh
cp docs/downstream-sync.md docs/mysite-sync.md
```

The database plugin additionally needs `'database' => ['enabled' => true]` in the main configuration and an existing SQLite file or server database before any feature asks for a connection; see `plugins/database/README.md`. The authentication plugin likewise needs `'auth' => ['enabled' => true]`; its account configuration or external provider plugin must exist before anyone can log in, but no database is required by the neutral provider itself.

Edit `docs/mysite-sync.md` to replace the remote placeholders. Verify before the first push:

```bash
php tests/run.php
php -S localhost:8000 -t public_html scripts/router.php   # then open http://localhost:8000
```

Commit the product changes and push everything — the full upstream history plus the product work:

```bash
git add -A
git commit -m "Initial product setup"
git push -u origin main
```

From here the routine is the documented sync: `docs/mysite-sync.md` and the scripts.

## Ownership boundary

| Area                   | Owner      | Downstream rule                     |
|------------------------|------------|-------------------------------------|
| `app/`                 | upstream   | never edit downstream               |
| `scripts/`             | upstream   | keep product scripts separate       |
| `tests/`               | upstream   | keep product tests separate         |
| core config files      | upstream   | override through local config       |
| upstream plugins       | upstream   | enable/configure, do not edit       |
| upstream themes        | upstream   | override with product themes        |
| `content/`             | downstream | product-owned                       |
| `config/*.conf.php`    | downstream | product-owned and usually ignored   |
| `config/redirects.php` | downstream | product-owned URL policy            |
| `database/`            | downstream | product-owned schema and migrations |
| product plugins/themes | downstream | use distinct product names          |
| product public assets  | downstream | use product asset directories       |
| root project files     | downstream | merge upstream changes manually     |

Upstream plugin and theme directory names are reserved. Product extensions must use distinct names, preferably with a product-specific prefix such as `product-`.

## Product tests

`tests/` is upstream-owned and mirrored on sync, so product verification lives in a product-prefixed directory such as `<product>-tests/` with its own small runner following the upstream contract: one process per test file, one `Results: N passed, M failed` line each. Product tests guard the surface upstream cannot know about: theme override contracts against upstream plugin templates, product content rules, product plugins. Wire the product runner into the sync script next to the upstream suite so a failing product test blocks the push; tests that are not run automatically will not be run at all.

The boundary deciding where a test belongs: a test that describes how the engine should behave for anyone belongs upstream in `tests/`; a test that becomes meaningless when the product repository is deleted belongs in the product test directory. When a product test failure reveals a generic engine gap rather than a product mistake, the engine-level test is added upstream as well, per the upstream-first rule: the upstream test prevents the regression everywhere, and the product test remains as the integration guard.

For the day-to-day pull/merge/push procedure, copy `docs/downstream-sync.md` into the downstream repository and adapt its remote names. It covers remote setup, the routine upgrade, and the conflict playbook.

## Upstream-first rule

Every generic core change must be made in PageKitchen first:

1. Implement the change in the upstream repository.
2. Add upstream tests and documentation.
3. Verify upstream.
4. Commit upstream.
5. Merge the reviewed upstream change into downstream.
6. Verify the downstream product.

Do not commit downstream-only changes inside upstream-owned paths. If an emergency downstream patch is ever needed, treat it as temporary, move it upstream immediately, and then update the downstream copy from upstream.

Generic behavior must not be copied from downstream into upstream without review. Product-specific behavior must not move upstream merely because it is useful to that product.

## Plugin boundary

Plugins own behavior. A plugin may register routes, hooks, filters, services, views, and public assets. Plugins load when listed in `plugins.enabled`; hard dependencies declared in `requires.plugins` load automatically ahead of the dependent.

Product plugins live in `plugins/<product-plugin>/` and use the normal plugin manifest and namespace conventions. They must not require edits to `app/` or core route tables.

See `plugins/README.md` for the plugin contract.

## Theme boundary

Themes own presentation. A theme may override core views and plugin views and may expose CSS, JavaScript, images, and fonts through the validated theme asset route. Behavior beyond presentation belongs in a companion plugin, not hidden inside templates.

Product themes live in `themes/<product-theme>/`. Active themes can override plugin templates below `views/plugins/<plugin>/`. An override is a copy of the plugin template's data contract at one point in time: when upstream changes what a controller passes, stale overrides keep rendering while the feature quietly breaks. Re-check every override against the plugin's own template at each sync, and verify behavior with a real submission or interaction, not a page load.

See `themes/README.md` for the theme contract.

## Extension assets

Theme and plugin assets stay in their source folders. PageKitchen serves them through `/assets/themes/<theme>/<path>` and `/assets/plugins/<plugin>/<path>`; no publish or file-sync step exists. Enabled plugin routes and `assets.styles`/`assets.scripts` filters decide which assets a page loads.

## Cross-product compatibility

Before changing a core API, plugin API, route contract, hook name, theme lookup rule, or configuration shape, check the change against every active downstream product. When local downstream checkouts are available, run their verification suites after updating.

A downstream failure does not automatically mean the upstream change is wrong. It does mean the migration impact must be understood and recorded before the downstream update is considered complete.
