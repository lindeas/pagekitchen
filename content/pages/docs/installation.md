---
title: Installation
description: Install and run PageKitchen locally or on a PHP web server.
slug: docs/installation
template: page
status: published
robots: index,follow
---

PageKitchen needs only PHP 8.1 or newer and a web server that can execute PHP. It does not require Composer, a database, Node.js, or a framework.

## Get the code

Clone the repository and keep `public_html` as the web-facing directory.

```bash
git clone <repository-url> pagekitchen
cd pagekitchen
```

For production deployment, copy the repository outside the public document root and expose only `public_html` through the web server.

## Run locally

The included development wrapper starts PHP's built-in server with the correct document root and router.

```bash
php scripts/serve.php
```

Open `http://127.0.0.1:8000/`. Query-mode URLs such as `index.php?page=docs/installation` work without rewrite rules.

## Configure the site

Copy the example configuration, then edit only the values your deployment needs.

```bash
cp config/pagekitchen.conf.php.example config/pagekitchen.conf.php
```

Set `site.name`, `site.base_url`, navigation, theme, and enabled plugins. The local configuration file is intentionally not committed.

## Optional clean URLs

The default `query` routing mode is portable and needs no rewrite rules. Set `routing.mode` to `path` only when Apache or nginx provides front-controller rewrites. See [deployment](index.php?page=docs/deployment).

## Verify the installation

Run the standalone test suite before publishing changes.

```bash
php tests/run.php
```
