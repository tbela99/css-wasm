<?php
// windows: the paths given to the module are written /c/path, the paths of the module are read C:/path (TBela\CSS\Wasm\Path)

declare(strict_types=1);

namespace TBela\CSS\Tests;

use TBela\CSS\Wasm\Path;

final class PathTest extends TestCase
{
    public function testAWindowsPathIsGivenToTheModuleWithoutItsDrive(): void
    {
        $this->assertSame('/c/Users/a/b.css', Path::toModule('C:\\Users\\a\\b.css', true));
        $this->assertSame('/d/a/b.css', Path::toModule('d:/a/b.css', true));
        $this->assertSame('/c/', Path::toModule('C:\\', true));
        $this->assertSame('/c/', Path::toModule('C:', true));
        // the other paths are kept
        foreach (['/a/b.css', 'a/b.css', '../a.css', 'https://example.com/a.css', 'data:text/css,a', ''] as $path) {
            $this->assertSame($path, Path::toModule($path, true));
        }

        // every path on another system
        $this->assertSame('C:\\a.css', Path::toModule('C:\\a.css', false));
    }

    public function testAPathOfTheModuleIsReadWithItsDrive(): void
    {
        $this->assertSame('C:/Users/a/b.css', Path::fromModule('/c/Users/a/b.css', true));
        $this->assertSame('D:/', Path::fromModule('/d', true));
        $this->assertSame('D:/', Path::fromModule('/d/', true));
        // the other paths are kept: a directory of the root with a longer name is not a drive
        foreach (['/Users/a.css', 'a/b.css', '.', 'https://example.com/a.css', ''] as $path) {
            $this->assertSame($path, Path::fromModule($path, true));
        }

        $this->assertSame('/c/a.css', Path::fromModule('/c/a.css', false));
    }

    public function testAPathRelativeToTheWorkingDirectoryOfAnotherDriveIsReadWithItsDrive(): void
    {
        $cwd = '/d/a/css-wasm';
        // the module writes a file of another drive relative to the working directory
        $this->assertSame('C:/Users/runner/Temp/a.css', Path::fromModuleCwd('../../../c/Users/runner/Temp/a.css', $cwd, true));
        // a path of the drive of the working directory, an absolute path, a url
        $this->assertSame('test/a.css', Path::fromModuleCwd('test/a.css', $cwd, true));
        $this->assertSame('../b/a.css', Path::fromModuleCwd('../b/a.css', $cwd, true));
        $this->assertSame('C:/a.css', Path::fromModuleCwd('/c/a.css', $cwd, true));
        $this->assertSame('https://example.com/a.css', Path::fromModuleCwd('https://example.com/a.css', $cwd, true));
        $this->assertSame('.', Path::fromModuleCwd('.', $cwd, true));
        // every path on another system
        $this->assertSame('../../../c/a.css', Path::fromModuleCwd('../../../c/a.css', $cwd, false));
    }

    public function testTheRoundTrip(): void
    {
        foreach (['C:/Users/runner/AppData/Local/Temp/css/a.css', 'D:/a/css-wasm/test/specs/files/a.css.map'] as $path) {
            $this->assertSame($path, Path::fromModule(Path::toModule($path, true), true));
        }
    }
}
