<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests\Style;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Markdown\Render\BlockKind;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Style\StyleCascade;
use SugarCraft\Markdown\Style\StyleSheet;
use SugarCraft\Style\Style;

/**
 * The renderer's style-cascade memo (sugar-markdown-007).
 *
 * Every block render used to resolve `StyleSheet::for()` and then merge the
 * answer onto the parent style — one fresh ~40-field `Style` (plus the
 * closure `Style::inherit()` builds) per block, 57,101 of them for a 2 MB
 * mixed document, almost all of them the identical answer for the identical
 * inputs. The memo collapses that to one entry per (blockKind, depth): the
 * block path costs 5 merges on that document, and the other 15,573 of the
 * 72,674 total are per-span merges in `SyntaxHighlighter::renderSpans()`
 * (src/SyntaxHighlighter.php:118), outside this memo's reach.
 *
 * What these pins hold: the memo must be invisible (byte-identical output,
 * and every stored answer rendering like a freshly computed merge), it must
 * not outlive the sheet it was built against, and it must stay bounded
 * however long the document is — otherwise it would only trade the
 * allocations for a leak. The one-base-sheet-per-session half of the same
 * fix predates this file and is pinned by
 * {@see \SugarCraft\Markdown\Tests\RendererCachedTest}.
 */
final class StyleCascadeMemoTest extends TestCase
{
    private static function rendererProp(string $name): ReflectionProperty
    {
        return new ReflectionProperty(Renderer::class, $name);
    }

    /** BlockKind is a pure enum, so the memo key's name half resolves by roster. */
    private static function kindNamed(string $name): BlockKind
    {
        foreach (BlockKind::cases() as $kind) {
            if ($kind->name === $name) {
                return $kind;
            }
        }

        $this->fail('unknown block kind in the memo key: ' . $name);
    }

    public function testTheBaseSheetIsHandedOutOncePerSession(): void
    {
        // The build-count half of the acceptance: `base()` stores its sheet,
        // so a hundred calls cannot have built a hundred sheets.
        $first = StyleSheet::base();
        for ($i = 0; $i < 100; $i++) {
            $this->assertSame($first, StyleSheet::base());
        }

        $this->assertContains($first, (new ReflectionProperty(StyleSheet::class, 'base'))->getValue());
    }

    public function testARepeatedLookupOnOneSheetHandsBackTheSameStyleObject(): void
    {
        $sheet = StyleSheet::base();

        $this->assertSame($sheet->for(BlockKind::Paragraph, 0), $sheet->for(BlockKind::Paragraph, 0));
        // The depth that falls through to an ancestor is memoized too: that
        // walk is what the memo replaces, and its miss path allocates.
        $this->assertSame($sheet->for(BlockKind::Paragraph, 7), $sheet->for(BlockKind::Paragraph, 7));

        // The key carries the kind, so two kinds that resolve to different
        // styles never share a memo slot. (The BASE sheet seeds every kind
        // with one and the same neutral Style, so it cannot show this.)
        $styled = StyleSheet::base()
            ->withBlockKind(BlockKind::Paragraph, Style::new()->bold())
            ->withBlockKind(BlockKind::Heading, Style::new()->italic());
        $this->assertNotSame($styled->for(BlockKind::Paragraph, 7), $styled->for(BlockKind::Heading, 7));
        $this->assertTrue($styled->for(BlockKind::Paragraph, 7)->isBold());
        $this->assertTrue($styled->for(BlockKind::Heading, 7)->isItalic());
    }

    public function testAnOverrideStartsItsOwnMemo(): void
    {
        $sheet = StyleSheet::base()->withBlockKind(BlockKind::Paragraph, Style::new()->bold());
        $this->assertSame($sheet->for(BlockKind::Paragraph, 3), $sheet->for(BlockKind::Paragraph, 3));

        $overridden = $sheet->withBlockKindAtDepth(BlockKind::Paragraph, Style::new()->underline(), 3);

        $this->assertTrue($overridden->for(BlockKind::Paragraph, 3)->isUnderline(), 'the clone answers its own override');
        $this->assertFalse($overridden->for(BlockKind::Paragraph, 3)->isBold());
        $this->assertTrue($sheet->for(BlockKind::Paragraph, 3)->isBold(), 'the sheet it was cloned from keeps answering its own');
        $this->assertNotSame($overridden->for(BlockKind::Paragraph, 3), $sheet->for(BlockKind::Paragraph, 3));
    }

    public function testTheCascadeDoorAnswersTheSameObjectForTheSameInputs(): void
    {
        // The memoization itself, pinned by identity rather than by a
        // counter: one (kind, depth, parent) is merged once and handed back
        // by reference, and a different parent is a different answer.
        $cascade = new ReflectionMethod(Renderer::class, 'cascadeFor');
        $renderer = Renderer::dark();

        $parent = Style::new()->bold();
        $first = $cascade->invoke($renderer, BlockKind::Paragraph, 0, $parent);
        $this->assertSame($first, $cascade->invoke($renderer, BlockKind::Paragraph, 0, $parent), 'the second lookup is the same object');

        $other = Style::new()->italic();
        $second = $cascade->invoke($renderer, BlockKind::Paragraph, 0, $other);
        $this->assertNotSame($first, $second, 'a different parent is merged, not reused');
        $this->assertTrue($second->isItalic() && !$second->isBold());
        $this->assertSame($second, $cascade->invoke($renderer, BlockKind::Paragraph, 0, $other), 'and the new answer is memoized in its place');
    }

    public function testTheMemoIsInvisibleToRenderedBytes(): void
    {
        $document = "# One\n\nprose **bold** and [a link](https://example.com/x)\n\n"
            . "- first\n- second\n  - nested under second\n\n> quoted prose\n\n"
            . "```php\n<?php echo 1;\n```\n\n| a | b |\n| --- | --- |\n| 1 | 2 |\n\n"
            . "trailing paragraph\n";

        // Cold: one renderer per document, so nothing was ever memoized.
        $cold = Renderer::dark()->render($document);

        // Warm: the same instance renders it again, and every answer it could
        // have reused it did reuse.
        $renderer = Renderer::dark();
        $renderer->render($document);
        $this->assertSame($cold, $renderer->render($document), 'a reused renderer renders byte-identical');

        // A parent style that changes mid-render at the same (kind, depth)
        // must not be served the previous parent's answer. List items take a
        // fresh parent per list, so this document hits the pair four times
        // with three different parents.
        $alternating = "- a\n\n# between\n\n- b\n\n> c\n\n- d\n\n- e\n";
        $this->assertSame(Renderer::dark()->render($alternating), $renderer->render($alternating));
    }

    public function testTheMemoStaysBoundedHoweverLongTheDocumentIs(): void
    {
        $unit = "## Head\n\nprose\n\n- one\n- two\n\n> quote\n\n";
        $document = str_repeat($unit, 400);

        $renderer = Renderer::ansi();
        $renderer->render($document);

        $memo = self::rendererProp('cascadeMemo')->getValue($renderer);
        $this->assertNotEmpty($memo, 'the render populated the memo');

        // One entry per (kind, depth) inside the nesting ceiling — not one
        // per block.
        $ceiling = count(BlockKind::cases()) * (Renderer::MAX_NESTED_BLOCK_DEPTH + 1);
        $this->assertLessThanOrEqual($ceiling, count($memo));
        $this->assertLessThan(substr_count($document, 'prose'), count($memo), 'far fewer entries than blocks rendered');

        $sheet = self::rendererProp('styleSheet')->getValue($renderer);
        $this->assertInstanceOf(StyleSheet::class, $sheet);
        foreach ($memo as $key => [$parent, $cascaded]) {
            [$kind, $depth] = explode(':', $key);
            $fresh = StyleCascade::merge($parent, $sheet->for(self::kindNamed($kind), (int) $depth));
            $this->assertSame(
                $fresh->render('probe'),
                $cascaded->render('probe'),
                sprintf('the stored answer for %s renders like a fresh merge', $key)
            );
        }
    }

    public function testAMemoIsNeverServedAcrossASheetSwap(): void
    {
        $renderer = Renderer::dark();
        $cascade = new ReflectionMethod(Renderer::class, 'cascadeFor');
        $styleSheet = self::rendererProp('styleSheet');

        $parent = Style::new()->bold();

        // Drive the door twice against two sheets for the same (kind, depth)
        // and the same parent: the second answer must come from the second
        // sheet, not from what the first one left in the memo.
        $styleSheet->setValue($renderer, StyleSheet::base()->withBlockKind(BlockKind::Paragraph, Style::new()->italic()));
        $italic = $cascade->invoke($renderer, BlockKind::Paragraph, 0, $parent);
        $this->assertTrue($italic->isItalic());

        $styleSheet->setValue($renderer, StyleSheet::base());
        $neutral = $cascade->invoke($renderer, BlockKind::Paragraph, 0, $parent);
        $this->assertFalse($neutral->isItalic(), 'the swapped sheet answers, not the memo');
        $this->assertTrue($neutral->isBold(), 'and the parent still inherits through');

        $this->assertSame(
            [BlockKind::Paragraph->name . ':0'],
            array_keys(self::rendererProp('cascadeMemo')->getValue($renderer)),
            'the swap dropped the stale entry rather than accumulating beside it'
        );
    }
}
