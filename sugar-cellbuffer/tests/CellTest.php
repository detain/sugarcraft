<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style;

final class CellTest extends TestCase
{
    public function testNewDefault(): void
    {
        $cell = Cell::new();

        $this->assertSame(' ', $cell->rune());
        $this->assertNull($cell->style());
        $this->assertNull($cell->link());
        $this->assertSame(1, $cell->width());
    }

    public function testNewWithRune(): void
    {
        $cell = Cell::new('x');

        $this->assertSame('x', $cell->rune());
        $this->assertSame(1, $cell->width());
    }

    public function testNewWithStyle(): void
    {
        $style = Style::bold();
        $cell = Cell::new('x', $style);

        $this->assertSame($style, $cell->style());
    }

    public function testNewWithHyperlink(): void
    {
        $link = Hyperlink::new('https://example.com', 'id1');
        $cell = Cell::new('x', null, $link);

        $this->assertSame($link, $cell->link());
        $this->assertSame('https://example.com', $cell->link()->url());
        $this->assertSame('id1', $cell->link()->id());
    }

    public function testNewWithExplicitWidth(): void
    {
        $cell = Cell::new('中', null, null, 2);

        $this->assertSame(2, $cell->width());
    }

    public function testContinuationCell(): void
    {
        $cell = Cell::continuation();

        $this->assertSame('', $cell->rune());
        $this->assertNull($cell->style());
        $this->assertNull($cell->link());
        $this->assertSame(0, $cell->width());
    }

    public function testWideCharCell(): void
    {
        // CJK character '中' has display width 2
        $cell = Cell::new('中', null, null, 2);

        $this->assertSame('中', $cell->rune());
        $this->assertSame(2, $cell->width());
    }

    public function testStyleEquality(): void
    {
        $style1 = Style::new(0xff0000, 0x000000, Style::ATTR_BOLD);
        $style2 = Style::new(0xff0000, 0x000000, Style::ATTR_BOLD);
        $cell1 = Cell::new('x', $style1);
        $cell2 = Cell::new('x', $style2);

        $this->assertEquals($style1, $style2);
    }

    public function testEqualsConsidersRuneStyleLinkWidth(): void
    {
        $style = Style::bold();
        $link = Hyperlink::new('https://example.com');

        $cell1 = Cell::new('x', $style, $link, 1);
        $cell2 = Cell::new('x', $style, $link, 1);
        $this->assertTrue($cell1->equals($cell2));

        // Rune differs
        $cell3 = Cell::new('y', $style, $link, 1);
        $this->assertFalse($cell1->equals($cell3));

        // Style differs
        $cell4 = Cell::new('x', Style::new(null, null, Style::ATTR_ITALIC), $link, 1);
        $this->assertFalse($cell1->equals($cell4));

        // Link differs
        $cell5 = Cell::new('x', $style, Hyperlink::new('https://other.com'), 1);
        $this->assertFalse($cell1->equals($cell5));

        // Width differs — the key divergence from DiffOptimiser::cellsEqual
        $cell6 = Cell::new('中', $style, $link, 2);
        $this->assertFalse($cell1->equals($cell6));
    }

    /**
     * Pins the documented control-byte contract (see Cell class docblock):
     * Cell deliberately does NOT validate its rune's BYTES — control bytes
     * are stored and returned VERBATIM, so callers rendering untrusted text
     * must sanitize before building cells. A hard reject in Cell::new()/
     * the constructor was evaluated but deferred because foundation
     * consumers (sugar-treelist, candy-code, sugar-table) splat pre-rendered
     * strings char-by-char into runes and rely on this pass-through. If the
     * pass-through is ever swapped for a hard reject, this test fails —
     * forcing that decision (and its dependents' sanitization) to be
     * revisited deliberately.
     *
     * The pass-through is now paired with the TOTAL rune-vs-width contract
     * (sugar-cellbuffer-003): control bytes ride a measuring base unchanged
     * (ESC sequences strip to zero columns before measuring), but a rune
     * that measures zero columns can no longer satisfy any legal width —
     * the lone-control shapes are named refusals, not stored cells.
     */
    public function testRuneStoresControlBytesVerbatim(): void
    {
        // Control bytes riding a measuring base pass through verbatim.
        foreach (["\x1b[0mA", "\x00A", "\x07A", "\x1fA", "\x7fA"] as $ctrl) {
            $cell = Cell::new($ctrl);
            $this->assertSame($ctrl, $cell->rune());
        }

        // Same pass-through via the raw constructor (the applyDiff sink path).
        $viaCtor = new Cell("\x1b[0mA", null, null, 1);
        $this->assertSame("\x1b[0mA", $viaCtor->rune());

        // A lone control byte measures zero columns: it is now the width-1
        // zero-measure refusal, not a stored cell.
        foreach (["\x00", "\x07", "\x1b", "\x1f", "\x7f"] as $ctrl) {
            try {
                Cell::new($ctrl);
                $this->fail('lone control byte ' . bin2hex($ctrl) . ' must be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(
                    'must carry a rune: the empty string is legal only in width-0 continuations',
                    $e->getMessage()
                );
            }
        }
    }

    public function testSerializeDefault(): void
    {
        $cell = Cell::new();

        $data = $cell->__serialize();

        $this->assertSame(' ', $data['rune']);
        $this->assertNull($data['style']);
        $this->assertNull($data['link']);
        $this->assertSame(1, $data['width']);
    }

    public function testSerializeWithStyleAndLink(): void
    {
        $style = Style::new(0xff0000, 0x0000ff, Style::ATTR_BOLD);
        $link = Hyperlink::new('https://test.com', 'xid');
        $cell = Cell::new('X', $style, $link, 1);

        $data = $cell->__serialize();

        $this->assertSame('X', $data['rune']);
        $this->assertSame(0xff0000, $data['style']['fg']);
        $this->assertSame(0x0000ff, $data['style']['bg']);
        $this->assertSame(Style::ATTR_BOLD, $data['style']['attrs']);
        $this->assertSame('https://test.com', $data['link']['url']);
        $this->assertSame('xid', $data['link']['id']);
        $this->assertSame(1, $data['width']);
    }

    public function testSerializeWideChar(): void
    {
        $cell = Cell::new('中', null, null, 2);

        $data = $cell->__serialize();

        $this->assertSame('中', $data['rune']);
        $this->assertSame(2, $data['width']);
    }

    public function testUnserializeRoundTrip(): void
    {
        $style = Style::new(0x123456, 0xabcdef, Style::ATTR_ITALIC | Style::ATTR_UNDERLINE);
        $link = Hyperlink::new('https://example.com/path', 'session');
        $original = Cell::new('中', $style, $link, 2);

        $data = $original->__serialize();
        $reconstituted = new Cell(
            $data['rune'],
            $data['style'] !== null ? new Style(
                $data['style']['fg'],
                $data['style']['bg'],
                $data['style']['attrs']
            ) : null,
            $data['link'] !== null ? new Hyperlink(
                $data['link']['url'],
                $data['link']['id']
            ) : null,
            $data['width']
        );

        $this->assertSame($original->rune(), $reconstituted->rune());
        $this->assertSame($original->width(), $reconstituted->width());
        $this->assertTrue($original->equals($reconstituted));
    }

    // ─── Run-length span law (sugar-cellbuffer-015) ─────────────────────

    public function testASpanNarrowerThanItsDeclaredWidthIsRefused(): void
    {
        // The finding's desync probe: a one-char rune behind a 4-column
        // declaration under-paints three columns of every frame. Now the
        // pairing is refused where it is created.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell run-length span of width 4 requires a rune exactly 4 display columns wide, got 1');

        new Cell('x', null, null, 4);
    }

    public function testAMeasuringRunLengthSpanIsAccepted(): void
    {
        // sugar-table's border-fill idiom (Table.php stores the full-width
        // run as the lead's rune) stays constructible.
        $span = new Cell(str_repeat('─', 5), null, null, 5);

        $this->assertSame(5, $span->width());
    }

    public function testTheSpanLawAlsoCatchesOverlongRunes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a rune exactly 3 display columns wide, got 5');

        new Cell(str_repeat('─', 5), null, null, 3);
    }

    public function testWidthsBelowThreeAreMeasuredToo(): void
    {
        // The contract is TOTAL (sugar-cellbuffer-003): the 1/2 bands lost
        // their historic leniency, so a narrow rune behind a wide
        // declaration and an overlong rune behind a narrow one are both
        // named refusals now. The width-0 continuation still measures 0.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 2 cannot hold a rune only 1 display columns wide');

        new Cell('x', null, null, 2);
    }

    public function testAnOverlongRuneBehindWidthOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 1 cannot hold a rune 2 display columns wide');

        new Cell('ab', null, null, 1);
    }

    public function testTheZeroWidthContinuationStaysLegal(): void
    {
        $this->assertSame(0, Cell::continuation()->width());
    }

    public function testUnserializationRefusesAForgedMismatchedSpan(): void
    {
        $fresh = (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell run-length span of width 3 requires a rune exactly 3 display columns wide');

        $fresh->__unserialize(['rune' => 'x', 'style' => null, 'link' => null, 'width' => 3]);
    }

    public function testSerializationRoundTripCarriesALegalSpan(): void
    {
        $span = new Cell(str_repeat('─', 4), null, null, 4);
        $reconstituted = (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();
        $reconstituted->__unserialize($span->__serialize());

        $this->assertTrue($span->equals($reconstituted));
    }

    public function testJsonSerialize(): void
    {
        $cell = Cell::new('A', Style::bold());

        $json = json_encode($cell);
        $decoded = json_decode($json, true);

        $this->assertSame('A', $decoded['rune']);
        $this->assertSame(Style::ATTR_BOLD, $decoded['style']['attrs']);
        $this->assertSame(1, $decoded['width']);
    }

    public function testJsonSerializeWideChar(): void
    {
        $cell = Cell::new('日', null, null, 2);

        $json = json_encode($cell);
        $decoded = json_decode($json, true);

        $this->assertSame('日', $decoded['rune']);
        $this->assertSame(2, $decoded['width']);
    }

    public function testJsonSerializeNullLinkAndStyle(): void
    {
        $cell = Cell::new('B');

        $json = json_encode($cell);
        $decoded = json_decode($json, true);

        $this->assertSame('B', $decoded['rune']);
        $this->assertNull($decoded['style']);
        $this->assertNull($decoded['link']);
        $this->assertSame(1, $decoded['width']);
    }

    public function testConstructorWithAllArguments(): void
    {
        $style = Style::new(0xff0000);
        $link = Hyperlink::new('https://test.com');
        $cell = new Cell('中', $style, $link, 2);

        $this->assertSame('中', $cell->rune());
        $this->assertSame($style, $cell->style());
        $this->assertSame($link, $cell->link());
        $this->assertSame(2, $cell->width());
    }

    public function testNewWithExplicitNullStyle(): void
    {
        $cell = Cell::new('X', null);

        $this->assertNull($cell->style());
    }

    public function testEqualsWithBothNullStyles(): void
    {
        $a = Cell::new('x');
        $b = Cell::new('x');

        $this->assertTrue($a->equals($b));
    }

    public function testEqualsNullStyleVsNonNullStyle(): void
    {
        $a = Cell::new('x');
        $b = Cell::new('x', Style::bold());

        $this->assertFalse($a->equals($b));
    }

    public function testEqualsDifferentRune(): void
    {
        $a = Cell::new('A');
        $b = Cell::new('B');

        $this->assertFalse($a->equals($b));
    }

    public function testEqualsDifferentWidth(): void
    {
        // Under the total rune-vs-width contract a width difference
        // necessarily rides a different rune: width 1 pairs 'X', width 2
        // pairs the measuring '中'.
        $a = Cell::new('X', null, null, 1);
        $b = Cell::new('中', null, null, 2);

        $this->assertFalse($a->equals($b));
    }

    public function testEqualsSameStyleDifferentInstances(): void
    {
        $a = Cell::new('x', Style::bold());
        $b = Cell::new('x', Style::bold());

        $this->assertTrue($a->equals($b));
        $this->assertNotSame($a->style(), $b->style());
    }

    public function testValuesEqualNullSafePairCompare(): void
    {
        $cell = Cell::new('x');

        // Both-null is the equal verdict; a one-sided null never is.
        $this->assertTrue(Cell::valuesEqual(null, null));
        $this->assertFalse(Cell::valuesEqual(null, $cell));
        $this->assertFalse(Cell::valuesEqual($cell, null));

        // Same instance (the shared blank singleton) rides the short-circuit.
        $this->assertTrue(Cell::valuesEqual(Cell::blank(), Cell::blank()));

        // Value-equal distinct instances agree with equals().
        $this->assertTrue(Cell::valuesEqual(Cell::new('x'), Cell::new('x')));
        $this->assertFalse(Cell::valuesEqual(Cell::new('x'), Cell::new('y')));
    }

    public function testValuesEqualDelegatesToEquals(): void
    {
        $style = Style::bold();
        $link = Hyperlink::new('https://example.com');

        $pairs = [
            [Cell::new('x', $style, $link, 1), Cell::new('x', $style, $link, 1)],
            [Cell::new('x', $style, $link, 1), Cell::new('y', $style, $link, 1)],
            [Cell::new('x'), Cell::new('x', Style::new(null, null, Style::ATTR_ITALIC))],
            [Cell::new('中', null, null, 2), Cell::new('中', null, null, 2)],
            [Cell::continuation(), Cell::blank()],
        ];

        foreach ($pairs as [$a, $b]) {
            $this->assertSame(
                $a->equals($b),
                Cell::valuesEqual($a, $b),
                'valuesEqual must agree with equals on every non-null pair'
            );
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function missingKeyProvider(): array
    {
        return [
            'rune' => ['rune'],
            'style' => ['style'],
            'link' => ['link'],
            'width' => ['width'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('missingKeyProvider')]
    public function testUnserializeRefusesEachMissingKey(string $missing): void
    {
        $payload = ['rune' => 'x', 'style' => null, 'link' => null, 'width' => 1];
        unset($payload[$missing]);
        $fresh = (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cell payload missing key '{$missing}'");
        $fresh->__unserialize($payload);
    }

    public function testUnserializeRefusesMissingNestedStyleAndLinkKeys(): void
    {
        foreach ([
            [['rune' => 'x', 'style' => ['bg' => null, 'attrs' => 0], 'link' => null, 'width' => 1], "Style payload missing key 'fg'"],
            [['rune' => 'x', 'style' => ['fg' => null, 'attrs' => 0], 'link' => null, 'width' => 1], "Style payload missing key 'bg'"],
            [['rune' => 'x', 'style' => ['fg' => null, 'bg' => null], 'link' => null, 'width' => 1], "Style payload missing key 'attrs'"],
            [['rune' => 'x', 'style' => null, 'link' => ['url' => 'https://a.dev'], 'width' => 1], "Hyperlink payload missing key 'id'"],
        ] as [$payload, $needle]) {
            $fresh = (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();
            $threw = false;
            try {
                $fresh->__unserialize($payload);
            } catch (\InvalidArgumentException $e) {
                $threw = str_contains($e->getMessage(), $needle);
                $this->assertTrue($threw, "expected '{$needle}', got: " . $e->getMessage());
            }
            $this->assertTrue($threw, "expected refusal naming '{$needle}'");
        }
    }

    public function testBlankIsTheNamedPaddingIdentity(): void
    {
        $blank = Cell::blank();
        self::assertSame(' ', $blank->rune());
        self::assertNull($blank->style());
        self::assertNull($blank->link());
        self::assertSame(1, $blank->width());
        // Same value as the default factory, different naming intent.
        self::assertTrue($blank->equals(Cell::new()));
    }

    public function testDerivationsKeepEveryUntouchedField(): void
    {
        $style = new Style(fg: 0x102030, bg: 0x405060, attrs: Style::ATTR_BOLD);
        $link = new Hyperlink('https://example.test/a', 'id-1');
        $base = Cell::new('中', $style, $link, 2);

        $other = new Style(bg: 0x0F0F0F);

        self::assertTrue(
            $base->withStyle($other)->equals(new Cell('中', $other, $link, 2)),
            'withStyle must keep rune, link and width',
        );
        self::assertTrue(
            $base->withLink(null)->equals(new Cell('中', $style, null, 2)),
            'withLink(null) must clear only the link',
        );
        self::assertTrue(
            $base->withRune('日')->equals(new Cell('日', $style, $link, 2)),
            'withRune must keep style, link and width',
        );

        // Derived width-2 leads keep riding the contract unchanged, and a
        // derivation never mutates its source (readonly clone law).
        $derived = $base->withStyle($other);
        self::assertSame(2, $derived->width());
        self::assertSame(0x102030, $base->style()->fg());

        // Under the total contract a derivation that desyncs rune and width
        // is refused: '中' measures 2, so width 1 cannot ride it.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 1 cannot hold a rune 2 display columns wide');
        $base->withWidth(1);
    }

    public function testWithWidthRefiresTheContract(): void
    {
        $span = Cell::new('一二', null, null, 4);

        // The 1/2 band is measured too now: '一二' spans 4 columns, so
        // shrinking the declaration to 2 desyncs and is refused.
        try {
            $span->withWidth(2);
            $this->fail('withWidth must re-fire the rune-vs-width contract');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(
                'Cell of width 2 cannot hold a rune 4 display columns wide',
                $e->getMessage()
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a rune exactly 5 display columns');
        $span->withWidth(5);
    }

    public function testBlankAndContinuationFactoriesReturnSharedInstances(): void
    {
        // CB-35: the two preset shapes are canonical instances — every
        // blank the fleet paints is one object. This asserts the SAFE
        // half of the singleton law; the value-equality half (diff/encode
        // never depend on identity) rides the full suite untouched.
        self::assertSame(Cell::new(), Cell::blank());
        self::assertSame(Cell::continuation(), Cell::continuation());
        self::assertNotSame(Cell::new(), Cell::continuation());

        // Non-default shapes are never coalesced into the shared blanks:
        self::assertNotSame(Cell::new(), Cell::new('a'));
        self::assertNotSame(Cell::blank(), Cell::new('中', null, null, 2));
        self::assertNotSame(Cell::blank(), Cell::new(' ', new Style(), null, 1));

        // Serialized round-trips come back value-equal but as their own
        // instances (the wire never carries identity).
        $fresh = (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();
        $fresh->__unserialize(Cell::blank()->__serialize());
        self::assertTrue($fresh->equals(Cell::blank()));
        self::assertNotSame(Cell::blank(), $fresh);
    }
}
