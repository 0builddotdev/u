<?php

declare(strict_types=1);

/**
 * Pull 0build's published registry JSON into ./0build/ and write
 * ./0build.lock.json with SHA-256 hashes of every pulled file.
 *
 * Default source (listed in https://0build.dev/llms.txt):
 *   https://0build.dev/registry
 *
 *   php tools/pull.php [--from=https://0build.dev/registry]
 */

$from = 'https://0build.dev/registry';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--from=')) {
        $from = substr($arg, 7);
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}

$from = rtrim($from, '/');
$isRemote = str_starts_with($from, 'http://') || str_starts_with($from, 'https://');
$root = dirname(__DIR__);
$dest = "$root/0build";
$compDest = "$dest/components";

$fetch = static function (string $name) use ($from, $isRemote): string {
    $url = "$from/$name";
    if ($isRemote) {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: 0build-u-pull/1\r\nAccept: application/json\r\n",
                'timeout' => 30,
            ],
        ]);
        $bytes = @file_get_contents($url, false, $ctx);
    } else {
        $bytes = is_file($url) ? @file_get_contents($url) : false;
    }
    if ($bytes === false || $bytes === '') {
        fwrite(STDERR, "Failed to read $url\n");
        exit(1);
    }
    return $bytes;
};

// Fetch index, runtime, and utilities first.
$indexBytes = $fetch('index.json');
$index = json_decode($indexBytes, true, flags: JSON_THROW_ON_ERROR);
$version = $index['version'] ?? '';
$components = $index['components'] ?? null;
if (!is_string($version) || $version === '' || !is_array($components)) {
    fwrite(STDERR, "Invalid index.json format\n");
    exit(1);
}

$runtimeBytes = $fetch('runtime.json');
json_decode($runtimeBytes, true, flags: JSON_THROW_ON_ERROR);
$utilitiesBytes = $fetch('utilities.json');
json_decode($utilitiesBytes, true, flags: JSON_THROW_ON_ERROR);

// Only fetch web components (entries with a non-empty `tag`).
$wcIds = [];
foreach ($components as $entry) {
    $id = $entry['id'] ?? null;
    $tag = $entry['tag'] ?? null;
    if (is_string($id) && $id !== '' && is_string($tag) && $tag !== '') {
        $wcIds[] = $id;
    }
}
sort($wcIds);
if ($wcIds === []) {
    fwrite(STDERR, "No web components found in index.json\n");
    exit(1);
}

// Download and validate all component files before touching ./0build/.
$compBytes = [];
foreach ($wcIds as $id) {
    $bytes = $fetch("$id.json");
    json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    $compBytes[$id] = $bytes;
}

// Reset destination folders so no stale files remain.
if (!is_dir($compDest) && !mkdir($compDest, 0775, true) && !is_dir($compDest)) {
    fwrite(STDERR, "Could not create $compDest\n");
    exit(1);
}
if (is_file("$dest/manifest.json")) {
    unlink("$dest/manifest.json");
}
foreach (glob("$compDest/*.json") ?: [] as $old) {
    unlink($old);
}

$hashes = [];
$store = static function (string $relPath, string $bytes) use ($dest, &$hashes): void {
    file_put_contents("$dest/$relPath", $bytes);
    $hashes[$relPath] = hash('sha256', $bytes);
};

$store('index.json', $indexBytes);
$store('runtime.json', $runtimeBytes);
$store('utilities.json', $utilitiesBytes);

foreach ($compBytes as $id => $bytes) {
    $store("components/$id.json", $bytes);
}

ksort($hashes);
$lock = json_encode(
    [
        'source' => $from,
        'version' => $version,
        'files' => $hashes,
    ],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
) . "\n";
file_put_contents("$root/0build.lock.json", $lock);

echo "Pulled 0build $version from $from (" . count($wcIds) . " web components)\n";
