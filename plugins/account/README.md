# Account plugin

Self-service public account lifecycle: registration with email verification,
password reset, and authenticated profile and security management. Account
lifecycle workflows join the same plugin as their own iteration.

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

- **Pending verification** is an inactive account that self-registered —
  verification rows exist — and never completed one. Re-submitting
  overwrites the password and resends the link. This is safe because
  control of the address is the whole ownership proof at that stage, and
  necessary because a lost or expired first mail must never brick the
  address behind a silent uniqueness wall.
- **Established** is everything else: active accounts, inactive accounts
  with a completed verification — what an operator suspension looks like —
  and accounts with no verification rows at all, which never
  self-registered and are therefore operator-provisioned. Overwriting a
  suspended or provisioned account's credentials, or handing its owner a
  link that reactivates it, is the specific trap this branch refuses. The
  security notice goes only to the owner's mailbox, so it reveals nothing
  to the submitter, and it doubles as the signpost a forgetful owner
  needs.
- Delivery failure is invisible to the visitor by design. Spooled mail
  retries by itself, hard failure surfaces through the email plugin's
  observability hooks, and the resend branch means a visitor can always try
  again once delivery is repaired.

## What password reset does

The request form asks for nothing but an email address, which makes it an
even cleaner existence oracle than registration — so **every accepted
request receives the identical answer** whether or not the address has an
account. The existence-dependent work is silent:

| Submission means     | Silent work                                     |
|----------------------|-------------------------------------------------|
| new address          | nothing at all                                  |
| pending verification | mail a fresh verification link instead          |
| established account  | issue single-use reset token, mail the link     |

The branches in detail:

- **Pending verification** — the account exists but its address was never
  proven, so a new password cannot help: the account still cannot
  authenticate. The helpful answer is the verification link, and routing
  through it keeps activation single-path — "verified" always means the
  same thing no matter which door the owner knocked on.
- **Established** — active or suspended. Suspended accounts receive the
  link too: only the owner's mailbox can use it, so there is no
  credential-overwrite trap, and completing a reset never reactivates —
  the active flag is untouched.
- **Timing** needs no artificial uniformity here. Unlike registration, no
  branch performs an expensive operation the others skip: delivery is
  spooled, so every branch is bounded small file and database work, and
  the per-address throttle caps exactly the repeated sampling an attacker
  would need to average network jitter away.

Completion is the sensitive half, because the link is the whole proof of
address control:

- Tokens are single-use, short-lived (default one hour), and stored as
  SHA-256 hashes, mirroring the verification token discipline.
- The completion form validates the token **without consuming it** — mail
  scanners and preview fetchers follow links, and a scanner must never
  burn the owner's reset. Only the actual password submission consumes,
  atomically, so two simultaneous completions cannot both succeed.
- Password validation happens before consumption: a rejected password —
  including extension rejection through the quality filter — never burns
  the link.
- A completed reset retires every outstanding link for the account, not
  just the one presented.
- Sessions and remember-me chains need no revocation wiring: the password
  change alters the authentication fingerprint, so every session dies at
  its next revalidation and every chain at its next use.

The recovery entry point is a "Forgot your password?" link in the login
form's documented link slot, which hides itself on the authenticated
session page — exactly the visibility rule recovery needs.

## What profile and security management does

The authenticated half of the lifecycle lives under the `account` prefix.
Every route requires a valid session — core redirects anonymous visitors to
sign in — and the overview renders four areas: profile editing, password
change, email change, and the remembered-sessions security overview, plus
the extension sections slot where authentication extensions render their
own management.

**Sensitive operations prove identity again.** Changing the password or
requesting an email change requires the current password in the form,
verified through the neutral step-up contract — the session alone must
never be enough to redefine the credentials it runs under, because a
hijacked or unattended session is exactly the case the proof exists for.
Verification costs the same throttled budget as a login attempt, so the
forms are no password guessing oracle either, and successful proofs clear
the pair budget just like a login. Display-name editing needs no proof:
it is presentation, not security.

**Password change** validates the new credential against the shared policy
and the extension filter, then applies it through the provider. Revocation
is layered: the change alters the authentication fingerprint, so every
other session dies at its next revalidation and every remember chain at
its next presentation — while the acting session adopts the new fingerprint
through the restamp contract, because signing out the user who just proved
their identity is nonsense. The current browser's remember chain dies with
the rest: passive revocation cannot tell chains apart, and re-establishing
persistence is one checkbox at the next sign-in.

**Email change is verification-first.** The request stores a pending change
and mails a single-use verification link to the *new* address; the account
keeps its old address until the link completes. Three disciplines shape the
flow:

- **No existence disclosure.** Whether the new address is already taken is
  never judged at request time — an authenticated form answering "taken"
  would be an account-existence oracle for any address anyone types, and
  registration's non-enumeration would be pointless the moment this form
  leaked it. The verification mail goes to the claimed address regardless,
  which the requester cannot read, so they learn nothing. Uniqueness is
  enforced at completion instead, where the completer has already proven
  control of the mailbox and the answer reveals nothing they could not
  infer.
- **Scanner-safe completion.** The link renders a deliberate confirmation
  page — mail scanners follow links and must never consume the token — and
  only the confirming POST consumes it, atomically. Completion is bound to
  the account the change belongs to: a leaked link is useless in anyone
  else's session.
- **Retirement cascades.** A password change or a completed password reset
  retires every pending change for the account. The classic takeover
  sequence is "hijack a session, request an address change, lose the
  session when the owner recovers" — the attacker must not keep a live
  completion link past the owner's recovery. A completed change also mails
  a security notice to the old address, because the recovery address is
  the key to the account and its owner must know it moved.

**The security overview** lists the account's remember-me chains — when each
was created and last used, with the current browser's chain labeled — and
revokes them individually or all-but-this-device. The list is cross-device
proof of "where am I signed in": a chain the owner does not recognize is
revoked in one click, which matters because remember chains are the only
persistent authentication the model has. Revocation is owner-scoped inside
the auth service, so the form can never touch another account's chains,
whatever selector is submitted. When the backing store cannot list chains
the section says so honestly — it never renders a false empty.

**Signing out lives here too.** The sessions section embeds the logout
control through the authentication layer's `auth.logout.form` filter,
because the form posts to that layer's own route with its own CSRF token
and only that layer may build it. Pass-through empty means no
authentication layer answers and no control renders.

**The menu entry is the identity entry.** This plugin adds no navigation
item of its own. Instead it answers the authentication layer's
`auth.account_home.path` filter with the overview path — but only when the
profile service genuinely resolves on the kernel. The authentication layer
then points its single identity menu item here for authenticated visitors
and redirects them from the login page to the overview. The conditional
answer is the degradation contract: a mid-migration or provider-less
deployment falls back to the classic session page rather than stranding
signed-in visitors on the unavailable notice without even a logout control.

**Extension slots.** `account.overview.sections` appends trusted sections to
the overview; this is where the auth-methods plugin renders two-factor and
passkey management. Sections are trusted plugin markup like the login form
slots, and extension operations live on the extending plugin's own routes.

## What lifecycle management does

The account endgame lives on the lifecycle page (`account/lifecycle`),
linked from the overview: self-service deactivation, reactivation, and
permanent deletion. All of it requires the users provider and skips
cleanly without it — no section link, no routes, no reactivation offer.

**Deactivation is reversible.** It flips the account inactive through the
provider contract, which alters the authentication fingerprint — every
session and every remember chain dies at the next validation, and the
acting session ends immediately through the neutral session-end contract.
The data stays exactly as it was. Deactivation requires the current
password like every sensitive operation on this surface: a hijacked session
must never silence the account it rides on, because without the proof an
attacker could lock the owner out repeatedly and turn one stolen session
into harassment.

**Reactivation is deliberate, not silent.** Signing in with correct
credentials on a deactivated account does not restore access outright —
the approval chain defers the login to a confirmation page, and only the
explicit confirmation reactivates and completes the sign-in. What proves
the credentials is the server-side pending state written during that
login, never anything the client supplies; the state expires after ten
minutes. Without this plugin the same sign-in fails byte-identically to a
wrong password, because a distinguishable answer would confirm both the
account and its secret.

**Eligibility keys on the event log, never the flag.** The provider's
active flag conflates self-deactivation with never-verified registrations
and operator suspensions, so the offer is made only when the account's
newest lifecycle event is its deactivation — anything else would defeat
email verification and suspension alike. Out-of-band activation changes do
not write lifecycle events, so operator tooling that reactivates or
suspends accounts outside this flow must treat the event log as part of
the state it manages: a suspension that follows a self-deactivation leaves
the self-service offer in place unless the tooling clears it.

**The cooldown prices cycling.** Each completed deactivate-reactivate
cycle inside the trailing reset window raises the waiting period before
the account may deactivate again — the first deactivation is free, then
the delay grows progressively, because flipping back and forth to dodge
visibility is abuse while a single honest pause is not. The interface
warns about the next step before the deactivation that creates it, the
form is withheld while a wait is in effect, and the service refuses even
a forced submission. Cycles are derived from the lifecycle event log,
which doubles as the audit trail; sustained activity through the window
resets the progression.

**Deletion is irreversible erasure.** It requires both proofs of intent:
the typed word DELETE, because no button alone may carry an irreversible
erasure, and the current password, because the session alone must never
destroy the account it rides on. The provider erases the account by
anonymizing it in place — the row survives for referential integrity with
a placeholder username while every personal field is wiped, the credential
is scrambled, and the email is freed for re-registration. This plugin
erases its own rows for the account — lifecycle events, pending email
changes, reset and verification tokens — because they carry addresses a
deleted account no longer needs.

**Administration accounts cannot leave through self-service.** Accounts
carrying the administrator role see an explanation instead of the forms,
crafted submissions refuse before any proof is consumed, and the service
itself refuses even when a future consumer skips the controller. The
lifecycle of the account that runs the site is an operator decision:
demotion comes first, and the users store itself refuses to demote the
last active administrator. Once demoted, the account deactivates and
deletes like any other.

**Product data cleanup is a hook.** The `account.deletion` action fires
after the mutation with the pre-erasure snapshot (id, username, display
name, email), so product plugins can erase or anonymize what they own —
content, orders, memberships. It fires after on purpose: erasure is a
right a broken listener must never veto, and the snapshot lets listeners
match their data without resolving the already-erased account. Operators
should keep erasure-sensitive data keyed by account id wherever possible.

## Verification tokens

Tokens are random 256-bit values carried in the link. The database stores
only their SHA-256 hashes, so a database leak does not hand out usable links.
Consumption is an atomic compare-and-swap: only the first concurrent use of a
link succeeds, and replay, expiry, and wrong values are indistinguishable.
Issuing a fresh token invalidates all earlier unused ones for the account, so
at most one live link exists at any time. Rows are never pruned: the table
is the only durable record of whether an account was self-registered at all
and whether its address was ever proven. Both distinctions are load-bearing
— they are how the non-enumeration branches tell a pending signup apart
from an operator suspension and from operator-provisioned accounts, which
must never receive overwrite-or-reactivate links. Garbage-collecting
accounts that never verify belongs to the account lifecycle, not here.

## Dependencies and skipping

Hard dependencies, probed per kernel rather than assumed:

- the **database connection** for token storage, through the neutral
  `database.connection` contract;
- the **users provider**, probed through the `users.account.list` contract —
  a provider whose schema is not yet migrated degrades to the same clean
  unavailability instead of a fatal page;
- **mail delivery**, probed through the `email.send` contract with an invalid
  spec that validation rejects before any transport work — the pass-through
  `unavailable` status means no provider answers;
- the plugin's **own token tables**, probed per flow with a no-row select —
  a deployment whose operator migrated the provider but not yet this plugin
  is mid-setup, not broken, so it degrades to the same clean unavailability
  instead of a fatal page. Each flow judges its own table: a partial
  migration carrying only the verification table leaves registration working
  while reset stays unavailable.

The profile flow shares the database, provider, and token-table probes but
deliberately not the mail probe: only the email-change section needs
delivery, so mail outage degrades that one section with an honest note
while password and session management keep working. Authentication itself
is never probed — a deployment without it simply never has an authenticated
session, so the routes stay unreachable on their own.

`register.enabled => false` renders the same unavailable notice, and an empty
`navigation_label` removes the menu entry for sites that place their own
link. The navigation entry also hides itself for authenticated visitors.
Verification *completion* is deliberately independent of the switch: it gates
new registrations, not proofs already issued. The token is the authorization,
and a pending account has no other activation path — gating completion would
brick it permanently and invisibly the moment an operator toggles
registration off. `reset.enabled => false`, by contrast, closes the reset
routes entirely: a reset dead-end is temporary and self-healing, and an
operator disabling recovery during abuse expects the whole feature off.

## Routes

| Prefix                    | Methods   | Purpose                              |
|---------------------------|-----------|--------------------------------------|
| `register`                | GET, POST | registration form and submission     |
| `register/verify`         | GET       | email verification completion        |
| `password-reset`          | GET, POST | reset request form and submission    |
| `password-reset/confirm`  | GET, POST | reset completion form and submission |
| `account`                 | GET       | profile and security overview        |
| `account/profile`         | POST      | display-name update                  |
| `account/password`        | POST      | password change                      |
| `account/email`           | POST      | email-change request                 |
| `account/email-confirm`   | GET, POST | email-change completion              |
| `account/sessions`        | POST      | remember-chain revocation            |
| `account/lifecycle`       | GET       | deactivation and deletion page       |
| `account/deactivate`      | POST      | deactivation                         |
| `account/delete`          | POST      | permanent deletion                   |
| `reactivate`              | GET, POST | reactivation confirmation            |

The registration, reset, and reactivation routes are public and render
`noindex,nofollow`; the reactivation page gates itself on the server-side
pending state instead of authentication, because the visitor holding it is
precisely not signed in yet.
Successful submissions redirect post/redirect/get so a refresh cannot
resubmit. Verification and reset completion success pages link to the
sign-in page. The `account` routes are `authenticated` — anonymous visitors
redirect to sign in before the controller runs — and render
`noindex,nofollow` as well.

## Configuration

Lives in `config/plugins/account.conf.php`; every key has a secure default.
See `config.example.php` for the annotated reference.

| Key                                 | Default             | Purpose                       |
|-------------------------------------|---------------------|-------------------------------|
| `password_min_length`               | `12`                | shared password floor         |
| `password_max_length`               | `1024`              | hashing-cost bound            |
| `register.enabled`                  | `true`              | master switch                 |
| `register.navigation_label`         | `'Register'`        | menu label, empty hides       |
| `register.token_ttl`                | `86400`             | verification link lifetime    |
| `register.username_mode`            | `'auto'`            | `auto` derives, `choose` asks |
| `register.username_min_length`      | `3`                 | chosen-username floor         |
| `register.default_roles`            | `[]`                | roles for new accounts        |
| `register.security_notice`          | `true`              | owner notice on probing       |
| `register.terms_url`                | `''`                | terms page, empty disables    |
| `register.throttle_attempts`        | `5`                 | per-address budget            |
| `register.throttle_global_attempts` | `100`               | circuit breaker               |
| `register.throttle_window`          | `3600`              | sliding window seconds        |
| `register.throttle_max_entries`     | `1000`              | store size cap                |
| `register.throttle_file`            | in `data/account/`  | store location                |
| `reset.enabled`                     | `true`              | master switch                 |
| `reset.token_ttl`                   | `3600`              | reset link lifetime           |
| `reset.throttle_attempts`           | `5`                 | per-address budget            |
| `reset.throttle_global_attempts`    | `100`               | circuit breaker               |
| `reset.throttle_window`             | `3600`              | sliding window seconds        |
| `reset.throttle_max_entries`        | `1000`              | store size cap                |
| `reset.throttle_file`               | in `data/account/`  | store location                |
| `profile.enabled`                   | `true`              | master switch                 |
| `profile.email_token_ttl`           | `86400`             | email-change link lifetime    |
| `lifecycle.enabled`                 | `true`              | master switch                 |
| `lifecycle.cooldown_hours`          | `[0, 24, 168, 720]` | progressive delay schedule    |
| `lifecycle.reset_after_days`        | `90`                | progression reset window      |

Details:

- The password policy keys sit at the plugin root because registration and
  reset protect the same accounts; both flows enforce them.
- `username_mode` — see "What registration does" for the two modes.
- `default_roles` — keep empty or minimal: anything powerful here is one
  form submission away from any visitor.
- `security_notice` — the notice alerts the owner to probing and signposts
  forgetful owners to the sign-in page. The account itself is never touched
  either way.
- `terms_url` — when set, the form shows a required acceptance checkbox
  linking to it.
- `reset.enabled` is independent of `register.enabled`: operator-provisioned
  accounts need recovery even on sites that never open public registration.
- The reset throttle keeps its own store file so the two flows never share
  one budget.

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

| Hook                                | Type   | Payload / purpose                             |
|-------------------------------------|--------|-----------------------------------------------|
| `account.register.validate`         | filter | add extension validation errors               |
| `account.register.form.fields`      | filter | extra input fields, inside the form           |
| `account.register.form.controls`    | filter | alternative controls, inside the form         |
| `account.register.form.links`       | filter | sign-in and recovery links, outside form      |
| `account.register.success`          | action | inactive account created; id, username, email |
| `account.register.verified`         | action | verification completed; account_id, email     |
| `account.reset.validate`            | filter | add reset-request validation errors           |
| `account.reset.completion.validate` | filter | reject the new credential                     |
| `account.reset.form.*`              | filter | request-form slots, same trio as register     |
| `account.reset.completion.form.*`   | filter | completion-form slots, same trio              |
| `account.reset.requested`           | action | reset mail sent; account_id, email            |
| `account.reset.success`             | action | credential replaced; account_id, email        |
| `account.overview.sections`         | filter | append extension sections to the overview     |
| `account.profile.validate`          | filter | add display-name validation errors            |
| `account.profile.updated`           | action | display name changed; account_id              |
| `account.password.validate`         | filter | reject the new credential                     |
| `account.password.changed`          | action | credential changed in the profile; account_id |
| `account.email_change.validate`     | filter | reject the requested new address              |
| `account.email_change.requested`    | action | verification link sent; account_id            |
| `account.email_change.completed`    | action | the address changed; account_id               |
| `account.sessions.revoked`          | action | chains revoked; account_id, scope             |
| `account.deactivated`               | action | account deactivated; account_id               |
| `account.reactivated`               | action | account reactivated; account_id               |
| `account.deletion`                  | action | account erased; pre-erasure snapshot          |

`account.register.validate` receives `['errors' => []]` as its value and
context `kernel`, `request`, `email`, `raw_post`. Extension errors are input
validation — they may surface to the visitor, so they must never reveal
account existence.

`account.reset.completion.validate` is where password quality and breach
screening live. Its errors are input validation and may surface; a rejection
never burns the reset link, so the owner can simply pick a better password.
`account.password.validate` is the same slot for the authenticated change.

`account.overview.sections` receives and returns a list of section arrays
`['id' => slug, 'title' => string, 'html' => trusted markup]`; the context
carries `kernel`, `request`, and `user`. Malformed entries drop rather than
breaking the page, output is never escaped because only trusted plugins can
render it, and the markup rules are the login slots': inline, self-contained,
no document-level scripts.

Contracts consumed (documented in their own plugins' READMEs):
`users.account.find`, `users.account.find_email`, `users.account.find_id`,
`users.account.create`, `users.account.set_password`,
`users.account.set_active`, `users.account.update_profile`,
`users.account.delete`, `users.account.list`, `email.send`,
`database.connection`, `antispam.gate`, `antispam.screen`, `auth.user`,
`auth.step_up.confirm`, `auth.session.restamp`, `auth.session.establish`,
`auth.session.end`, `auth.remember.chains`,
`auth.remember.revoke`, `auth.remember.revoke_others`, `auth.logout.form`.
The plugin answers `auth.account_home.path` (documented in the auth README)
with its overview path when the profile service resolves, and listens on
`auth.login.approve` for deactivated accounts to defer their sign-in into
the reactivation confirmation.

## Operations

The throttle files default below `data/account/` and must stay inside the private data directory; the path boundary rejects anything that escapes it.

The plugin owns the `account_email_verifications`,
`account_password_resets`, and `account_email_changes` tables. Migrations
ship in `database/migrations/` and apply through the neutral runner:

```bash
php scripts/migrate.php --apply
```

Unverified accounts whose owners never confirm accumulate as inactive rows.
They cost nothing — they cannot authenticate, and a later registration
attempt refreshes them — but an operator who wants them gone can delete
inactive accounts that have no completed verification row.
