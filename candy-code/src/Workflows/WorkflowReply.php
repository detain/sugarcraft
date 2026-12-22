<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What the reply of `/workflow run` and `/workflow resume` says of its run, as
 * a program reads it: {@see \SugarCraft\Code\Host\Commands\WorkflowCommand::describeWorkflowResult()}
 * writes it in the language of whoever typed the command, but the run's id and
 * its {@see WorkflowResult::verdict()}, which are codes, in none. These alone
 * are read here, never a translated word.
 */
final readonly class WorkflowReply
{
    /** The heading with the workflow's name, the line of the id, and the line that ends in the verdict. */
    private const SHAPE = "/^\\*\\*[^'\\n]*'([^'\\n]*)'[^\\n]*\\*\\*\\n\\n[^`\\n]*`([^`\\n]+)`\\n[^\\n]*?\\b([a-z]+)(?:, (\\d+) optional stages? failed)?(?:\\n|$)/D";

    /** A reply whose lines are others than these is known by its English heading. */
    private const HEADING = "/^\\*\\*Workflow '([^']*)' (?:resumed and )?([a-z]+)(?:, (\\d+) optional stages? failed)?\\*\\*/";

    private function __construct(
        public string $name,
        public string $status,
        public ?string $runId,
        public int $optionalFailed,
    ) {
    }

    /** What $text says of a run, or null when it is no such reply. */
    public static function read(string $text): ?self
    {
        if (preg_match(self::SHAPE, $text, $said) === 1 && WorkflowStatus::tryFrom($said[3]) !== null) {
            return new self($said[1], $said[3], $said[2], (int) ($said[4] ?? 0));
        }
        if (preg_match(self::HEADING, $text, $said) === 1) {
            $runId = preg_match('/^ID: `([^`]+)`/m', $text, $id) === 1 ? $id[1] : null;

            return new self($said[1], $said[2], $runId, (int) ($said[3] ?? 0));
        }

        return null;
    }
}
