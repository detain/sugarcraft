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
    private const SHAPE = "/^\\*\\*[^'\\n]*'([^\\n]*)'[^'\\n]*\\*\\*\\n\\n[^`\\n]*`([^`\\n]+)`\\n[^\\n]*?\\b([a-z]+)(?:, (\\d+) optional stages? failed)?(?:\\n|$)/D";

    /** A reply whose lines are others than these, and one of an older transcript, is known by its English heading. */
    private const HEADING = "/^\\*\\*Workflow '([^\\n]*?)' (?:resumed and )?([a-z]+)(?:, (\\d+) optional stages? failed)?\\*\\*/";

    private function __construct(
        public string $name,
        public string $status,
        public ?string $runId,
        public int $optionalFailed,
    ) {
    }

    /**
     * What the row $text says of a run, or null when it is no such reply. Any
     * answer of a model may have a quoted name, a path and a word of status in
     * its first lines, so the shape counts only in a row that is $uiOnly, as
     * the replies of commands are and what a model or a user writes is not.
     */
    public static function read(string $text, bool $uiOnly): ?self
    {
        if ($uiOnly && preg_match(self::SHAPE, $text, $said) === 1 && WorkflowStatus::tryFrom($said[3]) !== null) {
            return new self($said[1], $said[3], $said[2], (int) ($said[4] ?? 0));
        }
        if (preg_match(self::HEADING, $text, $said) === 1) {
            $runId = preg_match('/^ID: `([^`]+)`/m', $text, $id) === 1 ? $id[1] : null;

            return new self($said[1], $said[2], $runId, (int) ($said[3] ?? 0));
        }

        return null;
    }
}
