<?php

namespace JDZ\CssMaker\Tests;

use JDZ\CssMaker\CssMaker;
use JDZ\CssMaker\Exception\LessMakerException;
use JDZ\CssMaker\Tests\Helper;
use JDZ\CssMaker\Tests\InitializedMakerCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessFailedException;

/**
 * Every throw CssMaker reaches, on the temp dir InitializedMakerCase builds ({dir}: tmp/, build/css/, build/fonts/).
 * The node tools are stubbed (Helper::stubTools): no row needs them installed.
 */
#[CoversClass(CssMaker::class)]
class CssMakerErrorsTest extends InitializedMakerCase
{
    public static function lessMakerExceptionProvider(): array
    {
        return [
            // the id used to be read before the check: a PHP warning came first
            'font without an id' => [
                static fn(string $dir) => (new CssMaker())->addFont((object) ['family' => 'F', 'files' => []]),
                'Font object is missing required property: id',
            ],
            'font without a family' => [
                static fn(string $dir) => (new CssMaker())->addFont((object) ['id' => 'f', 'files' => []]),
                'Font object is missing required property: family',
            ],
            'font without files' => [
                static fn(string $dir) => (new CssMaker())->addFont((object) ['id' => 'f', 'family' => 'F']),
                'Font object is missing required property: files',
            ],
            // 1.0.4 (D32): a font file that cannot be copied stops the build (it was logged and skipped)
            'font file missing' => [
                static fn(string $dir) => (new CssMaker())->setBuildPaths($dir)->addFont((object) ['id' => 'f', 'family' => 'F', 'files' => ['woff' => $dir . '/missing.woff']]),
                'Font file not found: {dir}/missing.woff',
            ],
            'font file not copied' => [
                static function (string $dir): void {
                    $maker = (new CssMaker())->setBuildPaths($dir);
                    file_put_contents($dir . '/f.woff', 'woff bytes');
                    // the target is a folder: copy() fails
                    mkdir($dir . '/build/fonts/f.woff');
                    @$maker->addFont((object) ['id' => 'f', 'family' => 'F', 'files' => ['woff' => $dir . '/f.woff']]);
                },
                'Font file not copied: {dir}/f.woff to {dir}/build/fonts/f.woff',
            ],
            // 1.1.0: the font files were copied into the current directory
            'addFont() before setBuildPaths()' => [
                static function (string $dir): void {
                    file_put_contents($dir . '/f.woff', 'woff bytes');
                    $cwd = getcwd();
                    chdir($dir);
                    try {
                        (new CssMaker())->addFont((object) ['id' => 'f', 'family' => 'F', 'files' => ['woff' => $dir . '/f.woff']]);
                    } finally {
                        chdir($cwd);
                    }
                },
                'Call setBuildPaths() before addFont(): the target fonts folder is not set',
            ],
            'process() before setBuildPaths()' => [
                static fn(string $dir) => (new CssMaker())->process(),
                'Base, tmp, target CSS or target font paths are not set',
            ],
            'missing base dir' => [
                static fn(string $dir) => (new CssMaker())->setBuildPaths($dir . '/missing'),
                'Base directory does not exist: {dir}/missing/',
            ],
            'missing tmp dir' => [
                static function (string $dir): void {
                    rmdir($dir . DIRECTORY_SEPARATOR . 'tmp');
                    (new CssMaker())->setBuildPaths($dir);
                },
                'Temporary path does not exist: {dir}/tmp/',
            ],
            'missing target css dir' => [
                static fn(string $dir) => (new CssMaker())->setBuildPaths($dir, 'dist'),
                'Target path does not exist: {dir}/dist/css/',
            ],
            'missing target fonts dir' => [
                static function (string $dir): void {
                    mkdir($dir . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'css', 0777, true);
                    (new CssMaker())->setBuildPaths($dir, 'dist');
                },
                'Fonts path does not exist: {dir}/dist/fonts/',
            ],
            // 1.1.0: the write itself throws (it was logged, and a file left by the previous build passed)
            'LESS file not written' => [
                static fn(string $dir) => (new CssMaker())->setBuildPaths($dir)->process('missing/theme'),
                'File not written: {dir}/build/css/missing/theme.less',
            ],
            'a stale LESS path that cannot be written' => [
                static function (string $dir): void {
                    // default.less is a folder: file_exists() is true, so the old check let lessc compile it
                    mkdir($dir . '/build/css/default.less');
                    (new CssMaker(null, Helper::stubTools($dir)))->setBuildPaths($dir)->process();
                },
                'File not written: {dir}/build/css/default.less',
            ],
            'a YAML variables file that does not parse' => [
                static function (string $dir): void {
                    file_put_contents($dir . '/vars.yml', "a: b: c:\n  - x\n    y: z\n");
                    (new CssMaker())->setBuildPaths($dir)->addLessFiles(['variables' => [$dir . '/vars.yml']]);
                },
                'Variables file {dir}/vars.yml: ',
            ],
            'lessc exits 0 without writing the CSS' => [
                static fn(string $dir) => (new CssMaker(null, Helper::stubTools($dir, ['lessc' => ''])))->setBuildPaths($dir)->process(),
                'CSS file not created: {dir}/build/css/default.css',
            ],
        ];
    }

    #[DataProvider('lessMakerExceptionProvider')]
    public function testThrowsLessMakerException(\Closure $scenario, string $message): void
    {
        $this->expectException(LessMakerException::class);
        // a message ending in ': ' is a prefix (the YAML parser's own text follows)
        $expected = preg_quote(strtr($message, ['{dir}' => $this->tempDir]), '/');
        $this->expectExceptionMessageMatches('/^' . $expected . (str_ends_with($message, ': ') ? '' : '\z') . '/');

        $scenario($this->tempDir);
    }

    public static function toolFailureProvider(): array
    {
        return [
            'lessc' => ['lessc', 3],
            'postcss' => ['postcss', 4],
            'minify' => ['minify', 5],
        ];
    }

    #[DataProvider('toolFailureProvider')]
    public function testProcessRethrowsTheFailureOfANodeTool(string $tool, int $exitCode): void
    {
        $bin = Helper::stubTools($this->tempDir, [$tool => 'fwrite(STDERR, "' . $tool . ' failed"); exit(' . $exitCode . ');']);
        $maker = (new CssMaker(null, $bin))->setBuildPaths($this->tempDir);

        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageMatches(
            '/^The command ".*' . preg_quote($bin . $tool, '/') . '.*" failed\.\n\nExit Code: ' . $exitCode . '\(.*\n' . $tool . ' failed\z/s'
        );

        $maker->process();
    }

    public function testNoTemporaryFileIsLeftWhenAToolFails(): void
    {
        // the VARIABLES_*.less file was written to tmp/ and never merged; a failure left it there
        $bin = Helper::stubTools($this->tempDir, ['lessc' => 'exit(3);']);
        $maker = (new CssMaker(null, $bin))->setBuildPaths($this->tempDir);

        try {
            $maker->process();
            $this->fail('lessc failed: process() must throw');
        } catch (ProcessFailedException) {
        }

        $this->assertSame([], array_values(array_diff(scandir($this->tempDir . DIRECTORY_SEPARATOR . 'tmp'), ['.', '..'])));
    }

    public function testAToolOverTheProcessTimeoutIsStopped(): void
    {
        $bin = Helper::stubTools($this->tempDir, ['lessc' => 'sleep(3);']);
        $maker = (new CssMaker(null, $bin))->setBuildPaths($this->tempDir)->setProcessTimeout(1);

        $this->expectException(\Symfony\Component\Process\Exception\ProcessTimedOutException::class);

        $maker->process();
    }

    public function testTheProcessTimeoutDefaultsToSixtySeconds(): void
    {
        $this->assertSame(60.0, (new CssMaker())->getProcessTimeout());
        $this->assertNull((new CssMaker())->setProcessTimeout(null)->getProcessTimeout(), 'null: no timeout');
    }

    public function testALessFileCanBeAddedBeforeTheBuildPaths(): void
    {
        // shortenPath() passed the null base path to cleanPath(string): a TypeError
        $less = $this->tempDir . DIRECTORY_SEPARATOR . 'site.less';
        file_put_contents($less, 'a { color: red; }');
        $maker = new CssMaker(null, Helper::stubTools($this->tempDir));

        $maker->addLessFiles(['structure' => [$less]])->setBuildPaths($this->tempDir)->process();

        $this->assertStringContainsString('a { color: red; }', file_get_contents($this->tempDir . '/build/css/default.less'));
    }

    public function testAFileThatCannotBeRemovedIsLogged(): void
    {
        if ('\\' !== DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('needs Windows: a read-only file cannot be deleted there');
        }

        // unlink() warns and returns false: the failure was never logged
        $maker = new class extends CssMaker {
            public function remove(string $path): void
            {
                $this->removeFile($path);
            }

            public function log(): string
            {
                return $this->output->toString(true);
            }
        };
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'held.less';
        file_put_contents($file, 'a{}');
        chmod($file, 0444);

        try {
            $maker->remove($file);
            $this->assertFileExists($file);
        } finally {
            chmod($file, 0644);
        }

        $this->assertStringContainsString('Error removing file ' . str_replace('\\', '/', $file), $maker->log());
    }
}
