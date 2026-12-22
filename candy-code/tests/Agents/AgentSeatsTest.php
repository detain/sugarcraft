<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentSeats;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;

/** Two pools of one stage, each in a fiber of its own, as the items of a map are. */
final class AgentSeatsTest extends TestCase
{
    use DrainsSharedLoopTrait;

    /** @var list<string> */
    private array $log = [];

    private static function seated(string $id): SubAgent
    {
        return new SubAgent(id: $id, agent: new Agent(name: $id, description: '', prompt: '', model: 'm', provider: 'echo', tools: [], skillNames: [], hooks: [], isActive: true), task: 'work');
    }

    /**
     * Two pools that each run one agent, stepped in turn until both are done.
     *
     * @return list<string> what the agents and the pools did, in order
     */
    private function run2(?AgentSeats $seats, ?float $budget = null): array
    {
        $this->log = [];
        $executor = new class (function (string $line): void {
            $this->log[] = $line;
        }) implements ExecutorInterface {
            public function __construct(private readonly \Closure $say) {}

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                ($this->say)($subAgent->id . ' starts');
                \Fiber::suspend();
                ($this->say)($subAgent->id . ' ends');

                return new AgentResult(agentId: $subAgent->id, status: AgentStatus::Completed, output: 'ok', completedAt: new \DateTimeImmutable());
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void {}

            public function cancelAll(): void {}
        };
        $fibers = [];
        foreach (['a', 'b'] as $id) {
            $pool = (new AgentWorkerPool(null, $executor))->withSeats($seats)->withTimeBudget($id === 'b' ? $budget : null);
            $fibers[] = new \Fiber(function () use ($pool, $id): void {
                foreach ($pool->executeAll([self::seated($id)], new CompleteRequest('m', [])) as $result) {
                    $this->log[] = $id . ' ' . $result->status->value;
                }
            });
        }
        array_walk($fibers, static fn (\Fiber $fiber): mixed => $fiber->start());
        for ($pass = 0; $pass < 20; $pass++) {
            foreach ($fibers as $fiber) {
                $fiber->isTerminated() || $fiber->resume();
            }
        }

        return $this->log;
    }

    public function testPoolsWithOneSeatTakeTurns(): void
    {
        self::assertSame(['a starts', 'a ends', 'a completed', 'b starts', 'b ends', 'b completed'], $this->run2(new AgentSeats(1)));
    }

    public function testWithEnoughSeatsOrNoneTheyOverlap(): void
    {
        foreach ([new AgentSeats(2), null] as $seats) {
            self::assertSame(['a starts', 'b starts'], \array_slice($this->run2($seats), 0, 2));
        }
    }

    /** Waiting for a seat does not outlast the time of the stage. */
    public function testAnAgentWhoseTimeIsUpDoesNotWaitForASeat(): void
    {
        self::assertSame(['a starts', 'b timed_out', 'a ends', 'a completed'], $this->run2(new AgentSeats(1), 0.0));
    }

    /** A pool that is gone holds nothing. */
    public function testADroppedPoolGivesItsSeatsBack(): void
    {
        $seats = new AgentSeats(1);
        $pool = new AgentWorkerPool();
        $seats->join($pool);
        self::assertTrue($seats->free(), 'an idle pool holds no seat');
        (new \ReflectionProperty($pool, 'active'))->setValue($pool, ['a' => self::seated('a')]);
        self::assertFalse($seats->free());
        unset($pool);
        self::assertTrue($seats->free());
    }

    public function testAStageNeedsASeat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AgentSeats(0);
    }
}
