<?php
declare(strict_types=1);

/**
 * Lightweight test runner — discovers and runs every *Test.php file in this
 * directory. Each test runs in a separate PHP process so static registries,
 * globals, and fixture files cannot leak between tests.
 *
 * Usage: php tests/run.php
 */

$dir = __DIR__;
$files = glob($dir . '/*Test.php') ?: [];
sort($files);

if ($files === []) {
    echo "No test files found.\n";
    exit(0);
}

$totalPassed = 0;
$totalFailed = 0;
$failures = [];

foreach ($files as $file) {
    $name = basename($file);
    $output = [];
    $exitCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
    $outputText = implode("\n", $output);
    echo $outputText . "\n";

    // The contract with every standalone test is one summary line in exactly
    // this format. A missing line means the test itself is broken.
    if (preg_match('/Results:\s+(\d+)\s+passed,\s+(\d+)\s+failed/', $outputText, $m)) {
        $totalPassed += (int)$m[1];
        $totalFailed += (int)$m[2];
        if ((int)$m[2] > 0) {
            $failures[] = $name;
        }
    } else {
        $totalFailed++;
        $failures[] = $name;
    }
}

echo str_repeat('=', 50) . "\n";
echo "TOTAL: {$totalPassed} passed, {$totalFailed} failed";
if ($failures !== []) {
    echo ' — FAILED: ' . implode(', ', $failures);
}
echo "\n";
exit($totalFailed > 0 ? 1 : 0);
