# Changelog

The changes of the package: the PHP classes, the runtime and the installation. The changes of the parser itself are in
the changelog of [@tbela99/css-parser](https://github.com/tbela99/css-parser/blob/master/CHANGELOG.md): the package
follows its versions.

# v2.7.0

## Breaking

- [x] the WebAssembly module of rust-css-parser 2.7.0: `Features::DEFAULT` inlines the custom media queries (`Features::INLINE_CUSTOM_MEDIA`), see the changelog of the [css_parser extension](https://github.com/tbela99/css/blob/master/CHANGELOG.md)

## Performance

- [x] walkers and visitors: the columns of the arenas are read in the memory of the module, the nodes, the tokens and the strings are not read by calls of the module

## Feature

- [x] arena: `normalizeNameId()` and `atRuleNameId()`
- [x] `composer enums` writes `src/enums.php` and the stubs of the tests from the stubs of the extension (scripts/gen-enums.php)

## Fix

- [x] `css-wasm-install` replaces a module of another version than the one of the package: an update of the package kept the module of the previous version (dist/css_parser.wasm.version)
- [x] the error of a call that stops the module is explicit: the memory of the module is full, or the message of the internal error, instead of `unreachable`

# v2.6.0

The first version of the package: the API of the [css_parser extension](https://github.com/tbela99/css) 2.6.0, run by the
WebAssembly module of rust-css-parser through FFI, without a native extension.

## Feature

- [x] the functions, the classes and the enums of the extension are declared when it is not loaded
- [x] `css-wasm-install` installs the WebAssembly module and wasmtime, and compiles the module
- [x] the compiled module is cached in a directory private to the user
