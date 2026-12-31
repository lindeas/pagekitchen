# Contact plugin

The `contact` plugin provides the public contact page at `?page=contact` in the default query route mode. It is optional and does not require a database or authentication.

Plugin routes win over content pages, so a `content/pages/contact.md` file is safe to keep: it renders only while the plugin is disabled, and enabling the plugin takes the address over. The upstream demo content uses exactly that pattern — a signpost page that the form replaces.

## Enable it

Enable the plugin in `config/pagekitchen.conf.php`:

```php
'plugins' => ['enabled' => ['contact', 'antispam']],
```

The antispam plugin is not required — the form works without it — but it is
the difference between a contact form and a spam magnet. Everything the form
does not protect is unprotected: there is no fallback token check, no
throttle, nothing. Do not run a production form without it.

Delivery goes through the neutral email contract, so the `email` plugin (or
another provider answering the same contract) must be enabled for messages
to reach anyone. Without a provider the form reports honestly that delivery
is not configured rather than pretending. Transport, sender identity,
spooling, and retry all belong to the provider — see
`plugins/email/README.md`.

Configure the recipient by copying `config.example.php` to
`config/plugins/contact.conf.php` and editing it:

```php
return [
    'recipient' => 'contact@example.com',
];
```

## Navigation entry

The plugin appends its page to the main navigation automatically — a contact form nobody can find is not a feature. The entry is labeled `Contact` by default, appears last, and is never duplicated when the configured navigation already points at the contact path. `navigation_label` renames the entry, and an empty label disables it for sites that place their own contact link elsewhere in the navigation order.

## Delivery

The plugin composes the notification — recipient from its own configuration,
the visitor's address as `Reply-To`, never as `From` — and hands it to the
`email.send` contract. Accepted and spooled results both count as success
for the visitor, because the provider's retry queue owns delivery from
there. The notification template `Views/emails/contact-notification.txt`
lives here with the plugin, because its shape is contact's own business; the
provider renders it through the shared engine.

## Spam protection

Protection is deliberately not part of this plugin. The controller fires the
`antispam.*` hook contract at the three decision points — protection fields
in the form, a pre-validation gate on every POST, and a post-validation
content screen — and honors the verdicts. When the antispam plugin is
enabled it answers those hooks with its layered defense; when nothing does,
the filters pass their defaults through and the form works unprotected. The
contract and the layers are documented in `plugins/antispam/README.md`.

What remains here is what belongs to the form itself: server-side validation,
subject normalization that flattens CR/LF before it can become an injected
header line, the visitor's address used only as `Reply-To` and never as
`From`, and a session flash message after successful delivery so a browser
refresh cannot silently send the same message again. The flash uses the shared feature session provided by
`$kernel->session()` and is started only when the contact form is used; the
static core still does not require sessions.
