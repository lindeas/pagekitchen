# Testing

PageKitchen core tests are small standalone PHP scripts. They do not use
PHPUnit, Composer, a database, or the network. This keeps the test suite fast
and matches the project's static-first, low-dependency design.

## Running

```bash
php tests/run.php
```

The runner discovers `tests/*Test.php`, executes each file in a separate PHP
process, and aggregates the final `Results: N passed, M failed` line from each
test. Run one file directly when iterating:

```bash
php tests/RoutingTest.php
```

Also lint every touched PHP file:

```bash
php -l path/to/file.php
```

## Test file contract

Every test file must:

- be a standalone PHP script ending in `Test.php`
- print `PASS` or `FAIL` lines for individual checks
- end with exactly one `Results: N passed, M failed` summary line
- exit nonzero when any check fails
- avoid network access and external services
- clean up every temporary artifact: register each file and directory with `pk_test_register_cleanup()` from `tests/test-support.php` the moment it is created, and the shutdown handler removes it even when the test exits early. Unique temp names avoid collisions; they are not a substitute for cleanup

Tests run in subprocesses, so they may use process-local globals when needed
to simulate web-server state. Keep that simulation explicit in the test.

## Current coverage

| File                    | Verifies                                                              |
|-------------------------|-----------------------------------------------------------------------|
| `AntispamPluginTest`    | tokens, throttle, scorer, quarantine, captcha, pipeline, dependencies |
| `AssetServingTest`      | routed assets, enabled plugins, traversal and source protection       |
| `BreadcrumbsTest`       | trail building, slug fallback, plugin shadowing, stylesheets          |
| `ContactPluginTest`     | contact form end-to-end, delivery, antispam contract integration      |
| `ContentRepositoryTest` | frontmatter, nested content, path traversal refusal                   |
| `ExtensionHooksTest`    | site, navigation, footer, license, social, and asset filters          |
| `HeadTest`              | metadata, navigation, footer, license, social, and assets             |
| `MarkdownTest`          | formatting subset, escaping, unsafe URL handling                      |
| `PluginAndViewTest`     | plugin capabilities, config merge, theme/plugin view fallback         |
| `RoutingTest`           | query mode, subdirectories, methods, redirects, security headers      |
| `SitemapGeneratorTest`  | published URL inventory and XML generation                            |

Coverage is still thin for end-to-end web-server execution; the suite exercises the kernel in-process instead. Add focused tests when that area changes.

## Why not PHPUnit here?

PHPUnit can be useful in larger downstream applications that already carry a
larger test and dependency setup. PageKitchen's core is intentionally smaller:
it has no Composer requirement, no database requirement, and no framework.
Standalone scripts give enough isolation and fast feedback without making a
basic static site depend on a test framework. If optional modules later need
PHPUnit-style tooling, that choice should belong to the module rather than the
static core.
