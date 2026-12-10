# Extraction manifest

This manifest records what may enter PageKitchen from the `t-extract` reference tree and how it must be treated.

## Never copy

- Live configuration and secrets
- `data/`, uploads, caches, profiler output, logs, cron state
- TotalMeet marketing/legal content, branding, domains, and images
- Proprietary/product plugins and their schemas/tests
- Test credentials, sandbox credentials, generated vendor/output directories

## Port by clean-room refactor

- Service registry/configuration concepts
- Hook/filter dispatcher
- Plugin route registry and manifests
- Theme fallback mechanism
- Security middleware concepts
- Session/auth/rate-limiting implementation patterns
- Database/migration machinery as optional modules
- CLI maintenance/cron/backup patterns

## Initial plugin set

`register`, `notifications`, `email`, and `logs` may be extracted only after removing tenant/product coupling, hardcoded paths, implicit migrations, and mutable writes to `plugin.json`.

## MVC rule

Legacy `pages` are controllers, legacy `templates` are views, and legacy `classes` are models/services. PageKitchen uses `app/Controllers`, `app/Views`, and `app/Models`/`app/Services` consistently.
