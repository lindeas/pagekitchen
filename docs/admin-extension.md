# The admin extension contract

How administrative pages plug into the static-first core. This document is
the contract; it decides the questions once so every plugin answers them
the same way. The rule above all others: **core itself ships no admin UI.**
No admin routes, no admin views, no admin-specific machinery — the
integration points below are the generic ones every feature already uses,
and the central administrative area is a plugin like any other consumer.

## Decisions

### 1. Administrative surfaces are plugin-owned routes

A plugin that needs administration pages registers its own first-segment
route prefix through the normal plugin route registry, exactly like its
public features. The conventional name is `<plugin>-admin` — `users-admin`,
`contact-admin` — so the surface is recognizable in URLs and never collides
with the plugin's public prefix.

The bare first segment `admin` is reserved by convention for the central
administrative area plugin. No other plugin registers it: a surface hiding
behind the central area's prefix would masquerade as core infrastructure.
The reservation is a contract rule, not registry enforcement, because
plugins are trusted in-process code — enforcement would be theater.

One prefix carries one access level. Administration operations never share
a prefix with public features, because the access declaration is per
prefix: mixing them either exposes the operations or locks the public
feature. Authorization also never lives as hand-rolled checks inside a
controller when the declaration can say it — the one legitimate exception
is access control that is server-side state rather than identity, the way
the reactivation confirmation keys on pending login state.

### 2. Authorization is the existing access layer, nothing new

Administrative prefixes declare role-protected access at registration:

```php
pk_register_plugin_route('users', 'users-admin', [
    'methods' => ['GET', 'POST'],
    'access' => ['roles' => ['admin']],
    'dispatcher' => /* ... */,
]);
```

The string `admin` is the documented administrator role of the users
plugin. It is not users-plugin machinery, though: roles are
provider-agnostic, and the auth plugin's configuration-backed accounts
carry roles too, so administration works on a deployment whose only
administrator is provisioned in the auth plugin configuration.

The enforcement is the router's neutral `auth.access` integration, and its
guarantees are exactly what an admin surface needs, with no panel ever
implementing them again:

- **Fails closed.** With no authentication provider at all, a protected
  route denies every request. A deployment that accidentally disables the
  auth module exposes nothing.
- **Redirects honestly.** Anonymous GET requests redirect to the login
  page with a return path; mutations and other non-GET requests receive a
  plain 403, because redirecting a POST into a login flow loses the
  submission anyway.
- **Denies wrong roles with 403.** A signed-in visitor without the role
  has nowhere honest to be redirected to, so the answer is a plain
  denial.

Destructive or irreversible operations should additionally demand fresh
proof through the neutral step-up contract (`auth.step_up.confirm`), the
same rule the account surface already follows for credential changes: a
stolen or unattended administrator session must not be enough to erase
what it can reach. Routine read surfaces and reversible operations stay on
the session alone.

### 3. Panels register through two slot filters

The central area learns what exists through filters in the `admin.*`
contract namespace. The namespace names the administration concept, the
same way `auth.*` names the authentication concept: the central area
plugin is the reference consumer, not the owner of the names, and any
implementation of a central area — bundled, downstream, or product-specific
— consumes the same contract.

`admin.panels` — filter: append a navigation descriptor for an
administrative surface.

- value: list of `['key' => slug, 'label' => string, 'position' => int,
  'url' => string]`, passing through prior entries
- context: kernel, request, user
- the url is ready-made through `$kernel->urlFor()`; the consumer orders
  by position ascending, ties broken by key

`admin.overview.sections` — filter: append an operational-state section
to the central index.

- value: list of `['id' => slug, 'title' => string, 'html' => trusted
  markup]`, same shape and trust rules as the account overview sections:
  the markup is trusted plugin output, never escaped by the renderer
- context: kernel, request, user

A section is a surface, not a workspace: counts, states, and small quick
actions belong in it, and its forms post to the owning plugin's own
role-protected routes. Real work — pagination, multi-step flows, management
forms — lives on the plugin's own pages, linked through `admin.panels`.
This is the deliberate answer to the central-dispatch alternative: routing
every plugin's mutations through one hook would concentrate fragile
stringly-typed dispatch in the area that must be the most reliable page on
the site.

Both filters follow the probe rule: a plugin answers only when its surface
is genuinely available — dependencies loaded, schema migrated — and stays
silent otherwise. Answering costs nothing when no central area is present,
because an unconsumed filter never fires; there is no availability check
to perform and no failure to degrade. Consumers validate descriptors
strictly and skip malformed entries, because one broken plugin must never
white-screen the page every other plugin depends on.

### 4. Mutations follow the mutation rules everywhere else

Administrative mutations are ordinary feature mutations in a
role-protected space: CSRF proof through the owning plugin's own token
machinery, POST-not-GET, a redirect after success rather than a rendered
answer. Audit-sensitive operations write their own audit trail; the
contract does not impose a central one because the meaning of an action
belongs to its plugin.

The redirect landing is a decision, not an accident: a mutation triggered
from a central-area section returns the administrator to the area it came
from, because landing on the plugin's own pages after every quick action
would fragment exactly the workflow the central index exists to
consolidate. Section forms carry their origin as an internal return
target, and the owning endpoint validates it through the core
`RedirectTarget` sanitizer — the same machinery the login return path
uses, shared because redirect validation diverges when copied. An
external or malformed target falls back to the plugin's own pages, never
to an open redirect.

Operational state a future interface must display lives behind service
read APIs, never only in raw files the interface would have to parse.
Sections and panels consume those APIs; they do not scrape.

### 5. Administrative pages are invisible machinery

Admin surfaces carry `noindex,nofollow`, never appear in the sitemap, and
never advertise themselves in public navigation. The central area decides
its own reachability for the administrators who can use it; plugin panels
behind it need no navigation entries of their own because the central
index is their directory.

## What core guarantees

The contract needs no core machinery beyond what exists, and that is the
point of recording it here: the decisions were the missing piece, not the
code. The guarantees panels rely on are pinned in the test suite: route
registration with role-array access declarations, denial without a
provider, login redirect with return target, role mismatch as 403, and
malformed access decisions failing closed. A change that weakens any of
them breaks every administrative surface at once, which is exactly why
they are core-pinned rather than re-tested per plugin.
