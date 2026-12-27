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
        $this->assertStringContainsString('url(https://cdn.example.com/img/hero.jpg)', $output);
        $this->assertStringContainsString(".card .title {\n font-weight: 700\n}", $output);
        $this->assertStringContainsString(".a{color:red;margin:1px 2px}\nline 3, column ", $output);
        $this->assertStringContainsString('<button class="button-primary_', $output);
        $this->assertStringContainsString('--brand: oklch(.440272 .160296 303.372988)', $output);
        $this->assertStringContainsString(':root{--brand:#639;--accent:#ff4500;--space:16px}', $output);
    }
}
