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

## Benchmark

Minification of 12 stylesheets (Tailwind CSS, Bootstrap, Font Awesome, ...; 3,177,483 bytes): the size of the output, and
the sum of the mean times of the files (Apple M2, PHP 8.6):

| Library | Output | Reduction | Time |
|---------|-------:|----------:|-----:|
| [wikimedia/minify - 2.13.0](https://github.com/wikimedia/minify) | 2,538,612 bytes | -20.1% | 22 ms |
| [tbela99/css (fast) - 2.7.0](https://github.com/tbela99/css) | 2,324,372 bytes | -26.8% | 54 ms |
| [matthiasmullie/minify - 1.3.76](https://github.com/matthiasmullie/minify) | 2,543,054 bytes | -20.0% | 125 ms |
| [tbela99/css - 2.7.0](https://github.com/tbela99/css) | 2,153,473 bytes | -32.2% | 131 ms |
| **[tbela/css-wasm - 2.7.0](https://github.com/tbela99/css-wasm)** | **2,153,473 bytes** | **-32.2%** | **183 ms** |
| [tubalmartin/cssmin - 4.1.1](https://github.com/tubalmartin/YUI-CSS-compressor-PHP-port) | 2,526,249 bytes | -20.5% | 358 ms |
| [cerdic/css-tidy - 3.1.1](https://github.com/Cerdic/CSSTidy) | 2,499,217 bytes | -21.3% | 999 ms |
| [wikimedia/less.php - 5.5.2](https://github.com/wikimedia/less.php) | 2,562,943 bytes | -19.3% | 2,083 ms |
| [sabberworm/php-css-parser - 9.5.0](https://github.com/MyIntervals/PHP-CSS-Parser) | 2,516,244 bytes | -20.8% | 2,575 ms |
| [scssphp/scssphp - 2.1.0](https://github.com/scssphp/scssphp) | 2,581,674 bytes | -18.8% | 6,220 ms |

The output of the package is the output of the extension. `fast` is the extension with `fastMode`. The time does not
include the load of the module by the first call of a process: about 6 ms from the cache, see
[The compiled module](#the-compiled-module).

The results of every file are in the [benchmark](https://tbela99.github.io/css/benchmark.html), and the comparison with
the extension in [the WebAssembly page](https://tbela99.github.io/css/wasm.html#benchmark). To compare them on your
machine: `php examples/benchmark.php /path/to/css_parser.so`.

## Large files

The package handles stylesheets of tens of megabytes. On `larger.css.txt` (23.5 MB) and `full.css.txt` (3.2 MB),
median time of `transform()` (Apple M2, PHP 8.6):

| Build | larger.css.txt | fastMode | full.css.txt | fastMode |
|-------|---------------:|---------:|-------------:|---------:|
| tbela/css-wasm 2.7.0 | 1,828 ms | 773 ms | 168 ms | 86 ms |
| css_parser 2.7.0 (extension) | 1,485 ms | 512 ms | 119 ms | 57 ms |

The default settings shrink `larger.css.txt` to 8.9 MB (-62.1%) and `full.css.txt` by 14.0%; `fastMode` is 2 to 3
times faster, with a smaller reduction (0.8% and 11.6%). The AST is stored in the memory of the module, outside of the
PHP heap, and released with the last reference to the result: `unset($result)` once the code is written. See
[Large files](https://tbela99.github.io/css/performance.html#large-files) and the
[large files benchmark](https://tbela99.github.io/css/benchmark.html#large).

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
