<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use Closure;

/**
 * windows: the module resolves the paths as posix paths, a drive (C:) is lost. The paths given to the module are written
 * /c/path, and the paths of the module are read C:/path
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
                $options[$key] = self::loader($options[$key]);
            }
        }

        return $options;
    }

    /** a loader called by the module: its url (a path, or ['absolute' => ..., 'relative' => ...]) and its directory */
    private static function loader(callable $load): Closure
    {
        return static function (mixed $url, mixed ...$args) use ($load): mixed {
            if (is_string($url)) {
                $url = self::fromModule($url);
            } elseif (is_array($url) && isset($url['absolute']) && is_string($url['absolute'])) {
                $url['absolute'] = self::fromModule($url['absolute']);
            }

            if (isset($args[0]) && is_string($args[0])) {
                $args[0] = self::fromModule($args[0]);
            }

            return $load($url, ...$args);
        };
    }
}
