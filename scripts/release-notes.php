<?php

/**
 * The description of the GitHub release of a version: its section of CHANGELOG.md, heading included.
 *
 *   php scripts/release-notes.php [version]
 *   php scripts/release-notes.php --version   the version of the package
 *
 * The version is the one of the package by default (Runtime::MODULE_VERSION). It fails when the changelog has no section,
 * or an empty section, for the version.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$version = $argv[1] ?? '--version';

if ($version === '--version') {
    // read, not loaded: the package is not installed, and FFI can be disabled
    if (!preg_match("/const MODULE_VERSION = '([^']+)'/", file_get_contents("$root/src/Wasm/Runtime.php"), $match)) {
        fwrite(STDERR, "MODULE_VERSION is not in src/Wasm/Runtime.php\n");
        exit(1);
    }

    $version = $match[1];

    if (isset($argv[1])) {
        echo $version, "\n";
        exit;
    }
}

$version = ltrim($version, 'v');
$section = [];
$found = false;

foreach (preg_split('/\r?\n/', file_get_contents("$root/CHANGELOG.md")) as $line) {
    // the heading of a version: `# v2.6.0`
    if (preg_match('/^##? v?(\d+\.\d+\.\d+\S*)\s*$/', $line, $match)) {
        if ($found) {
            break;
        }

        $found = $match[1] === $version;
    }

    if ($found) {
        $section[] = $line;
    }
}

if (trim(implode('', array_slice($section, 1))) === '') {
    fwrite(STDERR, "CHANGELOG.md has no changes for the version $version: add a section \"# v$version\"\n");
    exit(1);
}

echo trim(implode("\n", $section)), "\n";
