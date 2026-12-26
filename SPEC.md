# `u` specification

Current version: in [VERSION](VERSION), locked to 0build version in [0build.lock.json](0build.lock.json).

`u` compiles 0build utility shorthand (`data-u`) into `class` and `style`, and compiles structured `cls` / `stl` maps into 0build's web component slot syntax. It depends only on 0build's generated [tables.json](tables.json) and knows nothing about ztml or any other template engine.

## 1. Contract

```
tag(tagName, attrs) -> newAttrs
```

- `tagName` is matched without regard to ASCII case.
- `attrs` is an ordered map of attribute names (ASCII lowercase) to values (`string`, `bool`, `nil`, `list`, or `map`).
- Only `data-u`, `class`, `style`, `cls` and `stl` are interpreted. All other attributes pass through untouched in order.
- `data-u` is always removed from the output.
- Output key order: existing kept keys in their original input order, then newly added `class` (if new), then newly added `style` (if new).
- `u` takes and returns plain text. When using `u` without ztml, HTML-decode attribute values before calling `tag` and HTML-escape the returned values when rendering HTML.
- Never pass untrusted user data into `data-u`, `cls` or `stl`.

## 2. `data-u` input formats

Tokens are collected from `data-u` as follows:

- `string`: split on ASCII whitespace (`[ \t\n\f\r]+`), skipping empty pieces.
- `list`: for each item, if it is a `string`, trim it and split on ASCII whitespace. All other types (`false`, `nil`, `""`, numbers, nested lists/maps) are skipped.
- `map`: for each `(key, value)` in insertion order:
  - `value === true`: trim `key`; if non-empty, split on ASCII whitespace.
  - `value` is a `string`: split `key` on ASCII whitespace and trim `value`. If neither is empty, emit each piece of `key` but the last as a token of its own, then `last + "=" + value`.
  - `value` is a `number`: the same, with `value` in ECMAScript `Number::toString` form (`-0` → `"0"`, no trailing `.0`). Skip it if it isn't finite.
  - `false`, `nil`, `""`, or any other type: skipped.
- `true`, `false`, or `nil`: produces no tokens (`data-u` is still removed).

> **PHP note:** In PHP, plain arrays cannot distinguish an empty map from an empty list, or a map whose keys are `"0"`, `"1"`, `"2"`, … in order from a list. Such arrays are treated as lists.

## 3. `data-u` compilation rules

All lookup tables come from [tables.json](tables.json) (generated from 0build's published registry JSON by `tools/tables.php`). One rule is `u`'s own (from `<x-ui>`): `text` aliases `color` **only** when the value is a valid color.

For each token:

1. **Literal braces:** if the token contains `=` AND (`{` or `}`), emit it untouched as a class (no split, no variable, no `_` replacement).
2. **Plain token** (no `=`): drop if it contains `;`, `{` or `}`. Otherwise run `parseKey(token)` to get `(pre, base, post)` and emit `pre + (display[base] ?? base) + post`.
3. **Key=value token:** split on the **first** `=` into `(key, value)`. Drop if:
   - `key == ""` or `value == ""`,
   - `key` contains `;`, or
   - `value` contains `;`.
4. Run `parseKey(key)` → `(pre, base, post)`:
   - Leading `*` on `base` sets `forced = true` and strips `*`; drop if `base` is now empty. (`forced` is ignored on non-scaled properties.)
5. **Color properties:** let `lookup = base` with any single trailing `/o` removed. If `lookup` is in `colorBases`, or is `text` (maps to `color`), try `color(value)`:
   - If `color(value)` returns `(css, alpha)`:
     - Let `prop` be `color` if `lookup == "text"`, else `lookup`.
     - Set variable `varName(pre + prop + post)` to `css`.
     - If `alpha != null`: let `cls = pre + prop + "/o" + post`; emit class `cls` and set variable `varName(cls)` to `alpha`.
     - Else: emit class `pre + prop + post`.
   - If `color(value)` returns `null` (for example `text=14px`), fall through to step 6.
6. Replace every `_` in `value` with an ASCII space (`U+0020`).
7. **Scaled properties:** if `base` is in `scaled`:
   - `numeric = forced || matches(/^-?\d*\.?\d+$/, value)`
   - Emit class `pre + (numeric ? base : "[" + base + "]") + post`.
   - Let `varBase = scaledVar[base] ?? base`.
   - Set variable `varName(pre + varBase + post)` to `value`.
8. **Passthrough:** emit class `pre + base + post` and set variable `varName(pre + base + post)` to `value`.

### 3.1 `parseKey(key)`

If `key` contains no `:`, return `("", key, "")`.

Split `key` on runs of `:+` keeping delimiters. If the first or last piece is empty, or any delimiter is neither `:` nor `::`, or any segment is empty, return `("", key, "")`.

Walk segments left to right:

- Before `base` is seen, recognize in any order (at most one of each):
  - `dark` (delimiter not `::`)
  - any entry of `breakpoints` (delimiter not `::`)
  - any entry of `pseudoClasses` (delimiter not `::`)
  - any entry of `pseudoElements` (`:` or `::`)
  - otherwise, if delimiter is `::`, return `("", key, "")`; else set `base = segment`.
- After `base` is seen:
  - `:` + entry of `pseudoClasses` (if not already seen)
  - `:` or `::` + entry of `pseudoElements` (if not already seen)
  - anything else returns `("", key, "")`.
- If `base` was never set, return `("", key, "")`.
- Return:
  - `pre = (dark ? "dark:" : "") + (bp ? bp + ":" : "")`
  - `base`
  - `post = (pseudoClass ? ":" + pseudoClass : "") + (pseudoElement ? "::" + pseudoElement : "")`

### 3.2 `varName(name)`

Replace every run of characters outside `[A-Za-z0-9]` with `-`, trim leading and trailing `-`, and prefix `--`.

Example: `dark:sm:bg/o:hover` → `--dark-sm-bg-o-hover`.

### 3.3 `color(value)`

- **Raw color** (`isRawColor`): matches (ASCII case-insensitive) `^#[0-9a-f]{3,8}$` or `^(rgb|hsl|oklch|oklab|color-mix|var)\((?:[^()]+|\([^()]*\))+\)$`. If `value` itself matches, return `(replace("_", " ", value), null)`.
- Otherwise, split at the **last** `/` (if any) into `(baseColor, rawAlpha)`. If present, `alpha = opacityPercent(rawAlpha)`; if `alpha == null`, return `null`.
- Match `baseColor`:
  - Named color: `white` → `var(--color-white)`, `black` → `var(--color-black)`, `transparent` → `transparent`, `current` → `currentColor`, `inherit` → `inherit`.
  - Palette: `^([a-z]+)-(\d+)$` where color is in `colors` and integer intensity is in `intensities` → `var(--color-{color}-{intensity})`.
  - Raw color: `isRawColor(baseColor)` → `replace("_", " ", baseColor)`.
  - Otherwise return `null`.

### 3.4 `opacityPercent(raw)`

1. Trim ASCII whitespace. If wrapped in `[` and `]`, unwrap and trim again.
2. If it matches `^var\(--[a-z0-9-]+\)$` (ASCII case-insensitive), return it as-is.
3. Match `^(\d+(?:\.\d+)?|\.\d+)(%?)$`; if no match, return `null`.
4. If there is no `%` and the written value is at most 1, move the decimal point of the written number two places to the right.
5. Round the result to 4 decimals, half up, on the written digits and not on a float.
6. If it is over 100, return `null`. Otherwise strip trailing zeros and the decimal point, and append `%`.

## 4. Merging `class` and `style`

- **Classes:** if `data-u` produced at least one class:
  - Start with existing `class` split on ASCII whitespace (if it is a `string`).
  - Append generated classes.
  - Deduplicate keeping first occurrence and join with a single ASCII space (`U+0020`).
  - If `data-u` produced no classes, leave existing `class` untouched.
- **Styles:** if `data-u` produced at least one variable:
  - Later duplicate variable names overwrite earlier values in place (preserving first position).
  - Format each variable as `{name}: {value};` joined with a single space.
  - If existing `style` is a `string` whose trimmed value is non-empty, append it after a single space (adding a trailing `;` if it doesn't already end with `;`).
  - If `data-u` produced no variables, leave existing `style` untouched.

## 5. `cls` and `stl` (0build web components)

`cls` and `stl` are processed **only** when lowercase `tagName` is a key in `tables.components` (the 30 0build `z-*` web components). On all other tags, `cls` and `stl` are returned completely untouched.

On a 0build web component:

- `string` or `true`: left completely untouched (hand-written slot syntax passes straight through).
- `false` or `nil`: omitted.
- `list` or `map`: compiled to 0build's `parseOptions` format. If the result is `""`, the attribute is omitted.

### 5.1 Splitting flat entries and slots

- A top-level `list` has only flat entries: each `string` item is kept.
- A top-level `map` separates entries in insertion order:
  - If the value is a `list` or `map`, it is a **slot**. If the key matches `^[a-z][a-z0-9_-]*$` (ASCII case-insensitive), collect its items (`list`: non-empty `string` items; `map`: keys whose value is not `false`, `nil`, or `""`); otherwise drop it.
  - Any other value is a **flat** conditional entry: keep the key unless the value is `false`, `nil`, or `""`.

### 5.2 Item normalization

- **`cls`**: split each kept string on ASCII whitespace, drop empty tokens and any token containing `;`, deduplicate keeping first occurrence within each segment.
- **`stl`**: split each kept string into CSS declarations on `;` outside parentheses `(...)` and quotes (`'` / `"`), trim each, drop empty declarations.

### 5.3 Escaping

Inside **every** item (both flat and slotted output, fixing 0build's `parseOptions` bugs):

- Escape every unescaped `:` → `\:` (leave already-escaped `\:` as `\:`).
- Escape every unescaped `;` → `\;` (leave already-escaped `\;` as `\;`).

Segment glue: `" "` for `cls`, `"\; "` for `stl`.

### 5.4 Formatting

- **No slots** (flat only): join escaped flat items with the segment glue.
- **Slots present and flat items non-empty:** assign flat items to the component's default part (`tables.components[tag].cls` for `cls`, `tables.components[tag].stl` for `stl`):
  - If an explicit slot with that same default part name already exists, prepend the flat items to that slot's items (deduplicating for `cls`).
  - Otherwise, prepend a segment for that default part before the other slots.
- Skip empty segments. Format each non-empty slot as `{name}: {joinedItems}` and join slots with `"; "`.

## 6. Conformance tests

Each test is a JSON file `tests/<group>/<case>.json`:

```json
{
  "tag": "section",
  "in": { "class": "card", "data-u": "md:flex bg=pink-500/50 p=4" },
  "out": { "class": "card md:display-flex bg/o p", "style": "--bg: var(--color-pink-500); --bg-o: 50%; --p: 4;" }
}
```

Engines compare both key order and values of `out`.
