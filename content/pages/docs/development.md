---
title: Development
description: Develop PageKitchen with small PHP tests, explicit naming, and dependency-free verification.
slug: docs/development
template: page
status: published
robots: index,follow
---

PageKitchen development favors small, inspectable changes over framework magic. The core must remain understandable, portable, and safe to reuse in downstream products.

## Project boundaries

- Core owns routing, configuration, content lookup, rendering, hooks, security headers, and neutral extension APIs.
- Plugins own optional behavior.
- Themes own presentation.
- Downstream products own private content, branding, configuration, product plugins, and product themes.

Generic changes belong upstream in PageKitchen. Product-specific changes do not belong in the public core.

## Naming

PHP class files use PascalCase class names. Procedural PHP files, views, scripts, Markdown content, and normal assets use lowercase kebab-case unless a documented exception applies.

## Tests

Core tests are standalone PHP scripts. They do not require PHPUnit, Composer, a database, or network access:

```bash
php tests/run.php
```

Lint touched PHP files with `php -l`. Add focused regression tests when behavior changes.

## Documentation

Update the relevant repository docs when architecture, configuration, routes, or workflows change. Public documentation must stay product-neutral; private migration notes belong outside the public repository.

## Contributor signing

External contributions require a signed or electronically accepted Contributor License Agreement before they can be merged. Read `CONTRIBUTING.md` and `CLA.md`, then follow the acceptance process described there. Signed CLA records are kept privately by the project steward and must not be committed.

This is separate from signing Git commits. A GPG- or SSH-signed commit may help identify the author, but it does not replace the required CLA acceptance.

## Contribution rule

Do not copy secrets, runtime data, uploads, live configuration, or proprietary downstream code into PageKitchen. Reusable improvements should be implemented and tested upstream before downstream products adopt them.
