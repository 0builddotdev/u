<?php

declare(strict_types=1);

/**
 * Pull 0build registry JSON into ./0build/ and write ./0build.lock.json.
 * Every copied file is verified against the SHA-256 hashes in manifest.json.
 *
 *   php tools/pull.php [--from=../../0build/registry/kit]
 */

$root = dirname(__DIR__);
$from = dirname($root, 2) . '/0build/registry/kit';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--from=')) {
        $from = substr($arg, 7);
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}

$from = rtrim($from, '/');
$manifestPath = "$from/manifest.json";
if (!is_file($manifestPath)) {
    fwrite(STDERR, "manifest.json not found at $manifestPath\n");
    exit(1);
}

$manifestBytes = file_get_contents($manifestPath);
$manifest = json_decode((string) $manifestBytes, true, flags: JSON_THROW_ON_ERROR);
$files = $manifest['files'] ?? [];
$version = $manifest['version'] ?? '';
if (!is_string($version) || $version === '' || !is_array($files)) {
    fwrite(STDERR, "Invalid manifest.json format\n");
    exit(1);
}

$dest = "$root/0build";
$compDest = "$dest/components";
if (!is_dir($compDest) && !mkdir($compDest, 0775, true) && !is_dir($compDest)) {
    fwrite(STDERR, "Could not create $compDest\n");
    exit(1);
}

// Remove stale component files before copying fresh ones.
foreach (glob("$compDest/*.json") ?: [] as $old) {
    unlink($old);
}

$copyAndVerify = static function (string $manifestKey, string $target) use ($from, $files): void {
    $src = "$from/$manifestKey";
    if (!is_file($src)) {
        fwrite(STDERR, "Missing source file: $src\n");
        exit(1);
    }
    $want = $files[$manifestKey] ?? null;
    if (!is_string($want)) {
        fwrite(STDERR, "Missing hash in manifest.json for $manifestKey\n");
        exit(1);
    }
    $bytes = file_get_contents($src);
    $got = hash('sha256', (string) $bytes);
    if (!hash_equals($want, $got)) {
        fwrite(STDERR, "SHA-256 mismatch for $manifestKey: want $want, got $got\n");
        exit(1);
    }
    file_put_contents($target, $bytes);
};

$copyAndVerify('data/runtime.json', "$dest/runtime.json");
$copyAndVerify('data/utilities.json', "$dest/utilities.json");

$components = glob("$from/data/components/*.json") ?: [];
sort($components);
if ($components === []) {
    fwrite(STDERR, "No component JSON files found in $from/data/components\n");
    exit(1);
}
foreach ($components as $src) {
    $name = basename($src);
    $copyAndVerify("data/components/$name", "$compDest/$name");
}

file_put_contents("$dest/manifest.json", $manifestBytes);
$manifestHash = hash('sha256', (string) $manifestBytes);
$lock = json_encode(
    ['version' => $version, 'manifest' => $manifestHash],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
) . "\n";
file_put_contents("$root/0build.lock.json", $lock);

echo "Pulled 0build $version (" . count($components) . " component files, manifest sha256=$manifestHash)\n";
