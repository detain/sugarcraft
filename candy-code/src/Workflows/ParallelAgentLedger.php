<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;

/**
 * The resume credit of a parallel stage: one row per agent that completed, in
 * the record's item ledger ({@see MapItemLedger} has its shape and its rules
 * for a moved row). An agent is carried when it would be asked the same thing
 * again.
 *
 * WHAT SURVIVES A KILL: every agent whose result the pool had handed over; the
 * row is written before the next result is taken. An agent that was running,
 * failed, timed out or was cancelled runs again from its start.
 */
final class ParallelAgentLedger
{
    /** The ledger's fan-out hash: each agent answers for its own declaration. */
    public const FAN_OUT = 'parallel';

    /** Task fields that bound or schedule a run without changing what is asked, so a raised timeout keeps the agents that made it. */
    private const NOT_ASKED = ['timeout', 'retries', 'stallTimeout', 'restarts', 'resource', 'lockWaitSeconds'];

    private function __construct() {}

    /** What one agent was asked: its declaration and the prompt it was sent. */
    public static function identity(WorkflowTask $task, string $prompt): string
    {
        return MapItemLedger::itemIdentity(['prompt' => $prompt] + array_diff_key(get_object_vars($task), array_flip(self::NOT_ASKED)));
    }

    /**
     * The row of a settled agent, or null when it has to run again.
     *
     * @return ?array<string, mixed>
     */
    public static function row(string $key, int $index, string $identity, AgentResult $result): ?array
    {
        return $result->isSuccess()
            ? ['item' => MapItemLedger::itemIdentity($identity), 'key' => $key, 'index' => $index, 'status' => 'completed', 'output' => $result->output, 'steps' => []]
            : null;
    }

    /**
     * The row among $rows of the agent $key when it would be asked the same as then.
     *
     * @param array<array-key, mixed> $rows
     * @return ?array<string, mixed>
     */
    public static function carried(array $rows, string $key, string $identity): ?array
    {
        foreach ($rows as $row) {
            if (\is_array($row) && ($row['key'] ?? null) === $key && ($row['item'] ?? null) === MapItemLedger::itemIdentity($identity)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The typed answers in $rows by agent name: of the agents whose task has a
     * schema and whose answer is a JSON document.
     *
     * @param array<array-key, mixed> $rows
     * @param list<WorkflowTask> $tasks
     * @return array<string, array<array-key, mixed>>
     */
    public static function typed(array $rows, array $tasks): array
    {
        $typed = [];
        ksort($rows);
        foreach ($rows as $i => $row) {
            $answer = ($tasks[$i] ?? null)?->outputSchema === null ? null : json_decode((string) ($row['output'] ?? ''), true);
            if (\is_array($answer)) {
                $typed[(string) $row['key']] = $answer;
            }
        }

        return $typed;
    }

    /**
     * A carried agent's result under its id in this run. It costs nothing:
     * what it spent was counted by the run that ran it.
     *
     * @param array<string, mixed> $row
     */
    public static function result(string $agentId, array $row): AgentResult
    {
        return new AgentResult(agentId: $agentId, status: AgentStatus::Completed, output: \is_string($row['output'] ?? null) ? $row['output'] : null);
    }
}
