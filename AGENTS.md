# PageKitchen agent notes

- Keep PageKitchen static-first: a basic website must run without SQLite, MariaDB, sessions, auth, or plugins.
- Use MVC naming consistently: `app/Controllers`, `app/Views`, `app/Models`/`app/Services`.
- Views receive explicit data; do not use `extract($GLOBALS)` or hidden globals.
- Keep downstream product-specific behavior out of core. Use hooks, plugins, themes, and downstream configuration.
- Record downstream migration impact in private documentation supplied by the downstream maintainer; do not publish private migration notes in this repository.
- Do not copy secrets, runtime data, uploads, live config, or proprietary plugins/content from reference implementations.
- Verify PHP changes with `php tests/run.php` and `find app plugins public_html scripts tests config -name '*.php' -print0 | xargs -0 -n1 php -l`.

- Follow `docs/naming-conventions.md`: PHP class files use PascalCase matching class names; procedural files, views, scripts, and content use lowercase kebab-case unless documented otherwise.

## Operating rules

- Communication style: use plain, simple language. Prefer short sentences and concrete explanations over jargon. When a technical term is needed, explain it briefly on first use. Finish work items with a short plain-language recap, not a file-by-file dump.
- Comment style: write useful comments for humans. Explain non-obvious behavior, boundaries, safety rules, and data shapes. Do not narrate what the code already says clearly. File headers and non-trivial classes, methods, and blocks should carry concise comments in complete sentences.
- TODO tracking: for every newly confirmed bug or gap, add a concise item to `TODO.md`. TODO items are committed work only, not a pile of maybe-someday ideas. Deferred designs belong in documentation with an explicit revisit trigger. Never cite TODO item numbers in code, comments, tests, or documentation because items may move or disappear.
- TODO format: follow the structure in `TODO.md`: status marks, stable item numbers inside the file, a title, and one or two short sentences. Implementation detail belongs in documentation or code comments.
- Test style: prefer small standalone PHP test scripts and the lightweight runner in `tests/run.php`. Do not require PHPUnit, Composer, or another dependency for core tests. Each test file must print `Results: N passed, M failed` so the runner can aggregate it.
- Test hygiene: tests must clean up every temporary artifact they create — register each path with `pk_test_register_cleanup()` from `tests/test-support.php` the moment it is created. The same discipline applies to ad-hoc in-session verification: scratch files, fixture applications, temporary scripts, and temp directories created while experimenting or verifying must be removed when the work is finished, not left behind in `/tmp` or the working tree.
- Reuse before reinvention: local reference implementations may be listed in `AGENTS.local.md`. When present, prefer porting or adapting their proven code and workflows over redesigning them. PageKitchen is the common base, not a rewrite from scratch.
- Local context: `AGENTS.local.md` in the repo root is gitignored machine-local context (reference checkouts, private notes). Read it first when present.
- Upstream neutrality: keep downstream product names, private infrastructure paths, and maintainer-specific details out of all tracked files. They belong in `AGENTS.local.md` and the gitignored docs under `docs/`.
- Downstream compatibility: every architectural or behavioral change in PageKitchen should remain practically adoptable downstream. Record compatibility impact in the appropriate private downstream documentation.
- Downstream feature parity constraint: do not design PageKitchen APIs in a way that makes existing downstream features impossible to restore.
- Upstream-first core rule: generic core changes must be implemented and verified in PageKitchen before downstream repositories receive them. Never treat a downstream-only core edit as finished work.
- Core ownership: follow `docs/downstream-development.md`. Core-owned files are updated upstream-first in PageKitchen; upstream wins conflicts when downstream products pull in a new core version.
- Product separation: downstream differences belong in configuration, content, redirects, product themes, product plugins, product assets, and product-specific tests/scripts outside core-owned paths.
- Plugin/theme boundary: plugins own behavior, including the neutral default presentation of their own output; themes own the site's presentation and enhance it. Do not hide product behavior in templates or presentation-only styling changes in plugins.
- Documentation sync: update the relevant docs in `docs/` and the plugin READMEs in the same change whenever behavior, configuration, hooks, or architecture change. Stale docs are treated as bugs — never leave them behind, never batch them for later. When a change establishes a design decision that will recur, record it as a principle in `docs/architecture.md` rather than only in the feature's own documentation.
- Web-server neutrality: the application must run on Apache and nginx without a hard dependency on either. Server-specific rewrites may enable optional pretty URLs, but basic operation must work when `public_html` is exposed directly as a document root or as a subdirectory, according to the configuration file.
- Asset serving: plugin and theme assets stay in their source folders and are exposed through PageKitchen asset routes. Do not copy or publish them into `public_html` unless a proven downstream requirement says otherwise.
- Migration enhancement rule: improve code during downstream adoption where needed, but preserve compatibility paths and document any breaking consequence instead of making downstream migration unnecessarily incompatible.
- File editing workflow: use the dedicated read/edit/write tools for source changes so diffs remain visible; use shell commands primarily for verification, tests, and inspection.
- Template indentation: HTML structure uses four-space steps. PHP-only logic keeps normal PHP indentation, but PHP control tags embedded in HTML output start at column 0 when indenting them would distort the HTML structure.
