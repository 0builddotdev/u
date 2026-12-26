<?php

declare(strict_types=1);

/**
 * Verify ./0build/ against ./0build.lock.json and generate:
 *   - tables.json
 *   - php/src/TablesData.php
 *   - go/tables_data.go
 *
 *   php tools/tables.php          # generate files
 *   php tools/tables.php --check  # verify hashes and zero drift
 */

$checkOnly = in_array('--check', array_slice($argv, 1), true);
$root = dirname(__DIR__);

// 1. Verify lockfile hashes and ensure no unexpected component files exist.
$lockPath = "$root/0build.lock.json";
if (!is_file($lockPath)) {
    fwrite(STDERR, "Missing 0build.lock.json\n");
    exit(1);
}

$lock = json_decode((string) file_get_contents($lockPath), true, flags: JSON_THROW_ON_ERROR);
$version = $lock['version'] ?? '';
$lockFiles = $lock['files'] ?? null;
if (!is_string($version) || $version === '' || !is_array($lockFiles)) {
    fwrite(STDERR, "Invalid 0build.lock.json format\n");
    exit(1);
}

$verifyFile = static function (string $relPath) use ($root, $lockFiles): string {
    $path = "$root/0build/$relPath";
    if (!is_file($path)) {
        fwrite(STDERR, "Missing file: $path\n");
        exit(1);
    }
    $want = $lockFiles[$relPath] ?? null;
    if (!is_string($want)) {
        fwrite(STDERR, "Missing hash in 0build.lock.json for $relPath\n");
        exit(1);
    }
    $bytes = (string) file_get_contents($path);
    $got = hash('sha256', $bytes);
    if (!hash_equals($want, $got)) {
        fwrite(STDERR, "SHA-256 mismatch for $relPath: want $want, got $got\n");
        exit(1);
    }
    return $bytes;
};

$verifyFile('index.json');
$runtimeBytes = $verifyFile('runtime.json');
$utilitiesBytes = $verifyFile('utilities.json');

$expectedCompFiles = [];
foreach (array_keys($lockFiles) as $rel) {
    if (str_starts_with($rel, 'components/') && str_ends_with($rel, '.json')) {
        $expectedCompFiles[] = $rel;
    }
}
sort($expectedCompFiles);

$actualCompFiles = array_map(
    static fn(string $p): string => 'components/' . basename($p),
    glob("$root/0build/components/*.json") ?: [],
);
sort($actualCompFiles);

if ($actualCompFiles !== $expectedCompFiles) {
    fwrite(STDERR, "Component files in 0build/components/ do not match 0build.lock.json\n");
    exit(1);
}

$components = [];
foreach ($expectedCompFiles as $rel) {
    $bytes = $verifyFile($rel);
    $c = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    $tag = $c['tag'] ?? null;
    if (is_string($tag) && $tag !== '') {
        $defaultCls = $c['parts']['defaultClsTarget'] ?? null;
        $defaultStl = $c['parts']['defaultStlTarget'] ?? null;
        if (!is_string($defaultCls) || $defaultCls === '' || !is_string($defaultStl) || $defaultStl === '') {
            fwrite(STDERR, "Component $tag is missing defaultClsTarget or defaultStlTarget in $rel\n");
            exit(1);
        }
        $components[$tag] = [
            'cls' => $defaultCls,
            'stl' => $defaultStl,
        ];
    }
}
ksort($components);

// 2. Extract tables deterministically.
$runtime = json_decode($runtimeBytes, true, flags: JSON_THROW_ON_ERROR);
$utilities = json_decode($utilitiesBytes, true, flags: JSON_THROW_ON_ERROR);

$colors = array_values($runtime['colors']);
$intensities = array_values(array_map('intval', $runtime['intensities']));
$breakpoints = array_values(array_map(static fn(array $b): string => (string) $b['key'], $runtime['breakpoints']));
$pseudoClasses = array_values(array_map(static fn(string $p): string => ltrim($p, ':'), $runtime['pseudoClasses']));
$pseudoElements = array_values(array_map(static fn(string $p): string => ltrim($p, ':'), $runtime['pseudoElements']));

$display = [];
$scaledSet = [];
$scaledVar = [];
$colorBaseSet = [];

foreach ($utilities['categories'] as $cat) {
    foreach ($cat['groups'] as $g) {
        foreach ($g['rules'] as $rule) {
            $sel = (string) $rule['selector'];
            if ($g['id'] === 'display' && str_starts_with($sel, '.display-')) {
                $display[substr($sel, 9)] = substr($sel, 1);
            }
            if (!empty($rule['scaled'])) {
                $cls = ltrim($sel, '.');
                if (!str_starts_with($cls, '[')) {
                    $base = (string) preg_replace('/\s.*$/', '', $cls);
                    $scaledSet[$base] = true;
                    if (!empty($rule['variables'])) {
                        $var = ltrim((string) $rule['variables'][0], '-');
                        if ($var !== $base) {
                            $scaledVar[$base] = $var;
                        }
                    }
                }
            }
            if (!empty($rule['opacity']) && empty($rule['dark'])) {
                $cls = ltrim($sel, '.');
                $base = (string) preg_replace('#/o$#', '', $cls);
                $colorBaseSet[$base] = true;
            }
        }
    }
}

$scaled = array_keys($scaledSet);
sort($scaled);
ksort($scaledVar);
$colorBases = array_keys($colorBaseSet);
sort($colorBases);

$tables = [
    'version' => $version,
    'colors' => $colors,
    'intensities' => $intensities,
    'breakpoints' => $breakpoints,
    'pseudoClasses' => $pseudoClasses,
    'pseudoElements' => $pseudoElements,
    'display' => $display,
    'scaled' => $scaled,
    'scaledVar' => $scaledVar,
    'colorBases' => $colorBases,
    'components' => $components,
];

// 3. Render outputs.
$tablesJson = json_encode($tables, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

$phpExport = static function (mixed $v, int $indent = 0) use (&$phpExport): string {
    $pad = str_repeat('    ', $indent);
    $inner = str_repeat('    ', $indent + 1);
    if (is_array($v)) {
        if ($v === []) {
            return '[]';
        }
        $lines = [];
        $isList = array_is_list($v);
        foreach ($v as $k => $val) {
            $prefix = $isList ? '' : var_export($k, true) . ' => ';
            $lines[] = $inner . $prefix . $phpExport($val, $indent + 1) . ',';
        }
        return "[\n" . implode("\n", $lines) . "\n$pad]";
    }
    return var_export($v, true);
};

$phpContent = "<?php\n\ndeclare(strict_types=1);\n\n"
    . "// Code generated by tools/tables.php from 0build {$tables['version']}. DO NOT EDIT.\n\n"
    . "namespace U;\n\n"
    . "final class TablesData\n{\n"
    . "    public const DATA = " . $phpExport($tables, 1) . ";\n"
    . "}\n";

$goAlignMap = static function (array $pairs): string {
    $maxLen = 0;
    foreach ($pairs as [$k, $_]) {
        $len = strlen($k);
        if ($len > $maxLen) {
            $maxLen = $len;
        }
    }
    $lines = [];
    foreach ($pairs as [$k, $v]) {
        $pad = str_repeat(' ', $maxLen - strlen($k));
        $lines[] = "\t$k: $pad$v,";
    }
    return implode("\n", $lines);
};
$goStringMap = static function (array $map) use ($goAlignMap): string {
    $pairs = [];
    foreach ($map as $k => $v) {
        $pairs[] = [json_encode((string) $k, JSON_UNESCAPED_SLASHES), json_encode((string) $v, JSON_UNESCAPED_SLASHES)];
    }
    return $goAlignMap($pairs);
};
$goBoolSet = static function (array $list) use ($goAlignMap): string {
    $pairs = [];
    foreach ($list as $k) {
        $pairs[] = [json_encode((string) $k, JSON_UNESCAPED_SLASHES), 'true'];
    }
    return $goAlignMap($pairs);
};
$goIntSet = static function (array $list) use ($goAlignMap): string {
    $pairs = [];
    foreach ($list as $n) {
        $pairs[] = [(string) $n, 'true'];
    }
    return $goAlignMap($pairs);
};
$goComponents = static function (array $comps) use ($goAlignMap): string {
    $pairs = [];
    foreach ($comps as $tag => $parts) {
        $cls = $parts['cls'] === null ? '""' : json_encode((string) $parts['cls'], JSON_UNESCAPED_SLASHES);
        $stl = $parts['stl'] === null ? '""' : json_encode((string) $parts['stl'], JSON_UNESCAPED_SLASHES);
        $pairs[] = [json_encode((string) $tag, JSON_UNESCAPED_SLASHES), "{Cls: $cls, Stl: $stl}"];
    }
    return $goAlignMap($pairs);
};

$goContent = "// Code generated by tools/tables.php from 0build {$tables['version']}. DO NOT EDIT.\n\n"
    . "package u\n\n"
    . "type componentDefaults struct {\n\tCls string\n\tStl string\n}\n\n"
    . "const tableZeroBuildVersion = " . json_encode($tables['version'], JSON_UNESCAPED_SLASHES) . "\n\n"
    . "var tableColors = map[string]bool{\n" . $goBoolSet($colors) . "\n}\n\n"
    . "var tableIntensities = map[int]bool{\n" . $goIntSet($intensities) . "\n}\n\n"
    . "var tableBreakpoints = map[string]bool{\n" . $goBoolSet($breakpoints) . "\n}\n\n"
    . "var tablePseudoClasses = map[string]bool{\n" . $goBoolSet($pseudoClasses) . "\n}\n\n"
    . "var tablePseudoElements = map[string]bool{\n" . $goBoolSet($pseudoElements) . "\n}\n\n"
    . "var tableDisplay = map[string]string{\n" . $goStringMap($display) . "\n}\n\n"
    . "var tableScaled = map[string]bool{\n" . $goBoolSet($scaled) . "\n}\n\n"
    . "var tableScaledVar = map[string]string{\n" . $goStringMap($scaledVar) . "\n}\n\n"
    . "var tableColorBases = map[string]bool{\n" . $goBoolSet($colorBases) . "\n}\n\n"
    . "var tableComponents = map[string]componentDefaults{\n" . $goComponents($components) . "\n}\n";

$targets = [
    "$root/tables.json" => $tablesJson,
    "$root/php/src/TablesData.php" => $phpContent,
    "$root/go/tables_data.go" => $goContent,
];

if ($checkOnly) {
    $drift = false;
    foreach ($targets as $path => $expected) {
        if (!is_file($path)) {
            fwrite(STDERR, "Missing generated file: $path\n");
            $drift = true;
            continue;
        }
        $actual = (string) file_get_contents($path);
        if ($actual !== $expected) {
            fwrite(STDERR, "Drift detected in $path\n");
            $drift = true;
        }
    }
    if ($drift) {
        exit(1);
    }
    echo "Tables OK (0build {$tables['version']}, " . count($components) . " components, " . count($scaled) . " scaled, " . count($colorBases) . " color bases)\n";
    exit(0);
}

foreach ($targets as $path => $content) {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create $dir\n");
        exit(1);
    }
    file_put_contents($path, $content);
}

echo "Generated tables for 0build {$tables['version']} (" . count($components) . " components, " . count($scaled) . " scaled, " . count($colorBases) . " color bases)\n";
