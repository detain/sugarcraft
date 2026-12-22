<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Palettes;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\StyleGuide;
use SugarCraft\Markdown\Theme;
use SugarCraft\Style\Style;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    public function testAnsiThemeAppliesColourToHeadings(): void
    {
        $rendered = Theme::ansi()->heading1->render('Hello');
        $this->assertStringContainsString("\x1b[", $rendered);
        $this->assertStringContainsString('Hello', $rendered);
    }

    public function testPlainThemeAppliesNoStyling(): void
    {
        foreach (['heading1','heading2','bold','italic','code','codeBlock','link','blockquote','listMarker','rule'] as $field) {
            $this->assertSame('text', Theme::plain()->{$field}->render('text'));
        }
    }

    public function testFromJsonStringParsesHexAndFlags(): void
    {
        $json = json_encode([
            'heading1'  => ['bold' => true, 'foreground' => '#ff5f87'],
            'paragraph' => ['italic' => true],
            'code'      => ['foreground' => 'ansi256:202'],
            'codeBlock' => ['background' => 'ansi:8', 'faint' => true],
        ]);
        $t = Theme::fromJsonString($json);
        $rendered = $t->heading1->render('h');
        $this->assertStringContainsString("\x1b[1m",            $rendered); // bold
        $this->assertStringContainsString('38;2;255;95;135',    $rendered); // hex truecolor

        $italic = $t->paragraph->render('p');
        $this->assertStringContainsString("\x1b[3m", $italic);

        // ansi256:202 → Color::ansi256(202), which is a palette SLOT and stays
        // one: it renders as 38;5;202 at any profile that can address a
        // 256-colour index, rather than as the slot's nominal RGB(255,95,0).
        // Naming an index is a request for the terminal's value for that index.
        $code = $t->code->render('c');
        $this->assertStringContainsString('38;5;202', $code);

        $cb = $t->codeBlock->render('cb');
        $this->assertStringContainsString("\x1b[2m",  $cb); // faint
        // `ansi:8` is a palette slot, so the background is the 4-bit bright-black
        // bg code (SGR 100) rather than the extended `48;…` introducer.
        $this->assertStringContainsString("\x1b[100m", $cb);
    }

    public function testFromJsonStringMissingElementsDefaultToPlain(): void
    {
        $json = json_encode(['heading1' => ['bold' => true]]);
        $t = Theme::fromJsonString($json);
        // h2 not in JSON → plain.
        $this->assertSame('p', $t->heading2->render('p'));
        // h1 styled.
        $this->assertStringContainsString("\x1b[1m", $t->heading1->render('h'));
    }

    public function testFromJsonStringRejectsNonObject(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Theme::fromJsonString('"just a string"');
    }

    public function testFromJsonReadsFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'markdown');
        file_put_contents($tmp, json_encode(['bold' => ['bold' => true]]));
        try {
            $t = Theme::fromJson($tmp);
            $this->assertStringContainsString("\x1b[1m", $t->bold->render('b'));
        } finally {
            unlink($tmp);
        }
    }

    public function testFromJsonRaisesOnMissingFile(): void
    {
        $this->expectException(\RuntimeException::class);
        Theme::fromJson('/nonexistent/path/' . uniqid());
    }

    public function testFromJsonRejectsDirectory(): void
    {
        $this->expectException(\RuntimeException::class);
        Theme::fromJson(__DIR__);
    }

    public function testAnsiThemeHasSyntaxTokenStyles(): void
    {
        $t = Theme::ansi();
        $this->assertStringContainsString("\x1b[", $t->keyword?->render('if')   ?? '');
        $this->assertStringContainsString("\x1b[", $t->string?->render('"abc"') ?? '');
        $this->assertStringContainsString("\x1b[", $t->number?->render('42')    ?? '');
        $this->assertStringContainsString("\x1b[", $t->comment?->render('// x') ?? '');
    }

    public function testFromJsonStringParsesTokenStyles(): void
    {
        $json = json_encode([
            'keyword' => ['bold' => true],
            'string'  => ['foreground' => '#00ff00'],
        ]);
        $t = Theme::fromJsonString($json);
        $this->assertStringContainsString("\x1b[1m",            $t->keyword?->render('if') ?? '');
        $this->assertStringContainsString('38;2;0;255;0',       $t->string?->render('"x"') ?? '');
        // Unspecified token styles parse to plain Style::new().
        $this->assertSame('42', $t->number?->render('42') ?? '');
    }

    public function testAsciiThemeIsMonochromeButPreservesEmphasis(): void
    {
        $t = Theme::ascii();
        // Bold / italic / underline still emit, but no SGR colours.
        $this->assertStringContainsString("\x1b[1m",  $t->bold->render('hi'));
        $this->assertStringContainsString("\x1b[3m",  $t->italic->render('hi'));
        $this->assertStringContainsString("\x1b[4m",  $t->link->render('hi'));
        // No 38;2; truecolor or 38;5; 256-colour.
        $rendered = $t->heading1->render('Hello');
        $this->assertStringNotContainsString('38;2;', $rendered);
        $this->assertStringNotContainsString('38;5;', $rendered);
        // Code blocks don't add colour — just pass-through.
        $this->assertSame('return 42;', $t->codeBlock->render('return 42;'));
    }

    public function testByNameDispatchesAllPresets(): void
    {
        $expected = ['ansi', 'plain', 'notty', 'ascii', 'dark', 'light', 'dracula', 'tokyo-night', 'pink'];
        foreach ($expected as $name) {
            $this->assertInstanceOf(Theme::class, Theme::byName($name), $name);
        }
        // Hyphen / underscore / case insensitivity.
        $this->assertInstanceOf(Theme::class, Theme::byName('TOKYO_NIGHT'));
        $this->assertInstanceOf(Theme::class, Theme::byName('TokyoNight'));
        $this->assertNull(Theme::byName('does-not-exist'));
    }

    public function testFromEnvironmentReadsGlamourStyleEnv(): void
    {
        putenv('GLAMOUR_STYLE=dracula');
        try {
            $t = Theme::fromEnvironment();
            $this->assertEquals(Theme::dracula(), $t);
        } finally {
            putenv('GLAMOUR_STYLE');
        }
    }

    public function testFromEnvironmentFallsBackOnUnknown(): void
    {
        putenv('GLAMOUR_STYLE=not-a-theme');
        try {
            $this->assertEquals(Theme::ansi(), Theme::fromEnvironment());
        } finally {
            putenv('GLAMOUR_STYLE');
        }
    }

    public function testFromEnvironmentHonoursDefault(): void
    {
        putenv('GLAMOUR_STYLE');
        $this->assertEquals(Theme::plain(), Theme::fromEnvironment(Theme::plain()));
    }

    /**
     * SM-S20 (MDTEST-06): the literal `auto` preset routes through the TTY
     * probe — colour-TTY stdout gets `dark`, anything else gets the notty
     * fallback. Pinned under both branch outcomes (stdout's ttyness under a
     * runner is environment, not code), and dropping the auto arm entirely
     * falls through to byName('auto')=null and the ansi default, which this
     * test flips red.
     */
    public function testFromEnvironmentAutoResolvesByTtynessOfStdout(): void
    {
        putenv('NO_COLOR');
        putenv('GLAMOUR_STYLE=auto');
        try {
            $picked = Theme::fromEnvironment();
            if (@stream_isatty(STDOUT)) {
                $this->assertSame(Theme::dark(), $picked, 'auto on a colour TTY must land on dark');
            } else {
                $this->assertSame(Theme::notty(), $picked, 'auto off a TTY must fall back to the notty theme');
            }
            $this->assertNotSame(Theme::ansi(), $picked, 'auto must never silently return the no-env default');
        } finally {
            putenv('GLAMOUR_STYLE');
        }
    }

    public function testParseColorRejectsMalformedAnsiSpec(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Theme::fromJsonString(json_encode(['code' => ['foreground' => 'ansi:300']]));
    }

    public function testParseColorRejectsMalformedAnsi256Spec(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Theme::fromJsonString(json_encode(['code' => ['foreground' => 'ansi256:abc']]));
    }

    public function testParseColorRejectsMalformedAnsiSpecLetters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Theme::fromJsonString(json_encode(['code' => ['foreground' => 'ansi:xyz']]));
    }

    /**
     * Strikethrough with a null strike slot should fall back to
     * Style::new()->strikethrough() (the default from Renderer::renderStrike).
     * Theme::ansi() has null strike by not specifying it.
     */
    public function testStrikethroughNullFallbackRenders(): void
    {
        $r = new Renderer(Theme::ansi());
        $out = $r->render('~~strike~~');
        // Fallback is Style::new()->strikethrough() which emits the strikethrough SGR code.
        $this->assertStringContainsString("\x1b[9m", $out);
        $this->assertStringContainsString('strike', $out);
    }

    /**
     * Drift guard: the 9 named colours the dracula() factory renders with
     * must stay byte-identical to the sugar-core Palettes SSOT they are
     * now sourced from. Style hides its `$fg`/`$bg` behind private
     * readonly props, so we compare the emitted truecolor SGR sequence
     * (`38;2;r;g;b` for fg, `48;2;r;g;b` for bg) of each dracula slot
     * against the same sequence produced independently from
     * Palettes::DRACULA. If someone re-hardcodes a slot to a literal that
     * no longer matches the SSOT, the sequences diverge and this fails.
     */
    public function testDraculaColoursMatchCorePalettesSsot(): void
    {
        $t = Theme::dracula();

        // Foreground SGR sequence a palette colour renders to.
        $fgSeq = static function (string $name): string {
            $out = Style::new()->foreground(Color::hex(Palettes::DRACULA[$name]))->render('x');
            self::assertSame(1, preg_match('/38;2;\d+;\d+;\d+/', $out, $m), "no fg SGR for {$name}");
            return $m[0];
        };
        // Background SGR sequence a palette colour renders to.
        $bgSeq = static function (string $name): string {
            $out = Style::new()->background(Color::hex(Palettes::DRACULA[$name]))->render('x');
            self::assertSame(1, preg_match('/48;2;\d+;\d+;\d+/', $out, $m), "no bg SGR for {$name}");
            return $m[0];
        };

        // fg-only slots (bold flag doesn't affect the colour sequence).
        $fgSlots = [
            'pink'       => [$t->heading1, $t->listMarker, $t->keyword],
            'purple'     => [$t->heading2, $t->number],
            'cyan'       => [$t->heading3, $t->link, $t->linkText, $t->image, $t->autolink],
            'green'      => [$t->heading4],
            'orange'     => [$t->heading5],
            'yellow'     => [$t->heading6, $t->string],
            'foreground' => [$t->paragraph],
            'comment'    => [$t->blockquote, $t->rule, $t->comment, $t->strike, $t->htmlBlock, $t->htmlSpan],
        ];
        foreach ($fgSlots as $name => $styles) {
            $seq = $fgSeq($name);
            foreach ($styles as $i => $style) {
                $this->assertStringContainsString($seq, $style->render('x'), "{$name} slot #{$i}");
            }
        }

        // code fg=pink over bg=background; codeBlock fg=foreground over bg=background.
        $this->assertStringContainsString($fgSeq('pink'),        $t->code->render('x'));
        $this->assertStringContainsString($bgSeq('background'),  $t->code->render('x'));
        $this->assertStringContainsString($fgSeq('foreground'),  $t->codeBlock->render('x'));
        $this->assertStringContainsString($bgSeq('background'),  $t->codeBlock->render('x'));
    }

    public function testNoColorEnvironmentWinsOverGlamourStyle(): void
    {
        putenv('NO_COLOR=1');
        putenv('GLAMOUR_STYLE=dracula');
        try {
            $this->assertEquals(Theme::plain(), Theme::fromEnvironment());
            $this->assertEquals(Theme::plain(), Theme::fromEnvironment(Theme::dark()));
        } finally {
            putenv('NO_COLOR');
            putenv('GLAMOUR_STYLE');
        }
    }

    public function testAnEmptyNoColorValueLeavesTheChannelAlone(): void
    {
        putenv('NO_COLOR=');
        putenv('GLAMOUR_STYLE=dracula');
        try {
            $this->assertEquals(Theme::dracula(), Theme::fromEnvironment());
        } finally {
            putenv('NO_COLOR');
            putenv('GLAMOUR_STYLE');
        }
    }

    public function testAGlamourDocumentPayloadRoutesThroughStyleGuide(): void
    {
        $json = json_encode([
            'document' => ['margin' => 2],
            'h1'       => ['color' => '#ff0000', 'bold' => true],
        ]);
        $rendered = (new Renderer(Theme::fromJsonString($json)))->render("# Hi\n");
        $this->assertStringContainsString("\x1b[1m\x1b[38;2;255;0;0m# Hi\x1b[0m", $rendered, 'the routed theme must style the heading, not swallow the schema (M6)');
        $this->assertStringStartsWith("\n\n", $rendered, 'the document margin pads the run');
    }

    public function testAFlatPayloadStillDecodesFlat(): void
    {
        $theme = Theme::fromJsonString(json_encode(['heading1' => ['foreground' => '#00ff00']]));
        $this->assertStringContainsString("\x1b[38;2;0;255;0m", $theme->heading1->render('x'));
    }

    public function testAFlatFlagSpelledFalseStaysOff(): void
    {
        $theme = Theme::fromJsonString(json_encode(['bold' => ['bold' => 'false']]));
        $this->assertSame('x', $theme->bold->render('x'), 'm12: the string "false" must not switch a flag on');
    }

    public function testAGlamourFlagSpelledFalseStaysOff(): void
    {
        $theme = Theme::fromJsonString(json_encode([
            'document' => [],
            'strong'   => ['bold' => 'false'],
        ]));
        $this->assertSame('x', $theme->bold->render('x'));
    }

    public function testAWarningingReadIsRefusedRatherThanDecoded(): void
    {
        if (!in_array('mdwarning', stream_get_wrappers(), true)) {
            stream_wrapper_register('mdwarning', WarningReadingStreamTest::class);
        }
        try {
            Theme::fromJson('mdwarning://style.json');
            $this->fail('a file_get_contents() warning must not be swallowed into a decoded theme');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('simulated degraded read', $e->getMessage());
        }
    }

    public function testConstructorElementSlotsDefaultToNoOpStyle(): void
    {
        $theme = new Theme();
        $fields = ['heading1', 'heading2', 'heading3', 'heading4', 'heading5', 'heading6',
            'paragraph', 'bold', 'italic', 'code', 'codeBlock', 'link', 'blockquote', 'listMarker', 'rule'];
        foreach ($fields as $field) {
            $this->assertSame('text', $theme->{$field}->render('text'), "{$field} must default to a no-op Style");
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function stockThemePins(): array
    {
        return [
            'ansi'        => ['ansi', '0f419b27be52b124a81f28c56b29cd6923736d1f'],
            'plain'       => ['plain', 'feeaa7d00c7fba48019928af25608b83fab7e553'],
            'notty'       => ['notty', 'feeaa7d00c7fba48019928af25608b83fab7e553'],
            'ascii'       => ['ascii', 'bf3c99f884901b2e867fada2725f2224cb529304'],
            'dark'        => ['dark', 'ef74587f7471249edcc1d0745448e5e33ea6e1e8'],
            'light'       => ['light', '0dd8ebb37b051aae40125ca0cad9fa51a20dd3fd'],
            'dracula'     => ['dracula', '8b8acdc32532b10d99934826d2c0092ed414ec83'],
            'tokyoNight'  => ['tokyoNight', 'd5ba6891a3f0efeddfa2119cbc793737da199f9f'],
            'pink'        => ['pink', '54f4be28cd8b6b3d6c6d954b06ad8a95240fcd6b'],
        ];
    }

    /**
     * Adding constructor defaults must not move a single byte of any
     * stock theme's output — the pins below were computed on the
     * pre-change revision and re-asserted after it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stockThemePins')]
    public function testStockThemeOutputIsPinStable(string $factory, string $sha1): void
    {
        $doc = "# H1\n\n## H2\n\n### H3\n\nPara **bold** *it* `code` [link](http://x.y) ~~strike~~ ![img](i.png).\n\n> quote\n\n- a\n- [x] b\n\n1. one\n2. two\n\n```php\necho 1;\n```\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n---\n\nTerm\n: def\n";
        $theme = Theme::{$factory}();
        $out = (new Renderer($theme, wrapWidth: 60))->render($doc);
        $this->assertSame($sha1, sha1($out), "stock theme {$factory}() output drifted");
    }

    public function testWithSwapsExactlyOneSlotAndCopiesEverythingElse(): void
    {
        $base = Theme::dark();
        $gold = Style::new()->foreground(Color::hex('#ffd700'));
        $custom = $base->with('code', $gold);

        $this->assertNotSame($base, $custom);
        $this->assertStringContainsString("\x1b[38;2;255;215;0m", $custom->code->render('x')); // swapped
        $this->assertSame($base->heading1, $custom->heading1);                                  // copied
        $this->assertSame($base->documentIndent, $custom->documentIndent);                     // scalar kept
        $this->assertSame($base->headingCase, $custom->headingCase);                           // scalar kept
    }

    public function testWithKeepsScalarFieldsAcrossTheSwap(): void
    {
        $theme = (new Theme(documentIndent: 2, listLevelIndent: 4, headingCase: 'upper'))
            ->with('code', Style::new()->bold());
        $this->assertSame(2, $theme->documentIndent);
        $this->assertSame(4, $theme->listLevelIndent);
        $this->assertSame('upper', $theme->headingCase);
        $this->assertSame('text', $theme->heading1->render('text')); // still no-op default
    }

    public function testWithRejectsUnknownSlotWithTheValidRoster(): void
    {
        try {
            Theme::dark()->with('nope', Style::new());
            $this->fail('an unknown slot must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not a Style slot', $e->getMessage());
            $this->assertStringContainsString('heading1', $e->getMessage());
            $this->assertStringContainsString('autolink', $e->getMessage());
        }
    }

    public function testWithRejectsScalarSlots(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Theme::dark()->with('documentIndent', Style::new());
    }

    /**
     * SM-S11: names() is the single roster; every listed name must
     * resolve through byName(), and the roster must carry no duplicates.
     */
    public function testNamesRosterRoundTripsThroughByName(): void
    {
        $names = Theme::names();
        $this->assertSame(array_values($names), array_unique($names), 'roster must be a set');
        foreach ($names as $name) {
            $this->assertNotNull(Theme::byName($name), $name . ' must resolve through byName()');
        }
        $this->assertSame(
            ['ansi', 'plain', 'notty', 'ascii', 'dark', 'light', 'dracula', 'tokyo-night', 'pink'],
            $names
        );
    }

    public function testRequireNameResolvesNormalisedAliases(): void
    {
        $this->assertInstanceOf(Theme::class, Theme::requireName('Tokyo-Night'));
        $this->assertInstanceOf(Theme::class, Theme::requireName('tokyonight'));
        $this->assertInstanceOf(Theme::class, Theme::requireName('no_tty'));
    }

    public function testRequireNameThrowsWithTheFullRoster(): void
    {
        try {
            Theme::requireName('nope');
            $this->fail('requireName() must refuse an unknown name');
        } catch (\InvalidArgumentException $e) {
            foreach (Theme::names() as $name) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
    }

    /**
     * SM-S13: fromFile carries a byte ceiling (a default since
     * sugar-markdown-051). The stat probe
     * refuses before materialising; the post-read recount guards the
     * stat/read race. The refusal names the cap.
     */
    public function testFromFileHonoursTheByteCeiling(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'smcap');
        $this->assertIsString($path);
        try {
            file_put_contents($path, '{"bold":{"bold":true}}');
            $theme = Theme::fromFile($path, 4096);
            $this->assertInstanceOf(Theme::class, $theme);
            try {
                Theme::fromFile($path, 4);
                $this->fail('an over-cap read must throw');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('4', $e->getMessage());
            }
        } finally {
            @unlink($path);
        }
    }

    public function testFromJsonAliasForwardsToFromFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'smalias');
        $this->assertIsString($path);
        try {
            file_put_contents($path, '{"bold":{"bold":true,"italic":true}}');
            $this->assertEquals(Theme::fromFile($path)->bold, Theme::fromJson($path)->bold);
        } finally {
            @unlink($path);
        }
    }

    /**
     * sugar-markdown-051: the ceiling is not opt-in. Omitting $maxBytes
     * rides the shipped StyleGuide::MAX_CONFIG_BYTES door, so an
     * over-cap path refuses by name before its bytes are materialised —
     * the symmetry StyleGuide::fromFile has always had. A sparse file
     * reports its size without writing the bytes, pinning the stat leg;
     * the refusal is a RuntimeException, not the decoder's
     * InvalidArgumentException, so reaching the decoder fails this test.
     */
    public function testFromFileDefaultCeilingRefusesAnOversizedPayload(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'smdcap');
        $this->assertIsString($path);
        $handle = fopen($path, 'wb');
        $this->assertIsResource($handle);
        ftruncate($handle, StyleGuide::MAX_CONFIG_BYTES + 1);
        fclose($handle);

        $caught = null;
        try {
            Theme::fromFile($path);
        } catch (\RuntimeException $e) {
            $caught = $e;
        } finally {
            @unlink($path);
        }

        $this->assertNotNull($caught, 'an oversized theme file must be refused by the default ceiling');
        $this->assertStringContainsString('byte ceiling', $caught->getMessage());
        $this->assertStringContainsString((string) StyleGuide::MAX_CONFIG_BYTES, $caught->getMessage());
    }

    /**
     * sugar-markdown-051's other leg: an explicit null stays the
     * unbounded opt-out, so the omitted and null paths are observably
     * different — a null-capped oversized read materialises and lands
     * in the decoder instead of refusing on size.
     */
    public function testFromFileNullMaxBytesOptsOutOfTheCeiling(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'smdnull');
        $this->assertIsString($path);
        $handle = fopen($path, 'wb');
        $this->assertIsResource($handle);
        ftruncate($handle, StyleGuide::MAX_CONFIG_BYTES + 1);
        fclose($handle);

        $caught = null;
        try {
            Theme::fromFile($path, null);
        } catch (\Throwable $e) {
            $caught = $e;
        } finally {
            @unlink($path);
        }

        $this->assertInstanceOf(
            \InvalidArgumentException::class,
            $caught,
            'an explicit null ceiling must reach the decoder, not the size refusal',
        );
    }

    /**
     * sugar-markdown-014: the deprecated alias used to drop the ceiling
     * argument — a caller who knew only the legacy name silently lost
     * the guard. It now forwards, so a forwarded cap refuses through
     * fromJson exactly as through fromFile.
     */
    public function testFromJsonHonoursTheForwardedCeiling(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'smdfwd');
        $this->assertIsString($path);
        try {
            file_put_contents($path, '{"bold":{"bold":true}}');
            $this->assertInstanceOf(Theme::class, Theme::fromJson($path, 4096));
            try {
                Theme::fromJson($path, 4);
                $this->fail('a forwarded over-cap ceiling must throw through the alias');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('4', $e->getMessage());
            }
        } finally {
            @unlink($path);
        }
    }

    /**
     * sugar-markdown-014's default leg: the alias rides the same
     * shipped ceiling as fromFile, so an omitted $maxBytes refuses the
     * oversized payload by name through the legacy door too.
     */
    public function testFromJsonDefaultCeilingRefusesAnOversizedPayload(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'smdjcap');
        $this->assertIsString($path);
        $handle = fopen($path, 'wb');
        $this->assertIsResource($handle);
        ftruncate($handle, StyleGuide::MAX_CONFIG_BYTES + 1);
        fclose($handle);

        $caught = null;
        try {
            Theme::fromJson($path);
        } catch (\RuntimeException $e) {
            $caught = $e;
        } finally {
            @unlink($path);
        }

        $this->assertNotNull($caught, 'the alias must carry the default ceiling too');
        $this->assertStringContainsString((string) StyleGuide::MAX_CONFIG_BYTES, $caught->getMessage());
    }

    public function testDocumentDecorationSaturatesAtTheSharedCap(): void
    {
        // Mirror-clamp rider (finding 018's belt): every producer is
        // bounded at construction, so a forgetful parser saturates instead
        // of handing str_repeat a 1.5 GB ask. candy-mdview's GlamourTheme
        // refuses over-cap values by name BEFORE crossing here; this clamp
        // is what makes the ceiling hold for every other producer too.
        $theme = new Theme(documentIndent: 1_500_000_000, documentMargin: -5);
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $theme->documentIndent);
        self::assertSame(0, $theme->documentMargin);

        // At the cap the value is untouched (candy-mdview's accept-edge
        // pin stays consistent with this saturation point).
        $edge = new Theme(documentIndent: Theme::MAX_DOCUMENT_DECORATION);
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $edge->documentIndent);

        // with() reconstructs through the constructor, so the belt survives
        // every slot edit path.
        $moved = (new Theme(documentIndent: 999_999))->with('bold', Style::new()->bold());
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $moved->documentIndent);
    }

    public function testRuleAndListDecorationSaturateLikeTheMargins(): void
    {
        // The same belt covers the two decoration integers the renderer
        // feeds straight into str_repeat — the thematic-break glyph run and
        // the list continuation indent — not only the document margins.
        $theme = new Theme(horizontalRuleLength: PHP_INT_MAX, listLevelIndent: -5);
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $theme->horizontalRuleLength);
        self::assertSame(0, $theme->listLevelIndent);

        // At the cap the value is untouched, and an ordinary ask rides
        // through verbatim: the belt saturates, it never trims a real theme
        // (glamour stock themes sit at 4, the default rule at 40).
        $edge = new Theme(
            horizontalRuleLength: Theme::MAX_DOCUMENT_DECORATION,
            listLevelIndent: 4,
        );
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $edge->horizontalRuleLength);
        self::assertSame(4, $edge->listLevelIndent);

        // with() reconstructs through the constructor, so both legs of the
        // widened belt survive every slot edit path.
        $moved = (new Theme(listLevelIndent: 999_999))->with('bold', Style::new()->bold());
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $moved->listLevelIndent);
        $movedRule = (new Theme(horizontalRuleLength: -5))->with('bold', Style::new()->bold());
        self::assertSame(0, $movedRule->horizontalRuleLength);
    }

    public function testSaturatedDecorationBoundsTheRenderStrRepeatAsk(): void
    {
        // Byte-level proof the ceiling reaches the two str_repeat sites: the
        // rule draws exactly the cap's worth of glyphs (three bytes each, so
        // 768 bytes of output where the unbounded ask was 2^63), and a
        // nested list indents by at most the cap.
        $rule = (new Renderer(new Theme(horizontalRuleLength: PHP_INT_MAX)))->render('---');
        self::assertSame(
            Theme::MAX_DOCUMENT_DECORATION,
            substr_count($rule, Theme::plain()->horizontalRuleGlyph),
        );

        $nested = (new Renderer(new Theme(listLevelIndent: PHP_INT_MAX)))->render("- a\n  - b\n");
        $longest = 0;
        foreach (explode("\n", $nested) as $line) {
            $longest = max($longest, \strlen($line) - \strlen(ltrim($line, ' ')));
        }
        self::assertSame(Theme::MAX_DOCUMENT_DECORATION, $longest);
    }

    public function testMarkerFormatRefusedAtConstruction(): void
    {
        // The renderer draws every ordered marker with sprintf($format, $n)
        // — ONE argument — so a format asking for a second one, naming a
        // positional argument that is never passed, or using a specifier PHP
        // does not know threw mid-render, after half the document had
        // already been emitted. The constructor meets it instead.
        foreach (['%d.%d', '%s%s', '%2$s', '%5$d', '%q'] as $format) {
            try {
                new Theme(orderedListMarkerFormat: $format);
                self::fail(sprintf('ctor accepted %s, whose sprintf(…, 1) throws', $format));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($format, $e->getMessage());
            }
        }
    }

    public function testMarkerFormatAcceptsEverySingleArgumentFormat(): void
    {
        // The probe must not over-reach. A '%s'-only format stringifies the
        // number and is legal — that is the whole point of the pin — as are
        // the plain '%d.', a bare '%d', a literal with no specifier at all
        // and the empty format. The stock default keeps constructing, and
        // the '%s' theme renders the numbers it was given.
        foreach (['%d.', '%d', '%s', '%-d', 'item', ''] as $format) {
            self::assertSame($format, (new Theme(orderedListMarkerFormat: $format))->orderedListMarkerFormat);
        }

        $out = (new Renderer(new Theme(orderedListMarkerFormat: '%s')))->render("1. x\n2. y\n");
        self::assertStringContainsString('1 x', $out);
        self::assertStringContainsString('2 y', $out);
    }

    /**
     * sugar-markdown-031: the reflection coupling mapStyles() and with()
     * lean on, now guarded. Both walk the constructor's getParameters() and
     * rebuild through `new self(...$args)`, dereferencing the private
     * propertiesByName() roster BY PARAMETER NAME
     * (`$properties[$name]->getValue($this)`). So the two rosters must stay
     * one set: a constructor parameter with no same-named property fatals
     * the rebuild at the caller, and a property that is not a constructor
     * parameter can never ride the spread — it silently drops on every
     * mapStyles()/with() copy. Nothing else in the suite pinned that
     * equality, so the drift was invisible until here.
     *
     * propertiesByName() keys the three statics too (stockInstances,
     * catalog, announcedUnknown); those are process caches, not constructor
     * inputs, so the pin is against the instance-property subset. The seat's
     * "key set" is set semantics, not constructor declaration order —
     * getProperties() interleaves the body-declared scalars differently from
     * the promoted parameters (they first diverge at index 15), and the
     * name-keyed lookup never depends on order anyway.
     */
    public function testConstructorParametersAndInstancePropertiesAreOneRoster(): void
    {
        $rc = new \ReflectionClass(Theme::class);

        $params = [];
        foreach ($rc->getConstructor()->getParameters() as $parameter) {
            $params[] = $parameter->getName();
        }

        $byName = $rc->getMethod('propertiesByName');
        $byName->setAccessible(true);
        $props = [];
        foreach ($byName->invoke(null) as $name => $property) {
            if (!$property->isStatic()) {
                $props[] = (string) $name;
            }
        }

        sort($params);
        sort($props);

        $this->assertNotEmpty($params, 'the constructor roster must not be empty');
        $this->assertSame(
            $params,
            $props,
            'every constructor parameter needs a same-named instance property and vice versa — mapStyles()/with() dereference propertiesByName() by parameter name',
        );
    }
}

/**
 * Fault injection for the warning-read refusal: presents as a regular
 * file of fixed bytes, but warns on its first read — the asymmetry
 * StyleGuide::fromFile already refuses and Theme::fromJson now mirrors.
 */
final class WarningReadingStreamTest
{
    /** @var resource|null */
    public $context;

    private const BODY = '{"bold": {"bold": true}}';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->position === 0) {
            trigger_error('simulated degraded read', E_USER_WARNING);
        }
        $chunk = substr(self::BODY, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::BODY);
    }

    /** @return array<int,int> */
    public function url_stat(string $path, int $flags): array
    {
        $now = time();

        return [
            'dev'   => 0,
            'ino'   => 0,
            'mode'  => 0100644,
            'nlink' => 1,
            'uid'   => 0,
            'gid'   => 0,
            'rdev'  => 0,
            'size'  => strlen(self::BODY),
            'mtime' => $now,
            'atime' => $now,
            'ctime' => $now,
        ];
    }

    /**
     * A Style remembers the profile it was built under, so the shared themes
     * are shared per profile: a program that reads a theme first and learns
     * its terminal's profile later must not keep the full-color one.
     */
    public function testSharedThemesFollowTheAmbientColorProfile(): void
    {
        $doc = "Text `code`\n\n```php\nfunction f() { return 'x'; }\n```\n";
        foreach ([...Theme::names(), 'solarized', 'monokai', 'github'] as $name) {
            $before = Theme::catalogByName($name);
            self::assertNotNull($before);

            [$plain, $sixteen] = array_map(
                static fn (ColorProfile $profile): string => Style::withDefaultProfile(
                    $profile,
                    static fn (): string => Renderer::renderMarkdown($doc, Theme::catalogByName($name)),
                ),
                [ColorProfile::Ascii, ColorProfile::Ansi],
            );

            self::assertDoesNotMatchRegularExpression('/\x1b\[[0-9;]*(?:3[0-8]|4[0-8]|9[0-7])[;m]/', $plain, "{$name} without color");
            self::assertDoesNotMatchRegularExpression('/[34]8;[25];/', $sixteen, "{$name} on 16 colors");
            self::assertSame($before, Theme::catalogByName($name), "{$name}: still one instance per profile");
        }
    }
}
