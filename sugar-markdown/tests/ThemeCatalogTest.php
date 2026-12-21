<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Theme;

final class ThemeCatalogTest extends TestCase
{
    private const BUNDLED = ['solarized', 'monokai', 'github'];

    public function testTheCatalogIsTheStockRosterFollowedByTheBundledFiles(): void
    {
        $this->assertSame(
            array_merge(Theme::names(), self::BUNDLED),
            array_keys(Theme::catalog()),
        );
    }

    public function testStockEntriesAreTheStockInstances(): void
    {
        foreach (Theme::names() as $name) {
            $this->assertTrue(Theme::isStock(Theme::catalog()[$name]), $name);
        }
    }

    public function testTheCatalogLoadsEachEntryOnce(): void
    {
        $first = Theme::catalog();
        $second = Theme::catalog();

        foreach ($first as $slug => $theme) {
            $this->assertSame($theme, $second[$slug], $slug);
        }
    }

    public function testEveryCatalogEntryRoundTripsThroughItsOwnName(): void
    {
        foreach (Theme::catalog() as $slug => $theme) {
            $this->assertSame($theme, Theme::catalogByName((string) $slug), $slug);
        }
    }

    public function testLooseNamesFindTheSameTheme(): void
    {
        $this->assertSame(Theme::tokyoNight(), Theme::catalogByName('tokyo-night'));
        $this->assertSame(Theme::tokyoNight(), Theme::catalogByName('tokyonight'));
        $this->assertSame(Theme::tokyoNight(), Theme::catalogByName('Tokyo_Night'));
        $this->assertSame(Theme::tokyoNight(), Theme::catalogByName(' TOKYO NIGHT '));
        $this->assertSame(Theme::catalog()['monokai'], Theme::catalogByName('MONOKAI'));
    }

    public function testBundledFilesLoadAsTheirOwnThemeFiles(): void
    {
        foreach (self::BUNDLED as $slug) {
            $this->assertEquals(
                Theme::fromFile(dirname(__DIR__) . '/themes/' . $slug . '.json'),
                Theme::catalog()[$slug],
                $slug,
            );
        }
    }

    public function testBundledThemesCarryTheirStyles(): void
    {
        // Monokai's code block is a Monokai green on a dark backdrop, so a
        // loader that dropped the file's styles would show up here.
        $this->assertStringContainsString("\x1b[", Theme::catalog()['monokai']->codeBlock->render('x'));
        $this->assertNotSame(
            Theme::catalog()['monokai']->codeBlock->render('x'),
            Theme::catalog()['github']->codeBlock->render('x'),
        );
    }

    public function testUnknownNamesAndEmptyNamesAreNull(): void
    {
        $this->assertNull(Theme::catalogByName('nope'));
        $this->assertNull(Theme::catalogByName(''));
        // The CLI aliases belong to the consumer, not to the catalog.
        $this->assertNull(Theme::catalogByName('no'));
        $this->assertNull(Theme::catalogByName('auto-no'));
    }

    /**
     * sugar-markdown-005 pin: the env door resolves through the catalog,
     * so a bundled glamour-style slug selects the bundled theme instead of
     * silently landing on ansi(). Identity, not equality: the catalog
     * entry is the memoised instance.
     */
    public function testTheEnvDoorSelectsBundledCatalogThemes(): void
    {
        $noColor  = getenv('NO_COLOR');
        $glamour  = getenv('GLAMOUR_STYLE');
        putenv('NO_COLOR');
        putenv('GLAMOUR_STYLE=solarized');
        try {
            $this->assertSame(Theme::catalog()['solarized'], Theme::fromEnvironment());
            putenv('GLAMOUR_STYLE=Solarized');
            $this->assertSame(Theme::catalog()['solarized'], Theme::fromEnvironment(), 'loose spelling rides the same door');
            putenv('GLAMOUR_STYLE=monokai');
            $this->assertSame(Theme::catalog()['monokai'], Theme::fromEnvironment());
        } finally {
            putenv($noColor === false ? 'NO_COLOR' : "NO_COLOR={$noColor}");
            putenv($glamour === false ? 'GLAMOUR_STYLE' : "GLAMOUR_STYLE={$glamour}");
        }
    }

    /**
     * sugar-markdown-005 pin: Theme::resolve() is the stock roster ∪ the
     * bundled catalog, and nothing else — `auto` stays a fromEnvironment()
     * channel, never a name.
     */
    public function testResolveCoversStockUnionCatalogAndNothingElse(): void
    {
        foreach (Theme::catalog() as $slug => $theme) {
            $this->assertSame($theme, Theme::resolve((string) $slug), (string) $slug);
        }
        $this->assertSame(Theme::tokyoNight(), Theme::resolve('TOKYO_NIGHT'), 'loose spelling');
        $this->assertNull(Theme::resolve('definitely-not-a-theme'));
        $this->assertNull(Theme::resolve('auto'), 'auto is an env channel, not a name');
    }

    /**
     * sugar-markdown-006 pin: slotNames() is exactly the non-builtin-typed
     * constructor parameters, in constructor order — the roster-equality
     * law S24's guard shares: the cascade and the error message can never
     * print a different list than this door returns.
     */
    public function testSlotNamesIsTheNonBuiltinConstructorRosterInOrder(): void
    {
        $expected = [];
        foreach ((new \ReflectionMethod(Theme::class, '__construct'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $expected[] = $parameter->getName();
            }
        }
        $this->assertSame($expected, Theme::slotNames());
        $this->assertContains('heading1', Theme::slotNames());
        $this->assertContains('imageText', Theme::slotNames());
        // Scalars are not slots.
        $this->assertNotContains('documentMargin', Theme::slotNames());
        $this->assertNotContains('horizontalRuleGlyph', Theme::slotNames());
        $this->assertNotContains('blockquoteGlyph', Theme::slotNames());
    }

    /**
     * sugar-markdown-022 pin: the block-quote bar slot needs no hand-list
     * anywhere — the reflection-derived walk S06 set up covers it on its
     * own. `slotNames()` is the Style roster, so the string slot stays out
     * of it exactly as `horizontalRuleGlyph` does (a scalar is not a
     * Style), while `mapStyles()` and `with()` rebuild through the
     * constructor and carry the glyph across every Style edit untouched.
     */
    public function testTheBlockquoteGlyphSlotRidesTheReflectionDerivedSurfaces(): void
    {
        $mapped = (new Theme(blockquoteGlyph: '>'))->mapStyles(
            static fn (\SugarCraft\Style\Style $style): \SugarCraft\Style\Style => $style->bold(),
        );
        $this->assertSame('>', $mapped->blockquoteGlyph, 'mapStyles() rebuilds through the constructor');
        $this->assertSame(
            '>',
            $mapped->with('paragraph', \SugarCraft\Style\Style::new())->blockquoteGlyph,
            'with() does too',
        );
    }

    /**
     * sugar-markdown-006 pin: the with() refusal prints the slotNames()
     * roster verbatim — one source, no drift.
     */
    public function testTheWithRefusalPrintsTheSlotNamesRoster(): void
    {
        try {
            Theme::plain()->with('documentMargin', \SugarCraft\Style\Style::new());
            $this->fail('a scalar slot name must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(implode(', ', Theme::slotNames()), $e->getMessage());
        }
    }

    /**
     * sugar-markdown-005 pin: an unknown GLAMOUR_STYLE is announced once
     * per process on stderr (raw English, no Lang key) before degrading to
     * the default. Run in a child process because the once-latch is
     * per-process — in-suite a second call would find the latch already set
     * by an unrelated test.
     */
    public function testAnUnknownEnvNameIsAnnouncedOnceOnStderr(): void
    {
        [$status, $stderr, $stdout] = $this->runEnvDoorChild(2, 'smd06-unknown-name', 'ansi');
        $this->assertSame(0, $status, $stderr);
        $this->assertSame(1, substr_count($stderr, 'is not a known theme'), $stderr);
        $this->assertStringContainsString('smd06-unknown-name', $stderr, 'the notice names the offending value');
        $this->assertStringContainsString('solarized', $stderr, 'the notice lists the valid names, catalog slugs included');
        $this->assertStringContainsString('pick-ok', $stdout, 'the degrade itself still lands on the default');
    }

    /** A known catalog slug must be selected silently — no notice at all. */
    public function testACatalogNameEnvValueIsNotAnnounced(): void
    {
        [$status, $stderr, $stdout] = $this->runEnvDoorChild(2, 'solarized', 'solarized');
        $this->assertSame(0, $status, $stderr);
        $this->assertSame('', trim($stderr), $stderr);
        $this->assertStringContainsString('pick-ok', $stdout, 'the door must land on the bundled theme');
    }

    /**
     * Child-process harness for the two pins above: calls
     * Theme::fromEnvironment() $calls times under GLAMOUR_STYLE=$style and
     * echoes pick-ok when every answer equalled the expected theme (the
     * bundled solarized entry or the ansi default), unexpected-pick
     * otherwise.
     *
     * proc_open with an argv array (the StdinStdoutExampleTest pattern):
     * no shell is spawned, so no redirect is needed — the child never
     * reads stdin, and stdout/stderr are captured on pipes. The old
     * shell-string form embedded a POSIX-only stdin redirect that cmd.exe
     * rejects with "The system cannot find the path specified.", reddening
     * the Windows sugar-markdown leg.
     *
     * @return array{0:int, 1:string, 2:string} [status, stderr, stdout]
     */
    private function runEnvDoorChild(int $calls, string $style, string $expect): array
    {
        $script = tempnam(sys_get_temp_dir(), 'smd06-env-door-') . '.php';
        $body = "<?php\ndeclare(strict_types=1);\n"
            . 'require ' . var_export(realpath(dirname(__DIR__) . '/vendor/autoload.php'), true) . ";\n"
            . "putenv('NO_COLOR');\n"
            . 'putenv(' . var_export("GLAMOUR_STYLE={$style}", true) . ");\n"
            . '$picked = null;' . "\n"
            . "for (\$i = 0; \$i < {$calls}; \$i++) {\n"
            . "    \$picked = \\SugarCraft\\Markdown\\Theme::fromEnvironment();\n"
            . "}\n"
            . '$expect = ' . var_export($expect, true) . ";\n"
            . '$want = $expect === \'ansi\' ? \\SugarCraft\\Markdown\\Theme::ansi() : \\SugarCraft\\Markdown\\Theme::catalog()[\'solarized\'];' . "\n"
            . "echo \$picked == \$want ? 'pick-ok' : 'unexpected-pick';\n";
        file_put_contents($script, $body);

        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        try {
            $process = proc_open([PHP_BINARY, $script], $spec, $pipes);
            $this->assertIsResource($process, 'could not start the env-door child');

            // The child never reads stdin: it gets a closed pipe instead
            // of the shell redirect that made the old form POSIX-only.
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[2]);

            return [proc_close($process), $stderr, $stdout];
        } finally {
            @unlink($script);
        }
    }
}
