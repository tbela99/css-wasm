<?php
/**
 * The extension and the WebAssembly package: the mean time of transform() (minification) of the stylesheets of the
 * benchmark of the javascript packages (benchmark/fixtures of the repository tbela99/css, without foundation.css and fotorama.css), whether the
 * outputs are the same, and the time to load the module, compiled or from the cache. Prints markdown tables.
 *
 * The extension and the package declare the same functions: each one runs in its own process.
 *
 *     php examples/benchmark.php /path/to/css_parser.so [time per file in ms] [--fixtures=directory]
 *
 * The fixtures: --fixtures, or ../css/benchmark/fixtures (the repository tbela99/css next to this one).
 */

declare(strict_types=1);

$fixtures = getopt('', ['fixtures:'])['fixtures'] ?? dirname(__DIR__, 2) . '/css/benchmark/fixtures';

// ---- a process: --run=extension|wasm, the times and the hashes of the outputs as json

$run = getopt('', ['run:', 'budget:'])['run'] ?? null;

if ($run !== null) {
    $budget = (float) (getopt('', ['budget:'])['budget'] ?? 1000);

    if ($run === 'wasm') {
        $start = hrtime(true);
        require dirname(__DIR__) . '/autoload.php';
        // the module is loaded by the first call
        TBela\CSS\transform('');
        $load = (hrtime(true) - $start) / 1e6;
    }

    /** the mean time of a function, in ms: run for $budget ms, at least 5 times, after a warm up run */
    $measure = function (callable $fn) use ($budget): float {
        $fn();
        $runs = 0;
        $start = hrtime(true);

        do {
            $fn();
            $runs++;
            $elapsed = (hrtime(true) - $start) / 1e6;
        } while ($elapsed < $budget || $runs < 5);

        return $elapsed / $runs;
    };

    $results = [];

    foreach (json_decode(stream_get_contents(STDIN), true) as $file) {
        $css = file_get_contents($file);
        $results[basename($file)] = ['hash' => md5(TBela\CSS\transform($css)->code), 'time' => $measure(fn () => TBela\CSS\transform($css))];
        fwrite(STDERR, "$run: " . basename($file) . "\n");
    }

    echo json_encode(['files' => $results, 'load' => $load ?? null]);
    exit(0);
}

// ---- the driver

[$extension, $budget] = array_values(array_filter(array_slice($argv, 1), fn (string $arg) => !str_starts_with($arg, '--'))) + [null, 1000];

if ($extension === null || !is_file($extension) || !is_dir($fixtures)) {
    fwrite(STDERR, "usage: php {$argv[0]} /path/to/css_parser.so [time per file in ms] [--fixtures=directory]\n");
    exit(1);
}

// the files of the benchmark of the javascript packages (https://tbela99.github.io/css-parser/benchmark/), N-API and
// WebAssembly: the fixtures, without foundation.css and fotorama.css (they crash esbuild and lightningcss)
$files = array_values(array_filter(
    glob("$fixtures/*.css"),
    fn (string $file) => !in_array(basename($file), ['foundation.css', 'fotorama.css'], true)
));
usort($files, fn (string $a, string $b) => filesize($b) <=> filesize($a));

$process = function (string $options, string $run, array $files) use ($budget): array {
    $command = escapeshellarg(PHP_BINARY) . " -n $options " . escapeshellarg(__FILE__) . " --run=$run --budget=" . (float) $budget;
    $handle = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    fwrite($pipes[0], json_encode($files));
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);

    if (proc_close($handle) !== 0) {
        fwrite(STDERR, "the $run process failed\n");
        exit(1);
    }

    return json_decode($output, true);
};

$native = $process('-d extension=' . escapeshellarg($extension), 'extension', $files);
$wasm = $process('-d ffi.enable=1', 'wasm', $files);

$totals = ['size' => 0, 'extension' => 0.0, 'wasm' => 0.0];

echo "| File | Size (bytes) | Extension | WebAssembly | Ratio | Same output |\n";
echo "|------|-------------:|----------:|------------:|------:|:-----------:|\n";

foreach ($files as $file) {
    $name = basename($file);
    [$a, $b] = [$native['files'][$name], $wasm['files'][$name]];
    $totals['size'] += filesize($file);
    $totals['extension'] += $a['time'];
    $totals['wasm'] += $b['time'];
    printf("| %s | %s | %.2f ms | %.2f ms | ×%.2f | %s |\n", $name, number_format(filesize($file)), $a['time'], $b['time'], $b['time'] / $a['time'], $a['hash'] === $b['hash'] ? 'yes' : 'no');
}

printf("| **Total** | **%s** | **%.2f ms** | **%.2f ms** | **×%.2f** | |\n\n", number_format($totals['size']), $totals['extension'], $totals['wasm'], $totals['wasm'] / $totals['extension']);

// the load of the module: compiled (no cache), then from the cache of the compiled module
$load = function (string $cache) use ($files, $process): float {
    putenv("CSS_WASM_CACHE=$cache");

    return $process('-d ffi.enable=1', 'wasm', [])['load'];
};
$compiled = min($load('off'), $load('off'), $load('off'));
$load('');
$cached = min($load(''), $load(''), $load(''));
putenv('CSS_WASM_CACHE');

// the time of the first call of a process: the package, the module and the call
echo "| First call (load of the module) | Time |\n";
echo "|--------------------|-----:|\n";
printf("| the module is compiled (CSS_WASM_CACHE=off) | %.0f ms |\n", $compiled);
printf("| the compiled module is cached (the default) | %.1f ms |\n\n", $cached);

printf("PHP %s, %s %s\n", PHP_VERSION, PHP_OS_FAMILY, php_uname('m'));
