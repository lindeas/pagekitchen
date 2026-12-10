---
title: Deployment
description: Deploy PageKitchen on Apache or nginx while exposing only the public web root.
slug: docs/deployment
template: page
status: published
robots: index,follow
---

PageKitchen is designed for ordinary PHP hosting. Only `public_html` should be web-accessible; application code, configuration, content, plugins, themes, tests, and docs stay outside the public document root.

## Query mode

The default `query` route mode needs PHP execution but no rewrite rules. URLs such as these work from a document root or subdirectory:

```text
/?page=docs/installation
/pagekitchen/?page=docs/installation
```

Use this mode for the most portable deployment.

## Clean paths

Set `routing.mode` to `path` only when the web server sends missing paths to `public_html/index.php`. Apache can use the included optional `.htaccess`; nginx can use `try_files` to the front controller. Query URLs remain a compatibility path.

## Public assets

Core public files live directly below `public_html/assets/`. Theme and plugin files stay in their source folders and are served through validated extension routes:

```text
/assets/themes/<theme>/<path>
/assets/plugins/<plugin>/<path>
```

Do not copy extension assets into `public_html` as part of deployment.

## Production configuration

Create `config/pagekitchen.conf.php`, set the real `site.base_url`, navigation, theme, plugins, and any plugin-specific settings. For the contact plugin, configure a recipient and a working `mail` transport or use the development `file` spool only where appropriate.
