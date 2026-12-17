<?php
declare(strict_types=1);

/**
 * Lightweight test runner — recursively discovers and runs every *Test.php
 * file below this directory. Each test runs in a separate PHP process so
 * static registries, globals, and fixture files cannot leak between tests.
 *
 * Usage: php tests/run.php
 */

$dir = __DIR__;
$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
        $files[] = $file->getPathname();
    }
}
sort($files);

if ($files === []) {
    echo "No test files found.\n";
    exit(0);
}

$totalPassed = 0;
$totalFailed = 0;
$failures = [];

foreach ($files as $file) {
    $name = substr($file, strlen($dir) + 1);
    $output = [];
    $exitCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
    $outputText = implode("\n", $output);
    echo $outputText . "\n";

    // The contract with every standalone test is exactly one summary line in
    // this format and a zero exit code when nothing failed. Violating either
    // half means the test itself is broken even when its text claims success.
    $resultCount = preg_match_all('/Results:\s+(\d+)\s+passed,\s+(\d+)\s+failed/', $outputText, $matches, PREG_SET_ORDER);
    if ($resultCount === 1) {
        $reportedFailed = (int)$matches[0][2];
        $totalPassed += (int)$matches[0][1];
        $totalFailed += $reportedFailed;
        if ($exitCode !== 0 && $reportedFailed === 0) {
            $totalFailed++;
        }
        if ($exitCode !== 0) {
            echo "RUNNER: {$name} exited with code {$exitCode}\n";
        }
        if ($reportedFailed > 0 || $exitCode !== 0) {
            $failures[] = $name;
        }
    } else {
        echo "RUNNER: {$name} printed {$resultCount} results lines instead of exactly one\n";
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
