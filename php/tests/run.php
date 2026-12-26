<?php

declare(strict_types=1);

/**
 * Conformance runner for u (PHP engine).
 *
 *   php php/tests/run.php
 */

require dirname(__DIR__) . '/u.php';

use U\U;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$root = dirname(__DIR__, 2);
$passed = 0;
$failed = 0;
$failures = [];

// 1. Version matches ../VERSION and ../0build.lock.json.
$version = trim((string) file_get_contents("$root/VERSION"));
if (U::VERSION === $version) {
    $passed++;
} else {
    $failed++;
    $failures[] = "VERSION mismatch: engine=" . U::VERSION . ", file=$version";
}

$lock = json_decode((string) file_get_contents("$root/0build.lock.json"), true, flags: JSON_THROW_ON_ERROR);
if (U::OBUILD_VERSION === $lock['version']) {
    $passed++;
} else {
    $failed++;
    $failures[] = "OBUILD_VERSION mismatch: engine=" . U::OBUILD_VERSION . ", lock=" . $lock['version'];
}

// 2. JSON conformance suite.
$files = glob("$root/tests/*/*.json") ?: [];
sort($files);
if ($files === []) {
    fwrite(STDERR, "No test cases found\n");
    exit(2);
}

foreach ($files as $file) {
    $rel = substr($file, strlen($root) + 1);
    $case = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $got = U::tag($case['tag'], $case['in']);
    $want = $case['out'];

    $gotJson = json_encode($got, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $wantJson = json_encode($want, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($got === $want && $gotJson === $wantJson) {
        $passed++;
    } else {
        $failed++;
        $failures[] = "$rel\n  want: $wantJson\n  got:  $gotJson";
    }
}

echo "u PHP tests: $passed passed, $failed failed (" . count($files) . " conformance cases)\n";
if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);
