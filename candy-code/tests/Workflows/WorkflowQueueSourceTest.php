<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * `from: {queue}` on a map stage: the board's ready rows become the items,
 * are claimed running at stage entry and settle done or blocked as each item
 * finishes; a stopped stage hands unstarted claims back; a resume replays the
 * recorded rows instead of re-reading the board.
 */
final class WorkflowQueueSourceTest extends TestCase
{
    private string $root;
    private WorkflowRegistry $registry;

    /** @var list<string> */
    public array $prompts = [];

    /** @var array<string, string> prompt => output */
    public array $answers = [];

    /** @var list<string> prompts that fail */
    public array $failing = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/candy_code_wf_queue_' . uniqid('', true);
        mkdir($this->root . '/workflows', 0755, true);
        mkdir($this->root . '/plan', 0755, true);
        $this->registry = new WorkflowRegistry($this->root . '/workflows');
        $this->board(
            "id\tprereqs\tlocks\tstatus\ttarget\n"
            . "A\t-\tpkg-a/\tdone (LANDED x)\tpkg-a\n"
            . "B\tA\tpkg-b/\tpending\tpkg-b\n"
            . "C\tB\tpkg-c/\tpending\tpkg-c\n"
            . "D\t-\tpkg-d/\tpending\tpkg-d\n"
            . "E\t-\tpkg-b/README.md\tpending\tpkg-b\n",
        );
    }

    protected function tearDown(): void
    {
        $remove = static function (string $dir) use (&$remove): void {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                is_dir($path) && !is_link($path) ? $remove($path) : @unlink($path);
            }
            @rmdir($dir);
        };
        $remove($this->root);
    }

    /** @internal the executor's dispatch */
    public function dispatch(SubAgent $agent): AgentResult
    {
        $this->prompts[] = $agent->task;
        if (in_array($agent->task, $this->failing, true)) {
            return new AgentResult(agentId: $agent->id, status: AgentStatus::Failed, error: new \RuntimeException('broke'));
        }

        return new AgentResult(
            agentId: $agent->id,
            status: AgentStatus::Completed,
            output: $this->answers[$agent->task] ?? 'ok',
            tokensUsed: 1,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    public function testReadyRowsBecomeItemsAndSettleDone(): void
    {
        $result = $this->runYaml(<<<'YAML'
            name: q
            stages:
              - name: drive
                type: map
                from: {queue: plan/board.tsv, take: 10}
                steps:
                  - name: work
                    prompt: "work {{item.id}} in {{item.target}}"
            YAML);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(
            ['work B in pkg-b', 'work D in pkg-d'],
            $this->prompts,
            'C waits on B, and E\'s lock sits inside B\'s directory lock, so one batch takes B and D',
        );
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame(['B', 'D'], array_column($items, 'key'), 'each item is keyed by its row id');
        $board = $this->boardText();
        self::assertStringContainsString("B\tA\tpkg-b/\tdone\tpkg-b\n", $board);
        self::assertStringContainsString("D\t-\tpkg-d/\tdone\tpkg-d\n", $board);
        self::assertStringContainsString("C\tB\tpkg-c/\tpending\tpkg-c\n", $board);
        self::assertStringContainsString("A\t-\tpkg-a/\tdone (LANDED x)\tpkg-a\n", $board, 'rows the stage never touched keep every byte');
    }

    public function testTheStatusWriteBackAndLockSerialization(): void
    {
        $this->board(
            "id\tprereqs\tlocks\tstatus\n"
            . "B\t-\tpkg-b/\tpending\n"
            . "E\t-\tpkg-b/README.md\tpending\n"
            . "F\t-\tpkg-f/\tpending\n",
        );
        $this->failing = ['work F'];

        $result = $this->runYaml(<<<'YAML'
            name: q
            stages:
              - name: drive
                type: map
                from: {queue: plan/board.tsv, settle: {done: {note: "LANDED {{work.output}}"}, blocked: {note: "failed {{item.id}}"}}}
                minSuccess: 1
                steps:
                  - name: work
                    prompt: "work {{item.id}}"
            YAML);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['work B', 'work F'], $this->prompts, 'E\'s lock sits inside B\'s directory lock, so one batch cannot take both');
        $board = $this->boardText();
        self::assertStringContainsString("B\t-\tpkg-b/\tdone LANDED ok\n", $board);
        self::assertStringContainsString("E\t-\tpkg-b/README.md\tpending\n", $board, 'an unpicked row is untouched');
        self::assertStringContainsString("F\t-\tpkg-f/\tblocked failed F\n", $board);
    }

    public function testSettleDoneWhenBlocksAnItemWhoseStepsSayNotClean(): void
    {
        $this->board("id\tprereqs\tlocks\tstatus\nB\t-\t-\tpending\nD\t-\t-\tpending\n");
        $this->answers = ['review B' => '{"clean":true}', 'review D' => '{"clean":false}'];

        $result = $this->runYaml(<<<'YAML'
            name: q
            stages:
              - name: drive
                type: map
                from:
                  queue: plan/board.tsv
                  cascade: skip
                  settle:
                    done: {when: {step: review, pointer: /clean, equals: "true"}, note: "clean"}
                steps:
                  - name: review
                    prompt: "review {{item.id}}"
                    outputSchema: {type: object}
            YAML);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        $board = $this->boardText();
        self::assertStringContainsString("B\t-\t-\tdone clean\n", $board);
        self::assertStringContainsString("D\t-\t-\tblocked\n", $board, 'a completed item whose settle condition fails is blocked, not done');
    }

    public function testClaimFalseReadsTheReadySetAndWritesNothing(): void
    {
        $before = $this->boardText();

        $result = $this->runYaml(<<<'YAML'
            name: q
            stages:
              - name: drive
                type: map
                from: {queue: plan/board.tsv, claim: false, take: 1}
                steps:
                  - name: work
                    prompt: "work {{item.id}} at {{item.target}}"
            YAML);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['work B at pkg-b'], $this->prompts, 'take caps the ready set; extra columns ride on the item');
        self::assertSame($before, $this->boardText());
    }

    public function testAnEmptyReadySetCompletesWithNoItems(): void
    {
        $this->board("id\tprereqs\tlocks\tstatus\nB\tZ\t-\tpending\n");

        $result = $this->runYaml("name: q\nstages:\n  - name: drive\n    type: map\n    from: {queue: plan/board.tsv}\n    steps:\n      - {name: work, prompt: 'w'}\n");

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame([], $this->prompts);
        self::assertSame(['items' => []], json_decode((string) $result->stageResults[0]->output, true));
    }

    public function testARowChangedUnderneathFailsTheStageLoudly(): void
    {
        $this->board("id\tprereqs\tlocks\tstatus\nB\t-\t-\tpending\n");
        $this->answers = [];
        $board = $this->root . '/plan/board.tsv';
        $engine = $this->engine();
        $hijack = new class ($board) {
            public function __construct(private string $board)
            {
            }

            public function __invoke(): void
            {
                // Another writer settles the row while the item runs.
                file_put_contents($this->board, str_replace("\trunning run ", "\tblocked by-hand ", (string) file_get_contents($this->board)));
            }
        };
        $this->answers['work B'] = 'ok';
        $this->failing = [];
        $result = $this->runYaml("name: q\nstages:\n  - name: drive\n    type: map\n    from: {queue: plan/board.tsv}\n    steps:\n      - {name: work, prompt: 'work {{item.id}}'}\n", $engine, $hijack);

        self::assertSame(WorkflowStatus::Completed, $result->status, 'a row someone else settled is theirs, and is not reported as a refused write');
        self::assertStringContainsString("B\t-\t-\tblocked by-hand", $this->boardText(), 'the other writer\'s settle is never overwritten');
    }

    /** A reset and claimed again row is the other runner's work in progress, and a refused write is reported. */
    public function testARunNeverSettlesARowAnotherRunnerHoldsNow(): void
    {
        $this->board("id\tprereqs\tlocks\tstatus\nB\t-\t-\tpending\n");
        $board = $this->root . '/plan/board.tsv';
        $retaken = static function () use ($board): void {
            file_put_contents($board, (string) preg_replace('/running run \S+/', 'running run wf-other', (string) file_get_contents($board)));
        };

        $result = $this->runYaml("name: q\nstages:\n  - name: drive\n    type: map\n    from: {queue: plan/board.tsv}\n    steps:\n      - {name: work, prompt: 'work {{item.id}}'}\n", null, $retaken);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString("row B is no longer this run's on the board (running run wf-other)", (string) $result->firstFailure()?->error);
        self::assertStringContainsString("B\t-\t-\trunning run wf-other\n", $this->boardText());
    }

    public function testAQueueIsRefusedOnAParallelStageAndMalformedSpecsDieAtLoad(): void
    {
        $refusals = [
            "  - name: p\n    parallel: true\n    from: {queue: plan/board.tsv}\n    prompt: p\n" => 'is a map source',
            "  - name: m\n    type: map\n    from: {queue: /etc/board.tsv}\n    steps:\n      - {name: a, prompt: p}\n" => 'relative to the environment root',
            "  - name: m\n    type: map\n    from: {queue: plan/b.tsv, take: 0}\n    steps:\n      - {name: a, prompt: p}\n" => '"take" must be a whole number',
            "  - name: m\n    type: map\n    from: {queue: plan/b.tsv, key: /id}\n    steps:\n      - {name: a, prompt: p}\n" => 'does not apply to a "queue" source',
            "  - name: m\n    type: map\n    from: {context: xs, take: 3}\n    steps:\n      - {name: a, prompt: p}\n" => 'belongs to a "queue" source',
            "  - name: m\n    type: map\n    from: {queue: plan/b.tsv, settle: {done: {when: {step: nope, empty: false}}}}\n    steps:\n      - {name: a, prompt: p}\n" => 'reads step \'nope\'',
        ];
        foreach ($refusals as $stages => $needle) {
            try {
                $this->registry->fromYamlString("name: m\nstages:\n" . $stages);
                self::fail("'{$needle}' still loaded");
            } catch (WorkflowLoadException $e) {
                self::assertStringContainsString($needle, $e->getMessage());
            }
        }
    }

    public function testAStoppedStageReleasesUnstartedClaimsAndAResumeReplaysTheRecordedRows(): void
    {
        $this->board("id\tprereqs\tlocks\tstatus\nB\t-\t-\tpending\nD\t-\t-\tpending\n");
        $engine = $this->engine();
        $this->failing = ['work B'];
        // Fail-fast admits no item after the first casualty, so D is claimed
        // but never started; the pause keeps the record a resume reads.
        $this->registry->register($this->registry->fromYamlString("name: stopper\nconfig: {stopOnFirstFailure: true}\nstages:\n  - name: drive\n    type: map\n    from: {queue: plan/board.tsv, chunk: 1}\n    steps:\n      - {name: work, prompt: 'work {{item.id}}'}\n"));

        $paused = false;
        $this->onDispatch = static function () use ($engine, &$paused): void {
            if (!$paused) {
                $paused = true;
                $engine->pause('stopper');
            }
        };
        $first = $engine->run('stopper');
        $this->onDispatch = null;
        self::assertSame(WorkflowStatus::Failed, $first->status);
        self::assertSame(['work B'], $this->prompts);
        $board = $this->boardText();
        self::assertStringContainsString("B\t-\t-\tblocked", $board);
        self::assertStringContainsString("D\t-\t-\tpending\n", $board, 'D never started, so its claim went back');

        // The operator unblocks B by hand and resumes: the recorded rows replay.
        file_put_contents($this->root . '/plan/board.tsv', (string) preg_replace('/^B\t-\t-\tblocked.*$/m', "B\t-\t-\tpending", $board));
        $this->failing = [];
        $this->prompts = [];
        $resumed = $engine->resume($first->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work B', 'work D'], $this->prompts);
        $board = $this->boardText();
        self::assertStringContainsString("B\t-\t-\tdone\n", $board);
        self::assertStringContainsString("D\t-\t-\tdone\n", $board);
    }

    public function testAResumeStartsNoRowThatIsNoLongerItsOwn(): void
    {
        $this->board("id\tprereqs\tlocks\tstatus\nB\t-\t-\tpending\nD\t-\t-\tpending\n");
        $engine = $this->engine();
        $this->failing = ['work B'];
        $this->registry->register($this->registry->fromYamlString("name: owner\nconfig: {stopOnFirstFailure: true}\nstages:\n  - name: drive\n    type: map\n    from: {queue: plan/board.tsv, chunk: 1}\n    steps:\n      - {name: work, prompt: 'work {{item.id}}'}\n"));
        $paused = false;
        $this->onDispatch = static function () use ($engine, &$paused): void {
            if (!$paused) {
                $paused = true;
                $engine->pause('owner');
            }
        };
        $first = $engine->run('owner');
        $this->onDispatch = null;

        // Meanwhile a human settles B and another runner takes D.
        $this->board("id\tprereqs\tlocks\tstatus\nB\t-\t-\tblocked by-hand\nD\t-\t-\trunning run someone-else\n");
        $this->failing = [];
        $this->prompts = [];
        $resumed = $engine->resume($first->workflowId);

        self::assertSame([], $this->prompts, 'neither row is this run\'s any more, so nothing is dispatched');
        self::assertSame(['failed', 'cancelled'], array_column(json_decode((string) $resumed->stageResults[0]->output, true)['items'], 'status'), 'B did fail here, D never started');
        self::assertSame("id\tprereqs\tlocks\tstatus\nB\t-\t-\tblocked by-hand\nD\t-\t-\trunning run someone-else\n", $this->boardText(), 'other writers\' rows are never touched');
    }

    private function board(string $tsv): void
    {
        file_put_contents($this->root . '/plan/board.tsv', $tsv);
    }

    private function boardText(): string
    {
        return (string) file_get_contents($this->root . '/plan/board.tsv');
    }

    private function runYaml(string $yaml, ?WorkflowEngine $engine = null, ?callable $onDispatch = null): \SugarCraft\Code\Workflows\WorkflowResult
    {
        $workflow = $this->registry->fromYamlString($yaml);
        $this->registry->register($workflow);
        if ($onDispatch !== null) {
            $this->onDispatch = $onDispatch;
        }

        return ($engine ?? $this->engine())->run($workflow->name);
    }

    /** @var ?callable */
    private $onDispatch = null;

    /** @internal the hook run after each dispatch */
    public function afterDispatch(): void
    {
        if ($this->onDispatch !== null) {
            ($this->onDispatch)();
        }
    }

    private function engine(): WorkflowEngine
    {
        $executor = new class ($this) implements ExecutorInterface {
            public function __construct(private readonly WorkflowQueueSourceTest $test)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                $result = $this->test->dispatch($subAgent);
                $this->test->afterDispatch();

                return $result;
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void
            {
            }

            public function cancelAll(): void
            {
            }
        };

        return new WorkflowEngine($this->registry, new AgentWorkerPool(1, $executor), environmentRoot: $this->root);
    }
}
