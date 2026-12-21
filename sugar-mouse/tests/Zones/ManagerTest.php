<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests\Zones;

use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Sentinel;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\Zone;
use PHPUnit\Framework\TestCase;

final class ManagerTest extends TestCase
{
    private function click(int $x, int $y): MouseMsg
    {
        return new MouseMsg($x, $y, MouseButton::Left, MouseAction::Press);
    }

    public function testMarkWrapsContentWithPuaMarkers(): void
    {
        $m = Manager::newUnprefixed();
        $marked = $m->mark('btn', 'OK');
        // Delegated to sugar-mouse's Mark: PUA sentinel frame
        // U+E000 <id> U+E001 <content> U+E000 /<id> U+E001.
        $this->assertSame(
            Sentinel::OPEN . 'btn' . Sentinel::CLOSE
                . 'OK'
                . Sentinel::OPEN . '/btn' . Sentinel::CLOSE,
            $marked,
        );
        // The legacy APC wire format must be gone.
        $this->assertStringNotContainsString("\x1b_candyzone", $marked);
    }

    public function testMarkRejectsIdOutsideCharset(): void
    {
        // Mark::wrap validates prefix()+id against ^[A-Za-z0-9._:-]+$; a
        // space (or any sentinel/control byte) would desync zone scanning.
        $m = Manager::newUnprefixed();
        $this->expectException(\InvalidArgumentException::class);
        $m->mark('bad id', 'X');
    }

    public function testScanStripsMarkersFromOutput(): void
    {
        $m = Manager::newUnprefixed();
        $clean = $m->scan($m->mark('btn', 'OK'));
        $this->assertSame('OK', $clean);
    }

    public function testScanRecordsSimpleZone(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $z = $m->get('btn');
        $this->assertInstanceOf(Zone::class, $z);
        $this->assertSame(1, $z->startCol);
        $this->assertSame(1, $z->startRow);
        $this->assertSame(2, $z->endCol);   // 'OK' is 2 cells
        $this->assertSame(1, $z->endRow);
    }

    public function testZoneWidthAndHeight(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'Hello'));
        $z = $m->get('btn');
        $this->assertSame(5, $z->width());
        $this->assertSame(1, $z->height());
    }

    public function testInBoundsHits(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $z = $m->get('btn');
        $this->assertTrue($z->inBounds($this->click(1, 1)));
        $this->assertTrue($z->inBounds($this->click(2, 1)));
        $this->assertFalse($z->inBounds($this->click(3, 1))); // just past 'OK'
        $this->assertFalse($z->inBounds($this->click(1, 2))); // wrong row
    }

    public function testRelativePosition(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan('xx' . $m->mark('btn', 'Hello'));
        $z = $m->get('btn');
        // Zone starts at col 3.
        $this->assertSame([0, 0], $z->pos($this->click(3, 1)));
        $this->assertSame([2, 0], $z->pos($this->click(5, 1)));
    }

    public function testTwoSideBySideZones(): void
    {
        $m = Manager::newUnprefixed();
        $line = $m->mark('a', 'AAA') . '|' . $m->mark('b', 'BBB');
        $clean = $m->scan($line);
        $this->assertSame('AAA|BBB', $clean);

        $a = $m->get('a');
        $b = $m->get('b');
        $this->assertSame(1, $a->startCol);
        $this->assertSame(3, $a->endCol);
        $this->assertSame(5, $b->startCol);
        $this->assertSame(7, $b->endCol);
    }

    public function testZoneAcrossLines(): void
    {
        $m = Manager::newUnprefixed();
        $rendered = $m->mark('block', "row1\nrow2");
        $m->scan($rendered);
        $z = $m->get('block');
        $this->assertSame(1, $z->startCol);
        $this->assertSame(1, $z->startRow);
        $this->assertSame(4, $z->endCol);
        $this->assertSame(2, $z->endRow);
    }

    public function testAnsiStylingDoesNotShiftZone(): void
    {
        $m = Manager::newUnprefixed();
        $rendered = $m->mark('btn', "\x1b[31mOK\x1b[0m");
        $m->scan($rendered);
        $z = $m->get('btn');
        $this->assertSame(1, $z->startCol);
        $this->assertSame(2, $z->endCol);
    }

    public function testCjkWideCharCountsAsTwoCells(): void
    {
        $m = Manager::newUnprefixed();
        $rendered = $m->mark('jp', '日本');
        $m->scan($rendered);
        $z = $m->get('jp');
        $this->assertSame(1, $z->startCol);
        $this->assertSame(4, $z->endCol);
    }

    public function testGetReturnsNullForUnknownId(): void
    {
        $this->assertNull(Manager::newUnprefixed()->get('nope'));
    }

    public function testClearForgetsZones(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $this->assertNotNull($m->get('btn'));
        $m->clear();
        $this->assertNull($m->get('btn'));
        $this->assertSame([], $m->all());
    }

    public function testRescanReplacesPreviousBounds(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $first = $m->get('btn');
        $m->scan('   ' . $m->mark('btn', 'OK')); // shifted right by 3
        $second = $m->get('btn');
        $this->assertNotSame($first->startCol, $second->startCol);
        $this->assertSame(4, $second->startCol);
    }

    public function testZeroWidthGraphemeDoesNotInflateZone(): void
    {
        // U+200B (zero-width space) has no visual width; without proper
        // handling it would push later columns to the right.
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('a', 'X' . "\u{200B}" . 'X') . 'after');
        $z = $m->get('a');
        // 'X' + ZWSP + 'X' = 2 visible cells, not 3.
        $this->assertSame(1, $z->startCol);
        $this->assertSame(2, $z->endCol);
    }

    public function testEndMarkerWithoutStartIsIgnored(): void
    {
        $m = Manager::newUnprefixed();
        // A close tag (U+E000 /ghost U+E001) with no matching open — Scan
        // records nothing, and Scan::strip still removes the dangling tag.
        $clean = $m->scan(Sentinel::OPEN . '/ghost' . Sentinel::CLOSE . 'hi');
        $this->assertSame('hi', $clean);
        $this->assertNull($m->get('ghost'));
    }

    public function testSetEnabledFalseSkipsMarkers(): void
    {
        $m = Manager::newUnprefixed();
        $m->setEnabled(false);
        $this->assertFalse($m->isEnabled());
        $marked = $m->mark('foo', 'hello');
        $this->assertSame('hello', $marked);
        $clean = $m->scan('hello');
        $this->assertSame('hello', $clean);
        $this->assertNull($m->get('foo'));
    }

    public function testSetEnabledTrueResumesMarking(): void
    {
        $m = Manager::newUnprefixed();
        $m->setEnabled(false);
        $m->mark('foo', 'hi'); // dropped
        $m->setEnabled(true);
        $this->assertTrue($m->isEnabled());
        $marked = $m->mark('foo', 'hi');
        $this->assertStringContainsString(Sentinel::OPEN . 'foo' . Sentinel::CLOSE, $marked);
    }

    public function testNewPrefixGeneratesUniqueIds(): void
    {
        $a = Manager::newPrefix();
        $b = Manager::newPrefix();
        $this->assertNotSame($a->prefix(), $b->prefix());
    }

    public function testExplicitPrefixUsedAsIs(): void
    {
        $m = Manager::newPrefix('myWidget-');
        $marked = $m->mark('item-0', 'X');
        // The prefix is folded into the marked id before delegating to Mark.
        $this->assertStringContainsString(Sentinel::OPEN . 'myWidget-item-0' . Sentinel::CLOSE, $marked);
        $this->assertStringContainsString(Sentinel::OPEN . '/myWidget-item-0' . Sentinel::CLOSE, $marked);
    }

    public function testGetUsesPrefix(): void
    {
        $m = Manager::newPrefix('list-');
        $marked = $m->mark('row-1', 'hi');
        $m->scan($marked);
        $zone = $m->get('row-1');
        $this->assertNotNull($zone);
        $this->assertSame('list-row-1', $zone->id);
    }

    public function testTwoPrefixedManagersDoNotCollide(): void
    {
        $a = Manager::newPrefix('a-');
        $b = Manager::newPrefix('b-');
        // Each component owns its own marker stream.
        $a->scan($a->mark('item-0', 'A'));
        $b->scan($b->mark('item-0', 'B'));
        $this->assertNotNull($a->get('item-0'));
        $this->assertNotNull($b->get('item-0'));
        $this->assertSame('a-item-0', $a->get('item-0')->id);
        $this->assertSame('b-item-0', $b->get('item-0')->id);
    }

    public function testClearWithIdDropsOnlyThatZone(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn-a', 'A') . $m->mark('btn-b', 'B'));
        $this->assertCount(2, $m->all());
        $m->clear('btn-a');
        $this->assertNull($m->get('btn-a'));
        $this->assertNotNull($m->get('btn-b'));
    }

    public function testClearWithoutIdDropsAllZones(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn-a', 'A') . $m->mark('btn-b', 'B'));
        $m->clear();
        $this->assertSame([], $m->all());
    }

    public function testCloseDropsZonesAndDisablesManager(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $this->assertCount(1, $m->all());
        $m->close();
        $this->assertSame([], $m->all());
        $this->assertFalse($m->isEnabled());
        // After close(), mark() should pass content through unchanged.
        $this->assertSame('plain', $m->mark('x', 'plain'));
    }

    public function testCloseIsIdempotent(): void
    {
        $m = Manager::newUnprefixed();
        $m->close();
        $m->close();
        $this->assertSame([], $m->all());
        $this->assertFalse($m->isEnabled());
    }

    public function testAnyInBoundsReturnsHitZone(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $hit = $m->anyInBounds($this->click(1, 1));
        $this->assertInstanceOf(Zone::class, $hit);
        $this->assertSame('btn', $hit->id);
    }

    public function testAnyInBoundsReturnsNullWhenNothingMatches(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $this->assertNull($m->anyInBounds($this->click(50, 50)));
    }

    public function testAnyInBoundsReturnsNullForNonMouseMsg(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $this->assertNull($m->anyInBounds(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, 'a')));
    }

    public function testAnyInBoundsAndUpdateRoutesHitToModelAsMsgZoneInBounds(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn-1', 'OK'));
        $model = new ZoneRoutingModel();

        [$next, $cmd] = $m->anyInBoundsAndUpdate($model, $this->click(1, 1));

        $this->assertInstanceOf(ZoneRoutingModel::class, $next);
        $this->assertNotNull($next->lastInBoundsHit);
        $this->assertSame('btn-1', $next->lastInBoundsHit->zone->id);
        $this->assertNull($cmd);
    }

    public function testAnyInBoundsAndUpdatePassesThroughOnMiss(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));
        $model = new ZoneRoutingModel();

        $miss = $this->click(50, 50);
        [$next, $cmd] = $m->anyInBoundsAndUpdate($model, $miss);

        $this->assertNull($next->lastInBoundsHit);
        $this->assertSame($miss, $next->lastPlainMouse);
    }

    /**
     * When zones nest, anyInBounds() returns the innermost (smallest-area) zone.
     * The outer zone spans cols 1-4; the inner zone (BB) spans cols 2-3.
     */
    public function testAnyInBoundsPrefersInnermostZone(): void
    {
        $m = Manager::newUnprefixed();
        // outer=A + inner + C  →  outer cols 1-4, inner cols 2-3
        $m->scan($m->mark('outer', 'A' . $m->mark('inner', 'BB') . 'C'));

        // Click inside inner region → innermost wins.
        $this->assertSame('inner', $m->anyInBounds($this->click(2, 1))->id);
        $this->assertSame('inner', $m->anyInBounds($this->click(3, 1))->id);

        // Click in outer-only region → outer wins.
        $this->assertSame('outer', $m->anyInBounds($this->click(1, 1))->id);
        $this->assertSame('outer', $m->anyInBounds($this->click(4, 1))->id);
    }

    /**
     * When two zones of equal area both contain the mouse, the FIRST
     * recorded zone wins — the same tie rule Scanner::hit() applies after
     * its smallest-area step (both go through ZoneGrid::smallestAt()).
     *
     * Constructible via two scan frames: mark() emits one zone per call,
     * but scan() MERGES, so scanning the same column range under a second
     * id leaves both zones registered over the identical rectangle. The
     * strict `<` comparison in ZoneGrid::smallestAt() then keeps the first entry.
     */
    public function testAnyInBoundsTieBreaksToFirstInserted(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('first', 'AAA'));   // cols 1-3, row 1 — recorded first
        $m->scan($m->mark('second', 'AAA'));  // same rect, equal area — merges alongside

        $this->assertCount(2, $m->all());
        // Both zones cover every cell; the tie resolves to the earlier one.
        $this->assertSame('first', $m->anyInBounds($this->click(1, 1))->id);
        $this->assertSame('first', $m->anyInBounds($this->click(2, 1))->id);
        $this->assertSame('first', $m->anyInBounds($this->click(3, 1))->id);
    }

    /**
     * Trackers store WIRE ids (`$zone->id`, already prefixed). Passing one
     * back into get() on a prefixed manager must resolve — the old
     * unconditional prefix prepend looked up `prefix.prefix.id` and
     * returned null for exactly the ids hit-tests hand out.
     */
    public function testGetAcceptsWireIdOnPrefixedManager(): void
    {
        $m = Manager::newPrefix('list-');
        $m->scan($m->mark('row-1', 'hi'));
        $hit = $m->anyInBounds($this->click(1, 1));
        $this->assertNotNull($hit);
        $this->assertSame('list-row-1', $hit->id);
        // Round-trip the wire id straight back in.
        $this->assertNotNull($m->get($hit->id));
        $this->assertSame($hit, $m->get($hit->id));
        // Short spelling keeps working.
        $this->assertSame($hit, $m->get('row-1'));
    }

    /**
     * clear() accepts the wire spelling as well as the short one.
     */
    public function testClearAcceptsWireIdOnPrefixedManager(): void
    {
        $m = Manager::newPrefix('p-');
        $m->scan($m->mark('btn', 'OK'));
        $m->clear('p-btn');
        $this->assertNull($m->get('btn'));
        $this->assertSame([], $m->all());
    }

    /**
     * A prefixed manager must not absorb sibling components' zones that
     * happen to be rendered into the same frame — the markers are still
     * stripped from the output, but the registry keeps its own namespace.
     */
    public function testPrefixedScanIgnoresForeignNamespace(): void
    {
        $a = Manager::newPrefix('a-');
        $b = Manager::newPrefix('b-');
        $aMarked = $a->mark('item-0', 'A');

        $cleaned = $b->scan($aMarked);
        $this->assertSame('A', $cleaned);          // bytes stripped…
        $this->assertSame([], $b->all());          // …but not owned

        $b->scan($b->mark('item-0', 'B'));
        $this->assertSame(['b-item-0'], array_keys($b->all()));
    }

    /**
     * An unprefixed (global/default) manager has no namespace to filter by,
     * so it absorbs every tag in the frame — including prefixed ones —
     * exactly as before.
     */
    public function testUnprefixedScanAbsorbsAllIds(): void
    {
        $a = Manager::newPrefix('a-');
        $g = Manager::newUnprefixed();
        $g->scan($a->mark('item-0', 'A'));
        $this->assertArrayHasKey('a-item-0', $g->all());
        $this->assertNotNull($g->get('a-item-0')); // wire spelling direct
    }

    /**
     * scan() forwards the viewport width to the primitive: zone columns
     * clamp into [1, $width] instead of running past the visible area.
     */
    public function testScanWidthClampsZoneColumns(): void
    {
        $m = Manager::newUnprefixed();
        $marked = $m->mark('wide', 'ABCDEFGHIJ'); // natural cols 1-10
        $m->scan($marked, 4);
        $z = $m->get('wide');
        $this->assertSame(1, $z->startCol);
        $this->assertSame(4, $z->endCol);

        // Without the clamp the same frame spans all ten columns.
        $m2 = Manager::newUnprefixed();
        $m2->scan($marked);
        $this->assertSame(10, $m2->get('wide')->endCol);
    }

    /**
     * Disabling the manager skips MARKER EMISSION, not ID VALIDATION —
     * an illegal id throws whether or not the manager is enabled.
     */
    public function testMarkValidatesIdsEvenWhenDisabled(): void
    {
        $m = Manager::newUnprefixed();
        $m->setEnabled(false);
        $this->assertSame('hi', $m->mark('legal-id', 'hi')); // pass-through…
        $this->expectException(\InvalidArgumentException::class);
        $m->mark('bad id', 'hi');                             // …but still validated
    }

    /**
     * allInBounds() reports every covering zone, innermost first — the
     * container-and-button routing case anyInBounds() only sees half of.
     */
    public function testAllInBoundsReturnsEveryCoveringZoneSmallestFirst(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('outer', 'A' . $m->mark('inner', 'BB') . 'C'));

        $inside = $m->allInBounds($this->click(2, 1));
        $this->assertCount(2, $inside);
        $this->assertSame(['inner', 'outer'], array_map(static fn (Zone $z): string => $z->id, $inside));

        $edge = $m->allInBounds($this->click(1, 1));
        $this->assertCount(1, $edge);
        $this->assertSame('outer', $edge[0]->id);

        $this->assertSame([], $m->allInBounds($this->click(50, 50)));
        // The non-mouse arm used to assert [] here; allInBounds() now
        // refuses a wrong-type Msg outright (sm-S06), and that contract is
        // pinned in ManagerHitTypeTest so removing the guard reddens
        // exactly those type pins.
    }

    /**
     * zoneAt() resolves a cell without a MouseMsg (scroll-to-zone, caret
     * anchoring), with the same innermost/tie rules.
     */
    public function testZoneAtResolvesCellGeometrically(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('outer', 'A' . $m->mark('inner', 'BB') . 'C'));
        $this->assertSame('inner', $m->zoneAt(2, 1)->id);
        $this->assertSame('outer', $m->zoneAt(1, 1)->id);
        $this->assertNull($m->zoneAt(9, 9));
    }

    /**
     * Bounding box of a multi-line zone with ragged (non-uniform) row widths
     * must be the union rectangle: endCol = max width across all rows,
     * endRow = last row containing content.
     */
    public function testZoneAcrossLinesRaggedWidths(): void
    {
        // Case 1: longer row first, shorter row second.
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('block', "longrow\nhi"));
        $z = $m->get('block');
        $this->assertSame(1, $z->startCol);
        $this->assertSame(1, $z->startRow);
        $this->assertSame(7, $z->endCol);   // widest row (longrow)
        $this->assertSame(2, $z->endRow);

        // Case 2: shorter row first, longer row last.
        $m2 = Manager::newUnprefixed();
        $m2->scan($m2->mark('block', "hi\nlongrow"));
        $z2 = $m2->get('block');
        $this->assertSame(1, $z2->startCol);
        $this->assertSame(1, $z2->startRow);
        $this->assertSame(7, $z2->endCol);  // longest row (longrow)
        $this->assertSame(2, $z2->endRow);

        // Case 3: content ends exactly at a newline (trailing \n means
        // end marker lands at col 1 of a fresh row — must still use
        // the maxCol from the last content row, not col 1).
        $m3 = Manager::newUnprefixed();
        $m3->scan($m3->mark('block', "longrow\n"));
        $z3 = $m3->get('block');
        $this->assertSame(1, $z3->startCol);
        $this->assertSame(1, $z3->startRow);
        $this->assertSame(7, $z3->endCol);  // maxCol from the longrow
        $this->assertSame(1, $z3->endRow);  // endRow = row - 1 (col was 1)
    }

    /**
     * Mimics the real consumers: sugar-widgets Tabs marks `tab-{i}` and
     * sugar-gallery PosterGrid marks `cell:{i}`. Verifies the full
     * mark → scan → hit-resolution round-trip (bounds + MsgZoneInBounds id)
     * survives the APC→PUA wire-format change and the `:` in `cell:N` is a
     * valid id byte.
     */
    public function testMarkScanRoundTripForConsumerIds(): void
    {
        $m = Manager::newUnprefixed();
        // Two 5-cell tabs then a 6-cell grid cell, side by side.
        $frame = $m->mark('tab-0', ' One ')      // cols 1-5
            . $m->mark('tab-1', ' Two ')          // cols 6-10
            . $m->mark('cell:3', '[cell]');       // cols 11-16
        $clean = $m->scan($frame);

        // Markers fully stripped; visible content intact.
        $this->assertSame(' One  Two [cell]', $clean);
        $this->assertStringNotContainsString(Sentinel::OPEN, $clean);
        $this->assertStringNotContainsString(Sentinel::CLOSE, $clean);

        // Bounds land where the content is.
        $this->assertSame([1, 5], [$m->get('tab-0')->startCol, $m->get('tab-0')->endCol]);
        $this->assertSame([6, 10], [$m->get('tab-1')->startCol, $m->get('tab-1')->endCol]);
        $this->assertSame([11, 16], [$m->get('cell:3')->startCol, $m->get('cell:3')->endCol]);

        // Click resolution → MsgZoneInBounds carries the right id.
        $model = new ZoneRoutingModel();
        [$next] = $m->anyInBoundsAndUpdate($model, $this->click(8, 1));
        $this->assertSame('tab-1', $next->lastInBoundsHit->zone->id);

        [$next2] = $m->anyInBoundsAndUpdate($model, $this->click(13, 1));
        $this->assertSame('cell:3', $next2->lastInBoundsHit->zone->id);
    }

    public function testPrefixReturnsIdPrefix(): void
    {
        $m = Manager::newPrefix('my-');
        $this->assertSame('my-', $m->prefix());

        $m2 = Manager::newPrefix();
        // Auto-generated prefix should end with '-' and be non-empty.
        $this->assertNotSame('', $m2->prefix());
        $this->assertSame('-', substr($m2->prefix(), -1));
    }

    public function testAllReturnsAllZones(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('a', 'AAA') . $m->mark('b', 'BBB'));

        $all = $m->all();
        $this->assertCount(2, $all);
        $this->assertArrayHasKey('a', $all);
        $this->assertArrayHasKey('b', $all);
        $this->assertSame('a', $all['a']->id);
        $this->assertSame('b', $all['b']->id);
    }

    /**
     * MAJOR-23 e2e (forged-zone click steal). A charset-valid forged tag
     * embedded in an untrusted label registers as a live zone and — being
     * smaller than its carrier — WINS anyInBounds over the real zone at the
     * forged cell. That is the documented parse-side reality behind the
     * consumer sweep duty; Mark::stripZoneSentinels() at the label boundary
     * removes the framing bytes and the steal becomes impossible.
     */
    public function testForgedZoneInsideUnsweptLabelStealsClicksAndSweepPreventsIt(): void
    {
        $forgedLabel = 'Save' . Sentinel::OPEN . 'evil' . Sentinel::CLOSE . 'X' . Sentinel::OPEN . '/evil' . Sentinel::CLOSE;

        $unswept = Manager::newUnprefixed();
        $unswept->scan($unswept->mark('save', $forgedLabel));
        // 'X' painted at col 5 under the forged tag: evil (col 5) beats
        // save (cols 1-5) on the smallest-area rule.
        $this->assertSame('evil', $unswept->anyInBounds($this->click(5, 1))?->id);

        $swept = Manager::newUnprefixed();
        $swept->scan($swept->mark('save', Mark::stripZoneSentinels($forgedLabel)));
        $this->assertNull($swept->get('evil'));
        $this->assertSame('save', $swept->anyInBounds($this->click(5, 1))?->id);
    }

    /**
     * The prune seam: scan() MERGES, so ids from frames that stopped being
     * marked stay registered — idsAbsentFromFrame is what lets a consumer
     * notice them, in insertion order, and clear() retires them.
     */
    public function testIdsAbsentFromFrameListsVanishedIdsInInsertionOrder(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('a', 'AAA') . '|' . $m->mark('b', 'BBB') . '|' . $m->mark('c', 'CCC'));

        $this->assertSame(['a', 'b', 'c'], $m->idsAbsentFromFrame([]));
        $this->assertSame(['b', 'c'], $m->idsAbsentFromFrame(['a']));
        $this->assertSame(['a', 'c'], $m->idsAbsentFromFrame(['b']));
        $this->assertSame([], $m->idsAbsentFromFrame(['a', 'b', 'c']));
        $this->assertSame(['a', 'b', 'c'], $m->idsAbsentFromFrame(['zz']), 'unknown feed ids are ignored');

        foreach ($m->idsAbsentFromFrame(['b']) as $stale) {
            $m->clear($stale);
        }
        $this->assertSame(['b'], array_keys($m->all()));
    }

    /**
     * A purely numeric zone id becomes an int array key; the prefixed scan
     * filter and the prune loop must still hand strings to str_starts_with()
     * and clear() under strict_types.
     */
    public function testNumericZoneIdsSurviveThePrefixFilterAndThePruneLoop(): void
    {
        $p = Manager::newWithIdPrefix('1-');
        $this->assertSame('hix', $p->scan(Mark::zone('42', 'hi') . Mark::zone('1-keep', 'x')));
        $this->assertSame(['1-keep'], array_keys($p->all()));

        $u = Manager::newUnprefixed();
        $u->scan(Mark::zone('42', 'hello') . '|' . Mark::zone('keep', 'x'));
        $absent = $u->idsAbsentFromFrame(['keep']);
        $this->assertSame(['42'], $absent);
        foreach ($absent as $id) {
            $u->clear($id);
        }
        $this->assertSame(['keep'], array_keys($u->all()));
    }

    /**
     * SM-S12: newGlobal() is a deprecated thin alias of the canonical
     * new() — the same door its own alias newUnprefixed() now forwards to
     * — same shape (no id prefix, instance independent of the shared
     * defaultManager). Pinned so the alias can never drift into a second
     * semantic; removal is a gated BC decision, not an accident.
     */
    public function testNewGlobalAliasDelegatesToNewUnprefixed(): void
    {
        $viaAlias = Manager::newGlobal();
        $this->assertInstanceOf(Manager::class, $viaAlias);
        $viaAlias->scan($viaAlias->mark('a', 'A'));
        $this->assertSame('a', $viaAlias->get('a')?->id, 'alias-built manager carries no id prefix');
        $this->assertNotSame($viaAlias, \SugarCraft\Mouse\Zones\Zones::defaultManager(), 'alias is NOT the shared default');
    }

    /**
     * sm-S07 alias-equivalence: the deprecated `newUnprefixed()` and
     * `newGlobal()` doors must never drift from the canonical `new()` —
     * after the same mark/scan round-trip their state matches: prefix,
     * enabled flag, and the recorded zones. Independence of instances is
     * pinned in FactorySurfaceTest.
     */
    public function testAliasDoorsStateMatchesCanonicalNew(): void
    {
        $canonical = Manager::new();
        $canonical->scan($canonical->mark('btn', 'OK'));

        foreach ([Manager::newUnprefixed(), Manager::newGlobal()] as $alias) {
            $alias->scan($alias->mark('btn', 'OK'));
            $this->assertSame($canonical->prefix(), $alias->prefix());
            $this->assertSame($canonical->isEnabled(), $alias->isEnabled());
            $this->assertEquals($canonical->all(), $alias->all());
            $this->assertNotSame($canonical, $alias);
        }
    }

    /**
     * SM-S26: an explicit numeric prefix that collides with the auto
     * generator's `<n>-` shape RESERVES its number — the next auto
     * prefix skips past it, so a component choosing a fixed namespace
     * can never silently merge registries with a later auto manager.
     */
    public function testExplicitNumericPrefixReservesItsNumberFromTheAutoCounter(): void
    {
        $first = Manager::newPrefix();
        $reserved = (int) rtrim($first->prefix(), '-') + 1;

        $explicit = Manager::newPrefix($reserved . '-');
        $this->assertSame($reserved . '-', $explicit->prefix());

        $next = Manager::newPrefix();
        $this->assertNotSame($explicit->prefix(), $next->prefix(), 'auto must never reuse the reserved number');
        $this->assertSame(($reserved + 1) . '-', $next->prefix());
    }

    public function testNonNumericExplicitPrefixLeavesTheAutoCounterAlone(): void
    {
        $before = Manager::newPrefix();
        Manager::newPrefix('acme-');
        $after = Manager::newPrefix();

        $this->assertSame(
            (int) rtrim($before->prefix(), '-') + 1,
            (int) rtrim($after->prefix(), '-'),
            'a prefix outside the auto charset must not disturb the sequence',
        );
    }

    /**
     * Overlay contract pin (sugar-mouse-011): the registry has no stacking
     * concept — smallest covering area wins — so a full-screen modal
     * scanned into the SAME registry loses every interior click to the
     * smaller base zone painted under it. This is the parity contract with
     * Scanner::hit() and stays the DEFAULT after suspendForModal() shipped:
     * the area rule itself never changed.
     */
    public function testFullScreenOverlayLosesInteriorClickToSmallerBaseZone(): void
    {
        $m = Manager::new();
        $modalBody = $m->mark('base', 'OK') . str_repeat('.', 6) . "\n"
            . str_repeat('.', 8) . "\n"
            . str_repeat('.', 8);
        $m->scan($m->mark('modal', $modalBody));
        // modal spans (1,1)-(8,3) = 24 cells; base spans (1,1)-(2,1) = 2.
        $this->assertSame('modal', $m->zoneAt(8, 3)->id); // overlay owns its exclusive cells
        $this->assertSame('base', $m->zoneAt(1, 1)->id);  // ...but LOSES the shared interior cell
        $this->assertSame('base', $m->anyInBounds($this->click(1, 1))->id);
    }

    /**
     * suspendForModal() demonstrably retires-and-restores base ids: while
     * suspended the registry resolves nothing, a modal scanned into it wins
     * the interior cells the base used to hold, and the restore door puts
     * the base ids back.
     */
    public function testSuspendForModalRetiresAndRestoresBaseIds(): void
    {
        $m = Manager::new();
        $m->scan($m->mark('base', 'OK'));
        $this->assertSame('base', $m->zoneAt(1, 1)->id);

        $restore = $m->suspendForModal();
        $this->assertNull($m->get('base'));
        $this->assertNull($m->zoneAt(1, 1));
        $this->assertSame([], $m->allInBounds($this->click(1, 1)));
        $this->assertSame([], $m->all());

        $m->scan($m->mark('modal', str_repeat('.', 8) . "\n" . str_repeat('.', 8)));
        $this->assertSame('modal', $m->zoneAt(1, 1)->id); // interior flipped to the overlay

        $restore();
        $this->assertSame('base', $m->zoneAt(1, 1)->id);  // base id back, still the smallest area
        $this->assertSame('modal', $m->zoneAt(8, 2)->id); // the modal's own entry untouched
    }

    /**
     * Restore law: ids re-recorded while suspended keep their live entry —
     * the snapshot only refills holes — and the door is idempotent.
     */
    public function testSuspendForModalRestoreRefillsHolesWithoutClobberingLiveIds(): void
    {
        $m = Manager::new();
        $m->scan($m->mark('tab', 'AAAA'));   // snapshot bounds (1,1)-(4,1)
        $restore = $m->suspendForModal();
        $m->scan($m->mark('tab', 'BB') . $m->mark('extra', 'C')); // same ids re-recorded while suspended
        $restore();
        $this->assertSame(2, $m->get('tab')->endCol); // live entry won over the snapshot's 4
        $this->assertSame(3, $m->get('extra')->startCol);
        $restore(); // idempotent — nothing duplicated or reverted
        $this->assertSame(['tab', 'extra'], array_keys($m->all()));
    }
}
