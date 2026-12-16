<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Components;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\ContextBreakdown;
use SugarCraft\Code\Context\ContextCategories;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Todo\TodoItem;
use SugarCraft\Code\Todo\TodoList;
use SugarCraft\Code\Todo\TodoStatus;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tools\BuiltIn\Todo;
use SugarCraft\Code\Tui\Components\AgentSplitColumn;
use SugarCraft\Code\Tui\Components\AgentsPane;
use SugarCraft\Code\Tui\Components\ContextPane;
use SugarCraft\Code\Tui\Components\ContextPaneModel;
use SugarCraft\Code\Tui\Components\FilesPane;
use SugarCraft\Code\Tui\Components\SessionsPane;
use SugarCraft\Code\Tui\Components\SettingsPane;
use SugarCraft\Code\Tui\Components\SkillsPane;
use SugarCraft\Code\Tui\Components\TasksPane;
use SugarCraft\Code\Tui\Components\TodoPane;
use SugarCraft\Code\Tui\Components\ToolsPane;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tui\Window\WindowAttention;
use SugarCraft\Code\Tui\Window\WindowEntry;
use SugarCraft\Code\Tui\Window\WindowList;
use SugarCraft\Code\Tui\Window\WindowRef;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * The one width contract every docked side pane shares: the width a pane is
 * asked for is its CONTENT width (sugar-style's `Style::width()`), and the
 * rounded border plus `padding(0, 1)` paint outside it, so the finished box
 * is `$width + AgentSplitColumn::PANE_CHROME` cells and a body row may use
 * every one of the `$width` content cells.
 *
 * Both halves are pinned because each was broken in a different direction:
 * eight panes cut their text at `$width - 4` inside a `$width`-wide content
 * area (four dead cells plus the padding cell before the border), while the
 * Context pane shrank its whole box to `$width`, four cells narrower than
 * every sibling stacked in the same column.
 */
final class SidePaneWidthContractTest extends TestCase
{
    private const LONG = 'abcdefghij klmnopqrst uvwxyzabcd efghijklmn opqrstuvwx yzabcdefgh ijklmnopqr stuvwxyzab cdefghijkl mnopqrstuv';

    protected function setUp(): void
    {
        TuiRenderer::resetSizeCache();
    }

    protected function tearDown(): void
    {
        TuiRenderer::resetSizeCache();
    }

    /** @return iterable<string, array{string, int}> */
    public static function panesAtWidths(): iterable
    {
        foreach (['agents', 'tools', 'todo', 'tasks', 'files', 'skills', 'settings', 'sessions', 'context'] as $pane) {
            foreach ([20, 24, 34, 47, 60, 87] as $width) {
                yield $pane . ' @' . $width => [$pane, $width];
            }
        }
    }

    #[DataProvider('panesAtWidths')]
    public function testEveryRowIsTheBoxWidthAndTextReachesTheLastContentCell(string $pane, int $width): void
    {
        $rows = array_map(
            static fn (string $row): string => Ansi::strip($row),
            explode("\n", self::render($pane, $width)),
        );

        foreach ($rows as $i => $row) {
            self::assertSame(
                $width + AgentSplitColumn::PANE_CHROME,
                Width::string($row),
                "{$pane} row {$i} is not the box width at {$width}: {$row}",
            );
        }

        // At least one over-long body row must spend the last content cell:
        // a row that stops short of it is the dead space this test exists for.
        $reaching = array_filter(
            array_slice($rows, 1, -1),
            static fn (string $row): bool => str_ends_with($row, ' │') && mb_substr($row, -3, 1) !== ' ',
        );
        self::assertNotEmpty($reaching, "{$pane} at {$width}: no body row reaches the last content cell\n" . implode("\n", $rows));
    }

    /**
     * Docked into one right-hand column, every box shares its right edge: no
     * gutter opens beside a pane that sizes itself differently.
     */
    public function testAStackedRightColumnHasOneUniformRightEdge(): void
    {
        $cols = 253;
        $app = self::app();
        foreach ([Pane::Agents, Pane::Todo, Pane::Tasks, Pane::Context] as $pane) {
            if (!$app->isDocked($pane)) {
                $app = $app->togglePaneDocking($pane);
            }
            self::assertTrue($app->isDocked($pane), $pane->value . ' did not dock');
        }

        $edges = [];
        $boxes = 0;
        foreach (explode("\n", Ansi::strip(TuiRenderer::renderView($app, $cols, 60)->body)) as $i => $row) {
            foreach (['╮', '╯'] as $corner) {
                $at = mb_strrpos($row, $corner);
                if ($at === false) {
                    continue;
                }
                $column = Width::string(mb_substr($row, 0, $at));
                // Only the right-hand column: a left-docked box's corner sits
                // in the left half of the frame.
                if ($column > intdiv($cols, 2)) {
                    $edges[$i] = $column;
                    $boxes += $corner === '╯' ? 1 : 0;
                }
            }
        }

        self::assertGreaterThanOrEqual(4, $boxes, 'expected four stacked right-hand boxes');
        self::assertCount(1, array_unique($edges), 'stacked boxes end on different columns: ' . json_encode($edges));
    }

    private static function render(string $pane, int $width): string
    {
        $rows = 8;

        return match ($pane) {
            'agents' => AgentsPane::render(self::agentsApp(), $width, $rows),
            'tools' => ToolsPane::render(self::app(), $width, $rows),
            'todo' => TodoPane::render(self::app(), $width, $rows),
            'tasks' => TasksPane::render(self::tasksApp(), $width, $rows),
            'files' => FilesPane::render(self::app(), $width, $rows),
            'skills' => SkillsPane::render(self::app()->withEnabledSkills([str_replace(' ', '-', self::LONG)]), $width, $rows),
            'settings' => SettingsPane::render(App::new(new EchoProvider(), str_replace(' ', '-', self::LONG)), $width, $rows),
            'sessions' => SessionsPane::renderModel(self::sessions(), Theme::dark(), $width, $rows),
            'context' => ContextPane::renderModel(self::contextModel(), Theme::dark(), $width, $rows),
        };
    }

    /** One session carrying an over-long todo item, tool label and file path. */
    private static function app(?WorkspaceContext $workspace = null): App
    {
        $todos = TodoList::new(TodoItem::new(self::LONG, TodoStatus::InProgress));

        return App::new(new EchoProvider(), 'test-model')->withChat((new Chat(history: [
            Message::user('go'),
            Message::assistant('')->withToolResults([ToolResult::ok(Todo::NAME, Todo::UPDATED . "\n\n" . $todos->render(), 'c1')]),
            Message::assistant('')->withToolCalls([new ToolCall('Read', ['path' => '/src/' . str_replace(' ', '_', self::LONG) . '.php'], 'c2')]),
            Message::assistant('')->withToolResults([ToolResult::ok('Bash', 'x', 'c3')->withDescription(self::LONG)]),
        ], workspace: $workspace))->withSize(120, 30));
    }

    private static function agentsApp(): App
    {
        // The status row elides only the task; the agent name rides whole, so
        // a long roster name is what makes the row over-long at any width.
        $name = str_replace(' ', '-', self::LONG);
        $manager = new AgentManager(new EchoProvider(), new SkillRegistry());
        $manager->register(new Agent(
            name: $name,
            description: 'Writes code',
            prompt: 'You are a coder.',
            model: 'test-model',
            provider: 'echo',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: false,
        ));
        $manager->projectRemoteSubAgent(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'cid-1', $name, self::LONG, 1, ''));

        return App::new(new EchoProvider(), 'test-model')->withChat(new Chat(agentManager: $manager));
    }

    private static function tasksApp(): App
    {
        $agents = AgentLiveRegistry::new();
        $agents->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'agent-long', self::LONG, 'work', 1, ''));

        return self::app(WorkspaceContext::new()->withService(AgentLiveRegistry::class, $agents));
    }

    private static function sessions(): WindowList
    {
        return WindowList::empty()->add(WindowEntry::session(WindowRef::session('w1', self::LONG), WindowAttention::Idle));
    }

    private static function contextModel(): ContextPaneModel
    {
        return new ContextPaneModel(
            categories: ContextCategories::from(new ContextBreakdown(
                window: 200000,
                sections: null,
                toolCount: 5,
                toolTokens: 1500,
                historyTokens: 40000,
                historyMessages: 12,
                uiOnlyRows: 0,
                largest: [],
                lastCache: null,
                sessionCache: null,
                instructionFiles: ['files' => [['path' => 'AGENTS.md', 'bytes' => 4096, 'personal' => false]]],
                mcpToolCount: 2,
                mcpToolTokens: 800,
                mcpServers: [['name' => 'alpha', 'tokens' => 500]],
            )),
            historyTokens: 40000,
            window: 200000,
        );
    }
}
