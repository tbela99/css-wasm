<?php
// The examples of the package (examples/), run in their own process, by the php of the tests

declare(strict_types=1);

namespace TBela\CSS\Tests;

final class ExamplesTest extends TestCase
{
    public function testExample(): void
    {
        // without php.ini (run.php): an installed extension would replace the package
        $command = escapeshellarg(PHP_BINARY) . ' ' . getenv('CSS_WASM_TESTS_PHP') . ' '
            . escapeshellarg(\dirname(__DIR__) . '/examples/example.php') . ' 2>&1';
        exec($command, $output, $status);
        $output = implode("\n", $output);

        $this->assertSame(0, $status, $output);
        $this->assertStringStartsWith('the WebAssembly module', $output);
        $this->assertStringContainsString('red in oklch: oklch(.627955 .257683 29.23388)', $output);
        $this->assertStringContainsString('distance between red and orangered in the okLab space: 0.0503', $output);
    }
}
