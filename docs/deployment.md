# Deployment

PageKitchen is static-first and only requires PHP 8.1+ with the web server configured to send non-file requests to `public_html/index.php`.

## PHP built-in server

```bash
php -S localhost:8000 -t public_html scripts/router.php
```

## Apache

`public_html/.htaccess` contains a minimal front-controller rewrite. Point the virtual host document root at `public_html/` or expose it through a symlink/alias.

Debian's default Apache configuration often has `AllowOverride None` for `/var/www/`; in that case `.htaccess` is ignored and only the home page will work. Either enable overrides for the deploy path or put the rewrite rules in the virtual host. Example for a symlinked subdirectory deployment:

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

```nginx
root /srv/pagekitchen/public_html;
index index.php;

location / {
    try_files $uri /index.php$is_args$args;
}

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

Set `site.base_url` in `config/pagekitchen.conf.php`. `/sitemap.xml` and `/robots.txt` are then generated dynamically. `scripts/generate-sitemap.php` is optional for deliberate static exports.
