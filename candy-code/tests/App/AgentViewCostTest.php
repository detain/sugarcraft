<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\OpenAgentViewMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolCall;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * What a frame of an open Agent View costs, in work counters: it does not
 * grow with the run's transcript, and neither does one more log line.
 */
final class AgentViewCostTest extends TestCase
{
    private string $log = '';

    protected function setUp(): void
    {
        Renderer::setAgentView(null);
        Renderer::setTranscriptWindowCheck(false);
    }

    protected function tearDown(): void
    {
        Renderer::leaveRowsTo(null);
        Renderer::setTranscriptWindowCheck(getenv('CANDY_CODE_TRANSCRIPT_WINDOW_CHECK') === '1');
        Renderer::setAgentView(null);
        Renderer::clearZones();
        @unlink($this->log);
        @rmdir(\dirname($this->log));
    }

    public function testAFrameOfALongRunVisitsNoMoreBlocksThanOneOfAShortRun(): void
    {
        $cost = [];
        foreach ([40, 1200] as $items) {
            $app = $this->open($items);
            self::paint($app);
            self::paint($app->withStatus('another frame'));
            $cost[$items] = Renderer::transcriptWindowStats();
        }

        $this->assertGreaterThan(20 * $cost[40]['blocks'], $cost[1200]['blocks']);
        foreach (['rendered', 'visited', 'refitted'] as $work) {
            $this->assertSame(0, $cost[1200][$work], "{$work}: a frame where nothing changed takes every block from the last one");
        }
        $this->assertSame($cost[40]['scannedRows'], $cost[1200]['scannedRows']);
    }

    public function testOneMoreLogLineLaysOutOneMoreRow(): void
    {
        $app = $this->open(1200);
        self::paint($app);

        SubAgentTranscriptLog::at($this->log)->assistant('One more thing.');
        [$app] = $app->update(new OpenAgentViewMsg('run-1'));

        $this->assertStringContainsString('One more thing.', self::paint($app));
        $stats = Renderer::transcriptWindowStats();
        $this->assertLessThanOrEqual(2, $stats['rendered']);
        $this->assertLessThanOrEqual(3, $stats['visited']);
        $this->assertLessThanOrEqual(2, $stats['planned'], 'the rows above are not asked again which of them are shown');
    }

    /** However the log grows, the plan it is grown by is the one a fresh look makes. */
    public function testAGrownTranscriptIsPlannedAsAFreshOneIs(): void
    {
        $plan = new \ReflectionMethod(Renderer::class, 'historyPlan');
        $kept = new \ReflectionProperty(Renderer::class, 'historyPlan');
        $grown = null;
        $rows = \SugarCraft\Code\Agents\Live\TranscriptRows::none()->limitedTo(40, 'log');
        mt_srand(7);
        $open = [];
        for ($i = 0; $i < 400; $i++) {
            $item = match (mt_rand(0, 6)) {
                0 => ['t' => 'user', 'text' => "q{$i}"],
                1 => ['t' => 'assistant', 'text' => "a{$i}"],
                2 => ['t' => 'thinking', 'text' => "t{$i}"],
                3 => ['t' => 'status', 'status' => 'x', 'outcome' => "o{$i}"],
                4 => $open === [] ? ['t' => 'tool_result', 'callId' => "none{$i}", 'tool' => 'Bash', 'ok' => true, 'content' => 'x']
                    : ['t' => 'tool_result', 'callId' => array_splice($open, mt_rand(0, \count($open) - 1), 1)[0], 'tool' => 'Bash', 'ok' => true, 'content' => 'x'],
                default => ['t' => 'tool_call', 'callId' => $open[] = "c{$i}", 'tool' => 'Bash', 'args' => ['command' => 'ls']],
            };
            $rows = $rows->with([$item]);
            $kept->setValue(null, $grown);
            $byGrowth = $plan->invoke(null, $rows->rows(), [], false);
            $grown = $kept->getValue();
            $kept->setValue(null, null);
            $fresh = $plan->invoke(null, $rows->rows(), [], false);
            $this->assertEquals($fresh, $byGrowth, "after item {$i}, a {$item['t']}");
            $this->assertSame(array_map(array_keys(...), [$fresh['visible'], $fresh['runOf']]), array_map(array_keys(...), [$byGrowth['visible'], $byGrowth['runOf']]));
        }
        $kept->setValue(null, null);
    }

    public function testAMessageOnItsWayDoesNotLayTheTranscriptOutAgain(): void
    {
        $app = $this->open(1200)->recordAgentMessage(new AgentMessageSentMsg('run-1', 'explore', 'look at auth', AgentMessageSentMsg::QUEUED, 'm1'));
        $this->assertStringContainsString('look at auth', self::paint($app));
        self::paint($app->withStatus('another frame'));
        $this->assertSame(0, Renderer::transcriptWindowStats()['visited']);
        $this->assertSame($app->agentViewFrame()['rows'] ?? null, $app->agentViewFrame()['rows'] ?? []);

        SubAgentTranscriptLog::at($this->log)->append(SubAgentTranscriptLog::T_INBOX, ['text' => 'look at auth', 'msgId' => 'm1']);
        [$app] = $app->update(new OpenAgentViewMsg('run-1'));
        $this->assertSame(1, substr_count(self::paint($app), 'look at auth'), 'read: the log\'s own row stands for it');
    }

    public function testTheChatBehindTheViewKeepsItsLayout(): void
    {
        $app = $this->app(4);
        self::paint($app);
        self::paint($app->withStatus('another frame'));
        $repaint = Renderer::transcriptWindowStats();
        [$open] = $app->update(new OpenAgentViewMsg('run-1'));
        self::paint($open);
        self::paint($open->closeAgentView());

        // The view had the one plan that is kept, so which rows are shown is asked again.
        $this->assertSame($repaint, array_replace(Renderer::transcriptWindowStats(), ['planned' => 0]));
    }

    /** A run opened for the first time paints its end; the rest is laid out between frames. */
    public function testALongRunOpensAtItsEnd(): void
    {
        $told = 0;
        Renderer::leaveRowsTo(static function () use (&$told): void {
            $told++;
        });
        $app = $this->open(1200);

        $this->assertStringContainsString('answer 1200', self::paint($app));
        $this->assertSame(1, $told);
        $this->assertLessThan(200, Renderer::transcriptWindowStats()['rendered']);

        while (Renderer::fillTranscript(1_000_000)) {
        }
        self::paint($app->withStatus('another frame'));
        $this->assertSame(0, Renderer::transcriptWindowStats()['rendered']);
        $this->assertGreaterThan(1000, Renderer::transcriptWindowStats()['blocks']);
    }

    public function testCtrlOOpensTheOutputInSightAndNotTheChatsNewest(): void
    {
        $app = $this->open(0);
        $log = SubAgentTranscriptLog::at($this->log);
        $log->toolCall('in-view', 'Bash', ['command' => 'make']);
        $log->toolResult('in-view', 'Bash', true, implode("\n", array_map(static fn (int $n): string => "built part {$n}", range(1, 60))));
        [$app] = $app->update(new OpenAgentViewMsg('run-1'));
        self::paint($app);

        [$opened] = $app->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));

        $this->assertTrue($opened->chat?->isToolOutputExpanded('in-view'));
        $this->assertStringContainsString('built part 60', self::paint($opened));
    }

    private function open(int $items): App
    {
        return $this->app($items)->openAgentView('run-1');
    }

    private function app(int $items): App
    {
        $chat = (new Chat(
            history: [Message::user('audit everything'), Message::toolRunning(new ToolCall('Task', [], 'call_1'))],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
        ))->withSize(100, 24);
        @unlink($this->log);
        @rmdir(\dirname($this->log));
        $log = SubAgentTranscriptLog::forRun('view-cost-' . bin2hex(random_bytes(4)), 'run-1');
        $this->log = $log->path();
        $log->user('the task');
        for ($i = 1; $i <= $items; $i++) {
            $i % 2 === 0 ? $log->assistant("answer {$i}") : $log->user("question {$i}");
        }
        $chat->agentLive()->apply(new SubAgentActivity(
            SubAgentActivity::OP_STARTED, 'run-1', 'explore', 'a task', 1, '',
            parentCallId: 'call_1',
            transcriptLog: $log->path(),
        ));
        [$app] = App::new($this->createMock(ProviderInterface::class), 'm')->withChat($chat)->update(new WindowSizeMsg(100, 24));

        return $app;
    }

    private static function paint(App $app): string
    {
        $view = $app->view();

        return Ansi::strip(\is_string($view) ? $view : $view->body);
    }
}
