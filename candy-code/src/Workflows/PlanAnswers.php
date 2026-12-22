<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What can be known before a run of who answers in it, for the messages about
 * a token that reads nothing.
 */
final readonly class PlanAnswers
{
    /**
     * @param list<string> $plain names whose every writer answers in text, so that they have no members
     * @param array<string, list<string>> $agents a stage or step with several agents => the name each is read by
     */
    private function __construct(public array $plain, private array $agents) {}

    /** @param array<string, ?Workflow> $included the workflow each `uses:` stage runs, null for one that is not known */
    public static function of(Workflow $workflow, array $included = []): self
    {
        $agents = [];
        foreach (array_filter($workflow->stages, is_array(...)) as $stage) {
            foreach ([$stage, ...array_filter(\is_array($stage['steps'] ?? null) ? $stage['steps'] : [], is_array(...))] as $holder) {
                $tasks = \is_array($holder['tasks'] ?? null) ? array_values($holder['tasks']) : [];
                if (\count($tasks) < 2 || isset($holder['from'])) {
                    continue;
                }
                $name = (string) ($holder['name'] ?? '');
                $agents[$name] = array_map(
                    static fn (mixed $task, int $i): string => $task instanceof WorkflowTask && $task->name !== null && $task->name !== '' ? $task->name : $name . '_' . ($i + 1),
                    $tasks,
                    array_keys($tasks),
                );
            }
        }

        return new self(PlanDataLint::plainAnswers($workflow, $included), $agents);
    }

    /** What `{{<name>.results}}` could have meant when $name is several agents, as a sentence, or ''. */
    public function inPlaceOfResults(string $name): string
    {
        $agents = $this->agents[$name] ?? [];

        return $agents === [] ? '' : " \"{$name}\" is several agents. Write {{{$name}.output}} for what they all said, or name one of them: "
            . implode(', ', array_map(static fn (string $agent): string => "{{{$agent}.results}}", \array_slice($agents, 0, 8))) . '.';
    }
}
