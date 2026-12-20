# Changelog

The changes of the package: the PHP classes, the runtime and the installation. The changes of the parser itself are in
the changelog of [@tbela99/css-parser](https://github.com/tbela99/css-parser/blob/master/CHANGELOG.md): the package
follows its versions.

# v2.6.0

The first version of the package: the API of the [css_parser extension](https://github.com/tbela99/css) 2.6.0, run by the
WebAssembly module of rust-css-parser through FFI, without a native extension.

## Feature

- [x] the functions, the classes and the enums of the extension are declared when it is not loaded
- [x] `css-wasm-install` installs the WebAssembly module and wasmtime, and compiles the module
- [x] the compiled module is cached in a directory private to the user
