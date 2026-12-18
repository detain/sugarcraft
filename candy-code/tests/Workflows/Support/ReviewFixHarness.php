<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows\Support;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A scripted review-fix world shared by the review-fix test files: every
 * dispatched prompt is logged, and answered by the first rule whose prefix it
 * starts with (a string is the output; an AgentResult is returned as is).
 */
final class ReviewFixHarness
{
    public string $dir;
    public WorkflowRegistry $registry;

    /** @var list<string> */
    public array $prompts = [];

    /** @var array<string, \Closure(string): (string|AgentResult)> prompt prefix => answer */
    public array $rules = [];

    /** @var ?\Closure(string): void */
    public ?\Closure $onDispatch = null;

    public int $tokensPerAgent = 1;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/candy_code_wf_review_fix_' . uniqid('', true);
        mkdir($this->dir . '/workflows', 0755, true);
        $this->registry = new WorkflowRegistry($this->dir . '/workflows');
    }

    public function cleanUp(): void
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
        $remove($this->dir);
    }

    /**
     * A verdict document with the given findings, as [severity, id] pairs.
     *
     * @param list<array{0: string, 1: string}> $findings
     */
    public static function verdict(array $findings, string $summary = 's'): string
    {
        return (string) json_encode([
            'findings' => array_map(static fn (array $f): array => ['id' => $f[1], 'severity' => $f[0], 'title' => 'T ' . $f[1], 'detail' => 'D'], $findings),
            'summary' => $summary,
        ]);
    }

    public function answer(SubAgent $agent): AgentResult
    {
        $this->prompts[] = $agent->task;
        if ($this->onDispatch !== null) {
            ($this->onDispatch)($agent->task);
        }
        $output = 'ok';
        foreach ($this->rules as $prefix => $rule) {
            if (str_starts_with($agent->task, $prefix)) {
                $output = $rule($agent->task);
                break;
            }
        }
        if ($output instanceof AgentResult) {
            return $output;
        }

        return new AgentResult(
            agentId: $agent->id,
            status: AgentStatus::Completed,
            output: $output,
            tokensUsed: $this->tokensPerAgent,
            costUsd: 0.0,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    /** A rule answering a scripted sequence, the last one repeated. */
    public static function sequence(string ...$outputs): \Closure
    {
        return static function () use (&$outputs): string {
            $next = array_shift($outputs) ?? '';
            if ($outputs === []) {
                $outputs = [$next];
            }

            return $next;
        };
    }

    public function engine(): WorkflowEngine
    {
        $executor = new class ($this) implements ExecutorInterface {
            public function __construct(private readonly ReviewFixHarness $harness)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return $this->harness->answer($subAgent);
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
}
