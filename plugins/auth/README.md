# Authentication plugin

The `auth` plugin is PageKitchen's optional password-authentication module.
It provides login and logout routes, hardened PHP session handling, CSRF
protection, login throttling, a small account contract, and enforcement support
for non-public plugin routes.

It is disabled by default and has no database dependency. A basic static site
does not load it, does not start an authentication session, and does not need
SQLite, MariaDB, or any user table.

The plugin is deliberately not a registration, profile, notification, or
two-factor system. Those features belong to separate plugins and integrate
through the contracts below.

## Activation

Enable the core capability and the plugin in `config/pagekitchen.conf.php`:

```php
'auth' => ['enabled' => true],
'plugins' => ['enabled' => ['auth']],
```

Copy `plugins/auth/config.example.php` to:

```text
config/plugins/auth.conf.php
```

The secure code default is an empty account list: authentication can be
enabled, but nobody can log in until an account provider exists. Configuration
details belong to the plugin file, never to a plugin section in the main
config file.

The automatic navigation entry is the site's single identity menu item.
Anonymous visitors see the configured `Log in` label linking to the login
page. Authenticated visitors see their display name — falling back to the
username — linking to the account home when a plugin provides one through
`auth.account_home.path`, or to the login path otherwise, which renders the
session page and logout form for them as the fallback account menu. An
authenticated visitor asking for the login page redirects to the account
home when one answers, the same way most platforms behave. This is safe for
static rendering because resolution is engagement-aware — a request with no
active session and no session cookie cannot carry authentication state, so
it never pays an identity check or a session file. First-time and cookieless
visitors therefore cost exactly what they cost without authentication
enabled.

### The account home contract

Account-management features answer one filter with their overview path:

```php
pk_register_filter('auth.account_home.path', static function (mixed $path, array $context): mixed {
    // Answer only when the feature is genuinely operable on this kernel —
    // a degraded deployment must fall back to the classic session page
    // rather than strand authenticated visitors on an unavailable notice.
    return $operable ? 'account' : $path;
});
```

The answer is validated down to a safe internal application path before
anyone uses it: external or protocol-relative answers, malformed input, and
the authentication endpoints themselves are refused and read as no answer.
An empty pass-through means the classic world — the navigation entry and
the login page keep pointing at this plugin's own session page. The account
plugin is the reference consumer: it answers only when its profile service
resolves, so a mid-migration deployment degrades instead of redirecting
authenticated visitors into the unavailable notice, which would strand them
without even the logout control.

### The logout control for account features

Signing out is a state-changing POST to this plugin's `logout` route with
this plugin's session CSRF token, so consumers must never rebuild the form
themselves. The `auth.logout.form` filter renders it as trusted markup —
the same partial the session page itself uses — for an engaged authenticated
visitor, and passes its input through untouched for anyone else, because a
logout control without a session is meaningless and minting the token would
start a session for traffic that never had one. Account-management pages
embed whatever the filter returns; pass-through empty simply renders no
control.

## Configuration-backed accounts

The dependency-free account directory reads owner-managed password hashes from
`auth.users`:

```php
'users' => [
    'admin' => [
        'id' => 'admin',
        'password_hash' => '$2y$...',
        'display_name' => 'Site administrator',
        'roles' => ['admin'],
        'active' => true,
        'data' => [],
    ],
],
```

Generate a hash with PHP and store only the hash:

```bash
read -s -p 'Password: ' password; printf '\n'; printf '%s' "$password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'; unset password
```

This keeps the plaintext password out of shell history. Use a shell with a
hidden-input `read` builtin, such as Bash.

Entries may also be written as a list when each carries an explicit
`username` key. Invalid entries are ignored. Duplicate ids keep the first
entry.

| Field           | Required | Meaning                                      |
|-----------------|----------|----------------------------------------------|
| `id`            | no       | stable opaque identity; defaults to username |
| `username`      | yes      | login name, or the array key                 |
| `password_hash` | yes      | hash accepted by `password_verify()`         |
| `display_name`  | no       | label shown after login                      |
| `roles`         | no       | authorization role names                     |
| `active`        | no       | inactive accounts cannot log in              |
| `data`          | no       | small provider-owned metadata array          |
| `revocation`    | no       | monotonic seed, see below                    |

The `id` should not change when profile data changes. Session revocation does
not depend on the id alone: the remembered fingerprint covers the password
hash, active state, username, roles, and the revocation seed when the
provider carries one. Changing any of them invalidates the session at its
next revalidation.

Those fields alone make the fingerprint reversible: mutate and exactly
revert, and it returns to a value it already had, so sessions and chains that
never validated during the mutation window silently resurrect. A provider
whose accounts can mutate must therefore mix in `revocation` — an opaque
monotonic seed it increments on every mutation of the fingerprinted fields —
which makes each fingerprint value single-use. Configuration accounts carry
none because they cannot change at runtime, which is the one case that cannot
recur.

## External account providers

Database-backed products normally keep accounts in product-owned schema. The
bundled `users` plugin is the reference implementation of this contract and
the right choice when a product has no account schema of its own. A custom
provider lives in a separate downstream plugin; this plugin must not know
their classes or tables. A provider whose only job is feeding this plugin
should declare a hard dependency on `auth` in its manifest so it never loads
pointlessly; broader account plugins like `users` integrate optionally
instead. A provider answers one or both lookup filters:

```json
"requires": {
  "plugins": ["auth"]
}
```

```php
pk_register_filter('auth.account.find', static function (mixed $account, array $context): mixed {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof \PageKitchen\Core\Kernel
        || $kernel->plugins()?->isLoaded('example-accounts') !== true) {
        return $account;
    }
    // Return the normalized account shape for $context['username'], or leave
    // $account/null unchanged when this provider does not know the name.
    return $account;
});

pk_register_filter('auth.account.find_id', static function (mixed $account, array $context): mixed {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof \PageKitchen\Core\Kernel
        || $kernel->plugins()?->isLoaded('example-accounts') !== true) {
        return $account;
    }
    // Return the account for $context['id']; needed for session revalidation.
    return $account;
});
```

The record must use the same normalized shape described above, including
`password_hash` and `active`. The provider owns its schema, migrations, and
lookup implementation. The neutral plugin still owns password verification,
session creation, throttling, and revocation checks. Returning no record lets
the configuration-backed directory act as a fallback. The per-kernel
`isLoaded` guard matters because hook registration is process-global in tests
and long-running PHP processes; without it one kernel's account provider could
answer in another kernel where that provider is disabled.

Because `find_id` is called during periodic revalidation, an external provider
must implement it as well as `find`. Otherwise every authenticated session is
revoked at the first revalidation. Temporary provider exceptions do not cause
a mass logout; the session is retried on a later request.

## Runtime access

Consumers ask for the current user through the neutral filter:

```php
$user = pk_apply_filter('auth.user', null, ['kernel' => $kernel]);
```

The result is `null` or an array with `id`, `username`, `display_name`,
`roles`, and `data`. Password hashes and revocation fingerprints are never
exposed. When no provider is loaded the value stays `null` and optional
integrations must accept that pass-through result.

Resolution is engagement-aware: with no active session, no session cookie,
and no remember-me cookie the filter returns `null` without starting one, so
speculative use in page furniture is safe for anonymous traffic. A presented
remember-me cookie counts as engagement because it authenticates without a
session; resolution then consumes and rotates the chain, which is exactly the
work the cookie pays for.

## Route access enforcement

Plugin routes remain public by default. A plugin route can require an
authenticated user through its route definition:

```php
pk_register_plugin_route('example', 'example', [
    'access' => 'authenticated',
    'methods' => ['GET'],
    'dispatcher' => $dispatcher,
]);
```

Role requirements use the array form:

```php
'access' => [
    'roles' => ['admin'],
],
```

Unauthenticated GET and HEAD requests are redirected to the login page with a
safe internal return path, including non-routing query parameters. Set
`'redirect' => false` in the array form for machine endpoints that should
receive a plain 403 instead. Authenticated users without a required role
always receive 403. Core owns the enforcement point but no authentication
mechanism: with no auth provider, every non-public route denies cleanly
rather than failing open.

The only string values are `public` and `authenticated`. The array form may
contain only `role` (one string), `roles` (a list of strings), and `redirect`
(a boolean). Unknown strings, unknown array keys, empty role names, and other
shapes are rejected when the route is registered. In particular,
`'access' => 'admin'` is invalid rather than meaning the admin role. When
several roles are listed, any one matching role is sufficient. Role matching
is case-sensitive and exact.

The `auth.access` decision array has this shape:

```php
[
    'allowed' => false,
    'status' => 403,
    'message' => 'Forbidden',
    'redirect' => '',
    'user' => null,
]
```

Only the exact boolean `true` in `allowed` permits the route. Missing or
malformed values deny. `status` must be a 4xx or 5xx integer. `redirect` is
already deployment-specific when a provider supplies it; core does not treat
it as a path or validate it as a public URL. Filters must therefore produce
only trusted internal locations.

## Login extension points

These contracts exist so downstream products can restore proven
multi-field sign-in, two-factor, reactivation, and redirect behavior without
editing the neutral plugin.

| Hook                        | Type   | Purpose                                  |
|-----------------------------|--------|------------------------------------------|
| `auth.login.pre_auth`       | filter | reject before password verification      |
| `auth.login.approve`        | filter | defer or reject after valid credentials  |
| `auth.login.success`        | action | observe or scope a completed login       |
| `auth.login.failure`        | action | observe a credential or approval failure |
| `auth.login.redirect`       | filter | replace the final post-login location    |
| `auth.login.form.fields`    | filter | render extra credential input fields     |
| `auth.login.form.controls`  | filter | render alternative sign-in controls      |
| `auth.login.form.links`     | filter | render recovery and registration links   |
| `auth.login.captcha_widget` | filter | render the required captcha widget       |
| `auth.login.captcha_verify` | filter | verify the login captcha proof           |
| `auth.logout`               | action | observe a completed logout               |
| `auth.account.find`         | filter | look up an account by username           |
| `auth.account.find_id`      | filter | look up an account by stable id          |
| `auth.remember.store`       | filter | replace remember-me token storage        |
| `auth.remember.theft`       | action | observe cloned-cookie chain revocation   |
| `auth.remember.chains`      | filter | list one account's chains for overviews  |
| `auth.remember.revoke`      | filter | revoke one chain, owner-scoped           |
| `auth.remember.revoke_others` | filter | revoke all but the presented chain     |
| `auth.step_up.verify`       | filter | verify a non-password step-up proof      |
| `auth.step_up.confirm`      | filter | confirm a fresh proof of identity        |
| `auth.step_up.recent`       | filter | read the session's recent proof stamp    |
| `auth.step_up.success`      | action | observe a completed step-up proof        |
| `auth.step_up.failure`      | action | observe a failed or throttled step-up    |
| `auth.session.restamp`      | filter | adopt the new fingerprint after change   |
| `auth.session.establish`    | filter | complete a deferred login into a session |
| `auth.session.end`          | filter | end the current authentication           |
| `auth.account_home.path`    | filter | provide the authenticated account home   |
| `auth.logout.form`          | filter | render the logout control as markup      |

`auth.login.pre_auth` receives and returns `['errors' => []]`; the first
error is shown and the password is not checked. Rejecting a sign-in
based on an additional form field is the proven use case. A malformed return value is a broken security control and
fails closed with a generic error rather than silently allowing the login.

`auth.login.approve` receives and returns:

```php
[
    'approved' => true,
    'message' => '',
    'redirect' => '',
]
```

A two-factor or reactivation plugin can store pending state, return
`approved => false`, and supply an internal application path in `redirect`.
External redirect URLs are refused; query parameters and fragments in the
internal target are preserved. An external or malformed redirect is not a
valid deferred flow: it becomes an observable login failure instead. If no
redirect is given, `message` is shown as the login failure.

The chain also runs for a deactivated account whose password just matched,
but seeded rejected: approval there is never the listener's to grant, and
the account can never reach a session through it. A listener supplying a
valid internal redirect produces the deferred flow — the reactivation use
case — while any other outcome fails byte-identically to a wrong password,
because a distinguishable failure would confirm both the account and its
secret. Listeners must pass an already-rejected approval through untouched
so deferral claims compose in registration order. The public account shape
carries the `active` flag so listeners can tell the two seedings apart.

A deferred login is not authenticated yet. After the downstream verification
succeeds, the trusted verification plugin completes it through the service
API:

```php
$user = AuthService::forKernel($kernel)->establishSession(
    $accountId,
    $rememberMe,
    'two_factor',
    ['request' => $request, 'ip' => $ip]
);
```

The method re-reads the account by stable id, refuses missing or inactive
accounts, rotates the session id, establishes authentication, and emits the
normal success hook with the supplied source. It returns the public user or
`null`. Pending verification state must be server-side session state owned by
the verification plugin; a client-supplied account id is not proof that the
password already matched.

Password and role changes intentionally revoke other sessions. In the same
trusted workflow that successfully changes the current account's password,
call `restampSession($accountId)` so the acting user is not logged out at the
next revalidation. Do not call it as a general refresh routine: using it
after somebody else's change would weaken revocation.

### Neutral consumption for sibling plugins

Plugins must not reference this plugin's classes, so everything a sibling
feature needs is also exposed as per-kernel-guarded filters. Where the
plugin is not loaded — or no filter answers — the pass-through `null` comes
back and consumers degrade to their clean-skip path:

| Filter                        | Context               | Returns                           |
|-------------------------------|-----------------------|-----------------------------------|
| `auth.step_up.confirm`        | method, proof, ip     | the confirmStepUp result array    |
| `auth.step_up.recent`         | max_age, methods      | the stamp or null                 |
| `auth.session.restamp`        | account_id            | the restamped public user or null |
| `auth.session.establish`      | account_id, see below | the public user or null           |
| `auth.session.end`            | —                     | true after acting                 |
| `auth.remember.chains`        | account_id            | overview array, see below         |
| `auth.remember.revoke`        | account_id, selector  | `['revoked' => bool]`             |
| `auth.remember.revoke_others` | account_id            | `['revoked' => ?int]`             |

`auth.remember.chains` returns `['available' => bool, 'chains' => rows,
'presented' => ?selector]`. Rows are public-safe — selector, created_at,
last_used_at, expires_at — because validator hashes and the revocation
fingerprint never leave the service. `available` is false when the backing
store predates the listing half of the store contract: a store that cannot
list must read as "overview unavailable", never as a false empty, because
"no sessions anywhere" would be a security-relevant lie. Revocation is
owner-scoped inside the service — a selector that belongs to another
account revokes nothing — so consumers can pass user input straight through.
`revoke_others` keeps the chain the current request presents and reports
null rather than a count when the store cannot list, because partial
revocation presented as complete is worse than none. The account plugin's
security overview is the reference consumer.

`auth.session.establish` is the filter form of the deferred-completion
service call for loosely coupled consumers, with context keys `account_id`,
`remember_me`, `source`, and `ip`: it re-reads the account by stable id,
refuses missing or inactive accounts, rotates the session id, and emits the
normal success hook with the supplied source. Only call it after the
consumer's own server-side pending state verified — the account id alone
proves nothing. `auth.session.end` terminates the current
authentication exactly like the logout control, revoking the presented
remember chain with it; lifecycle operations consume it after deactivation
or deletion because a session must not outlive the account state that
invalidates it.

`auth.login.pre_auth`, `auth.login.approve`, and `auth.login.success` receive
`form_data` with the username and remember-me choice but no password. They
also receive `raw_post` because extension-owned login fields may be needed.
It contains the password. Hook implementations must never log it, store it,
or send it to a third party.

`auth.login.success` runs after the authenticated session exists and before
the redirect. Its context includes the public `user`, `remember_me`, and
`source` (`password` or the deferred completion source). `auth.logout` runs
after authentication state has been cleared and receives the last public user
array when one existed.

`auth.login.failure` observes throttled, pre-auth, wrong-credential, and
non-deferred approval failures. Its context contains only safe metadata: `kernel`,
`username`, `ip`, `status`, `message`, `retry_after`, `remember_me`,
`source`, `time`, and `throttle` with `pair_attempts`, `ip_attempts`,
`global_attempts`, and `limited_buckets`. It deliberately does not receive
the password, raw POST, form data, or the request object. A deferred approval
with a verification redirect is not a failure event. The captcha status is
`captcha` when the required humanity proof fails.

`auth.login.captcha_widget` and `auth.login.captcha_verify` implement the
optional login captcha described in the protection section below. The widget
filter receives an empty string and returns trusted markup for inside the
credential form; it fires only when the requirement is active for the
visitor's address. The verify filter receives `null` plus `post` (raw POST,
which contains the password — the same secrecy rules as above apply) and
`ip`, and the chain's final value decides: exactly boolean `true` passes,
`null` means no provider is present and the requirement stays inert, and
anything else fails closed because a broken provider is a broken security
control. A plugin that is not configured to provide captcha must pass the
value through untouched rather than answering.

## Persistent remember-me tokens

Remember-me is persistent authentication, so it is built from rotating
selector/validator token chains rather than long-lived sessions. The cookie
carries `selector:validator`; storage keeps only the validator hash, so a
leaked token table does not leak usable credentials. Every consumption —
which happens only when no valid authenticated session exists — rotates the
validator through an atomic compare-and-swap and re-issues the cookie. An
attacker who clones a cookie therefore cannot coexist with the victim: the
first consumption rotates the chain, and the second presenter of the stale
validator matches neither the current nor the freshly rotated previous hash,
which reads as theft. Theft revokes the whole chain for victim and thief
alike, expires the browser cookie, and fires `auth.remember.theft` with the
account id, selector, client address, and time — never token material.

Browsers restore many tabs at once, and every tab presents the same cookie
concurrently. A short race window (`remember.rotation_grace`, default 30
seconds) keeps the immediately previous validator acceptable without
rotating, so legitimate tab storms never read as theft. A replay outside
that window, or any window when grace is zero, is theft.

Chains carry the account revocation fingerprint from issuance time. Password
changes, deactivation, and role changes alter that fingerprint, so every
chain dies passively at its next presentation with no write-time wiring
between plugins. Logout revokes the presented chain server-side, and an
explicit fresh login with the checkbox unchecked revokes it too — the user
said the device must not persist, and it must not.

| Key                       | Default                          | Meaning                           |
|---------------------------|----------------------------------|-----------------------------------|
| `remember.enabled`        | `true`                           | master switch; hides the checkbox |
| `remember.lifetime`       | `2592000` (30 days)              | lifetime, sliding at rotation     |
| `remember.rotation_grace` | `30`                             | race window; 0 disables it        |
| `remember.store_file`     | `data/auth/remember-tokens.json` | static-first storage path         |

Chain expiry slides forward at every rotation, so a chain in active use
never dies of old age. That matches the proven persistent-login expectation,
at the cost documented in the architecture notes.

The default storage is one locked JSON document inside the private data
directory — enough for small sites because consumption is rare and rows are
few. Writers serialize through a lock file and publish by atomic rename, so
concurrent readers only ever see complete documents. Database-backed products replace the whole store through the
`auth.remember.store` filter, which receives the file-backed default and
returns an object implementing the documented contract: `find`, `create`,
`rotate` (atomic compare-and-swap reporting whether it applied), `delete`,
`deleteForAccount`, and `prune`. The bundled `users` plugin is the reference
implementation. A later additive extension adds `listForAccount` for the
security overview; it is deliberately not part of the mandatory completeness
probe, because requiring it would reject every existing custom store.
Consumers probe for the method and degrade honestly when it is missing. A partial implementation disables the feature rather than
rotating half-way, and storage failures refuse authentication without
deleting anything, because a storage hiccup must never become mass token
loss. Successful resumption fires `auth.login.success` with the source
`remember`, so audit consumers can tell it apart from fresh credential
proofs.

## Step-up confirmation for sensitive operations

Credential and account changes — password or email changes, two-factor
management, lifecycle operations — must demand fresh proof of identity
rather than trusting the session alone, because a hijacked or unattended
session must not be enough to redefine the credentials it runs under. The
auth plugin owns one neutral contract so every consumer shares the same
rules instead of improvising its own:

```php
$auth = AuthService::forKernel($kernel);

// Verify fresh proof. Password is the built-in method; other methods
// verify through the auth.step_up.verify filter.
$result = $auth->confirmStepUp('password', ['password' => $plain], $kernel->clientIp());
// ['verified' => bool, 'status' => 'verified'|'failed'|'throttled'|'unavailable', 'retry_after' => int]

// Or trust a recent proof when the operation tolerates it.
$stamp = $auth->recentStepUp(600);                  // any method, at most ten minutes old
$stamp = $auth->recentStepUp(600, ['password']);    // restricted to methods the consumer trusts
```

The rules consumers rely on:

- Verification always uses the account's *current* credential state, never
  the session's issuance-time copy — a password changed since the session
  began is the password that counts.
- Every attempt, whatever the method, costs the same username+IP budget as
  login guessing, because an unthrottled confirmation endpoint is a
  verification oracle for exactly the same credentials. A throttled attempt
  verifies nothing — not even the correct password. Any successful
  deliberate proof clears the budget again: it is the frequency class of a
  password login — rare and user-initiated — unlike automatic remember-me
  resumptions, which never clear anything. The pair key scopes to the
  session's own account, so nobody else can exploit the clearing.
- Success stamps the session with method and time; a failed proof never
  overwrites a surviving earlier stamp. The stamp rides the session payload
  and dies with it — there is no separate elevation state to revoke.
- `auth.step_up.verify` receives `false` plus context (`kernel`, `account`,
  `method`, `proof`, `ip`) and returns exactly boolean `true` when the
  proof verifies. Anything else fails closed, because a malformed verifier
  is a broken security control. Method names belong to the implementing
  plugin (`totp`, `webauthn`, and similar).
- The proof array carries secrets. It travels only to the verifying filter
  itself, is never logged, and never appears in the audit events: the
  success and failure hooks carry only method, username, status, address,
  and time.
- Transport protection belongs to the consumer: sensitive forms must carry
  CSRF tokens exactly like the login form does. Step-up without a valid
  authenticated session is `unavailable` — an expired or revoked session
  carries no authority to elevate, however present its data still is.

Consumers should check `recentStepUp` first when their operation tolerates
recency and only render a proof prompt when it returns null — that way a
user who just proved identity for one change is not interrogated again for
the next.

## Login form rendering slots

Extensions add fields and controls to the login form through three HTML
filters, never through template overrides. Each receives the accumulated
HTML string and returns it with its own markup appended:

```php
pk_register_filter('auth.login.form.fields', static function (string $html, array $context): string {
    $organization = htmlspecialchars((string)($context['form_values']['organization'] ?? ''), ENT_QUOTES, 'UTF-8');
    return $html . '<label>Organization <input type="text" name="organization" value="' . $organization . '"></label>';
});
```

- `auth.login.form.fields` renders inside the form with the credential
  inputs, before the remember-me row. Use it for additional sign-in inputs
  such as an organization code.
- `auth.login.form.controls` renders inside the form after the submit
  button. Use it for alternative sign-in controls such as a passkey button;
  client-side scripts arrive through the global `assets.scripts` filter.
- `auth.login.form.links` renders after the form. Use it for recovery and
  registration links. It is outside the form so an extension can never
  shadow or replace the credential controls.

Every slot receives the `kernel`, the `request`, the re-populated `username`,
and `form_values` — the submitted POST data minus the password and the CSRF
token, so extension fields re-populate after a failed attempt exactly like
the username does. Extension inputs submit with the form like any other
field; their values reach the lifecycle hooks through `form_data` and
`raw_post` as documented above, so a slot and its pre-auth consumer are two
ends of the same field. Slots render only on the credential form; the
authenticated session page never runs them. The emitted HTML is trusted:
filters run as server-side plugin code and their output is not escaped, so
extension values interpolated into markup must be escaped by the extension
itself. A filter chain whose final value is not a string renders nothing —
a broken extension must not take the credential controls down with it.
Themes overriding the login view must echo `$extension_fields`,
`$extension_controls`, and `$extension_links` in their documented positions;
an override that drops them silently disables every login extension on the
site.

## Sessions and login protection

The keys behind this section, all optional with secure defaults:
`navigation_label` (default `Log in`) labels the automatic main-navigation
entry; an empty string disables it. Session timing lives under `session`:

| Key                   | Default | Meaning                          |
|-----------------------|---------|----------------------------------|
| `lifetime`            | `7200`  | idle session lifetime in seconds |
| `regenerate_interval` | `1800`  | session-id rotation interval     |
| `revalidate_interval` | `30`    | revocation check frequency       |

Login protection lives under `login`; `ip_deny`, `ip_allow`, and
`captcha_after_failures` are described in the prose below. The throttle keys:

| Key                        | Default                         | Meaning                    |
|----------------------------|---------------------------------|----------------------------|
| `throttle_attempts`        | `5`                             | pair attempts per window   |
| `throttle_ip_attempts`     | `10`                            | per-address per window     |
| `throttle_global_attempts` | `100`                           | site-wide per window       |
| `throttle_window`          | `900`                           | window in seconds          |
| `throttle_max_entries`     | `1000`                          | buckets kept, floor of 100 |
| `throttle_file`            | `data/auth/login-attempts.json` | attempt store path         |

A zero budget disables that individual check.

- Sessions start only for authentication or for a feature that asks for the
  current user. Public static pages do not pay that cost merely because the
  plugin is enabled.
- Authentication uses the neutral shared feature session provided by core.
  Contact flashes, antispam nonces, and authentication state therefore coexist
  below separate keys in one session instead of competing cookie contracts.
- The shared cookie name is stable and installation-specific. Cookies are
  `HttpOnly`, `SameSite=Lax`, secure when the canonical site URL or direct
  connection is HTTPS, and narrowed to the deployment base path. If legacy or
  downstream code has already opened the request's single PHP session under
  another name, the shared contract resumes and hardens that session rather
  than starting a second one.
- Login rotates both the session id and the CSRF token, because either one may
  have been issued in an attacker-fixed anonymous session. Sessions also
  rotate periodically and expire after the configured idle lifetime. Logout
  rotates them again.
- "Remember me" never extends the session. Session cookies stay scoped to
  the browser session and expire after one configured idle lifetime, because
  a long-lived session id is an unrevocable bearer token. Persistence across
  browser sessions belongs to rotating remember-me token chains instead;
  remembered users hit the same idle timeout as anyone else and resume
  transparently through their chain.
- Login and logout forms share a session CSRF token. Logout is POST-only.
- Every password attempt is recorded and judged in one locked operation, so
  parallel requests cannot pass a separate check before failures are written.
  Budgets apply per username+IP pair, per aggregate IP, and globally. The file
  store keeps opaque hashes, not raw usernames or addresses. Successful login
  clears only the pair budget; aggregate IP and global cost remain. Only fresh
  proof of the credential clears: a remember-me resumption never does, because
  it is automatic and frequent and would let a victim's ordinary browsing
  erase an attacker's accumulated failures from a shared network address.
- Account revocation is checked periodically. Missing or inactive accounts,
  password changes, and role changes invalidate the session.
- An optional address policy can bar clients from even attempting a login:
  `login.ip_deny` and `login.ip_allow` in plugin configuration take exact
  addresses or CIDR ranges and default to empty — no policy at all. The deny
  list wins first; a non-empty allow list then bars every address it does
  not contain. Denials run before everything, so a denied client costs no
  verification time and never reaches the throttle store. The denial
  response renders the same credential-failure message, so the policy shape
  cannot be probed from the body — the timing does differ, deliberately,
  because costing nothing is the point of the policy, and knowing one is
  denied does not help an attacker evade it. Every denied attempt is audited
  through the login failure hook with the status `denied`. Entries match the
  resolved client address, not the proxy. The policy gates the login
  transport only: sessions are not address-bound, so a session established
  before or outside the policy keeps its normal lifetime.
- An optional captcha can demand humanity proof once an address accumulates
  too many failures: `login.captcha_after_failures` in plugin configuration
  defaults to zero — disabled — because captcha trades the no-JavaScript
  baseline and loads third-party scripts. The requirement keys on the
  address, never the username pair, because the form must render the widget
  before any username exists; it shares the throttle's per-address failure
  counting, which stays active for this purpose even when every throttle
  budget is zeroed. Verification runs before every other check — a missing
  or failed proof never reveals whether the credentials were any good — and
  failure audits with the status `captcha` and a message distinct from the
  credential one, because a captcha the visitor can see needs no hiding.
  The plugin owns only the decision and the counting. The proof itself is
  provided through the documented captcha hooks — the antispam plugin
  answers them when its independent `login_captcha` section is configured,
  with third-party keys or the keyless self-hosted challenge — and with no
  provider listening the requirement stays inert rather than locking anyone
  out.

Client addresses resolve through the core trusted-proxy boundary. Behind a
reverse proxy or CDN the deployment must list the proxy in
`request.trusted_proxies` in the main configuration, or every visitor shares
one throttle budget and one bot exhausts it for all. Forwarded headers are
honored only from those configured peers; anything else would let clients
rotate spoofed headers and never exhaust a budget at all.

## Runtime state

Login throttling writes `data/auth/login-attempts.json` by default. The path
must stay below the private `data/` directory, and its real target must not
escape that directory into `public_html` through a symlink. Mutations
serialize through a sibling lock file and the state file itself is only ever
replaced by atomic rename, so lockless readers — the captcha render decision
is one — never see a torn document. State is pruned on use. Each bucket keeps only the
newest timestamps needed for enforcement, and the pair/IP bucket count is
capped; attacker-chosen usernames and addresses cannot grow the file without
bound.

`AuthService::throttleAttempts()` is the service read API for future
operational interfaces. It returns `pairs`, `ips`, and `global` counts and
timestamps keyed by opaque hashes; an admin interface must not parse the JSON
file directly.

## Boundaries

- No database server, SQLite file, schema, or migration is required.
- No user registration, password reset, profile editing, or user administration
  is included.
- No two-factor method is included; deferred approval is the integration seam.
- No product-specific account scoping or domain logic belongs in this plugin.
- Plugin bootstrap performs registration only and starts no session.
- Static content remains available when authentication is disabled or when no
  account provider is configured.
