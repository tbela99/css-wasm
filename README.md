<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/logo-dark.svg">
    <img alt="css-parser" src="assets/logo.svg" width="420">
  </picture>
</p>

# tbela/css-wasm

A CSS parser, validator, minifier and renderer for PHP, without a native extension: the API of the
[css_parser extension](https://github.com/tbela99/css) (`tbela99/css`), run by the WebAssembly module of
[rust-css-parser](https://crates.io/crates/rust-css-parser) in [wasmtime](https://wasmtime.dev), through
[FFI](https://www.php.net/manual/en/book.ffi.php).

The package declares the functions, the classes and the enums of the extension when the
extension is not loaded: `TBela\CSS\transform()`, `bundle()`, `parse()`, `render()`, `AstArena`, `TransformResult`, `Features`,
`EnumToken`, ... The code written for the extension runs unchanged, with the same output. The extension is about 1.35 times faster: use it when
it can be installed.

## Install

PHP 8.1 or later, with FFI enabled (`ffi.enable=true` in php.ini: the default, `preload`, only enables it in the CLI).

```shell
composer require tbela/css-wasm
# the module (npm registry) and the C API of wasmtime (its GitHub release) in the package, and the compiled module
vendor/bin/css-wasm-install
```

## Usage

```php
require 'vendor/autoload.php';

use TBela\CSS\{AstArena, Features};
use function TBela\CSS\transform;

$result = transform('.card { color: #ff0000; margin: 0 0 0 0; & .title { width: 1px } } .empty {}', [
    'beautify' => true,
    'features' => Features::DEFAULT | Features::EXPAND_NESTING_RULES,
    'visitor' => [
        'Declaration' => function (AstArena $arena, int $id): void {
            if ($arena->getName($id) === 'width') {
                $arena->setNameString($id, 'height');
            }
        },
    ],
]);

echo $result->code;
```

```css
.card {
 color: red;
 margin: 0
}
.card .title {
 height: 1px
}
```

The documentation of the extension applies: [https://tbela99.github.io/css](https://tbela99.github.io/css), and
[the WebAssembly page](https://tbela99.github.io/css/wasm.html) for the settings of the package.

## The compiled module

wasmtime compiles the module to machine code, about 0.4 s. The compiled module is cached by default, in a directory
private to the user (`css-wasm-<user id>` in the temporary directory): the next requests load it in a few
milliseconds. The settings (environment variables, or `TBela\CSS\Wasm\Runtime::configure()` before the first call):

| Setting | Environment variable | Default |
|---------|----------------------|---------|
| `wasmtime` | `CSS_WASM_WASMTIME` | `lib/` of the package |
| `module` | `CSS_WASM_MODULE` | `dist/css_parser.wasm`, installed by `css-wasm-install` |
| `cache` (a directory, or `false`) | `CSS_WASM_CACHE` (`off` disables it) | `css-wasm-<user id>` in the temporary directory |

## Examples

- [examples/example.php](examples/example.php): visitors, the AST, colors
- [examples/benchmark.php](examples/benchmark.php): the extension and the package, on the same stylesheets

## Tests

The tests of the extension ([tbela99/css](https://github.com/tbela99/css)), copied in [test/](test/), the examples, and
the examples of the guides of tbela99/css (checked out next to this repository, or `CSS_GUIDES=/path/to/css/files`), run
by the package. The runner needs no dependency, and runs without php.ini when the extension is installed: it would
replace the package. It prints a dot per test, and the output of a test when it fails only.

```shell
composer install-wasm    # once: the module, wasmtime and the compiled module
composer test            # every test
composer test -- Color   # the tests whose name contains Color; --part=1/4 runs one test of 4
composer test:examples   # examples/example.php
composer test:guides     # the examples of the guides
```

CI runs them on every supported version of PHP, on linux (glibc, musl), macOS and windows.

## Changelog

The changes of the package are in [CHANGELOG.md](CHANGELOG.md), the changes of the parser in the
[TypeScript repository changelog](https://github.com/tbela99/css-parser/blob/master/CHANGELOG.md). The version of the
package is `Runtime::MODULE_VERSION`: a push to `master` with a new version releases it once the tests pass, with its
section of the changelog as the description.

## License

MIT
