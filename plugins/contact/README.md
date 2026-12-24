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

Configure delivery by copying `config.example.php` to
`config/plugins/contact.conf.php` and editing it:

```php
return [
    'recipient' => 'contact@example.com',
    'transport' => 'mail',
    'from' => '',
    'spool' => 'data/contact-mail',
];
```

## Navigation entry

The plugin appends its page to the main navigation automatically — a contact form nobody can find is not a feature. The entry is labeled `Contact` by default, appears last, and is never duplicated when the configured navigation already points at the contact path. `navigation_label` renames the entry, and an empty label disables it for sites that place their own contact link elsewhere in the navigation order.

## Transports

- `mail` sends through PHP's configured `mail()` transport. Use this for production when the host has working outgoing mail.
- `file` writes complete messages below `contact.spool`. Use this for local development and tests. The default `data/contact-mail` directory is runtime data and must not be committed. The spool contains private messages and must never be placed below `public_html` or resolve into it through a symlink.

`recipient` must be a valid email address. `from` may be empty; the plugin then derives a simple `no-reply` address from `site.base_url`.

## Spam protection

Protection is deliberately not part of this plugin. The controller fires the
`antispam.*` hook contract at the three decision points — protection fields
in the form, a pre-validation gate on every POST, and a post-validation
content screen — and honors the verdicts. When the antispam plugin is
enabled it answers those hooks with its layered defense; when nothing does,
the filters pass their defaults through and the form works unprotected. The
contract and the layers are documented in `plugins/antispam/README.md`.

What remains here is what belongs to the form itself: server-side validation,
single-line header fields that cannot carry CR/LF characters, the visitor's
address used only as `Reply-To` and never as `From`, and a session flash
message after successful delivery so a browser refresh cannot silently send
the same message again. The flash uses the shared feature session provided by
`$kernel->session()` and is started only when the contact form is used; the
static core still does not require sessions.
