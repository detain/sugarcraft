<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Support\PrivateDir;
use SugarCraft\Core\Util\Width;

/**
 * What a run has to say in the end: the value its `result:` names, or without
 * that key the output of the last stage that completed.
 *
 * `result: {stage: verify, pointer: /confirmed}` is the value in that place, a
 * list or an object as it is. `result: "{{report.output}}"` is the text, and a
 * text that is one token and nothing else keeps the type of what it names.
 */
final readonly class WorkflowAnswer
{
    /** The most bytes of an answer the tool's report holds; a longer one is a file. */
    public const INLINE = 32 * 1024;

    /** The same for the message a background run sends. */
    public const MESSAGE = 8 * 1024;

    /** How the plan pre-check names the place of its findings about it. */
    public const LABEL = 'result';

    private const FILE = 'result';

    /** @param mixed $value a text, or the decoded JSON value */
    public function __construct(public mixed $value) {}

    /** Whether the value has members or entries to point into. */
    public function isTyped(): bool
    {
        return \is_array($this->value) || \is_object($this->value);
    }

    /** The value as the text a prompt or a terminal shows. */
    public function text(): string
    {
        return match (true) {
            \is_string($this->value) => $this->value,
            \is_bool($this->value) => $this->value ? 'true' : 'false',
            \is_int($this->value) => (string) $this->value,
            default => (string) json_encode($this->value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE),
        };
    }

    /**
     * The whole of it, or its first $most bytes and what is missing. $where
     * says where the rest is.
     */
    public function shown(int $most, string $where = ''): string
    {
        $text = $this->text();
        if (\strlen($text) <= $most) {
            return $text;
        }

        return Width::clipBytes($text, $most, '') . "\n[… the first {$most} of " . \strlen($text) . ' bytes' . ($where === '' ? '' : "; the whole result: {$where}") . ']';
    }

    /**
     * Write an answer that is too long for a message to a file among the
     * run's captures, where the session's file tools may read it.
     *
     * @return ?string the path; null when it is short, or the file cannot be written
     */
    public static function store(?self $answer, string $recordDirectory, string $runId): ?string
    {
        if (!WorkflowRunId::isRun($runId)) {
            return null;
        }
        $base = rtrim($recordDirectory, '/') . '/' . $runId . '.stages/' . self::FILE;
        $text = $answer?->text() ?? '';
        $file = \strlen($text) <= self::MESSAGE ? null : $base . ($answer?->isTyped() === true ? '.json' : '.md');
        foreach (['.json', '.md'] as $suffix) {
            // The run was resumed, and this is what it said before.
            if ($base . $suffix !== $file && is_file($base . $suffix)) {
                @unlink($base . $suffix);
            }
        }
        if ($file === null) {
            return null;
        }
        try {
            PrivateDir::ensure(\dirname($file), 'workflow stage captures');
        } catch (\Throwable) {
            return null;
        }
        $partial = $file . '.partial';
        if (@file_put_contents($partial, $text) === false) {
            return null;
        }
        @chmod($partial, 0600);
        if (!@rename($partial, $file)) {
            @unlink($partial);

            return null;
        }

        return $file;
    }

    /**
     * The one token $text consists of, as the name and what is read of it.
     *
     * @return ?array{0: string, 1: string}
     */
    public static function loneToken(string $text): ?array
    {
        return preg_match('/\A\s*\{\{(' . PlanTokenLint::NAME . ')\.([A-Za-z0-9_~\/.\-]+)\}\}\s*\z/', $text, $found) === 1 ? [$found[1], $found[2]] : null;
    }

    /**
     * The result as a stage that reads others, for whatever goes through the
     * stages of a workflow to see what they read.
     *
     * @return list<array<string, mixed>>
     */
    public static function reader(Workflow $workflow): array
    {
        return match (true) {
            $workflow->result === null => [],
            \is_string($workflow->result) => [['name' => self::LABEL, 'type' => 'stage', 'text' => $workflow->result]],
            default => [['name' => self::LABEL, 'type' => 'parallel', 'from' => $workflow->result]],
        };
    }

    /**
     * The stages the declared result reads.
     *
     * @return list<string>
     */
    public static function stagesRead(Workflow $workflow): array
    {
        if (\is_array($workflow->result)) {
            return [$workflow->result['stage']];
        }
        preg_match_all('/\{\{(' . PlanTokenLint::NAME . ')\./', (string) $workflow->result, $found);

        return array_values(array_unique($found[1]));
    }

    /**
     * Whether a run that did not complete has this result too: it does when
     * the result is what a stage with `always: true` says about it.
     */
    public static function survivesFailure(Workflow $workflow): bool
    {
        $read = self::stagesRead($workflow);
        foreach ($workflow->stages as $stage) {
            if (\is_array($stage) && ClosingStages::isOne($stage) && array_intersect(StageNames::of($stage), $read) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The answer of a run whose workflow names no result.
     *
     * @param list<StageResult> $rows
     * @param array<array-key, mixed> $typed the JSON answers, under the names that gave them
     */
    public static function ofLastStage(Workflow $workflow, array $rows, array $typed): ?self
    {
        $aside = [];
        foreach ($workflow->stages as $stage) {
            if (\is_array($stage) && ClosingStages::isOne($stage)) {
                $aside[(string) ($stage['name'] ?? '')] = true;
            }
        }
        foreach (array_reverse($rows) as $row) {
            $said = (string) $row->output;
            if ($row->status !== WorkflowStatus::Completed || isset($aside[$row->stageName]) || trim($said) === '') {
                continue;
            }
            $value = \is_string($typed[$row->stageName] ?? null) ? json_decode($said) : null;

            return new self(\is_array($value) || \is_object($value) ? $value : $said);
        }

        return null;
    }
}
