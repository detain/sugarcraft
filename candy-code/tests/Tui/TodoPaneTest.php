<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Todo\TodoItem;
use SugarCraft\Code\Todo\TodoList;
use SugarCraft\Code\Todo\TodoStatus;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tools\BuiltIn\Todo;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Components\RowElide;
use SugarCraft\Code\Tui\Components\TodoPane;
use SugarCraft\Code\Tui\Menu\MenuNode;
use SugarCraft\Code\Tui\Menu\ShellMenu;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;

/**
 * Roadmap 3.C: the dock's Todo pane — the session's checklist, read from
 * memory only (the runner's held list, else the newest copy in the
 * transcript), never wider than its box.
 */
final class TodoPaneTest extends TestCase
{
    public function testAnEmptySessionSaysSo(): void
    {
        $plain = self::plain(TodoPane::render(self::app([]), 30, 8));

        $this->assertStringContainsString(Pane::Todo->icon() . ' todo', $plain);
        $this->assertStringContainsString(Lang::t(TodoPane::EMPTY_TEXT), $plain);
    }

    public function testTheListComesFromTheTranscriptsNewestCopy(): void
    {
        $plain = self::plain(TodoPane::render(self::app(self::historyWith(self::list())), 40, 10));

        $this->assertStringContainsString('todo 1/3', $plain, 'the done count rides the title');
        $this->assertStringContainsString("\u{2611} Write the parser", $plain);
        $this->assertStringContainsString("\u{25B8} Wire the pane", $plain);
        $this->assertStringContainsString("\u{2610} Update the docs", $plain);
    }

    /**
     * The pane keeps the transcript scan's answer while the rows are the same
     * objects; a transcript that gained a newer copy is a new answer.
     */
    public function testANewerTranscriptCopyReplacesTheKeptList(): void
    {
        $history = self::historyWith(self::list());
        $first = TodoPane::todos(self::app($history));
        $this->assertTrue($first->equals(self::list()));
        $this->assertSame($first, TodoPane::todos(self::app($history)), 'the same rows answer from the kept scan');

        $newer = TodoList::new(TodoItem::new('Ship it', TodoStatus::InProgress));
        $grown = [...$history, Message::assistant('')->withToolResults([ToolResult::ok(Todo::NAME, Todo::UPDATED . "\n\n" . $newer->render(), 'c2')])];

        $this->assertTrue(TodoPane::todos(self::app($grown))->equals($newer));
        $this->assertTrue(TodoPane::todos(self::app([]))->isEmpty());
    }

    /**
     * Two sessions painted in turn — tabs switched back and forth — each
     * keep their scan, rather than each paint evicting the other's.
     */
    public function testTwoTranscriptsAskedInTurnEachKeepTheirScan(): void
    {
        $one = self::historyWith(self::list());
        $other = self::historyWith(TodoList::new(TodoItem::new('Ship it', TodoStatus::InProgress)));
        $first = TodoPane::todos(self::app($one));
        $second = TodoPane::todos(self::app($other));

        $this->assertSame($first, TodoPane::todos(self::app($one)), 'the first session answers from its kept scan');
        $this->assertSame($second, TodoPane::todos(self::app($other)), 'and so does the second');
    }

    public function testTheRunnersHeldListWinsOverTheTranscript(): void
    {
        $runner = TurnRunner::new();
        $newer = TodoList::new(TodoItem::new('Wire the pane', TodoStatus::Completed), TodoItem::new('Ship it', TodoStatus::InProgress));
        $runner->saveTodos(null, null, $newer);
        $workspace = WorkspaceContext::new()->withService(TurnRunner::class, $runner);
        $app = self::app(self::historyWith(self::list()), $workspace);

        $this->assertTrue(TodoPane::todos($app)->equals($newer), 'mid-turn, the frame the runner read is newer than the folded rows');
        $this->assertStringContainsString("\u{25B8} Ship it", self::plain(TodoPane::render($app, 40, 10)));
    }

    public function testEveryLineFitsThePaneAndALongListKeepsTheActiveItemInView(): void
    {
        $items = [];
        for ($i = 1; $i <= 20; $i++) {
            $items[] = TodoItem::new("step {$i} " . str_repeat('very long words ', 6), $i < 15 ? TodoStatus::Completed : ($i === 15 ? TodoStatus::InProgress : TodoStatus::Pending));
        }
        $rendered = TodoPane::render(self::app(self::historyWith(TodoList::new(...$items))), 24, 8);

        // The box's own measure is the convention every dock pane shares
        // (SkillsPane renders the same width for the same budget); what
        // matters is that no row pushes past the border.
        $lines = explode("\n", $rendered);
        $box = Width::string($lines[0]);
        foreach ($lines as $line) {
            $this->assertSame($box, Width::string($line), 'a row is wider than the pane\'s border');
        }
        $this->assertSame(Width::string(explode("\n", \SugarCraft\Code\Tui\Components\SkillsPane::render(self::app([]), 24, 8))[0]), $box);
        $plain = self::plain($rendered);
        $this->assertStringContainsString("\u{25B8} step 15", $plain, 'the item being worked on is in view');
        $this->assertStringContainsString('step 14', $plain, 'with the one before it for context');
        $this->assertStringNotContainsString('step 1 ', $plain);
    }

    public function testThePaneDocksOnTheRightAndRendersInTheFrame(): void
    {
        $this->assertSame(\SugarCraft\Constraints\Dock\Side::Right, Pane::Todo->dockSide());

        $app = self::app(self::historyWith(self::list()))->togglePaneDocking(Pane::Todo);
        $this->assertTrue($app->isDocked(Pane::Todo));

        $frame = self::plain(TuiRenderer::renderView($app, 120, 30)->body);
        $this->assertStringContainsString('todo 1/3', $frame);
        $this->assertStringContainsString('Wire the pane', $frame);
    }

    public function testTheViewPanesMenuAdvertisesTheTodoRow(): void
    {
        // P-MENU.e: the bar's tab strip retired; View ▸ Panes rows advertise
        // the quick switches now, each carrying the panetab: click zone.
        $tree = ShellMenu::tree(self::app([]));
        $absolute = $tree->pathOf('pane:' . Pane::Todo->value);

        $this->assertNotNull($absolute, 'the View ▸ Panes rows carry a Todo toggle');
        $node = $tree->node($absolute);
        $this->assertInstanceOf(MenuNode::class, $node);
        $this->assertSame('Todo', $node->label);
        $this->assertSame(
            MenuBar::PANE_TAB_ZONE_PREFIX . Pane::Todo->value,
            $node->zone,
            'the row carries the zone the click and drag arms read',
        );
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** @param list<Message> $history */
    private static function app(array $history, ?WorkspaceContext $workspace = null): App
    {
        return App::new(new EchoProvider(), 'test-model')
            ->withChat((new Chat(history: $history, workspace: $workspace))->withSize(120, 30));
    }

    /** @return list<Message> */
    private static function historyWith(TodoList $list): array
    {
        return [
            Message::user('plan it'),
            Message::assistant('')->withToolResults([ToolResult::ok(Todo::NAME, Todo::UPDATED . "\n\n" . $list->render(), 'c1')]),
        ];
    }

    /**
     * M12: the shared row seam — a name that does not fit ends with the
     * ellipsis instead of stopping mid-word as if that were the whole string.
     * Pinned through the pure function (every pane routes its name rows here):
     * a fitting string is byte-untouched, a cut one spends its last cell on
     * the marker, wide glyphs are measured in cells not codepoints, and a
     * zero-width budget answers nothing rather than one orphan marker.
     */
    public function testTheRowSeamMarksCutsWithoutTouchingWhatFits(): void
    {
        $this->assertSame('fits', RowElide::text('fits', 6));
        $this->assertSame('alpha…', RowElide::text('alphabet soup', 6));
        $this->assertSame('', RowElide::text('anything', 0));

        $emoji = RowElide::text('📄📄📄', 5);
        $this->assertStringEndsWith(RowElide::MARKER, $emoji);
        $this->assertLessThanOrEqual(5, Width::string($emoji));
        $this->assertSame('📄📄' . RowElide::MARKER, $emoji);
    }

    private static function list(): TodoList
    {
        return TodoList::new(
            TodoItem::new('Write the parser', TodoStatus::Completed),
            TodoItem::new('Wire the pane', TodoStatus::InProgress),
            TodoItem::new('Update the docs'),
        );
    }

    private static function plain(string $s): string
    {
        return (string) preg_replace('/\x1b\[[0-9;:]*m/', '', $s);
    }
}
