<?php
/**
 * The package without Composer: require 'css-wasm/autoload.php'. With Composer, vendor/autoload.php loads it.
 */

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'TBela\\CSS\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';

        if (is_file($file)) {
            require $file;
        }
    }
});

require_once __DIR__ . '/src/enums.php';
require_once __DIR__ . '/src/api.php';
