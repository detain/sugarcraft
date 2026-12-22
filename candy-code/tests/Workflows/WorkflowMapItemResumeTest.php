<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Tests\Support\RemovesTempDirHoldingLockSidecarsTrait;
use SugarCraft\Code\Workflows\FanOutIdentity;
use SugarCraft\Code\Workflows\MapItemLedger;
use SugarCraft\Code\Workflows\ParallelAgentLedger;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * Item-level map credit: a resume carries settled items whole, continues an
 * unfinished item at its first step whose declaration is unchanged, and drops
 * the credit when the fan-out itself moved — the stage-level cache law one
 * floor lower. Most records are hand-built; the live tests pause a real run
 * and resume from the ledger the engine itself wrote.
 */
final class WorkflowMapItemResumeTest extends TestCase
{
    use RemovesTempDirHoldingLockSidecarsTrait;

    private string $tempDir;
    private WorkflowRegistry $registry;

    /** @var list<string> */
    private array $prompts = [];

    private WorkflowEngine $engineRef;

    /** @var callable(string): void|null */
    private $onDispatch = null;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_map_item_resume_' . uniqid('', true);
        mkdir($this->tempDir . '/workflows', 0755, true);
        $this->registry = new WorkflowRegistry($this->tempDir . '/workflows');
    }

    protected function tearDown(): void
    {
        self::removeTempTree($this->tempDir);
    }

    /** @internal the fake executor's hook */
    public function answer(string $task): void
    {
        $this->prompts[] = $task;
        if ($this->onDispatch !== null) {
            ($this->onDispatch)($task);
        }
    }

    /** @var array<string, string> task => answer, for the live tests' typed rows */
    private array $answers = [];

    /** @var list<string> tasks that fail once (and request the pause) */
    private array $failOnce = [];

    /** @internal the fake executor's answer: 'ok' by default, so any carried output is the ledger's */
    public function nextOutput(string $task): string
    {
        return $this->answers[$task] ?? 'ok';
    }

    /** @internal whether this dispatch fails; a listed task fails exactly once */
    public function fails(string $task): bool
    {
        $at = array_search($task, $this->failOnce, true);
        if ($at === false) {
            return false;
        }
        unset($this->failOnce[$at]);

        return true;
    }

    public function testSettledItemsCarryIntoTheResumeWithoutRedispatch(): void
    {
        $this->register('m1', $this->sweepYaml('m1'));
        $hashes = $this->stepHashes($this->sweepYaml('m1'));
        $this->writeRecord('carry', $this->baseRecord('m1', [
            'mapProgress' => [
                'stage' => 'sweep',
                'stageIndex' => 0,
                'hash' => $this->fanOutHashOf($this->sweepYaml('m1')),
                'items' => [
                    0 => $this->itemRow(0, 'alpha', $hashes),
                    1 => $this->itemRow(1, 'beta', $hashes),
                    2 => $this->itemRow(2, 'gamma', $hashes),
                ],
            ],
        ]));

        $result = $this->engine()->resume('carry');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame([], $this->prompts, 'every item settled; a resume must dispatch nothing');
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame('one alpha', $items[0]['steps']['s1']['output'], 'the carried row is the record, not a fresh answer');
        self::assertSame('two gamma', $items[2]['steps']['s2']['output']);
    }

    public function testAnUnfinishedItemResumesAtItsFirstUnsettledStep(): void
    {
        $this->register('m1', $this->sweepYaml('m1'));
        $hashes = $this->stepHashes($this->sweepYaml('m1'));
        $this->writeRecord('unsettled', $this->baseRecord('m1', [
            'mapProgress' => [
                'stage' => 'sweep',
                'stageIndex' => 0,
                'hash' => $this->fanOutHashOf($this->sweepYaml('m1')),
                'items' => [
                    0 => $this->itemRow(0, 'alpha', $hashes),
                    1 => [
                        'item' => MapItemLedger::itemIdentity('beta'),
                        'key' => 'beta',
                        'index' => 1,
                        'status' => 'failed',
                        'steps' => ['s1' => ['status' => 'completed', 'output' => 'one beta', 'hash' => $hashes[0]]],
                        'error' => 'interrupted',
                    ],
                ],
            ],
        ]));

        $result = $this->engine()->resume('unsettled');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(
            ['two beta', 'one gamma', 'two gamma'],
            $this->prompts,
            'beta settled at step one; the resume picks up at step two',
        );
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame('one beta', $items[1]['steps']['s1']['output'], 'the settled step row carried without dispatch');
    }

    public function testAChangedStepDeclarationRedispatchesThatStepOnly(): void
    {
        $v1 = $this->sweepYaml('m1');
        $v2 = $this->sweepYaml('m1', 'ONE {{item}}');
        self::assertSame(
            $this->fanOutHashOf($v1),
            $this->fanOutHashOf($v2),
            'steps are not part of the fan-out identity',
        );
        $hashes = $this->stepHashes($v1);
        $this->register('m1', $v2);
        $this->writeRecord('step-edit', $this->baseRecord('m1', [
            'mapProgress' => [
                'stage' => 'sweep',
                'stageIndex' => 0,
                'hash' => $this->fanOutHashOf($v1),
                'items' => [
                    0 => $this->itemRow(0, 'alpha', $hashes),
                    1 => [
                        'item' => MapItemLedger::itemIdentity('beta'),
                        'key' => 'beta',
                        'index' => 1,
                        'status' => 'failed',
                        'steps' => ['s1' => ['status' => 'completed', 'output' => 'one beta', 'hash' => $hashes[0]]],
                        'error' => 'interrupted',
                    ],
                ],
            ],
        ]));

        $result = $this->engine()->resume('step-edit');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(
            ['ONE beta', 'two beta', 'ONE gamma', 'two gamma'],
            $this->prompts,
            'the edited step re-runs wherever it is reached; alpha stays carried',
        );
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame('one alpha', $items[0]['steps']['s1']['output'], 'a step edit does not recall completed items');
        self::assertSame('ok', $items[1]['steps']['s1']['output'], 'the edited step re-ran and holds this run\'s fresh answer, not the old row');
    }

    public function testAChangedFanOutDiscardsTheLedger(): void
    {
        $v1 = $this->sweepYaml('m1');
        $this->register('m1', $this->sweepYaml('m1', 'one {{item}}', 'tasks'));
        $hashes = $this->stepHashes($v1);
        $record = $this->baseRecord('m1', [
            'mapProgress' => [
                'stage' => 'sweep',
                'stageIndex' => 0,
                'hash' => $this->fanOutHashOf($v1),
                'items' => [0 => $this->itemRow(0, 'alpha', $hashes)],
            ],
        ]);
        $record['context']['tasks'] = ['alpha', 'beta', 'gamma'];
        $this->writeRecord('fan-out', $record);

        $result = $this->engine()->resume('fan-out');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(
            ['one alpha', 'two alpha', 'one beta', 'two beta', 'one gamma', 'two gamma'],
            $this->prompts,
            'the fan-out moved: the ledger is dropped whole and every item re-runs',
        );
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame('ok', $items[0]['steps']['s1']['output'], 'nothing carried under a moved fan-out');
    }

    /** An older version hashed the whole stage minus its steps; a run it left behind keeps its items. */
    public function testAnOlderVersionsLedgerStillCarriesItsItems(): void
    {
        $yaml = $this->sweepYaml('m1');
        $this->register('m1', $yaml);
        $stage = $this->stagesOf($yaml)[0];
        unset($stage['steps']);
        $this->writeRecord('older', $this->baseRecord('m1', [
            'mapProgress' => [
                'stage' => 'sweep',
                'stageIndex' => 0,
                'hash' => (new ReflectionMethod(WorkflowEngine::class, 'planStageHash'))->invoke(null, $stage),
                'items' => [0 => $this->itemRow(0, 'alpha', $this->stepHashes($yaml))],
            ],
        ]));

        $this->engine()->resume('older');

        self::assertSame(['one beta', 'two beta', 'one gamma', 'two gamma'], $this->prompts);
    }

    public function testRowsFollowTheirItemsWhereverTheListHasThem(): void
    {
        $items = [];
        foreach (['a', 'b', 'b', 'gone'] as $i => $value) {
            $items[$i] = ['item' => MapItemLedger::itemIdentity($value), 'index' => $i, 'status' => 'completed', 'steps' => [], 'from' => $i];
        }
        $stored = ['stage' => 's', 'stageIndex' => 0, 'round' => 1, 'hash' => 'h', 'items' => $items];

        $seeded = MapItemLedger::seed($stored, 's', 0, 1, 'h', ['new', 'b', 'a', 'b', 'b'])['items'];

        self::assertSame([1 => 1, 2 => 0, 3 => 2], array_column($seeded, 'from', 'index'), 'each row is credited once, first where it was');
    }

    public function testAParallelAgentIsKnownByWhatItIsAskedNotByItsLimits(): void
    {
        $task = new WorkflowTask('coder', 'do {{x}}', tools: ['Read'], timeout: 5);
        $asked = ParallelAgentLedger::identity($task, 'do it');

        self::assertSame($asked, ParallelAgentLedger::identity($task->with(['timeout' => 50, 'retries' => 2, 'stallTimeout' => 9]), 'do it'));
        foreach ([['tools' => ['Bash']], ['model' => 'other'], ['outputSchema' => ['type' => 'object']]] as $change) {
            self::assertNotSame($asked, ParallelAgentLedger::identity($task->with($change), 'do it'), (string) json_encode($change));
        }
        self::assertNotSame($asked, ParallelAgentLedger::identity($task, 'do that'));
        self::assertNull(ParallelAgentLedger::row('a', 0, $asked, new AgentResult(agentId: 'x', status: AgentStatus::TimedOut, output: 'half')));
    }

    public function testALegacyRecordWithoutALedgerStillRerunsEveryItem(): void
    {
        $this->register('m1', $this->sweepYaml('m1'));
        $this->writeRecord('legacy', $this->baseRecord('m1', []));

        $result = $this->engine()->resume('legacy');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertCount(6, $this->prompts, 'a record written before the credit existed re-runs everything');
    }

    public function testALivePauseResumesOnlyTheUnfinishedStepsWithTheirTypedRows(): void
    {
        $yaml = "name: live\n"
            . "stages:\n"
            . "  - name: sweep\n"
            . "    type: map\n"
            . "    from: {context: items}\n"
            . "    steps:\n"
            . "      - name: s1\n"
            . "        prompt: 'one {{item}}'\n"
            . "        outputSchema: {type: object}\n"
            . "      - name: s2\n"
            . "        prompt: 'two {{item}} sha={{s1.sha}}'\n";
        $this->register('live', $yaml);
        foreach (['alpha', 'beta', 'gamma'] as $name) {
            $this->answers["one $name"] = '{"sha":"' . $name . '-sha"}';
        }
        $engine = $this->engine();
        $this->failOnce = ['two beta sha=beta-sha'];
        $this->onDispatch = function (string $task) use ($engine): void {
            if ($task === 'two beta sha=beta-sha' && in_array($task, $this->failOnce, true)) {
                $engine->pause('live');
            }
        };

        $first = $engine->run('live', ['items' => ['alpha', 'beta', 'gamma']]);
        self::assertNotSame(WorkflowStatus::Completed, $first->status);
        $record = json_decode((string) file_get_contents($this->pauseFile('live')), true);
        self::assertSame('completed', $record['mapProgress']['items'][0]['status'] ?? null, 'alpha settled into the record the engine wrote');
        self::assertSame('completed', $record['mapProgress']['items'][1]['steps']['s1']['status'] ?? null, 'beta\'s settled first step is in the record');
        $dispatchedBefore = $this->prompts;

        $this->prompts = [];
        $this->onDispatch = null;
        $resumed = $engine->resume($first->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertNotContains('one alpha', $this->prompts, 'a settled item never re-dispatches');
        self::assertNotContains('one beta', $this->prompts, 'a settled step never re-dispatches');
        self::assertContains('two beta sha=beta-sha', $this->prompts, 'the carried typed row still feeds the next step');
        foreach ($this->prompts as $prompt) {
            self::assertStringNotContainsString('{{', $prompt, 'every carried token resolved');
        }
        $items = json_decode((string) $resumed->stageResults[0]->output, true)['items'];
        self::assertSame(['completed', 'completed', 'completed'], array_column($items, 'status'));
        self::assertSame(['sha' => 'beta-sha'], $items[1]['steps']['s1']['data'] ?? null);
        self::assertArrayNotHasKey('hash', $items[1]['steps']['s1'], 'ledger-only fields never reach the published document');
        self::assertArrayNotHasKey('item', $items[0]);
        $counts = array_count_values([...$dispatchedBefore, ...$this->prompts]);
        ksort($counts);
        self::assertSame(
            [
                'one alpha' => 1, 'one beta' => 1, 'one gamma' => 1,
                'two alpha sha=alpha-sha' => 1, 'two beta sha=beta-sha' => 2, 'two gamma sha=gamma-sha' => 1,
            ],
            $counts,
            'across both passes every step ran once; only the interrupted step ran again',
        );
    }

    public function testAMovedItemAtTheSameIndexEarnsNoCredit(): void
    {
        $this->register('m1', $this->sweepYaml('m1'));
        $hashes = $this->stepHashes($this->sweepYaml('m1'));
        $stale = $this->itemRow(0, 'alpha', $hashes);
        $stale['item'] = MapItemLedger::itemIdentity('omega');
        $this->writeRecord('moved', $this->baseRecord('m1', [
            'mapProgress' => [
                'stage' => 'sweep',
                'stageIndex' => 0,
                'hash' => $this->fanOutHashOf($this->sweepYaml('m1')),
                'items' => [0 => $stale, 1 => $this->itemRow(1, 'beta', $hashes)],
            ],
        ]));

        $result = $this->engine()->resume('moved');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['one alpha', 'two alpha', 'one gamma', 'two gamma'], $this->prompts, 'the row recorded for another item value is not alpha\'s credit');
    }

    public function testTheStageRecordsEverySettledItemIntoItsLedger(): void
    {
        $this->register('m6', $this->sweepYaml('m6'));
        $engine = $this->engine();
        $workflow = $this->registry->load('m6');
        $dispatched = [];
        $waveLedger = null;
        $failedNames = null;
        $mapProgress = null;
        $result = (new ReflectionMethod(WorkflowEngine::class, 'executeMapStage'))
            ->invokeArgs($engine, [$workflow->stages[0], ['items' => ['alpha', 'beta', 'gamma']], $workflow, &$dispatched, &$waveLedger, &$failedNames, &$mapProgress, 0]);

        self::assertTrue($result->isSuccess(), (string) $result->error);
        self::assertSame(
            ['one alpha', 'two alpha', 'one beta', 'two beta', 'one gamma', 'two gamma'],
            $this->prompts,
            'the ledger is written by the ordinary live run',
        );
        $hashes = $this->stepHashes($this->sweepYaml('m6'));
        self::assertSame('sweep', $mapProgress['stage'] ?? null);
        self::assertSame(0, $mapProgress['stageIndex'] ?? null);
        self::assertSame($this->fanOutHashOf($this->sweepYaml('m6')), $mapProgress['hash'] ?? null);
        self::assertCount(3, $mapProgress['items'] ?? []);
        foreach (['alpha', 'beta', 'gamma'] as $i => $name) {
            self::assertSame('completed', $mapProgress['items'][$i]['status'] ?? null, "item {$i} settled into the ledger");
            self::assertSame($hashes[0], $mapProgress['items'][$i]['steps']['s1']['hash'] ?? null);
            self::assertSame($hashes[1], $mapProgress['items'][$i]['steps']['s2']['hash'] ?? null);
            self::assertSame(MapItemLedger::itemIdentity($name), $mapProgress['items'][$i]['item'] ?? null);
        }
        $published = json_decode((string) $result->output, true)['items'];
        self::assertArrayNotHasKey('hash', $published[0]['steps']['s1'], 'the stage document carries no ledger fields');
    }

    private function register(string $name, string $yaml): void
    {
        $this->registry->register($this->registry->fromYamlString($yaml));
    }

    private function sweepYaml(string $name, string $s1Prompt = 'one {{item}}', string $itemsKey = 'items'): string
    {
        return "name: $name\n"
            . "stages:\n"
            . "  - name: sweep\n"
            . "    type: map\n"
            . "    from: {context: $itemsKey}\n"
            . "    steps:\n"
            . "      - name: s1\n"
            . "        prompt: '$s1Prompt'\n"
            . "      - name: s2\n"
            . "        prompt: 'two {{item}}'\n";
    }

    /** @return array<int, array<string, mixed>> */
    private function stagesOf(string $yaml): array
    {
        return $this->registry->fromYamlString($yaml)->stages;
    }

    private function fanOutHashOf(string $yaml): string
    {
        return FanOutIdentity::of($this->stagesOf($yaml)[0]);
    }

    /** @return array{0: string, 1: string} */
    private function stepHashes(string $yaml): array
    {
        $method = new ReflectionMethod(WorkflowEngine::class, 'planStageHash');
        $steps = $this->stagesOf($yaml)[0]['steps'];

        return [$method->invoke(null, $steps[0]), $method->invoke(null, $steps[1])];
    }

    /**
     * @param array{0: string, 1: string} $hashes
     *
     * @return array<string, mixed>
     */
    private function itemRow(int $index, string $name, array $hashes): array
    {
        return [
            'item' => MapItemLedger::itemIdentity($name),
            'key' => $name,
            'index' => $index,
            'status' => 'completed',
            'steps' => [
                's1' => ['status' => 'completed', 'output' => "one $name", 'hash' => $hashes[0]],
                's2' => ['status' => 'completed', 'output' => "two $name", 'hash' => $hashes[1]],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function baseRecord(string $workflowId, array $extra): array
    {
        return array_merge([
            'workflowId' => $workflowId,
            'workflowPath' => $workflowId,
            'status' => 'paused',
            'stagesCompleted' => 0,
            'context' => ['items' => ['alpha', 'beta', 'gamma']],
            'stageResults' => [],
            'totalTokens' => 0,
            'totalCost' => 0.0,
            'startedAt' => (new DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ], $extra);
    }

    /** @param array<string, mixed> $data */
    private function writeRecord(string $name, array $data): void
    {
        @mkdir($this->tempDir . '/workflows/.running', 0755, true);
        file_put_contents($this->pauseFile($name), json_encode($data, JSON_PRETTY_PRINT) . "\n");
    }

    private function pauseFile(string $name): string
    {
        return $this->tempDir . '/workflows/.running/' . $name . '.json';
    }

    private function engine(): WorkflowEngine
    {
        $executor = new class ($this) implements ExecutorInterface {
            public function __construct(private readonly WorkflowMapItemResumeTest $test)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                $this->test->answer($subAgent->task);
                if ($this->test->fails($subAgent->task)) {
                    return new AgentResult(agentId: $subAgent->id, status: AgentStatus::Failed, error: new \RuntimeException('interrupted'));
                }

                return new AgentResult(
                    agentId: $subAgent->id,
                    status: AgentStatus::Completed,
                    output: $this->test->nextOutput($subAgent->task),
                    tokensUsed: 1,
                    costUsd: 0.01,
                    startedAt: new DateTimeImmutable(),
                    completedAt: new DateTimeImmutable(),
                );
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

        return new WorkflowEngine($this->registry, new AgentWorkerPool(1, $executor));
    }

    /** A row of a version for which the order of an item's members counted is taken over, and then known by the present identity. */
    public function testARowOfAnOlderVersionIsKeptUnderThePresentIdentity(): void
    {
        $item = ['path' => 'src/x.php', 'id' => 'a'];
        $row = ['item' => hash('sha256', '{"path":"src/x.php","id":"a"}'), 'index' => 0, 'status' => 'completed', 'steps' => []];
        $stored = ['stage' => 'rows', 'stageIndex' => 0, 'round' => 1, 'hash' => 'h', 'items' => [$row]];

        $seeded = MapItemLedger::seed($stored, 'rows', 0, 1, 'h', ['new', $item]);

        self::assertSame([1], array_keys($seeded['items']));
        self::assertSame(MapItemLedger::itemIdentity(['id' => 'a', 'path' => 'src/x.php']), $seeded['items'][1]['item']);
        self::assertSame([], MapItemLedger::unmatched($stored, [$item], [$item]));
        self::assertNotNull(MapItemLedger::finishedRow($stored, 'rows', 0, $item, [], static fn (): string => ''));
    }
}
