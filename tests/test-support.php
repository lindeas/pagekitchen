<?php
declare(strict_types=1);

/**
 * Shared support for the standalone test scripts.
 *
 * This file is not a test — the runner discovers only *Test.php. Its one job
 * is the cleanup contract: tests create fixture trees and spool directories
 * below the system temp dir, and every one of them must be gone when the
 * test process ends. Because each test runs in its own process, registering
 * removals with the shutdown handler covers even tests that exit early on a
 * failure; the results line is already printed by then.
 *
 * Usage in a test: require this file once, then call
 * `pk_test_register_cleanup($path)` for every temporary file or directory
 * the moment it is created.
 */

/**
 * Remove a file, symlink, or directory tree without ever following symlinks.
 * Fixture roots contain symlinks into the real plugin sources; recursing
 * through one would delete tracked project files, so link nodes are unlinked
 * directly and never descended into. Cleanup is best-effort by design: a
 * removal problem must never fail or mask the test's own results.
 */
function pk_test_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    $entries = scandir($path);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        pk_test_remove_tree($path . '/' . $entry);
    }
    @rmdir($path);
}

/**
 * Schedule a path for removal when the test process ends. Register every
 * temporary artifact immediately after creating it; duplicates and missing
 * paths are harmless.
 */
function pk_test_register_cleanup(string $path): void
{
    $GLOBALS['pk_test_cleanup_paths'][] = $path;
}

register_shutdown_function(static function (): void {
    foreach ($GLOBALS['pk_test_cleanup_paths'] ?? [] as $path) {
        pk_test_remove_tree($path);
    }
});
