<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows\Support;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;

/**
 * An agent in the run's own process that notes what it is asked in `asked`, and
 * answers when it is told to stop. One that is asked something `now` does at once,
 * and one that is asked something `ended` was stopped by somebody else.
 */
final class LateExecutor implements ExecutorInterface
{
    private bool $told = false;

    public function __construct(private readonly string $directory) {}

    public function execute(SubAgent $agent, CompleteRequest $request): AgentResult
    {
        file_put_contents($this->directory . '/asked', $agent->task . "\n", FILE_APPEND);
        if (str_starts_with($agent->task, 'ended')) {
            return new AgentResult(agentId: $agent->id, status: AgentStatus::Stopped, completedAt: new \DateTimeImmutable());
        }
        while (!$this->told && !str_starts_with($agent->task, 'now')) {
            \Fiber::suspend();
        }

        return new AgentResult(agentId: $agent->id, status: AgentStatus::Completed, output: 'late ' . $agent->task, completedAt: new \DateTimeImmutable());
    }

    public function executeStream(SubAgent $agent, CompleteRequest $request): \Generator
    {
        yield $this->execute($agent, $request);
    }

    public function cancel(string $agentId): void {}

    public function cancelAll(): void
    {
        $this->told = true;
    }
}
