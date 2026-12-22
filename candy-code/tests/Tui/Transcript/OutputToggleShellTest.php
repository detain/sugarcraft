<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Transcript;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Constraints\Dock\DockLayout;
use SugarCraft\Constraints\Dock\Side;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Mouse\Zone;

/**
 * Opening a row while scrolled back, in the shell. There the chat is painted
 * in a pane narrower than the terminal, so prose wraps at another column than
 * the chat's own size says, which a bare Chat never shows.
 */
final class OutputToggleShellTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        self::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        self::reset();
    }

    private static function reset(): void
    {
        TuiRenderer::setSize(200, 60);
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);
    }

    /** @return iterable<string, array{int, int, int, int}> */
    public static function shells(): iterable
    {
        yield '80x24' => [80, 24, 15, 40];
        yield '100x30' => [100, 30, 15, 40];
        yield '100x30, the newest output near' => [100, 30, 60, 20];
        yield '160x50' => [160, 50, 60, 20];
    }

    /** @dataProvider shells */
    public function testTheKeyKeepsTheRowOnItsScreenLine(int $cols, int $rows, int $above, int $below): void
    {
        $app = $this->scrolledTo($this->app($cols, $rows, $above, $below), 'fail-one 59');
        $line = $this->lineOf($app, 'Bash');
        $offset = $app->chat?->scrollOffset();

        $open = $this->ctrlO($app);

        self::assertTrue($open->chat?->isToolOutputExpanded('one'));
        self::assertSame($line, $this->lineOf($open, 'Bash'));
        self::assertNotNull($this->lineOf($open, 'fail-one 3'), 'its body is in view below it');

        $closed = $this->ctrlO($open);
        self::assertSame($line, $this->lineOf($closed, 'Bash'));
        self::assertSame($offset, $closed->chat?->scrollOffset());
    }

    public function testTwoPressesBeforeAPaintPutTheViewBack(): void
    {
        $app = $this->scrolledTo($this->app(100, 30, 15, 40), 'fail-one 59');
        $offset = $app->chat?->scrollOffset();

        $app = $this->ctrlO($this->ctrlO($app));

        self::assertFalse($app->chat?->isToolOutputExpanded('one'));
        self::assertSame($offset, $app->chat?->scrollOffset());
    }

    /** @dataProvider shells */
    public function testAClickOnTheRowKeepsItOnItsScreenLine(int $cols, int $rows, int $above, int $below): void
    {
        $app = $this->scrolledTo($this->app($cols, $rows, $above, $below), 'fail-one 59');
        $line = $this->lineOf($app, 'Bash');

        $zone = LiveRenderer::scanner()->get(LiveRenderer::TOOL_CALL_ZONE_PREFIX . 'one');
        self::assertInstanceOf(Zone::class, $zone);
        $open = $this->click($app, $zone, LiveRenderer::zoneOrigin());

        self::assertTrue($open->chat?->isToolOutputExpanded('one'));
        self::assertSame($line, $this->lineOf($open, 'Bash'));
        self::assertNotNull($this->lineOf($open, 'fail-one 3'));
    }

    public function testAClickInTheToolsPaneKeepsTheRowOnItsScreenLine(): void
    {
        $dock = DockLayout::new('chat')->withSlotAdded(Side::Right, 'tools');
        $app = $this->scrolledTo($this->app(160, 40, 15, 40, $dock), 'fail-one 59');
        // The pane beside it names the call too, so the row's own text decides.
        $line = array_key_first(preg_grep('/^│ fail-one 1 /', $this->screen($app)) ?: []);
        self::assertNotNull($line);

        $zone = TuiRenderer::chromeScanner()->get(LiveRenderer::SIDE_ROW_ZONE_PREFIX . 'tools:one');
        self::assertInstanceOf(Zone::class, $zone);
        $open = $this->click($app, $zone, [0, 0]);

        self::assertTrue($open->chat?->isToolOutputExpanded('one'));
        self::assertStringStartsWith('│ fail-one 1 ', $this->screen($open)[$line]);
    }

    /** The row in view says "ctrl+o to expand", so a cursor settled elsewhere must not take the key. */
    public function testASettledCursorAnswersTheKeyOnlyWhileItsRowIsInView(): void
    {
        $app = $this->app(100, 30, 15, 40);
        $ctrlF = new KeyMsg(KeyType::Char, 'f', ctrl: true);
        [$app] = $app->update($ctrlF);
        [$app] = $app->update($ctrlF);
        self::assertSame('two', $app->toolWalkState['key'] ?? null, 'fixture: the cursor is on the newest call');

        $back = $this->ctrlO($this->scrolledTo($app, 'fail-one 59'));

        self::assertTrue($back->chat?->isToolOutputExpanded('one'));
        self::assertFalse($back->chat->isToolOutputExpanded('two'));

        // The cursor is still there, and speaks again once its row is in view.
        $near = $this->ctrlO($this->scrolledTo($back, 'fail-two 59'));
        self::assertTrue($near->chat?->isToolOutputExpanded('two'));
        self::assertGreaterThan(0, $near->chat->scrollOffset());
    }

    public function testASettledCursorInViewIsNotReplacedByALowerRow(): void
    {
        $app = $this->shell(100, 40, new Chat([
            ...self::prose('intro', 30),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', self::numbered('fail-one'), 'one')]),
            Message::assistant('between'),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', self::numbered('fail-two'), 'two')]),
            Message::assistant('done'),
        ]));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'f', ctrl: true));
        self::assertSame('one', $app->toolWalkState['key'] ?? null, 'fixture');
        $app = $app->withChat($app->chat->withScrollOffset(1));
        $app->view();

        $open = $this->ctrlO($app);

        self::assertTrue($open->chat?->isToolOutputExpanded('one'));
        self::assertFalse($open->chat->isToolOutputExpanded('two'));
    }

    /** An open thought is as tall as the pane wraps it, so its last rows are still its own. */
    public function testTheLastRowsOfAnOpenThoughtBelongToIt(): void
    {
        $thought = str_repeat('an idea that goes on and on past the edge of the pane ', 40) . 'the last idea';
        $app = $this->shell(80, 24, new Chat([
            Message::assistant(implode("\n\n", array_map(static fn (int $i): string => "reply {$i}", range(1, 40))))->withReasoning($thought),
            Message::user('next'),
        ]));
        $app = $app->withChat($app->chat->toggleToolOutput(LiveRenderer::thoughtKey($thought)));
        $app->view();
        for ($offset = 1; $this->lineOf($app, 'the last idea') === null; $offset++) {
            $app = $app->withChat($app->chat->withScrollOffset($offset));
        }

        self::assertFalse($this->ctrlO($app)->chat?->isToolOutputExpanded(LiveRenderer::thoughtKey($thought)));
    }

    /**
     * The height is taken from the layout the last frame kept, so the key
     * lays out the row it opened and no other, however long the session is.
     */
    public function testTheKeyLaysOutTheOpenedRowOnly(): void
    {
        $work = [];
        foreach ([30, 300] as $above) {
            $app = $this->scrolledTo($this->app(100, 30, $above, 20), 'fail-one 59');
            [$app] = $app->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
            self::assertTrue($app->chat?->isToolOutputExpanded('one'));
            $stats = LiveRenderer::transcriptWindowStats();
            self::assertSame($above + 22, $stats['blocks']);
            $work[$above] = [$stats['rendered'], $stats['visited'], $stats['refitted']];
            $app->view();
            self::assertSame(0, LiveRenderer::transcriptWindowStats()['rendered'], 'and the next paint takes it over');
        }

        self::assertSame([1, 1, 1], $work[30]);
        self::assertSame($work[30], $work[300]);
    }

    /** A failed command between wrapped prose, and a newer one at the end. */
    private function app(int $cols, int $rows, int $above, int $below, ?DockLayout $dock = null): App
    {
        $history = [
            ...self::prose('intro', $above),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', self::numbered('fail-one'), 'one')]),
            ...self::prose('later', $below),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', self::numbered('fail-two'), 'two')]),
        ];

        return $this->shell($cols, $rows, new Chat($history), $dock);
    }

    private function shell(int $cols, int $rows, Chat $chat, ?DockLayout $dock = null): App
    {
        TuiRenderer::setSize($cols, $rows);
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model');
        [$app] = ($dock === null ? $app : $app->withDock($dock))->withChat($chat)->update(new WindowSizeMsg($cols, $rows));

        return $app;
    }

    /** @return list<Message> */
    private static function prose(string $word, int $count): array
    {
        return array_map(
            static fn (int $i): Message => Message::assistant("{$word} {$i} " . str_repeat('some words that have to wrap in the pane ', 3 + $i % 4)),
            range(1, $count),
        );
    }

    private static function numbered(string $name): string
    {
        return implode("\n", array_map(static fn (int $i): string => "{$name} {$i} ", range(1, 60)));
    }

    private function ctrlO(App $app): App
    {
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));

        return $app;
    }

    /** @param array{0: int, 1: int} $origin */
    private function click(App $app, Zone $zone, array $origin): App
    {
        [$col, $row] = [$zone->startCol + $origin[0], $zone->startRow + $origin[1]];
        [$app] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$app] = $app->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        return $app;
    }

    /** $app scrolled back until $text is on screen, some lines above the bottom. */
    private function scrolledTo(App $app, string $text): App
    {
        for ($offset = 1; ; $offset += 3) {
            $app = $app->withChat($app->chat->withScrollOffset($offset));
            $line = $this->lineOf($app, $text);
            if ($line !== null && $line >= 14) {
                return $app;
            }
            self::assertLessThan(LiveRenderer::maxScrollOffset(), $offset, "{$text} is in the transcript");
        }
    }

    /** @return list<string> */
    private function screen(App $app): array
    {
        return explode("\n", Ansi::strip($app->view()->body));
    }

    private function lineOf(App $app, string $text): ?int
    {
        foreach ($this->screen($app) as $i => $line) {
            if (str_contains($line, $text)) {
                return $i;
            }
        }

        return null;
    }
}
