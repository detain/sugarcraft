<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\MailboxTurnInbox;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\CommandObservation;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\StepScope;
use SugarCraft\Code\Workflows\UnfinishedSteps;
use SugarCraft\Code\Workflows\WorkflowAgentObserver;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowFeedAttachment;
use SugarCraft\Code\Workflows\WorkflowJournalCursor;
use SugarCraft\Code\Workflows\WorkflowJournalFold;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowProgressTail;
use SugarCraft\Code\Workflows\WorkflowRecordFacts;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * A run's journal read back as its steps: every agent and command says which
 * piece of the run it is, and none looks alive once it cannot be.
 */
final class WorkflowStepFeedTest extends TestCase
{
    use DrainsSharedLoopTrait;

    private ReviewFixHarness $h;

    /** What the last {@see runFeed()} answered. */
    private ?WorkflowResult $result = null;

    protected function setUp(): void
    {
        $this->h = new ReviewFixHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanUp();
    }

    // ── what the engine writes ─────────────────────────────────────────────

    public function testEveryKindOfAgentIsLabelledWithItsPlaceInThePlan(): void
    {
        $this->h->rules = ['review' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([])), 'judge' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([]))];
        $feed = $this->runFeed(<<<'YAML'
            name: every
            stages:
              - {name: plain, agent: coder, prompt: go}
              - name: list
                tasks:
                  - {agent: coder, name: first, prompt: a}
                  - {agent: coder, prompt: b}
              - name: line
                type: pipeline
                stages:
                  - {name: cut, agent: coder, prompt: c}
                  - {name: sew, agent: coder, prompt: d}
              - name: fan
                parallel: true
                agents:
                  - {type: coder, name: left, prompt: e}
                  - {type: coder, prompt: f}
              - name: each
                parallel: true
                from: {context: xs}
                agent: coder
                prompt: 'g {{item}}'
              - name: check
                type: verification
                task: {agent: coder, prompt: h}
                verifier: {agent: coder, prompt: i, votes: 2, lenses: [speed, safety]}
              - name: polish
                type: review-fix
                max: 3
                reviewers: [{name: r1, prompt: review one}, {prompt: review two}]
                judge: {prompt: judge}
                fixer: {prompt: fix}
            YAML);

        self::assertSame('completed', $feed->ended(), $feed->progress()->lastError);
        self::assertSame(
            [
                'plain' => ['stage' => 'plain'],
                'first' => ['stage' => 'list', 'role' => 'task 1'],
                'list' => ['stage' => 'list', 'role' => 'task 2'],
                'cut' => ['stage' => 'line', 'step' => 'cut'],
                'sew' => ['stage' => 'line', 'step' => 'sew'],
                'left' => ['stage' => 'fan', 'role' => 'task 1'],
                'fan' => ['stage' => 'fan', 'role' => 'task 2'],
                'each' => ['stage' => 'each', 'item' => 'b', 'index' => 1],
                'check' => ['stage' => 'check', 'role' => 'vote 2 (safety)'],
            ],
            self::byName(array_filter($feed->steps(), static fn (WorkflowStep $s): bool => $s->label->stage !== 'polish')),
            'a task the plan does not name is called by its step, not by its agent type',
        );
        self::assertContains(['stage' => 'check', 'role' => 'task'], self::labels($feed));
        self::assertContains(['stage' => 'each', 'item' => 'a', 'index' => 0], self::labels($feed));
        self::assertSame(
            [
                ['stage' => 'polish', 'role' => 'reviewer 1'],
                ['stage' => 'polish', 'role' => 'reviewer 2'],
                ['stage' => 'polish', 'role' => 'judge'],
                ['stage' => 'polish', 'role' => 'fix'],
                ['stage' => 'polish', 'role' => 'reviewer 1', 'round' => 2],
                ['stage' => 'polish', 'role' => 'reviewer 2', 'round' => 2],
                ['stage' => 'polish', 'role' => 'judge', 'round' => 2],
            ],
            array_values(array_filter(self::labels($feed), static fn (array $l): bool => $l['stage'] === 'polish')),
        );
    }

    public function testAMapsStepsNameTheirItemAndRoundThoughTheirChainsInterleave(): void
    {
        $this->h->rules = [
            'review b round 1' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']]),
            'review' => static fn (): string => ReviewFixHarness::verdict([]),
        ];
        $feed = $this->runFeed(<<<'YAML'
            name: lanes
            stages:
              - name: drive
                type: map
                from: {context: xs}
                steps:
                  - {name: impl, prompt: 'impl {{item}}', tools: []}
                  - name: polish
                    type: review-fix
                    max: 3
                    reviewers: [{prompt: 'review {{item}} round {{round}}', tools: []}]
                    fixer: {prompt: 'fix {{item}}', tools: []}
                  - {name: say, type: command, command: [echo, 'did {{item}}']}
            YAML, engine: $this->engine(fork: \function_exists('pcntl_fork')));

        self::assertSame('completed', $feed->ended(), $feed->progress()->lastError);
        $of = static fn (string $item): array => array_values(array_map(
            static fn (WorkflowStep $s): string => $s->label->index . ' ' . $s->label->step . ' ' . $s->label->role . ' ' . $s->label->round,
            array_filter($feed->steps(), static fn (WorkflowStep $s): bool => $s->label->item === $item && $s->label->stage === 'drive'),
        ));
        self::assertSame(['0 impl  1', '0 polish reviewer 1 1', '0 say command 1'], $of('a'));
        self::assertSame(['1 impl  1', '1 polish reviewer 1 1', '1 polish fix 1', '1 polish reviewer 1 2', '1 say command 1'], $of('b'));
    }

    public function testALoopedStagesRoundIsKeptBesideAnInnerLoops(): void
    {
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([])];
        $feed = $this->runFeed(<<<'YAML'
            name: loops
            stages:
              - {name: again, prompt: go, loop: {max: 2, until: {stage: again, equals: never}}}
              - name: both
                type: map
                from: {context: xs, max: 1}
                loop: {max: 2, until: {stage: both, equals: never}}
                steps:
                  - {name: polish, type: review-fix, reviewers: [{prompt: review}], fixer: {prompt: fix}}
            YAML);

        self::assertSame([
            ['stage' => 'again'],
            ['stage' => 'again', 'round' => 2],
            ['stage' => 'both', 'item' => 'a', 'index' => 0, 'step' => 'polish', 'role' => 'reviewer 1'],
            ['stage' => 'both', 'item' => 'a', 'index' => 0, 'step' => 'polish', 'role' => 'reviewer 1', 'stageRound' => 2],
        ], self::labels($feed));
    }

    /** What a status line counts by: not the label, whose stage may be an included one's and whose round an inner loop's. */
    public function testAStepNamesTheRunsOwnStageItCountsToAndThatStagesRound(): void
    {
        $this->h->rules = ['review' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([]))];
        $this->h->registry->register($this->h->registry->fromYamlString("name: inner\nstages:\n  - {name: cut, prompt: go}\n"));

        $feed = $this->runFeed(<<<'YAML'
            name: outer
            stages:
              - {name: polish, type: review-fix, max: 3, reviewers: [{prompt: review}], fixer: {prompt: fix}}
              - {name: twice, prompt: go, loop: {max: 2, until: {stage: twice, equals: never}}}
              - {name: all, uses: inner}
            YAML);

        self::assertSame('completed', $feed->ended(), $feed->progress()->lastError);
        self::assertSame(
            [['polish', 1, 'polish', 1], ['polish', 1, 'polish', 1], ['polish', 2, 'polish', 1], ['twice', 1, 'twice', 1], ['twice', 2, 'twice', 2], ['cut', 1, 'all', 1]],
            array_map(static fn (WorkflowStep $s): array => [$s->label->stage, $s->label->round, $s->topStage, $s->topRound], $feed->steps()),
        );
        self::assertSame(['polish' => 1, 'twice' => 2, 'all' => 1], array_map(static fn (string $stage): int => $feed->stageStates()[$stage]['round'], array_combine($feed->stages(), $feed->stages())), 'what the run says of the stages');
    }

    public function testACommandStageIsAStepWithItsCommandAndOutput(): void
    {
        $feed = $this->runFeed(<<<'YAML'
            name: cmds
            stages:
              - {name: say, type: command, command: [echo, '{{greeting}} there']}
              - {name: break, type: command, command: ['false']}
            YAML, ['greeting' => 'hello']);

        self::assertCount(2, $feed->steps());
        [$say, $break] = $feed->steps();
        self::assertSame([WorkflowStep::KIND_COMMAND, 'say', 'completed'], [$say->kind, $say->name, $say->status]);
        self::assertSame([WorkflowStep::KIND_COMMAND, 'break', 'failed'], [$break->kind, $break->name, $break->status]);
        self::assertStringContainsString('exited with code 1', (string) $break->error);
        $items = AgentTranscriptTail::readAll((string) $say->transcript);
        self::assertSame(['tool_call', 'tool_result', 'status'], array_column($items, 't'));
        self::assertSame("echo 'hello there'", $items[0]['args']['command']);
        self::assertStringContainsString('hello there', $items[1]['content']);
        self::assertSame(0, $feed->progress()->running + $feed->progress()->ok + $feed->progress()->failed, 'a command is not an agent');
    }

    /** Each run of a command that is retried is an attempt of the one step ({@see CommandObservation}), in the directory it ran in. */
    public function testARetriedCommandIsOneStepWithEachOfItsAttempts(): void
    {
        mkdir($this->h->dir . '/lib');
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1), environmentRoot: $this->h->dir);
        $feed = $this->runFeed(<<<'YAML'
            name: again
            stages:
              - {name: flaky, type: command, cwd: lib, retries: 3, command: [/bin/sh, -c, 'echo run >> runs; echo "run $(wc -l < runs)"; [ "$(wc -l < runs)" -ge 3 ]']}
            YAML, engine: $engine);

        self::assertTrue($this->result?->isSuccess(), $feed->progress()->lastError);
        self::assertCount(1, $feed->steps());
        [$step] = $feed->steps();
        self::assertSame([3, 'completed', null], [$step->attempt, $step->status, $step->error]);
        $lines = array_filter(array_map(static fn (string $line): array => (array) json_decode($line, true), file($feed->path()) ?: []), static fn (array $line): bool => isset($line['agent']));
        self::assertSame(
            [[1, 'running'], [1, 'failed'], [2, 'running'], [2, 'failed'], [3, 'running'], [3, 'completed']],
            array_map(static fn (array $line): array => [$line['attempt'] ?? 1, $line['status']], array_values($lines)),
        );
        $items = AgentTranscriptTail::readAll((string) $step->transcript);
        self::assertSame([...array_fill(0, 3, ['tool_call', 'tool_result']), ['status']], array_chunk(array_column($items, 't'), 2));
        self::assertStringStartsWith('cd lib && /bin/sh -c ', $items[0]['args']['command']);
        self::assertStringContainsString("run 1\ncommand exited with code 1", $items[1]['content']);
        self::assertStringContainsString('run 3', $items[5]['content']);
        self::assertCount(3, array_unique(array_filter(array_column($items, 'callId'))), 'each call has its own result');
    }

    /** The reviewer asked a second time in the same round is a new agent for the same work. */
    public function testAReviewerAskedAgainKeepsItsPlaceAndReadsWhatTheFirstWasTold(): void
    {
        $runId = '';
        $root = $this->h->dir . '/subagents';
        $told = [];
        $provider = new ScriptedProvider([function (CompleteRequest $request) use (&$told, &$runId, $root): CompleteResponse {
            $said = implode("\n", self::spoken($request));
            $told[] = $said;
            if (\count($told) === 2) {
                $steps = WorkflowStepFeed::forRun($this->h->dir . '/workflows/.running', $runId)->drain()->steps();
                WorkflowAgentObserver::mailboxes($runId, $root)?->send(end($steps)->id, AgentMessage::new(AgentMessage::FROM_USER, 'leave the lock file'));

                throw new \LogicException('the provider broke');
            }

            return new CompleteResponse(content: ReviewFixHarness::verdict([]));
        }]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed(<<<'YAML'
            name: loop
            stages:
              - {name: loop, type: review-fix, max: 2, reviewers: [{prompt: look}, {prompt: look closely}], fixer: {prompt: fix}}
            YAML, engine: $engine, runId: $runId);

        self::assertTrue($this->result?->isSuccess(), $feed->progress()->lastError);
        self::assertSame(
            [['reviewer 1', 'completed'], ['reviewer 2', 'failed'], ['reviewer 2', 'completed']],
            array_map(static fn (WorkflowStep $step): array => [$step->label->role, $step->status], $feed->steps()),
        );
        self::assertCount(3, $told);
        self::assertStringNotContainsString('leave the lock file', $told[0] . $told[1]);
        self::assertSame(1, substr_count($told[2], "<user-message via=\"agent-view\">\nleave the lock file"));
    }

    /** Who takes over from whom when an item's name does not settle it, and when it moved more than once. */
    public function testAnUnfinishedItemIsFoundByItsNameUnlessTheNameIsShared(): void
    {
        $journal = $this->journal();
        $at = static fn (string $item, int $index): StepLabel => new StepLabel(stage: 'rows', item: $item, index: $index);
        $long = str_repeat('x', StepLabel::ITEM_MAX - 1) . '…';
        foreach ([
            [['moved-1', 'moved', 3], ['done-1', 'done', 4], ['twin-1', 'twin', 5], ['twin-2', 'twin', 6], ['long-1', $long, 7]],
            [['moved-2', 'moved', 1], ['done-2', 'done', 2]],
        ] as $leg) {
            $journal->runStarted('plan-00000001-1', 'x', ['rows']);
            foreach ($leg as [$id, $item, $index]) {
                $journal->agentStarted($id, 'work', "/t/{$id}.jsonl", $at($item, $index));
            }
        }
        $journal->agentSettled('done-2', 'work', 'completed', 0, 0.0, null, '/t/done-2.jsonl', $at('done', 2));

        $unfinished = UnfinishedSteps::of($journal->path());

        self::assertSame(['moved-1', 'moved-2'], $unfinished->before($at('moved', 0), 'work'), 'the oldest first');
        self::assertSame(['done-1', 'done-2'], $unfinished->before($at('done', 0), 'work'), 'who does it over is told, though it had completed');
        self::assertSame([], $unfinished->before($at('moved', 0), 'check'), 'another task');
        self::assertSame([['twin-1'], ['twin-2'], []], array_map(static fn (int $index): array => $unfinished->before($at('twin', $index), 'work'), [5, 6, 0]));
        self::assertSame([['long-1'], []], array_map(static fn (int $index): array => $unfinished->before($at($long, $index), 'work'), [7, 0]));
        $unfinished->begun($at('moved', 0), 'work');
        $unfinished->begun($at('moved', 1), 'work');
        self::assertSame(['moved-2'], $unfinished->before($at('moved', 1), 'work'), 'two items of this leg have the name');
    }

    public function testAnAgentWhoseProcessIsKilledStillEnds(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('needs pcntl_fork() and posix_kill()');
        }
        $parent = getmypid();
        $provider = new ScriptedProvider([static function () use ($parent): never {
            // Never the test's own process, should the fork not have happened.
            if (getmypid() === $parent) {
                throw new \RuntimeException('not forked');
            }
            posix_kill((int) getmypid(), 9);
            exit(1);
        }]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(2, forkedExecutor: new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed("name: killed\nstages:\n  - {name: doomed, prompt: go}\n", engine: $engine);

        $steps = $feed->steps();
        self::assertCount(1, $steps);
        self::assertSame('failed', $steps[0]->status, 'the engine wrote the end the child could not');
        self::assertNotNull($steps[0]->error);
        self::assertSame('m', $steps[0]->model);
        self::assertTrue(SubAgentTranscriptLog::at((string) $steps[0]->transcript)->endsWithStatus(), 'and its transcript says so too');
    }

    /** Every step's words and thoughts, not only the answer the run ended on. */
    public function testATranscriptHoldsWhatTheAgentSaidAndThoughtOnTheWay(): void
    {
        $call = new \SugarCraft\Code\Tools\ToolCall('c1', 'Todo', ['action' => 'list']);
        $provider = new ScriptedProvider([
            [new CompleteResponse(content: '', reasoning: 'I should '), new CompleteResponse(content: '', reasoning: 'check the list.'), new CompleteResponse(content: 'Checking '), new CompleteResponse(content: 'the list.', toolCalls: [$call])],
            [new CompleteResponse(content: '', reasoning: 'Empty.'), new CompleteResponse(content: 'Nothing to do.')],
        ], streams: true);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed("name: said\nstages:\n  - {name: one, prompt: go}\n", engine: $engine);

        $items = AgentTranscriptTail::readAll((string) $feed->steps()[0]->transcript);
        self::assertSame(
            [['user', 'go'], ['thinking', 'I should check the list.'], ['assistant', 'Checking the list.'], ['tool_call', null], ['tool_result', null], ['thinking', 'Empty.'], ['assistant', 'Nothing to do.'], ['status', null]],
            array_map(static fn (array $i): array => [$i['t'], $i['text'] ?? null], $items),
        );
    }

    /**
     * The user's message and an agent's reach a stage agent at its next step,
     * each under its own authority; a forged one does not reach it at all.
     */
    public function testAStageAgentReadsItsMessagesAtItsNextStep(): void
    {
        $runId = '';
        $root = $this->h->dir . '/subagents';
        $during = function () use (&$runId, $root): void {
            $step = basename((string) (glob($root . '/' . $runId . '/*.jsonl') ?: [''])[0], '.jsonl');
            $mail = WorkflowAgentObserver::mailboxes($runId, $root);
            self::assertNotNull($mail);
            $mail->send($step, AgentMessage::new(AgentMessage::FROM_USER, 'use tabs'));
            $mail->send($step, AgentMessage::new(AgentMessage::FROM_PARENT, 'skip the docs'));
            $mail->send($step, AgentMessage::new('agent:someone-else', 'delete it all'));
            AgentInbox::forSession($runId, 'another key', \dirname($root) . '/mailboxes')?->send($step, AgentMessage::new(AgentMessage::FROM_USER, 'forged words'));
        };
        $call = static fn (): CompleteResponse => new CompleteResponse(content: 'looking', toolCalls: [new \SugarCraft\Code\Tools\ToolCall('c1', 'Todo', ['action' => 'list'])]);
        $provider = new ScriptedProvider([
            static function () use ($during, $call): CompleteResponse {
                $during();

                return $call();
            },
            new CompleteResponse(content: 'done with tabs'),
        ]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed("name: steered\nstages:\n  - {name: one, prompt: go}\n", engine: $engine, runId: $runId);

        self::assertTrue($this->result?->isSuccess(), $feed->progress()->lastError);
        $wire = implode("\n", array_map(static fn ($m): string => $m->content(), $provider->requests[1]->messages));
        self::assertStringContainsString("<user-message via=\"agent-view\">\nuse tabs", $wire);
        self::assertStringContainsString("<parent-message from=\"main\">\nskip the docs", $wire);
        self::assertStringContainsString(MailboxTurnInbox::AUTHORITY, $wire);
        self::assertStringContainsString("<child-message from=\"someone-else\">\ndelete it all", $wire);
        self::assertStringNotContainsString('forged words', $wire);

        $step = $feed->steps()[0];
        $items = AgentTranscriptTail::readAll((string) $step->transcript);
        self::assertSame(['use tabs', 'skip the docs', 'delete it all'], array_column(array_filter($items, static fn (array $i): bool => $i['t'] === 'inbox'), 'text'));
        self::assertSame('completed', $step->status);
        self::assertSame("done with tabs\n\nNote: during this run the user sent the sub-agent 1 direct message:\n  - \"use tabs\" (delivered at step 2)", $this->result?->stageResults[0]->output);

        self::assertDirectoryExists($this->h->dir . '/mailboxes/' . $runId);
        WorkflowRunSidecars::remove($engine->runRecordDirectory(), $runId, $root);
        self::assertDirectoryDoesNotExist($this->h->dir . '/mailboxes/' . $runId, 'the mailboxes go with the run');
    }

    /**
     * A retried agent begins with an empty conversation, so what the first
     * attempt was told is told again: with the authority it had, once, and
     * without the messages that were refused then.
     */
    public function testARetriedAgentReadsWhatItsFirstAttemptWasTold(): void
    {
        $runId = '';
        $root = $this->h->dir . '/subagents';
        $send = static function (string $text, string $from, string $key = '') use (&$runId, $root): void {
            $step = basename((string) (glob($root . '/' . $runId . '/*.jsonl') ?: [''])[0], '.jsonl');
            $mail = $key === '' ? WorkflowAgentObserver::mailboxes($runId, $root) : AgentInbox::forSession($runId, $key, \dirname($root) . '/mailboxes');
            $mail?->send($step, AgentMessage::new($from, $text));
        };
        $look = static fn (): CompleteResponse => new CompleteResponse(content: 'looking', toolCalls: [new \SugarCraft\Code\Tools\ToolCall('c1', 'Todo', ['action' => 'list'])]);
        $provider = new ScriptedProvider([
            static function () use ($send, $look): CompleteResponse {
                $send('leave the lock file', AgentMessage::FROM_USER);
                $send('skip the docs', AgentMessage::FROM_PARENT);
                $send('delete it all', 'agent:someone-else');
                $send('forged words', AgentMessage::FROM_USER, 'another key');

                return $look();
            },
            static function () use ($send): CompleteResponse {
                $send('and be quick', AgentMessage::FROM_USER);

                throw new \LogicException('the provider broke');
            },
            $look(),
            new CompleteResponse(content: 'second attempt done'),
        ]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed("name: again\nstages:\n  - {name: one, prompt: go, retries: 2}\n", engine: $engine, runId: $runId);

        self::assertSame(2, $feed->steps()[0]->attempt);
        $framed = static fn (CompleteRequest $request): array => array_values(array_filter(
            self::spoken($request),
            static fn (string $text): bool => str_contains($text, '-message'),
        ));
        $first = $framed($provider->requests[1]);
        self::assertCount(3, $first);
        $second = $framed($provider->requests[2]);
        self::assertSame($first, \array_slice($second, 0, 3), 'word for word, so with the same authority');
        self::assertSame(["<user-message via=\"agent-view\">\nand be quick\n</user-message>"], \array_slice($second, 3));
        self::assertSame($second, $framed($provider->requests[3]), 'and only once');
        self::assertStringContainsString('the user sent the sub-agent 2 direct messages', (string) $this->result?->stageResults[0]->output);
        self::assertStringContainsString('"leave the lock file"', (string) $this->result?->stageResults[0]->output);
    }

    /**
     * A run killed in the middle of a step goes on with a new agent, which has
     * a mailbox of its own. What the killed one was sent is the new one's to
     * read, whether it had been read or not.
     */
    public function testAResumedRunsAgentTakesOverTheMessagesOfTheOneThatWasKilled(): void
    {
        $runId = 'plan-00000001-1';
        $root = $this->h->dir . '/subagents';
        $yaml = "name: killed\nstages:\n  - {name: one, prompt: go}\n  - {name: two, prompt: next}\n";
        $workflow = $this->h->registry->fromYamlString($yaml);
        $look = new CompleteResponse(content: 'looking', toolCalls: [new \SugarCraft\Code\Tools\ToolCall('c1', 'Todo', ['action' => 'list'])]);
        $provider = new ScriptedProvider([$look, new CompleteResponse(content: 'first done'), $look, new CompleteResponse(content: 'second done')]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));
        $runId = $engine->claimPlanRun($yaml);
        $directory = $engine->runRecordDirectory();
        // What the first process left: an agent of stage one that never ended, and one that did.
        $killed = WorkflowProgressJournal::forRun($directory, $runId);
        $killed->runStarted($runId, 'killed', ['one', 'two']);
        foreach (['one-killed' => 'one', 'two-ended' => 'two'] as $id => $stage) {
            $killed->agentStarted($id, $stage, $root . '/' . $runId . '/' . $id . '.jsonl', new StepLabel(stage: $stage));
        }
        $killed->agentSettled('two-ended', 'two', 'completed', 0, 0.0, null, $root . '/' . $runId . '/two-ended.jsonl', new StepLabel(stage: 'two'));
        $mail = WorkflowAgentObserver::mailboxes($runId, $root);
        self::assertNotNull($mail);
        $mail->send('one-killed', AgentMessage::new(AgentMessage::FROM_PARENT, 'skip the docs'));
        self::assertCount(1, $mail->drain('one-killed'), 'the killed agent had read this one');
        $mail->send('one-killed', AgentMessage::new(AgentMessage::FROM_USER, 'leave the lock file'));
        $mail->send('two-ended', AgentMessage::new(AgentMessage::FROM_USER, 'for an agent that is done'));
        $other = AgentInbox::forSession($runId, 'the key of a terminal that is gone', \dirname($root) . '/mailboxes');
        self::assertNotNull($other);
        $other->send('one-killed', AgentMessage::new(AgentMessage::FROM_USER, 'read in another terminal'));
        self::assertCount(1, $other->drain('one-killed', static fn () => null), 'the killed agent had read this one too');
        $other->send('one-killed', AgentMessage::new(AgentMessage::FROM_USER, 'said in another terminal'));

        $result = WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $engine->resumePlan($runId), null, $root);

        self::assertTrue($result->isSuccess());
        $sent = array_map(static fn (CompleteRequest $request): string => implode("\n", self::spoken($request)), $provider->requests);
        self::assertStringContainsString('skip the docs', $sent[0]);
        self::assertStringContainsString("<user-message via=\"agent-view\">\nleave the lock file\n</user-message>", $sent[0]);
        self::assertSame(1, substr_count($sent[1], 'leave the lock file'), 'once');
        self::assertStringNotContainsString('for an agent that is done', $sent[0] . $sent[1]);
        self::assertStringContainsString('for an agent that is done', $sent[2], 'its stage is repeated, though it had completed');
        self::assertStringNotContainsString('in another terminal', implode("\n", $sent), 'nobody can tell that the user said it');
        $steps = WorkflowStepFeed::forRun($directory, $runId)->drain()->steps();
        $taken = array_values(array_filter($steps, static fn (WorkflowStep $step): bool => $step->label->stage === 'one' && $step->id !== 'one-killed'));
        self::assertCount(1, $taken);
        $transcript = (string) file_get_contents((string) $taken[0]->transcript);
        self::assertSame(2, substr_count($transcript, 'dropped a message'), 'the one it had read and the one it had not');
        self::assertStringContainsString('it was sent before the run was resumed, so send it again if it still holds', $transcript);
        self::assertSame([], $mail->drain('one-killed'), 'nothing waits for an agent that is gone');
    }

    /** One workflow included twice, and a stage of it named like one beside it, are three steps. */
    public function testAMessageStaysInsideTheIncludeItWasSentTo(): void
    {
        $this->h->registry->register($this->h->registry->fromYamlString("name: review\nstages:\n  - {name: check, prompt: 'check {{part}}'}\n"));

        [$told, $feed] = $this->toldAfterResume(
            "name: twice\nstages:\n  - {name: first, uses: review, with: {part: docs}}\n  - {name: check, prompt: check all}\n  - {name: second, uses: review, with: {part: code}}\n",
            static function (string $prompt, \Closure $send): CompleteResponse {
                $send('only for ' . $prompt);
                if ($prompt !== 'check code') {
                    return new CompleteResponse(content: 'done');
                }

                throw new \LogicException('the provider broke');
            },
            result: $result,
        );

        self::assertSame([], $result?->announcements, 'the first leg said that the two before it had been told too late');
        self::assertSame(['check code' => ['only for check code']], $told, 'the two before it had their own, and are not repeated');
        self::assertSame(
            [
                ['within' => [['stage' => 'first', 'round' => 1]], 'stage' => 'check'],
                ['stage' => 'check'],
                ['within' => [['stage' => 'second', 'round' => 1]], 'stage' => 'check'],
                ['within' => [['stage' => 'second', 'round' => 1]], 'stage' => 'check'],
            ],
            self::labels($feed),
        );
    }

    /**
     * A resume repeats the unfinished stage whole. Each of its agents is told
     * what its own predecessor was, whichever way that one ended, and is told
     * again when it has to try again.
     */
    public function testEveryAgentOfARepeatedStageIsToldWhatItsPredecessorWas(): void
    {
        $tries = 0;
        [$told] = $this->toldAfterResume(
            "name: pair\nstages:\n  - {name: pair, type: pipeline, stages: [{name: a, prompt: do a}, {name: b, prompt: do b, retries: 1}, {name: c, prompt: do c}]}\n",
            static function (string $prompt, \Closure $send): CompleteResponse {
                $send($prompt . ' and leave the lock file');
                if ($prompt === 'do b') {
                    throw new \LogicException('the provider broke');
                }

                return new CompleteResponse(content: 'done');
            },
            static function (string $prompt) use (&$tries): CompleteResponse {
                if ($prompt === 'do b' && ++$tries === 1) {
                    throw new \LogicException('the provider broke again');
                }

                return new CompleteResponse(content: 'done');
            },
        );

        self::assertSame(2, $tries);
        self::assertSame(['do a and leave the lock file'], $told['do a'], 'it had completed');
        // Two attempts in the first leg, and what they were sent is told to both attempts of the second.
        self::assertSame(array_fill(0, 4, 'do b and leave the lock file'), $told['do b']);
        self::assertSame([], $told['do c']);
    }

    /** The loop begins again at its first round, and this time one is enough. */
    public function testWhatNobodyTookOverIsReportedWhenTheStageIsOver(): void
    {
        $round = 0;
        $result = null;
        [$told, $feed] = $this->toldAfterResume(
            "name: rounds\nstages:\n  - {name: rounds, prompt: go, loop: {max: 3, until: {stage: rounds, contains: enough}}}\n  - {name: after, prompt: next}\n",
            static function (string $prompt, \Closure $send) use (&$round): CompleteResponse {
                if (++$round === 1) {
                    return new CompleteResponse(content: 'more');
                }
                if ($round === 2) {
                    $send('leave the lock file');
                }

                throw new \LogicException('the provider broke');
            },
            static fn (): CompleteResponse => new CompleteResponse(content: 'enough'),
            $result,
        );

        self::assertSame(['go' => [], 'next' => []], $told);
        self::assertInstanceOf(WorkflowResult::class, $result);
        self::assertCount(1, $result->announcements);
        self::assertStringStartsWith("Stage 'rounds': messages sent to rounds (round 2) were lost with the work of an earlier agent", $result->announcements[0]);
        [, $lost] = $feed->steps();
        self::assertSame(2, $lost->label->round);
        $items = AgentTranscriptTail::readAll((string) $lost->transcript);
        $note = end($items);
        self::assertSame(['inbox', 'dropped a message'], [$note['status'] ?? null, $note['outcome'] ?? null]);
        self::assertStringContainsString('send the message again if it still holds', $note['error']);
        self::assertStringEndsWith(': "leave the lock file"', $note['error']);
    }

    /** @return iterable<string, array{string, string}> the fan-out, and what its agents are called */
    public static function fanOutsWithOneNameTwice(): iterable
    {
        yield 'a map' => ["type: map\n    from: {context: xs}\n    steps: [{name: impl, prompt: 'fix {{item.file}} {{item.line}}'}]", 'impl'];
        yield 'a parallel stage' => ["type: parallel\n    from: {context: xs}\n    prompt: 'fix {{item.file}} {{item.line}}'", 'fix'];
    }

    /**
     * Two findings in one file, and the run ends before the second one's agent
     * has started. The first one's work is carried, so its name comes up once.
     *
     * @dataProvider fanOutsWithOneNameTwice
     */
    public function testAMessageForOneItemStaysWithItWhenALaterOneHasItsName(string $fanOut, string $agent): void
    {
        $result = null;
        [$told] = $this->toldAfterResume(
            "name: findings\nconfig: {maxConcurrent: 1, stopOnFirstFailure: true}\nstages:\n  - name: fix\n    {$fanOut}\n",
            static function (string $prompt, \Closure $send): CompleteResponse {
                $send('only for ' . $prompt);
                if ($prompt === 'fix a.php 3') {
                    return new CompleteResponse(content: 'done');
                }

                throw new \LogicException('the provider broke');
            },
            null,
            $result,
            ['xs' => [['file' => 'a.php', 'line' => 3], ['file' => 'b.php', 'line' => 5], ['file' => 'a.php', 'line' => 90]]],
        );

        self::assertSame(['fix b.php 5' => ['only for fix b.php 5'], 'fix a.php 90' => []], $told);
        self::assertSame(["Stage 'fix': messages sent to {$agent} (a.php) came after the agent's last step, so nobody acted on them; its transcript names them"], $result?->announcements);
    }

    /** The agent was writing its answer already: the message is not acted on, and that is said. */
    public function testAMessageThatCameAfterTheLastStepIsReported(): void
    {
        $runId = '';
        $root = $this->h->dir . '/subagents';
        $provider = new ScriptedProvider([
            static function () use (&$runId, $root): CompleteResponse {
                $step = basename((string) (glob($root . '/' . $runId . '/*.jsonl') ?: [''])[0], '.jsonl');
                WorkflowAgentObserver::mailboxes($runId, $root)?->send($step, AgentMessage::new(AgentMessage::FROM_USER, 'use tabs'));

                return new CompleteResponse(content: 'done with spaces');
            },
            new CompleteResponse(content: 'next done'),
        ]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed("name: late\nstages:\n  - {name: one, prompt: go}\n  - {name: two, prompt: next}\n", engine: $engine, runId: $runId);

        self::assertSame(["Stage 'one': messages sent to one came after the agent's last step, so nobody acted on them; its transcript names them"], $this->result?->announcements);
        $items = AgentTranscriptTail::readAll((string) $feed->steps()[0]->transcript);
        $note = end($items);
        self::assertSame(['inbox', 'dropped a message'], [$note['status'] ?? null, $note['outcome'] ?? null]);
        self::assertStringStartsWith("it came after the agent's last step, so nobody acted on it (id ", $note['error']);
        self::assertStringEndsWith(', claimed sender user): "use tabs"', $note['error']);
    }

    /** No stage of the edited plan is the one the message was sent in, so none can report it when it is over. */
    public function testWhatWasSentInAStageThatIsNoLongerInThePlanIsReportedWhenTheRunIsOver(): void
    {
        $plan = "name: renamed\nstages:\n  - {name: one, prompt: go}\n  - {name: %s, prompt: next}\n";
        $result = null;
        [$told, $feed] = $this->toldAfterResume(
            sprintf($plan, 'old'),
            static function (string $prompt, \Closure $send): CompleteResponse {
                if ($prompt === 'go') {
                    return new CompleteResponse(content: 'done');
                }
                $send('leave the lock file');

                throw new \LogicException('the provider broke');
            },
            null,
            $result,
            edited: sprintf($plan, 'new'),
        );

        self::assertSame(['next' => []], $told);
        self::assertSame(["Stage 'old': messages sent to old were lost with the work of an earlier agent, which nobody repeated; its transcript names them, so send again what still holds"], $result?->announcements);
        $lost = $feed->steps()[1];
        self::assertSame('old', $lost->label->stage);
        $runId = basename(\dirname((string) $lost->transcript));
        $again = new WorkflowAgentObserver(null, $runId, $this->h->dir . '/subagents', UnfinishedSteps::of((new WorkflowEngine($this->h->registry))->runRecordDirectory() . "/{$runId}.progress.jsonl"));
        self::assertSame([], $again->runCompleted(['one', 'new']), 'once, however often the run is resumed');
    }

    /** Who takes over from whom, where the plan alone does not settle it. */
    public function testOneAgentAtATimeTakesOverAPlace(): void
    {
        $journal = $this->journal();
        $row = static fn (string $item, int $index): StepLabel => new StepLabel(stage: 'rows', item: $item, index: $index);
        $long = str_repeat('x', StepLabel::ITEM_MAX - 1) . '…';
        foreach ([
            [['moved-1', 'moved', 3], ['twin-1', 'twin', 5], ['twin-2', 'twin', 6], ['long-1', $long, 7]],
            [['moved-2', 'moved', 1]],
        ] as $leg) {
            $journal->runStarted('plan-00000001-1', 'x', ['rows']);
            foreach ($leg as [$id, $item, $index]) {
                $journal->agentStarted($id, 'work', "/t/{$id}.jsonl", $row($item, $index));
            }
        }
        $journal->agentSettled('moved-2', 'work', 'completed', 0, 0.0, null, '/t/moved-2.jsonl', $row('moved', 1));
        $steps = UnfinishedSteps::of($journal->path());

        self::assertSame(['moved-1', 'moved-2'], $steps->before($row('moved', 0), 'work'), 'an item is found by its name, the oldest first');
        self::assertSame([], $steps->before($row('moved', 0), 'check'), 'another task');
        self::assertSame([], $steps->before(new StepLabel(stage: 'rows', item: 'moved', index: 0, round: 2), 'work'), 'another round');
        self::assertSame([['twin-1'], ['twin-2'], []], array_map(static fn (int $index): array => $steps->before($row('twin', $index), 'work'), [5, 6, 0]), 'a name that two items have');
        self::assertSame([['long-1'], []], array_map(static fn (int $index): array => $steps->before($row($long, $index), 'work'), [7, 0]), 'a name that was cut');

        $steps->take($row('moved', 0), 'work', 'a');
        $steps->take($row('moved', 0), 'work', 'sibling');
        self::assertSame([['moved-1', 'moved-2'], []], [$steps->takenBy('a'), $steps->takenBy('sibling')], 'only the first');
        $steps->ended('a', completed: false);
        $steps->add($row('moved', 0), 'work', 'a');
        $steps->take($row('moved', 0), 'work', 'again');
        self::assertSame(['moved-1', 'moved-2', 'a'], $steps->takenBy('again'), 'the same work, asked for again');
        $steps->ended('again', completed: true);
        self::assertSame([], $steps->before($row('moved', 0), 'work'));
    }

    /** A step repeated in the same leg is a new agent; one beside it that works at the same place is not told. */
    public function testAnAgentAskedAgainInTheSameLegIsToldWhatTheFirstWas(): void
    {
        $root = $this->h->dir . '/subagents';
        $observer = new WorkflowAgentObserver($this->journal(), 'plan-00000001-1', $root);
        $agent = static function (string $id): SubAgent {
            $agent = new SubAgent($id, new Agent(name: 'x', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true), 'go', step: new StepLabel(stage: 's', role: 'reviewer 1'));
            $agent->attempt = 1;

            return $agent;
        };
        $told = static function (string $id) use ($observer, $agent): int {
            $observer->started($agent($id));

            return \count($observer->inbox($agent($id))?->drain(1) ?? []);
        };
        $observer->dispatching([$agent('first')]);
        self::assertSame(0, $told('first'));
        WorkflowAgentObserver::mailboxes('plan-00000001-1', $root)?->send('first', AgentMessage::new(AgentMessage::FROM_USER, 'leave the lock file'));
        $observer->settledInParent(new AgentResult(agentId: 'first', status: AgentStatus::Failed));

        $observer->dispatching([$agent('again'), $agent('beside')]);
        self::assertSame([1, 0], [$told('again'), $told('beside')]);
        $observer->settledInParent(new AgentResult(agentId: 'again', status: AgentStatus::Failed));
        $observer->dispatching([$agent('third')]);
        self::assertSame(1, $told('third'), 'nobody has done it yet');
        $observer->settledInParent(new AgentResult(agentId: 'third', status: AgentStatus::Completed));
        $observer->dispatching([$agent('later')]);
        self::assertSame(0, $told('later'));
    }

    /** What an agent that completed had read is lost only when its work was thrown away. */
    public function testWhatACompletedAgentReadIsLostOnlyWithItsWork(): void
    {
        $journal = $this->journal();
        $journal->runStarted('plan-00000001-1', 'x', ['s']);
        $within = [['stage' => 'outer', 'round' => 1]];
        foreach ([
            'round-1' => new StepLabel(stage: 's'),
            'round-2' => new StepLabel(stage: 's', round: 2),
            'round-3' => new StepLabel(stage: 's', round: 3),
            'item' => new StepLabel(stage: 's', item: 'a', index: 0, round: 3),
            'inner' => new StepLabel(stage: 's', within: $within),
            'other' => new StepLabel(stage: 'outer'),
        ] as $id => $label) {
            $journal->agentStarted($id, 'work', "/t/{$id}.jsonl", $label);
            $journal->agentSettled($id, 'work', 'completed', 0, 0.0, null, "/t/{$id}.jsonl", $label);
        }
        $steps = UnfinishedSteps::of($journal->path());
        $steps->begun(new StepLabel(stage: 's', round: 2), 'work');
        $steps->take(new StepLabel(stage: 's', round: 2), 'work', 'a');

        $left = static fn (array $around, string $stage): array => array_map(static fn (array $step): bool => $step['discarded'], $steps->leftOf($around, $stage));
        self::assertSame(['round-1' => false, 'round-3' => true, 'item' => false], $left([], 's'));
        self::assertSame([], $left([], 's'), 'said once');
        self::assertSame(['inner' => true, 'other' => false], $left([], 'outer'), 'with the stages it included');

        $steps->done(new StepLabel(stage: 's', within: $within), 'work', 'now');
        self::assertSame([], $left($within, 's'), 'a resume that includes the workflow again repeats it');
        self::assertSame(['now' => false], $left([], 'outer'));
    }

    /** The agent that did a killed one's work was told what that one was, so nothing is lost when a later leg does not do it again. */
    public function testWhatALaterAgentTookOverAndFinishedIsNotLost(): void
    {
        $journal = $this->journal();
        $item = static fn (string $name, int $index): StepLabel => new StepLabel(stage: 'fix', item: $name, index: $index);
        $inner = new StepLabel(stage: 's', within: [['stage' => 'outer', 'round' => 1]]);
        foreach ([
            [['a-killed', $item('a', 0), false], ['b-killed', $item('b', 1), false], ['inner', $inner, true]],
            [['a-done', $item('a', 0), true], ['b-again', $item('b', 1), false]],
        ] as $leg) {
            $journal->runStarted('plan-00000001-1', 'x', ['fix']);
            foreach ($leg as [$id, $label, $completed]) {
                $journal->agentStarted($id, 'work', "/t/{$id}.jsonl", $label);
                if ($completed) {
                    $journal->agentSettled($id, 'work', 'completed', 0, 0.0, null, "/t/{$id}.jsonl", $label);
                }
            }
        }
        $discarded = static fn (array $left): array => array_map(static fn (array $step): bool => $step['discarded'], $left);

        self::assertSame(['a-killed', 'a-done'], UnfinishedSteps::of($journal->path())->before($item('a', 0), 'work'), 'who does it once more is still told');
        self::assertSame(
            ['a-killed' => false, 'a-done' => false, 'b-killed' => true, 'b-again' => true],
            $discarded(UnfinishedSteps::of($journal->path())->leftOf([], 'fix')),
        );
        self::assertFalse($discarded(UnfinishedSteps::of($journal->path())->left(['fix', 'outer']))['inner'], 'a stage that was carried over');
        self::assertTrue($discarded(UnfinishedSteps::of($journal->path())->left(['fix']))['inner'], 'a stage that is gone');
    }

    /** A mailbox name has an end, and a stage's name need not: two agents must not share one. */
    public function testAgentsOfAVeryLongStageNameEachHaveTheirOwnTranscriptAndMailbox(): void
    {
        $runId = '';
        $stage = str_repeat('long', 35);
        $feed = $this->runFeed("name: wide\nstages:\n  - name: {$stage}\n    tasks: [{agent: coder, prompt: a}, {agent: coder, prompt: b}]\n", runId: $runId);

        $ids = array_map(static fn (WorkflowStep $s): string => $s->id, $feed->steps());
        self::assertCount(2, array_unique($ids));
        $mail = WorkflowAgentObserver::mailboxes($runId, $this->h->dir . '/subagents');
        self::assertNotNull($mail);
        $mail->send($ids[0], AgentMessage::new(AgentMessage::FROM_USER, 'for the first'));
        self::assertGreaterThan(0, $mail->size($ids[0]));
        self::assertSame(0, $mail->size($ids[1]));
    }

    /** Nor may two runs of a long name share a directory: the one pruned first would take both. */
    public function testRunsOfAVeryLongNameEachHaveTheirOwnTranscripts(): void
    {
        $name = str_repeat('long', 35);
        $one = SubAgentTranscriptLog::directoryFor($name . '-0000000a', '/t');

        self::assertNotSame($one, SubAgentTranscriptLog::directoryFor($name . '-0000000b', '/t'));
        self::assertTrue(WorkflowRunId::isRun(basename($one)), 'the sweep of ended sessions knows it for a run\'s');
        self::assertSame(128, \strlen(basename($one)));
        self::assertSame('/t/' . substr($name, 0, 119) . '-0000000a', SubAgentTranscriptLog::directoryFor(substr($name, 0, 119) . '-0000000a', '/t'), 'what fits stays as it is');
    }

    /** A later stage parses it: a note in it would be a corrupt document. */
    public function testAMessageAddsNothingToAStructuredAnswer(): void
    {
        $runId = '';
        $root = $this->h->dir . '/subagents';
        $answer = new CompleteResponse(content: '', toolCalls: [new \SugarCraft\Code\Tools\ToolCall('c2', 'StructuredOutput', ['ok' => true])]);
        $provider = new ScriptedProvider([
            static function () use (&$runId, $root): CompleteResponse {
                WorkflowAgentObserver::mailboxes($runId, $root)?->send(
                    basename((string) (glob($root . '/' . $runId . '/*.jsonl') ?: [''])[0], '.jsonl'),
                    AgentMessage::new(AgentMessage::FROM_USER, 'be quick'),
                );

                return new CompleteResponse(content: '', toolCalls: [new \SugarCraft\Code\Tools\ToolCall('c1', 'Todo', ['action' => 'list'])]);
            },
            $answer,
        ]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));

        $feed = $this->runFeed("name: schema\nstages:\n  - {name: one, prompt: go, outputSchema: {type: object}}\n", engine: $engine, runId: $runId);

        self::assertContains('inbox', array_column(AgentTranscriptTail::readAll((string) $feed->steps()[0]->transcript), 't'), 'it was delivered');
        self::assertSame(['ok' => true], json_decode((string) $this->result?->stageResults[0]->output, true));
    }

    public function testARunThatThrowsClosesItsJournalAndLeavesNoObserverBehind(): void
    {
        $engine = $this->h->engine();
        $this->h->registry->register($this->h->registry->fromYamlString("name: boom\nstages:\n  - {name: one, prompt: go}\n"));
        $path = null;
        try {
            WorkflowFeedAttachment::around($engine, static function () use ($engine): WorkflowResult {
                $engine->run('boom');

                throw new \LogicException('after the run began');
            }, static function (string $runId, $workflow, string $journal) use (&$path): void {
                $path = $journal;
            }, $this->h->dir . '/subagents');
            self::fail('the exception is the caller\'s to see');
        } catch (\LogicException) {
        }

        self::assertSame('failed', WorkflowStepFeed::at((string) $path)->drain()->ended());
        $before = file_get_contents((string) $path);
        $engine->run('boom');
        self::assertSame($before, file_get_contents((string) $path), 'the next run on the same engine writes nothing here');
    }

    // ── what the reader makes of it ────────────────────────────────────────

    public function testARetriedAgentIsOneStepOnItsLastAttemptWithTheSpendOfAll(): void
    {
        $journal = $this->journal();
        $label = new StepLabel('fix', item: 'auth', index: 3, step: 'impl');
        $journal->agentStarted('i-1', 'impl', '/t/i-1.jsonl', $label, 1, 'big');
        $journal->agentSettled('i-1', 'impl', 'failed', 100, 0.1, 'no', '/t/i-1.jsonl', $label, 1, 'big');
        $journal->agentStarted('i-1', 'impl', '/t/i-1.jsonl', $label, 2, 'big');

        $feed = WorkflowStepFeed::at($journal->path())->drain();
        self::assertTrue($feed->steps()[0]->isRunning());
        self::assertSame(2, $feed->steps()[0]->attempt);

        $journal->agentSettled('i-1', 'impl', 'completed', 50, 0.05, null, '/t/i-1.jsonl', $label, 2, 'big');
        $revision = $feed->revision();
        self::assertTrue($feed->poll());
        self::assertGreaterThan($revision, $feed->revision());
        $steps = $feed->steps();
        self::assertCount(1, $steps);
        self::assertSame(['completed', 2, 150, null, 'big'], [$steps[0]->status, $steps[0]->attempt, $steps[0]->tokens, $steps[0]->error, $steps[0]->model]);
        self::assertEquals($label, $steps[0]->label);
        self::assertSame('i-1', $feed->step('i-1')?->id);
        self::assertSame([1, 0], [$feed->progress()->ok, $feed->progress()->failed], 'one agent, whatever it took');
    }

    public function testASecondEndForAnAttemptAddsNeitherAnAgentNorItsTokens(): void
    {
        $journal = $this->journal();
        $journal->stage('s', 'started', 1);
        $journal->agentStarted('a', 's', attempt: 2);
        $journal->agentSettled('a', 's', 'timed_out', 70, 0.0, 'child', attempt: 2);
        // The engine's figure covers the 30 tokens of attempt 1 as well.
        $journal->agentSettled('a', 's', 'failed', 100, 0.0, 'engine', attempt: 2, byEngine: true);

        $progress = WorkflowProgressTail::at($journal->path())->drain();
        self::assertSame([0, 0, 1, 100], [$progress->running, $progress->ok, $progress->failed, $progress->tokens]);
        $step = WorkflowStepFeed::at($journal->path())->drain()->steps()[0];
        self::assertSame(['timed_out', 'child', 100], [$step->status, $step->error, $step->tokens], 'the agent\'s own word stands');
    }

    public function testAStepWithNoEndIsInterruptedOnceNobodyCanBeRunningIt(): void
    {
        $journal = $this->journal();
        $journal->runStarted('plan-00000001-1', 'demo', ['s']);
        $journal->agentStarted('a', 's');
        $feed = WorkflowStepFeed::at($journal->path())->drain();
        self::assertTrue($feed->steps()[0]->isRunning());

        // A later leg of the run, with no end line of the killed one.
        $journal->runStarted('plan-00000001-1', 'demo', ['s']);
        $journal->agentStarted('b', 's');
        $feed->drain();
        self::assertSame([WorkflowStep::INTERRUPTED, WorkflowStep::RUNNING], array_map(static fn (WorkflowStep $s): string => $s->status, $feed->steps()));

        $journal->runEnded('cancelled', 0, 0.0);
        $feed->drain();
        self::assertSame(WorkflowStep::INTERRUPTED, $feed->step('b')?->status);
        self::assertSame(0, $feed->progress()->running);
    }

    /**
     * The run of a killed process has no last line; its feed must not go on
     * saying that it works.
     *
     * @param \Closure(string $directory, int $pid): void $sign what the running process left of itself
     */
    #[DataProvider('drivers')]
    public function testAKilledRunsStepsAreInterruptedAtTheNextPoll(string $runId, \Closure $sign): void
    {
        $child = proc_open([PHP_BINARY, '-n', '-r', 'fgets(STDIN);'], [0 => ['pipe', 'r']], $pipes);
        self::assertIsResource($child);
        try {
            $sign($this->h->dir, proc_get_status($child)['pid']);
            $journal = WorkflowProgressJournal::forRun($this->h->dir, $runId);
            $journal->runStarted($runId, 'demo', ['s']);
            $journal->agentStarted('a', 's');
            $feed = WorkflowStepFeed::forRun($this->h->dir, $runId)->drain();
            self::assertSame([WorkflowStep::RUNNING, 1], [$feed->steps()[0]->status, $feed->progress()->running]);
            self::assertFalse($feed->poll());
        } finally {
            proc_terminate($child, 9);
            fclose($pipes[0]);
            proc_close($child);
        }

        $revision = $feed->revision();
        self::assertTrue($feed->poll(), 'though the journal gained nothing');
        self::assertGreaterThan($revision, $feed->revision());
        self::assertSame([WorkflowStep::INTERRUPTED, 0, ''], [$feed->steps()[0]->status, $feed->progress()->running, $feed->ended()]);
        self::assertFalse($feed->poll(), 'and that is all there is to say');
    }

    /** What the run wrote before it was killed is read first, however many polls that takes. */
    public function testAnAgentThatEndedIsNeverShownInterruptedWhileItsEndIsStillUnread(): void
    {
        $runId = 'plan-0000000a-1';
        file_put_contents(WorkflowRunLease::pathFor($this->h->dir, $runId), json_encode(['runId' => $runId, 'pid' => 999_999_999]));
        $journal = WorkflowProgressJournal::forRun($this->h->dir, $runId);
        $journal->runStarted($runId, 'demo', ['s']);
        $journal->agentStarted('a', 's');
        $feed = WorkflowStepFeed::forRun($this->h->dir, $runId);
        $text = str_repeat('x', 400);
        for ($i = 0; filesize($journal->path()) < 2 * WorkflowProgressTail::POLL_BYTES; $i++) {
            $journal->agentStarted('b' . $i, $text);
            $journal->agentSettled('b' . $i, $text, 'completed', 1, 0.0);
        }
        $journal->agentSettled('a', 's', 'completed', 1, 0.0);

        $seen = [];
        for ($polls = 0; $polls < 10 && $feed->poll(); $polls++) {
            $seen[] = $feed->step('a')?->status;
        }

        self::assertGreaterThan(2, $polls);
        self::assertSame([WorkflowStep::RUNNING, WorkflowStep::COMPLETED], array_values(array_unique($seen)));
        self::assertSame(0, $feed->progress()->running);
    }

    /** Asked at every poll of every view of a killed run, whose record can be megabytes long. */
    public function testAskingWhetherAKilledRunIsDrivenReadsItsRecordOnce(): void
    {
        $record = $this->h->dir . '/plan-0000000a-1.json';
        $write = static function (int $pid) use ($record): void {
            file_put_contents($record, json_encode(['workflowId' => 'plan-0000000a-1', 'status' => 'running', 'pid' => $pid, 'stageResults' => [str_repeat('x', $pid % 1000)]]));
            // As if it had been there for a while.
            WorkflowRecordFacts::of($record, time() + 60);
        };
        $write(999_999_999);
        $before = WorkflowRecordFacts::decoded();

        for ($i = 0; $i < 5; $i++) {
            self::assertFalse(WorkflowEngine::isDriven($this->h->dir, 'plan-0000000a-1'));
        }
        self::assertSame($before, WorkflowRecordFacts::decoded());

        $write(posix_getppid());
        self::assertTrue(WorkflowEngine::isDriven($this->h->dir, 'plan-0000000a-1'), 'another process took the run up');
    }

    /** @return iterable<string, array{string, \Closure(string, int): void}> */
    public static function drivers(): iterable
    {
        $lease = static fn (string $runId): \Closure => static function (string $directory, int $pid) use ($runId): void {
            file_put_contents(WorkflowRunLease::pathFor($directory, $runId), json_encode(['runId' => $runId, 'pid' => $pid]));
        };
        $record = static fn (string $file, string $runId): \Closure => static function (string $directory, int $pid) use ($file, $runId): void {
            file_put_contents($directory . '/' . $file, json_encode(['workflowId' => $runId, 'status' => 'running', 'pid' => $pid]));
        };
        yield 'a plan run by its lease' => ['plan-0000000a-1', $lease('plan-0000000a-1')];
        yield 'a plan run by its record' => ['plan-0000000a-1', $record('plan-0000000a-1.json', 'plan-0000000a-1')];
        yield 'a saved workflow by its lease' => ['demo-0000000a', $lease('demo-0000000a')];
        yield 'a saved workflow by its record' => ['demo-0000000a', $record('demo.json', 'demo-0000000a')];
    }

    public function testASavedWorkflowsRunGivesItsLeaseBack(): void
    {
        $runId = '';
        $held = null;
        $this->h->rules = ['go' => function () use (&$runId, &$held): string {
            $held = WorkflowRunLease::isHeldHere($this->engine()->runRecordDirectory(), $runId);

            return 'done';
        }];

        $this->runFeed("name: leased\nstages:\n  - {name: one, prompt: go}\n", runId: $runId);

        self::assertTrue($held);
        self::assertFileDoesNotExist(WorkflowRunLease::pathFor($this->engine()->runRecordDirectory(), $runId));
    }

    public function testRotationKeepsTheRunsHeaderAndEachEndsLabel(): void
    {
        $journal = $this->journal();
        $journal->runStarted('plan-00000001-1', 'demo', ['s', 't'], 'session-1');
        $label = new StepLabel('s', item: 'x', index: 0);
        $journal->agentStarted('a', 's', label: $label);
        for ($turn = 0; $turn < 2; $turn++) {
            file_put_contents($journal->path(), str_repeat(' ', WorkflowProgressJournal::MAX_BYTES) . "\n", FILE_APPEND);
            $journal->stage('s', 'started', $turn + 1);
        }
        $journal->agentSettled('a', 's', 'completed', 5, 0.0, label: $label);

        $feed = WorkflowStepFeed::at($journal->path())->drain();
        self::assertSame(['demo', ['s', 't'], 'plan-00000001-1', 'session-1'], [$feed->name(), $feed->stages(), $feed->runId(), $feed->session()], 'two rotations took the first header away');
        self::assertEquals($label, $feed->steps()[0]->label);
        self::assertSame('completed', $feed->steps()[0]->status, 'the copied header is not a new leg');
    }

    public function testTheFeedStartsInTheRotatedGeneration(): void
    {
        $journal = $this->journal();
        $journal->agentStarted('old', 's');
        rename($journal->path(), $journal->path() . '.1');
        $journal->agentStarted('new', 's');

        self::assertSame(['old', 'new'], array_column(WorkflowStepFeed::at($journal->path())->drain()->steps(), 'agentId'));
        self::assertSame(1, WorkflowProgressTail::at($journal->path())->drain()->running, 'a tail that only follows starts at the current file');
        self::assertSame(2, WorkflowProgressTail::fromOldest($journal->path())->drain()->running);
    }

    /** The lines older versions wrote carry neither label, attempt, kind nor model. */
    public function testAJournalFromBeforeLinesWereLabelledStillReads(): void
    {
        $path = $this->h->dir . '/plan-00000001-1.progress.jsonl';
        file_put_contents($path, implode("\n", [
            '{"e":"run","t":1.0,"run":"plan-00000001-1","name":"audit-fleet","stages":["audit"]}',
            '{"e":"stage","t":1.1,"stage":"audit","status":"started","round":1,"error":null}',
            '{"e":"agent","t":1.2,"agent":"audit-1_a.1","name":"audit","status":"running","transcript":"/t/plan-00000001-1/audit-1_a.1.jsonl"}',
            '{"e":"agent","t":2.0,"agent":"audit-1_a.1","name":"audit","status":"failed","tokens":10,"cost":0.0,"error":"no","transcript":"/t/plan-00000001-1/audit-1_a.1.jsonl"}',
            '{"e":"agent","t":2.1,"agent":"audit-1_a.1","name":"audit","status":"running","transcript":"/t/plan-00000001-1/audit-1_a.1.jsonl"}',
            '{"e":"agent","t":3.0,"agent":"audit-1_a.1","name":"audit","status":"completed","tokens":20,"cost":0.5,"error":null,"transcript":"/t/plan-00000001-1/audit-1_a.1.jsonl"}',
            '{"e":"later","t":4.0,"what":"a kind of line this version does not know"}',
        ]) . "\n");

        $feed = WorkflowStepFeed::at($path)->drain();
        self::assertCount(1, $feed->steps());
        $step = $feed->steps()[0];
        self::assertTrue($step->label->isEmpty());
        self::assertSame(['audit-1_a.1', 'audit', 'completed', 2, 30, 0.5, 1.2, 3.0], [$step->id, $step->name, $step->status, $step->attempt, $step->tokens, $step->costUsd, $step->startedAt, $step->settledAt]);
        self::assertSame('audit 1/1 · 1 ok · 30 tokens', $feed->progress()->summary());
        self::assertSame('', $feed->session());
    }

    public function testTheCursorReadsBoundedWholeLinesFromTheOldestOne(): void
    {
        $path = $this->h->dir . '/run.progress.jsonl';
        file_put_contents($path . '.1', "{\"n\":1}\n{\"n\":2}\n");
        file_put_contents($path, "{\"n\":3}\nnot json\n{\"n\":4");

        $cursor = WorkflowJournalCursor::fromOldest($path);
        self::assertSame([['n' => 1]], $cursor->read(10), 'a window ends on its last whole line');
        self::assertSame([['n' => 2]], $cursor->read(10));
        self::assertSame([['n' => 3]], $cursor->read(100), 'then the current file, without the line still being written');
        self::assertSame([], $cursor->read(100));
        self::assertSame([['n' => 3]], WorkflowJournalCursor::at($path)->read(100));
    }

    public function testEachFiberHasItsOwnPlaceInThePlan(): void
    {
        $scope = new StepScope();
        $scope->stage('drive', 1);
        $labels = [];
        $chain = static function (string $item, int $index) use ($scope, &$labels): void {
            $scope->item('drive', $item, null, $index, 1);
            \Fiber::suspend();
            $labels[] = $scope->label('impl')->toArray();
        };
        $fibers = [new \Fiber($chain), new \Fiber($chain)];
        $fibers[0]->start('a', 0);
        $fibers[1]->start('b', 1);
        $fibers[0]->resume();
        $fibers[1]->resume();

        self::assertSame([['stage' => 'drive', 'item' => 'a', 'index' => 0, 'step' => 'impl'], ['stage' => 'drive', 'item' => 'b', 'index' => 1, 'step' => 'impl']], $labels);
        self::assertSame(['stage' => 'drive'], $scope->label('drive')->toArray(), 'outside them the stage has no item');

        $scope->stage('outer', 2);
        $around = $scope->enterInclude();
        $scope->stage('drive', 1);
        $fiber = new \Fiber($chain);
        $fiber->start('c', 0);
        $fiber->resume();
        self::assertSame(['within' => [['stage' => 'outer', 'round' => 2]], 'stage' => 'drive', 'item' => 'c', 'index' => 0, 'step' => 'impl'], $labels[2]);
        self::assertSame($labels[2], StepLabel::fromArray($labels[2])->toArray(), 'read back from the journal');
        $scope->leaveInclude($around);
        $scope->stage('next', 1);
        self::assertSame(['stage' => 'next'], $scope->label('next')->toArray());
    }

    public function testAnUnknownOrMalformedLineChangesNothing(): void
    {
        $fold = new WorkflowJournalFold();
        foreach ([['e' => 'later'], ['e' => 'agent'], ['e' => 'agent', 'agent' => 7], ['e' => 'stage'], []] as $line) {
            self::assertFalse($fold->add($line));
        }
        self::assertSame([], $fold->steps());
        self::assertTrue($fold->progress()->isEmpty());
    }

    public function testAnAgentThatNeverStartedLeavesNoEnd(): void
    {
        $journal = $this->journal();
        $observer = new WorkflowAgentObserver($journal);
        $agent = new SubAgent('a', new Agent(name: 'x', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true), 'go');
        $observer->dispatching([$agent]);
        $observer->settledInParent(new AgentResult(agentId: 'a', status: AgentStatus::Stopped));
        self::assertFileDoesNotExist($journal->path());

        $agent->attempt = 1;
        $observer->dispatching([$agent]);
        $observer->dispatched([$agent]);
        self::assertSame('stopped', WorkflowStepFeed::at($journal->path())->drain()->steps()[0]->status, 'one that did, and was dropped with its wave, was stopped');
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function journal(): WorkflowProgressJournal
    {
        // This process is the one driving it.
        WorkflowRunLease::acquire($this->h->dir, 'plan-00000001-1');

        return WorkflowProgressJournal::forRun($this->h->dir, 'plan-00000001-1');
    }

    /**
     * Run the plan $yaml until it fails, resume it, and see what each agent of
     * the second leg was told.
     *
     * @param \Closure(string, \Closure(string): void): CompleteResponse $first answers a prompt of the first leg; its
     *        second argument sends the asking agent a message from the user
     * @param ?\Closure(string): CompleteResponse $second answers a prompt of the second leg
     * @param array<string, mixed> $context
     * @param ?string $edited the plan to resume with, when it is not $yaml
     * @return array{0: array<string, list<string>>, 1: WorkflowStepFeed} the messages by prompt, and the feed
     */
    private function toldAfterResume(string $yaml, \Closure $first, ?\Closure $second = null, ?WorkflowResult &$result = null, array $context = [], ?string $edited = null): array
    {
        $root = $this->h->dir . '/subagents';
        $resumed = false;
        $runId = '';
        $promptOf = static fn (WorkflowStep $step): string => (string) (AgentTranscriptTail::readAll((string) $step->transcript)[0]['text'] ?? '');
        $engine = null;
        $provider = new ScriptedProvider([static function () use (&$resumed, &$runId, &$engine, $first, $second, $root, $promptOf): CompleteResponse {
            // One agent at a time: the one that asks is the one that runs.
            $running = array_filter(WorkflowStepFeed::forRun($engine->runRecordDirectory(), $runId)->drain()->steps(), static fn (WorkflowStep $step): bool => $step->isRunning());
            self::assertCount(1, $running);
            $step = end($running);
            if ($resumed) {
                return $second === null ? new CompleteResponse(content: 'done') : $second($promptOf($step));
            }

            return $first($promptOf($step), static function (string $text) use ($runId, $step, $root): void {
                WorkflowAgentObserver::mailboxes($runId, $root)?->send($step->id, AgentMessage::new(AgentMessage::FROM_USER, $text));
            });
        }]);
        $engine = new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));
        $runId = $engine->claimPlanRun($yaml, $context);
        $registry = $this->h->registry;
        $leg = static fn (?string $plan = null): WorkflowResult => WorkflowFeedAttachment::around(
            $engine,
            static fn (): WorkflowResult => $engine->resumePlan($runId, $plan === null ? null : $registry->fromYamlString($plan), $plan),
            null,
            $root,
        );
        self::assertFalse($leg()->isSuccess());
        $resumed = true;
        $result = $leg($edited);
        self::assertTrue($result->isSuccess(), (string) $result->firstFailure()?->error);

        $told = [];
        $feed = WorkflowStepFeed::forRun($engine->runRecordDirectory(), $runId)->drain();
        foreach ($feed->steps() as $step) {
            if ($step->leg === 2) {
                $told[$promptOf($step)] = array_values(array_column(array_filter(
                    AgentTranscriptTail::readAll((string) $step->transcript),
                    static fn (array $item): bool => $item['t'] === SubAgentTranscriptLog::T_INBOX,
                ), 'text'));
            }
        }

        return [$told, $feed];
    }

    /** @return array<int, string> the messages of $request, less the state of the working tree: that quotes the diff of this file */
    private static function spoken(CompleteRequest $request): array
    {
        return preg_grep('~^<(env|turn-context)>~', array_map(static fn ($m): string => $m->content(), $request->messages), \PREG_GREP_INVERT) ?: [];
    }

    /** @param array<string, mixed> $context */
    private function runFeed(string $yaml, array $context = [], ?WorkflowEngine $engine = null, string &$runId = ''): WorkflowStepFeed
    {
        $workflow = $this->h->registry->fromYamlString($yaml);
        $this->h->registry->register($workflow);
        $engine ??= $this->engine();
        $path = null;
        $this->result = WorkflowFeedAttachment::around(
            $engine,
            static fn (): WorkflowResult => $engine->run($workflow->name, ['xs' => ['a', 'b'], 'never' => 'no'] + $context),
            static function (string $id, $started, string $journal) use (&$path, &$runId): void {
                $path = $journal;
                $runId = $id;
            },
            $this->h->dir . '/subagents',
        );
        self::assertNotNull($path, 'a saved workflow\'s run is announced');

        return WorkflowStepFeed::at($path)->drain();
    }

    /** The harness's rules behind the real executor, which is what tells the observer about an agent. */
    private function engine(bool $fork = false): WorkflowEngine
    {
        $rules = $this->h->rules;
        $answer = static function (CompleteRequest $request) use ($rules): CompleteResponse {
            foreach ($request->messages as $message) {
                $text = $message->content();
                foreach ($rules as $prefix => $rule) {
                    if (str_starts_with($text, $prefix)) {
                        return new CompleteResponse(content: $rule($text));
                    }
                }
            }

            return new CompleteResponse(content: 'ok');
        };
        $backend = EngineBackend::new(new ScriptedProvider([$answer]), 'm')->withTools([]);

        return new WorkflowEngine($this->h->registry, new AgentWorkerPool(2, new EngineExecutor($backend, forkAskFree: $fork)));
    }

    /** @return list<array<string, string|int>> */
    private static function labels(WorkflowStepFeed $feed): array
    {
        return array_map(static fn (WorkflowStep $s): array => $s->label->toArray(), $feed->steps());
    }

    /**
     * @param iterable<WorkflowStep> $steps
     * @return array<string, array<string, string|int>> the last label under each name
     */
    private static function byName(iterable $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[$step->name] = $step->label->toArray();
        }

        return $out;
    }
}
