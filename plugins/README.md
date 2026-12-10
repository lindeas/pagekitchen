# PageKitchen plugins

Plugins are optional and are never required for a static website.

## Manifest

Each plugin lives in `plugins/<plugin-name>/` and provides `plugin.json`:

```json
{
  "name": "example",
  "version": "1.0.0",
  "requires": {
    "database": false,
    "auth": false
  }
}
```

Enable plugins explicitly in `config/pagekitchen.conf.php`:

```php
'plugins' => ['enabled' => ['example']],
```

A plugin whose declared capabilities are disabled is skipped rather than partially initialized.

## Bootstrap API

`bootstrap.php` may use:

- `pk_register_hook($hook, $callback)`
- `pk_do_hook($hook, $context)`
- `pk_register_plugin_route($plugin, $prefix, $definition)`

Plugin routes are path-first: `/<prefix>/<action>/<param...>`. Dispatchers receive structured context and must return `PageKitchen\Core\Response`.

Plugins must not run migrations or mutate schema while bootstrapping. Database migrations belong to the future explicit migration module.
