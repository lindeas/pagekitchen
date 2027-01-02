# users plugin

Database-backed mutable account provider. It owns the `users` table, supplies
accounts to the neutral authentication contract, and exposes safe
account-management services that sibling plugins (registration, profile,
administration) consume without ever touching the database directly.

The plugin is strictly optional and guarded end to end: it loads only when the
database capability is enabled and the database plugin resolves, connects
lazily through the database plugin's service, and every filter falls back to
its pass-through default on kernels where the plugin is not loaded.

## What it provides

- **Mutable accounts** with stable integer ids exposed as opaque strings,
  case-insensitive lowercase usernames, optional unique lowercase emails,
  display names, free-form roles, and an activation flag.
- **Automatic session revocation.** The authentication layer computes each
  account's revocation fingerprint from id, username, password hash,
  activation state, roles, and a monotonic security epoch this store
  increments on every mutation of those fields. The epoch is what makes
  revocation a one-way door: without it an exactly-reverting mutation —
  deactivate then reactivate, demote then restore — would return the
  fingerprint to a value it already had, and sessions or chains that never
  validated during the mutation window would silently resurrect. Password
  changes, deactivation, and role changes revoke existing sessions at the
  next revalidation without any write-time wiring.
- **Remember-me token storage.** The plugin owns the `user_remember_tokens`
  table and swaps it in as the remember-me chain store through the documented
  `auth.remember.store` filter, so persistent-login chains share the backup,
  pruning, and operational boundary of the accounts they authenticate. Chains
  carry the same issuance-time fingerprint, so the same mutations revoke them
  passively at their next presentation — no cascade writes anywhere.
- **Schema ownership.** The plugin ships its migrations and canonical schema
  in its own directory; `php scripts/migrate.php` discovers and applies them
  like any other owner's. See `docs/migrations.md`.
- **Initial-administrator provisioning** and password recovery through the
  operator CLI in `scripts/users.php`.

The plugin deliberately does **not** hash passwords itself. Hashing policy
belongs to callers: the provisioning CLI, a registration plugin, or downstream
tooling pass `password_hash` values that the store treats as opaque.

## Setup

1. Enable the database capability and the plugins:

   ```php
   // config/pagekitchen.conf.php
   'database' => ['enabled' => true],
   'plugins' => ['enabled' => ['database', 'users', 'auth']],
   ```

   Listing `users` alone is enough: the plugin manager loads the database
   plugin automatically as its hard dependency.

2. Configure the connection in `config/plugins/database.conf.php` (see the
   database plugin README).

3. Apply the schema:

   ```bash
   php scripts/migrate.php --apply
   ```

4. Provision the initial administrator:

   ```bash
   php plugins/users/scripts/users.php create-admin --username=owner --email=owner@example.com
   ```

   The command prompts for the password with terminal echo disabled.
   Passwords are never accepted as arguments because arguments land in shell
   history and process listings. The minimum length is 12 characters.

## Account shape

Accounts use the neutral shape the authentication contract consumes. Usernames
are case-insensitive and stored lowercase; the display name preserves casing.
Emails are optional but unique when present. `data` carries `email`,
`created_at`, and `updated_at` as UTC `Y-m-d H:i:s` strings.

Username rule: 1–64 characters of lowercase letters, digits, dot, dash, or
underscore, starting with a letter or digit. Role names follow the same
character class as the authentication plugin accepts.

## Service filters

Sibling features consume the store through filters, never through the
plugin's classes, so every consumer tolerates the plugin being absent. All
accounts crossing these boundaries are public-safe: no `password_hash`, no
revocation internals. Mutating filters return a uniform result:
`['ok' => bool, 'error' => ?string, 'account' => public array|null]`, where
`error` is a machine-readable code (`invalid_username`, `invalid_email`,
`invalid_input`, `duplicate_username`, `duplicate_email`, `not_found`,
`last_admin`).

| Filter                         | Context keys                    | Result                  |
|--------------------------------|---------------------------------|-------------------------|
| `users.account.find`           | `username`                      | account or pass-through |
| `users.account.find_id`        | `id`                            | account or pass-through |
| `users.account.find_email`     | `email`                         | account or pass-through |
| `users.account.create`         | create input (see below)        | result array            |
| `users.account.update_profile` | `id`, `display_name`?, `email`? | result array            |
| `users.account.set_password`   | `id`, `password_hash`           | result array            |
| `users.account.set_active`     | `id`, `active`                  | result array            |
| `users.account.set_roles`      | `id`, `roles`                   | result array            |
| `users.account.delete`         | `id`                            | result array            |
| `users.account.list`           | `limit`?, `offset`?             | `['accounts', 'count']` |

Create input keys: `username`, `password_hash`, optional `email`,
`display_name`, `roles` list, `active` boolean.

`users.account.delete` is the one-way erasure: the account is anonymized in
place rather than removed. The row survives with a `deleted_user_<id>`
placeholder username because downstream products reference account ids from
their own data — orders, content, audit trails — and hard removal would
break their referential integrity. Every personal field is wiped: the email
is freed for re-registration, the credential is replaced by a random one,
roles and activation are cleared so the fingerprint change revokes every
session and remember chain at the next validation, and the account's
remember chains are removed outright. The placeholder prefix is reserved at
creation so a registered username can never collide with an erasure, and
deleting an already-erased account reports `not_found` because there is no
account left to delete.

`users.account.set_roles` carries one refusal beyond validation: demoting
the last active administrator answers `last_admin`. A site with zero active
administrators cannot be administered through any interface, and there is
no emergency case for demotion the way there is for suspension — a
compromised administrator is disabled through `set_active` first, which
already removes them from the active count. Inactive accounts never count:
a suspended administrator can always be demoted, and one never shields the
last active administrator either. The guard lives in the store rather than
in any one consumer so every present and future administration surface —
the operator CLI today, administration interfaces later — inherits it.

Every filter passes its incoming value through unchanged when a previous
listener already produced one, and returns the pass-through default (`null`)
on kernels where the plugin is not loaded. Consumers must therefore treat
`null` as "the provider is unavailable" and skip their own dependent feature,
never as "the account does not exist".

## Authentication provider integration

The plugin registers `auth.account.find` and `auth.account.find_id`, so a
database account can log in through the auth plugin the moment the schema is
applied. No configuration in the auth plugin is required; configuration-backed
accounts continue to work as a fallback when no database account matches.

The same schema application activates database-backed remember-me storage
through `auth.remember.store`. When no connection resolves the filter passes
the file-backed default through unchanged: a chain store briefly split across
two backends is still better than none, and chains never migrate between
them — a cookie whose chain lives in the other store is simply unknown there.

## Operator CLI

```bash
php plugins/users/scripts/users.php create-admin --username=<name> [--email=<email>]
php plugins/users/scripts/users.php set-password --username=<name>
php plugins/users/scripts/users.php promote --username=<name>
php plugins/users/scripts/users.php demote --username=<name>
php plugins/users/scripts/users.php list
```

`create-admin` creates an active account carrying the documented `admin`
role. `promote` and `demote` add and remove that role on an existing
account, leaving any other roles untouched; demoting the last active
administrator refuses with the store's `last_admin` error. `set-password`
is the account-recovery path: it needs no old password because the operator
running it already controls the database host, and it reminds that existing
sessions revoke at the next revalidation. Both scripts honor the
`PAGEKITCHEN_ROOT` environment variable for non-standard deployment roots.

## Relationship to other plugins

- **database** — hard dependency; supplies the lazy connection.
- **auth** — optional consumer; the provider feeds its account contract but
  works without it for downstream tooling that only needs account management.
- Future registration, profile, administration, and auth-methods plugins
  consume the service filters above. Two-factor secrets and passkeys live in
  those plugins' own tables, never in the `users` table: the account schema
  stays minimal by design. Remember-me chains are the one deliberate
  exception because they authenticate these accounts directly — they live in
  the plugin-owned `user_remember_tokens` table beside them.
