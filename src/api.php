<?php
/**
 * The functions of the css_parser extension, run by the WebAssembly module: the port of src/src/lib.rs,
 * declared when the extension is not loaded, so the same code runs with the extension or with the module.
 */

declare(strict_types=1);

namespace TBela\CSS;

use TBela\CSS\Wasm\Api;
use TBela\CSS\Wasm\Path;
use TBela\CSS\Wasm\Runtime;
use TBela\CSS\Wasm\Undefined;

/** the version of the package: the version of the module */
if (!defined(__NAMESPACE__ . '\\VERSION')) {
    define(__NAMESPACE__ . '\\VERSION', Runtime::MODULE_VERSION);
}

if (!extension_loaded('css_parser') && !function_exists(__NAMESPACE__ . '\\transform')) {

/**
 * Parse css: the `@import` rules and the css modules are loaded by `load()` (the `load` option)
 *
 * @param string|array $css the css, or the options with the css (`input`) or the file to parse (`file`). the css or the
 * files of a list are merged into one stylesheet
 * @param array $options the options of the parser
 */
function parse(string|array $css, ?array $options = null): ParseResult
{
    return Runtime::get()->scope(function () use ($css, $options): ParseResult {
        [$input, $options] = Api::prepare(...Api::arguments($css, $options));
        $result = Api::parse($input, $options);
        Api::registerAppender($result->arena, $result->ast, $options);

        return $result;
    });
}

/**
 * Transform css: parse, then render. the `@import` rules and the css modules are loaded by `load()`
 *
 * @param string|array $css the css, or the options with the css (`input`) or the file to transform (`file`). the css or the
 * files of a list are merged into one stylesheet
 * @param array $options the options of the parser and of the renderer
 */
function transform(string|array $css, ?array $options = null): TransformResult
{
    return Runtime::get()->scope(fn (): TransformResult => Api::transform(...Api::arguments($css, $options)));
}

/**
 * Bundle css files: the files are merged into one stylesheet and the `@import` rules are resolved (`resolveImport` is
 * true by default), then the stylesheet is transformed, see `transform()`
 *
 * @param string|array $input a file, a list of files, or the options of `transform()` with the files (`file`) or the css
 * (`input`). a string is a file, never css
 * @param array $options the options of the parser and of the renderer
 */
function bundle(string|array $input, ?array $options = null): TransformResult
{
    $options = ($options ?? []) + (is_string($input) || array_is_list($input) ? ['file' => $input] : $input);
    $options['resolveImport'] ??= true;

    return transform($options);
}

/**
 * Alias of `parse()`
 *
 * @param string|array $css the css, or the options with the css (`input`) or the file to parse (`file`). the css or the
 * files of a list are merged into one stylesheet
 * @param array $options the options of the parser
 */
function parseSync(string|array $css, ?array $options = null): ParseResult
{
    return parse($css, $options);
}

/**
 * Alias of `transform()`
 *
 * @param string|array $css the css, or the options with the css (`input`) or the file to transform (`file`). the css or the
 * files of a list are merged into one stylesheet
 * @param array $options the options of the parser and of the renderer
 */
function transformSync(string|array $css, ?array $options = null): TransformResult
{
    return transform($css, $options);
}

/**
 * Render a node
 *
 * @param ?array $mapping the mapping of the css modules (`['mapping' => [...], 'importMapping' => [...]]`)
 */
function render(AstArena $arena, int|AstArenaNode $data, ?array $options = null, ?array $mapping = null): RenderResult
{
    $runtime = Runtime::get();
    $options['cwd'] ??= getcwd();

    return $runtime->result(RenderResult::class, Api::renderEntries($runtime->call('render', $arena, $data, Path::options($options), $mapping, false)));
}

/** Render a token */
function renderValue(AstArena $arena, int|AstArenaNode $token, ?array $options = null): string
{
    return Runtime::get()->call('renderValue', $arena, $token, $options ?? []);
}

/**
 * Parse a css value: `['arena' => ..., 'tokens' => [...], 'errors' => [...]]`, the arena, the ids of the tokens and the
 * parse errors. The tokens are allocated in the arena, or in a new arena when it is `null`
 *
 * @param ?array $options `['src' => ..., 'parseColor' => true]`
 */
function parseString(?AstArena $arena, string $src, ?array $options = ['parseColor' => true]): array
{
    return Runtime::get()->call('parseString', $arena, $src, $options);
}

/**
 * Parse declarations: `['arena' => AstArena, 'nodes' => [ids]]`. `parseDeclarations($arena, $declaration)` allocates the
 * nodes in the arena, `parseDeclarations($declaration)` in a new arena. The order of the 2.4 versions,
 * `parseDeclarations($declaration, $arena)`, is accepted
 *
 * @param AstArena|string $arena the arena of the nodes, or the declarations
 * @param AstArena|string|null $declaration the declarations, or the arena
 */
function parseDeclarations(AstArena|string $arena, AstArena|string|null $declaration = null): array
{
    // the arena first (the order of rust-css-parser 2.5), or the declarations first
    if (is_string($arena)) {
        [$arena, $declaration] = [$declaration ?? Undefined::value(), $arena];
    } elseif (!is_string($declaration)) {
        throw new \TypeError($declaration === null ? 'parseDeclarations(): the declarations are missing' : 'parseDeclarations(): the declarations must be a string');
    }

    return Runtime::get()->call('parseDeclarations', $arena, $declaration);
}

/** Minify a node in place: `['ast' => id, 'errors' => [...]]`, the id of the minified node and the errors */
function minify(AstArena $arena, int|AstArenaNode $ast, ?array $options = null, ?bool $recursive = false, ?array $errors = null, ?bool $nestingContent = false): array
{
    return Runtime::get()->call('minify', $arena, $ast, $options ?? [], (bool) $recursive, $errors ?? Undefined::value(), (bool) $nestingContent);
}

/** Convert a color: the id of the converted token, null when the color cannot be converted */
function convertColor(AstArena $arena, int|AstArenaNode $token, int $to): ?int
{
    return Runtime::get()->call('convertColor', $arena, $token, $to);
}

/** The distance between two colors in the okLab space, null when a token is not a color */
function okLabDistance(AstArena $arena, int|AstArenaNode $color1, int|AstArenaNode $color2): ?float
{
    return Runtime::get()->call('okLabDistance', $arena, $color1, $color2);
}

/** Whether two colors are close in the okLab space */
function isOkLabClose(AstArena $arena, int|AstArenaNode $color1, int|AstArenaNode $color2, ?float $threshold = null): bool
{
    return Runtime::get()->call('isOkLabClose', $arena, $color1, $color2, $threshold ?? Undefined::value());
}

/** The deltaE ITP distance between two colors (CSS Color HDR 1), null when a token is not a color */
function hdr1ColorDistance(AstArena $arena, int|AstArenaNode $color1, int|AstArenaNode $color2): ?float
{
    return Runtime::get()->call('hdr1ColorDistance', $arena, $color1, $color2);
}

/** Whether two colors are close with the deltaE ITP distance (CSS Color HDR 1), the threshold is 1 by default */
function isHDR1ColorClose(AstArena $arena, int|AstArenaNode $color1, int|AstArenaNode $color2, ?float $threshold = null): bool
{
    return Runtime::get()->call('isHDR1ColorClose', $arena, $color1, $color2, $threshold ?? Undefined::value());
}

/** Parse a css value definition syntax (webref) */
function parseSyntax(string $syntax): array
{
    return Runtime::get()->call('parseSyntax', $syntax);
}

/** The directory of a path */
function dirname(string $path): string
{
    return Path::fromModule(Runtime::get()->call('dirname', Path::toModule($path)));
}

/**
 * Resolve a path: `['absolute' => ..., 'relative' => ...]`
 *
 * @param string $url the url or the path to resolve
 * @param string $currentDirectory the directory of the url
 * @param ?string $cwd the directory the relative path is relative to
 */
function resolve(string $url, string $currentDirectory, ?string $cwd = null): array
{
    // windows: the paths are written /c/path for the module, and C:/path in the result
    $result = Runtime::get()->call('resolve', Path::toModule($url), Path::toModule($currentDirectory), $cwd === null ? Undefined::value() : Path::toModule($cwd));
    if (isset($result['absolute']) && is_string($result['absolute'])) {
        $result['absolute'] = Path::fromModule($result['absolute']);
    }

    return $result;
}

/**
 * Load a file or a url: the default loader of `parse()` and `transform()`
 *
 * @param string|array $url the url or the path, or `['absolute' => ..., 'relative' => ...]`
 * @param string $currentDirectory the directory of the url
 * @param bool|int $responseType a `ResponseType`: `ResponseType::JSON` decodes the json, the content otherwise
 */
function load(string|array $url, ?string $currentDirectory = '.', bool|int|null $responseType = false): string|array
{
    $cwd = getcwd();
    $currentDirectory ??= $cwd;
    $absolute = is_string($url) ? resolve($url, $currentDirectory)['absolute'] : (string) ($url['absolute'] ?? '');

    if (str_starts_with($absolute, 'http://') || str_starts_with($absolute, 'https://') || str_starts_with($absolute, '//')) {
        $location = str_starts_with($absolute, '//') ? "https:$absolute" : $absolute;
        $content = @file_get_contents($location);

        if ($content === false) {
            throw new CssException("could not load '$location'");
        }
    } else {
        // windows: resolve() keeps the drive (Path). The path as given is read when the resolved path is not a file
        $given = is_string($url) ? $url : (string) ($url['absolute'] ?? '');
        // a relative path is relative to the working directory
        $fromCwd = fn (string $path): string => $path === '' || preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path) ? $path : $cwd . DIRECTORY_SEPARATOR . $path;
        $drive = null;

        // windows: a path from the root without a drive (/Users/...), from a custom loader or the css, is on the drive of
        // the url, of the directory of the url or of the working directory, in this order
        foreach ([$given, $currentDirectory, $cwd] as $path) {
            if (preg_match('/^[a-zA-Z]:/', $path, $match)) {
                $drive = $match[0];
                break;
            }
        }

        $resolved = $drive !== null && str_starts_with($absolute, '/') ? $drive . $absolute : $absolute;
        $resolved = $fromCwd($resolved);
        $path = is_file($resolved) ? $resolved : $fromCwd($given);
        $content = is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            throw new CssException("File not found: '$absolute'");
        }
    }

    if ($responseType === ResponseType::JSON) {
        try {
            return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new CssException("{$e->getMessage()}: '$absolute'");
        }
    }

    return $content;
}

}
