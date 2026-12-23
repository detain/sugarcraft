<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows\Support;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * An agent in a fork: it notes what it is asked in `asked` and its process in
 * `pid.<task>`, and answers `done <task>` once the file `go` is there. One that
 * is asked something `slow` takes far longer, the first time, and one that is
 * asked something `refused` ends as after "Reject & stop", the first time. One that is
 * asked something `now`, or whose file `go.<task>` is there, does not wait. With a schema the answer is
 * `{"items": ["<task>"]}`.
 */
final class GatedExecutor implements ExecutorInterface
{
    public function __construct(private readonly string $directory) {}

    public function execute(SubAgent $agent, CompleteRequest $request): AgentResult
    {
        $file = strtr($agent->task, ' ', '_');
        $slow = str_starts_with($agent->task, 'slow') && !is_file($this->directory . '/go');
        file_put_contents($this->directory . '/pid.' . $file, (string) getmypid());
        file_put_contents($this->directory . '/asked', strtr($agent->task, "\n", ' ') . "\n", FILE_APPEND | LOCK_EX);
        $started = new \DateTimeImmutable();
        if (!str_starts_with($agent->task, 'now') && !is_file($this->directory . '/go.' . $file)) {
            BoundedShutdown::waitBounded(function () use ($slow): bool {
                clearstatcache();

                return !$slow && is_file($this->directory . '/go');
            }, 20.0);
        }
        if (str_starts_with($agent->task, 'refused') && !is_file($this->directory . '/refused')) {
            touch($this->directory . '/refused');

            return new AgentResult(agentId: $agent->id, status: AgentStatus::Failed, error: new \RuntimeException(EngineExecutor::REFUSED_AND_STOPPED), startedAt: $started, completedAt: new \DateTimeImmutable());
        }
        $answer = $agent->outputSchema === null ? 'done ' . $agent->task : json_encode(['items' => [$agent->task]], JSON_THROW_ON_ERROR);

        return new AgentResult(agentId: $agent->id, status: AgentStatus::Completed, output: $answer, startedAt: $started, completedAt: new \DateTimeImmutable());
    }

    public function executeStream(SubAgent $agent, CompleteRequest $request): \Generator
    {
        yield $this->execute($agent, $request);
    }

    public function cancel(string $agentId): void {}

    public function cancelAll(): void {}
}
