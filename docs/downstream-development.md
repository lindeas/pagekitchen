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

## Ownership boundary

| Area                   | Owner      | Downstream rule                   |
|------------------------|------------|-----------------------------------|
| `app/`                 | upstream   | never edit downstream             |
| `scripts/`             | upstream   | keep product scripts separate     |
| `tests/`               | upstream   | keep product tests separate       |
| core config files      | upstream   | override through local config     |
| upstream plugins       | upstream   | enable/configure, do not edit     |
| upstream themes        | upstream   | override with product themes      |
| `content/`             | downstream | product-owned                     |
| `config/*.conf.php`    | downstream | product-owned and usually ignored |
| `config/redirects.php` | downstream | product-owned URL policy          |
| product plugins/themes | downstream | use distinct product names        |
| product public assets  | downstream | use product asset directories     |
| root project files     | downstream | merge upstream changes manually   |

Upstream plugin and theme directory names are reserved. Product extensions must use distinct names, preferably with a product-specific prefix such as `product-`.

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

Plugins own behavior. A plugin may register routes, hooks, filters, services, views, and public assets. Plugins are loaded only when listed in `plugins.enabled`.

Product plugins live in `plugins/<product-plugin>/` and use the normal plugin manifest and namespace conventions. They must not require edits to `app/` or core route tables.

See `plugins/README.md` for the plugin contract.

## Theme boundary

Themes own presentation. A theme may override core views and plugin views and may expose CSS, JavaScript, images, and fonts through the validated theme asset route. Behavior beyond presentation belongs in a companion plugin, not hidden inside templates.

Product themes live in `themes/<product-theme>/`. Active themes can override plugin templates below `views/plugins/<plugin>/`.

See `themes/README.md` for the theme contract.

## Extension assets

Theme and plugin assets stay in their source folders. PageKitchen serves them through `/assets/themes/<theme>/<path>` and `/assets/plugins/<plugin>/<path>`; no publish or file-sync step exists. Enabled plugin routes and `assets.styles`/`assets.scripts` filters decide which assets a page loads.

## Cross-product compatibility

Before changing a core API, plugin API, route contract, hook name, theme lookup rule, or configuration shape, check the change against every active downstream product. When local downstream checkouts are available, run their verification suites after updating.

A downstream failure does not automatically mean the upstream change is wrong. It does mean the migration impact must be understood and recorded before the downstream update is considered complete.
