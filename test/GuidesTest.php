<?php
// The php examples of the guides of the extension (files/*.md and files/api/*.md of tbela99/css: CSS_GUIDES, or
// ../css/files next to this repository), run by the package: each ```php block in its own process, in the directory of
// its guide. A block that starts with `<?php // skip` is not run (it needs the network, a file, ...). The output of a
// block is printed when it fails only

declare(strict_types=1);

namespace TBela\CSS\Tests;

final class GuidesTest extends TestCase
{
    public function testTheExamplesOfTheGuides(): void
    {
        $directory = getenv('CSS_GUIDES') ?: \dirname(__DIR__, 2) . '/css/files';

        if (!is_dir($directory)) {
            self::markTestSkipped("the guides of tbela99/css are not in $directory: CSS_GUIDES=/path/to/css/files");
        }

        $work = sys_get_temp_dir() . '/css-wasm-guides-' . bin2hex(random_bytes(6));
        mkdir($work);
        $script = "$work/example.php";
        // without php.ini (run.php): an installed extension would replace the package
        $command = escapeshellarg(PHP_BINARY) . ' ' . getenv('CSS_WASM_TESTS_PHP') . ' -d auto_prepend_file='
            . escapeshellarg(\dirname(__DIR__) . '/autoload.php') . ' ' . escapeshellarg($script);
        $failures = [];
        $count = 0;

        try {
            foreach ([...glob("$directory/*.md"), ...glob("$directory/api/*.md")] as $file) {
                $markdown = file_get_contents($file);

                if (!preg_match_all('/^```php\n(.*?)^```/ms', $markdown, $blocks, PREG_OFFSET_CAPTURE)) {
                    continue;
                }

                foreach ($blocks[1] as [$code, $offset]) {
                    $code = ltrim($code);

                    if (!str_starts_with($code, '<?php')) {
                        $code = "<?php\n$code";
                    }

                    if (preg_match('#^<\?php\s*//\s*skip#', $code)) {
                        continue;
                    }

                    file_put_contents($script, $code);
                    [$status, $output] = self::execute($command, \dirname(realpath($file)));
                    $count++;

                    if ($status !== 0 || preg_match('/(Fatal error|Uncaught|Warning|Deprecated|Notice):/', $output)) {
                        $line = substr_count($markdown, "\n", 0, $offset);
                        $failures[] = basename($file) . ":$line\n" . rtrim($output);
                    }
                }
            }
        } finally {
            @unlink($script);
            @rmdir($work);
        }

        $this->assertTrue($count > 0, "no example in $directory");

        if ($failures !== []) {
            self::fail(count($failures) . " example(s) failed:\n\n" . implode("\n\n", $failures));
        }
    }

    /** @return array{int, string} the exit status and the output (stdout and stderr) of a command run in a directory */
    private static function execute(string $command, string $directory): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $directory);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string) $output];
    }
}
