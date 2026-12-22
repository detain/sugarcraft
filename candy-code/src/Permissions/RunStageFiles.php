<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;

/**
 * The files of a workflow run that are no policy although they lie below the
 * workflows directory: `<run id>.stages/`, which holds the captures a stage
 * reads with `{{<stage>.capture}}` and what a command keeps in `{{run.dir}}`.
 *
 * {@see \SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook} asks about every shell
 * line that names the workflows directory, and a command stage has nobody to
 * ask. So `wc -w {{report.capture}}` was refused after the report was paid for.
 *
 * Only a whole path counts, by where it really leads: `..` and links are
 * followed. The run's record, its stored plan, the plan kept there for editing
 * and the workflow files stay
 * what they were, also when they stand beside such a path in one line.
 */
final readonly class RunStageFiles
{
    private const DIRECTORY = '.candy-code';

    /** The plan kept there to be edited and resumed with, see {@see WorkflowRunSidecars::editablePlanPath()}. */
    private const PLAN = WorkflowRunSidecars::EDITABLE_PLAN;

    /** A run of the ID a first plan gets, for a judgement made before there is a run. */
    private const SAMPLE_RUN = 'plan-00000000-1';

    /**
     * A line that makes a link, or that climbs from a path it is given: where
     * its paths lead is known only once it has run.
     */
    private const LEADS_ELSEWHERE = '#(?<![\w-])(?:ln|link|symlink|mklink|dirname)(?![\w-])|\$\S*/\.\.(?![\w.-])#i';

    /** What changes the directory a later word is read from. */
    private const MOVES = '(?:^|[\s;&|(])(?:cd|pushd|popd|-C|--(?:chdir|directory|wd|cwd))[\s=]+[\'"]?';

    /** @param list<string> $records the directory of the run records, in each spelling it has */
    private function __construct(private array $records, private ?string $real) {}

    public static function ofThisUser(): self
    {
        $home = HomeDirectory::resolved();
        if ($home === null) {
            return new self([], null);
        }
        clearstatcache(true);
        $records = [];
        foreach (array_filter([$home, realpath($home)]) as $base) {
            $records[] = rtrim($base, '/') . '/' . self::DIRECTORY . '/workflows/' . WorkflowEngine::PAUSE_DIR;
        }
        $real = PolicyAskScope::canonical($records[0], '/', false);

        return new self(array_values(array_unique([...$records, ...array_filter([$real])])), $real);
    }

    /** Whether $path is a file or a directory a run keeps its stages' output in, or that directory itself. */
    public function holds(string $path): bool
    {
        $directory = null;
        foreach ($this->records as $records) {
            $inside = str_starts_with($path, $records . '/') ? substr($path, \strlen($records) + 1) : '';
            // A name a shell would expand is not yet the name of a file.
            if (preg_match('#^([^/\'"`$*?\[\]{}\\\\<>|;&()\x00-\x1f]+)\.stages(?:/+[\w.@%+=:,-]+)*/*$#Du', $inside, $found) === 1 && WorkflowRunId::isRun($found[1])) {
                $directory = $this->real . '/' . $found[1] . '.stages';
                break;
            }
        }
        if ($directory === null) {
            return false;
        }
        $leads = PolicyAskScope::canonical($path, '/', false);

        return $leads === $directory
            || ($leads !== null && str_starts_with($leads, $directory . '/') && basename($leads) !== self::PLAN);
    }

    /**
     * $inputs, the words and the lines of one tool call, without the paths of
     * such files. What is left of a line is still judged.
     *
     * @param list<string> $inputs
     * @return list<string>
     */
    public function without(array $inputs): array
    {
        $own = array_values(array_filter($inputs, $this->holds(...)));
        $plan = '#(?<![\w.-])' . preg_quote(self::PLAN, '#') . '(?![\w.-])#';
        // A word with a space in it was read as a command line as well.
        $parts = array_merge([], ...array_map(static fn (string $path): array => preg_match('/\s/', $path) === 1 ? preg_split('/\s+/', $path) ?: [] : [], $own));
        if ($own === [] || preg_grep(self::LEADS_ELSEWHERE, $inputs) !== [] || preg_grep($plan, $inputs) !== []) {
            return $inputs;
        }
        usort($own, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $paths = implode('|', array_map(static fn (string $path): string => preg_quote($path, '#'), $own));
        if (preg_grep("#" . self::MOVES . "(?:{$paths})#", $inputs) !== []) {
            return $inputs;
        }

        return array_map(static fn (string $input): string => \in_array($input, $parts, true) ? '' : preg_replace("#(?<![\\w./~-])(?:{$paths})(?=['\"]?(?:[\\s;|&)<>]|$))#D", '', $input) ?? $input, $inputs);
    }

    /** Where a run will keep its stages' output, for a judgement made before there is one; null without a home. */
    public function sampleDirectory(): ?string
    {
        return $this->records === [] ? null : $this->records[0] . '/' . self::SAMPLE_RUN . '.stages';
    }
}
