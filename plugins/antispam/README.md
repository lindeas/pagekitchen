# Antispam plugin

Layered anti-spam protection for forms, usable by any plugin that renders a
submission form. The plugin owns no routes and no pages; it implements a hook
contract, so integrating forms need no knowledge of its internals and keep
working — unprotected — when the plugin is disabled.

The contact plugin is the reference consumer.

## The layers, in the order they run

| Layer              | Gate            | What it stops                                  |
|--------------------|-----------------|------------------------------------------------|
| Throttling         | pre-validation  | volume: per-IP cap plus global circuit-breaker |
| Single-use nonces  | pre-validation  | replay: one captured token cannot be reused    |
| Fill-time floor    | pre-validation  | bots that submit in milliseconds               |
| Honeypot           | pre-validation  | bots that fill every field the form carries    |
| Captcha (optional) | post-validation | targeted persistent spam, when configured      |
| Content scoring    | post-validation | link-drop spam that plays the protocol well    |

Every POST attempt costs throttle budget, including rejected ones — otherwise
a bot could probe forever for free. The throttle store bounds the number of
distinct source addresses it tracks (4096) so a botnet rotating through
thousands of IPs cannot grow the file linearly with attack volume; sources
beyond the bound still cost against the global circuit-breaker, they simply
no longer earn their own key. Discarded submissions never evaporate:
honeypot and scoring discards land in a capped quarantine log with reason
codes, so false positives can be reviewed and the thresholds tuned against
real data.

## The hook contract

An integrating form fires three filters through `pk_apply_filter`. When the
antispam plugin is disabled every filter returns its default untouched, which
the form must treat as "no protection configured" and carry on.

### `antispam.fields` — protection HTML for the form

```php
$protectionHtml = pk_apply_filter('antispam.fields', '', ['kernel' => $kernel, 'form' => 'contact']);
```

Render the returned HTML inside the `<form>` element. It carries the nonce
hidden input, the honeypot field, and the captcha widget when one is
configured. Fire it on every render, including error re-renders: each render
issues a fresh nonce.

### `antispam.gate` — pre-validation screening

```php
$gate = pk_apply_filter('antispam.gate', ['verdict' => 'pass'], [
    'kernel' => $kernel, 'form' => 'contact', 'post' => $post,
]);
```

Fire on every POST before validating anything. Verdicts:

| Verdict    | Meaning          | What the form should do                 |
|------------|------------------|-----------------------------------------|
| `pass`     | nothing detected | validate and continue                   |
| `drop`     | definite bot     | pretend success, deliver nothing        |
| `reject`   | protocol failure | show `message` with HTTP `status`       |
| `throttle` | volume cap hit   | show `message` with HTTP `status` (429) |

### `antispam.screen` — post-validation screening

```php
$screen = pk_apply_filter('antispam.screen', ['verdict' => 'pass'], [
    'kernel' => $kernel, 'form' => 'contact', 'post' => $post,
    'values' => $values, 'content_field' => 'message',
]);
```

Fire after validation passes, before delivering. `values` is the validated
field map; `content_field` names the key holding the long free-text content —
links in any other field are always suspect, while the content field gets one
link free. Verdicts are `pass` and `reject` (with `status` and `message`).

## Configuration

Copy `config.example.php` to `config/plugins/antispam.conf.php` in a
deployment and adjust. Every key has a secure code default, so the protection
is fully active with no configuration at all. The keys:

| Key                     | Default                        | Controls                             |
|-------------------------|--------------------------------|--------------------------------------|
| `min_fill_seconds`      | 4                              | minimum form age at submission       |
| `max_token_age_seconds` | 7200                           | maximum nonce lifetime               |
| `rate_limit_per_ip`     | 5                              | hourly POST cap per IP, 0 disables   |
| `rate_limit_global`     | 30                             | hourly global POST cap, 0 disables   |
| `throttle_store`        | `data/antispam-throttle.json`  | throttle state file                  |
| `quarantine_store`      | `data/antispam-quarantine.log` | quarantine log file                  |
| `spam_keywords`         | a conservative built-in list   | case-insensitive keyword list        |
| `spam_score_threshold`  | 4                              | scoring threshold, 0 disables        |
| `captcha`               | empty                          | `provider`, `site_key`, `secret_key` |
| `login_captcha`         | empty                          | same shape for the login surface     |

Details:

- `throttle_store` and `quarantine_store` hold private runtime data. Writers
  refuse any path that resolves inside `public_html`, including through a
  symlink. An unsafe throttle store fails open without persisting state;
  unsafe quarantine entries are not written.
- Client addresses resolve through the core trusted-proxy boundary
  (`request.trusted_proxies` in the main configuration). Behind a reverse
  proxy or CDN that list is required for the per-IP cap to mean anything:
  without it throttling keys on the proxy's address and one bot exhausts the
  budget of all visitors at once.
- Captcha supports `turnstile`, `hcaptcha`, and `recaptcha`. Enabling it loads
  third-party JavaScript and trades away the no-JavaScript baseline for the
  form — it is the escape hatch for persistent targeted spam, off by default.
  Verification fails closed: an unreachable provider means no delivery.
  A fourth provider, `challenge`, is self-hosted: a distorted character
  image rendered locally and inlined as a data URI — an arithmetic question
  on hosts without the GD extension — so it needs no keys, no JavaScript,
  no third-party traffic, and no CSP widening. It is honestly the lighter
  proof: distorted text stops generic botnets and the attempt budgets bound
  brute force, but a targeted attacker with modern OCR adapts, and visual
  challenges are inherently inaccessible to blind visitors. Its state lives
  in the feature session: one active challenge per session and surface,
  minted once and reused across re-renders and tabs until it is solved or
  expires, so a refresh never invalidates the image the visitor is reading.
  The surfaces are independent because success consumes — solving the login
  challenge must not kill the image a contact tab is still showing. Failure
  keeps the challenge, because mistyping is human and the budgets bound
  guessing either way.
  The auth plugin's optional login humanity proof is served from the
  independent `login_captcha` configuration section — same shape, separate
  switch. Surfaces are separate on purpose: an operator can protect forms,
  login, or both, with different providers when that serves them. When the
  auth plugin requires the proof, this plugin renders the widget and
  verifies the answer through the documented `auth.login.captcha_widget`
  and `auth.login.captcha_verify` filters. No coupling exists in either
  direction — auth decides when the proof is required, this plugin only
  provides it, and with the login section unconfigured the filters pass
  their values through untouched.
- The fill-time floor measures the session's first contact with the form, not
  each nonce, so legitimate retries after a validation error are never
  punished. Bots that keep one session per message are still stopped cold;
  patient bots are the throttle's job in every design.
- Nonces use the shared feature session provided by `$kernel->session()`.
  They start it only when a protected form is rendered or submitted, and they
  coexist with contact flashes and authentication state below separate keys.

## Operational state

`Pipeline::stats()` exposes throttle counts per IP, the global count, store
health, and the quarantine size as a read-only array — the read API a future
admin interface consumes instead of parsing files. Quarantined submissions
and the throttle store are private data: they are written with group-only
permissions and their configured paths are refused outright when they would
resolve inside the public document root.
