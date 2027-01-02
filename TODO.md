# TODO

> **Status marks:** ✅ shipped + verified · 🟢 shipped, awaiting verification · 🔴 pending
>
> **Placement rules:** a task lives in the section of the thing it changes.
> Core runtime work belongs in Foundation. Reusable product capabilities
> belong in Modules and plugins. Compatibility work belongs in Downstream
> compatibility. Numbers are stable ids inside this file; never renumber when
> moving items, and never reference another task by number in item text.
> Update the footer totals whenever any numbered item changes state or the
> numbered list changes.
>
> **Item style:** title plus one or two short sentences describing what
> remains to be done. Implementation detail belongs in `docs/` or in code
> comments, not here. This file holds committed work only; maybe-someday
> ideas belong in documentation with an explicit revisit trigger.

## Section 1 — Foundation

1. ✅ **Implement optional database module** — add a database-disabled default, explicit connection configuration, migration ownership rules, and SQLite-first verification.
2. ✅ **Implement optional authentication module** — add authentication as a disabled-by-default module with clear boundaries and no mandatory database dependency for the static core.
4. ✅ **Add automated core smoke tests** — cover routing modes, content loading, markdown safety, redirects, and sitemap generation with fast standalone PHP tests.
15. ✅ **Add route-aware Markdown links** — site-relative `/` destinations resolve through the URL builder: real files link directly with the base path, other paths route in the active routing mode. Bundled content now uses `/`-style links.
16. 🔴 **Cover path routing mode in tests** — extend standalone routing and view checks so clean-path URL generation and nested-page navigation are verified, not only query mode.
17. 🔴 **Adopt readable-source asset minification** — keep CSS and JS sources human-readable, generate the served `.min` files with a pure-PHP `build/minify.php` that skips unchanged files, and ship an optional pre-commit hook that re-minifies staged assets. `base.css` is currently hand-minified, which makes diffs unreadable.
18. ✅ **Adopt migration runner with schema ledger** — `scripts/migrate.php` applies owner-scoped timestamped SQL through lint, apply, verify, baseline, and resolve commands, with a checksum ledger, interrupted/failed state protection, driver-variant files, and per-owner canonical schemas. Core ships no tables of its own yet, so `database/migrations/` appears when the first core-owned schema does; plugin ownership is proven by the users plugin.
19. 🔴 **Add deployment self-check script** — `scripts/self-check.php` verifies that configuration loads, content and asset paths exist, writable directories are writable, and required PHP versions and extensions are present, with a non-zero exit on failure for ops monitoring. It also warns about unknown configuration keys in the local config, since mistyped or retired keys otherwise fail silently; product- or plugin-owned keys must be distinguishable from genuinely unknown ones. The checks live behind a reusable mechanism the future administrative interface can surface, not only in CLI output.
20. ✅ **Add config consistency test** — bidirectional key-structure parity between the example and defaults files, so the configuration contract cannot drift silently. Its first run caught real drift: the footer regrouping had never reached the defaults, leaving bare installs with an empty footer and dead flat keys.
32. 🔴 **Define the admin extension contract in core** — decide and document how administrative pages plug into the static-first core: route-prefix ownership, the hook through which plugins register admin panels, the integration points with the optional authentication module for authorization, and the rule that core itself ships no admin UI.
21. ✅ **Support ordered lists in Markdown** — `1.` items render as `<ol>`, switching list types closes the previous list.
22. ✅ **Decide the single-H1 authoring rule** — the page template renders the frontmatter title as the sole `<h1>`; Markdown bodies start at `##`. Documented in the authoring guide and architecture doc.
23. ✅ **Support pipe tables in Markdown** — header/delimiter/body rows render as `<table>` with column alignment from delimiter colons; inline markup works in cells.
24. ✅ **Route extension assets for favicon and logo_icon** — the base layout concatenated both as plain public paths, so theme/plugin source-folder assets could never serve as site icons. They now go through the asset route like social icons; PNG favicons get the correct MIME type.
25. ✅ **Link class suffix in Markdown** — `[text](/path){.button .arrow}` renders classes on the anchor so themes can style call-to-action variants.
26. ✅ **Fenced divs in Markdown** — `::: class` opens a grouping `<div>`, bare `:::` closes, nesting and auto-close at end of input supported. Unlocks card grids and layout sections without raw HTML.
27. ✅ **Revalidating asset cache** — extension assets served `max-age=86400`, hiding deploys and edits behind stale copies for a day. Now `no-cache` with conditional 304 handling: browsers revalidate every load and unchanged files cost only a header roundtrip.
35. ✅ **Harden standalone test runner validation** — the runner now treats nonzero exits and missing or duplicate results lines as broken tests even when output claims success.
36. ✅ **Explicit plugin loading for CLI tooling** — plugins loaded only inside `Kernel::handle()`, so migration runners and maintenance scripts could never reach plugin services such as the database connection. `Kernel::loadPlugins()` now loads them once per kernel outside the request cycle.
37. ✅ **Add neutral trusted-proxy request resolution** — core resolves client addresses right-to-left through the configured trusted proxy chain and honors forwarded protocol only from trusted peers, so throttling, audit metadata, access lists, and secure-cookie decisions share one spoof-proof answer. Spoofable headers stay ignored by default; auth throttling and antispam resolution migrated to the shared contract.
50. ✅ **Make canonical schemas the install path** — fresh databases bootstrap from owner canonical schemas and baseline the ledger in the same `--apply` run, so migration files are pure upgrade diffs the maintainer can prune once no install is old enough to need them. Anything with a footprint — ledger rows or partial tables — stays on the honest file path.
51. ✅ **Decide migration file storage layout** — settled: upgrade migrations stay owner-scoped beside their plugins. Pruning is inherently per-owner, so a central directory's only advantage collapses to nothing, while its cost — fragmenting portable self-contained plugin folders and complicating downstream sync — is structural. The decision and its revisit trigger are recorded in the migration documentation.
52. ✅ **Standardize plugin folder layout** — the plugin folder contract is documented in `plugins/README.md` (`bootstrap.php`, `plugin.json`, `Controllers/`, `Services/`, `Views/`, `assets/`, `scripts/`, `database/`, `config.example.php`, `README.md`, all optional except the manifest, bootstrap, and README). The `bin/` variant is retired: the users CLI lives in `plugins/users/scripts/`.

## Section 2 — Modules and plugins

5. 🔴 **Extract neutral logs plugin** — package reusable logging as an explicitly enabled plugin, including listeners for authentication and credential lifecycle events. Log safe metadata only, never passwords, tokens, or raw POST data.
6. ✅ **Extract neutral email plugin** — neutral transactional delivery behind the `email.send` hook contract with transport abstraction (host MTA or development file outbox), a file-backed retry spool with exponential backoff and operator-visible dead letters, and the shared template inventory for registration, password reset, invitation, and security notice flows. The contact plugin consumes the contract and no longer owns any transport logic.
7. ✅ **Implement registration in the account plugin** — validation, throttling, non-enumerating responses, expiring single-use email verification, and account creation through the users provider. Skip cleanly when the provider or required mail delivery is unavailable.
8. 🔴 **Extract neutral notifications plugin** — package reusable notification behavior separately from core authentication and email delivery. Include security notices for password, two-factor, passkey, and remember-token changes.
38. ✅ **Implement the users provider plugin** — mutable database-backed accounts with stable ids, lowercase case-insensitive usernames, optional unique emails, roles, and activation state, integrated with the neutral authentication contract so password, role, and activation mutations revoke sessions by fingerprint. Owns its schema and migrations, exposes public-safe account service filters, provisions the initial administrator through its operator CLI, and skips cleanly when the database capability or plugin is unavailable.
39. ✅ **Add the login form extension contract** — trusted plugins render extra input fields, alternative sign-in controls, and recovery or registration links through three documented HTML slots without template overrides. Submitted values re-populate after failed attempts minus the password and CSRF token, slots never render on the authenticated session page, and malformed output is dropped rather than echoed or fatal.
40. ✅ **Implement persistent remember-me tokens** — replace reliance on long-lived PHP session files with rotating selector/validator tokens, cloned-cookie detection with token-family revocation, and invalidation on logout or credential change. Use private static-first storage by default and database-backed storage when the users provider is active.
41. 🔴 **Implement TOTP in the auth-methods plugin** — enrollment, verification, backup codes, throttled deferred-login completion, configurable enforcement, and management integration. Require the users provider and skip cleanly without it.
42. 🔴 **Implement passkeys in the auth-methods plugin** — dependency-free WebAuthn registration and sign-in ceremonies with relying-party and origin validation, user verification, throttled expiring single-use challenges, counter-based replay protection, device naming, and credential management. Require the users provider and skip cleanly without it.
43. ✅ **Implement password reset in the account plugin** — throttled non-enumerating reset requests behind one uniform answer, single-use expiring hashed tokens that never consume on a bare link render, safe completion that retires every outstanding link, and passive revocation of sessions and remember tokens through the authentication fingerprint. Requires the users provider and email delivery, and skips cleanly without them.
44. ✅ **Implement profile and security management in the account plugin** — authenticated profile editing, password change with proof of the current password and revocation of other sessions, email-change verification, security overview for remember-token sessions, and extension slots where the auth-methods plugin renders two-factor and passkey management. Requires the users provider and skips cleanly without it.
45. 🔴 **Add user administration to the users plugin** — administrator account listing, invitations with expiring setup links, activation and role management, and revocation. Surface through the admin extension contract and skip cleanly when its dependencies are unavailable.
46. 🔴 **Implement account lifecycle in the account plugin** — self-service deactivation, reactivation confirmation and cooldowns, and deletion workflows with hooks for product-owned data cleanup. Require the users provider and skip cleanly without it.
47. ✅ **Add step-up confirmation for credential changes** — define a neutral throttled recent-proof contract that accepts password, two-factor, or passkey verification before sensitive credential and account changes. Credential plugins consume it instead of improvising separate confirmation rules.
48. ✅ **Add optional login IP allow and deny lists** — let owners allow or deny exact addresses and CIDR ranges at login through plugin configuration with safe empty defaults. Denials cost no credential work and are audited through the login failure hook.
49. ✅ **Add optional login captcha** — reuse the captcha verification infrastructure through documented hooks so a humanity proof can be required at login after a configurable failure count. Off by default and active only when the providing plugin is present.
3. ✅ **Implement contact email delivery and CSRF protection** — move the contact flow into an optional plugin, validate input, protect POSTs, and deliver through configurable mail transports.
13. ✅ **Implement routed plugin/theme asset serving** — expose extension assets from source folders through validated routes without copying files into `public_html`.
14. ✅ **Implement first-class theme extension points** — add plugin-view overrides, extension asset filters, and navigation/site metadata filters.
28. 🟢 **Contact form interaction proof** — single-use nonces with a small session pool for multi-tab use, minimum fill time, and maximum token age; every message now costs a bot a full GET-wait-POST cycle. Defaults on, thresholds configurable in the contact section. Implemented and test-covered; awaiting verification.
29. 🟢 **Contact form rate limiting** — file-based throttle store fitting the static-first core: per-IP cap per hour plus a global circuit-breaker, atomic writes with lock, self-cleaning. No database dependency. Implemented and test-covered; awaiting verification.
30. 🟢 **Contact form content scoring with quarantine log** — scored heuristics (link count, configurable keywords) with conservative defaults; every discarded submission logged with reason codes to a capped quarantine file so false positives stay visible and tunable. Implemented and test-covered; awaiting verification.
31. 🟢 **Contact form optional captcha** — provider-agnostic configuration (Turnstile/hCaptcha/reCAPTCHA) with server-side verification, off by default, no SDK dependency, CSP widened per provider only when enabled. Implemented and test-covered; awaiting verification.
33. 🔴 **Implement the admin plugin** — a central administrative area where plugins surface their operational state: contact quarantine review and release, throttle statistics, delivery-spool inspection, configuration overview. Built on the admin extension contract; requires the authentication module for access control.
34. 🔴 **Make plugin operational state admin-ready** — as an acceptance criterion for all plugin work: state a future admin UI must display (quarantine entries, throttle counters, spool contents) lives behind service read APIs, never only in raw files the UI would have to parse. Applies immediately to the contact spam-protection items so no retrofit is needed later.

## Section 3 — Downstream compatibility

9. 🔴 **Map downstream migration history** — inventory existing downstream migration files and define how their ownership maps to PageKitchen and plugins.
10. 🔴 **Build legacy hook compatibility bridge** — preserve legacy hook names and behavior where needed while moving downstream code to the neutral plugin API.
11. 🔴 **Build legacy page/action routing adapter** — support legacy page and action routing expectations during migration without weakening method-aware core routing.
12. 🔴 **Verify asset path compatibility** — confirm legacy and nested asset URLs continue to resolve when PageKitchen is exposed as a root or subdirectory deployment.

---

Total 49
Done: 25 + 4 to verify · Pending: 20
