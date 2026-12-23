<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows\Support;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;

/**
 * An agent in a fork: it notes what it is asked in `asked` and its process in
 * `pid.<task>`, and answers `done <task>` once the file `go` is there. One that
 * is asked something `slow` takes far longer, the first time.
 */
final class GatedExecutor implements ExecutorInterface
{
    public function __construct(private readonly string $directory) {}

    public function execute(SubAgent $agent, CompleteRequest $request): AgentResult
    {
        $slow = str_starts_with($agent->task, 'slow') && !is_file($this->directory . '/go');
        file_put_contents($this->directory . '/pid.' . strtr($agent->task, ' ', '_'), (string) getmypid());
        file_put_contents($this->directory . '/asked', strtr($agent->task, "\n", ' ') . "\n", FILE_APPEND | LOCK_EX);
        $started = new \DateTimeImmutable();
        for ($i = 0; $i < 4_000 && ($slow || !is_file($this->directory . '/go')); $i++) {
            usleep(5_000);
            clearstatcache();
        }

        return new AgentResult(agentId: $agent->id, status: AgentStatus::Completed, output: 'done ' . $agent->task, startedAt: $started, completedAt: new \DateTimeImmutable());
    }

    public function executeStream(SubAgent $agent, CompleteRequest $request): \Generator
    {
        yield $this->execute($agent, $request);
    }

    public function cancel(string $agentId): void {}

    public function cancelAll(): void {}
}
