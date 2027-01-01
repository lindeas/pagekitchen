# Testing

PageKitchen core tests are small standalone PHP scripts. The portable suite
requires no PHPUnit, Composer, database server, or network. Static-core
behavior is tested without any database; the database plugin test uses
temporary SQLite files and in-memory databases, so `pdo_sqlite` is the one
database extension needed for the portable suite. Live MySQL/MariaDB
integration activates automatically when explicit test-only access is present
and skips cleanly where it is not. This keeps the suite fast and portable
without leaving configured database coverage unused.

## Running

```bash
php tests/run.php
```

The runner recursively discovers every `*Test.php` below `tests/`, executes
each file in a separate PHP process, and aggregates the final
`Results: N passed, M failed` line from each test. Run one file directly when
iterating:

```bash
php tests/RoutingTest.php
```

Also lint every touched PHP file:

```bash
php -l path/to/file.php
```

## Organization

Core tests live directly in `tests/`. Plugin tests live in
`tests/plugins/<plugin>/`, grouped by the plugin they verify. They are not
placed inside `plugins/<plugin>/`: test code is verification infrastructure,
not runtime plugin behavior, and the central location lets one runner enforce
process isolation, cleanup, reporting, and ordering consistently. Keeping test
suites out of runtime plugin directories also prevents the lightweight runner
from accidentally executing incompatible test code shipped by downstream or
third-party plugins.

A plugin test may name its plugin directly because tests are not production
core code. It should still exercise the plugin through the public plugin
contracts — fixture kernels, hooks, filters, routes, and configuration — rather
than weakening plugin independence inside the test.

## Optional MySQL/MariaDB integration

`tests/plugins/database/DatabaseMysqlIntegrationTest.php` checks real `mysql`
and `mariadb` connections whenever safe test access is explicitly configured.
The normal `php tests/run.php` command runs it automatically; no separate
command or manual opt-in at run time is needed.

The machine-local configuration file is `config/database-test.conf.php`. Copy
`config/database-test.conf.php.example` as a starting point. Like other
deployment config files the real file is ignored by git, so test credentials
are not committed:

```php
<?php
return [
    'host' => '127.0.0.1',
    'port' => 3306,
    'name' => 'pagekitchen_test',
    'user' => 'pagekitchen_test',
    'password' => '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
];
```

Environment variables override the file key by key, which is useful in CI and
one-off verification: `PK_TEST_MYSQL_HOST`, `PK_TEST_MYSQL_PORT`,
`PK_TEST_MYSQL_NAME`, `PK_TEST_MYSQL_USER`, `PK_TEST_MYSQL_PASSWORD`,
`PK_TEST_MYSQL_CHARSET`, and `PK_TEST_MYSQL_COLLATION`. Unknown or non-scalar
keys in the local file are malformed configuration.

Host, database name, and user are required. Port and charset default to `3306`
and `utf8mb4`; password and collation may be empty. Without a configuration the
test prints one `SKIP` line and contributes zero passes or failures, so the
portable suite still runs everywhere. Creating the local file or setting a
non-password access variable is the activation signal: malformed or incomplete
access and connection failures are real test failures rather than silent skips.

Use only a disposable test database, never production data. As a hard guard,
the configured database name must contain `test`; the integration fails
loudly otherwise. The test user needs permission to create temporary tables
and write/read rows in them. The test writes temporary tables inside its own
connections and drops them before disconnecting. One intentionally wrong
password attempt verifies that failure messages cannot leak credentials.

## Test file contract

Every test file must:

- be a standalone PHP script ending in `Test.php`
- print `PASS` or `FAIL` lines for individual checks; a completely
  unconfigured optional integration may print `SKIP` instead
- end with exactly one `Results: N passed, M failed` summary line
- exit nonzero when any check fails
- avoid network access and external services; narrowly documented integration
  tests may use them only when explicitly configured and must skip cleanly otherwise
- clean up every temporary artifact: register each file and directory with
  `pk_test_register_cleanup()` from `tests/test-support.php` the moment it is
  created, and the shutdown handler removes it even when the test exits early.
  Unique temp names avoid collisions; they are not a substitute for cleanup

Tests run in subprocesses, so they may use process-local globals when needed
to simulate web-server state. Keep that simulation explicit in the test.

## Current coverage

| File                            | Verifies                                                       |
|---------------------------------|----------------------------------------------------------------|
| `AccountPluginTest`             | registration, verification, reset, non-enumeration, throttling |
| `AntispamPluginTest`            | tokens, throttle, scorer, quarantine, captcha, login adapters  |
| `AssetServingTest`              | routed assets, traversal and source protection                 |
| `AuthPluginTest`                | login, throttling, remember-me, step-up, ip policy, captcha    |
| `BreadcrumbsTest`               | trail building, slug fallback, plugin shadowing, stylesheets   |
| `ClientConnectionTest`          | trusted-proxy resolution, forwarded-proto trust, kernel wiring |
| `ConfigConsistencyTest`         | example/defaults key parity, secure capability defaults        |
| `ContactPluginTest`             | contact end-to-end, contract delivery, antispam integration    |
| `ContentRepositoryTest`         | frontmatter, nested content, path traversal refusal            |
| `DatabasePluginTest`            | capability gate, lazy SQLite PDO, dependency and path safety   |
| `EmailPluginTest`               | templates, transports, spool retry, dead-letter, send contract |
| `DatabaseMysqlIntegrationTest`  | live connections, writes, collation, password safety           |
| `ExtensionHooksTest`            | site, navigation, footer, license, social, and asset filters   |
| `HeadTest`                      | metadata, navigation, footer, license, social, and assets      |
| `MarkdownTest`                  | formatting subset, escaping, unsafe URL handling               |
| `MigrationMysqlIntegrationTest` | live DDL semantics, named locks, mysql variants                |
| `MigrationRunnerTest`           | ledger, variants, lint, verify, resolve, schema bootstrap      |
| `PluginAndViewTest`             | plugin capabilities, config merge, theme/plugin view fallback  |
| `RoutingTest`                   | query mode, subdirectories, methods, redirects, headers        |
| `SitemapGeneratorTest`          | published URL inventory and XML generation                     |
| `UsersPluginTest`               | account store, auth provider, remember-me store, operator CLI  |

Coverage is still thin for end-to-end web-server execution; the suite exercises the kernel in-process instead. Add focused tests when that area changes.

## Why not PHPUnit here?

PHPUnit can be useful in larger downstream applications that already carry a
larger test and dependency setup. PageKitchen's static core is intentionally
smaller: it has no Composer requirement, no database requirement, and no
framework. Standalone scripts give enough isolation and fast feedback without
making a basic static site depend on a test framework. If optional modules
later need PHPUnit-style tooling, that choice should belong to the module
rather than the static core.
