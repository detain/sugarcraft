<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionProperty;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Transcript\TranscriptBlockCache;
use SugarCraft\Code\Tui\Transcript\TranscriptFill;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;

/**
 * A long transcript met at a new width: the frame paints its end, the rest is
 * laid out in slices between frames, and scrolling lays out what is missing.
 * Whatever is on screen is what the whole render shows.
 *
 * @see \SugarCraft\Code\Tui\Transcript\TranscriptPass
 */
final class TranscriptTailTest extends TestCase
{
    use HomeSandboxTrait;

    private string $home = '';

    private int $told = 0;

    protected function setUp(): void
    {
        $this->home = $this->useHomeSandbox(sys_get_temp_dir() . '/render_tail_home_' . uniqid('', true));
        Renderer::clearZones();
        Renderer::setTranscriptWindowCheck(false);
        self::dropBlockCache();
        Renderer::leaveRowsTo(function (): void {
            $this->told++;
        });
    }

    protected function tearDown(): void
    {
        Renderer::leaveRowsTo(null);
        Renderer::setTranscriptWindowCheck(getenv('CANDY_CODE_TRANSCRIPT_WINDOW_CHECK') === '1');
        self::dropBlockCache();
        Renderer::clearZones();
        $this->restoreHomeSandbox();
        @rmdir($this->home);
    }

    private static function dropBlockCache(): void
    {
        (new ReflectionProperty(Renderer::class, 'blockCache'))->setValue(null, null);
    }

    /** @return list<Message> about $rows rows of every common kind, activity runs and a compaction among them */
    private static function history(int $rows): array
    {
        $history = [];
        for ($i = 0; \count($history) < $rows; $i++) {
            $history[] = Message::user("question {$i} " . str_repeat('lorem ipsum ', $i % 12));
            $history[] = Message::assistant("Answer {$i}\n\n## Heading\n\nSome **bold** `code`:\n\n- one\n- two\n\n```php\necho {$i};\n```\n", reasoning: $i % 3 === 0 ? "thinking {$i}" : null);
            $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Bash', str_repeat("out line {$i}\n", 20), "b{$i}")->withDescription("ls {$i}")]);
            $history[] = Message::assistant('')->withToolResults([ToolResult::error('Read', "no such file {$i}", "r{$i}")]);
            $history[] = Message::assistant('')->withToolResults([new ToolResult(name: 'Edit', result: 'edited', id: "e{$i}", diff: "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n-old {$i}\n+new {$i}\n same\n")]);
            $history[] = Message::system("note {$i}");
            if ($i === 30) {
                $history[] = Message::notice(Chat::COMPACTION_BOUNDARY);
            }
        }

        return $history;
    }

    private static function chat(int $rows, int $cols = 100): Chat
    {
        return (new Chat(history: self::history($rows)))->withSize($cols, 30);
    }

    /** The whole render of $chat, its scroll ceiling and its click zones, from nothing kept. */
    private static function whole(Chat $chat): array
    {
        Renderer::setTranscriptWindow(false);
        try {
            return [Renderer::render($chat), Renderer::publishedFrame()->maxScrollOffset(), Renderer::scanner()->all()];
        } finally {
            Renderer::setTranscriptWindow(true);
        }
    }

    public function testTheFirstFrameCostsAScreenNotTheSession(): void
    {
        $work = [];
        foreach ([600, 3000] as $rows) {
            self::dropBlockCache();
            $chat = self::chat($rows);
            foreach ([100, 70] as $cols) {
                Renderer::render($chat->withSize($cols, 30));
                $stats = Renderer::transcriptWindowStats();
                $work[$rows][$cols] = $stats['rendered'] + $stats['served'];
                self::assertLessThan(120, $work[$rows][$cols], "{$rows} rows at {$cols} columns");
            }
        }
        self::assertSame(4, $this->told, 'each one asked for the rest');
        self::assertEqualsWithDelta($work[600][70], $work[3000][70], 12, 'five times the session is the same frame');
    }

    /** @return iterable<string, array{int, bool}> */
    public static function widthProvider(): iterable
    {
        foreach ([24, 60, 100, 180] as $cols) {
            yield "{$cols}" => [$cols, false];
            yield "{$cols} expanded" => [$cols, true];
        }
    }

    /** @dataProvider widthProvider */
    public function testEveryFrameShowsWhatTheWholeRenderShows(int $cols, bool $expand): void
    {
        $chat = self::chat(500, $cols);
        if ($expand) {
            foreach (['b1', 'b80', 'b82', 'e83'] as $id) {
                $chat = $chat->toggleToolOutput($id);
            }
        }
        [$body, $max, $zones] = self::whole($chat);
        $this->told = 0;

        self::assertSame($body, Renderer::render($chat), 'the end alone');
        self::assertEquals($zones, Renderer::scanner()->all());
        self::assertSame(1, $this->told);
        $slices = 0;
        while (Renderer::fillTranscript(0)) {
            if (++$slices % 97 === 0) {
                self::assertSame($body, Renderer::render($chat), "after {$slices} slices");
            }
            self::assertLessThan(5000, $slices);
        }
        self::assertGreaterThan(300, $slices, 'no time at all still gets one row further each time');
        self::assertSame($max, Renderer::maxScrollOffset());

        // From here on the layout is an ordinary one, held to the whole
        // render in everything a frame hands on, scrolled or not.
        Renderer::setTranscriptWindowCheck(true);
        self::assertSame($body, Renderer::render($chat));
        self::assertGreaterThan(300, Renderer::transcriptWindowStats()['reused'], 'what the slices laid out is used');
        foreach ([1, 200, $max] as $offset) {
            Renderer::render($chat->withScrollOffset($offset));
        }
        Renderer::render($chat->toggleToolOutput('b3')->withScrollOffset(40));
    }

    /** Scrolling back while the rest is still being laid out paints the rows it comes to, and no others. */
    public function testScrollingLaysOutTheRowsItComesTo(): void
    {
        $work = [];
        $frames = [];
        foreach ([800, 3000] as $rows) {
            self::dropBlockCache();
            $chat = self::chat($rows);
            Renderer::render($chat);
            Renderer::fillTranscript(0);
            foreach ([KeyType::PageUp, KeyType::PageUp, KeyType::PageUp, KeyType::PageDown, KeyType::PageUp] as $n => $key) {
                $before = $chat->scrollOffset();
                $chat = $chat->update(new KeyMsg($key, ''))[0];
                self::assertInstanceOf(Chat::class, $chat);
                self::assertSame($key === KeyType::PageUp, $chat->scrollOffset() > $before);
                self::assertTrue(self::filling(), 'the key laid nothing out');
                $body = Renderer::render($chat);
                $stats = Renderer::transcriptWindowStats();
                $work[$rows][$n] = $stats['rendered'] + $stats['served'];
                self::assertStringContainsString("↑ {$chat->scrollOffset()} · End ↓", $body, 'how far it goes is not known yet');
                $frames[] = [$chat, self::rowsOf($body)];
            }
        }
        self::assertEqualsWithDelta($work[800], $work[3000], 12, 'whatever the session holds');
        foreach ($frames as [$chat, $rows]) {
            self::assertSame(self::rowsOf(self::whole($chat)[0]), $rows);
        }
    }

    /**
     * One jump far up, faster than frames are painted: neither the keys nor
     * any single frame lay out what is between. The frames go up as far as
     * each can and the last one is where the scroll was meant to end.
     */
    #[DataProvider('jumps')]
    public function testAJumpIsLaidOutInSlices(int $keys): void
    {
        $most = [];
        foreach ([3000, 6000] as $rows) {
            self::dropBlockCache();
            $chat = self::chat($rows);
            Renderer::render($chat);
            $guess = Renderer::publishedFrame()->maxScrollOffset();
            $layout = self::laidOut();
            for ($i = 0; $i < $keys; $i++) {
                $chat = $chat->update(new KeyMsg(KeyType::PageUp, ''))[0];
                self::assertInstanceOf(Chat::class, $chat);
            }
            self::assertSame(min(2 * $guess, $keys * 28), $chat->scrollOffset());
            self::assertSame($layout, self::laidOut(), 'the keys laid rows out');

            $most[$rows] = 0;
            for ($frames = 1; ; $frames++) {
                $body = Renderer::render($chat);
                $stats = Renderer::transcriptWindowStats();
                $most[$rows] = max($most[$rows], $stats['rendered'] + $stats['served']);
                if (!Renderer::publishedFrame()->scrolledShort()) {
                    break;
                }
                self::assertMatchesRegularExpression('/↑ \d+… · End ↓/u', $body, 'it is on its way');
                self::assertLessThan(60, $frames, 'it does not get there');
                do {
                    $more = Renderer::fillTranscript(0);
                } while ($more && !Renderer::wantsRepaint());
                self::assertTrue(Renderer::wantsRepaint(), 'nobody asks for the next frame');
            }
            self::assertSame(self::rowsOf(self::whole($chat)[0]), self::rowsOf($body));
        }
        self::assertLessThan(4500, $most[6000], 'one frame laid out too much');
        self::assertEqualsWithDelta($most[3000], $most[6000], 60, 'whatever the session holds');
    }

    /** @return iterable<string, array{int}> */
    public static function jumps(): iterable
    {
        yield 'some screens' => [30];
        yield 'the middle' => [150];
        yield 'the top' => [2000];
    }

    /**
     * A box over the transcript is centred on the widest row, which on a wide
     * terminal is the status bar: that is as long as it will be once the rows
     * are counted, so the box does not move then.
     */
    public function testABoxOverAScrolledFrameStandsWhereItWillStay(): void
    {
        $chat = self::chat(800, 180)->update(new KeyMsg(KeyType::Char, 'p', ctrl: true))[0];
        self::assertInstanceOf(Chat::class, $chat);
        foreach ([20, 60, 150] as $offset) {
            $scrolled = $chat->withScrollOffset($offset);
            $whole = self::whole($scrolled)[0];
            self::dropBlockCache();
            $body = Renderer::render($scrolled);
            self::assertTrue(self::filling());
            self::assertNotSame($whole, $body, 'the readout itself is another');
            self::assertSame(self::rowsOf($whole), self::rowsOf($body), "at {$offset}");
        }
    }

    /** Text selected while a jump is on its way: the rows under the pointer stay, and are the ones to copy. */
    public function testTheRowsStayWhileTextIsSelectedDuringAJump(): void
    {
        $chat = self::chat(3000);
        Renderer::render($chat);
        $jump = $chat->withScrollOffset(100_000);
        $seen = self::rowsOf(Renderer::render($jump));
        self::assertTrue(Renderer::wantsRepaint());
        try {
            [$jump] = $jump->update(new MouseClickMsg(5, 10, MouseButton::Left, MouseAction::Press));
            self::assertInstanceOf(Chat::class, $jump);
            self::assertTrue(Chat::textSelectionInProgress());
            self::assertSame($seen, self::rowsOf(Renderer::render($jump)));
            self::assertFalse(Renderer::wantsRepaint(), 'nothing would change');
            while (Renderer::fillTranscript(0)) {
            }
            self::assertSame($seen, self::rowsOf(Renderer::render($jump)), 'nor when all of it is laid out');
            self::assertFalse(self::filling());
            self::assertFalse(Renderer::wantsRepaint());
        } finally {
            Chat::clearTextSelection();
        }
        self::assertTrue(Renderer::wantsRepaint(), 'then it goes on');
        self::assertSame(self::whole($jump)[0], Renderer::render($jump));
        self::assertFalse(Renderer::wantsRepaint());
    }

    /**
     * Ctrl+O scrolled back answers a row in view and keeps it in its place:
     * from the end alone the same as with every row laid out, also when the
     * rest is laid out before the key or before the next frame.
     */
    public function testARowInViewOpensInPlaceWhileRowsAreLeftOut(): void
    {
        $start = self::chat(800);
        $press = static function (Chat $chat): Chat {
            [$next] = $chat->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
            self::assertInstanceOf(Chat::class, $next);

            return $next;
        };
        $told = static function (): void {
        };
        $opened = 0;
        foreach ([5, 28, 40, 77, 150, 210] as $offset) {
            $chat = $start->withScrollOffset($offset);
            Renderer::leaveRowsTo(null);
            self::dropBlockCache();
            Renderer::render($chat);
            $open = $press($chat);
            $body = self::rowsOf(Renderer::render($open));
            $closed = $press($open);
            $opened += $open->scrollOffset() === $offset ? 0 : 1;

            foreach (['no more', 'before the key', 'before the frame'] as $filled) {
                self::dropBlockCache();
                Renderer::leaveRowsTo($told);
                Renderer::render($chat);
                self::assertTrue(self::filling());
                if ($filled === 'before the key') {
                    Renderer::fillTranscript();
                }
                $seen = $press($chat);
                self::assertSame([$open->expanded(), $open->scrollOffset()], [$seen->expanded(), $seen->scrollOffset()], "{$offset}, {$filled}");
                $twice = $press($seen);
                self::assertSame([$closed->expanded(), $closed->scrollOffset()], [$twice->expanded(), $twice->scrollOffset()], "{$offset}, {$filled}, twice");
                if ($filled === 'before the frame') {
                    Renderer::fillTranscript();
                }
                self::assertSame($body, self::rowsOf(Renderer::render($seen)), "{$offset}, {$filled}");
                Renderer::fillTranscript();
                self::assertSame(self::whole($seen)[0], Renderer::render($seen), "{$offset}, {$filled}, all of it");
            }
        }
        self::assertGreaterThan(2, $opened, 'the rows opened above the bottom of the view');
    }

    /** A view on its way up stops at the row the reader opens. */
    public function testARowOpenedDuringAJumpStopsIt(): void
    {
        $chat = self::chat(3000);
        Renderer::render($chat);
        $jump = $chat->withScrollOffset(100_000);
        Renderer::render($jump);
        $at = Renderer::publishedFrame()->scrolledShortAt();
        self::assertNotNull($at);

        $open = $jump->update(new KeyMsg(KeyType::Char, 'o', ctrl: true))[0];
        self::assertInstanceOf(Chat::class, $open);
        self::assertNotSame($jump->expanded(), $open->expanded());
        self::assertEqualsWithDelta($at, $open->scrollOffset(), 30);
        self::assertFalse(Renderer::wantsRepaint());
        Renderer::render($open);
        self::assertFalse(Renderer::publishedFrame()->scrolledShort());
    }

    /** The guess was too high: the next key counts from the true top. */
    public function testAKeyAfterAScrollPastTheTopMovesTheScreen(): void
    {
        $chat = self::chat(800);
        [, $max] = self::whole($chat);
        Renderer::render($chat);
        while (Renderer::fillTranscript(0)) {
        }
        $chat = $chat->withScrollOffset($max + 500);
        self::assertSame(self::whole($chat->withScrollOffset($max))[0], Renderer::render($chat));

        $chat = $chat->update(new KeyMsg(KeyType::PageDown, ''))[0];
        self::assertInstanceOf(Chat::class, $chat);
        self::assertSame($max - 28, $chat->scrollOffset());
    }

    /** How many rows' blocks the layout holds. */
    private static function laidOut(): int
    {
        $cache = (new ReflectionProperty(Renderer::class, 'blockCache'))->getValue();

        return $cache instanceof TranscriptBlockCache ? $cache->layout()->count() : 0;
    }

    /** Whether rows are still left out. */
    private static function filling(): bool
    {
        return (new ReflectionProperty(Renderer::class, 'leftOut'))->getValue() !== null;
    }

    /** A frame's rows without its status bar, which is its last. */
    private static function rowsOf(string $body): string
    {
        return substr($body, 0, (int) strrpos($body, "\n"));
    }

    /**
     * The session goes on while its rows are laid out: rows are appended,
     * the pane changes width and back, another session is shown, the
     * history is rewound. Each frame is the whole render's.
     */
    public function testTheSessionMovesOnWhileItIsLaidOut(): void
    {
        $chat = self::chat(700);
        $rows = $chat->history;
        $other = self::chat(400, 100);
        $live = static fn(string $id): Message => Message::toolRunning(new ToolCall('Bash', ['command' => "run {$id}"], $id));
        $steps = [
            $chat,
            new Chat(history: [...$rows, Message::user('typed meanwhile')], rows: 30, cols: 100),
            new Chat(history: [...$rows, Message::user('typed meanwhile'), $live('x1')], rows: 30, cols: 100),
            $chat->withSize(60, 30),
            $other,
            new Chat(history: [...$rows, Message::user('typed meanwhile'), Message::assistant('answered')], rows: 30, cols: 100),
            new Chat(history: \array_slice($rows, 0, 650), rows: 30, cols: 100),
            new Chat(history: \array_slice($rows, 0, 50), rows: 30, cols: 100),
            $chat,
        ];
        // Taken first: a whole render ends whatever is being laid out.
        $whole = array_map(static fn(Chat $step): string => self::whole($step)[0], $steps);
        foreach ([40, 333, 1200] as $slices) {
            self::dropBlockCache();
            foreach ($steps as $n => $step) {
                self::assertSame($whole[$n], Renderer::render($step), "step {$n}, {$slices} slices between");
                for ($i = 0; $i < $slices && Renderer::fillTranscript(0); $i++) {
                }
            }
            Renderer::setTranscriptWindowCheck(true);
            Renderer::render($chat);
            Renderer::render($chat->withScrollOffset(90));
            Renderer::setTranscriptWindowCheck(false);
        }
    }

    /** A frame that needs the whole layout while a chunk is being written to it. */
    public function testAScrolledFrameInTheMiddleOfAChunk(): void
    {
        $chat = self::chat(700);
        $scrolled = $chat->withScrollOffset(1_000_000);
        $whole = self::whole($scrolled)[0];
        $filling = new ReflectionProperty(Renderer::class, 'filling');
        Renderer::render($chat);
        while (($filling->getValue()['pass']->writing ?? false) === false) {
            self::assertTrue(Renderer::fillTranscript(0));
        }
        Renderer::fillTranscript(0);
        self::assertTrue($filling->getValue()['pass']->writing);

        // Each goes up some screens, the last one all the way.
        do {
            $body = Renderer::render($scrolled);
        } while (Renderer::publishedFrame()->scrolledShort());
        self::assertSame($whole, $body);
        self::assertGreaterThan(300, Renderer::transcriptWindowStats()['reused'], 'the chunk was finished and used');
        self::assertNull($filling->getValue());
        Renderer::setTranscriptWindowCheck(true);
        Renderer::render($chat);
    }

    /** A call still running far up the transcript is repainted every frame, with all below it. */
    public function testARowThatIsNeverSettledStopsTheSlicesNotTheScrolling(): void
    {
        $rows = self::history(900);
        array_splice($rows, 60, 0, [Message::toolRunning(new ToolCall('Bash', ['command' => 'forever'], 'z1'))]);
        $chat = new Chat(history: $rows, rows: 30, cols: 100);
        [$body, $max] = self::whole($chat);
        self::assertSame($body, Renderer::render($chat));

        $slices = 0;
        while (Renderer::fillTranscript(0)) {
            self::assertLessThan(5000, ++$slices, 'the slices give up');
        }
        $told = $this->told;
        self::assertSame($body, Renderer::render($chat));
        self::assertSame($told, $this->told, 'and are not asked again for the same rows');
        $deep = $chat->withScrollOffset(intdiv($max, 2));
        $body = Renderer::render($deep);
        self::assertFalse(Renderer::publishedFrame()->scrolledShort(), 'a scroll has nobody to wait for');
        self::assertSame(self::rowsOf(self::whole($deep)[0]), self::rowsOf($body));
        Renderer::render($chat);
        self::assertSame($max, Renderer::maxScrollOffset());
    }

    public function testAShortTranscriptAndOneNobodyFillsArePaintedWhole(): void
    {
        Renderer::render(self::chat(150));
        self::assertSame(0, $this->told);
        self::assertFalse(Renderer::fillTranscript());

        Renderer::leaveRowsTo(null);
        $chat = self::chat(600);
        Renderer::render($chat);
        self::assertGreaterThan(400, Renderer::transcriptWindowStats()['blocks']);
        self::assertSame(self::whole($chat)[1], Renderer::maxScrollOffset());
    }

    /** The program's loop fills the layout on its own, and leaves nothing armed or switched off. */
    public function testTheLoopFillsTheLayout(): void
    {
        $loop = new StreamSelectLoop();
        $asked = 0;
        TranscriptFill::install($loop, static function () use (&$asked): void {
            $asked++;
        });
        try {
            $chat = self::chat(700);
            Renderer::render($chat);
            self::assertFalse(gc_enabled(), 'no collection between the slices');
            $loop->run();
            self::assertTrue(gc_enabled());
            self::assertSame(0, $asked, 'nothing on the screen depended on it');
            self::assertFalse(Renderer::fillTranscript(0), 'all of it is laid out');
            $cache = (new ReflectionProperty(Renderer::class, 'blockCache'))->getValue();
            self::assertInstanceOf(TranscriptBlockCache::class, $cache);
            self::assertGreaterThan(400, $cache->layout()->count());

            // Scrolled up at once, each frame that stops short gets another.
            self::dropBlockCache();
            $top = $chat->withScrollOffset(1_000_000);
            Renderer::render($top);
            for ($frames = 1; Renderer::publishedFrame()->scrolledShort(); $frames++) {
                $asked = 0;
                $loop->run();
                self::assertSame(1, $asked, "after frame {$frames}");
                Renderer::render($top);
            }
            self::assertSame(self::whole($top)[0], Renderer::render($top));
        } finally {
            TranscriptFill::uninstall();
            gc_enable();
        }
    }
}
