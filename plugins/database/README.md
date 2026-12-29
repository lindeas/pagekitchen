# Database plugin

The database plugin is PageKitchen's optional PDO connection provider. It is
a service plugin: no routes, no pages, no assets, no sessions, and no schema of
its own. A basic static site does not need it and does not load it.

The plugin exists so database-backed features can share one neutral,
explicitly configured connection without making the static core depend on a
database.

## Activation

The core capability switch is off by default. Enable it in
`config/pagekitchen.conf.php`:

```php
'database' => ['enabled' => true],
```

Connection details belong in the plugin's own configuration file. Copy
`plugins/database/config.example.php` to:

```text
config/plugins/database.conf.php
```

A database-backed plugin should normally declare the provider as a hard
dependency in its `plugin.json`:

```json
"requires": {
  "plugins": ["database"]
}
```

The plugin manager then loads `database` automatically before the dependent.
The dependent is skipped when the database capability is disabled, because the
provider cannot load either. Listing `database` in `plugins.enabled` is needed
only when no hard-dependent plugin already causes it to load.

## Connection configuration

Configuration is read below `database.connection`:

```php
return [
    'connection' => [
        'driver' => 'sqlite',
        'sqlite' => [
            'file' => 'data/pagekitchen.sqlite',
        ],
        'mysql' => [
            'host' => 'localhost',
            'port' => 3306,
            'name' => '',
            'user' => '',
            'password' => '',
            'charset' => 'utf8mb4',
            'collation' => '',
        ],
    ],
];
```

Supported drivers are `sqlite`, `mysql`, and `mariadb`. MariaDB uses the PDO
MySQL driver, and both server drivers read the same `mysql` configuration
section. The secure code default is an empty driver, which means "not
configured": a deployment without `config/plugins/database.conf.php` connects
nowhere.

SQLite rules:

- Relative paths resolve against the application root; absolute paths are accepted.
- The file must already exist; the plugin never creates a missing SQLite file
  as a side effect of a web request. Create it explicitly during provisioning —
  an empty zero-length file is a valid starting database.
- The file must not be inside `public_html` and must not resolve into it,
  because database files are private runtime data.
- `:memory:` is supported for tests and short-lived tools.
- Features that write need both the file and its directory writable by PHP;
  SQLite creates journal files beside the database.
- Foreign key enforcement is enabled on every connection. Migration tooling
  that must relax constraint ordering must do so explicitly.

MySQL/MariaDB rules:

- The database and user must already exist; the plugin never provisions them.
- `host`, `name`, and `user` are required when selected.
- `password` may be empty but is never written into exception messages.
- `charset` defaults to `utf8mb4`.
- `collation` is empty by default, which keeps the server default; set it when
  the schema expects a specific connection collation such as
  `utf8mb4_unicode_ci`.
- The `pdo_mysql` extension must be installed.

## Runtime access

Use the generic filter contract:

```php
$pdo = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
```

The result is either `null` or a shared `PDO` instance for the current kernel.
The provider answers only in kernels where it actually loaded; hook registration
is process-global in long-running or test processes, but service availability is
per kernel. When the plugin is enabled but the configuration or server
connection is broken, asking for the connection throws
`PageKitchen\Plugins\Database\Services\DatabaseException`.

The connection is lazy. Loading the plugin, rendering static pages, or
bootstrapping a database-backed plugin does not connect. The first real
consumer creates the connection; later consumers in the same kernel receive
the same instance. Connections use `PDO::ERRMODE_EXCEPTION`.

Extensions that need to observe or specialize database access can select a
constructor-compatible `PDO` subclass through the construction-time filter:

```php
pk_register_filter('database.connection.pdo_class', static function (string $class): string {
    return ExamplePdo::class;
});
```

Because construction is lazy, even an extension bootstrapped after this plugin
can still register the filter before the first real consumer. The class must
be `PDO` or a subclass of `PDO`. Once the shared connection exists, its
implementation cannot change for that kernel.

Consumers that cannot work without a database should declare the hard
dependency shown above. Optional integrations must tolerate `null` and must
not reference this plugin's classes unless the dependency is declared.

Consumers writing portable SQL can detect the active driver with
`$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)`: it reports `sqlite` or `mysql`,
with `mysql` covering both MySQL and MariaDB because they share the PDO
driver. Distinguishing the two server flavors requires a server version query
and is almost never necessary — their SQL dialect is shared for the purposes
of this contract.

The contract is one shared connection per kernel by design. Both downstream
products run a single application database, and the schema-ownership rules
below exist precisely so independent features can share it safely. If a
product ever needs a genuinely separate second database — an external
read-only source, a vendor-owned store — that is product-specific
infrastructure: a product plugin provides it through its own lazy service
filter rather than widening this neutral contract prematurely.

## CLI and tooling access

Web requests load plugins during `Kernel::handle()`, but CLI tooling — the
migration runner above all — never handles a request. It must load the
kernel's plugins explicitly before asking for plugin services:

```php
$kernel = Kernel::boot($root);
$kernel->loadPlugins();
$pdo = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
```

`loadPlugins()` is idempotent and memoized per kernel. It is safe for CLI
because plugin bootstrap files are registration-only by contract: they must
not start sessions, open connections, or mutate state, so loading them
outside a web request has no runtime side effects. Asking for the connection
before plugins load yields `null`, exactly as with a disabled provider.

## Schema and migration ownership

This plugin owns no application tables and no migrations. The migration
runner owns only its ledger table. Every other table must have exactly one
documented owner. The operator contract lives in `docs/migrations.md`.

Ownership layout:

- plugin-owned tables: migrations in `plugins/<name>/database/migrations/`,
  canonical schema in `plugins/<name>/database/schema.sql`
- application/product-owned tables: migrations in `database/migrations/`,
  canonical schema in `database/schema.sql`

A migration may create or change only tables owned by the same source.
Cross-plugin table references are allowed only when the dependency is declared
in `plugin.json` and the target plugin documents the referenced table as
stable schema API. Migration ordering must respect plugin dependencies;
timestamps alone are not sufficient across independent owners.

Plugins must never create, alter, or drop schema during bootstrap or a web
request. Migrations are forward-only and belong to the explicit
`php scripts/migrate.php` operation, which records checksums, states, and
owner names in its ledger and discovers every enabled plugin automatically.
The owner scoping also lets existing downstream migration history be adopted
without rerunning completed migrations. That rule keeps static rendering
detached from database availability and keeps deployments reproducible.

## Security boundaries

- Database files are private data and are refused below `public_html`.
- Connection failures are loud at the point of use but never include the
  configured password in exception messages.
- The plugin does not widen security headers, start sessions, or write runtime
  state by itself.
- Static pages stay available even when the configured database is broken,
  unless the page's own feature requires the connection.
