# Database migrations

PageKitchen manages database schema through owner-scoped canonical schemas
plus ledger-backed SQL migration files. The split of labor: the canonical
schema installs fresh databases, migration files upgrade existing ones. The
design follows one rule above all: schema changes are files in the
repository, applied in a controlled order, recorded in the database they
ran against, and never re-applied.

## Install versus upgrade

`--apply` decides per owner which path the database needs. When the owner
ships a canonical schema and the database carries no trace of that owner —
no ledger rows, none of the canonical tables — the schema installs directly
and every migration file is baselined applied in the same run, because the
canonical shape already includes their effects. Replaying history would be
slower and strictly more fragile, so migration files never run on a fresh
install. Discovery keys on either artifact — the migrations directory or a
canonical schema — so an owner whose files were all pruned away still
installs fresh databases, even when its migrations directory no longer
exists at all.

Anything with a footprint takes the upgrade path instead: files apply in
order, one transaction each, exactly as the ledger contract describes. A
partial footprint — some canonical tables, no ledger rows — is deliberately
not a bootstrap candidate, because silently baselining over an unknown
half-state would lie about what ran; the files and their guards report the
honest situation instead.

This split is what makes migration files prunable. A file's only purpose is
upgrading databases that predate it, so once no install in the wild is old
enough to need it, deleting it strands nobody: fresh installs never needed
it, and every older install already carries it in its ledger. The pruning
rule for maintainers: a migration may be deleted only when every deployment
that could still upgrade from before it has already applied it — and the
canonical schema must always carry its effects, because the schema is the
install contract.

## Ownership

Every schema owner keeps its migrations in its own directory:

| Owner   | Directory                             | Canonical schema                     |
|---------|---------------------------------------|--------------------------------------|
| `core`  | `database/migrations/`                | `database/schema.sql`                |
| plugins | `plugins/<name>/database/migrations/` | `plugins/<name>/database/schema.sql` |

Core files never mention a plugin by name; discovery is mechanical. The
`scripts/migrate.php` tool builds the source list from the core directory
when it exists plus the `database/migrations` directory of every plugin
enabled in the deployment. Only enabled plugins migrate: enabling a plugin is the operator's
statement that it is part of the deployment, and a plugin that is merely
present must stay inert. Cross-plugin table references require a declared hard
dependency in `plugin.json` and a target table the other plugin documents as
stable schema API; anything looser would couple plugins to each other's
internal shape.

## Decision: migration files stay owner-scoped

Upgrade migrations live beside their owners, inside each plugin's
`database/migrations/` directory — settled, not provisional. The central
alternative was considered and rejected, and the deciding evidence is what
the install path already solved: the only operational advantage a central
directory offered was one place to survey and prune, but pruning is
inherently per-owner — a file becomes deletable when no deployment is old
enough to need *that owner's* upgrade — so the survey is a directory
listing either way, and deletion is one removal either way.

Against that thin advantage the central layout carried structural costs
this architecture does not tolerate. Plugins are portable self-contained
folders: a downstream product syncs a plugin wholesale, and a product that
does not use a plugin carries none of its debris. Central storage fragments
exactly that ownership — sync tooling would merge per-plugin fragments into
shared core-owned paths, a product deleting a plugin would orphan its
migration history in a directory it does not control, and the core tree
would accumulate debris for plugins it never shipped.

Revisit: only if plugins stop being portable across downstream products
does this decision need re-examination, because portability is the premise
the cost analysis stands on.

A plugin that ships migrations must also ship its canonical schema. The
schema is the install path for fresh databases, documents the full intended
shape, and gates the `--verify` and `--baseline` operations; an owner
without one cannot bootstrap and its files are never prunable. Driver
variants are supported everywhere: `schema.mysql.sql` or `schema.sqlite.sql`
win over a portable `schema.sql` when present.

## File format

Migration files are timestamped SQL:

```
2026-12-29-0000_users_table.sql          — portable, applies on every driver
2026-12-29-0000_users_table.mysql.sql    — MySQL and MariaDB only
2026-12-29-0000_users_table.sqlite.sql   — SQLite only
```

The timestamp prefix makes lexical order chronological, and filename order is
the apply order. MariaDB connections use the mysql variants because they
share the PDO mysql driver. One logical change is either a portable file or a
pair of driver variants, never both.

The lint standard, enforced by `--lint`:

- every file starts with a `--` comment header explaining what and why
- statements end with `;` and start with a recognized SQL keyword
- no `DELIMITER` or client directives; the statement splitter is the contract
- every DDL statement in a multi-statement file carries an `IF [NOT] EXISTS`
  guard, so a mid-file failure can retry cleanly
- `USE` is meaningless in migration files; the runner is already connected to
  the right schema

Engine behavior matters here: SQLite DDL is transactional, so a failed file
rolls back completely, while MySQL and MariaDB implicit-commit most DDL. The
guards are what make MySQL retries safe. MySQL also has no `IF NOT EXISTS`
for `CREATE INDEX`, so index-carrying tables belong in a single `CREATE
TABLE` statement with inline keys there.

## The ledger

The `schema_migrations` table records one row per owner and filename with its
sha256 checksum, state (`running`, `applied`, `failed`), error text, and
timestamps. The ledger is tool bookkeeping, not application schema: it lives
in no canonical schema file and is created lazily on the first write path.

The states are the safety contract. A file enters `running` before its first
statement and flips to `applied` only after the last one, so:

- a mid-file failure leaves the row `failed` with the error message
- a killed process leaves it `running`, which the next run reports as an
  interrupted migration and refuses to retry blindly
- editing an already-applied file surfaces as checksum drift in `--status`
  and `--verify`

`--resolve <owner>/<file> --as applied|pending` is the operator escape hatch
after manual inspection: `applied` confirms the file's effects are in place,
`pending` wipes the row so the next apply retries it.

## Commands

```bash
php scripts/migrate.php --status                     # files, states, drift
php scripts/migrate.php --apply [--owner=<name>]     # apply pending files in order
php scripts/migrate.php --lint                       # validate files against the standard
php scripts/migrate.php --verify                     # structure vs canonical schemas, plus drift
php scripts/migrate.php --baseline [--owner=<name>]  # mark applied without running
php scripts/migrate.php --resolve <owner>/<file> --as applied|pending
```

`--apply` stops at the first failure: later files must never apply on top of
a gap, because order is the contract. On MySQL a named lock prevents two
concurrent runs; SQLite serializes writers inside the database itself.

`--baseline` exists for databases built before the ledger. Because it rewrites
history without running SQL, it refuses unless `--verify` passes first: only
a database that already matches the canonical shape may skip execution. The
gate is per owner — only owners whose structure actually verified are marked,
so owners without a canonical schema keep their files pending for a real
`--apply`, and a database with nothing verifiable is refused outright.

Verification is deliberately structural rather than exact: every table and
column the canonical schema declares must exist. Extra columns warn because
they signal drift but can be deliberate additive changes; column types are
not compared because SQLite type affinity and MySQL type identity cannot be
reconciled without a false-positive machine.

## Writing a plugin migration

1. Create the file in `plugins/<name>/database/migrations/` following the naming and
   lint rules above. Write portable SQL when possible; use driver variants
   when the drivers genuinely diverge (auto-increment columns and index
   creation are the usual reasons).
2. Update the plugin's canonical schema file in the same change. The schema
   is the intended final shape, not a copy of one migration — and it is the
   install path, so a forgotten update means fresh installs miss the change
   entirely while upgrades apply it.
3. Run `php scripts/migrate.php --lint` and `--apply` against a scratch
   database, then `--verify`.
4. Test hygiene: the plugin's test suite should apply the shipped files
   through the runner rather than recreating tables in test code, so the
   shipped artifacts themselves are under test.

CLI migration runs write the same database the web server uses. With SQLite
that makes file ownership a two-writer arrangement the operator must set up
deliberately; `docs/deployment.md` covers it under "SQLite file ownership in
production". Both CLI tools honor the `PAGEKITCHEN_ROOT` environment variable
for non-standard deployment roots.
