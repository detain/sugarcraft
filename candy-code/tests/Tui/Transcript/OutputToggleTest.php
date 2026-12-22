<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Transcript;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Transcript\OutputToggle;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * `Ctrl+O` scrolled back: it answers a row the reader can see, and that row
 * keeps its place on screen.
 */
final class OutputToggleTest extends TestCase
{
    private const ROWS = 24;

    protected function setUp(): void
    {
        Renderer::setTranscriptWindowCheck(true);
    }

    protected function tearDown(): void
    {
        Renderer::setTranscriptWindowCheck(false);
    }

    public function testScrolledBackTheKeyOpensTheRowInViewAndTheRowStaysInPlace(): void
    {
        $chat = $this->scrolledTo($this->transcript(), 'fail-one');
        $before = $this->screen($chat);
        $row = $this->lineOf($before, 'Bash');
        self::assertStringContainsString('lines hidden (ctrl+o to expand)', implode("\n", $before));

        $open = $this->ctrlO($chat);
        self::assertTrue($open->isToolOutputExpanded('one'));
        self::assertFalse($open->isToolOutputExpanded('two'), 'the newest call is below the view and stays as it was');
        $after = $this->screen($open);
        self::assertSame($row, $this->lineOf($after, 'Bash'), 'the opened row is on the same screen line');
        self::assertSame(\array_slice($before, 0, $row), \array_slice($after, 0, $row), 'and nothing above it moved');

        self::assertSame($before, $this->screen($this->ctrlO($open)), 'a second press puts the view back');
    }

    public function testASecondPressBeforeTheNextPaintClosesTheSameRow(): void
    {
        $chat = $this->scrolledTo($this->transcript(), 'fail-one');
        $before = $this->screen($chat);

        $twice = $this->ctrlO($this->ctrlO($chat));

        self::assertFalse($twice->isToolOutputExpanded('one'));
        self::assertSame($chat->scrollOffset(), $twice->scrollOffset());
        self::assertSame($before, $this->screen($twice));
    }

    public function testAtTheBottomTheKeyStillOpensTheNewestCall(): void
    {
        $chat = $this->transcript();
        $this->screen($chat);

        $open = $this->ctrlO($chat);

        self::assertTrue($open->isToolOutputExpanded('two'));
        self::assertFalse($open->isToolOutputExpanded('one'));
        self::assertSame(0, $open->scrollOffset());
    }

    public function testClosingABodyFromItsMiddleBringsItsRowIntoView(): void
    {
        $chat = $this->ctrlO($this->scrolledTo($this->transcript(), 'fail-one'));
        $chat = $this->scrolledTo($chat, 'fail-one 30');
        self::assertNull($this->lineOf($this->screen($chat), 'Bash'), 'only the open body is in view');

        $closed = $this->ctrlO($chat);

        self::assertFalse($closed->isToolOutputExpanded('one'));
        self::assertSame(0, $this->lineOf($this->screen($closed), 'Bash'));
    }

    public function testWithNothingToOpenInViewTheKeyChangesNothing(): void
    {
        $chat = $this->scrolledTo($this->transcript(), 'prose 20');
        $this->screen($chat);

        self::assertSame($chat, OutputToggle::press($chat));
    }

    public function testAReplysThoughtIsTheTargetOnlyWhileItsOwnRowsAreInView(): void
    {
        $prose = implode("\n\n", array_map(static fn (int $i): string => "reply {$i}", range(1, 40)));
        $thought = implode("\n", array_map(static fn (int $i): string => "idea {$i}", range(1, 5)));
        $chat = $this->chat([
            ...$this->prose('intro', 15),
            Message::assistant($prose)->withReasoning($thought),
            Message::user('next'),
            ...$this->prose(),
        ]);
        $key = Renderer::thoughtKey($thought);

        $onTheReply = $this->scrolledTo($chat, 'reply 20');
        $this->screen($onTheReply);
        self::assertSame($onTheReply, OutputToggle::press($onTheReply), 'the thought is above the view');

        $onTheThought = $this->scrolledTo($chat, '💭 ');
        $this->screen($onTheThought);
        $open = $this->ctrlO($onTheThought);
        self::assertTrue($open->isToolOutputExpanded($key));
        self::assertStringContainsString('idea 5', implode("\n", $this->screen($open)));
    }

    public function testOneCallOfAParallelBatchOpensByItself(): void
    {
        $chat = $this->chat([
            ...$this->prose('intro', 15),
            Message::assistant('')->withToolResults([
                ToolResult::error('Bash', $this->lines('left'), 'left'),
                ToolResult::error('Bash', $this->lines('right'), 'right'),
            ]),
            ...$this->prose(),
        ]);
        $chat = $this->scrolledTo($chat->toggleToolOutput('group.left'), 'right 1');
        $this->screen($chat);

        $open = $this->ctrlO($chat);

        self::assertTrue($open->isToolOutputExpanded('right'));
        self::assertFalse($open->isToolOutputExpanded('left'));
    }

    public function testAClickOnAScrolledRowKeepsItInPlaceToo(): void
    {
        $chat = $this->scrolledTo($this->transcript(), 'fail-one');
        $before = $this->screen($chat);

        $open = OutputToggle::hold($chat, $chat->toggleToolOutput('one'), 'one');

        self::assertSame($this->lineOf($before, 'Bash'), $this->lineOf($this->screen($open), 'Bash'));
    }

    public function testARowOpenedAboveOrBelowTheViewLeavesTheViewAlone(): void
    {
        foreach (['prose 20' => 'one', 'prose 15' => 'two'] as $at => $key) {
            $chat = $this->scrolledTo($this->transcript(), $at);
            $before = $this->screen($chat);

            $open = OutputToggle::hold($chat, $chat->toggleToolOutput($key), $key);

            self::assertTrue($open->isToolOutputExpanded($key));
            self::assertSame($before, $this->screen($open), "{$key} seen from {$at}");
        }
    }

    /**
     * The same thought twice, and results without an id, share one key and
     * open together. The one in view is the one that has to stay in place,
     * though the one above the view grows as well.
     *
     * @dataProvider repeatedRows
     */
    public function testOfRowsWithOneKeyTheOneInViewStaysInPlace(Message $row, string $head): void
    {
        $chat = $this->scrolledTo($this->chat([
            ...$this->prose('intro', 15),
            $row,
            ...$this->prose('between', 40),
            $row,
            ...$this->prose('later', 40),
        ]), $head);
        $before = $this->screen($chat);
        $line = $this->lineOf($before, $head);
        self::assertNotNull($line);

        $open = $this->ctrlO($chat);
        $after = $this->screen($open);
        self::assertSame($line, $this->lineOf($after, $head));
        self::assertSame(\array_slice($before, 0, $line), \array_slice($after, 0, $line), 'nothing above it moved');
        self::assertNotSame($before, $after, 'and its body opened below it');

        $again = $this->ctrlO($open);
        self::assertSame($chat->scrollOffset(), $again->scrollOffset());
        self::assertSame($before, $this->screen($again));
    }

    /** @return iterable<string, array{Message, string}> */
    public static function repeatedRows(): iterable
    {
        $body = implode("\n", array_map(static fn (int $i): string => "same {$i}", range(1, 30)));
        yield 'an identical thought' => [Message::assistant('')->withReasoning($body), '💭 '];
        yield 'a result without an id' => [Message::assistant('')->withToolResults([ToolResult::error('Bash', $body)]), 'Bash'];
    }

    public function testRowsWithOneKeyAroundTheViewLeaveItAlone(): void
    {
        $row = Message::assistant('')->withToolResults([ToolResult::error('Bash', $this->lines('same'))]);
        $chat = $this->scrolledTo($this->chat([...$this->prose('intro', 15), $row, ...$this->prose('between', 60), $row, ...$this->prose('later', 5)]), 'between 30');
        $before = $this->screen($chat);

        $open = OutputToggle::hold($chat, $chat->toggleToolOutput('Bash'), 'Bash');

        self::assertTrue($open->isToolOutputExpanded('Bash'));
        self::assertSame($before, $this->screen($open));
    }

    public function testInTheShellRepeatedPressesToggleTheRowInViewInsteadOfWalking(): void
    {
        $app = App::new($this->createMock(ProviderInterface::class), 'gpt-4')->withChat($this->transcript());
        [$app] = $app->update(new \SugarCraft\Core\Msg\WindowSizeMsg(100, self::ROWS + 6));
        while (!str_contains(Ansi::strip($app->view()->body), 'fail-one 58')) {
            self::assertLessThan(Renderer::maxScrollOffset(), $app->chat->scrollOffset());
            $app = $app->withChat($app->chat->withScrollOffset($app->chat->scrollOffset() + 1));
        }

        foreach ([true, false, true] as $press => $open) {
            [$app] = $app->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
            $app->view();
            self::assertSame($open, $app->chat->isToolOutputExpanded('one'), "press {$press}");
            self::assertFalse($app->chat->isToolOutputExpanded('two'));
        }
    }

    /** An old failed command, a screenful and more of prose, and a new one. */
    private function transcript(): Chat
    {
        return $this->chat([
            ...$this->prose('intro', 15),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', $this->lines('fail-one'), 'one')]),
            ...$this->prose(),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', $this->lines('fail-two'), 'two')]),
            Message::assistant('done'),
        ]);
    }

    /** @return list<Message> */
    private function prose(string $word = 'prose', int $count = 40): array
    {
        return array_map(static fn (int $i): Message => Message::assistant("{$word} {$i}"), range(1, $count));
    }

    private function lines(string $name): string
    {
        return implode("\n", array_map(static fn (int $i): string => "{$name} {$i}", range(1, 60)));
    }

    /** @param list<Message> $history */
    private function chat(array $history): Chat
    {
        return new Chat(history: $history, backend: new EchoBackend(), rows: self::ROWS, cols: 80);
    }

    private function ctrlO(Chat $chat): Chat
    {
        [$next] = $chat->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
        self::assertInstanceOf(Chat::class, $next);

        return $next;
    }

    /** $chat scrolled back until $text is on screen, some lines above the bottom. */
    private function scrolledTo(Chat $chat, string $text): Chat
    {
        // The search paints many frames; only the ones a test asserts on are
        // worth painting twice.
        Renderer::setTranscriptWindowCheck(false);
        $chat = $chat->withScrollOffset(1);
        for (;;) {
            $line = $this->lineOf($this->screen($chat), $text);
            if ($line !== null && $line >= 5) {
                Renderer::setTranscriptWindowCheck(true);

                return $chat;
            }
            self::assertLessThan(Renderer::maxScrollOffset(), $chat->scrollOffset(), "{$text} is in the transcript");
            $chat = $chat->withScrollOffset($chat->scrollOffset() + 1);
        }
    }

    /** @return list<string> the painted transcript rows, without the status bar */
    private function screen(Chat $chat): array
    {
        return \array_slice(array_map(rtrim(...), explode("\n", Ansi::strip(Renderer::render($chat)))), 0, self::ROWS - 1);
    }

    /** @param list<string> $screen */
    private function lineOf(array $screen, string $text): ?int
    {
        foreach ($screen as $i => $line) {
            if (str_contains($line, $text)) {
                return $i;
            }
        }

        return null;
    }
}
