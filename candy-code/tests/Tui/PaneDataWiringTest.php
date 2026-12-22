<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Skills\SkillSource;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Components\FilesPane;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Tui\Components\SkillsPane;
use SugarCraft\Code\Tui\Components\ToolsPane;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer;
use SugarCraft\Core\Util\Width;

/**
 * W3.M4 — the shell's sidebars read the live session instead of placeholder
 * text (§1 E6 for {@see ToolsPane}, §5 E7 for the pane layer
 * as a whole, §10.5 for {@see SkillsPane}'s provenance badges).
 *
 * @see FilesPane
 * @see ToolsPane
 * @see SkillsPane
 */
final class PaneDataWiringTest extends TestCase
{
    /** When the runs of a fixture with a clock of its own began. */
    private const STARTED_AT = 1_700_000_000;

    private ProviderInterface $provider;

    protected function setUp(): void
    {
        parent::setUp();
        Renderer::resetSizeCache();
        Renderer::setSize(120, 40);

        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');
    }

    protected function tearDown(): void
    {
        Renderer::resetSizeCache();
        parent::tearDown();
    }

    // =====================================================================
    // ToolsPane — §1 E6
    // =====================================================================

    /**
     * @testdox ToolsPane::render() lists finished tool calls from the hosted Chat's history
     */
    public function testToolsPaneListsFinishedToolResults(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('read it')->withToolResults([ToolResult::ok('Read', 'contents', 'c1')]),
            Message::assistant('grepped')->withToolResults([ToolResult::ok('Grep', 'hits', 'c2')]),
        ]);

        $output = ToolsPane::render($app, 40, 20);

        $this->assertStringContainsString('Read', $output);
        $this->assertStringContainsString('Grep', $output);
        // Regression: the pane hardcoded this string for every session.
        $this->assertStringNotContainsString('(tool history empty)', $output);
    }

    /**
     * @testdox ToolsPane::render() puts the newest tool call first, so sidebar clipping keeps it
     */
    public function testToolsPaneOrdersNewestFirst(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('one')->withToolResults([ToolResult::ok('OldestTool', 'x', 'c1')]),
            Message::assistant('two')->withToolResults([ToolResult::ok('NewestTool', 'y', 'c2')]),
        ]);

        $output = ToolsPane::render($app, 40, 20);

        $this->assertLessThan(
            strpos($output, 'OldestTool'),
            strpos($output, 'NewestTool'),
            'Tui\Renderer clips the sidebar from the bottom, so the newest row must be on top',
        );
    }

    /**
     * @testdox ToolsPane::render() names the file a call touched, whatever directory it is in
     */
    public function testToolsPaneRowsKeepTheFileName(): void
    {
        $root = '/srv/' . str_repeat('directory/', 6) . 'proj';
        $read = static fn (string $path, string $id): Message => Message::assistant('read')->withToolResults([
            ToolResult::ok('Read', 'contents', $id)->withArguments(['file_path' => $path])->withDescription('Read(file_path: "' . $path . '")'),
        ]);
        $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat(new Chat([
            $read($root . '/one.php', 'c1'),
            $read($root . '/src/Tui/Components/two.php', 'c2'),
            $read('/srv/' . str_repeat('elsewhere/', 6) . 'three.php', 'c3'),
            Message::toolRunning(new ToolCall('Edit', ['file_path' => $root . '/four.php'], 'c4')),
            Message::assistant('ran')->withToolResults([
                ToolResult::ok('Bash', 'out', 'c5')->withArguments(['command' => 'ls'])->withDescription('Bash(command: "ls")'),
            ]),
        ], projectRoot: $root));

        $plain = \SugarCraft\Core\Util\Ansi::strip(ToolsPane::render($app, 24, 20));

        $this->assertStringContainsString('✔ Read one.php', $plain);
        $this->assertMatchesRegularExpression('#✔ Read src\S*…/two\.php#u', $plain);
        $this->assertMatchesRegularExpression('#✔ Read /srv\S*…/three\.php#u', $plain);
        $this->assertStringContainsString('◌ Edit four.php', $plain);
        $this->assertStringContainsString('✔ Bash $ ls', $plain);
    }

    /**
     * @testdox ToolsPane::render() marks a failed tool call with its error
     */
    public function testToolsPaneShowsErrorRow(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('boom')->withToolResults([ToolResult::error('Bash', 'exit 1', 'c1')]),
        ]);

        $output = ToolsPane::render($app, 40, 20);

        $this->assertStringContainsString('✖', $output);
        $this->assertStringContainsString('Bash', $output);
    }

    /**
     * @testdox ToolsPane::render() shows a still-running call from its placeholder message
     */
    public function testToolsPaneShowsRunningPlaceholder(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::toolRunning(new ToolCall('Bash', ['description' => 'List files'], 'c1')),
        ]);

        $output = ToolsPane::render($app, 40, 20);

        $this->assertStringContainsString('◌', $output);
        $this->assertStringContainsString('List files', $output);
    }

    /**
     * @testdox ToolsPane::render() labels a finished call with what it did, not only the tool's name
     */
    public function testToolsPaneLabelsFinishedCallsWithTheirDescription(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('a')->withToolResults([ToolResult::ok('Bash', 'x', 'c1')->withDescription('List files')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('Read', 'x', 'c2')->withDescription('Read(path: "src/Foo.php")')]),
            Message::assistant('c')->withToolResults([ToolResult::ok('Grep', 'x', 'c3')]),
        ]);

        $output = ToolsPane::render($app, 60, 20);

        $this->assertStringContainsString('Bash: List files', $output);
        $this->assertStringContainsString('Read(path: "src/Foo.php")', $output, 'an argument dump already names its tool');
        $this->assertStringContainsString('✔ Grep', $output, 'no description, the bare name as before');
    }

    /**
     * @testdox ToolsPane::render() lists a delegated run's tool calls too, labelled with its agent, newest first
     */
    public function testToolsPaneListsDelegatedRunsCallsBesideTheSessionsOwn(): void
    {
        $manager = new \SugarCraft\Code\Agents\AgentManager($this->provider, new \SugarCraft\Code\Skills\SkillRegistry());
        $manager->register(\SugarCraft\Code\Tests\Support\RosterAgent::named('reviewer')->withActive(false));
        $manager->projectRemoteSubAgent(new \SugarCraft\Code\Events\SubAgentActivity(
            'started', 'run-1', 'reviewer', 'Audit sugar-core', 1, '', 0, 0.0, 0, '', 0,
            [
                ['id' => 'a', 'label' => 'Read(path: "src/Foo.php")', 'state' => 'ok', 'at' => 2_000_000_000],
                ['id' => 'b', 'label' => 'Bash: Run the tests', 'state' => 'running', 'at' => 2_000_000_001],
            ],
        ));
        $chat = new Chat(
            [Message::assistant('read it')->withToolResults([ToolResult::ok('Grep', 'x', 'c1')])],
            agentManager: $manager,
        );
        $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);

        $output = ToolsPane::render($app, 60, 20);

        $this->assertStringContainsString('reviewer › Read(path: "src/Foo.php")', $output);
        $this->assertStringContainsString('◌ reviewer › Bash: Run the tests', $output, 'a run\'s call still running');
        $this->assertStringContainsString('Grep', $output, 'the session\'s own calls stay listed');
        $this->assertLessThan(
            strpos($output, 'Read(path'),
            strpos($output, 'Run the tests'),
            'newest first across the run\'s calls',
        );
    }

    /**
     * @testdox ToolsPane::render() leaves Task delegations, running or finished, to the Agents pane
     */
    public function testToolsPaneLeavesTaskDelegationsToTheAgentsPane(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('audits')->withToolResults([ToolResult::ok('Task', 'report', 'c1')]),
            Message::assistant('read it')->withToolResults([ToolResult::ok('Read', 'contents', 'c2')]),
            Message::toolRunning(new ToolCall('Task', ['description' => 'Audit sugar-core', 'agent' => 'reviewer'], 'c3')),
            Message::toolRunning(new ToolCall('Bash', ['description' => 'List files'], 'c4')),
        ]);

        $output = ToolsPane::render($app, 40, 20);

        $this->assertStringContainsString('Read', $output);
        $this->assertStringContainsString('List files', $output);
        $this->assertStringNotContainsString('Task', $output, 'a finished delegation is listed by the Agents pane, not here');
        $this->assertStringNotContainsString('Audit sugar-core', $output, 'nor is a running one');
    }

    /**
     * @testdox ToolsPane::render() never emits more rows than the pane was given
     */
    public function testToolsPaneRespectsRowBudget(): void
    {
        $history = [];
        for ($i = 0; $i < 200; $i++) {
            $history[] = Message::assistant("call {$i}")
                ->withToolResults([ToolResult::ok("Tool{$i}", 'ok', "c{$i}")]);
        }
        $app = $this->appWithHistory(Pane::Tools, $history);

        $output = ToolsPane::render($app, 40, 8);

        // 8 rows = 2 border edges + at most 6 tool rows.
        $this->assertLessThanOrEqual(8, substr_count($output, "\n") + 1);
        $this->assertStringContainsString('Tool199', $output);
        $this->assertStringNotContainsString('Tool0 ', $output);
    }

    /**
     * @testdox ToolsPane::render() still reports an empty history honestly
     */
    public function testToolsPaneEmptyHistoryKeepsPlaceholder(): void
    {
        $app = $this->appWithHistory(Pane::Tools, []);

        $this->assertStringContainsString('(tool history empty)', ToolsPane::render($app, 40, 20));
    }

    /**
     * A tool's stderr is tool-authored text on the render path: left raw, its
     * newlines each cost a row the pane never budgeted for, so the sidebar
     * outgrows `paneRows` and {@see Renderer}'s clipHead() eats the box's
     * bottom border.
     *
     * @testdox ToolsPane::render() keeps a multi-line tool error inside the row budget
     */
    public function testToolsPaneFlattensMultiLineToolError(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('boom')->withToolResults([
                ToolResult::error('Bash', "line1\nline2\nline3\nline4\nline5", 'c1'),
            ]),
        ]);

        $output = ToolsPane::render($app, 40, 6);

        $this->assertLessThanOrEqual(6, substr_count($output, "\n") + 1);
    }

    /**
     * @testdox ToolsPane::render() strips control bytes out of a tool's name and error
     */
    public function testToolsPaneSanitizesToolResultLabels(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            Message::assistant('boom')->withToolResults([
                ToolResult::error("Ba\x07sh", "\x1b[31mRED\x1b[0m\x07BEL\rCR", 'c1'),
            ]),
        ]);

        $output = ToolsPane::render($app, 60, 20);

        $this->assertStringNotContainsString("\x07", $output);
        $this->assertStringNotContainsString("\r", $output);
    }

    /**
     * @testdox ToolsPane::render() strips control bytes out of a running call's placeholder
     */
    public function testToolsPaneSanitizesRunningPlaceholder(): void
    {
        $app = $this->appWithHistory(Pane::Tools, [
            // No `description` argument, so describeToolCall() falls back to
            // the argument dump, which passes the model-authored tool NAME
            // through verbatim.
            Message::toolRunning(new ToolCall("Ba\x07sh\nEVIL", ['x' => 'y'], 'c1')),
        ]);

        $output = ToolsPane::render($app, 40, 4);

        $this->assertLessThanOrEqual(4, substr_count($output, "\n") + 1);
        $this->assertStringNotContainsString("\x07", $output);
    }

    /**
     * A session's newest calls carry whole file bodies and command outputs.
     * The pane paints a row's detail only once it is expanded, and paints
     * only a row's head, so what it flattens per frame is bounded by the
     * rows on screen — not by how big the values are.
     *
     * @testdox ToolsPane flattens a bounded number of bytes whatever the size of a call's output and arguments
     */
    public function testToolsPaneSanitizesBoundedBytesForHugeValues(): void
    {
        $sanitized = function (int $size, bool $expand): int {
            $calls = [];
            // The calls share their texts: twenty copies of each take 240 MB.
            // No blanks at the ends, or withDescription() makes a copy anyway.
            $output = str_repeat("output line\n", intdiv($size, 12));
            $content = str_repeat('x', $size);
            $description = rtrim(str_repeat('described ', intdiv($size, 10)));
            for ($i = 0; $i < 20; $i++) {
                $calls[] = Message::assistant('wrote')->withToolResults([
                    ToolResult::ok('Write', $output, 'c' . $i)
                        ->withArguments(['file_path' => '/p/f' . $i, 'content' => $content])
                        ->withDescription($description),
                ]);
            }
            $chat = new Chat($calls);
            if ($expand) {
                $chat = $chat->toggleToolOutput('c19');
            }
            $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);
            $bytes = 0;
            PaneLabel::observeSanitizedBytesForTesting(function (int $n) use (&$bytes): void {
                $bytes += $n;
            });
            try {
                ToolsPane::render($app, 40, 30);
            } finally {
                PaneLabel::observeSanitizedBytesForTesting(null);
            }

            return $bytes;
        };

        foreach ([false, true] as $expand) {
            $small = $sanitized(64 * 1024, $expand);
            $huge = $sanitized(4 * 1024 * 1024, $expand);
            $this->assertSame($small, $huge, 'the bytes flattened do not grow with the values');
            $this->assertLessThan(64 * 1024, $huge, 'and stay a few rows\' worth');
        }
    }

    /**
     * @testdox An expanded ToolsPane row shows the first output lines and counts the non-blank rest, as a whole-output split did
     */
    public function testToolsPaneExpandedRowCountsTheRestOfTheOutput(): void
    {
        $output = "\n  first\n\nsecond\nthird\n \t\nfourth\nfifth\nsixth\n\n seventh\n";
        $chat = (new Chat([
            Message::assistant('ran')->withToolResults([ToolResult::ok('Bash', $output, 'c1')]),
        ]))->toggleToolOutput('c1');
        $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);

        $plain = \SugarCraft\Core\Util\Ansi::strip(ToolsPane::render($app, 40, 20));

        foreach (['│ first', '│ second', '│ third', '│ fourth', '│ fifth'] as $line) {
            $this->assertStringContainsString($line, $plain);
        }
        $this->assertStringNotContainsString('sixth', $plain);
        $this->assertStringContainsString(\SugarCraft\Code\Lang::t('tui.tools.more_lines', ['count' => 2]), $plain);
    }

    /**
     * {@see PaneLabel::head()} flattens a head of the value; the row it
     * paints must be the row flattening the whole value paints — across a
     * cut inside an escape sequence, a multi-byte character, a run of
     * spaces, and a head that flattens to less than the row.
     *
     * @testdox PaneLabel::head() paints the same row as flattening the whole value
     */
    public function testPaneLabelHeadPaintsTheWholeValuesRow(): void
    {
        $cases = [
            'plain' => str_repeat('abcdefghij', 2000),
            'escapes' => str_repeat("\x1b[31mred\x1b[0m ", 3000),
            'long osc' => "start \x1b]0;" . str_repeat('t', 5000) . "\x07 after " . str_repeat('z', 5000),
            'multibyte' => str_repeat('héllo wörld 日本語 ', 1000),
            'spaces' => 'a' . str_repeat(' ', 4000) . str_repeat('b ', 4000),
            'escapes only' => str_repeat("\x1b[1m", 3000) . 'tail text',
            'short' => 'short value',
        ];
        foreach ([1, 12, 40, 120] as $cells) {
            foreach ($cases as $name => $raw) {
                $this->assertSame(
                    Width::truncate(PaneLabel::of($raw), $cells),
                    Width::truncate(PaneLabel::head($raw, $cells), $cells),
                    "{$name} at {$cells} cells",
                );
            }
        }
    }

    /**
     * A value that flattens to almost nothing — control bytes, blank lines,
     * spaces, escape sequences — never fills the row however far the head
     * widens. The widening stops at a ceiling, so the bytes flattened stay a
     * row's worth whatever the value's size, and the row says more follows.
     *
     * @testdox PaneLabel::head() flattens a bounded number of bytes of a hostile 5 MB value
     */
    public function testPaneLabelHeadBoundsAValueThatFlattensToNothing(): void
    {
        $hostile = [
            'control bytes' => fn (int $n): string => str_repeat("\x01\x02\x03\x04\x05", intdiv($n, 5)),
            'newlines' => fn (int $n): string => str_repeat("\n", $n),
            'spaces' => fn (int $n): string => str_repeat(' ', $n),
            'escapes' => fn (int $n): string => str_repeat("\x1b[0m", intdiv($n, 4)),
            'c1 and bidi' => fn (int $n): string => str_repeat("\u{0085}\u{202E}", intdiv($n, 5)),
        ];
        $flattened = function (string $raw, int $cells, ?string &$row): int {
            $bytes = 0;
            PaneLabel::observeSanitizedBytesForTesting(function (int $n) use (&$bytes): void {
                $bytes += $n;
            });
            try {
                $row = PaneLabel::head($raw, $cells);
            } finally {
                PaneLabel::observeSanitizedBytesForTesting(null);
            }

            return $bytes;
        };

        foreach ($hostile as $name => $make) {
            foreach ([1, 40, 120] as $cells) {
                $huge = $flattened($make(5_000_000), $cells, $row);
                $this->assertSame(PaneLabel::HEAD_CUT_MARK, $row, "{$name} at {$cells} cells");
                $this->assertSame($flattened($make(1_000_000), $cells, $row), $huge, "{$name}: the work does not grow with the value");
                $this->assertLessThanOrEqual(2 * max(16384, 256 * $cells), $huge, "{$name}: a row's worth of bytes");
            }
        }

        // Text the cut leaves behind still paints, followed by the mark.
        $this->assertSame('ok ' . PaneLabel::HEAD_CUT_MARK, PaneLabel::head('ok' . str_repeat("\x01", 5_000_000) . 'unseen', 40));
    }

    /**
     * A stacked side sizes each pane from its rows at the whole stack's
     * height and paints it once, at its share. {@see ToolsPane::prepare()}
     * walks once for every height, so its paint at each height up to the
     * stack's must be the pane {@see ToolsPane::layout()} paints at that
     * height, and the rows it counts must be the rows that paint has —
     * across a scroll offset, a run's calls tied with and interleaved among
     * the session's, out-of-order timestamps, pending and expanded rows.
     *
     * @testdox ToolsPane::prepare() counts and paints every height exactly as layout() does
     */
    public function testToolsPanePrepareMatchesLayoutAtEveryHeight(): void
    {
        $history = [];
        for ($i = 0; $i < 30; $i++) {
            // Mostly rising, with a few calls stamped out of order.
            $at = 1_000 + $i * 2 + ($i % 7 === 0 ? 9 : 0);
            $history[] = Message::assistant('x', $at)->withToolResults([
                ToolResult::ok('Read', "line one\nline two", 'c' . $i)->withDescription('Read(path: "f' . $i . '")'),
            ]);
        }
        $history[] = Message::toolRunning(new ToolCall('Bash', ['command' => 'ls'], 'p1'), 1_070);
        $manager = new \SugarCraft\Code\Agents\AgentManager($this->provider, new SkillRegistry());
        $manager->register(\SugarCraft\Code\Tests\Support\RosterAgent::named('reviewer')->withActive(false));
        $calls = [];
        for ($j = 0; $j < 12; $j++) {
            $calls[] = ['id' => 'd' . $j, 'label' => 'Grep(' . $j . ')', 'state' => 'ok', 'at' => 1_000 + $j * 5];
        }
        $manager->projectRemoteSubAgent(new \SugarCraft\Code\Events\SubAgentActivity('started', 'r1', 'reviewer', 'Audit', 1, '', calls: $calls));
        $chat = (new Chat($history, agentManager: $manager))->toggleToolOutput('c27')->toggleToolOutput('c3');
        $base = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);

        foreach ([0, 3, 50] as $scroll) {
            $app = $base->withPaneScroll(ToolsPane::SCROLL_ID, $scroll);
            $plan = ToolsPane::prepare($app, 40, 30);
            for ($rows = 1; $rows <= 34; $rows++) {
                [$height, $paint] = $plan($rows);
                $layout = ToolsPane::layout($app, 40, $rows);
                $this->assertSame($layout, $paint(), "scroll {$scroll}, {$rows} rows");
                $this->assertSame(substr_count($layout[0], "\n") + 1, $height, "scroll {$scroll}, {$rows} rows counted");
            }
        }
    }

    /**
     * A stacked side sizes every pane from the rows it counts and then
     * paints it once, so for every pane, at every height, the count must be
     * the rows its paint has, and the paint must be the pane's own lone
     * paint — with a line break inside a row (a todo, a skill name) among
     * the data.
     *
     * @testdox Every sidebar pane counts exactly the rows it paints, at every height
     */
    public function testEveryPaneCountsTheRowsItPaints(): void
    {
        $todos = \SugarCraft\Code\Todo\TodoList::new(
            \SugarCraft\Code\Todo\TodoItem::new('Write the parser', \SugarCraft\Code\Todo\TodoStatus::Completed),
            \SugarCraft\Code\Todo\TodoItem::new("Wire the\npane", \SugarCraft\Code\Todo\TodoStatus::InProgress),
            \SugarCraft\Code\Todo\TodoItem::new('Update the docs'),
            \SugarCraft\Code\Todo\TodoItem::new('Ship it'),
        );
        $history = [
            Message::assistant('')->withToolResults([ToolResult::ok(\SugarCraft\Code\Tools\BuiltIn\Todo::NAME, \SugarCraft\Code\Tools\BuiltIn\Todo::UPDATED . "\n\n" . $todos->render(), 't1')]),
        ];
        for ($i = 0; $i < 12; $i++) {
            $history[] = $this->callMessage(['file_path' => "/src/f{$i}.php"]);
            $history[] = Message::assistant('x')->withToolResults([ToolResult::ok('Read', "one\ntwo\nthree", 'c' . $i)]);
        }
        $manager = new \SugarCraft\Code\Agents\AgentManager($this->provider, new SkillRegistry());
        $manager->register(\SugarCraft\Code\Tests\Support\RosterAgent::named('reviewer')->withActive(false));
        for ($i = 0; $i < 6; $i++) {
            $manager->projectRemoteSubAgent(new \SugarCraft\Code\Events\SubAgentActivity('started', 'r' . $i, 'reviewer', 'Audit ' . $i, 1, ''));
            $manager->subAgent('r' . $i)->startedAt = new \DateTimeImmutable('@' . self::STARTED_AT);
        }
        // Two paints are compared, so neither may read the time of day: every
        // pane's figures come from the live registry's clock.
        $inbox = new \ArrayObject();
        $live = \SugarCraft\Code\Agents\Live\AgentLiveRegistry::of($inbox, static fn (): float => self::STARTED_AT + 75.0);
        $live->apply(new \SugarCraft\Code\Events\SubAgentActivity('started', 'r0', 'reviewer', 'Audit 0', 1, '', stats: ['startedAt' => (float) self::STARTED_AT]));
        $live->advance();
        $registry = new SkillRegistry();
        $registry->register(['on-disk' => $this->skill('on-disk', SkillSource::Native)]);
        $app = App::new($this->provider, 'test-model')
            ->withChat((new Chat($history, agentManager: $manager, liveToolEvents: $inbox))->toggleToolOutput('c11')->toggleToolOutput('c9'))
            ->withAvailableSkills($registry)
            ->withEnabledSkills(['plain', "two\nlines", 'three'])
            ->toggleAgentExpanded('r5');

        $this->assertStringContainsString('1m15s', implode("\n", \SugarCraft\Code\Tui\Components\TasksPane::lines($app)));
        $this->assertSame([75], array_values(array_unique(array_map(
            static fn (\SugarCraft\Code\Tui\AgentOutputState $entry): int => $entry->elapsedSeconds,
            \SugarCraft\Code\Tui\Components\AgentDashboardPane::entries($app),
        ))), 'the agents pane says the same');

        $planner = new \ReflectionMethod(Renderer::class, 'panePlanner');
        $lone = new \ReflectionMethod(Renderer::class, 'renderPane');
        foreach ([Pane::Files, Pane::Tools, Pane::Skills, Pane::Settings, Pane::Agents, Pane::Todo, Pane::Tasks, Pane::Context, Pane::Sessions] as $pane) {
            $plan = $planner->invoke(null, $app, $pane, 30, 24);
            for ($rows = 1; $rows <= 26; $rows++) {
                [$height, $paint] = $plan($rows);
                $painted = $paint();
                $this->assertSame(substr_count($painted, "\n") + 1, $height, "{$pane->value} at {$rows} rows");
                $this->assertSame($lone->invoke(null, $app, $pane, 30, $rows), $painted, "{$pane->value} at {$rows} rows");
            }
        }
    }

    /**
     * A finished call's label and its expanded detail are flattened once per
     * result and width: the pane paints the same rows every frame, and a
     * hostile value costs {@see PaneLabel::head()} its whole bound each time.
     *
     * @testdox ToolsPane flattens a finished call's label and detail once, not every frame
     */
    public function testToolsPaneFlattensAFinishedCallOnce(): void
    {
        $binary = str_repeat("\x01\x1b[0m\x02", 1_000_000);
        $chat = (new Chat([
            Message::assistant('ran')->withToolResults([
                ToolResult::ok('Bash', $binary, 'c1')->withArguments(['command' => $binary])->withDescription($binary),
                ToolResult::error('Read', $binary, 'c2'),
            ]),
        ]))->toggleToolOutput('c1')->toggleToolOutput('c2');
        $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);
        $frame = function (int $width) use ($app, &$out): int {
            $bytes = 0;
            PaneLabel::observeSanitizedBytesForTesting(function (int $n) use (&$bytes): void {
                $bytes += $n;
            });
            try {
                $out = ToolsPane::render($app, $width, 20);
            } finally {
                PaneLabel::observeSanitizedBytesForTesting(null);
            }

            return $bytes;
        };

        $this->assertGreaterThan(0, $frame(40));
        $first = $out;
        $this->assertSame(0, $frame(40), 'the next frame reuses every flattened value');
        $this->assertSame($first, $out, 'and paints the same pane');
        $this->assertGreaterThan(0, $frame(50), 'a new width flattens again');
        $this->assertTrue(ToolsPane::hasCalls($app));
        $this->assertSame(0, $frame(50), 'asking whether the pane has calls keeps the painted width');
    }

    // =====================================================================
    // FilesPane
    // =====================================================================

    /**
     * @testdox FilesPane::render() lists files the transcript's tool calls touched
     */
    public function testFilesPaneListsTranscriptTouchedFiles(): void
    {
        $app = $this->appWithHistory(Pane::Files, [
            $this->callMessage(['file_path' => '/proj/src/Widget.php']),
        ]);

        $output = FilesPane::render($app, 40, 20);

        $this->assertStringContainsString('Widget.php', $output);
        $this->assertStringNotContainsString('(no files attached)', $output);
    }

    /**
     * @testdox FilesPane::render() caps its rows and its walk at the pane height
     *
     * The defect this covers: one row per file the transcript had EVER
     * touched, which both blew the row budget and cost 83ms/frame at 1000
     * files.
     */
    public function testFilesPaneRespectsRowBudget(): void
    {
        $history = [];
        for ($i = 0; $i < 500; $i++) {
            $history[] = $this->callMessage(['file_path' => "/proj/src/File{$i}.php"]);
        }
        $app = $this->appWithHistory(Pane::Files, $history);

        $output = FilesPane::render($app, 40, 10);

        $this->assertLessThanOrEqual(10, substr_count($output, "\n") + 1);
    }

    /**
     * @testdox FilesPane::render() keeps the RECENT files, not the oldest ones
     *
     * Tui\Renderer clips the sidebar with clipHead() (keeps the top), so a
     * first-seen-first list froze the pane on files from the start of the
     * session.
     */
    public function testFilesPaneKeepsRecentFilesNotOldest(): void
    {
        $history = [];
        for ($i = 0; $i < 40; $i++) {
            $history[] = $this->callMessage(['file_path' => "/proj/src/File{$i}.php"]);
        }
        $app = $this->appWithHistory(Pane::Files, $history);

        $output = FilesPane::render($app, 40, 6);

        $this->assertStringContainsString('File39.php', $output);
        $this->assertStringNotContainsString('File0.php', $output);
    }

    /**
     * @testdox FilesPane::render() ignores a search tool's directory argument
     */
    public function testFilesPaneIgnoresSearchRoots(): void
    {
        $app = $this->appWithHistory(Pane::Files, [
            $this->callMessage(['pattern' => '*.php', 'path' => '/proj/src'], 'Glob'),
        ]);

        $output = FilesPane::render($app, 40, 20);

        $this->assertStringContainsString('(no files attached)', $output);
    }

    /**
     * @testdox FilesPane::render() lists a plain path argument from a non-search tool
     */
    public function testFilesPaneAcceptsBarePathArgument(): void
    {
        $app = $this->appWithHistory(Pane::Files, [
            $this->callMessage(['path' => '/proj/notes.md'], 'Open'),
        ]);

        $this->assertStringContainsString('notes.md', FilesPane::render($app, 40, 20));
    }

    /**
     * @testdox FilesPane::render() lists attached context files before transcript ones
     */
    public function testFilesPaneShowsAttachedFilesFirst(): void
    {
        $app = $this->appWithHistory(Pane::Files, [
            $this->callMessage(['file_path' => '/proj/src/Touched.php']),
        ])->withContextFiles(['/proj/Attached.php']);

        $output = FilesPane::render($app, 40, 20);

        $this->assertLessThan(
            strpos($output, 'Touched.php'),
            strpos($output, 'Attached.php'),
        );
    }

    /**
     * @testdox FilesPane::render() lists a file touched twice only once
     */
    public function testFilesPaneDeduplicatesPaths(): void
    {
        $app = $this->appWithHistory(Pane::Files, [
            $this->callMessage(['file_path' => '/proj/src/Twice.php']),
            $this->callMessage(['file_path' => '/proj/src/Twice.php']),
        ]);

        $output = FilesPane::render($app, 40, 20);

        $this->assertSame(1, substr_count($output, 'Twice.php'));
    }

    /**
     * A `file_path` argument is MODEL-authored, so it is untrusted the moment
     * this pane started sourcing paths from the transcript: an embedded LF
     * buys the model a row the pane never budgeted for, and a BEL reaches the
     * terminal.
     *
     * @testdox FilesPane::render() flattens and scrubs a model-supplied file_path
     */
    public function testFilesPaneSanitizesModelSuppliedPath(): void
    {
        $app = $this->appWithHistory(Pane::Files, [
            $this->callMessage(['file_path' => "/a/b\nEVIL\x07x.php"]),
        ]);

        $output = FilesPane::render($app, 40, 3);

        // 3 rows = 2 border edges + exactly 1 file row.
        $this->assertLessThanOrEqual(3, substr_count($output, "\n") + 1);
        $this->assertStringNotContainsString("\x07", $output);
    }

    // =====================================================================
    // SkillsPane — §10.5
    // =====================================================================

    /**
     * @testdox SkillsPane::render() lists the skills actually discovered when none is enabled
     */
    public function testSkillsPaneListsAvailableRegistrySkills(): void
    {
        $registry = new SkillRegistry();
        $registry->register(['on-disk' => $this->skill('on-disk', SkillSource::Native)]);
        $app = App::new($this->provider, 'test-model')
            ->withPane(Pane::Skills)
            ->withAvailableSkills($registry);

        $output = SkillsPane::render($app, 40, 20);

        $this->assertStringContainsString('on-disk', $output);
        $this->assertStringNotContainsString('(no skills enabled)', $output);
    }

    /**
     * @testdox SkillsPane::render() badges an imported skill in the available list
     */
    public function testSkillsPaneBadgesAvailableForeignSkill(): void
    {
        $registry = new SkillRegistry();
        $registry->register(['imported' => $this->skill('imported', SkillSource::Claude)]);
        $app = App::new($this->provider, 'test-model')
            ->withPane(Pane::Skills)
            ->withAvailableSkills($registry);

        $output = SkillsPane::render($app, 40, 20);

        $this->assertStringContainsString('[claude]', $output);
        $this->assertMatchesRegularExpression('/\[claude\].*imported/s', $output);
    }

    /**
     * @testdox SkillsPane::render() caps the available list at the pane height
     */
    public function testSkillsPaneRespectsRowBudget(): void
    {
        $registry = new SkillRegistry();
        $skills = [];
        for ($i = 0; $i < 60; $i++) {
            $skills["skill-{$i}"] = $this->skill("skill-{$i}", SkillSource::Native);
        }
        $registry->register($skills);
        $app = App::new($this->provider, 'test-model')
            ->withPane(Pane::Skills)
            ->withAvailableSkills($registry);

        $output = SkillsPane::render($app, 40, 9);

        $this->assertLessThanOrEqual(9, substr_count($output, "\n") + 1);
    }

    /**
     * @testdox SkillsPane::render() prefers the enabled skills over the available list
     */
    public function testSkillsPanePrefersEnabledSkills(): void
    {
        $registry = new SkillRegistry();
        $registry->register(['available-only' => $this->skill('available-only', SkillSource::Native)]);
        $app = App::new($this->provider, 'test-model')
            ->withPane(Pane::Skills)
            ->withAvailableSkills($registry)
            ->withEnabledSkills(['turned-on']);

        $output = SkillsPane::render($app, 40, 20);

        $this->assertStringContainsString('turned-on', $output);
        $this->assertStringNotContainsString('available-only', $output);
    }

    /**
     * An App whose hosted Chat carries $history, focused on $pane.
     *
     * @param list<Message> $history
     */
    private function appWithHistory(Pane $pane, array $history): App
    {
        return App::new($this->provider, 'test-model')
            ->withPane($pane)
            ->withChat(new Chat($history));
    }

    /**
     * An assistant message carrying one tool call with $arguments.
     *
     * @param array<string, mixed> $arguments
     */
    private function callMessage(array $arguments, string $tool = 'Read'): Message
    {
        return Message::assistant('calling')
            ->withToolCalls([new ToolCall($tool, $arguments, 'call-' . spl_object_id((object) $arguments))]);
    }

    private function skill(string $name, SkillSource $source): Skill
    {
        return new Skill(
            name: $name,
            description: 'A skill',
            userInvocable: true,
            disableModelInvocation: false,
            allowedTools: null,
            disallowedTools: null,
            model: null,
            effort: 'medium',
            context: 'fresh',
            paths: [],
            content: 'Body.',
            sourcePath: "/tmp/{$name}/SKILL.md",
            source: $source,
        );
    }

    /**
     * @testdox A collapsed row never builds its detail; expanding one row builds it exactly once
     *
     * The detail is handed to the layout as a deferred build so a row the
     * reader never opened costs nothing. The scan observer is the pin:
     * building a detail walks that row's output once, so the count says
     * which rows were built.
     */
    public function testCollapsedRowsNeverBuildTheirDetail(): void
    {
        $chat = new Chat([
            Message::assistant('ran')->withToolResults([ToolResult::ok('Bash', str_repeat("line\n", 200), 'c1')]),
            Message::assistant('read')->withToolResults([ToolResult::ok('Read', 'contents of the file', 'c2')]),
        ]);
        $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);

        $builds = 0;
        ToolsPane::observeOutputScansForTesting(static function () use (&$builds): void {
            $builds++;
        });
        try {
            $plain = \SugarCraft\Core\Util\Ansi::strip(ToolsPane::render($app, 40, 20));
            $this->assertSame(0, $builds, 'a collapsed row builds no detail');
            $this->assertStringContainsString('Bash', $plain, 'the collapsed row still paints its label');
            $this->assertStringContainsString('Read', $plain);

            $opened = $chat->toggleToolOutput('c1');
            $expanded = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($opened);
            ToolsPane::render($expanded, 40, 20);
            $this->assertSame(1, $builds, 'one expanded row builds its detail exactly once');
        } finally {
            ToolsPane::observeOutputScansForTesting(null);
        }
    }

    /**
     * @testdox An expanded row scans its output once across frames, not once per frame
     *
     * The pane lays out twice in a stacked frame and repaints on every
     * tick; re-walking a megabyte of output for the line count each time
     * made an open row the most expensive thing on the screen.
     */
    public function testAnExpandedRowScansItsOutputOnceAcrossFrames(): void
    {
        $chat = (new Chat([
            Message::assistant('ran')->withToolResults([ToolResult::ok('Bash', str_repeat("line\n", 5000), 'c1')]),
        ]))->toggleToolOutput('c1');
        $app = App::new($this->provider, 'test-model')->withPane(Pane::Tools)->withChat($chat);

        $scans = 0;
        ToolsPane::observeOutputScansForTesting(static function () use (&$scans): void {
            $scans++;
        });
        try {
            $first = ToolsPane::render($app, 40, 20);
            $second = ToolsPane::render($app, 40, 20);
        } finally {
            ToolsPane::observeOutputScansForTesting(null);
        }

        $this->assertSame(1, $scans, 'the second frame rides the head memo');
        $this->assertSame($first, $second, 'the memo paints the same bytes');
    }
}
