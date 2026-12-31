# Account plugin

Self-service public account lifecycle. This iteration implements registration
with email verification; password reset, profile management, and account
lifecycle workflows join the same plugin as their own iterations.

The plugin is a consumer, never an owner: accounts belong to the users
provider, delivery belongs to the email provider, and spam protection belongs
to whatever answers the antispam contract. When the provider or mail delivery
is unavailable, registration skips cleanly with an unavailable notice rather
than presenting a form whose submissions could never activate.

## What registration does

Registration is email-first. A visitor submits an email address and a
password; the account is created inactive, and activation happens only when
the email owner opens the single-use verification link. The link expires
after a configurable lifetime (default 24 hours).

The username comes in two modes. The default `auto` derives it from the
email local part — lowercased, stripped to the provider's alphabet, falling
back to `user` when nothing usable remains, with a numeric suffix when
taken — because registration is email-first and the username is mostly a
behind-the-scenes login identifier. The `choose` mode adds a username field
to the form instead, so the visitor picks their own within the provider's
rules (lowercase letters, digits, dot, dash, underscore, starting with a
letter or digit, at most 64 characters); a taken username is ordinary
validation feedback, since usernames are public-facing identifiers, unlike
the email address.

**Every accepted submission receives the identical answer** — a redirect back
to the form with the same flash message — whether the address is new, already
pending, or already has an established account. Any difference would turn the
form into an account-existence oracle, including timing: the password is
hashed unconditionally before the branch, so every branch carries the same
cost. The existence-dependent work is silent:

| Submission means     | Silent work                                      |
|----------------------|--------------------------------------------------|
| new address          | create inactive account, mail verification link  |
| pending verification | overwrite password, invalidate old link, resend  |
| established account  | mail the owner a security notice, change nothing |

The branches in detail:

- **Pending verification** is an inactive account with no completed
  verification on record. Re-submitting overwrites the password and resends
  the link. This is safe because control of the address is the whole
  ownership proof at that stage, and necessary because a lost or expired
  first mail must never brick the address behind a silent uniqueness wall.
- **Established** is active, or inactive *after* a completed verification —
  which is what an operator suspension looks like. Overwriting a suspended
  account's credentials is the specific trap this branch refuses. The
  security notice goes only to the owner's mailbox, so it reveals nothing to
  the submitter, and it doubles as the signpost a forgetful owner needs.
- Delivery failure is invisible to the visitor by design. Spooled mail
  retries by itself, hard failure surfaces through the email plugin's
  observability hooks, and the resend branch means a visitor can always try
  again once delivery is repaired.

## Verification tokens

Tokens are random 256-bit values carried in the link. The database stores
only their SHA-256 hashes, so a database leak does not hand out usable links.
Consumption is an atomic compare-and-swap: only the first concurrent use of a
link succeeds, and replay, expiry, and wrong values are indistinguishable.
Issuing a fresh token invalidates all earlier unused ones for the account, so
at most one live link exists at any time. Expired unused rows are pruned
opportunistically; consumed rows stay as the verification record that
distinguishes a suspended account from a pending one.

## Dependencies and skipping

Hard dependencies, probed per kernel rather than assumed:

- the **database connection** for token storage, through the neutral
  `database.connection` contract;
- the **users provider**, probed through the `users.account.list` contract —
  a provider whose schema is not yet migrated degrades to the same clean
  unavailability instead of a fatal page;
- **mail delivery**, probed through the `email.send` contract with an invalid
  spec that validation rejects before any transport work — the pass-through
  `unavailable` status means no provider answers.

`register.enabled => false` renders the same unavailable notice, and an empty
`navigation_label` removes the menu entry for sites that place their own
link. The navigation entry also hides itself for authenticated visitors.

## Routes

| Prefix            | Methods   | Purpose                                  |
|-------------------|-----------|------------------------------------------|
| `register`        | GET, POST | registration form and submission         |
| `register/verify` | GET       | single-use email verification completion |

Both are public and render `noindex,nofollow`. Successful submissions
redirect post/redirect/get so a refresh cannot resubmit. Verification success
links to the sign-in page.

## Configuration

Lives in `config/plugins/account.conf.php`; every key has a secure default.
See `config.example.php` for the annotated reference.

| Key                                 | Default            | Purpose                     |
|-------------------------------------|--------------------|-----------------------------|
| `register.enabled`                  | `true`             | master switch               |
| `register.navigation_label`         | `'Register'`       | menu label, empty hides     |
| `register.token_ttl`                | `86400`            | verification link lifetime  |
| `register.password_min_length`      | `12`               | password floor              |
| `register.password_max_length`      | `1024`             | hashing-cost bound          |
| `register.username_mode`            | `'auto'`           | `auto` derives, `choose` asks |
| `register.username_min_length`      | `3`                | chosen-username floor       |
| `register.default_roles`            | `[]`               | roles for new accounts      |
| `register.security_notice`          | `true`             | owner notice on probing     |
| `register.terms_url`                | `''`               | terms page, empty disables  |
| `register.throttle_attempts`        | `5`                | per-address budget          |
| `register.throttle_global_attempts` | `100`              | circuit breaker             |
| `register.throttle_window`          | `3600`             | sliding window seconds      |
| `register.throttle_max_entries`     | `1000`             | store size cap              |
| `register.throttle_file`            | in `data/account/` | store location              |

Details:

- `username_mode` — see "What registration does" for the two modes.
- `default_roles` — keep empty or minimal: anything powerful here is one
  form submission away from any visitor.
- `security_notice` — the notice alerts the owner to probing and signposts
  forgetful owners to the sign-in page. The account itself is never touched
  either way.
- `terms_url` — when set, the form shows a required acceptance checkbox
  linking to it.

## Abuse resistance in layers

- **CSRF**: the form carries a session token under the plugin's own session
  key; forged submissions are rejected before any work.
- **Throttling**: registration attempts are recorded per source address and
  in aggregate inside one locked read-modify-write cycle, so parallel floods
  cannot pass before any of them is counted. There is deliberately no
  per-email budget: the response never reveals whether an address exists, so
  such a key would only let an attacker lock a victim out of re-registering.
  The store keeps only opaque hashes below `data/`, prunes on every touch,
  and evicts the oldest buckets at the entry cap.
- **Antispam contract**: the controller fires `antispam.gate` before looking
  at input and `antispam.screen` after validation, exactly like the contact
  form. A `drop` verdict receives the uniform success answer because a bot
  must learn nothing. Nothing listening means the form works with only its
  own throttle.

## Hook reference

Filters and actions this plugin fires. Form slots mirror the login contract:
fields and controls render inside the form, links outside it, output is
trusted plugin markup never escaped by the renderer, and submitted values
re-populate minus the passwords and the CSRF token.

| Hook                             | Type   | Payload / purpose                             |
|----------------------------------|--------|-----------------------------------------------|
| `account.register.validate`      | filter | add extension validation errors               |
| `account.register.form.fields`   | filter | extra input fields, inside the form           |
| `account.register.form.controls` | filter | alternative controls, inside the form         |
| `account.register.form.links`    | filter | sign-in and recovery links, outside form      |
| `account.register.success`       | action | inactive account created; id, username, email |
| `account.register.verified`      | action | verification completed; account_id, email     |

`account.register.validate` receives `['errors' => []]` as its value and
context `kernel`, `request`, `email`, `raw_post`. Extension errors are input
validation — they may surface to the visitor, so they must never reveal
account existence.

Contracts consumed (documented in their own plugins' READMEs):
`users.account.find`, `users.account.find_email`, `users.account.find_id`,
`users.account.create`, `users.account.set_password`,
`users.account.set_active`, `users.account.list`, `email.send`,
`database.connection`, `antispam.gate`, `antispam.screen`, `auth.user`.

## Operations

The throttle file defaults to `data/account/register-attempts.json` and must stay below the private data directory; the path boundary rejects anything that escapes it.

The plugin owns the `account_email_verifications` table. Migrations ship in
`database/migrations/` and apply through the neutral runner:

```bash
php scripts/migrate.php --apply
```

Unverified accounts whose owners never confirm accumulate as inactive rows.
They cost nothing — they cannot authenticate, and a later registration
attempt refreshes them — but an operator who wants them gone can delete
inactive accounts that have no completed verification row.
