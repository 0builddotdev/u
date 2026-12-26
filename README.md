# u

**0build utilities in your server-side templates.**

`u` compiles `data-u="md:flex bg=pink-500/50 p=4"` into 0build's classes and CSS variables, and formats `cls` / `stl` maps into 0build web component slot syntax.

- Spec: [SPEC.md](SPEC.md) (version in [VERSION](VERSION), locked to 0build version in [0build.lock.json](0build.lock.json))
- Zero drift: tables are generated from `https://0build.dev/registry` and verified against SHA-256 hashes in [0build.lock.json](0build.lock.json)
- Independent: `u` knows nothing about ztml or any other template engine

## Install

### PHP ([`0builddotdev/u`](https://packagist.org/packages/0builddotdev/u))

Requires PHP 8.1+.

```sh
composer require 0builddotdev/u
```

With ztml (requires PHP 8.5+ with `ext-bcmath`):

```sh
composer require 0builddotdev/ztml 0builddotdev/u
```

Without Composer, `require 'u/php/u.php';` from a clone loads `U\U`.

From a local clone:

```sh
composer config repositories.u path ../u
composer require 0builddotdev/u:@dev
```

### Go (`github.com/0builddotdev/u/go`)

Requires Go 1.24+ (or Go 1.27+ with ztml).

```sh
go get github.com/0builddotdev/u/go
```

From a local clone:

```sh
go mod edit -require=github.com/0builddotdev/u/go@v0.0.0 -replace=github.com/0builddotdev/u/go=../u/go
```

## Safety

Never put untrusted user data in `data-u`, `cls` or `stl`.

`u` takes and returns plain text. When using `u` without ztml, HTML-decode attribute values before calling `u` and HTML-escape the returned values when rendering HTML.

## Usage

`data-u` accepts a string, a list of strings, or a map:

- String: `"md:flex bg=pink-500/50 p=4"`
- List: `["md:flex", "p=4"]`
- Map: `{"flex gap": 2, "bg": "pink-500/50", "font-size": "14px", "hidden": false}`

Keys with spaces in a `data-u` map emit every piece before the last as its own token, then `last=value`. For a font size, use `font-size=14px` — 0build has no `text` class, so `text=14px` does nothing (`text` only aliases `color` for valid color values).

On 0build `z-*` web components, `cls` and `stl` accept a list or map and compile into slot syntax:

- `cls`: `{"w-full": true, "button": ["base", "md:flex"]}` → `button: base w-full md\:flex`
- `stl`: `{"dropdown": ["z-index: 1020"]}` → `dropdown: z-index\: 1020`

A string value in a `cls` or `stl` map is only a truthy condition, not a slot value: `{ "button": "w-full" }` gives `cls="button"`, while `{ "button": ["w-full"] }` gives `cls="button: w-full"`.

## Connect `u` to `ztml`

### PHP (`0builddotdev/u`)

```php
require __DIR__ . '/vendor/autoload.php';

use U\U;
use Ztml\Plugin;
use Ztml\Views;

$views = new Views(
    __DIR__ . '/views',
    __DIR__ . '/cache/ztml',
    ['user' => $user],
    plugins: [
        new Plugin(
            on: U::ON,
            run: U::tag(...),
            version: U::VERSION . '+0build.' . U::OBUILD_VERSION,
            with: U::WITH,
        ),
    ],
);

echo $views->render('home', ['name' => 'Ada', 'wide' => true]);
```

### Go (`github.com/0builddotdev/u/go`)

```go
import (
	u "github.com/0builddotdev/u/go"
	ztml "github.com/0builddotdev/ztml/go"
)

plugin := ztml.Plugin{
    On:      u.On,
    With:    u.With,
    Version: u.Version + "+0build." + u.ZeroBuildVersion,
    Run: func(tag string, attrs *ztml.Map) *ztml.Map {
        out := ztml.NewMap()
        for _, a := range u.Tag(tag, attrs) {
            out.Set(a.Name, a.Value)
        }
        return out
    },
}

options := ztml.Options{Files: os.DirFS("views"), Plugins: []ztml.Plugin{plugin}}
```

## Updating 0build tables

```sh
php tools/pull.php          # pulls from https://0build.dev/registry (from llms.txt)
php tools/tables.php        # regenerates tables.json, php/src/TablesData.php, go/tables_data.go
php tools/tables.php --check
```

## Tests

```sh
php tools/tables.php --check
php php/tests/run.php
cd go && go test -count=1 ./...
```

Both engines run the same JSON conformance suite in [tests/](tests/).
