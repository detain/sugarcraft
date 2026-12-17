<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Tests;

use SugarCraft\Core\Syntax\TokenKind;
use SugarCraft\CodeShot\CodeHighlighter;
use SugarCraft\CodeShot\SvgRenderer;
use SugarCraft\CodeShot\Theme;
use PHPUnit\Framework\TestCase;

final class CodeHighlighterTest extends TestCase
{
    public function testKeywordCarriesKeywordColour(): void
    {
        $out = (new CodeHighlighter())->highlight('return x;', 'php');
        // Dracula pink #ff79c6 → truecolor SGR 255;121;198 wrapping `return`.
        $this->assertStringContainsString("\x1b[38;2;255;121;198mreturn\x1b[0m", $out);
    }

    public function testStringCarriesStringColour(): void
    {
        $out = (new CodeHighlighter())->highlight('$s = "hi";', 'php');
        // Dracula yellow #f1fa8c → 241;250;140 wrapping the double-quoted string.
        $this->assertStringContainsString("\x1b[38;2;241;250;140m\"hi\"\x1b[0m", $out);
    }

    public function testNumberCarriesNumberColour(): void
    {
        $out = (new CodeHighlighter())->highlight('x = 42;', 'js');
        // Dracula purple #bd93f9 → 189;147;249 wrapping `42`.
        $this->assertStringContainsString("\x1b[38;2;189;147;249m42\x1b[0m", $out);
    }

    public function testCommentCarriesCommentColour(): void
    {
        $out = (new CodeHighlighter())->highlight('x = 1 // note', 'js');
        // Dracula comment #6272a4 → 98;114;164 wrapping the line comment.
        $this->assertStringContainsString("\x1b[38;2;98;114;164m// note\x1b[0m", $out);
    }

    public function testPlainMapsToForeground(): void
    {
        $theme = Theme::nord();
        $highlighter = CodeHighlighter::forTheme($theme);
        $this->assertSame($theme->foreground, $highlighter->colorFor(TokenKind::Plain));
    }

    public function testColorForCoversEveryKind(): void
    {
        $h = new CodeHighlighter(
            foreground: '#111111',
            keyword:    '#222222',
            string:     '#333333',
            number:     '#444444',
            comment:    '#555555',
        );
        $this->assertSame('#222222', $h->colorFor(TokenKind::Keyword));
        $this->assertSame('#333333', $h->colorFor(TokenKind::StringToken));
        $this->assertSame('#444444', $h->colorFor(TokenKind::Number));
        $this->assertSame('#555555', $h->colorFor(TokenKind::Comment));
        $this->assertSame('#111111', $h->colorFor(TokenKind::Plain));
    }

    /**
     * Inertness pin: Theme::$type round-trips (both loaders fill it, the
     * constructor validates it) but NOTHING consumes it — sugar-core's
     * TokenKind has no Type case, so CodeHighlighter::colorFor has no slot
     * to route the loaded color to and forTheme() never reads $theme->type.
     * A theme carrying type:'#ff0000' therefore highlights byte-identically
     * to one without it TODAY. If a future TokenKind::Type lands and routing
     * ships, flip this pin to assert the type color paints typed scopes —
     * the coverage arm below reddens first and stays red until then.
     */
    public function testThemeTypeSlotIsInertToday(): void
    {
        $mk = static fn(?string $type): Theme => new Theme(
            background:   '#101010',
            foreground:   '#f0f0f0',
            border:       '#303030',
            shadow:       'rgba(0, 0, 0, 0.2)',
            lineNumber:   '#808080',
            windowRed:    '#ff5f56',
            windowYellow: '#ffbd2e',
            windowGreen:  '#27c93f',
            keyword:      '#111111',
            string:       '#222222',
            number:       '#333333',
            comment:      '#444444',
            type:         $type,
        );
        $without = $mk(null);
        $with    = $mk('#ff0000');

        // The slot is genuinely populated — without these two legs the
        // equality below would be vacuous: a dropped value would "highlight
        // identically" too, and a cleanup pass deleting $type as dead config
        // would silently break the loaders' storage instead.
        $this->assertSame('#ff0000', $with->type);
        $this->assertNull($without->type);

        // A fixture that actually produces keyword/string/number/comment
        // spans, so the comparison exercises the painted path, not just Plain.
        $code = "<?php\nreturn 'lit' . 42; // done\n";
        $this->assertSame(
            CodeHighlighter::forTheme($without)->highlight($code, 'php'),
            CodeHighlighter::forTheme($with)->highlight($code, 'php'),
        );
    }

    /**
     * Fail-loud drift trap: reflect the upstream TokenKind case list itself
     * (not a hand-copied roster — testColorForCoversEveryKind above pins the
     * five mappings by value) and assert colorFor covers each case with a
     * #rrggbb color. A future case (e.g. Type, which would make Theme::$type's
     * loaded color paintable) reddens this arm — colorFor's non-exhaustive
     * match throws UnhandledMatchError on an unmapped case — until a routing
     * branch ships and the inertness pin flips.
     */
    public function testColorForCoversEveryTokenKindCase(): void
    {
        $h = new CodeHighlighter(
            foreground: '#111111',
            keyword:    '#222222',
            string:     '#333333',
            number:     '#444444',
            comment:    '#555555',
        );
        $cases = TokenKind::cases();
        $this->assertNotEmpty($cases, 'TokenKind must expose its cases for this arm to reflect');
        foreach ($cases as $case) {
            $this->assertMatchesRegularExpression(
                '/^#[0-9a-fA-F]{6}$/',
                $h->colorFor($case),
                "colorFor() must map every TokenKind case to a #rrggbb color (uncovered: {$case->name})",
            );
        }
    }

    public function testPlainSpansAreEmittedVerbatim(): void
    {
        // Whitespace/operators between tokens are Plain — never SGR-wrapped.
        $out = (new CodeHighlighter())->highlight('   ', 'php');
        $this->assertSame('   ', $out);
        $this->assertStringNotContainsString("\x1b", $out);
    }

    public function testUnknownLanguageReturnsInputByteIdentical(): void
    {
        // Opt-in: an unrecognised language tokenises to one Plain span, so the
        // input round-trips unchanged with no ANSI added.
        $code = "just some prose\nwith two lines";
        $out = (new CodeHighlighter())->highlight($code, 'text');
        $this->assertSame($code, $out);
    }

    public function testConcatenatedTextReproducesOriginal(): void
    {
        // Stripping the added SGR must recover the source byte-for-byte.
        $code = "if (x) {\n    return 1; // done\n}";
        $out = (new CodeHighlighter())->highlight($code, 'php');
        $stripped = preg_replace('/\x1b\[[0-9;]*m/', '', $out);
        $this->assertSame($code, $stripped);
    }

    public function testMultiLineCommentColouredOnEveryLine(): void
    {
        // Block comment spans lines; each line must re-open the colour so the
        // per-line SvgRenderer ANSI parse keeps it.
        $out = (new CodeHighlighter())->highlight("/* a\nb */", 'php');
        $lines = explode("\n", $out);
        foreach ($lines as $line) {
            $this->assertStringContainsString("\x1b[38;2;98;114;164m", $line);
        }
    }

    public function testHighlightFlowsThroughSvgRendererAsFill(): void
    {
        $theme = Theme::dracula();
        $svg = SvgRenderer::dracula()->withWindow(false)->render(
            CodeHighlighter::forTheme($theme)->highlight('return 0;', 'php'),
        );
        // Keyword pink surfaces as a <text fill> in the SVG.
        $this->assertStringContainsString('fill="#ff79c6"', $svg);
        $this->assertStringContainsString('return', $svg);
    }

    public function testUnhighlightedRenderIsUnchangedByOptInFeature(): void
    {
        // Plain (unknown-language) highlight output must render identically to
        // feeding the raw code straight to the renderer — proving the feature
        // does not disturb the default path.
        $code = 'plain untyped text';
        $renderer = SvgRenderer::dark()->withWindow(false);
        $viaHighlighter = $renderer->render((new CodeHighlighter())->highlight($code, 'text'));
        $direct = $renderer->render($code);
        $this->assertSame($direct, $viaHighlighter);
    }
    public function testForThemePicksLightAccentsOnLightThemes(): void
    {
        $h = CodeHighlighter::forTheme(Theme::light());
        $this->assertSame('#cf222e', $h->keyword);
        $this->assertSame('#0a3069', $h->string);
        $this->assertSame('#0550ae', $h->number);
        $this->assertSame('#6e7781', $h->comment);
    }

    public function testForThemeKeepsDraculaAccentsOnDarkThemes(): void
    {
        foreach ([Theme::dark(), Theme::dracula(), Theme::tokyoNight(), Theme::nord()] as $theme) {
            $h = CodeHighlighter::forTheme($theme);
            $this->assertSame('#ff79c6', $h->keyword);
            $this->assertSame('#f1fa8c', $h->string);
            $this->assertSame('#bd93f9', $h->number);
            $this->assertSame('#6272a4', $h->comment);
        }
    }

    public function testForThemePrefersImportedTokenSlots(): void
    {
        // an imported theme speaks for CODE. With slots set on a
        // light background, the theme's own hues must win and only the null
        // slot falls back to the GitHub-Light heuristic — the pre-split
        // forTheme() never looked at slots, reddening every leg here.
        $theme = new Theme(
            background:   '#ffffff',
            foreground:   '#000000',
            border:       '#dddddd',
            shadow:       'rgba(0, 0, 0, 0.1)',
            lineNumber:   '#888888',
            windowRed:    '#ff5f56',
            windowYellow: '#ffbd2e',
            windowGreen:  '#27c93f',
            keyword:      '#101010',
            string:       '#202020',
            comment:      '#404040',
        );

        $h = CodeHighlighter::forTheme($theme);
        $this->assertSame('#101010', $h->keyword);
        $this->assertSame('#202020', $h->string);
        $this->assertSame('#0550ae', $h->number, 'null slot falls back to the light heuristic');
        $this->assertSame('#404040', $h->comment);
    }

    /**
     * the memoised hex→SGR opener cache and the single-line
     * fast path must be transparent — same bytes on first call (cold cache),
     * second call (warm cache) and a virgin instance (separate cache).
     */
    public function testWrapMemoisationIsByteTransparent(): void
    {
        $code     = "<?php\nfunction f(): int { \$x = 'lit'; /* c\n\nm */ return 42; }\n";
        $h        = CodeHighlighter::forTheme(Theme::dark());
        $cold     = $h->highlight($code, 'php');
        $warm     = $h->highlight($code, 'php');
        $virgin   = CodeHighlighter::forTheme(Theme::dark())->highlight($code, 'php');

        self::assertSame($cold, $warm, 'warm cache must not shift a byte');
        self::assertSame($cold, $virgin, 'per-instance caches must agree');
        self::assertStringContainsString("\x1b[38;2;", $cold, 'the fixture must actually carry highlighted tokens');
    }

    /**
     * wrap() fast path, fragment loop and the invalid-colour
     * sentinel pinned directly (same Closure::bind genre as the PngRenderer
     * palette pins). Expected bytes are the formula, not a second execution
     * of the code under test: single-line = open+text+reset; multi-line
     * wraps every non-empty fragment and leaves empty ones bare; a
     * non-hex colour echoes the text unwrapped; and a warm cache call is
     * byte-identical to the cold one.
     */
    public function testWrapFastPathFragmentLoopAndSentinel(): void
    {
        $h     = CodeHighlighter::forTheme(Theme::dark());
        $wrap  = \Closure::bind(
            fn(string $hex, string $text): string => $this->wrap($hex, $text),
            $h,
            CodeHighlighter::class,
        );
        $open  = "\x1b[38;2;255;121;198m"; // #ff79c6 — dracula pink
        $reset = "\x1b[0m";

        self::assertSame($open . 'a' . $reset, $wrap('#ff79c6', 'a'), 'single-line fast path');
        self::assertSame($open . 'a' . $reset . "\n\n" . $open . 'b' . $reset, $wrap('#ff79c6', "a\n\nb"), 'empty fragments stay bare');
        self::assertSame($open . 'a' . $reset, $wrap('#ff79c6', 'a'), 'warm cache is byte-transparent');
        self::assertSame('nope', $wrap('banana', 'nope'), 'invalid colour echoes the text unwrapped');
    }
}
