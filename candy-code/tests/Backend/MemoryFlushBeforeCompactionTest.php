<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Context\Compaction\MemoryFlush;
use SugarCraft\Code\Context\Compaction\StepSummarizer;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Events\UsageUpdated;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Memory\MemoryWriter;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Runtime;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\MemoryTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Usage;

/**
 * Roadmap 2.11: before the engine writes a step summary, one silent step lets
 * the model save to memory — only the Memory tool runs, the step never joins
 * the conversation, and it happens once per compaction cycle. The cycle is
 * counted on the session's {@see ContextLedger}, so it spans turns, and the
 * host's compactions (`/compact`, the 85% tier) flush through
 * {@see EngineBackend::summariseAsync()} on the same count.
 */
final class MemoryFlushBeforeCompactionTest extends TestCase
{
    private string $dir;

    private MemoryStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crush-memflush-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/home', 0o700, true);
        mkdir($this->dir . '/repo', 0o700, true);
        $this->store = new MemoryStore($this->dir . '/home');
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    public function testTheFlushRunsSilentlyBeforeTheSummaryAndOnlyMemoryWrites(): void
    {
        $probe = self::probe();
        $provider = self::provider(summary: 'SUMMARY OF STEPS 1-2.');
        $events = [];

        $turn = $this->engine($provider)->withTools([$probe, $this->memoryTool()])->completeTranscript(
            [new UserMessage('map the project')],
            onStep: static function (object $event) use (&$events): void {
                $events[] = $event;
            },
        );

        // Three tool steps, the flush, the summary, the step that answers.
        $this->assertCount(6, $provider->requests);
        $flush = $provider->requests[3];
        $this->assertTrue(self::isFlush($flush));
        $this->assertTrue(self::isSummary($provider->requests[4]));
        $this->assertSame(self::advertised($provider->requests[2]->tools), self::advertised($flush->tools), 'every tool stays advertised: a cached prefix');
        $this->assertSame($provider->requests[2]->systemPrompt, $flush->systemPrompt);
        $this->assertSame(
            self::wire($provider->requests[2]->messages),
            self::wire(\array_slice($flush->messages, 0, \count($provider->requests[2]->messages))),
            'the flush request extends the last request sent: a cached prefix',
        );

        $notes = $this->store->list('user');
        $this->assertCount(1, $notes, 'the Memory call ran');
        $this->assertStringContainsString('the build runs through make ci', $notes[0]->content());
        $this->assertSame(3, $probe->runs, 'any other tool is refused during the flush');

        $this->assertSame(
            self::wire(\array_slice($provider->requests[2]->messages, 0, \count($provider->requests[4]->messages) - 1)),
            self::wire(\array_slice($provider->requests[4]->messages, 0, -1)),
            'silent: the summary request carries none of the flush',
        );
        foreach ($turn->transcript as $message) {
            $this->assertFalse($message instanceof UserMessage && str_starts_with($message->content(), MemoryFlush::INSTRUCTION));
            $this->assertFalse($message instanceof AssistantMessage && self::callsMemory($message), 'the flush step is not in the transcript');
        }
        $this->assertCount(6, array_filter($events, static fn (object $e): bool => $e instanceof UsageUpdated), 'the flush is billed like a step');
        $this->assertSame('all mapped', $turn->reply->content);
    }

    public function testOncePerCompactionCycleEvenWhenTheSummaryIsRetried(): void
    {
        // The summary fails every time, so each later step is still over
        // budget and retries it; the cycle has not moved, so no second flush.
        $provider = self::provider(summary: null, steps: 4);

        $this->engine($provider)->withTools([self::probe(), $this->memoryTool()])->completeTranscript([new UserMessage('map the project')]);

        $this->assertSame(2, \count(array_filter($provider->requests, self::isSummary(...))), 'the summary was tried twice');
        $this->assertSame(1, \count(array_filter($provider->requests, self::isFlush(...))), 'the memory was flushed once');
    }

    /** Across turns: a session whose ledger already flushed this cycle is not flushed again. */
    public function testALedgerThatFlushedThisCycleIsNotFlushedAgainOnALaterTurn(): void
    {
        $provider = self::provider(summary: 'SUMMARY.');

        $this->engine($provider)->withContextLedger(ContextLedger::new()->withMemoryFlushed())
            ->withTools([self::probe(), $this->memoryTool()])
            ->completeTranscript([new UserMessage('map the project')]);

        $this->assertSame(0, \count(array_filter($provider->requests, self::isFlush(...))));
        $this->assertSame(1, \count(array_filter($provider->requests, self::isSummary(...))));
    }

    /** The turn hands its flush mark back on the ledger it ends with, for the host to keep. */
    public function testTheTurnsLedgerCarriesTheFlushToTheNextTurn(): void
    {
        $failed = $this->engine(self::provider(summary: null))->withContextLedger(ContextLedger::new())
            ->withTools([self::probe(), $this->memoryTool()])
            ->completeTranscript([new UserMessage('map the project')]);
        $ledger = $failed->reply->contextLedger;
        $this->assertNotNull($ledger);
        $this->assertFalse($ledger->memoryFlushDue(), 'the summary failed: the cycle stays flushed for the next turn');

        $landed = $this->engine(self::provider(summary: 'SUMMARY.'))->withContextLedger(ContextLedger::new())
            ->withTools([self::probe(), $this->memoryTool()])
            ->completeTranscript([new UserMessage('map the project')]);
        $this->assertSame(1, $landed->reply->contextLedger?->compactionCycle);
        $this->assertTrue($landed->reply->contextLedger->memoryFlushDue(), 'the summary landed: the next cycle owes a flush');
    }

    /**
     * The host's compactions: the summary request {@see EngineBackend::summariseAsync()}
     * sends is preceded, when asked, by the same silent flush — on the
     * conversation's own model even when summaries go to another, nothing of
     * it in the summary request, its usage added to the reply's.
     */
    public function testTheHostSummaryFlushesFirstWhenAsked(): void
    {
        $probe = self::probe();
        $provider = self::hostProvider(summary: 'THE SUMMARY');
        $engine = $this->engine($provider)->withTools([$probe, $this->memoryTool()])->withSummaryModel('small');
        $history = [\SugarCraft\Code\Message::user('first question'), \SugarCraft\Code\Message::assistant('first answer')];

        $reply = (new \ReflectionMethod($engine, 'summaryReply'))->invoke($engine, $history, 'SUMMARISE NOW', null, null, true);

        $this->assertCount(2, $provider->requests);
        [$flush, $summary] = $provider->requests;
        $this->assertTrue(self::isFlush($flush));
        $this->assertSame('m', $flush->model, 'the flush reads the conversation\'s own cached prefix');
        $this->assertSame('small', $summary->model);
        $this->assertSame(self::advertised($flush->tools), self::advertised($summary->tools));
        $this->assertSame(
            self::wire(\array_slice($flush->messages, 0, -1)),
            self::wire(\array_slice($summary->messages, 0, -1)),
            'silent: the summary request carries none of the flush',
        );
        $this->assertSame(0, $probe->runs, 'any other tool is refused during the flush');
        $notes = $this->store->list('user');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('the build runs through make ci', $notes[0]->content());
        $this->assertSame('THE SUMMARY', $reply->content);
        $this->assertSame(100, $reply->usage?->inputTokens, 'the flush is billed with the summary');
    }

    public function testTheHostSummaryDoesNotFlushUnlessAskedOrWithoutAMemoryTool(): void
    {
        $history = [\SugarCraft\Code\Message::user('q'), \SugarCraft\Code\Message::assistant('a')];

        $provider = self::hostProvider(summary: 'S');
        $engine = $this->engine($provider)->withTools([self::probe(), $this->memoryTool()]);
        (new \ReflectionMethod($engine, 'summaryReply'))->invoke($engine, $history, 'go');
        $this->assertCount(1, $provider->requests, 'not asked: the summary alone');

        $provider = self::hostProvider(summary: 'S');
        $engine = $this->engine($provider)->withTools([self::probe()]);
        (new \ReflectionMethod($engine, 'summaryReply'))->invoke($engine, $history, 'go', null, null, true);
        $this->assertCount(1, $provider->requests, 'no Memory tool, nowhere to write');
    }

    /** A flush that fails costs the host's summary nothing. */
    public function testAFailedHostFlushStillSummarises(): void
    {
        $provider = new ScriptedProvider([
            static function (CompleteRequest $request): CompleteResponse {
                if (self::isFlush($request)) {
                    throw new \RuntimeException('flush call failed');
                }

                return new CompleteResponse(content: 'S', usage: Usage::new(60, 0.0, 50, 10, 0));
            },
        ]);
        $engine = $this->engine($provider)->withTools([$this->memoryTool()]);

        $reply = (new \ReflectionMethod($engine, 'summaryReply'))->invoke($engine, [\SugarCraft\Code\Message::user('q')], 'go', null, null, true);

        $this->assertSame('S', $reply->content);
        $this->assertSame(50, $reply->usage?->inputTokens);
    }

    /** The forked route `/compact` takes: the flush's Memory write lands from the summary's child. */
    public function testSummariseAsyncFlushesInTheForkedChild(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('summariseAsync() runs in-process without pcntl');
        }

        $engine = $this->engine(self::hostProvider(summary: 'FORKED SUMMARY'))->withTools([self::probe(), $this->memoryTool()]);

        $reply = self::settle($engine->summariseAsync(
            [\SugarCraft\Code\Message::user('q'), \SugarCraft\Code\Message::assistant('a')],
            'summarise',
            null,
            flushMemory: true,
        ));

        $this->assertInstanceOf(\SugarCraft\Code\Message::class, $reply);
        $this->assertSame('FORKED SUMMARY', $reply->content);
        $this->assertSame(100, $reply->usage?->inputTokens, 'the flush\'s usage crossed the frame with the summary\'s');
        $this->assertCount(1, $this->store->list('user'), 'the note the child saved is on disk');
    }

    /** W9 integration: an over-budget turn with nothing a summary could condense is sent no flush. */
    public function testNothingToCondenseNoFlush(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'hi')], contextWindow: 2_000);

        $this->engine($provider)->withTools([self::probe(), $this->memoryTool()])
            ->completeTranscript([new UserMessage(str_repeat('a long first prompt ', 800))]);

        $this->assertCount(1, $provider->requests, 'one request: the answer');
        $this->assertSame(0, \count(array_filter($provider->requests, self::isFlush(...))));
    }

    public function testNoMemoryToolNoFlush(): void
    {
        $provider = self::provider(summary: 'SUMMARY.');

        $this->engine($provider)->withTools([self::probe()])->completeTranscript([new UserMessage('map the project')]);

        $this->assertSame(0, \count(array_filter($provider->requests, self::isFlush(...))));
        $this->assertSame(1, \count(array_filter($provider->requests, self::isSummary(...))));
    }

    /**
     * Steps call `probe` (30k of output each) until $steps tool steps ran, then
     * answer; 100k window, so the fourth request is the first over budget. The
     * flush is answered with a Memory save and a probe call; the summary with
     * $summary, or a failure for null.
     *
     * ISS-070: the flush answers its caller with the saved rows themselves,
     * not a discarded count — one per Memory call that succeeded, none for
     * the step's other rows or for a refused tool.
     */
    public function testTheFlushReturnsOneSavedRowPerSuccessfulMemoryCall(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('f1', 'Memory', ['action' => 'save', 'content' => 'the build runs through make ci', 'scope' => 'user', 'type' => 'convention']),
                new ToolCall('f2', 'probe', ['n' => 99]),
            ]),
            new CompleteResponse(content: 'flushed'),
        ]);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(MemoryFlush::new());
        $app = App::new($provider, 'm')
            ->withRoot($this->dir . '/repo')
            ->withTools([$this->memoryTool()])
            ->withMessages([new UserMessage('map the project')]);

        $saved = MemoryFlush::run(new Runtime($provider, $hooks), $app, static function (AssistantMessage $reply): void {
        });

        self::assertCount(1, $saved, 'the refused probe costs no row');
        self::assertMatchesRegularExpression('/^Saved note [0-9a-f]{32} \(scope: user, /', $saved[0], 'the row is what the Memory tool answered');
    }

    /**
     * The saved count is the notes the flush WROTE: a `recall` or `view` it
     * made to check what memory already holds succeeds as well, and used to
     * be counted as a saved note. A save and an edit each count.
     */
    public function testOnlyTheMemoryCallsThatWriteAreCountedAsSaved(): void
    {
        $kept = $this->store->add('tabs are four spaces wide', 'user', [\SugarCraft\Code\Memory\AutoMemoryConsolidator::TAG]);
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('r1', 'Memory', ['action' => 'recall', 'query' => 'build']),
                new ToolCall('v1', 'Memory', ['action' => 'view', 'id' => '']),
                new ToolCall('s1', 'Memory', ['action' => 'save', 'content' => 'the build runs through make ci', 'scope' => 'user', 'type' => 'convention']),
                new ToolCall('e1', 'Memory', ['action' => 'str_replace', 'id' => $kept, 'old_str' => 'four', 'new_str' => 'two']),
            ]),
            new CompleteResponse(content: 'flushed'),
        ]);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(MemoryFlush::new());
        $app = App::new($provider, 'm')
            ->withRoot($this->dir . '/repo')
            ->withTools([$this->memoryTool()])
            ->withMessages([new UserMessage('map the project')]);

        $saved = MemoryFlush::run(new Runtime($provider, $hooks), $app, static function (AssistantMessage $reply): void {
        });

        self::assertCount(2, $saved, 'the save and the edit; not the recall or the view');
        self::assertMatchesRegularExpression('/^Saved note /', $saved[0]);
        self::assertSame("Updated note {$kept}.", $saved[1]);
    }

    /**
     * Nobody asked for the flush and nobody watches it, so it keeps to what the
     * automatic passes may do: no deletes, no edit of a note a person wrote or
     * changed, and a copy before it edits one of its own.
     */
    public function testTheFlushDeletesNothingAndEditsOnlyAutomaticNotesAfterACopy(): void
    {
        $auto = [\SugarCraft\Code\Memory\AutoMemoryConsolidator::TAG];
        $mine = $this->store->add('merges need two reviews', 'user');
        $changed = $this->store->add('deploys need one approval', 'user', $auto);
        $this->store->update($changed, $this->store->get($changed)?->withContent('deploys need two approvals')->withModifiedAt(new \DateTimeImmutable('+1 minute')) ?? self::fail('no note'));
        $own = $this->store->add('releases go out on monday', 'user', $auto);
        $before = (string) file_get_contents((string) $this->store->notePath($own));
        $edit = static fn (string $call, string $id, string $old, string $new): ToolCall => new ToolCall($call, 'Memory', ['action' => 'str_replace', 'id' => $id, 'old_str' => $old, 'new_str' => $new]);
        $flush = function (ToolCall ...$calls): array {
            $provider = new ScriptedProvider([new CompleteResponse(content: '', toolCalls: $calls), new CompleteResponse(content: 'flushed')]);
            $hooks = new HookManager(new HookRegistry());
            $hooks->register(MemoryFlush::new());
            $app = App::new($provider, 'm')->withRoot($this->dir . '/repo')->withTools([$this->memoryTool()])->withMessages([new UserMessage('map the project')]);

            return MemoryFlush::run(new Runtime($provider, $hooks), $app, static function (AssistantMessage $reply): void {
            });
        };

        $saved = $flush(
            new ToolCall('d1', 'Memory', ['action' => 'delete', 'id' => $mine]),
            new ToolCall('d2', 'Memory', ['action' => 'delete', 'id' => $own]),
            $edit('e1', $mine, 'two reviews', 'no review'),
            $edit('e2', $changed, 'two approvals', 'no approval'),
            $edit('e3', $own, 'monday', 'tuesday'),
            new ToolCall('s1', 'Memory', ['action' => 'save', 'content' => 'the build runs through make ci', 'scope' => 'user']),
        );

        self::assertSame("Updated note {$own}.", $saved[0] ?? null);
        self::assertCount(2, $saved, 'the edit of its own note and the save');
        self::assertSame('merges need two reviews', $this->store->get($mine)?->content());
        self::assertSame('deploys need two approvals', $this->store->get($changed)?->content());
        self::assertSame('releases go out on tuesday', $this->store->get($own)?->content());
        $copies = glob("{$this->store->path()}/" . \SugarCraft\Code\Memory\AutoNotes::COPIES . implode('/', ['', '*', '*.md'])) ?: [];
        self::assertCount(1, $copies);
        self::assertSame($before, file_get_contents($copies[0]));

        // What it wrote is automatic, so a later flush may correct it.
        preg_match('/[0-9a-f]{32}/', $saved[1], $id);
        self::assertSame(["Updated note {$id[0]}."], $flush($edit('e4', $id[0], 'make ci', 'make check')));
        self::assertSame(["Updated note {$own}."], $flush($edit('e5', $own, 'tuesday', 'friday')));
    }

    /**
     * What a request tells the provider about its tools.
     *
     * @param iterable<\SugarCraft\Code\Tools\Tool> $tools
     * @return list<array{string, string, array<string, mixed>}>
     */
    private static function advertised(iterable $tools): array
    {
        $rows = [];
        foreach ($tools as $tool) {
            $rows[] = [$tool->name(), $tool->description(), $tool->inputSchema()];
        }

        return $rows;
    }

    /** The flush is one step: a refusal would reach nobody, and the fact would be gone. */
    public function testANoteThatResemblesAnotherIsSavedByTheFlush(): void
    {
        $this->store->add('Reviewers end every report with a verdict line that the router parses, PASS or FAIL.', 'project');
        $save = static fn (string $id, string $content): ToolCall => new ToolCall($id, 'Memory', ['action' => 'save', 'content' => $content]);
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                $save('f1', 'Every reviewer report must end with a verdict line, PASS or FAIL, which the router parses.'),
                $save('f2', 'Every reviewer report must end with a verdict line, PASS or FAIL, which the router parses.'),
            ]),
            new CompleteResponse(content: 'flushed'),
        ]);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(MemoryFlush::new());
        $app = App::new($provider, 'm')->withRoot($this->dir . '/repo')->withTools([$this->memoryTool()])->withMessages([new UserMessage('map the project')]);

        self::assertCount(1, MemoryFlush::run(new Runtime($provider, $hooks), $app, static function (AssistantMessage $reply): void {
        }), 'the resembling note is saved, its exact repeat is not');
    }

    /**
     * The automatic memory pass and the flush read the same stretch of work, so
     * the flush is told what was saved minutes ago, and nothing older.
     */
    public function testTheRequestNamesTheNotesSavedInTheLastFewMinutes(): void
    {
        self::assertSame(MemoryFlush::INSTRUCTION, MemoryFlush::request([$this->memoryTool()]));

        $id = $this->store->add('the build runs through make ci');
        $request = MemoryFlush::request([$this->memoryTool()]);

        self::assertStringStartsWith(MemoryFlush::INSTRUCTION, $request);
        self::assertStringEndsWith("\n- {$id}: the build runs through make ci", $request);
        $this->store->delete($id);
        $auto = $this->store->add('the build runs through make ci', 'user', [\SugarCraft\Code\Memory\AutoMemoryConsolidator::TAG]);
        self::assertStringEndsWith("\n- {$auto} (automatic): the build runs through make ci", MemoryFlush::request([$this->memoryTool()]), 'the only kind it may edit');
        self::assertSame(
            MemoryFlush::INSTRUCTION,
            MemoryFlush::request([$this->memoryTool()], new \DateTimeImmutable('+' . (MemoryFlush::RECENT_SECONDS + 5) . ' seconds')),
        );
        self::assertStringContainsString('write the cause as "suspected" unless', MemoryFlush::INSTRUCTION);
        self::assertStringContainsString('`tags` is a JSON array', MemoryFlush::INSTRUCTION);
    }

    private static function provider(?string $summary, int $steps = 3): ScriptedProvider
    {
        $step = 0;

        return new ScriptedProvider([
            static function (CompleteRequest $request) use (&$step, $summary, $steps): CompleteResponse {
                if (self::isFlush($request)) {
                    return new CompleteResponse(content: '', toolCalls: [
                        new ToolCall('f1', 'Memory', ['action' => 'save', 'content' => 'the build runs through make ci', 'scope' => 'user', 'type' => 'convention']),
                        new ToolCall('f2', 'probe', ['n' => 99]),
                    ], usage: Usage::new(60, 0.0, 50, 10, 0));
                }
                if (self::isSummary($request)) {
                    if ($summary === null) {
                        throw new \RuntimeException('summary call failed');
                    }

                    return new CompleteResponse(content: $summary, usage: Usage::new(60, 0.0, 50, 10, 0));
                }
                $step++;

                return $step <= $steps
                    ? new CompleteResponse(content: '', toolCalls: [new ToolCall("c{$step}", 'probe', ['n' => $step])])
                    : new CompleteResponse(content: 'all mapped');
            },
        ], contextWindow: 100_000);
    }

    /**
     * The host summary's provider: the flush is answered with a Memory save
     * and a probe call, the summary with $summary; 50 input tokens each.
     */
    private static function hostProvider(string $summary): ScriptedProvider
    {
        return new ScriptedProvider([
            static function (CompleteRequest $request) use ($summary): CompleteResponse {
                if (self::isFlush($request)) {
                    return new CompleteResponse(content: '', toolCalls: [
                        new ToolCall('f1', 'Memory', ['action' => 'save', 'content' => 'the build runs through make ci', 'scope' => 'user', 'type' => 'convention']),
                        new ToolCall('f2', 'probe', ['n' => 99]),
                    ], usage: Usage::new(60, 0.0, 50, 10, 0));
                }

                return new CompleteResponse(content: $summary, usage: Usage::new(60, 0.0, 50, 10, 0));
            },
        ]);
    }

    private static function settle(PromiseInterface $promise): mixed
    {
        $loop = Loop::get();
        $settled = false;
        $value = null;
        $failure = null;
        $promise->then(
            static function ($v) use (&$settled, &$value, $loop): void {
                $settled = true;
                $value = $v;
                $loop->stop();
            },
            static function (\Throwable $e) use (&$settled, &$failure, $loop): void {
                $settled = true;
                $failure = $e;
                $loop->stop();
            },
        );
        if (!$settled) {
            $watchdog = $loop->addTimer(30.0, static function () use ($loop, &$failure): void {
                $failure = new \RuntimeException('never settled');
                $loop->stop();
            });
            $loop->run();
            $loop->cancelTimer($watchdog);
        }
        if ($failure !== null) {
            self::fail('the promise failed: ' . $failure->getMessage());
        }

        return $value;
    }

    private static function isFlush(CompleteRequest $request): bool
    {
        $last = $request->messages[array_key_last($request->messages)] ?? null;

        return $last instanceof UserMessage && str_starts_with($last->content(), MemoryFlush::INSTRUCTION);
    }

    private static function isSummary(CompleteRequest $request): bool
    {
        $last = $request->messages[array_key_last($request->messages)] ?? null;

        return $last instanceof UserMessage && $last->content() === StepSummarizer::INSTRUCTION;
    }

    private static function callsMemory(AssistantMessage $message): bool
    {
        foreach ($message->toolCalls() ?? [] as $call) {
            if ($call->name() === MemoryTool::NAME) {
                return true;
            }
        }

        return false;
    }

    private function memoryTool(): MemoryTool
    {
        return new MemoryTool(MemoryWriter::new($this->store, $this->dir . '/repo'));
    }

    private function engine(ScriptedProvider $provider): EngineBackend
    {
        return EngineBackend::new($provider, 'm')->withoutHooks()->withRoot($this->dir . '/repo');
    }

    /** @return object{runs:int}&Tool */
    private static function probe(): Tool
    {
        return new class () implements Tool {
            public int $runs = 0;

            public function name(): string
            {
                return 'probe';
            }

            public function description(): string
            {
                return 'Reads a lot.';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]];
            }

            public function execute(array $args): ToolResult
            {
                $this->runs++;

                return new ToolResult(toolCallId: '', content: str_repeat('lorem ipsum ', 10_000));
            }
        };
    }

    /** @param list<mixed> $messages */
    private static function wire(array $messages): string
    {
        return (string) json_encode(array_map(static fn (Message $m): array => $m->toArray(), $messages));
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }
}
