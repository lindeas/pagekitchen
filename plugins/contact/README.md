# Contact plugin

The `contact` plugin provides the public contact page at `?page=contact` in the default query route mode. It is optional and does not require a database or authentication.

## Enable it

Enable the plugin in `config/pagekitchen.conf.php`:

```php
'plugins' => ['enabled' => ['contact']],
```

Configure delivery in the same file:

```php
'contact' => [
    'recipient' => 'contact@example.com',
    'transport' => 'mail',
    'from' => '',
    'spool' => 'data/contact-mail',
],
```

Add the page to navigation when wanted:

```php
'navigation' => [
    ['label' => 'About', 'path' => 'about'],
    ['label' => 'Contact', 'path' => 'contact'],
],
```

Navigation lists replace the default list, so include every item the site needs.

## Transports

- `mail` sends through PHP's configured `mail()` transport. Use this for production when the host has working outgoing mail.
- `file` writes complete messages below `contact.spool`. Use this for local development and tests. The default `data/contact-mail` directory is runtime data and must not be committed. The spool contains private messages and must never be placed below `public_html`.

`recipient` must be a valid email address. `from` may be empty; the plugin then derives a simple `no-reply` address from `site.base_url`.

## Security behavior

The form uses a session-backed CSRF token. Sessions are started only when the contact form is used; the static core still does not require sessions. Successful submissions redirect back to the form with a flash message so refreshing the browser does not send the message again.

A hidden honeypot field accepts normal-looking bot submissions without delivering them. User input is validated server-side, single-line header fields cannot contain CR/LF characters, and the visitor's address is used only as `Reply-To`, never as `From`.
