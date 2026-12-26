# u

**0build utilities in your server-side templates.**

`u` compiles `data-u="md:flex bg=pink-500/50 p=4"` into 0build's classes and CSS variables, and formats `cls` / `stl` maps into 0build web component slot syntax.

- Spec: [SPEC.md](SPEC.md) (version in [VERSION](VERSION), locked to 0build version in [0build.lock.json](0build.lock.json))
- Zero drift: tables are generated from `https://0build.dev/registry` and verified against SHA-256 hashes in [0build.lock.json](0build.lock.json)
- Independent: `u` knows nothing about ztml or any other template engine

## Connect `u` to `ztml`

### PHP (`0build/u`)

```php
use U\U;
use Ztml\Plugin;
use Ztml\Views;

$views = new Views(
    '/app/views',
    '/app/cache/ztml',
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
```

### Go (`module u`)

```go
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
