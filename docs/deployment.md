# Deployment

PageKitchen is static-first and only requires PHP 8.1+. In the default query route mode, no rewrite rules are required: exposing `public_html` as a document root or subdirectory is sufficient. Front-controller rewrites are optional and only needed when `routing.mode` is set to `path`.

## PHP built-in server

```bash
php -S localhost:8000 -t public_html scripts/router.php
```

## Apache

`public_html/.htaccess` contains a minimal optional front-controller rewrite for `path` route mode. It is not needed in the default `query` route mode. Point the virtual host document root at `public_html/` or expose it through a symlink/alias.

Debian's default Apache configuration often has `AllowOverride None` for `/var/www/`; in that case `.htaccess` is ignored. Query-mode URLs still work, but pretty path URLs do not. To enable path mode, either enable overrides for the deploy path or put the rewrite rules in the virtual host. Example for a symlinked subdirectory deployment:

```apache
<Directory /var/www/html/pagekitchen>
    AllowOverride All
</Directory>
```

Equivalent server-level alternative:

```apache
<Directory /var/www/html/pagekitchen>
    RewriteEngine On
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^ index.php [L]
</Directory>
```

## Nginx

Query route mode needs only ordinary PHP execution. The `try_files` fallback shown here is optional and is needed only for path route mode:

```nginx
root /srv/pagekitchen/public_html;
index index.php;

location / {
    # Optional; required only when routing.mode is path.
    try_files $uri /index.php$is_args$args;
}

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

Set `site.base_url` in `config/pagekitchen.conf.php`. `/sitemap.xml` and `/robots.txt` are then generated dynamically. `scripts/generate-sitemap.php` is optional for deliberate static exports.

Site presentation is also configuration-driven: `site.name`, `site.slogan`, `site.language`, `site.favicon`, optional `site.logo_icon`, optional `site.image`, `site.footer_text`, optional `site.footer_credit`, and optional `site.footer_credit_url` feed the base layout, while the top-level `navigation`, `footer_navigation`, `footer_license`, `footer_copyright`, and `social_links` settings control header links, footer links, the license and copyright items, and external profile links. Navigation entries use `path` for internal pages or an absolute `url` for external links; social entries always require an absolute `http` or `https` URL plus a `label`, a validated local `icon`, or both. Content frontmatter may override page-specific SEO fields such as `title`, `seo_title`, `description`, `robots`, `status`, `image`, and `og_type`.

## Theme and plugin assets

Theme and plugin assets stay in their source folders and are served by PageKitchen through `/assets/themes/<theme>/<path>` and `/assets/plugins/<plugin>/<path>`. No publishing step is required. Plugin assets are available only while the plugin is enabled, and the route only serves known browser asset types.

## Contact plugin deployment

The contact page is supplied by the optional `contact` plugin rather than the static core. Enable `contact` in `plugins.enabled`, configure `contact.recipient`, and choose `contact.transport`. Use `mail` only when the host has working outgoing mail through PHP; otherwise use `file` during development and inspect the configured spool directory. The default spool below `data/` is runtime data and is ignored by git. See `plugins/contact/README.md` for the exact configuration shape.

## Web-server neutrality rule

PageKitchen must not depend on a particular web server or on rewrite support for basic operation. The default route mode is query-compatible URLs such as:

```text
/?page=about
/pagekitchen/?page=about
```

Those URLs work when `public_html` is exposed directly as a document root or through a subdirectory symlink/alias. Pretty path URLs such as `/about` are an optional enhancement and may be enabled only when the server configuration provides front-controller rewrites.

Core public assets such as `base.css` and the icons remain ordinary files below `public_html`. Theme and plugin assets use the validated extension-asset routes and must not be copied into `public_html`.
