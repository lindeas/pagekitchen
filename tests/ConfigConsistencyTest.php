<?php
declare(strict_types=1);

/**
 * Configuration contract consistency tests.
 *
 * The example configuration is the documented contract and the defaults file
 * is the runtime contract; neither may drift away from the other. Every key
 * the example documents must exist in the defaults, and every key the
 * defaults carry must be documented in the example. A mismatch in either
 * direction means one file was edited without the other, which is exactly
 * the silent drift this test exists to catch.
 *
 * Comparison is structural, not by value: the example intentionally shows
 * different values (placeholder URLs, sample entries) than the defaults.
 * Numeric-key arrays are leaf values because their entries are sample items,
 * not contract keys. Associative arrays recurse into dotted key paths.
 *
 * Run: php tests/ConfigConsistencyTest.php
 */

$passed = 0;
$failed = 0;

function ok(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS  {$name}\n";
    } else {
        $failed++;
        echo "FAIL  {$name}\n";
    }
}

/**
 * Flatten associative arrays into dotted key paths. Numeric-key arrays and
 * empty arrays are leaves: they carry sample items, not contract structure.
 *
 * @return array<string, true> The set of leaf key paths.
 */
function flattenKeys(array $config, string $prefix = ''): array
{
    $paths = [];
    foreach ($config as $key => $value) {
        $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
        $isAssoc = is_array($value) && $value !== [] && array_keys($value) !== range(0, count($value) - 1);
        if ($isAssoc) {
            $paths += flattenKeys($value, $path);
        } else {
            $paths[$path] = true;
        }
    }
    return $paths;
}

$root = dirname(__DIR__);
$defaults = require $root . '/config/pagekitchen.defaults.php';
$example = require $root . '/config/pagekitchen.conf.php.example';

ok(is_array($defaults), 'defaults file returns an array');
ok(is_array($example), 'example file returns an array');

$defaultKeys = flattenKeys($defaults);
$exampleKeys = flattenKeys($example);

$undocumented = array_diff_key($defaultKeys, $exampleKeys);
ok($undocumented === [], 'every defaults key is documented in the example');
foreach (array_keys($undocumented) as $path) {
    echo "      defaults carry '{$path}' but the example does not document it\n";
}

$missing = array_diff_key($exampleKeys, $defaultKeys);
ok($missing === [], 'every example key exists in the defaults');
foreach (array_keys($missing) as $path) {
    echo "      example documents '{$path}' but the defaults do not provide it\n";
}

// The capability switches are the contract extensions hang on; spot-check
// their shape so an accidental restructuring fails loudly even if the
// flattening rules above change one day.
ok(($defaults['database']['enabled'] ?? null) === false, 'database capability defaults to disabled');
ok(($defaults['auth']['enabled'] ?? null) === false, 'auth capability defaults to disabled');
ok(($defaults['plugins']['enabled'] ?? null) === [], 'no plugins enabled by default');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
