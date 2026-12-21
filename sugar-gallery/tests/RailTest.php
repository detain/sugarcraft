<?php

declare(strict_types=1);

namespace SugarCraft\Gallery\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Width;
use SugarCraft\Gallery\CardSize;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\Rail;
use SugarCraft\Mouse\Zones\Manager as ZoneManager;
use SugarCraft\Mouse\Zones\Zone;

final class RailTest extends TestCase
{
    protected function setUp(): void
    {
        // render() consults the T registry for the empty-state line; pin the
        // locale so the '(no posters)' assertions below do not follow the
        // runner's LANG environment.
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::reset();
    }
    /** @return list<PosterCard> */
    private function cards(int $n): array
    {
        $cards = [];
        for ($i = 0; $i < $n; $i++) {
            $cards[] = PosterCard::new((string) $i, 'Card ' . $i);
        }

        return $cards;
    }

    public function testPerRowFitsCardsAtSpacing(): void
    {
        // (railWidth + spacing) / (cardWidth + spacing) = (50 + 2) / (10 + 2) = 4.
        self::assertSame(4, Rail::perRow(50, 10, 2));
        self::assertSame(1, Rail::perRow(2, 10, 2), 'always at least one');
    }

    public function testMoveCursorClampsAndScrollsIntoView(): void
    {
        $rail = new Rail('R', $this->cards(10));

        $rail = $rail->moveCursor(-1, 3);
        self::assertSame(0, $rail->cursor, 'cannot move before the first card');

        $rail = $rail->moveCursor(5, 3); // cursor 5, perRow 3 → scroll 3
        self::assertSame(5, $rail->cursor);
        self::assertSame(3, $rail->scroll);

        $rail = $rail->moveCursor(100, 3); // clamp to last
        self::assertSame(9, $rail->cursor);
    }

    public function testMoveCursorOnEmptyRailIsNoOp(): void
    {
        $rail = new Rail('R');
        self::assertSame($rail, $rail->moveCursor(1, 3));
    }

    public function testWithCardsClampsCursorAndScroll(): void
    {
        $rail = (new Rail('R', $this->cards(10)))->moveCursor(8, 3); // cursor 8
        $rail = $rail->withCards($this->cards(3)); // now only 3 cards

        self::assertSame(2, $rail->cursor);
        self::assertLessThanOrEqual(2, $rail->scroll);
    }

    public function testStringKeyedCardsAreRefusedAtTheRailConstructor(): void
    {
        // sugar-gallery-003: the rail used to accept any array — the grid's
        // fail-loud ingress law existed but Rail ran without it, so a string
        // key rode through to a frame-wide TypeError inside render().
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Rail::__construct() expects int keys');

        new Rail('R', ['a' => PosterCard::new('x', 'X')]);
    }

    public function testWithCardsRefusesNonCardValuesAtTheIngress(): void
    {
        // QA repro from the finding: Rail::withCards(['a' => $card]) must
        // name the method at admission, not at the next paint.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Rail::withCards() expects int keys and');

        Rail::new('R')->withCards(['a' => PosterCard::new('x', 'X')]);
    }

    public function testWithCardsRefusesAWrongTypedValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('got key int and value string');

        Rail::new('R')->withCards([0 => 'not-a-card']);
    }

    public function testGappedCardListIsRefusedAtTheRailConstructor(): void
    {
        // sugar-gallery-006: the constructor admitted int-keyed maps with
        // gaps, and focusedCard() (key-addressed) then disagreed with
        // render() (positional) about which tile the cursor sat on — the
        // finding's [3 => $a, 7 => $b] repro, now refused at admission.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Rail::__construct() expects a list');

        new Rail('R', [3 => PosterCard::new('a', 'A'), 7 => PosterCard::new('b', 'B')]);
    }

    public function testGappedCardListIsRefusedAtWithCards(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sequential keys from 0');

        Rail::new('R')->withCards([0 => PosterCard::new('a', 'A'), 2 => PosterCard::new('c', 'C')]);
    }

    public function testSequentialCardListPassesBothRailDoors(): void
    {
        // The list leg must not punish honest lists at either door.
        $rail = Rail::new('R', $this->cards(4));
        self::assertCount(4, $rail->cards);

        $rail = $rail->withCards($this->cards(2));
        self::assertCount(2, $rail->cards);
    }

    public function testIndexAccessorsMatchThePropsOnAScrolledRail(): void
    {
        // sugar-gallery-044: the grid reads position via methods; the rail
        // carried raw props only, so host code touching both viewports needed
        // two shapes for one concept.
        $rail = (new Rail('R', $this->cards(10)))->moveCursor(8, 3);

        self::assertSame($rail->cursor, $rail->cursorIndex());
        self::assertSame($rail->scroll, $rail->scrollIndex());
        self::assertGreaterThan(0, $rail->scrollIndex(), 'genuinely scrolled — the accessor had something to report');
    }

    public function testWithCardReplacesById(): void
    {
        $rail = new Rail('R', $this->cards(3));
        $loaded = (PosterCard::new('1', 'Card 1'))->withPoster('IMG');
        $rail = $rail->withCard($loaded);

        self::assertTrue($rail->cards[1]->hasPoster());
        self::assertFalse($rail->cards[0]->hasPoster());
    }

    public function testFocusedCard(): void
    {
        $rail = (new Rail('R', $this->cards(5)))->moveCursor(2, 3);
        self::assertSame('2', $rail->focusedCard()?->id);
        self::assertNull((new Rail('R'))->focusedCard());
    }

    public function testRenderShowsTitleCountAndFocusGlyph(): void
    {
        $rail = new Rail('Movies', $this->cards(3));

        $focused = $rail->render(50, true, 10, 2);
        self::assertStringContainsString('● Movies', $focused);
        self::assertStringContainsString('(1/3)', $focused);

        $blurred = $rail->render(50, false, 10, 2);
        self::assertStringContainsString('○ Movies', $blurred);
    }

    public function testRenderEmptyRail(): void
    {
        $out = (new Rail('Empty'))->render(50, false, 10, 2);
        self::assertStringContainsString('(no posters)', $out);
    }

    public function testIsEmpty(): void
    {
        self::assertTrue((new Rail('R'))->isEmpty());
        self::assertFalse((new Rail('R', $this->cards(1)))->isEmpty());
    }

    public function testWithCardForUnknownIdLeavesCardsUnchanged(): void
    {
        $rail = new Rail('R', $this->cards(2));
        $same = $rail->withCard((PosterCard::new('99', 'Ghost'))->withPoster('IMG'));

        self::assertSame($rail, $same, 'identity no-op on unknown id (sugar-gallery-022)');
        self::assertCount(2, $same->cards);
        self::assertFalse($same->cards[0]->hasPoster());
        self::assertFalse($same->cards[1]->hasPoster());
    }

    public function testRailWithLoadedPosterKeepsUniformRowWidth(): void
    {
        // A rail with an over-wide poster (16 W's at cardWidth 8) must render
        // rows that are uniformly 8 cells wide — the bug was that Rail::render()
        // fed un-normalised rows straight into joinHorizontalWithSpacing.
        $rail = new Rail('R', [
            (PosterCard::new('0', 'A'))->withPoster("WWWWWWWWWWWWWWWW\nW"),
            PosterCard::new('1', 'B'),
        ]);

        $out = $rail->render(50, false, 8, 3);
        $lines = explode("\n", $out);

        // Extract card body rows (skip the head "● R (1/2)" line at index 0).
        $cardLines = array_slice($lines, 1);
        $widths = array_map(static fn (string $l): int => \SugarCraft\Style\Layout::width($l), $cardLines);
        self::assertCount(1, array_unique($widths), 'all card body rows have the same width');
    }

    public function testRenderKeepsFocusedCardVisibleAfterStaleScroll(): void
    {
        // Build a rail, move cursor far right (scroll advances), then call
        // withCards() to create a stale scroll where cursor < scroll.
        $rail = new Rail('R', $this->cards(5));
        $rail = $rail->moveCursor(4, 3); // cursor=4, scroll=3
        $rail = $rail->withCards($this->cards(5)); // scroll is now potentially stale

        $out = $rail->render(50, true, 10, 3);
        self::assertStringContainsString('Card 4', $out, 'focused card (Card 4) is visible after stale scroll');
    }

    public function testWithCardsEmptyResetsCursor(): void
    {
        $rail = (new Rail('R', $this->cards(5)))->moveCursor(4, 3);
        $empty = $rail->withCards([]);

        self::assertSame(0, $empty->cursor);
        self::assertSame(0, $empty->scroll);
        self::assertTrue($empty->isEmpty());
    }

    public function testRenderUsesDefaultSpacing(): void
    {
        $rail = new Rail('R', $this->cards(2));

        $explicit = $rail->render(50, false, 10, 2, 2);
        $default = $rail->render(50, false, 10, 2); // spacing defaults to 2

        self::assertSame($explicit, $default, '5-arg render with default spacing matches explicit spacing=2');
    }

    public function testWithTitleReturnsRelabeledCopy(): void
    {
        $rail = new Rail('Old', $this->cards(3));
        $relabeled = $rail->withTitle('New');

        self::assertSame('New', $relabeled->title);
        self::assertSame('Old', $rail->title, 'original is unchanged');
        self::assertSame($rail->cursor, $relabeled->cursor);
        self::assertSame($rail->scroll, $relabeled->scroll);
        self::assertSame($rail->cards, $relabeled->cards);
    }

    public function testWithCursorClampsToLastCard(): void
    {
        $rail = new Rail('R', $this->cards(3));
        $moved = $rail->withCursor(99);

        self::assertSame(2, $moved->cursor, 'cursor clamped to last index');
    }

    public function testNewFactoryMatchesConstructor(): void
    {
        $byNew = Rail::new('R', $this->cards(2));
        $byNew2 = new Rail('R', $this->cards(2));

        self::assertSame($byNew->title, $byNew2->title);
        self::assertSame($byNew->cursor, $byNew2->cursor);
        self::assertSame($byNew->scroll, $byNew2->scroll);
        self::assertCount(2, $byNew->cards);
    }

    public function testWithCursorOnEmptyRailReturnsEmptyRail(): void
    {
        $rail = new Rail('R');
        $moved = $rail->withCursor(5);

        // On an empty rail, withCursor should return a rail with empty cards
        self::assertTrue($moved->isEmpty());
        self::assertSame(0, $moved->cursor);
        self::assertSame(0, $moved->scroll);
    }

    public function testPerRowEdgeCases(): void
    {
        // perRow should always return at least 1
        self::assertSame(1, Rail::perRow(1, 100, 2), 'always at least one card even if card is wider');
        self::assertSame(1, Rail::perRow(10, 10, 0), 'at least one even with zero spacing');
        self::assertSame(1, Rail::perRow(10, 10, -1), 'negative spacing treated as zero');

        // Exactly fitting
        self::assertSame(3, Rail::perRow(34, 10, 2), '(34+2)/(10+2) = 3');
    }

    public function testCardWidthFloorKeepsEveryRowInsideTheRail(): void
    {
        // sugar-gallery-005: cardWidth below 4 inflated perRow with the raw
        // value while each card re-clamped to 4 at paint — QA measured 88-cell
        // rows at railWidth=60, cardWidth=2 (fifteen 4-wide cards). One floor
        // now rules window and paint alike.
        $wide = (new Rail('R', $this->cards(20)))->render(60, false, 2, 1);
        foreach (array_slice(explode("\n", $wide), 1) as $line) {
            self::assertLessThanOrEqual(60, \SugarCraft\Style\Layout::width($line), 'floored window fits the rail');
        }

        // The row's cited edge: railWidth=27, cardWidth=3 — the unfloored
        // division promised five slots (28 painted cells); the floored one
        // fits four (22).
        $narrow = (new Rail('R', $this->cards(9)))->render(27, false, 3, 1);
        foreach (array_slice(explode("\n", $narrow), 1) as $line) {
            self::assertLessThanOrEqual(27, \SugarCraft\Style\Layout::width($line), 'every painted row ≤ railWidth');
        }
    }

    public function testDegenerateRailWidthAndSpacingClampOnceAtTheHead(): void
    {
        // sugar-gallery-021: the header clamped max(1, railWidth) while
        // perRow() ran the raw value — two disagreeing idioms inside one
        // method. The law is single-sourced now (render head + perRow mirror).
        self::assertSame(1, Rail::perRow(-5, 10, 2), 'a non-positive railWidth still yields one card');
        self::assertSame(15, Rail::perRow(60, 2, -3), 'cardWidth floors at 4 (intdiv(60, 4)); negative spacing floors at 0');
        self::assertSame(5, Rail::perRow(30, 6, -5), 'raw negative spacing used to tighten the divisor to 1 and promise 25 slots; floored to 0 it yields 5');

        $out = (new Rail('R', $this->cards(4)))->render(30, false, 6, 1, -5);
        // Spacing -5 clamps to 0: four 6-wide cards join to 24 cells, inside
        // the 30-cell rail, with no exceptions and no phantom fifth slot.
        $lines = explode("\n", $out);
        self::assertStringContainsString('○ R  (1/4)', $lines[0]);
        foreach (array_slice($lines, 1) as $line) {
            self::assertLessThanOrEqual(30, \SugarCraft\Style\Layout::width($line));
        }
    }

    public function testFocusedCardOnEmptyRail(): void
    {
        $rail = new Rail('R');
        self::assertNull($rail->focusedCard(), 'empty rail has no focused card');
    }

    public function testRenderWithCardsLargerThanPerRow(): void
    {
        // 10 cards with perRow=4 means 3 visible + scroll
        $rail = new Rail('R', $this->cards(10));
        $rail = $rail->moveCursor(5, 4); // cursor 5, scroll should adjust

        $out = $rail->render(50, true, 10, 2, 2);

        // Should contain all visible cards
        self::assertStringContainsString('Card 5', $out, 'focused card is visible');
        self::assertStringNotContainsString('Card 8', $out, 'card beyond visible window not rendered');
    }

    public function testMoveCursorNegativeDeltaClampsToZero(): void
    {
        $rail = new Rail('R', $this->cards(5));
        $moved = $rail->moveCursor(-10, 3);

        self::assertSame(0, $moved->cursor);
        self::assertSame(0, $moved->scroll);
    }

    public function testStoredGeometryDrivesTheMoveCursorWindow(): void
    {
        // sugar-gallery-001: with $perRow omitted, moveCursor() uses the
        // geometry stored by withGeometry() — and the window it scrolls into
        // agrees with the one render() paints at the same values.
        $rail = Rail::new('R', $this->cards(10))->withGeometry(50, 10, 2);

        $stored = $rail->moveCursor(6);
        $explicit = $rail->moveCursor(6, Rail::perRow(50, 10, 2));

        self::assertSame(6, $stored->cursor);
        self::assertSame(3, $stored->scroll);
        self::assertSame($explicit->scroll, $stored->scroll, 'stored geometry agrees with the explicit derivation');

        $frame = $stored->render(50, true, 10, 2, 2);
        self::assertStringContainsString('Card 3', $frame, 'the render window starts at the stored-geometry scroll');
        self::assertStringContainsString('Card 6', $frame, 'the focused card is inside the window');
        self::assertStringNotContainsString('Card 2', $frame, 'one card above the window stays unpainted');
    }

    public function testExplicitPerRowStillOverridesStoredGeometry(): void
    {
        $rail = Rail::new('R', $this->cards(10))->withGeometry(50, 10, 2); // stored perRow is 4

        $override = $rail->moveCursor(6, 2); // explicit 2-wide window scrolls further

        self::assertSame(5, $override->scroll, 'the explicit argument wins over stored geometry');
    }

    public function testMoveCursorWithoutGeometryOrPerRowFailsLoud(): void
    {
        $rail = new Rail('R', $this->cards(3));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs a $perRow argument or stored geometry');
        $rail->moveCursor(1);
    }

    public function testWithCardsWithSingleCard(): void
    {
        $rail = new Rail('R', $this->cards(1));
        $single = $rail->withCards([PosterCard::new('0', 'Only')]);

        self::assertSame(1, count($single->cards));
        self::assertSame('Only', $single->cards[0]->title);
        self::assertSame(0, $single->cursor, 'cursor reset to 0');
    }

    public function testWithCardNotFoundLeavesRailUnchanged(): void
    {
        $rail = new Rail('R', $this->cards(2));
        $unchanged = $rail->withCard(PosterCard::new('99', 'Ghost'));

        self::assertSame($rail, $unchanged, 'the receiver comes back byte-for-byte, same object');
        self::assertCount(2, $unchanged->cards);
        self::assertSame('Card 0', $unchanged->cards[0]->title);
        self::assertSame('Card 1', $unchanged->cards[1]->title);
    }

    public function testTheConstructorIsHandSpelledExactlyOnceInTheSource(): void
    {
        // M9 mirror of PosterCardCarriersTest: new() mirrors the constructor.
        // sugar-gallery-STEP-12 (sugar-gallery-024): carrying() no longer
        // rebuilds via a hand-spelled `new self(` — the sole internal rebuild
        // is the trusted clone path, so a hand-spelled reconstruction can
        // never return. A second CODE-site `new self(` would mean the
        // per-keystroke admission re-walk came back.
        $source = file_get_contents((new \ReflectionClass(Rail::class))->getFileName());
        self::assertIsString($source);
        $code = implode("\n", array_filter(
            explode("\n", $source),
            static fn (string $line): bool => !preg_match('/^\s*(\*|\/\/)/', $line),
        ));
        self::assertSame(1, substr_count($code, 'new self('), 'Rail gained a hand-rolled carrier reconstruction');
    }

    public function testCarryingRebuildsEveryFieldAndRefusesUnknownOnes(): void
    {
        $rail = (new Rail('Old', $this->cards(4)))->moveCursor(3, 2);
        $carrying = new \ReflectionMethod(Rail::class, 'carrying');

        $relabeled = $carrying->invoke($rail, ['title' => 'Sentinel']);
        self::assertSame('Sentinel', $relabeled->title);
        self::assertSame($rail->cards, $relabeled->cards);
        self::assertSame($rail->cursor, $relabeled->cursor);
        self::assertSame($rail->scroll, $relabeled->scroll);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a constructor field');
        $carrying->invoke($rail, ['scrollRow' => 1]);
    }

    public function testCarryingCarriesAllFiveConstructorFieldsIncludingGeometry(): void
    {
        // sugar-gallery-021: the snapshot rides get_object_vars, so EVERY
        // state field — including geometry, which the old hand-spelled list
        // could silently drop on a sixth-field addition — survives a carry.
        $rail = (new Rail('T', $this->cards(3), 1, 0))->withGeometry(40, 12, 3);
        $carrying = new \ReflectionMethod(Rail::class, 'carrying');
        $moved = $carrying->invoke($rail, ['cursor' => 2]);

        self::assertSame('T', $moved->title, 'title survives a cursor-only carry');
        self::assertSame($rail->cards, $moved->cards, 'cards survive a cursor-only carry');
        self::assertSame(2, $moved->cursorIndex());
        self::assertSame(0, $moved->scrollIndex(), 'scroll survives a cursor-only carry');
        self::assertSame(
            ['railWidth' => 40, 'cardWidth' => 12, 'spacing' => 3],
            $moved->geometry,
            'geometry survives a cursor-only carry',
        );
    }

    public function testTheConstructorCarriesFiveStateFieldsIntoEveryMutation(): void
    {
        // sugar-gallery-021 field-count word-pin (PosterGrid discipline): the
        // carry snapshot has exactly the constructor's fields as its source
        // of truth. A sixth constructor field lands here first.
        $ctor = new \ReflectionMethod(Rail::class, '__construct');

        self::assertCount(
            5,
            $ctor->getParameters(),
            'FIVE constructor fields — carrying() derives its snapshot from the properties themselves',
        );
    }

    public function testPartialGeometryRefusesAtConstructionNotAtMoveTime(): void
    {
        // sugar-gallery-036 base-red: `['railWidth' => 80]` sailed through
        // the constructor, then moveCursor() raw-read the missing keys —
        // undefined-index warnings plus a TypeError from perRow().
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("geometry is missing the 'cardWidth' key");

        new Rail('t', $this->cards(2), 0, 0, ['railWidth' => 80]);
    }

    public function testNonIntGeometryValueRefusesAtConstruction(): void
    {
        // sugar-gallery-036: the tuple is type-checked key-by-key at admission.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("geometry['cardWidth'] must be int, string given");

        new Rail('t', $this->cards(2), 0, 0, ['railWidth' => 80, 'cardWidth' => 'wide', 'spacing' => 2]);
    }

    public function testNegativeGeometryValueRefusesAtConstruction(): void
    {
        // sugar-gallery-036: negatives never reach perRow()'s flooring.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("geometry['spacing'] must be non-negative, -1 given");

        new Rail('t', $this->cards(2), 0, 0, ['railWidth' => 80, 'cardWidth' => 12, 'spacing' => -1]);
    }

    public function testMoveCursorSaturatesAtSentinelDeltasBeforeTheAddition(): void
    {
        // sugar-gallery-037, the PosterGrid::forward() saturation law on the
        // rail side: sentinel deltas clamp at the bounds without ever letting
        // the int sum overflow to float and TypeError a strict int carrier.
        $rail = (new Rail('T', $this->cards(5)))->withGeometry(30, 10, 2);

        $forward = $rail->moveCursor(PHP_INT_MAX);
        self::assertSame(4, $forward->cursorIndex(), 'no float, no TypeError at the forward sentinel');

        $back = $forward->moveCursor(-PHP_INT_MAX);
        self::assertSame(0, $back->cursorIndex(), 'no float, no TypeError at the backward sentinel');
        self::assertSame(0, $back->scrollIndex());

        self::assertSame(
            4,
            $forward->moveCursor(PHP_INT_MAX)->cursorIndex(),
            'saturation is an identity at the bound, not a re-clamp accident',
        );
    }

    public function testTheCounterOutlivesTheBulletUnderExtremeClip(): void
    {
        // sugar-gallery-038: at railWidth 8 the reserved chrome alone — the
        // 2-cell bullet and the 7-cell '  (1/3)' — already exceeds the
        // budget with the title fully yielded. The right-truncating safety
        // net used to eat the counter tail there, the exact data the
        // reservation exists to protect. The bullet is decoration: it goes
        // first, the counter stands whole.
        $frame = (new Rail('Movies Forever And Ever', $this->cards(3)))->render(8, true, 4, 1);
        $line = explode("\n", $frame)[0];
        self::assertStringEndsWith('(1/3)', $line, 'the counter is the last thing standing');
        self::assertLessThanOrEqual(8, Width::string($line));

        // One step narrower still, where even the bare counter cannot fit,
        // the safety net keeps the line inside the budget rather than
        // painting past the rail — the ellipsis is the only honest tail.
        $starved = (new Rail('T', $this->cards(3)))->render(6, true, 4, 1);
        self::assertLessThanOrEqual(6, Width::string(explode("\n", $starved)[0]));
    }

    public function testFrameHeightReservesTheRailFromGeometryNotAPaint(): void
    {
        // sugar-gallery-026 (G-4 default-leg): a diff-paint host sizes its
        // damage rect BEFORE the first render. The accessor is the declared
        // height; the pin compares it to the measured frame line by line.
        $bare = [PosterCard::new('0', 'Card 0'), PosterCard::new('1', 'Card 1')];
        $rail = new Rail('Browse', $bare);

        self::assertSame(4, $rail->frameHeight(2));
        self::assertSame(count(explode("\n", $rail->render(46, true, 10, 2))), $rail->frameHeight(2));

        // One bar anywhere raises the whole rail — joinHorizontal pads the
        // shorter blocks to the tallest, so reserving per-card would lie.
        $mixed = new Rail('Browse', [$bare[0], $bare[1]->withProgress(0.5)]);
        self::assertSame(5, $mixed->frameHeight(2));
        self::assertSame(5, count(explode("\n", $mixed->render(46, true, 10, 2))));

        // The bound is UPPER, never lower: railWidth 46 shows four of the
        // twelve cards, so card 11's bar reserves a line the paint omits —
        // the owner clears the spare, it is never unexpectedly inked.
        $many = array_fill(0, 12, $bare[0]);
        $many[11] = $bare[0]->withProgress(0.9);
        $wide = new Rail('Browse', $many);
        self::assertSame(5, $wide->frameHeight(2));
        self::assertSame(4, count(explode("\n", $wide->render(46, true, 10, 2))));

        // And the degenerate poster height rides the same floor render() does.
        self::assertSame(3, $rail->frameHeight(0));
        self::assertSame(3, count(explode("\n", $rail->render(46, true, 10, 0))));
    }

    public function testTheEmptyRailFramesAtTwoLinesForEveryPosterHeight(): void
    {
        // sugar-gallery-017: an empty rail paints the head line and the
        // '(no posters)' note — nothing else. frameHeight() must say 2 BEFORE
        // the paint, or a diff-paint host reserves rows the frame never
        // fills. The declared poster height scales nothing here.
        $empty = new Rail('Browse', []);

        self::assertSame(2, $empty->frameHeight(2));
        self::assertSame(2, $empty->frameHeight(0));
        self::assertSame(2, $empty->frameHeight(CardSize::new(10, 16)));
        self::assertSame(2, count(explode("\n", $empty->render(46, true, 10, 2))));
    }

    public function testTheFullRailFrameIsTheGoldenItWasAlwaysDocumentedToBe(): void
    {
        // sugar-gallery-026: every prior assertion sampled the frame (one
        // line, one substring). This is the whole picture, byte-pinned:
        // head with bullet, title and counter; two skeleton poster rows;
        // the padded title row. Locale pinned 'en' by setUp, geometry is
        // the README's, nothing about it is time- or width-mutable.
        $frame = (new Rail('Browse', $this->cards(3)))->render(46, true, 10, 2);

        self::assertSame(implode("\n", [
            '● Browse  (1/3)',
            '░░░░░░░░░░  ░░░░░░░░░░  ░░░░░░░░░░',
            '░░░░░░░░░░  ░░░░░░░░░░  ░░░░░░░░░░',
            '▸ Card 0      Card 1      Card 2  ',
        ]), $frame, 'md5 2504c6713e6eb66531d5ab0e5c4f36a0 — the whole rail, stamped after SG-S23 settled the yield priority');
    }

    public function testTheFocusMarkerAnchorsToTheCardNotTheSlot(): void
    {
        // sugar-gallery-018: the '▸' used to drift when art landed in the
        // rail — it rides the title row, which followed whatever height the
        // focused card's body happened to paint, so a skeleton→poster
        // transition moved the marker. The cure is PosterCard's geometry
        // law: EVERY body state — skeleton, padded or cropped poster rows,
        // the failed notice, an overlay reservation — emits exactly
        // $posterHeight rows, so the title row (and its marker) is pinned
        // to the card, never to the card's load state. This pin holds that
        // law: the marker's (row, cell) must survive splicing art into any
        // card at or before the cursor, under both clamp legs. Located
        // structurally, not by hand-spelled row math (the rail S12 lesson).
        $rail = new Rail('Browse', $this->cards(6), 3);
        $short = "AAAA\nBBBB\nCCCC"; // 3 < 4: the pad leg fires
        $tall = "1\n2\n3\n4\n5\n6";  // 6 > 4: the crop leg fires

        $frame = $rail->render(60, true, 10, 4, 2);
        $expect = self::markerCell($frame);
        $rows = count(explode("\n", $frame));
        self::assertSame([5, 36], $expect, 'head line + posterHeight lands the marker on card 3 column 0');

        foreach ([0, 1, 2, 3] as $j) { // every index at or before the cursor
            foreach ([$short, $tall] as $art) {
                $cards = $rail->cards;
                $cards[$j] = $cards[$j]->withPoster($art);
                $loaded = (new Rail('Browse', $cards, 3))->render(60, true, 10, 4, 2);

                self::assertSame($rows, count(explode("\n", $loaded)), 'loading card ' . $j . ' adds and sheds no rows');
                self::assertSame($expect, self::markerCell($loaded), 'the marker stayed on card 3, slot-deep');
            }
        }

        // And it really is the FOCUSED CARD's title row it stayed on — the
        // anchor is the card, marker glyph adjacent to its title, whatever
        // the other cards now paint.
        $late = $rail->cards;
        $late[0] = $late[0]->withPoster($tall);
        $late[1] = $late[1]->withPoster($short);
        self::assertStringContainsString('▸ Card 3', explode("\n", (new Rail('Browse', $late, 3))->render(60, true, 10, 4, 2))[$expect[0]]);
    }

    /**
     * Row index and visible-cell column of the single '▸' focus marker in a
     * rendered frame — ANSI-aware (each glyph advances by its own width),
     * so the pin locates the marker rather than counting bytes.
     *
     * @return array{int, int}
     */
    private static function markerCell(string $frame): array
    {
        foreach (explode("\n", $frame) as $row => $line) {
            $col = 0;
            foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $glyph) {
                if ($glyph === '▸') {
                    return [$row, $col];
                }
                $col += Width::string($glyph);
            }
        }

        self::fail('rendered frame carries no focus marker');
    }

    public function testAnOverWideRailIsCellClippedIntoTheRail(): void
    {
        // sugar-gallery-016: the perRow() floor of 1 let a card wider than
        // the rail paint at full width — 12-cell columns on a 6-cell rail —
        // breaking the class's own "every row fits the rail" invariant.
        // The clamp path now caps every emitted row at railWidth, and
        // fitsViewport() tells the host before the lie ever renders.
        $rail = Rail::new('R', $this->cards(3))->withGeometry(6, 12, 2);
        self::assertFalse($rail->fitsViewport(), 'a 6-wide rail cannot hold a 12-wide card');

        $frame = $rail->render(6, false, 12, 1);
        foreach (explode("\n", $frame) as $line) {
            self::assertLessThanOrEqual(6, Width::string($line), 'every clipped row stays inside the rail');
        }
    }

    public function testFitsViewportHonoursTheBoundaryAndTheFloors(): void
    {
        // Equal-width is THE fitting boundary: one column exactly the rail.
        self::assertTrue(Rail::new('R')->withGeometry(10, 10)->fitsViewport());
        // The render floors are respected: a sub-4 card still paints 4
        // wide, so a 3-wide rail cannot honestly hold it.
        self::assertFalse(Rail::new('R')->withGeometry(3, 3)->fitsViewport(), 'cardWidth floors at 4 against a 3-wide rail');
        // Explicit arguments always win over stored geometry — the same
        // override law moveCursor() applies to $perRow.
        self::assertTrue(Rail::new('R')->withGeometry(6, 12)->fitsViewport(railWidth: 20, cardWidth: 10));
    }

    public function testFitsViewportWithoutGeometryOrArgumentsFailsLoud(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs $railWidth/$cardWidth arguments or stored geometry');
        Rail::new('R')->fitsViewport();
    }

    public function testMovePathNeverReWalksTheCardList(): void
    {
        // sugar-gallery-024: the shared card-map shape law is an ingress rule.
        // The ONLY two CODE-sites calling assertCardList are the constructor
        // boundary and withCards() — a third would mean a carry re-walked N
        // cards again on every keystroke.
        $source = file_get_contents((new \ReflectionClass(Rail::class))->getFileName());
        self::assertIsString($source);
        $code = implode("\n", array_filter(
            explode("\n", $source),
            static fn (string $line): bool => !preg_match('/^\s*(\*|\/\/)/', $line),
        ));
        self::assertSame(2, substr_count($code, 'assertCardList('), 'a carry path re-adopted the O(N) admission walk');

        // Behavior: 2000-card rail answers a real move with the right window,
        // and the no-op move returns the RECEIVER — identity is the proof the
        // carry short-circuited (synced()'s law, sugar-gallery-024).
        $rail = new Rail('Bench', $this->cards(2000), 10, 5);
        $moved = $rail->moveCursor(1, 50);
        self::assertSame(11, $moved->cursorIndex());
        self::assertNotSame($rail, $moved, 'a real change still mints a fresh rail');

        $same = $moved->moveCursor(0, 50);
        self::assertSame($moved, $same, 'cursor and scroll unchanged — same object, zero rebuild');
    }

    public function testCarryKeepsGeometryAdmissionAndTheClampLaw(): void
    {
        // sugar-gallery-024: the cheap scalar geometry admission still gates
        // every override that swaps the tuple — trust removed the LIST re-walk,
        // not the state checks.
        $rail = new Rail('R', $this->cards(10), 3, 1);
        $carrying = new \ReflectionMethod(Rail::class, 'carrying');

        try {
            $carrying->invoke($rail, ['geometry' => ['railWidth' => 10]]);
            self::fail('a partial geometry tuple must not ride the trusted clone');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString("geometry is missing the 'cardWidth' key", $e->getMessage());
        }

        // Clamps ride the carry: withCursor past the end lands on the last
        // card, and the scroll-stays-at-most-cursor law pulls a stale deep
        // scroll UP when the cursor moves down past it (constructor law,
        // single-sourced in clampedWindow()).
        $clamped = $rail->withCursor(999);
        self::assertSame(9, $clamped->cursorIndex());
        self::assertSame(1, $clamped->scrollIndex(), 'a legal scroll below the new cursor is kept as-is');

        $down = $rail->withCursor(0);
        self::assertSame(0, $down->cursorIndex());
        self::assertSame(0, $down->scrollIndex(), 'scroll is pulled up to the cursor — never left stranded below it');

        // A carry to the ALREADY-current cursor is identity, not a rebuild.
        self::assertSame($rail, $rail->withCursor(3));
    }

    public function testRenderMarksOneZonePerVisibleRowWithStableIds(): void
    {
        // sugar-gallery-053: rail parity with the grid's click zones. Ids are
        // ABSOLUTE card indices — one zone per visible row, and the same row
        // keeps its id across scroll frames.
        $zones = ZoneManager::newGlobal();
        $rail = new Rail('R', $this->cards(10), 6, 3); // window [3..6] at perRow 4

        $zones->scan($rail->render(50, true, 10, 2, null, $zones));

        self::assertCount(4, array_filter(
            $zones->all(),
            static fn (Zone $zone): bool => str_starts_with($zone->id, 'rail:'),
        ), 'exactly one rail: zone per visible row');
        self::assertNotNull($zones->get('rail:3'), 'the window floor is hit-testable');
        self::assertNotNull($zones->get('rail:6'), 'the cursor row is hit-testable');
        self::assertNull($zones->get('rail:2'), 'a row scrolled off above the window carries no zone');

        $moved = $rail->moveCursor(2, 4); // cursor 8 → window [5..8]
        self::assertSame(8, $moved->cursorIndex());
        $zones->scan($moved->render(50, true, 10, 2, null, $zones));

        self::assertNotNull($zones->get('rail:5'), 'row 5 keeps its id across the scroll frame');
        self::assertNotNull($zones->get('rail:8'), 'the freshly exposed tail row is marked by absolute index');
    }

    public function testEmptyRailFrameMarksNoZones(): void
    {
        // sugar-gallery-053 (the empty branch): an empty rail has no rows, so
        // offering a manager marks nothing — the frame carries no sentinels
        // and scan() returns the bytes the unmarked host would paint, byte
        // for byte.
        $rail = new Rail('R', []);
        $plain = $rail->render(40, true, 10, 2);

        $zones = ZoneManager::newGlobal();
        $scanned = $zones->scan($rail->render(40, true, 10, 2, null, $zones));

        self::assertSame($plain, $scanned);
        self::assertSame([], $zones->all(), 'the empty-rail frame mints no hit zones');
    }
}
