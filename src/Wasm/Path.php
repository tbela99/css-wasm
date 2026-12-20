<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use Closure;

/**
 * windows: the module resolves the paths as posix paths, a drive (C:) is lost. The paths of the options given to the
 * module are written /c/path, and the paths that the module gives to the loaders are read C:/path. resolve() and dirname()
 * keep the paths of the module, as the extension: the drive is removed
 *
 * @internal
 */
final class Path
{
    /** C:\path, C:/path: /c/path. The other paths, and every path on another system, are kept */
    public static function toModule(string $path, bool $windows = PHP_OS_FAMILY === 'Windows'): string
    {
        if (!$windows || !preg_match('#^([a-zA-Z]):(?:[/\\\\]|$)(.*)$#s', $path, $match)) {
            return $path;
        }

        return '/' . strtolower($match[1]) . '/' . str_replace('\\', '/', $match[2]);
    }

    /** /c/path: C:/path. The other paths, and every path on another system, are kept */
    public static function fromModule(string $path, bool $windows = PHP_OS_FAMILY === 'Windows'): string
    {
        if (!$windows || !preg_match('#^/([a-zA-Z])(?:/(.*))?$#s', $path, $match)) {
            return $path;
        }

        return strtoupper($match[1]) . ':/' . ($match[2] ?? '');
    }

    /**
     * the options of a call of the module: the paths (cwd, src, output, the src of the inputs) are given to the module, the
     * loaders read the paths of the module
     */
    public static function options(array $options): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return $options;
        }

        foreach (['cwd', 'src', 'output'] as $key) {
            if (isset($options[$key]) && is_string($options[$key])) {
                $options[$key] = self::toModule($options[$key]);
            }
        }

        if (isset($options['inputs']) && is_array($options['inputs'])) {
            foreach ($options['inputs'] as $i => $input) {
                if (isset($input['src']) && is_string($input['src'])) {
                    $options['inputs'][$i]['src'] = self::toModule($input['src']);
                }
            }
        }

        foreach (['load', 'loadSourceMap'] as $key) {
            if (isset($options[$key]) && is_object($options[$key]) && is_callable($options[$key])) {
                $options[$key] = self::loader($options[$key], $options['cwd'] ?? null);
            }
        }

        return $options;
    }

    /**
     * the sources of a source map: of the module, they are read C:/path when they are files. Given to the module
     * ($toModule: an input source map), they are written /c/path
     */
    public static function sourceMap(array $map, bool $windows = PHP_OS_FAMILY === 'Windows', bool $toModule = false): array
    {
        if ($windows && isset($map['sources']) && is_array($map['sources'])) {
            foreach ($map['sources'] as $i => $source) {
                if (is_string($source)) {
                    $map['sources'][$i] = $toModule ? self::toModule($source, $windows) : self::existing($source, self::fromModule($source, $windows));
                }
            }
        }

        return $map;
    }

    /** the json of a source map, see sourceMap(): the json is kept, only the paths of the sources are replaced */
    public static function sourceMapJson(string $json, bool $windows = PHP_OS_FAMILY === 'Windows', bool $toModule = false): string
    {
        $map = $windows ? json_decode($json, true) : null;

        if (!is_array($map) || !isset($map['sources']) || !is_array($map['sources'])) {
            return $json;
        }

        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        foreach (self::sourceMap($map, $windows, $toModule)['sources'] as $i => $source) {
            if ($source !== $map['sources'][$i]) {
                // the source as the json writes it: with or without escaped slashes
                foreach ([$flags, JSON_UNESCAPED_UNICODE, 0] as $encoding) {
                    $json = str_replace(json_encode($map['sources'][$i], $encoding), json_encode($source, $flags), $json);
                }
            }
        }

        return $json;
    }

    /**
     * the inline source maps of css (sourceMappingURL=data:application/json;...;base64,...), see sourceMap(): of the
     * rendered css, or of the css given to the module ($toModule)
     */
    public static function inlineSourceMap(string $code, bool $windows = PHP_OS_FAMILY === 'Windows', bool $toModule = false): string
    {
        if (!$windows || !str_contains($code, 'sourceMappingURL=data:application/json')) {
            return $code;
        }

        return preg_replace_callback('#(sourceMappingURL=data:application/json[^,]*;base64,)([A-Za-z0-9+/=]+)#', function (array $match) use ($windows, $toModule): string {
            $json = base64_decode($match[2], true);

            return $json === false ? $match[0] : $match[1] . base64_encode(self::sourceMapJson($json, $windows, $toModule));
        }, $code) ?? $code;
    }

    /**
     * the absolute path of a url in a directory (resolve() of the module): windows, the drive is kept, C:/path when it is
     * a file or a directory
     */
    public static function resolve(string $url, string $directory): string
    {
        $absolute = Runtime::get()->call('resolve', self::toModule($url), self::toModule($directory))['absolute'];

        return self::existing($absolute, self::fromModule($absolute));
    }

    /** a converted path when it is a file or a directory, the path of the module otherwise */
    private static function existing(string $path, string $converted): string
    {
        return $converted === $path || file_exists($converted) ? $converted : $path;
    }

    /**
     * a path of the module for a loader. The module writes the paths relative to the working directory: a file of another
     * drive is ../../c/path, it is read C:/path. A path of the drive of the working directory is kept
     */
    public static function fromModuleCwd(string $path, ?string $cwd, bool $windows = PHP_OS_FAMILY === 'Windows'): string
    {
        // an absolute path, a url (https:, data:, ...)
        if (!$windows || $cwd === null || $path === '' || $path[0] === '/' || preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]+:#', $path)) {
            return self::fromModule($path, $windows);
        }

        // the path of the module, normalized by the module (resolve())
        $resolved = Runtime::get()->call('resolve', $path, $cwd)['absolute'];

        return self::drive($resolved) === self::drive($cwd) ? $path : self::fromModule($resolved, $windows);
    }

    /** the drive of a path of the module (c for /c/path), null when none */
    private static function drive(string $path): ?string
    {
        return preg_match('#^/([a-zA-Z])(?:/|$)#', $path, $match) ? strtolower($match[1]) : null;
    }

    /**
     * a loader called by the module: its url (a path, or ['absolute' => ..., 'relative' => ...]) and its directory. A path
     * is read C:/path when it is a file or a directory: /x/a.css can be a directory of the root, not the drive X:
     */
    private static function loader(callable $load, ?string $cwd): Closure
    {
        $read = static fn (string $path): string => self::existing($path, self::fromModuleCwd($path, $cwd));

        return static function (mixed $url, mixed ...$args) use ($load, $read): mixed {
            if (is_string($url)) {
                $url = $read($url);
            } elseif (is_array($url) && isset($url['absolute']) && is_string($url['absolute'])) {
                $url['absolute'] = $read($url['absolute']);
            }

            if (isset($args[0]) && is_string($args[0])) {
                $args[0] = $read($args[0]);
            }

            return $load($url, ...$args);
        };
    }
}
