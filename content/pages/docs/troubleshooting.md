---
title: Troubleshooting
description: Common PageKitchen routing, configuration, asset, and contact-form problems.
slug: docs/troubleshooting
template: page
status: published
robots: index,follow
---

## A page returns 404

Check that the Markdown file exists below `content/pages/` or `content/resources/`, has `status: published`, and uses the expected path. The file path is the route; frontmatter cannot move it.

If clean-path URLs fail but `index.php?page=...` works, the web server is not forwarding missing paths to `public_html/index.php`. Keep `routing.mode` as `query` or add the required rewrite rule.

## Links point to the wrong host or path

Set `site.base_url` to the public URL of the deployment. Internal navigation should use `path`, not a full URL, so query mode and subdirectory deployments keep working.

## A theme or plugin asset returns 404

Check these conditions:

- the file exists in the theme or plugin source folder;
- the plugin is listed in `plugins.enabled`;
- the route starts with `/assets/themes/` or `/assets/plugins/`;
- the file has a supported browser asset extension;
- the path contains no hidden segment, `..`, or empty segment;
- JSON files live below a conventional `assets/` path.

PHP source and `plugin.json` are intentionally not public.

## Contact mail does not arrive

Confirm that `contact` is enabled, `contact.recipient` is set, and `contact.transport` matches the host. Use `file` during local development and check the configured spool. A PHP `mail` transport only works when the server itself can send mail.

## Configuration changes do not appear

Confirm that `config/pagekitchen.conf.php` exists beside `pagekitchen.defaults.php`, the edited keys are spelled correctly, and the web server is reading the intended deployment directory. Restart PHP's built-in server after changing the script it launched.
