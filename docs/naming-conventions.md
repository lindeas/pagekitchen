# Naming conventions

These conventions apply to PageKitchen and may be adopted by downstream projects that use the shared core.

## PHP classes

- One class per file.
- Class names use `PascalCase`.
- File names exactly match class names: `PageController.php`, `PluginManager.php`.
- Namespace-oriented directories use `PascalCase` and mirror namespaces:
  - `app/Core/PluginManager.php` → `PageKitchen\Core\PluginManager`
  - `app/Controllers/PageController.php` → `PageKitchen\Controllers\PageController`
  - `plugins/contact/Controllers/ContactController.php` → `PageKitchen\Plugins\Contact\Controllers\ContactController`
- Plugin namespace roots use the plugin name in `PascalCase`; the matching directory uses lowercase kebab-case. Multi-word plugin names therefore differ only in capitalization and separators, for example `SiteContact` → `site-contact`.
- Downstream product plugins and themes should use distinct product prefixes so they cannot collide with upstream-owned plugin or theme directories when a downstream copy is updated.
- Interfaces end in `Interface` where the distinction is useful.
- Abstract classes start with `Abstract` only when the abstraction itself is the primary concept.

## Non-class PHP files

- Use lowercase kebab-case: `generate-sitemap.php`, `plugin-api.php`.
- Configuration files may use dotted lowercase names where already established: `pagekitchen.conf.php`.
- Views use lowercase kebab-case: `page.php`, `resource-list.php`.
- CLI scripts use lowercase kebab-case.

## Content, assets, and docs

- Markdown content uses lowercase kebab-case.
- CSS/JavaScript/asset files use lowercase kebab-case unless preserving a third-party upstream file name.
- Project docs use lowercase kebab-case, except conventional uppercase root files such as `README.md`, `LICENSE`, `NOTICE`, and `AGENTS.md`.

## Database and migrations

- Tables use lowercase snake_case.
- Columns use lowercase snake_case.
- Migration files use timestamped lowercase snake_case descriptions.

## Test fixtures

Fixture plugins and test-only files should use the same conventions and must not introduce an alternate naming style.

## Rationale

Class filenames follow PSR-4-style expectations and are predictable on case-sensitive filesystems. PageKitchen uses its own small autoloader and does not require Composer. Lowercase kebab-case for procedural files avoids confusion with classes and remains portable across platforms.
