<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;
use SugarCraft\Style\Style;
use PHPUnit\Framework\TestCase;

final class RendererTest extends TestCase
{
    private function plain(): Renderer
    {
        return new Renderer(Theme::plain());
    }

    public function testHeading1Plain(): void
    {
        $this->assertSame('# Hello', $this->plain()->render("# Hello"));
    }

    public function testHeading6Plain(): void
    {
        $this->assertSame('###### deep', $this->plain()->render("###### deep"));
    }

    public function testParagraphPlain(): void
    {
        $this->assertSame('hello world', $this->plain()->render('hello world'));
    }

    public function testStrongAndEmphasisPlain(): void
    {
        $this->assertSame(
            'a bold and italic text',
            $this->plain()->render('a **bold** and *italic* text'),
        );
    }

    public function testInlineCodePlain(): void
    {
        $this->assertSame(
            'use foo() to call',
            $this->plain()->render('use `foo()` to call'),
        );
    }

    public function testFencedCodeBlockPlain(): void
    {
        $md  = "```\nphp -v\nphp -m\n```";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('php -v', $out);
        $this->assertStringContainsString('php -m', $out);
    }

    public function testBulletedListPlain(): void
    {
        $md = "- one\n- two\n- three";
        $expected = "• one\n• two\n• three";
        $this->assertSame($expected, $this->plain()->render($md));
    }

    public function testOrderedListPlain(): void
    {
        $md = "1. one\n2. two\n3. three";
        $expected = "1. one\n2. two\n3. three";
        $this->assertSame($expected, $this->plain()->render($md));
    }

    public function testLinkPlain(): void
    {
        // Plain theme + hyperlinks disabled → byte-exact "text (url)".
        $this->assertSame(
            'site (https://example.com)',
            $this->plain()->withHyperlinks(false)->render('[site](https://example.com)'),
        );
    }

    public function testLinkOsc8WrapsClickable(): void
    {
        $out = $this->plain()->render('[site](https://example.com)');
        // OSC 8 envelope plus a visible (url) fallback for terminals
        // without OSC 8 support.
        $this->assertStringContainsString("\x1b]8;;https://example.com\x1b\\site\x1b]8;;\x1b\\", $out);
        $this->assertStringContainsString('(https://example.com)', $out);
    }

    public function testBlockquotePlain(): void
    {
        $out = $this->plain()->render("> hello\n> world");
        $this->assertSame("▎ hello\n▎ world", $out);
    }

    public function testHorizontalRule(): void
    {
        $out = $this->plain()->render("---");
        $this->assertSame(str_repeat('─', 40), $out);
    }

    // ---- ANSI theme assertions: not pixel-exact, just confirm SGR ----

    public function testAnsiThemeWrapsHeadingsInSgr(): void
    {
        $out = (new Renderer())->render('# Hello');
        $this->assertStringContainsString('Hello', $out);
        $this->assertStringContainsString("\x1b[", $out);
    }

    public function testAnsiThemeWrapsCode(): void
    {
        $out = (new Renderer())->render('use `foo()`');
        $this->assertStringContainsString('foo()', $out);
        $this->assertStringContainsString("\x1b[", $out);
    }

    public function testWithThemeReturnsNewInstance(): void
    {
        $a = new Renderer(Theme::ansi());
        $b = $a->withTheme(Theme::plain());
        $this->assertNotSame($a, $b);
        $this->assertSame('plain', $b->render('plain'));
    }

    public function testWithSanitizeReturnsNewInstance(): void
    {
        $a = new Renderer(Theme::plain());
        $b = $a->withSanitize(true);
        $c = $a->withSanitize(false);

        $this->assertNotSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertNotSame($b, $c);
    }

    public function testRenderTrimsTrailingNewlines(): void
    {
        // Two paragraphs separated by a blank line; renderer joins with
        // "\n\n" but final result has no trailing blank lines.
        $out = $this->plain()->render("one\n\ntwo");
        $this->assertSame("one\n\ntwo", $out);
    }

    public function testBlockquoteTerminatedDocumentEndsInPaddingSpaces(): void
    {
        // Trailing-newline law pin: the guarantee binds "\n" only. A
        // multi-line blockquote's rectangle padding survives to the very
        // last byte, so a consumer that drops its defensive rtrim on the
        // strength of the law must not expect a space-free tail either —
        // this pin and the docblock's narrower claim move together.
        $out = (new Renderer())->render("> quoted\n> more");
        $this->assertSame('  ', substr($out, -2), 'blockquote tail keeps its padding spaces');
        $this->assertNotSame(rtrim($out), $out, 'rtrim here would shave real output bytes');
        $this->assertNotSame("\n", substr($out, -1), 'the newline half of the law still binds');
    }

    public function testHardBreakTerminatedDocumentEndsInSpaces(): void
    {
        // Same law boundary, second shape the reviewer named: a
        // CommonMark hard break leaves its space run at document end.
        $out = (new Renderer())->render("first line  \nsecond");
        $this->assertSame('    ', substr($out, -4), 'hard-break run leaves trailing spaces at document end');
        $this->assertNotSame(rtrim($out), $out, 'rtrim here would shave real output bytes');
        $this->assertNotSame("\n", substr($out, -1), 'the newline half of the law still binds');
    }

    public function testRenderNeverEndsInTrailingNewline(): void
    {
        // The positive half of the law, across shapes and both
        // whitespace-tail classes: no document ever ends in "\n".
        $shapes = [
            '',
            "\n\n\n",
            "# H\n\ntext\n\n\n\n",
            "> quoted\n> more\n",
            "first line  \nsecond",
            "- a\n- b\n",
            "```\nx\n```\n",
            "| a |\n|---|\n| 1 |\n",
        ];
        foreach ($shapes as $md) {
            $out = (new Renderer())->render($md);
            $this->assertNotSame("\n", substr($out, -1), 'render() ended in "\n" for ' . json_encode($md));
        }
    }

    public function testNestedBulletedListIndents(): void
    {
        $md = "- parent\n  - child\n  - sibling\n- top";
        $out = $this->plain()->render($md);
        $expected = "• parent\n  • child\n  • sibling\n• top";
        $this->assertSame($expected, $out);
    }

    public function testNestedOrderedInsideBulletedIndents(): void
    {
        $md = "- parent\n  1. one\n  2. two";
        $out = $this->plain()->render($md);
        $expected = "• parent\n  1. one\n  2. two";
        $this->assertSame($expected, $out);
    }

    public function testOrderedNestedInsideOrderedAlignsToMarkerWidth(): void
    {
        // The outer marker "1." is 2 cells, so the nested "1." starts at
        // column 3 (one space + marker width).
        $md = "1. parent\n   1. child\n   2. sibling\n2. next";
        $out = $this->plain()->render($md);
        $expected = "1. parent\n   1. child\n   2. sibling\n2. next";
        $this->assertSame($expected, $out);
    }

    public function testMultiLineParagraphInListItemKeepsIndent(): void
    {
        // CommonMark turns a soft line-break inside a list-item paragraph
        // into a single newline; the renderer must indent continuation
        // lines so they line up under the first character of the body.
        $md = "- first line\n  second line";
        $out = $this->plain()->render($md);
        $this->assertSame("• first line\n  second line", $out);
    }

    // ---- GFM tables -----------------------------------------------------

    public function testRendersGfmTable(): void
    {
        $md = <<<MD
| Name  | Age |
| ----- | --- |
| Alice | 30  |
| Bob   | 25  |
MD;
        $out = $this->plain()->render($md);
        // SugarCraft\Style\Table\Table renders with a rounded border.
        $this->assertStringContainsString('Name',  $out);
        $this->assertStringContainsString('Alice', $out);
        $this->assertStringContainsString('Bob',   $out);
        $this->assertStringContainsString('╭', $out);
        $this->assertStringContainsString('╯', $out);
    }

    public function testTableWithoutHeaderRendersBodyOnly(): void
    {
        // GFM requires a header row, so this is contrived. Verify we at
        // least don't crash on a single-row table.
        $md = "| a | b |\n|---|---|\n| 1 | 2 |";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('1', $out);
    }

    // ---- task lists ----------------------------------------------------

    public function testTaskListRendersCheckGlyphs(): void
    {
        $md = "- [x] done\n- [ ] todo\n- [X] also done";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('☑ done',       $out);
        $this->assertStringContainsString('☐ todo',       $out);
        $this->assertStringContainsString('☑ also done',  $out);
    }

    public function testStrikethroughRenders(): void
    {
        $r = $this->plain()->withHyperlinks(false);
        $out = $r->render('one ~~two~~ three');
        // In plain mode the strike style is also a no-op (no SGR), so
        // we just verify the inner text survives — it shouldn't be
        // dropped on the floor like the pre-fix behaviour.
        $this->assertStringContainsString('two', $out);
        $this->assertStringContainsString('one ', $out);
        $this->assertStringContainsString(' three', $out);
    }

    public function testStrikethroughEmitsSgrInAnsiTheme(): void
    {
        $r = (new \SugarCraft\Markdown\Renderer(\SugarCraft\Markdown\Theme::ansi()))
            ->withHyperlinks(false);
        $out = $r->render('a ~~b~~ c');
        $this->assertStringContainsString("\x1b[9m", $out); // SGR 9 = strikethrough
    }

    public function testWordWrapBreaksLongParagraph(): void
    {
        $md = 'one two three four five six seven eight nine';
        $out = $this->plain()->withWordWrap(15)->render($md);
        // Each line should be <= 15 visible cells.
        foreach (explode("\n", $out) as $line) {
            $this->assertLessThanOrEqual(15, \SugarCraft\Core\Util\Width::string($line));
        }
        $this->assertGreaterThan(1, substr_count($out, "\n"));
    }

    public function testWordWrapHonoursBlockquote(): void
    {
        $md = "> one two three four five six seven eight";
        $out = $this->plain()->withWordWrap(15)->render($md);
        // Blockquote prefix '▎ ' eats 2 cells; each rendered line should
        // still respect the 15-cell budget overall.
        foreach (explode("\n", $out) as $line) {
            $this->assertLessThanOrEqual(15, \SugarCraft\Core\Util\Width::string($line));
        }
    }

    public function testThemeDarkPreset(): void
    {
        $t = \SugarCraft\Markdown\Theme::dark();
        $this->assertNotNull($t->strike);
        $this->assertNotNull($t->linkText);
    }

    public function testThemeLightPreset(): void
    {
        $t = \SugarCraft\Markdown\Theme::light();
        $this->assertNotNull($t->strike);
    }

    public function testThemeDraculaPreset(): void
    {
        $t = \SugarCraft\Markdown\Theme::dracula();
        $this->assertNotNull($t->strike);
    }

    public function testThemeTokyoNightPreset(): void
    {
        $t = \SugarCraft\Markdown\Theme::tokyoNight();
        $this->assertNotNull($t->strike);
    }

    public function testThemePinkPreset(): void
    {
        $t = \SugarCraft\Markdown\Theme::pink();
        $this->assertNotNull($t->strike);
    }

    public function testThemeNottyIsPlain(): void
    {
        $r = (new \SugarCraft\Markdown\Renderer(\SugarCraft\Markdown\Theme::notty()))
            ->withHyperlinks(false);
        $out = $r->render('# Hello');
        $this->assertSame('# Hello', $out);
    }

    public function testHtmlBlockRendersLiteral(): void
    {
        $md = "<div class=\"x\">hi</div>\n\nafter";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('<div class="x">hi</div>', $out);
        $this->assertStringContainsString('after', $out);
    }

    public function testImageHasAltAndUrl(): void
    {
        $out = $this->plain()->render('![alt text](http://x/y.png)');
        $this->assertStringContainsString('alt text', $out);
        $this->assertStringContainsString('(http://x/y.png)', $out);
    }

    public function testWithBaseURLPrefixesRelativeLinks(): void
    {
        $out = $this->plain()
            ->withBaseURL('https://example.com/docs')
            ->withHyperlinks(false)
            ->render('[home](readme.md)');
        $this->assertStringContainsString('(https://example.com/docs/readme.md)', $out);
    }

    public function testWithBaseURLLeavesAbsoluteLinksAlone(): void
    {
        $out = $this->plain()
            ->withBaseURL('https://example.com/')
            ->withHyperlinks(false)
            ->render('[gh](https://github.com/x/y)');
        $this->assertStringContainsString('(https://github.com/x/y)', $out);
        $this->assertStringNotContainsString('example.com', $out);
    }

    public function testWithBaseURLPrefixesImages(): void
    {
        $out = $this->plain()
            ->withBaseURL('https://cdn.example.com/')
            ->render('![logo](logo.png)');
        $this->assertStringContainsString('(https://cdn.example.com/logo.png)', $out);
    }

    /**
     * Protocol-relative URL (//host/path) should pass through unchanged
     * and be visible in the (url) suffix with hyperlinks disabled.
     */
    public function testProtocolRelativeUrlPassesThrough(): void
    {
        $out = $this->plain()
            ->withHyperlinks(false)
            ->render('[link](//example.com/path)');
        $this->assertStringContainsString('(//example.com/path)', $out);
    }

    /**
     * Fragment-only URL (#frag) should pass through unchanged and be
     * visible in the (url) suffix with hyperlinks disabled.
     */
    public function testFragmentOnlyUrlPassesThrough(): void
    {
        $out = $this->plain()
            ->withHyperlinks(false)
            ->render('[link](#section)');
        $this->assertStringContainsString('(#section)', $out);
    }

    public function testWithTableWrapWrapsCells(): void
    {
        $md  = "| h |\n|---|\n| this is a long cell that should wrap |\n";
        $unwrapped = $this->plain()->render($md);
        $wrapped = $this->plain()
            ->withWordWrap(15)
            ->withTableWrap(true)
            ->render($md);
        // Wrapped output must contain at least one extra newline that
        // unwrapped doesn't, since the cell body now spans multiple
        // visible lines.
        $this->assertGreaterThan(
            substr_count($unwrapped, "\n"),
            substr_count($wrapped, "\n"),
        );
    }

    public function testWithInlineTableLinksOff(): void
    {
        $md = "| col |\n|-----|\n| [home](https://example.com/) |\n";
        $out = $this->plain()
            ->withInlineTableLinks(false)
            ->withHyperlinks(false)
            ->render($md);
        $this->assertStringNotContainsString('(https://example.com/)', $out);
        $this->assertStringContainsString('home', $out);
    }

    public function testWithInlineTableLinksOnByDefault(): void
    {
        $md = "| col |\n|-----|\n| [home](https://example.com/) |\n";
        $out = $this->plain()
            ->withHyperlinks(false)
            ->render($md);
        $this->assertStringContainsString('(https://example.com/)', $out);
    }

    public function testWithPreservedNewLines(): void
    {
        $md = "first\n\n\n\n\nlast";
        $out = $this->plain()
            ->withPreservedNewLines(true)
            ->render($md);
        // Four blank lines in the source stay four blank lines.
        $this->assertSame("first\n\n\n\n\nlast", $out);
    }

    public function testPreservedNewLinesOffByDefault(): void
    {
        $md = "first\n\n\n\n\nlast";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('first', $out);
        $this->assertStringContainsString('last',  $out);
    }

    private function withTheme(Theme $t): Renderer
    {
        return new Renderer($t);
    }

    public function testCustomTaskGlyphs(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            taskTickedGlyph: '[x]', taskUntickedGlyph: '[ ]',
        );
        $out = $this->withTheme($custom)->render("- [x] done\n- [ ] todo");
        $this->assertStringContainsString('[x] done', $out);
        $this->assertStringContainsString('[ ] todo', $out);
    }

    public function testCustomHorizontalRule(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            horizontalRuleGlyph: '=', horizontalRuleLength: 8,
        );
        $out = $this->withTheme($custom)->render("---");
        $this->assertStringContainsString('========', $out);
        $this->assertStringNotContainsString('─', $out);
    }

    public function testDocumentMarginAndIndent(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            documentMargin: 2, documentIndent: 3,
        );
        $out = $this->withTheme($custom)->render('hello');
        // 2 leading newlines (margin) + 3-space indent on the body line.
        $this->assertStringStartsWith("\n\n   hello", $out);
        $this->assertStringEndsWith("\n\n", $out);
    }

    public function testListLevelIndentOverridesBulletWidth(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            listLevelIndent: 6,
        );
        $out = $this->withTheme($custom)->render("- one\n  continuation");
        // The continuation should be indented 6 spaces (overriding the
        // default bullet+space width of 2).
        $this->assertStringContainsString('      continuation', $out);
    }

    // ---- Golden fixture tests -----------------------------------------------

    public function testNestedBlockquoteGolden(): void
    {
        $md = file_get_contents(__DIR__ . '/fixtures/nested_blockquote.md');
        $goldenFile = __DIR__ . '/fixtures/nested_blockquote.golden';
        $this->assertStringEqualsFile($goldenFile, $this->plain()->render($md));
    }

    public function testNestedListGolden(): void
    {
        $md = file_get_contents(__DIR__ . '/fixtures/nested_list.md');
        $goldenFile = __DIR__ . '/fixtures/nested_list.golden';
        $this->assertStringEqualsFile($goldenFile, $this->plain()->render($md));
    }

    public function testQuoteWithListGolden(): void
    {
        $md = file_get_contents(__DIR__ . '/fixtures/quote_with_list.md');
        $goldenFile = __DIR__ . '/fixtures/quote_with_list.golden';
        $this->assertStringEqualsFile($goldenFile, $this->plain()->render($md));
    }

    public function testInlineHtmlRenders(): void
    {
        $r = $this->plain();
        $this->assertSame("<b>bold</b>", $r->render("<b>bold</b>"));
    }

    public function testInlineHtmlSpanWithEmphasis(): void
    {
        $r = $this->plain();
        $this->assertSame("<em>italic</em>", $r->render("<em>italic</em>"));
    }

    public function testTextRenderingWithNullThemeText(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            text: null,
        );
        $r = new Renderer($custom);
        // When theme->text is null, literal text passes through unchanged.
        $this->assertSame("plain text", $r->render("plain text"));
    }

    public function testTextRenderingWithPlainThemeText(): void
    {
        // When theme->text renders 'x' unchanged (plain), literal passes through.
        $r = $this->plain();
        $this->assertSame("hello world", $r->render("hello world"));
    }

    public function testStrikeWithNullThemeStrike(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            strike: null,
        );
        $r = new Renderer($custom);
        $out = $r->withHyperlinks(false)->render('a ~~b~~ c');
        // When strike is null, Style::new()->strikethrough() is used as fallback.
        $this->assertStringContainsString('b', $out);
    }

    public function testApplyCaseUpper(): void
    {
        $r = $this->plain();
        $out = $r->render('# hello world');
        // The heading uses upper case when theme headingCase is set.
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            headingCase: 'upper',
        );
        $r2 = new Renderer($custom);
        $out = $r2->render('# hello');
        $this->assertStringContainsString('HELLO', $out);
    }

    public function testApplyCaseLower(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            headingCase: 'lower',
        );
        $r = new Renderer($custom);
        $out = $r->render('# HELLO');
        $this->assertStringContainsString('hello', $out);
    }

    public function testApplyCaseTitle(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            headingCase: 'title',
        );
        $r = new Renderer($custom);
        $out = $r->render('# hello world');
        $this->assertStringContainsString('Hello World', $out);
    }

    public function testApplyCaseUnknownFallsBackToIdentity(): void
    {
        // Unknown headingCase value should pass through unchanged.
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            headingCase: 'unknown-nonsense',
        );
        $r = new Renderer($custom);
        $out = $r->render('# Hello World');
        // Must not transform to any case variant.
        $this->assertStringContainsString('Hello World', $out);
        $this->assertStringNotContainsString('hello world', $out);
        $this->assertStringNotContainsString('HELLO WORLD', $out);
    }

    public function testResolveUrlFragmentOnly(): void
    {
        $out = $this->plain()
            ->withBaseURL('https://example.com/')
            ->withHyperlinks(false)
            ->render('[jump](#section)');
        // Fragment-only URLs should pass through unchanged (not prefixed).
        $this->assertStringContainsString('(#section)', $out);
        $this->assertStringNotContainsString('example.com', $out);
    }

    public function testFromEnvironment(): void
    {
        // Test that fromEnvironment creates a renderer without throwing.
        $r = Renderer::fromEnvironment();
        $this->assertInstanceOf(Renderer::class, $r);
    }

    public function testRenderMarkdownStatic(): void
    {
        $out = Renderer::renderMarkdown('# Hello');
        $this->assertStringContainsString('Hello', $out);
    }

    public function testImageTextFallback(): void
    {
        // When theme->imageText is null but image is set, image style is used for alt text.
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            image: $base->image,
            imageText: null,
        );
        $r = new Renderer($custom);
        $out = $r->render('![alt text](http://x/y.png)');
        $this->assertStringContainsString('alt text', $out);
    }

    public function testImageWithImageTextSet(): void
    {
        // When theme->imageText is set, it should be used instead of image style.
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            image: Style::new()->dim(),
            imageText: Style::new()->bold(),
        );
        $r = new Renderer($custom);
        $out = $r->render('![alt text](http://x/y.png)');
        $this->assertStringContainsString('alt text', $out);
    }

    public function testExpandEmojiShortcodes(): void
    {
        $out = $this->plain()
            ->withEmoji(true)
            ->render(':smile: hello');
        $this->assertStringContainsString('😄', $out);
    }

    public function testExpandEmojiUnknownShortcodePassesThrough(): void
    {
        $out = $this->plain()
            ->withEmoji(true)
            ->render(':unknown: hello');
        $this->assertStringContainsString(':unknown:', $out);
    }

    public function testDocumentBlockPrefixAndSuffix(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            documentBlockPrefix: '[',
            documentBlockSuffix: ']',
        );
        $r = new Renderer($custom);
        $out = $r->render('hello');
        $this->assertStringStartsWith('[', $out);
        $this->assertStringEndsWith(']', $out);
    }

    public function testTableWithCellStyleNull(): void
    {
        // When theme cell style is null, cells render without extra styling.
        $md = "| h |\n|---|\n| cell |\n";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('cell', $out);
    }

    public function testFencedCodeWithLanguageHint(): void
    {
        $md = "```php\necho 'hi';\n```";
        $out = $this->plain()->render($md);
        $this->assertStringContainsString('echo', $out);
    }

    public function testLinkWithTextSameAsUrl(): void
    {
        // When link text equals URL, just show URL styled.
        $out = $this->plain()
            ->withHyperlinks(false)
            ->render('https://example.com');
        $this->assertStringContainsString('https://example.com', $out);
    }

    public function testAutolinkUsesAutolinkSlot(): void
    {
        // Build a theme where autolink differs visibly from link.
        $plainTheme = Theme::plain();
        // Create a bold style (not a no-op) for autolink.
        $boldStyle = $plainTheme->bold->bold();
        // Link uses underline, autolink uses bold.
        $underlineLink = $plainTheme->link->underline();
        $autolinkTheme = new Theme(
            heading1: $plainTheme->heading1, heading2: $plainTheme->heading2,
            heading3: $plainTheme->heading3, heading4: $plainTheme->heading4,
            heading5: $plainTheme->heading5, heading6: $plainTheme->heading6,
            paragraph: $plainTheme->paragraph, bold: $boldStyle,
            italic: $plainTheme->italic, code: $plainTheme->code,
            codeBlock: $plainTheme->codeBlock,
            link: $underlineLink,
            autolink: $boldStyle,
            blockquote: $plainTheme->blockquote, listMarker: $plainTheme->listMarker,
            rule: $plainTheme->rule,
        );
        $out = (new Renderer($autolinkTheme))
            ->withHyperlinks(false)
            ->render('https://example.com');
        // Autolink should use bold style (not link's underline).
        $this->assertStringContainsString("\x1b[1m", $out); // bold SGR
        $this->assertStringNotContainsString("\x1b[4m", $out); // no underline
    }

    public function testAutolinkFallsBackToLinkWhenAutolinkNotSet(): void
    {
        // When autolink is not explicitly set (null), bare URL uses link style.
        // NOTE: we cannot actually pass null to constructor; Theme constructor
        // requires Style instances. Instead test that the explicit link style
        // is used when autolink===link (plain theme uses same no-op for both).
        $out = $this->plain()
            ->withHyperlinks(false)
            ->render('https://example.com');
        $this->assertStringContainsString('https://example.com', $out);
    }

    public function testHeadingWithSuffix(): void
    {
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            headingSuffix: ' ·',
        );
        $r = new Renderer($custom);
        $out = $r->render('# Hello');
        $this->assertStringContainsString('Hello', $out);
    }

    public function testHeadingPrefixGenerated(): void
    {
        // When headingPrefix is null, renderer generates it from '#' chars.
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            headingPrefix: null,
        );
        $r = new Renderer($custom);
        $out = $r->render('## Hello');
        $this->assertStringContainsString('Hello', $out);
    }

    public function testImageWithEmptyAltShowsPlaceholder(): void
    {
        // When alt text is empty, render "[image]" placeholder.
        $out = $this->plain()->render('![](http://x/y.png)');
        $this->assertStringContainsString('[image]', $out);
    }

    public function testTableHeaderStyleNull(): void
    {
        // When tableHeader style is null, cell content passes through.
        $base = Theme::plain();
        $custom = new Theme(
            heading1: $base->heading1, heading2: $base->heading2, heading3: $base->heading3,
            heading4: $base->heading4, heading5: $base->heading5, heading6: $base->heading6,
            paragraph: $base->paragraph, bold: $base->bold, italic: $base->italic,
            code: $base->code, codeBlock: $base->codeBlock, link: $base->link,
            blockquote: $base->blockquote, listMarker: $base->listMarker, rule: $base->rule,
            tableHeader: null,
            tableCell: null,
        );
        $r = new Renderer($custom);
        $md = "| Name |\n| --- |\n| Bob |\n";
        $out = $r->render($md);
        $this->assertStringContainsString('Name', $out);
        $this->assertStringContainsString('Bob', $out);
    }

    public function testPreservedNewLinesWithExactlyThreeNewlines(): void
    {
        // Exactly 3 newlines = 2 blank lines, should be preserved.
        $md = "first\n\n\nlast";
        $out = $this->plain()
            ->withPreservedNewLines(true)
            ->render($md);
        $this->assertSame("first\n\n\nlast", $out);
    }

    public function testTableSeparatorGlyphsOverride(): void
    {
        // Custom separator glyphs should appear in table output.
        $plain = Theme::plain();
        $theme = new Theme(
            heading1: $plain->heading1, heading2: $plain->heading2, heading3: $plain->heading3,
            heading4: $plain->heading4, heading5: $plain->heading5, heading6: $plain->heading6,
            paragraph: $plain->paragraph, bold: $plain->bold, italic: $plain->italic,
            code: $plain->code, codeBlock: $plain->codeBlock, link: $plain->link,
            blockquote: $plain->blockquote, listMarker: $plain->listMarker, rule: $plain->rule,
            tableColumnSeparator: '!',
            tableRowSeparator: '#',
            tableCenterSeparator: '@',
        );
        $md = "| A | B |\n| --- | --- |\n| 1 | 2 |\n";
        $out = (new Renderer($theme))->render($md);
        // Custom separator glyphs should appear in the table border.
        $this->assertStringContainsString('!', $out);  // column separator
        $this->assertStringContainsString('#', $out);  // row separator
        $this->assertStringContainsString('@', $out);  // center intersection
    }

    public function testDefinitionListRenders(): void
    {
        // Definition list: Term followed by : description renders with styling.
        $plain = Theme::plain();
        $boldStyle = $plain->bold->bold();
        $italicStyle = $plain->italic->italic();
        $theme = new Theme(
            heading1: $plain->heading1, heading2: $plain->heading2, heading3: $plain->heading3,
            heading4: $plain->heading4, heading5: $plain->heading5, heading6: $plain->heading6,
            paragraph: $plain->paragraph, bold: $boldStyle, italic: $italicStyle,
            code: $plain->code, codeBlock: $plain->codeBlock, link: $plain->link,
            blockquote: $plain->blockquote, listMarker: $plain->listMarker, rule: $plain->rule,
            definitionTerm: $boldStyle,
            definitionDescription: $italicStyle,
        );
        // Markdown: Term on one line, description on next with leading : or ~
        $md = "Term\n: A definition of the term.\n";
        $out = (new Renderer($theme))->render($md);
        $this->assertStringContainsString('Term', $out);
        $this->assertStringContainsString('definition', $out);
    }

    public function testDefinitionListWithNullStylesRenders(): void
    {
        // When definitionTerm/definitionDescription are null, falls back to plain.
        $plain = Theme::plain();
        // plain theme has definitionTerm and definitionDescription as Style::new() (plain).
        $out = $this->plain()->render("Term\n: A definition.\n");
        $this->assertStringContainsString('Term', $out);
        $this->assertStringContainsString('definition', $out);
    }

    public function testTheOptionPropertiesReadBackTheEffectiveValues(): void
    {
        // SM-S12: builders are one-way (they return a new instance); until
        // the options were public there was no way to ask a Renderer what
        // it would actually do. Reading back must equal the constructor
        // input INCLUDING its normalisation, and survive the builder chain.
        $bare = new Renderer();
        self::assertNull($bare->wrapWidth);
        self::assertTrue($bare->emitHyperlinks);
        self::assertNull($bare->baseUrl);
        self::assertFalse($bare->tableWrap);
        self::assertTrue($bare->inlineTableLinks);
        self::assertFalse($bare->tableColumnBudget);
        self::assertFalse($bare->fenceColumnBudget);
        self::assertFalse($bare->preservedNewLines);
        self::assertFalse($bare->expandEmoji);
        self::assertTrue($bare->sanitize);

        $full = new Renderer(
            wrapWidth: 72,
            emitHyperlinks: false,
            baseUrl: 'https://example.test/',
            tableWrap: true,
            inlineTableLinks: false,
            tableColumnBudget: true,
            preservedNewLines: true,
            expandEmoji: true,
            sanitize: false,
            fenceColumnBudget: true,
        );
        self::assertSame(72, $full->wrapWidth);
        self::assertFalse($full->emitHyperlinks);
        self::assertSame('https://example.test/', $full->baseUrl);
        self::assertTrue($full->tableWrap);
        self::assertFalse($full->inlineTableLinks);
        self::assertTrue($full->tableColumnBudget);
        self::assertTrue($full->fenceColumnBudget);
        self::assertTrue($full->preservedNewLines);
        self::assertTrue($full->expandEmoji);
        self::assertFalse($full->sanitize);
        self::assertTrue($full->defersStreaming(), 'preservedNewLines reads through to the stream law');

        // SM-S50 covers the refusal door; positive widths pass straight through.
        self::assertSame(1, (new Renderer(wrapWidth: 1))->wrapWidth);

        // Builders rebuild through the same gate; the readback follows.
        $chained = $bare->withWordWrap(80)->withHyperlinks(false)->withSanitize(false);
        self::assertSame(80, $chained->wrapWidth);
        self::assertNull($bare->wrapWidth, 'the source instance is untouched');
        self::assertFalse($chained->emitHyperlinks);
        self::assertFalse($chained->sanitize);
    }

    public function testANonPositiveWidthIsRefusedAtBothDoors(): void
    {
        // SM-S50: 'off' has a name — null. A zero or negative column count
        // is a bug at the call site, and the house law is to halt there
        // loudly, not normalise it into silence.
        foreach ([0, -1, -120] as $bad) {
            try {
                new Renderer(wrapWidth: $bad);
                self::fail("the constructor accepted width $bad");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('positive column count', $e->getMessage());
                self::assertStringContainsString((string) $bad, $e->getMessage());
            }
            try {
                (new Renderer())->withWordWrap($bad);
                self::fail("withWordWrap accepted width $bad");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('positive column count', $e->getMessage());
            }
        }
    }
}
