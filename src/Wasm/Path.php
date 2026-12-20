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
     * a path of the module for a loader. The module writes the paths relative to the working directory: a file of another
     * drive is ../../c/path, it is read C:/path. A path of the drive of the working directory is kept
     */
    public static function fromModuleCwd(string $path, ?string $cwd, bool $windows = PHP_OS_FAMILY === 'Windows'): string
    {
        // an absolute path, a url (https:, data:, ...)
        if (!$windows || $cwd === null || $path === '' || $path[0] === '/' || preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]+:#', $path)) {
            return self::fromModule($path, $windows);
        }

        $resolved = self::join($cwd, $path);

        return self::drive($resolved) === self::drive($cwd) ? $path : self::fromModule($resolved, $windows);
    }

    /** the drive of a path of the module (c for /c/path), null when none */
    private static function drive(string $path): ?string
    {
        return preg_match('#^/([a-zA-Z])(?:/|$)#', $path, $match) ? strtolower($match[1]) : null;
    }

    /** a relative path in a directory: the . and .. segments are resolved */
    private static function join(string $directory, string $path): string
    {
        $segments = [];

        foreach (explode('/', str_replace('\\', '/', "$directory/$path")) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }

        return '/' . implode('/', $segments);
    }

    /**
     * a loader called by the module: its url (a path, or ['absolute' => ..., 'relative' => ...]) and its directory. A path
     * is read C:/path when it is a file or a directory: /x/a.css can be a directory of the root, not the drive X:
     */
    private static function loader(callable $load, ?string $cwd): Closure
    {
        $read = static function (string $path) use ($cwd): string {
            $converted = self::fromModuleCwd($path, $cwd);

            return $converted === $path || file_exists($converted) ? $converted : $path;
        };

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
