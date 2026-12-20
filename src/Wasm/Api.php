<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use TBela\CSS\AstArena;
use TBela\CSS\CssException;
use TBela\CSS\ParseResult;
use TBela\CSS\ResponseType;
use TBela\CSS\SourceMap;
use TBela\CSS\TransformResult;

/**
 * the arguments and the results of the functions (api.php): the port of src/src/lib.rs
 *
 * @internal
 */
final class Api
{
    /**
     * the arguments (input, options) or (['input' => ..., 'file' => ..., ...options])
     *
     * @return array{mixed, mixed, array} the css or a list of css, the file or a list of files, the options
     */
    public static function arguments(string|array $css, ?array $options): array
    {
        if (is_string($css)) {
            return [$css, null, $options ?? []];
        }

        if ($css !== [] && array_is_list($css)) {
            throw new \TypeError('the options must be an array');
        }

        $input = $css['input'] ?? null;
        $file = $css['file'] ?? null;
        unset($css['input'], $css['file']);

        return [$input, $file, $css];
    }

    /**
     * the css and the options of the module: the files are loaded, the inputs of a list are merged into the stylesheet of
     * the first one
     *
     * @return array{mixed, array}
     */
    public static function prepare(mixed $input, mixed $file, array $options): array
    {
        // set by the package
        unset($options['inputs'], $options['appendTo'], $options['loadSourceMap']);
        $options['cwd'] ??= getcwd();

        if ($file !== null) {
            $files = is_array($file) && array_is_list($file) ? $file : [$file];
            $input = array_map(fn (mixed $file): mixed => self::load($file, '', false, $options['load'] ?? null), $files);

            if ($files !== []) {
                $options['src'] ??= $files[0];
            }
        } else {
            $input = is_array($input) ? array_values($input) : [$input ?? ''];
            $files = array_fill(0, count($input), $options['src'] ?? '');
        }

        // windows: the sources of the inline source maps of the css are given to the module (/c/path)
        $input = array_map(fn (mixed $css): mixed => is_string($css) ? Path::inlineSourceMap($css, toModule: true) : $css, $input);

        if (count($input) > 1) {
            $options['inputs'] = array_map(fn (mixed $css, mixed $src): array => ['stream' => $css, 'src' => $src], array_slice($input, 1), array_slice($files, 1));
        }

        // a callable visitor visits every node: it is named "All"
        if (isset($options['visitor'])) {
            $runtime = Runtime::get();
            $visitors = is_array($options['visitor']) && array_is_list($options['visitor']) ? $options['visitor'] : [$options['visitor']];

            foreach ($visitors as $visitor) {
                if (is_object($visitor) && is_callable($visitor)) {
                    $runtime->name($visitor, 'All');
                }
            }
        }

        return [$input[0] ?? '', $options];
    }

    /** load a file with the load option, or with the default loader */
    private static function load(mixed $file, string $directory, mixed $type, mixed $load): mixed
    {
        return is_object($load) && is_callable($load) ? $load($file, $directory, $type) : \TBela\CSS\load($file, $directory === '' ? null : $directory, $type);
    }

    /** parse css: the result of the module */
    public static function parse(mixed $input, array $options): ParseResult
    {
        $options['load'] ??= Runtime::get()->loader();

        return Runtime::get()->result(ParseResult::class, Runtime::get()->run('parse', $input, $options));
    }

    /** parse, then render */
    public static function transform(mixed $input, mixed $file, array $options): TransformResult
    {
        $runtime = Runtime::get();
        [$input, $options] = self::prepare($input, $file, $options);

        // the fast mode sets the default value of minify
        if (empty($options['fastMode'])) {
            $options['minify'] ??= true;
        }

        $stored = $options;
        $options = self::withSourceMap($options);
        $options['load'] ??= $runtime->loader();
        $result = $runtime->run('transform', $input, $options);
        $parse = $result['parse'];
        $render = $result['render'];
        // the errors of the parser, then the errors of the renderer
        $entries = self::renderEntries($render, array_merge($parse['errors'] ?? [], $render['errors'] ?? []));
        // the statistics of the transformation
        $entries['stats'] = $result['stats'];
        $entries['ast'] = $parse['ast'] ?? null;
        $entries['arena'] = $parse['arena'] ?? null;

        foreach (['mapping', 'cssModuleVariables', 'importMapping', 'revMapping'] as $key) {
            if (array_key_exists($key, $parse)) {
                $entries[$key] = $parse[$key];
            }
        }

        self::registerAppender($parse['arena'], $parse['ast'], $stored);

        return $runtime->result(TransformResult::class, $entries);
    }

    /**
     * the input source map of transform():
     *
     * - 'inputSourceMap' => 'style.css.map': the file is loaded, its path is relative to the working directory
     * - sourceMappingURL=style.css.map in the css: the file is loaded by a callback (loadSourceMap)
     */
    private static function withSourceMap(array $options): array
    {
        if (empty($options['sourcemap'])) {
            return $options;
        }

        $map = $options['inputSourceMap'] ?? null;
        $load = $options['load'] ?? null;

        if ($map === null) {
            $options['loadSourceMap'] = fn (string $url): ?string => self::loadSourceMap($url, $load);
        } elseif (is_string($map) && str_starts_with(ltrim($map), '{')) {
            // the json of a source map: windows, its sources are given to the module (/c/path)
            $options['inputSourceMap'] = Path::sourceMapJson($map, toModule: true);
        } elseif (is_string($map) && str_ends_with($map, '.map') && !str_starts_with($map, 'data:')) {
            // windows: the drive of the file is kept
            $options['inputSourceMap'] = self::loadSourceMap(Path::resolve($map, $options['cwd']), $load);
        }

        return $options;
    }

    /** the json of a source map file, null when it cannot be loaded: the error is logged, the css is rendered without it */
    private static function loadSourceMap(string $url, mixed $load): ?string
    {
        try {
            $map = self::load($url, '.', ResponseType::JSON, $load);

            // a custom loader may return the text of the file. windows: the sources are given to the module (/c/path)
            return $map === null ? null : Path::sourceMapJson(is_string($map) ? $map : json_encode($map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), toModule: true);
        } catch (\Throwable $error) {
            error_log("css-wasm: the input source map is ignored: {$error->getMessage()}");

            return null;
        }
    }

    /** the arena of a stylesheet appends css to it (AstArena::appendText()): it keeps the options of its parse */
    public static function registerAppender(AstArena $arena, int $ast, array $options): void
    {
        unset($options['inputs'], $options['inputSourceMap'], $options['arena']);
        (function () use ($ast, $options): void {
            $this->appender = [$ast, $options];
        })->call($arena);
    }

    /**
     * parse css, or a file, with the options of the stylesheet of an arena, and append its nodes to the stylesheet
     *
     * @param array{int, array}|null $appender the stylesheet and its options
     * @param array{input?: string, file?: string, src?: string} $source
     */
    public static function append(AstArena $arena, ?array $appender, string $method, array $source): ParseResult
    {
        [$ast, $options] = $appender ?? throw new CssException("$method(): the arena was not created by the parser");
        $runtime = Runtime::get();

        return $runtime->scope(function () use ($runtime, $arena, $ast, $options, $source): ParseResult {
            // the deprecated options are resolved: their warnings are not reported again
            ['features' => $features, 'removed' => $removed] = $runtime->call('resolveFeatures', $options);
            $options = array_diff_key($options, array_flip($removed));
            $options['features'] = $features;
            $options['src'] = $source['src'] ?? $options['src'] ?? null;
            [$input, $options] = self::prepare($source['input'] ?? null, $source['file'] ?? null, $options);

            return self::parse($input, ['arena' => $arena, 'appendTo' => $ast] + $options);
        });
    }

    /**
     * the entries of a render result: code, errors, stats, map
     */
    public static function renderEntries(array $render, ?array $errors = null): array
    {
        return [
            // windows: the paths of the sources are read C:/path
            'code' => Path::inlineSourceMap($render['write'] ?? ''),
            'errors' => $errors ?? $render['errors'] ?? null,
            'stats' => $render['stats'] ?? null,
            'map' => isset($render['map']) ? new SourceMap(is_array($render['map']) ? Path::sourceMap($render['map']) : $render['map']) : null,
        ];
    }
}
