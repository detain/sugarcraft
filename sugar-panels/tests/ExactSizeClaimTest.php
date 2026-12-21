<?php

declare(strict_types=1);

namespace SugarCraft\Panels\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Panels\Node;
use SugarCraft\Panels\Splitter;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\Panels\Tests\Support\ReadsFrames;

/**
 * Exact size claims (sp-S04, sugar-panels-010): withWidth()/withHeight()
 * state an absolute box size on their axis. The claim is authoritative —
 * it replaces min*+max* there and wins over flex — margin rides outside it
 * (as with max*), a wider slot never re-inflates it, and a span too tight
 * to honor it clamps by the lib's hint law (clip, never throw), pinned
 * below.
 */
final class ExactSizeClaimTest extends TestCase
{
    use ReadsFrames;

    private SugarPanels $panels;

    protected function setUp(): void
    {
        $this->panels = SugarPanels::new();
    }

    /** @return list<string> per-row strings, escapes stripped, right-trimmed */
    private function rows(Node $layout, int $w, int $h): array
    {
        return self::rowsOf($this->panels->render($layout, $w, $h), strip: true, rtrim: true);
    }

    /** A rounded frame of exactly $cells columns on one row. */
    private static function box(int $cells): string
    {
        return '╭' . str_repeat('─', $cells - 2) . '╮';
    }

    public function testExactWidthClaimHoldsAcrossResizes(): void
    {
        $sidebar = Node::leaf("S1\nS2")->withWidth(10);
        $content = Node::leaf('body')->withGrow();
        $layout  = Node::horizontal($sidebar, $content);

        foreach ([40, 60, 80] as $w) {
            $rows = $this->rows($layout, $w, 3);
            // The sidebar box stays exactly 10 columns; the grow pane takes
            // every other column at each viewport width.
            $this->assertSame(
                self::box(10) . self::box($w - 10),
                $rows[0],
                "sidebar holds its claim at viewport width $w",
            );
        }
    }

    public function testClaimOverridesFlexMinAndMaxOnItsAxis(): void
    {
        // flex 3, floor 2, cap 4 — every one of them contradicted by the claim.
        $claimant = Node::leaf('A')->withFlex(3)->withMinWidth(2)->withMaxWidth(4)->withWidth(7);
        $layout   = Node::horizontal($claimant, Node::leaf('B')->withGrow());

        $rows = $this->rows($layout, 20, 3);

        $this->assertSame(self::box(7) . self::box(13), $rows[0]);
        $this->assertSame(7, $claimant->width);
        // Measurement agrees with paint: the claim replaces the natural walk.
        $this->assertSame(7, $claimant->totalWidth());
    }

    public function testNoReInflationPastTheClaim(): void
    {
        // Both children claim 10 in a 30-span: the leftover is NOT re-split
        // (the last child's slot is the remainder; the thread clamps it back).
        $layout = Node::horizontal(
            Node::leaf('A')->withWidth(10),
            Node::leaf('B')->withWidth(10),
        );

        $rows = $this->rows($layout, 30, 3);

        $this->assertSame(self::box(10) . self::box(10), $rows[0]);
    }

    public function testTightSpanClampsInsteadOfThrowing(): void
    {
        // The hint law: nothing throws. The claim keeps its cells like any
        // fixed child (distributeFlex non-truncating overflow) and the
        // viewport clips the painted frame.
        $layout = Node::horizontal(
            Node::leaf('S')->withWidth(40),
            Node::leaf('G')->withGrow(),
        );

        $frame = self::body($this->panels->render($layout, 20, 3));
        $rows  = explode("\n", $frame);

        $this->assertCount(3, $rows);
        foreach ($rows as $r) {
            $this->assertSame(20, Width::of($r), 'every row is exactly viewport width');
        }
        $this->assertStringStartsWith('╭' . str_repeat('─', 19), $rows[0]);
        $this->assertStringNotContainsString('G', $frame, 'the starved grow pane paints nothing');
    }

    public function testExactHeightClaimHoldsAcrossResizes(): void
    {
        $content = Node::leaf('body')->withGrow();
        $status  = Node::leaf('OK')->withHeight(2);
        $layout  = Node::vertical($content, $status);

        foreach ([8, 12, 16] as $h) {
            $rows = $this->rows($layout, 12, $h);
            $this->assertStringStartsWith('╭', $rows[$h - 2], "status top edge at height $h");
            $this->assertStringStartsWith('╰', $rows[$h - 1], "status bottom edge at height $h");
            $this->assertStringStartsWith('╭', $rows[0], 'content pane starts at the top');
        }
    }

    public function testClaimCoercesAndClears(): void
    {
        $leaf = Node::leaf('abc');

        $this->assertSame(0, $leaf->withWidth(-5)->width, 'negative clamps to 0');
        $this->assertSame(0, $leaf->withHeight(-3)->height, 'negative clamps to 0');
        // A default-bordered leaf's box is content + 2 frame columns.
        $this->assertSame(5, $leaf->totalWidth(), 'no claim: natural size');

        $claimed = $leaf->withWidth(9);
        $this->assertSame(9, $claimed->totalWidth());
        $this->assertSame(5, $claimed->withWidth(0)->totalWidth(), '0 releases the claim');
    }

    public function testClaimIsTheWholeBoxIncludingFrameAndPadding(): void
    {
        $padded = Node::leaf('S')->withWidth(10)->withPadding(2);

        $this->assertSame(10, $padded->totalWidth(), 'the claim is the box, not the interior');
        $rows = $this->rows(Node::vertical($padded), 10, 3);
        $this->assertSame(self::box(10), $rows[0]);
    }

    public function testMarginRidesOutsideTheClaim(): void
    {
        $sidebar = Node::leaf('S')->withWidth(6)->withMargin(0, 2, 0, 0); // right 2
        $layout  = Node::horizontal($sidebar, Node::leaf('B')->withGrow());

        $this->assertSame(8, $sidebar->totalWidth(), 'claim + margin');
        $rows = $this->rows($layout, 20, 3);
        // The spacing-0 seam lands on the sidebar slot's last column — a free
        // margin cell — exactly as it does for any capped sibling.
        $this->assertSame(self::box(6) . ' │' . self::box(12), $rows[0]);
    }

    public function testClaimWinsOverLegacyWeightFallback(): void
    {
        // No flex children: the legacy path splits by min* weights, which
        // would hand a claimant a proportional share. The claim routes the
        // layout through the Length solver instead, so it holds.
        $layout = Node::horizontal(
            Node::leaf('A')->withWidth(10),
            Node::leaf('B'),
        );

        $rows = $this->rows($layout, 30, 3);

        $this->assertSame(self::box(10) . self::box(20), $rows[0]);
    }

    public function testSplitterPanesCarryNoExactClaim(): void
    {
        // Dated deviation pinned (see Splitter::node()): the splitter keeps
        // its slot arithmetic on min*+max*, NOT on the claim door — a size is
        // a slot including the seam margin, a claim is a box inside it.
        $split = Splitter::horizontal(Node::leaf('A'), Node::leaf('B'))
            ->withBounds(0, 0, 40, 10)
            ->withSizes(12, 28);

        $node = $split->node();

        $this->assertSame(0, $node->children[0]->width, 'panes carry no exact claim');
        $this->assertSame(0, $node->children[0]->height);
        $this->assertSame(12, $node->children[0]->minWidth, 'the slot stays on min*+max*');
        $this->assertSame(12, $node->children[0]->maxWidth);
    }
}
