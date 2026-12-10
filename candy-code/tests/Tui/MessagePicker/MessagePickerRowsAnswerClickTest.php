<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\MessagePicker;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\MessagePicker\MessagePicker;

/**
 * D23 (plan :203) MessagePicker row zones — the painted-geometry twin.
 *
 * The widget paints a centered box through sugar-overlay (its seat
 * composites it at CENTER); the zones() contract hands the seat block-local
 * spans, so the pins below check the spans against the view() bytes
 * themselves: every declared row must be the block line it claims, and
 * naturalSize() must agree with what Veil is about to measure.
 *
 * @see MessagePicker::zones()
 * @see \SugarCraft\Code\Tui\Renderer::renderMessagePicker()
 */
final class MessagePickerRowsAnswerClickTest extends TestCase
{
    /** Newest-first fixture prompts; painted top-to-bottom in this order. */
    private const PROMPTS = ['third', 'second', 'first'];

    public function testTheDeclaredRowsAreTheBlockLinesTheyClaim(): void
    {
        $picker = MessagePicker::open(self::PROMPTS);
        $block = explode("\n", $picker->view(100, 30, Theme::byName('dark')));
        $zones = $picker->zones(100, 30);

        self::assertNotSame([], $zones, 'three painted rows must each carry a zone');
        foreach ($zones as [$row, $from, $to, $id]) {
            self::assertStringStartsWith(MessagePicker::ZONE_PREFIX, $id);
            $ordinal = (int) substr($id, strlen(MessagePicker::ZONE_PREFIX));
            $needle = self::PROMPTS[$ordinal] ?? self::fail('zone id names no prompt');
            self::assertSame(0, $from, 'the zone starts at the block edge');
            self::assertGreaterThan($from, $to, 'the zone covers at least one cell');
            self::assertStringContainsString($needle, $block[$row], 'zone row lands on its painted line');
        }
    }

    public function testTheZoneNamespaceHoldsOnlyThePaintedWindow(): void
    {
        // Four prompts, a three-row window, the bottom selected: the first
        // row scrolls out and a "more above" rail takes its place in the
        // box — the rail is chrome, not a row, and must stay unclickable.
        $picker = MessagePicker::open(['fourth', 'third', 'second', 'first']);
        foreach ([1, 2, 3] as $ignored) {
            [$picker] = $picker->update(new KeyMsg(KeyType::Down));
        }

        $ids = array_map(static fn (array $zone): string => $zone[3], $picker->zones(100, 8));

        self::assertSame(
            [
                MessagePicker::ZONE_PREFIX . '1',
                MessagePicker::ZONE_PREFIX . '2',
                MessagePicker::ZONE_PREFIX . '3',
            ],
            $ids,
            'only the painted window answers; ordinal 0 scrolled out',
        );
    }

    public function testNaturalSizeAgreesWithThePaintedBlock(): void
    {
        $picker = MessagePicker::open(self::PROMPTS);
        $block = explode("\n", $picker->view(100, 30, Theme::byName('dark')));
        [$cols, $rows] = $picker->naturalSize(100, 30);

        self::assertSame(count($block), $rows, 'Veil must know the box height before compositing');
        $widest = 0;
        foreach ($block as $line) {
            $widest = max($widest, Width::string($line));
        }

        self::assertSame($widest, $cols, 'naturalSize must match the widest block line');
    }

    public function testAClickSetsTheHighlightToTheRowItLandsOn(): void
    {
        $picker = MessagePicker::open(self::PROMPTS);

        $moved = $picker->click(MessagePicker::ZONE_PREFIX . '2');

        self::assertNotSame($picker, $moved, 'a click on a quiet row moves the highlight');
        self::assertSame('first', $moved->selectedRow()['prompt'] ?? null, 'ordinal 2 is the last prompt');
    }

    public function testAClickNeverActivatesAndNeverEditsTheQuery(): void
    {
        $picker = MessagePicker::open(self::PROMPTS);

        $moved = $picker->click(MessagePicker::ZONE_PREFIX . '1');

        self::assertSame(
            $picker->matches(),
            $moved->matches(),
            'a click selects; the hit list itself is the query business',
        );
        self::assertNotNull($moved->selectedRow(), 'the box stays open — an accept rides Enter alone');
    }

    public function testAStaleOrMalformedZoneSelectsNothing(): void
    {
        $picker = MessagePicker::open(self::PROMPTS);

        foreach ([
            MessagePicker::ZONE_PREFIX . '99',
            MessagePicker::ZONE_PREFIX . '0',
            'tools:1',
            'msg-row:2abc',
        ] as $id) {
            self::assertSame($picker, $picker->click($id), "zone '{$id}' must be inert");
        }
    }
}
