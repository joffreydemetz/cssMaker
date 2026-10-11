<?php

namespace JDZ\CssMaker\Tests;

use JDZ\CssMaker\Tests\InitializedMakerCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * - postcss (shells out to the node "postcss" tool, --replace: always on a temp copy)
 */
#[CoversClass(\JDZ\CssMaker\CssMaker::class)]
class CssMakerPostCssTest extends InitializedMakerCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireTool('postcss');
    }

    public function testPostcssKeepsTheCssStructure(): void
    {
        $cssFilePath = $this->fixtureCopy('css' . DIRECTORY_SEPARATOR . 'valid.css');

        $this->invokeProtected('postcss', $cssFilePath);

        $processed = file_get_contents($cssFilePath);
        $this->assertStringContainsString('.test-class', $processed, 'CSS selectors should be preserved');
        $this->assertStringContainsString('display:', $processed, 'CSS properties should be preserved');
    }

    public function testPostcssLeavesAnUnparsableFileInPlace(): void
    {
        $cssFilePath = $this->fixtureCopy('css' . DIRECTORY_SEPARATOR . 'invalid.css');

        $this->invokeProtected('postcss', $cssFilePath);

        $this->assertFileExists($cssFilePath, 'CSS file should still exist after postcss processing');
        $this->assertStringContainsString('.invalid-class', file_get_contents($cssFilePath));
    }

    // --- 1.0.4 (D16): the plugins are applied ---

    private function postcssOn(string $css, ?array $browserslist = null): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'probe-' . uniqid() . '.css';
        file_put_contents($path, $css);
        if (null !== $browserslist) {
            $this->cssMaker->setBrowserslist($browserslist);
        }
        $this->invokeProtected('postcss', $path);

        return (string) file_get_contents($path);
    }

    /**
     * The arguments were out of order (--config swallowed --no-map, postcss.json was read
     * as a second input) and postcss-cli 8+ never reads a postcss.json: no plugin ran.
     */
    public function testAutoprefixerPrefixesForTheTargetedBrowsers(): void
    {
        $css = $this->postcssOn('.x { user-select: none; }', ['Safari 15']);

        $this->assertMatchesRegularExpression('/-webkit-user-select:\s*none/', $css);
    }

    public function testNoPrefixWhenTheTargetedBrowsersDoNotNeedIt(): void
    {
        $css = $this->postcssOn('.x { user-select: none; }', ['Chrome 120']);

        $this->assertStringNotContainsString('-webkit-user-select', $css);
        $this->assertMatchesRegularExpression('/user-select:\s*none/', $css);
    }

    public function testCommentsAreDropped(): void
    {
        $css = $this->postcssOn("/* a note */
.x { color: red; }");

        $this->assertStringNotContainsString('a note', $css);
        $this->assertMatchesRegularExpression('/color:\s*red/', $css);
    }

    public function testTheDefaultTargetIsThePackageBrowserslist(): void
    {
        $this->assertSame(['> .5%', 'last 2 versions', 'not dead'], $this->cssMaker->getBrowserslist());
    }

    private function invokeProtected(string $method, string ...$args): void
    {
        (new \ReflectionMethod($this->cssMaker, $method))->invoke($this->cssMaker, ...$args);
    }
}
