# PageKitchen agent notes

- Keep PageKitchen static-first: a basic website must run without SQLite, MariaDB, sessions, auth, or plugins.
- Use MVC naming consistently: `app/Controllers`, `app/Views`, `app/Models`/`app/Services`.
- Views receive explicit data; do not use `extract($GLOBALS)` or hidden globals.
- Keep product-specific TotalMeet/Jilo behavior out of core. Use hooks/plugins/downstream configuration.
- Update `docs/retrofit-totalmeet.md` whenever a core architecture decision affects the future TotalMeet migration.
- Do not copy secrets, runtime data, uploads, live config, or proprietary plugins/content from extraction sources.
- Verify PHP changes with `find app public scripts -name '*.php' -print0 | xargs -0 -n1 php -l`.

- Follow `docs/naming-conventions.md`: PHP class files use PascalCase matching class names; procedural files, views, scripts, and content use lowercase kebab-case unless documented otherwise.
