<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;

/**
 * Pins examples/stdin-stdout.php's theme resolution: the catalog slugs that
 * Theme::byName() does not know (solarized, monokai, github) must reach the
 * renderer, an unknown name must warn on stderr rather than fall back
 * silently, the environment ladder (NO_COLOR, GLAMOUR_STYLE) must be
 * honoured with --theme as its override, and the oversized-intake refusal
 * past MAX_INPUT_BYTES must exit 2 with its stderr line (sugar-markdown-021,
 * sugar-markdown-061).
 */
final class StdinStdoutExampleTest extends TestCase
{
    private const MARKDOWN = "# Title\n\nSome **bold** text.\n";

    public function testCatalogOnlySlugIsHonouredNotSilentlyReplacedByAnsi(): void
    {
        [$status, $stdout, $stderr] = $this->runExample('--theme=solarized');

        $this->assertSame(0, $status, $stderr);
        $this->assertSame('', $stderr);
        $this->assertSame($this->renderSolarized(), $stdout);
        $this->assertNotSame($this->render(Theme::ansi()), $stdout);
    }

    public function testLooseSpellingOfACatalogSlugResolves(): void
    {
        [$status, $stdout, $stderr] = $this->runExample('--theme=Solarized');

        $this->assertSame(0, $status, $stderr);
        $this->assertSame($this->renderSolarized(), $stdout);
    }

    public function testUnknownThemeWarnsAndFallsBackToAnsi(): void
    {
        [$status, $stdout, $stderr] = $this->runExample('--theme=nosuchtheme');

        $this->assertSame(0, $status, $stderr);
        $this->assertSame("unknown theme 'nosuchtheme'; using ansi\n", $stderr);
        $this->assertSame($this->render(Theme::ansi()), $stdout);
    }

    public function testNoColorEnvWinsAndDropsAllSgr(): void
    {
        [$status, $stdout, $stderr] = $this->runExample(null, ['NO_COLOR' => '1']);

        $this->assertSame(0, $status, $stderr);
        $this->assertSame('', $stderr);
        $this->assertSame($this->render(Theme::plain()), $stdout);
        $this->assertStringNotContainsString("\e[", $stdout);
    }

    public function testGlamourStyleEnvSelectsBundledCatalogTheme(): void
    {
        [$status, $stdout, $stderr] = $this->runExample(null, ['GLAMOUR_STYLE' => 'solarized']);

        $this->assertSame(0, $status, $stderr);
        $this->assertSame($this->renderSolarized(), $stdout);
    }

    public function testThemeFlagOverridesTheEnvLadder(): void
    {
        [$status, $stdout, $stderr] = $this->runExample('--theme=solarized', ['NO_COLOR' => '1']);

        $this->assertSame(0, $status, $stderr);
        $this->assertSame($this->renderSolarized(), $stdout);
    }

    /**
     * The cap path (sugar-markdown-061): 1 MiB + 64 bytes trips
     * MAX_INPUT_BYTES, so the example must refuse on stderr with exit 2
     * before the parser sees the document. A future edit moving the cap
     * ships loudly now, not silently.
     */
    public function testOversizedInputIsRefusedWithExitTwo(): void
    {
        [$status, $stdout, $stderr] = $this->runExample(null, [], str_repeat('a', 1048576 + 64));

        $this->assertSame(2, $status);
        $this->assertSame('', $stdout);
        $this->assertSame("input exceeds 1048576 bytes; refusing to render\n", $stderr);
    }

    /**
     * Expected output from a theme object of its own. Rendering the shared
     * catalog instance would memoise SGR on it and skew ThemeCatalogTest's
     * comparison of the catalog against the files.
     */
    private function renderSolarized(): string
    {
        return $this->render(Theme::fromFile(dirname(__DIR__) . '/themes/solarized.json'));
    }

    private function render(Theme $theme): string
    {
        return (new Renderer($theme))->render(self::MARKDOWN) . "\n";
    }

    /**
     * @param array<string, string>|null $env when set, the child's whole
     *        environment (PATH only beside the named vars), so the ladder
     *        tests are immune to the runner's own NO_COLOR/GLAMOUR_STYLE;
     *        null inherits the parent's environment.
     * @return array{int, string, string} exit status, stdout, stderr
     */
    private function runExample(?string $themeArg, ?array $env = null, string $input = self::MARKDOWN): array
    {
        $script = dirname(__DIR__) . '/examples/stdin-stdout.php';
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $childEnv = null;
        if ($env !== null) {
            $childEnv = $env + ['PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin')];
        }
        $process = proc_open(
            $themeArg === null ? [PHP_BINARY, $script] : [PHP_BINARY, $script, $themeArg],
            $spec,
            $pipes,
            null,
            $childEnv,
        );
        $this->assertIsResource($process, 'could not start the example');

        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
