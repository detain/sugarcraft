<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Foundation;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Dashboard\Components\Card\Paragraph;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Dashboard\Foundation\SizedItem;
use SugarCraft\Dashboard\Keys\KeyMap;
use SugarCraft\Dashboard\Layout\Split;
use SugarCraft\Dashboard\Layout\Viewport;
use SugarCraft\Dashboard\Layout\VStack;
use SugarCraft\Dashboard\Layout\ZStack;

/**
 * A Sizer deliberately written WITHOUT innerSize(), the way a third-party
 * implementation of the published Sizer contract may legally be written.
 */
final class BareThirdPartySizer implements Sizer
{
    public function __construct(
        private readonly string $body,
        private readonly int $w,
        private readonly int $h,
    ) {}

    public function render(): string
    {
        return $this->body;
    }

    public function setSize(int $width, int $height): Sizer
    {
        return $this;
    }

    public function naturalWidth(): int
    {
        return $this->w;
    }

    public function naturalHeight(): int
    {
        return $this->h;
    }
}

/**
 * Audit finding #2: layout containers measured children behind a bare
 * `instanceof Sizer` guard and then called `innerSize()`, which the Sizer
 * contract never declared — a third-party Sizer fataled. SizedItem now owns
 * the read-back contract; guards ask for SizedItem, and classes that answer
 * innerSize declare SizedItem (still instanceof Sizer, so in-tree
 * behaviour is byte-identical).
 */
final class SizedItemContractTest extends TestCase
{
    private const BARE = "ab\ncd";

    public function testTheSizedItemContractExtendsSizerAndAddsTheReadBack(): void
    {
        self::assertTrue(is_subclass_of(SizedItem::class, Sizer::class));
        self::assertTrue((new ReflectionMethod(SizedItem::class, 'innerSize'))->hasReturnType());
        // Sizer itself still promises only setSize() — widening it would
        // break every existing third-party implementation.
        self::assertSame(['setSize', 'render'], array_map(
            static fn(ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(Sizer::class))->getMethods(),
        ));
    }

    public function testEveryDeclarerOfGetInnerSizeImplementsSizedItem(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        $checked = 0;
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $line) {
                if (str_contains($line, 'public function innerSize') && !str_ends_with(rtrim($line), ';')) {
                    // concrete declaration: the owning class must have been
                    // migrated to SizedItem somewhere in this file
                    $contents = file_get_contents($file->getPathname());
                    if (!str_contains((string) $contents, 'SizedItem')) {
                        self::fail($file->getPathname() . ' declares innerSize() but never names SizedItem');
                    }
                    $checked++;
                    break;
                }
            }
        }
        // DATED RE-PIN 2026-12-10 — owner ruling on the sugar-dashboard halt
        // board, row 3 (SizedItemContractTest): "DATED RE-PIN floor 180 -> live
        // truth 157 WITH named delta explanation in the guard comment (ceiling-
        // silence satisfied by owner adjudication; this is the ONLY sanctioned
        // guard edit — the 23-name delta came from the P3-11-era get*-retirement
        // waves)". Disk-derived composition of that delta (re-derived at tip
        // 2e7255a4e5 against b91c706d0e, where the live count was 187): 34
        // concrete innerSize declarers in src/ became class_alias shims onto
        // the canonical sugar-charts copies (P3-11c-dash 020cc067bc Plot-family
        // shims + trim mirrors; P3-12 56775333c4 Foundation identity fusion per
        // owner GAP-2 ruling), offset by 4 new declarers from D-70 e3d1133ab5
        // (Components/Modal Confirm/List/Multiselect/Progress). 187 - 34 + 4 =
        // 157. The walk sees only in-tree declarations; the fused classes still
        // carry the contract in sugar-charts, policed by that lib's own suites.
        // The floor is now TIGHT at live truth: any declarer removed from
        // src/ without a same-pass contract note trips this arm. Do NOT
        // re-widen — re-derive the live count and adjudicate instead.
        self::assertGreaterThanOrEqual(157, $checked, 'the in-tree SizedItem population should not shrink');
    }

    public function testAThirdPartySizerWithoutGetInnerSizeDoesNotFatalInVStack(): void
    {
        $bare = new BareThirdPartySizer(self::BARE, 2, 2);
        $stack = VStack::new($bare);

        // Measure path (previously: instanceof Sizer -> innerSize() fatal)
        [$w, $h] = $stack->innerSize();
        self::assertSame(2, $w, 'falls back to render-measured width');
        self::assertSame(2, $h, 'falls back to render-measured height');
    }

    public function testAThirdPartySizerWithoutGetInnerSizeDoesNotFatalInZStack(): void
    {
        $bare = new BareThirdPartySizer(self::BARE, 2, 2);
        $stack = ZStack::new($bare);

        [$w, $h] = $stack->innerSize();
        self::assertSame(2, $w);
        self::assertSame(2, $h);
    }

    public function testAThirdPartySizerKeepsItsAllocatedBoxInSplit(): void
    {
        $bare = new BareThirdPartySizer(self::BARE, 2, 2);
        $split = Split::horizontal([$bare, $bare], [0.5, 0.5])->setSize(40, 10);

        // Split::innerSize() previously fataled on a Sizer that only
        // implements the published contract; now the allocated pane box wins.
        [$w, $h] = $split->innerSize();
        self::assertGreaterThan(0, $w);
        self::assertSame(10, $h);
    }

    public function testViewportTreatsUnmeasurableContentAsFillingThePane(): void
    {
        $bare = new BareThirdPartySizer(self::BARE, 2, 2);
        $viewport = Viewport::new($bare);

        self::assertFalse($viewport->canScroll());
        self::assertIsString($viewport->render());
    }

    public function testKeyMapReportsZeroNaturalSizeForUnmeasurableContent(): void
    {
        $bare = new BareThirdPartySizer(self::BARE, 2, 2);

        self::assertSame([0, 0], KeyMap::new($bare)->innerSize());
        // An explicit allocation still wins over the fallback.
        self::assertSame([7, 3], KeyMap::new($bare)->setSize(7, 3)->innerSize());
    }

    public function testContainerItemsAreStillAcceptedAsPlainSizersWhereOnlySetSizeIsUsed(): void
    {
        // instanceof Sizer remains true for every SizedItem — guards that
        // only call setSize() keep firing for migrated classes.
        $bare = new BareThirdPartySizer(self::BARE, 2, 2);
        $text = Paragraph::new('hello');
        self::assertTrue($text instanceof Sizer, 'migrated classes remain instanceof Sizer');
        self::assertTrue($text instanceof SizedItem);
        self::assertTrue($bare instanceof Sizer);
        self::assertFalse($bare instanceof SizedItem);
        // Mixed stack: migrated item keeps the fast innerSize path,
        // the bare item falls back to render measurement — both render.
        $stack = VStack::new($text, $bare);
        self::assertSame(
            max($text->innerSize()[0], 2),
            $stack->innerSize()[0],
        );
        self::assertIsString($stack->render());
    }
}
