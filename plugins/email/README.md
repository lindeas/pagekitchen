# Email plugin

Neutral transactional mail delivery for every plugin: one send pipeline with
transport abstraction, a file-backed retry spool, and the shared template
inventory behind registration, password reset, invitation, and security
notice flows. The plugin owns no routes and renders no pages; other plugins
consume it exclusively through the documented hook contract, so no consumer
ever references this plugin's classes and either side can be absent without
breaking the other.

## The contract

Consumers fire one filter and read the result array:

```php
$result = pk_apply_filter('email.send', [
    'sent' => false,
    'status' => 'unavailable',
    'message_id' => null,
    'error' => 'No email provider is enabled',
], [
    'kernel' => $kernel,
    'message' => [
        'to' => 'person@example.com',       // required, validated
        'subject' => 'Reset your password', // required, single line
        'template' => 'password-reset',     // required, a plain file stem
        'variables' => ['user_name' => 'Ada', ...],
        // optional: reply_to, site_name, source,
        // templates_dirs (your plugin's Views/emails first), headers
    ],
]);
```

Result statuses:

| Status        | Meaning                                             |
|---------------|-----------------------------------------------------|
| `sent`        | the transport accepted the message                  |
| `spooled`     | transport failed; the message is queued for retry   |
| `failed`      | invalid input, or transport failed with no spool    |
| `suppressed`  | a `before_send` listener vetoed delivery            |
| `unavailable` | no email provider is enabled (pass-through default) |

For a visitor-facing flow, `sent` and `spooled` both count as success: the
provider accepted responsibility and its retry queue owns delivery from
there. `unavailable` means the deployment has no mail capability at all and
the consumer decides what that means — the contact form, for example, shows
its not-configured error rather than pretending.

Two observability hooks surround delivery:

- `email.before_send` (filter) — veto point for bounce suppression or rate
  caps. Receives `['send' => true]` plus context `to`, `template`, `spec`;
  return it with `'send' => false` and a `suppression_reason` to stop
  delivery before any work happens.
- `email.after_send` (action) — fires for every terminal outcome with `to`,
  `template`, `status`, `error`, `message_id`. Logging and metrics plugins
  hang here; listener failures never break delivery.

## Configuration

Copy `config.example.php` to `config/plugins/email.conf.php`. Every key has
a secure default — a deployment with no file sends through the host MTA with
spooling enabled.

| Key                  | Default              | Purpose                              |
|----------------------|----------------------|--------------------------------------|
| `transport`          | `mail`               | `mail` or `file`; others fail closed |
| `from`               | no-reply at host     | sender address for transactional mail|
| `site_name`          | `PageKitchen`        | name in the HTML layout              |
| `spool`              | `true`               | retry queue for failed deliveries    |
| `spool_dir`          | `data/email-spool`   | retry queue location                 |
| `retry_attempts`     | `8`                  | deliveries before dead-lettering     |
| `retry_base_seconds` | `60`                 | first backoff interval               |
| `outbox_dir`         | `data/email-outbox`  | file transport output                |

Transports:

- `mail` hands the message to the host MTA through PHP's mail function with
  the envelope sender set, falling back to a parameterless call on hosts
  that reject the envelope-sender argument. Deliverability beyond that —
  SPF, DKIM, DMARC, reverse DNS — is MTA and DNS configuration outside this
  plugin's reach.
- `file` writes complete `.eml` messages below `outbox_dir`. Development and
  tests use this; it never pretends a mail infrastructure exists.

An unrecognized transport fails every send rather than silently falling back
to `mail`, because pretending a delivery path the operator never configured
is how password resets evaporate unnoticed.

## Reliability: the spool

Static-first means no daemon and no database, so the retry queue is plain
files below `data/`:

- A failed send is spooled as a fully rendered envelope — headers and body,
  not a template reference. Retrying never re-renders, and editing a
  template never alters mail already in flight. Rendering bugs (missing
  templates) are caller bugs and are never spooled.
- Retries use exponential backoff: base seconds, doubling per attempt,
  capped at one hour. The first retry waits one interval rather than
  hitting the same failure the initial send just hit.
- After `retry_attempts` failures the entry moves into `dead/` and stays
  there. Mail is never silently discarded: a dead letter is operator-visible
  state with the recipient, attempt count, and last error preserved.
- Entries appear by atomic rename and workers claim them by rename, so a
  web request and a cron worker can never deliver the same message twice.
  Claims abandoned by a killed worker return to the queue after ten minutes —
  processing takes seconds, so a claim that old means the worker is dead, and
  mail must never strand in limbo invisible to every later drain.
- An entry that cannot parse at all is corrupt and can never become
  deliverable, so it dead-letters immediately as `corrupt-<id>` rather than
  being re-read by every drain forever. The atomic-write discipline means
  corruption points at outside interference, and the evidence stays on disk.

Retry runs two ways. Successful sends trigger a small opportunistic drain
(three entries, so a web request never becomes a mail run). The reliable
mechanism is cron running the worker:

```
php plugins/email/scripts/spool-drain.php
php plugins/email/scripts/spool-drain.php --stats
```

The drain exits non-zero when entries dead-lettered in that run — a cron
wrapper surfaces the failure once rather than repeating forever — while
`--stats` exits non-zero whenever dead letters exist at all, prints the
queue without sending, and suits monitoring checks. Clearing a dead letter
is a deliberate operator act: delete or requeue the file after the
underlying cause is fixed.

## Templates

Templates are plain file pairs: `<name>.txt` required, `<name>.html`
optional. Resolution checks the sender's `templates_dirs` first, then this
plugin's inventory, and the pair resolves as a unit from one directory —
mixing one sender's text with another's HTML would render a message whose
parts tell different stories. Substitution is `{{variable}}` placeholders
plus `{{#key}}...{{/key}}` conditionals that render only when the variable
is present and non-empty.

Escaping differs by format on purpose. Text templates substitute raw — there
is no markup to break. HTML templates escape every `{{variable}}` because
user-controlled names and subjects flow through them, and raw substitution
is script execution in every webmail client. The rare trusted-HTML variable
opts out explicitly with triple braces `{{{variable}}}`.

When both parts exist the message goes out as multipart/alternative inside a
neutral transactional layout (site-name header, content card, automated-
message footer, inline styles only — email clients strip everything else). A
text-only template sends plain text; the pipeline never invents rich content
the author did not write.

Two caller mistakes fail loudly instead of shipping broken mail: a template
that does not exist, and a render that leaves placeholders unfilled. A
surviving `{{variable}}` means a missing variable — optional content lives
inside collapsing conditionals precisely so absence never leaves residue —
and sending it would hand the recipient instructions to open a literal
`{{reset_url}}` while the operator never finds out. Both mistakes return
`failed` before any transport work and are never spooled, because retrying
them would only retry the same bug. A template that genuinely needs literal
braces in output passes them through a variable.

### The transactional inventory

Five neutral templates ship in `Views/emails/`, each as a text/HTML pair:

| Template               | Variables                                                     |
|------------------------|---------------------------------------------------------------|
| `registration-welcome` | user_name, verification_url?, login_url?                      |
| `password-reset`       | user_name, reset_url, expires_hours                           |
| `email-change`         | user_name, confirm_url, expires_hours                         |
| `invitation`           | inviter_name, invitation_url, expires_hours, invitation_note? |
| `security-notice`      | user_name, notice_text, event_time, event_ip?, security_url?  |

Every template also receives `site_name`. The optional variables drive
conditional blocks: a registration mail without `verification_url` simply
omits the verify section. These are the flows the account-series plugins
need; consuming plugins with their own templates pass `templates_dirs` and
never touch this inventory.

## Security properties

- Recipient, subject, sender, and custom headers are all validated or
  sanitized against CRLF injection; invalid input never reaches a transport.
  Custom headers extend but can never override the structural set
  (Message-ID, MIME framing), so a caller cannot produce mail that poisons
  threading or filtering.
- Message-ID and Date are always present and correct; subjects with non-ASCII
  characters encode as RFC 2047 encoded-words. Spam filters treat missing or
  malformed versions of these as negative signals.
- `Auto-Submitted: auto-generated` and `X-Auto-Response-Suppress: All` mark
  every message so auto-responders know not to answer — the RFC-aware honor
  the first, the Exchange family the second. MIME parts encode as
  quoted-printable rather than 8bit because the long tail of broken relays
  mangles 8bit mail, and the sender carries the site name as its display
  name, the shape every transactional sender uses.
- Spool and outbox directories are confined below `data/` through the same
  symlink-aware path discipline the auth plugin uses. Message content is
  private data and must never resolve into the document root.

## What this plugin deliberately does not do

- No SMTP transport yet. The transport abstraction is shaped for one — a
  socket client with authentication and TLS slots into the same pipeline —
  but no reference implementation exists to port, and building one blind
  would be speculative surface. Deployments needing authenticated relay
  should configure their host MTA, which is the operationally correct answer
  for the single-node deployments this engine targets anyway.
- No HTML auto-conversion from text. The reference implementation guesses
  rich structure out of plain text; guessing wrong produces mangled mail,
  and authors who want HTML write the half-dozen lines of template.
- No queue priorities, no batching, no rate shaping. Transactional mail is
  low-volume by nature; the spool exists for reliability, not throughput.

## Runtime state

`data/email-spool/`, `data/email-spool/dead/`, and `data/email-outbox/` are
runtime data: never commit them, never expose them below `public_html`.
