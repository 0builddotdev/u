<?php

declare(strict_types=1);

namespace U;

/**
 * Compiles 0build utility shorthand (`data-u`) into `class` + `style`, and
 * formats `cls` / `stl` maps into 0build web component slot syntax.
 *
 * Zero dependency on ztml or any template engine.
 */
final class U
{
    public const VERSION = '0.1.0';
    public const OBUILD_VERSION = TablesData::DATA['version'];
    public const ON = ['data-u', 'cls', 'stl'];
    public const WITH = ['class', 'style'];

    private const NAMED_COLORS = [
        'white' => 'var(--color-white)',
        'black' => 'var(--color-black)',
        'transparent' => 'transparent',
        'current' => 'currentColor',
        'inherit' => 'inherit',
    ];

    /** @var array<string, true>|null */
    private static ?array $colorSet = null;
    /** @var array<int, true>|null */
    private static ?array $intensitySet = null;
    /** @var array<string, true>|null */
    private static ?array $breakpointSet = null;
    /** @var array<string, true>|null */
    private static ?array $pseudoClassSet = null;
    /** @var array<string, true>|null */
    private static ?array $pseudoElementSet = null;
    /** @var array<string, true>|null */
    private static ?array $scaledSet = null;
    /** @var array<string, true>|null */
    private static ?array $colorBaseSet = null;

    private static function initSets(): void
    {
        if (self::$colorSet !== null) {
            return;
        }
        $d = TablesData::DATA;
        self::$colorSet = array_fill_keys($d['colors'], true);
        self::$intensitySet = array_fill_keys($d['intensities'], true);
        self::$breakpointSet = array_fill_keys($d['breakpoints'], true);
        self::$pseudoClassSet = array_fill_keys($d['pseudoClasses'], true);
        self::$pseudoElementSet = array_fill_keys($d['pseudoElements'], true);
        self::$scaledSet = array_fill_keys($d['scaled'], true);
        self::$colorBaseSet = array_fill_keys($d['colorBases'], true);
    }

    /**
     * Rewrite start-tag attributes for a single HTML element (SPEC §1).
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public static function tag(string $tag, array $attrs): array
    {
        self::initSets();
        $tagLower = strtolower($tag);
        $components = TablesData::DATA['components'];
        $comp = $components[$tagLower] ?? null;

        $out = [];
        $hasDataU = array_key_exists('data-u', $attrs);
        $classes = [];
        $vars = [];

        if ($hasDataU) {
            [$classes, $vars] = self::compileU(self::uTokens($attrs['data-u']));
        }

        // Copy existing kept keys in original order, rewriting class/style/cls/stl as needed.
        $wroteClass = false;
        $wroteStyle = false;
        foreach ($attrs as $key => $value) {
            $lower = strtolower((string) $key);
            if ($lower === 'data-u') {
                continue;
            }
            if ($lower === 'class') {
                if ($classes !== []) {
                    $existing = is_string($value) ? self::splitWs($value) : [];
                    $merged = self::uniqueTokens(array_merge($existing, $classes));
                    $out[$lower] = implode(' ', $merged);
                } else {
                    $out[$lower] = $value;
                }
                $wroteClass = true;
                continue;
            }
            if ($lower === 'style') {
                if ($vars !== []) {
                    $out[$lower] = self::mergeStyles($vars, is_string($value) ? $value : '');
                } else {
                    $out[$lower] = $value;
                }
                $wroteStyle = true;
                continue;
            }
            if (($lower === 'cls' || $lower === 'stl') && $comp !== null) {
                if ($value === false || $value === null) {
                    continue;
                }
                if (is_array($value)) {
                    $defaultPart = (string) ($comp[$lower] ?? '');
                    $formatted = $lower === 'cls'
                        ? self::formatCls($value, $defaultPart)
                        : self::formatStl($value, $defaultPart);
                    if ($formatted !== '') {
                        $out[$lower] = $formatted;
                    }
                    continue;
                }
                // string or true: pass through untouched
                $out[$lower] = $value;
                continue;
            }
            $out[$lower] = $value;
        }

        // Append newly generated class, then newly generated style (SPEC §1).
        if (!$wroteClass && $classes !== []) {
            $out['class'] = implode(' ', self::uniqueTokens($classes));
        }
        if (!$wroteStyle && $vars !== []) {
            $out['style'] = self::mergeStyles($vars, '');
        }

        return $out;
    }

    /** @return list<string> */
    private static function uTokens(mixed $raw): array
    {
        if (is_string($raw)) {
            return self::splitWs($raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $tokens = [];
        if (array_is_list($raw)) {
            foreach ($raw as $item) {
                if (is_string($item)) {
                    foreach (self::splitWs($item) as $tok) {
                        $tokens[] = $tok;
                    }
                }
            }
            return $tokens;
        }
        foreach ($raw as $key => $value) {
            if ($value === true) {
                $k = self::trimWs((string) $key);
                if ($k !== '') {
                    foreach (self::splitWs($k) as $tok) {
                        $tokens[] = $tok;
                    }
                }
            } elseif (is_string($value)) {
                $parts = self::splitWs((string) $key);
                $v = self::trimWs($value);
                if ($parts !== [] && $v !== '') {
                    $last = array_pop($parts);
                    foreach ($parts as $tok) {
                        $tokens[] = $tok;
                    }
                    $tokens[] = $last . '=' . $v;
                }
            } elseif (is_int($value) || is_float($value)) {
                $f = (float) $value;
                if (!is_finite($f)) {
                    continue;
                }
                $parts = self::splitWs((string) $key);
                if ($parts !== []) {
                    $last = array_pop($parts);
                    foreach ($parts as $tok) {
                        $tokens[] = $tok;
                    }
                    $tokens[] = $last . '=' . self::formatNumber($f);
                }
            }
        }
        return $tokens;
    }

    /** @return array{0: list<string>, 1: array<string, string>} */
    private static function compileU(array $tokens): array
    {
        $display = TablesData::DATA['display'];
        $scaledVar = TablesData::DATA['scaledVar'];
        $classes = [];
        $vars = [];

        foreach ($tokens as $token) {
            // 1. Literal braces: `=` AND (`{` or `}`) -> straight to class untouched.
            $eq = strpos($token, '=');
            if ($eq !== false && (str_contains($token, '{') || str_contains($token, '}'))) {
                $classes[] = $token;
                continue;
            }

            // 2. Plain token (no `=`).
            if ($eq === false) {
                if (preg_match('/[;{}]/', $token) === 1) {
                    continue;
                }
                [$pre, $base, $post] = self::parseKey($token);
                $classes[] = $pre . ($display[$base] ?? $base) . $post;
                continue;
            }

            // 3. Key=value token (split on first `=`).
            $key = substr($token, 0, $eq);
            $value = substr($token, $eq + 1);
            if (
                $key === ''
                || $value === ''
                || str_contains($key, ';')
                || str_contains($value, ';')
            ) {
                continue;
            }

            // 4. Parse key and forced numeric prefix `*`.
            [$pre, $base, $post] = self::parseKey($key);
            $forced = str_starts_with($base, '*');
            if ($forced) {
                $base = substr($base, 1);
                if ($base === '') {
                    continue;
                }
            }

            // 5. Colors.
            $lookup = (string) preg_replace('#/o$#D', '', $base);
            $isColorProp = isset(self::$colorBaseSet[$lookup]) || $lookup === 'text';
            if ($isColorProp) {
                $color = self::color($value);
                if ($color !== null) {
                    [$css, $alpha] = $color;
                    $prop = $lookup === 'text' ? 'color' : $lookup;
                    $vars[self::varName($pre . $prop . $post)] = $css;
                    if ($alpha !== null) {
                        $cls = $pre . $prop . '/o' . $post;
                        $classes[] = $cls;
                        $vars[self::varName($cls)] = $alpha;
                    } else {
                        $classes[] = $pre . $prop . $post;
                    }
                    continue;
                }
            }

            // 6. Replace `_` with ASCII space.
            $value = str_replace('_', ' ', $value);

            // 7. Scaled properties.
            if (isset(self::$scaledSet[$base])) {
                $numeric = $forced || preg_match('/^-?\d*\.?\d+$/D', $value) === 1;
                $classes[] = $pre . ($numeric ? $base : '[' . $base . ']') . $post;
                $varBase = $scaledVar[$base] ?? $base;
                $vars[self::varName($pre . $varBase . $post)] = $value;
                continue;
            }

            // 8. Passthrough.
            $classes[] = $pre . $base . $post;
            $vars[self::varName($pre . $base . $post)] = $value;
        }

        return [$classes, $vars];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private static function parseKey(string $key): array
    {
        if (!str_contains($key, ':')) {
            return ['', $key, ''];
        }
        $parts = preg_split('/(:+)/', $key, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || $parts[0] === '' || $parts[count($parts) - 1] === '') {
            return ['', $key, ''];
        }

        $dark = false;
        $bp = null;
        $pseudoClass = null;
        $pseudoElement = null;
        $base = null;

        for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
            $delim = $i === 0 ? '' : $parts[$i - 1];
            $seg = $parts[$i];
            if ($seg === '' || ($delim !== '' && $delim !== ':' && $delim !== '::')) {
                return ['', $key, ''];
            }

            if ($base === null) {
                if ($seg === 'dark' && $delim !== '::') {
                    if ($dark) {
                        return ['', $key, ''];
                    }
                    $dark = true;
                    continue;
                }
                if (isset(self::$breakpointSet[$seg]) && $delim !== '::') {
                    if ($bp !== null) {
                        return ['', $key, ''];
                    }
                    $bp = $seg;
                    continue;
                }
                if (isset(self::$pseudoClassSet[$seg]) && $delim !== '::') {
                    if ($pseudoClass !== null) {
                        return ['', $key, ''];
                    }
                    $pseudoClass = $seg;
                    continue;
                }
                if (isset(self::$pseudoElementSet[$seg])) {
                    if ($pseudoElement !== null) {
                        return ['', $key, ''];
                    }
                    $pseudoElement = $seg;
                    continue;
                }
                if ($delim === '::') {
                    return ['', $key, ''];
                }
                $base = $seg;
                continue;
            }

            if ($delim === ':' && isset(self::$pseudoClassSet[$seg])) {
                if ($pseudoClass !== null) {
                    return ['', $key, ''];
                }
                $pseudoClass = $seg;
                continue;
            }
            if (($delim === '::' || $delim === ':') && isset(self::$pseudoElementSet[$seg])) {
                if ($pseudoElement !== null) {
                    return ['', $key, ''];
                }
                $pseudoElement = $seg;
                continue;
            }
            return ['', $key, ''];
        }

        if ($base === null) {
            return ['', $key, ''];
        }

        $pre = ($dark ? 'dark:' : '') . ($bp !== null ? $bp . ':' : '');
        $post = ($pseudoClass !== null ? ':' . $pseudoClass : '') . ($pseudoElement !== null ? '::' . $pseudoElement : '');
        return [$pre, $base, $post];
    }

    private static function varName(string $name): string
    {
        $slug = (string) preg_replace('/[^A-Za-z0-9]+/', '-', $name);
        return '--' . trim($slug, '-');
    }

    /** @return array{0: string, 1: ?string}|null */
    private static function color(string $value): ?array
    {
        if (self::isRawColor($value)) {
            return [str_replace('_', ' ', $value), null];
        }

        $base = $value;
        $alpha = null;
        $pos = strrpos($value, '/');
        if ($pos !== false) {
            $base = substr($value, 0, $pos);
            $alpha = self::opacityPercent(substr($value, $pos + 1));
            if ($alpha === null) {
                return null;
            }
        }

        if (isset(self::NAMED_COLORS[$base])) {
            return [self::NAMED_COLORS[$base], $alpha];
        }

        if (
            preg_match('/^([a-z]+)-(\d+)$/D', $base, $m) === 1
            && isset(self::$colorSet[$m[1]])
            && isset(self::$intensitySet[(int) $m[2]])
        ) {
            $intensity = (int) $m[2];
            return ["var(--color-{$m[1]}-{$intensity})", $alpha];
        }

        if (self::isRawColor($base)) {
            return [str_replace('_', ' ', $base), $alpha];
        }

        return null;
    }

    private static function isRawColor(string $value): bool
    {
        return preg_match(
            '/^(#[0-9a-f]{3,8}|(?:rgb|hsl|oklch|oklab|color-mix|var)\((?:[^()]++|\([^()]*+\))++\))$/iD',
            $value,
        ) === 1;
    }

    private static function opacityPercent(string $raw): ?string
    {
        $raw = self::trimWs($raw);
        if (str_starts_with($raw, '[') && str_ends_with($raw, ']')) {
            $raw = self::trimWs(substr($raw, 1, -1));
        }
        if (preg_match('/^var\(--[a-z0-9-]+\)$/iD', $raw) === 1) {
            return $raw;
        }
        if (preg_match('/^(\d+(?:\.\d+)?|\.\d+)(%?)$/D', $raw, $m) !== 1) {
            return null;
        }
        [$int, $frac] = explode('.', $m[1]) + [1 => ''];
        $int = ltrim($int, '0');
        $atMostOne = $int === '' || ($int === '1' && trim($frac, '0') === '');
        if ($m[2] === '' && $atMostOne) {
            $f2 = str_pad($frac, 2, '0');
            $int = ltrim($int . substr($f2, 0, 2), '0');
            $frac = substr($f2, 2);
        }
        if (strlen($int) > 3) {
            return null;
        }
        $whole = $int === '' ? 0 : (int) $int;
        $f5 = str_pad(substr($frac, 0, 5), 5, '0');
        $scaled = $whole * 10000 + (int) substr($f5, 0, 4) + ($f5[4] >= '5' ? 1 : 0);
        if ($scaled > 1000000) {
            return null;
        }
        $intOut = intdiv($scaled, 10000);
        $fracOut = $scaled % 10000;
        return $fracOut === 0
            ? $intOut . '%'
            : $intOut . '.' . rtrim(sprintf('%04d', $fracOut), '0') . '%';
    }

    /** @param array<string, string> $vars */
    private static function mergeStyles(array $vars, string $existing): string
    {
        $parts = [];
        foreach ($vars as $name => $value) {
            $parts[] = "$name: $value;";
        }
        $user = self::trimWs($existing);
        if ($user !== '') {
            $parts[] = str_ends_with($user, ';') ? $user : $user . ';';
        }
        return implode(' ', $parts);
    }

    /** @param array<mixed> $input */
    private static function formatCls(array $input, string $defaultPart): string
    {
        [$flat, $slots] = self::splitSlots($input);
        $flatItems = self::clsItems($flat);
        if ($slots === []) {
            return implode(' ', array_map(self::escapeOptionValue(...), $flatItems));
        }
        $slotItems = [];
        foreach ($slots as $name => $entries) {
            $slotItems[$name] = self::clsItems($entries);
        }
        return self::joinSlots($flatItems, $slotItems, $defaultPart, ' ', true);
    }

    /** @param array<mixed> $input */
    private static function formatStl(array $input, string $defaultPart): string
    {
        [$flat, $slots] = self::splitSlots($input);
        $flatItems = self::stlItems($flat);
        if ($slots === []) {
            return implode('\; ', array_map(self::escapeOptionValue(...), $flatItems));
        }
        $slotItems = [];
        foreach ($slots as $name => $entries) {
            $slotItems[$name] = self::stlItems($entries);
        }
        return self::joinSlots($flatItems, $slotItems, $defaultPart, '\; ', false);
    }

    /**
     * @param array<mixed> $input
     * @return array{0: list<string>, 1: array<string, list<string>>}
     */
    private static function splitSlots(array $input): array
    {
        $flat = [];
        $slots = [];
        if (array_is_list($input)) {
            foreach ($input as $item) {
                if (is_string($item) && $item !== '') {
                    $flat[] = $item;
                }
            }
            return [$flat, $slots];
        }
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $slotName = (string) $key;
                if (preg_match('/^[a-z][a-z0-9_-]*$/iD', $slotName) === 1) {
                    $slots[$slotName] = self::collectEntries($value);
                }
                continue;
            }
            if ($value === false || $value === null || $value === '') {
                continue;
            }
            $flat[] = (string) $key;
        }
        return [$flat, $slots];
    }

    /**
     * @param array<mixed> $entries
     * @return list<string>
     */
    private static function collectEntries(array $entries): array
    {
        $out = [];
        if (array_is_list($entries)) {
            foreach ($entries as $item) {
                if (is_string($item) && $item !== '') {
                    $out[] = $item;
                }
            }
            return $out;
        }
        foreach ($entries as $key => $value) {
            if ($value === false || $value === null || $value === '') {
                continue;
            }
            $out[] = (string) $key;
        }
        return $out;
    }

    /**
     * @param list<string> $raw
     * @return list<string>
     */
    private static function clsItems(array $raw): array
    {
        $out = [];
        $seen = [];
        foreach ($raw as $s) {
            foreach (self::splitWs($s) as $tok) {
                if (str_contains($tok, ';') || isset($seen[$tok])) {
                    continue;
                }
                $seen[$tok] = true;
                $out[] = $tok;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $raw
     * @return list<string>
     */
    private static function stlItems(array $raw): array
    {
        $out = [];
        foreach ($raw as $s) {
            foreach (self::splitDeclarations($s) as $decl) {
                $decl = self::trimWs($decl);
                if ($decl !== '') {
                    $out[] = $decl;
                }
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function splitDeclarations(string $css): array
    {
        $out = [];
        $buf = '';
        $depth = 0;
        $quote = null;
        $len = strlen($css);
        for ($i = 0; $i < $len; $i++) {
            $c = $css[$i];
            if ($quote !== null) {
                if ($c === $quote) {
                    $quote = null;
                }
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')' && $depth > 0) {
                $depth--;
            } elseif ($c === ';' && $depth === 0) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $out[] = $buf;
        return $out;
    }

    private static function escapeOptionValue(string $s): string
    {
        return (string) preg_replace('/(?<!\\\\)([:;])/', '\\\\$1', $s);
    }

    /**
     * @param list<string> $flatItems
     * @param array<string, list<string>> $slots
     */
    private static function joinSlots(array $flatItems, array $slots, string $defaultPart, string $glue, bool $dedup): string
    {
        if ($flatItems !== []) {
            if (array_key_exists($defaultPart, $slots)) {
                $merged = array_merge($flatItems, $slots[$defaultPart]);
                $slots[$defaultPart] = $dedup ? self::uniqueTokens($merged) : $merged;
            } else {
                $slots = [$defaultPart => $flatItems] + $slots;
            }
        }
        $segments = [];
        foreach ($slots as $name => $items) {
            if ($items !== []) {
                $segments[] = $name . ': ' . implode($glue, array_map(self::escapeOptionValue(...), $items));
            }
        }
        return implode('; ', $segments);
    }

    /** @return list<string> */
    private static function splitWs(string $s): array
    {
        $parts = preg_split('/[ \t\n\f\r]+/', self::trimWs($s), -1, PREG_SPLIT_NO_EMPTY);
        return $parts === false ? [] : $parts;
    }

    private static function trimWs(string $s): string
    {
        return trim($s, " \t\n\f\r");
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private static function uniqueTokens(array $tokens): array
    {
        $out = [];
        $seen = [];
        foreach ($tokens as $tok) {
            if (!isset($seen[$tok])) {
                $seen[$tok] = true;
                $out[] = $tok;
            }
        }
        return $out;
    }

    /** ECMAScript Number::toString form for finite doubles. */
    private static function formatNumber(float $value): string
    {
        if ($value == 0.0) {
            return '0'; // covers -0
        }
        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);

        // The shortest digits, with abs = 0.digits * 10^n.
        [$mantissa, $exponent] = explode('E', sprintf('%.*H', -1, $abs)) + [1 => '0'];
        [$whole, $fraction] = explode('.', $mantissa) + [1 => ''];
        $all = $whole . $fraction;
        $digits = ltrim($all, '0');
        $n = strlen($whole) + (int) $exponent - (strlen($all) - strlen($digits));
        $digits = rtrim($digits, '0');
        $k = strlen($digits);

        if ($k <= $n && $n <= 21) {
            return $sign . $digits . str_repeat('0', $n - $k);
        }
        if (0 < $n && $n <= 21) {
            return $sign . substr($digits, 0, $n) . '.' . substr($digits, $n);
        }
        if (-6 < $n && $n <= 0) {
            return $sign . '0.' . str_repeat('0', -$n) . $digits;
        }
        $exponent = $n - 1;
        $e = ($exponent >= 0 ? 'e+' : 'e-') . abs($exponent);
        if ($k === 1) {
            return $sign . $digits . $e;
        }
        return $sign . $digits[0] . '.' . substr($digits, 1) . $e;
    }
}
