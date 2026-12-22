<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Permissions\RunStageFiles;
use SugarCraft\Code\Support\NearestName;

/**
 * What a plan can say about the run itself: `{{run.id}}`, `{{run.name}}` and
 * `{{run.dir}}`, and `{{<stage>.capture}}`, the path of the file that holds a
 * stage's whole output.
 *
 * Reading a capture asks for it: the stage needs no `capture: true`, and
 * without that key its `{{<stage>.output}}` stays the text itself. A stage or
 * an agent named `run`, and an answer with a member called `capture`, keep the
 * meaning they had before these tokens existed.
 */
final class RunTokens
{
    /** The members of `{{run.x}}` and what each is, for the reference and for messages. */
    public const MEMBERS = [
        'id' => 'the run\'s ID',
        'name' => 'the workflow\'s name',
        'dir' => 'the run\'s own directory, where its captures are and a command may keep files; it is pruned with the run',
        'status' => 'in a stage with `always: true`, how the run went: `completed`, `failed`, `cancelled` or `paused` (its budget is spent); `running` anywhere else',
        'error' => 'why it failed, naming the stage, and the optional stages that did; empty when nothing went wrong',
    ];

    /** What other tools call these, in lower case and without separators. */
    private const RUN_ALIASES = [
        'runid' => 'id', 'workflowid' => 'id', 'workflowrunid' => 'id', 'githubrunid' => 'id',
        'runname' => 'name', 'workflowname' => 'name', 'githubworkflow' => 'name', 'runworkflow' => 'name',
        'runstatus' => 'status', 'runstate' => 'status', 'runresult' => 'status', 'runoutcome' => 'status', 'runconclusion' => 'status', 'workflowstatus' => 'status', 'workflowresult' => 'status', 'jobstatus' => 'status', 'githubjobstatus' => 'status',
        'runfailure' => 'error', 'runerrormessage' => 'error', 'workflowerror' => 'error',
        'rundir' => 'dir', 'rundirectory' => 'dir', 'runpath' => 'dir', 'runfolder' => 'dir', 'workflowdir' => 'dir', 'workflowrundir' => 'dir',
    ];

    /** Other words for the file of a stage's output, written the same way. */
    private const CAPTURE_ALIASES = [
        'capture', 'capturepath', 'capturefile', 'capturedpath', 'capturedfile', 'captureoutput',
        'outputpath', 'outputfile', 'outputcapture', 'resultpath', 'resultfile', 'stdoutpath', 'stdoutfile',
    ];

    private function __construct() {}

    /**
     * The names whose capture a stage of $stages reads.
     *
     * @param array<array-key, mixed> $stages
     * @return array<string, true>
     */
    public static function capturesRead(array $stages): array
    {
        preg_match_all('/\{\{(' . PlanTokenLint::NAME . ')\.capture\}\}/', self::text($stages), $found);

        return array_fill_keys($found[1], true);
    }

    /**
     * Whether a stage of $stages reads `{{run.<member>}}`.
     *
     * @param array<array-key, mixed> $stages
     */
    public static function reads(array $stages, string $member): bool
    {
        return str_contains(self::text($stages), "{{run.{$member}}}");
    }

    /**
     * $text with every token filled in by an example, for a judgement made
     * before the run: a path below the runs' directory where the token is one,
     * since that is judged by where it lies, and any one word else.
     */
    public static function sample(string $text): string
    {
        if (!str_contains($text, '{{')) {
            return $text;
        }
        $directory = RunStageFiles::ofThisUser()->sampleDirectory() ?? 'x';
        $text = strtr($text, ['{{run.dir}}' => $directory]);
        $text = (string) preg_replace('/\{\{' . PlanTokenLint::NAME . '\.capture\}\}/', strtr($directory, ['\\' => '\\\\', '$' => '\\$']) . '/0-x.txt', $text);

        return (string) preg_replace('/\{\{[^{}]*\}\}/', 'x', $text);
    }

    /** Whether $token, without its braces, is one of the run's own. */
    public static function isRunToken(string $token): bool
    {
        return str_starts_with($token, 'run.') && isset(self::MEMBERS[substr($token, 4)]);
    }

    /** The run token somebody meant by $inner, or null. */
    public static function meant(string $inner): ?string
    {
        $member = self::RUN_ALIASES[self::plain($inner)] ?? null;
        if ($member === null && str_starts_with($inner, 'run.')) {
            $member = NearestName::of(substr($inner, 4), array_keys(self::MEMBERS));
        }

        return $member === null ? null : "{{run.{$member}}}";
    }

    /** What there is to read of the run, as a sentence. */
    public static function list(): string
    {
        return ' Of the run itself there are ' . implode(', ', array_map(static fn (string $member): string => "{{run.{$member}}}", array_keys(self::MEMBERS))) . '.';
    }

    /** Whether the member $tail of a stage is another word for its capture. */
    public static function meansCapture(string $tail): bool
    {
        return in_array(self::plain($tail), self::CAPTURE_ALIASES, true);
    }

    private static function plain(string $word): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $word));
    }

    /**
     * The whole of a declaration as one text; a task is an object, and a
     * token survives the encoding as it is.
     *
     * @param array<array-key, mixed> $stages
     */
    private static function text(array $stages): string
    {
        return (string) json_encode($stages, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
