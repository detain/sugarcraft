<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\DockPaneMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tui\Components\TranscriptScan;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * A docked pane with nothing to show takes no width from the chat on a narrow
 * terminal, and the saved dock does not change for it.
 */
final class EmptyPanesTest extends TestCase
{
    public function testAnEmptyPaneShowsOnlyFromTheWideWidthOn(): void
    {
        self::assertStringNotContainsString(' files ─', self::frame($this->app(99)));
        self::assertSame(97, self::chatWidth($this->app(99)), 'the chat has the whole width');
        self::assertStringContainsString(' files ─', self::frame($this->app(100)));
        self::assertTrue($this->app(80)->isDocked(Pane::Files), 'it is still docked');
    }

    public function testItIsThereWithItsFirstRowOfContent(): void
    {
        $history = [Message::user('go'), Message::assistant('')->withToolCalls([new ToolCall('Read', ['file_path' => '/a/thing.php'], 'c1')])];
        $frame = self::frame($this->app(80, $history));
        self::assertStringContainsString(' files ─', $frame);
        self::assertStringContainsString('thing.php', $frame);
    }

    public function testAFocusedPaneShowsAndTabSkipsOneThatDoesNot(): void
    {
        self::assertStringContainsString(' files ─', self::frame($this->app(80)->withPane(Pane::Files)));
        self::assertSame([Pane::Chat], $this->app(80)->paneCycleOrder());
        self::assertSame([Pane::Chat, Pane::Files], $this->app(120)->paneCycleOrder());
    }

    /** The pane left out leaves its width to the chat, not a hole in a dock the user arranged. */
    public function testOnlyTheEmptyPanesOfAnArrangedDockAreLeftOut(): void
    {
        [$app] = $this->app(90)->update(new DockPaneMsg('right', 'todo'));
        [$app] = $app->update(new DockPaneMsg('left', 'settings'));
        $app = $app->withPane(Pane::Chat);
        $frame = self::frame($app);
        self::assertStringContainsString('settings', $frame);
        self::assertStringNotContainsString(' files ─', $frame);
        self::assertStringNotContainsString('todo', $frame);
        self::assertTrue($app->isDocked(Pane::Todo));
        foreach (explode("\n", $frame) as $row) {
            self::assertLessThanOrEqual(90, mb_strwidth($row));
        }
    }

    /** Whether a pane is empty is asked several times a frame; a long session without a call is walked for it once. */
    public function testALongTranscriptIsWalkedOncePerPaneNotOncePerFrame(): void
    {
        $history = [];
        for ($i = 0; $i < 500; ++$i) {
            $history[] = Message::user("question {$i}");
        }
        [$app] = $this->app(80, $history)->update(new DockPaneMsg('right', 'tools'));
        $app = $app->withPane(Pane::Chat)->withChat(new Chat(history: [...$history, Message::user('one more')], backend: new EchoBackend()));
        $walks = 0;
        TranscriptScan::observeWalksForTesting(static function () use (&$walks): void {
            ++$walks;
        });
        try {
            for ($i = 0; $i < 3; ++$i) {
                self::assertStringNotContainsString(' files ─', self::frame($app));
                self::assertSame([Pane::Chat], $app->paneCycleOrder());
            }
        } finally {
            TranscriptScan::observeWalksForTesting(null);
        }
        self::assertSame(2, $walks, 'one for files, one for tool calls');
    }

    /** @param ?list<Message> $history */
    private function app(int $cols, ?array $history = null): App
    {
        $chat = new Chat(history: $history ?? [Message::user('go')], backend: new EchoBackend());
        [$app] = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($chat)->update(new WindowSizeMsg($cols, 24));

        return $app;
    }

    private static function frame(App $app): string
    {
        return Ansi::strip($app->view()->body);
    }

    private static function chatWidth(App $app): int
    {
        foreach (explode("\n", self::frame($app)) as $row) {
            if (preg_match('/┌(.*chat.*)┐/u', $row, $match) === 1) {
                return mb_strlen($match[1]);
            }
        }
        self::fail('no chat pane on screen');
    }
}
