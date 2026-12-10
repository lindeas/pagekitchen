# PageKitchen agent notes

- Keep PageKitchen static-first: a basic website must run without SQLite, MariaDB, sessions, auth, or plugins.
- Use MVC naming consistently: `app/Controllers`, `app/Views`, `app/Models`/`app/Services`.
- Views receive explicit data; do not use `extract($GLOBALS)` or hidden globals.
- Keep product-specific TotalMeet/Jilo behavior out of core. Use hooks/plugins/downstream configuration.
- Update `docs/retrofit-totalmeet.md` whenever a core architecture decision affects the future TotalMeet migration.
- Do not copy secrets, runtime data, uploads, live config, or proprietary plugins/content from extraction sources.
- Verify PHP changes with `php tests/run.php` and `find app public_html scripts tests -name '*.php' -print0 | xargs -0 -n1 php -l`.

- Follow `docs/naming-conventions.md`: PHP class files use PascalCase matching class names; procedural files, views, scripts, and content use lowercase kebab-case unless documented otherwise.

## Operating rules

- Communication style: use plain, simple language. Prefer short sentences and concrete explanations over jargon. When a technical term is needed, explain it briefly on first use. Finish work items with a short plain-language recap, not a file-by-file dump.
- Comment style: write useful comments for humans. Explain non-obvious behavior, boundaries, safety rules, and data shapes. Do not narrate what the code already says clearly. File headers and non-trivial classes, methods, and blocks should carry concise comments in complete sentences.
- TODO tracking: for every newly confirmed bug or gap, add a concise item to `TODO.md`. TODO items are committed work only, not a pile of maybe-someday ideas. Deferred designs belong in documentation with an explicit revisit trigger. Never cite TODO item numbers in code, comments, tests, or documentation because items may move or disappear.
- TODO format: follow the structure in `TODO.md`: status marks, stable item numbers inside the file, a title, and one or two short sentences. Implementation detail belongs in documentation or code comments.
- Test style: prefer small standalone PHP test scripts and the lightweight runner in `tests/run.php`. Do not require PHPUnit, Composer, or another dependency for core tests. Each test file must print `Results: N passed, M failed` so the runner can aggregate it.
- Reuse before reinvention: the existing TotalMeet/t-extract code is working production code. Prefer adapting and extracting its proven behavior over reimplementing it. Do not make drastic changes unless they are necessary.
- Retrofit compatibility: every architectural or behavioral change in PageKitchen must remain practically retrofittable to TotalMeet. Record compatibility impact in `docs/retrofit-totalmeet.md`.
- TotalMeet feature parity constraint: do not design PageKitchen APIs in a way that makes existing TotalMeet features impossible to restore during retrofit.
- Web-server neutrality: the application must run on Apache and nginx without a hard dependency on either. Server-specific rewrites may enable optional pretty URLs, but basic operation must work when `public_html` is exposed directly as a document root or as a subdirectory, according to the configuration file.
- Asset neutrality: CSS, JavaScript, images, and other assets must be served as ordinary files relative to the configured application base path; they must not depend on rewrite behavior.
- Migration enhancement rule: improve code during extraction where needed, but preserve compatibility paths and document any breaking consequence instead of making the downstream retrofit unnecessarily incompatible.
- File editing workflow: use the dedicated read/edit/write tools for source changes so diffs remain visible; use shell commands primarily for verification, tests, and inspection.
