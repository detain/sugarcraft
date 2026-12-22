<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Which words of a saved workflow are not the user's who saved it but those of
 * the agent that starts it: the values it hands over as context.
 *
 * A saved workflow keeps the lists its file declares, also for an agent that
 * is limited to less, because the user wrote what it does. Where the file takes
 * the command itself, or all that an agent is told, from the context, the user
 * wrote nothing of it, and {@see CallPlanLimits} holds that one stage to the
 * lists of the agent whose words they are.
 *
 * What a command makes of such words is still theirs: `basename {{file}}` hands
 * on what the file name says. So is what an included workflow answers that was
 * given some. What an agent answers is the workflow's own, since the user wrote
 * what it is asked. That is the rule also for an agent that is told nothing but
 * the caller's words: it is held to the caller's lists itself, and what it
 * answers is taken for the workflow's own.
 */
final readonly class CallerWords
{
    /**
     * @param list<string> $names whose values are the caller's in the whole workflow: context keys, and stages
     * @param array<string, list<string>> $inside the steps of a stage that are his in it only
     * @param array<string, list<string>> $after by stage, the steps whose `{{prevResult}}` is his
     * @param list<string> $given the stages whose items are his
     * @param list<string> $quoting what holds words of his among others: those stages, since their rows are named by the items
     */
    private function __construct(private array $names, private array $inside = [], private array $after = [], private array $given = [], private array $quoting = []) {}

    /** @param list<string> $keys the context keys the caller gave */
    public static function in(Workflow $workflow, array $keys): self
    {
        // A failure names the item or the line it failed at.
        $words = new self($keys, quoting: $keys === [] ? [] : ['run.error']);
        // Again until nothing is added: a stage reads those before it, and a
        // stage with rounds what its own later steps said in the last one.
        do {
            $known = $words;
            foreach ($workflow->stages as $stage) {
                $words = is_array($stage) ? $words->with($stage) : $words;
            }
        } while ($words != $known);

        return $words;
    }

    /**
     * These words and what $stage makes of them.
     *
     * @param array<array-key, mixed> $stage
     */
    private function with(array $stage): self
    {
        $name = (string) ($stage['name'] ?? '');
        [$names, $inside, $after, $given, $quoting] = [$this->names, $this->inside[$name] ?? [], [], $this->given, $this->quoting];
        if ($this->fillsCommand($stage, $name) || (\array_key_exists('uses', $stage) && $this->handedOn(is_array($stage['with'] ?? null) ? $stage['with'] : [], $name) !== [])) {
            $names[] = $name;
        }
        if ($this->givesItems($stage['from'] ?? null)) {
            $given[] = $name;
            $quoting[] = $name;
        }
        $previous = false;
        foreach (is_array($stage['steps'] ?? null) ? $stage['steps'] : [] as $step) {
            if (!is_array($step)) {
                continue;
            }
            $stepName = (string) ($step['name'] ?? '');
            if ($previous) {
                $after[] = $stepName;
            }
            $filled = $this->fillsCommand($step, $name, $stepName);
            if ($filled) {
                $inside[] = $stepName;
                $names[] = $name; // the rows of a map hold what its steps said
            }
            // A step that is skipped hands on what it was handed.
            $previous = $filled || ($previous && isset($step['when']));
        }

        [$insides, $afters] = [$this->inside, $this->after];
        $insides[$name] = self::once($inside);
        $afters[$name] = $after;

        return new self(self::once($names), $insides, $afters, self::once($given), self::once($quoting));
    }

    /**
     * Whether the caller's words stand anywhere in the command $node.
     *
     * @param array<array-key, mixed> $node a stage or a step of a map
     */
    private function fillsCommand(array $node, string $stage, ?string $step = null): bool
    {
        if (($node['type'] ?? null) !== 'command') {
            return false;
        }
        $words = array_filter([...(is_array($node['command'] ?? null) ? $node['command'] : []), $node['cwd'] ?? null], is_string(...));

        return $this->tells(implode(' ', $words), $stage, $step);
    }

    /** Whether the items `from:` $from names are the caller's: a list of his, or files he named. */
    private function givesItems(mixed $from): bool
    {
        if (!is_array($from)) {
            return false;
        }
        $given = \in_array($from['context'] ?? null, $this->names, true) || \in_array($from['stage'] ?? null, $this->names, true);
        array_walk_recursive($from, function (mixed $part) use (&$given): void {
            $given = $given || (is_string($part) && $this->fill($part, ''));
        });

        return $given;
    }

    /**
     * Whether a token of $text, written in $stage, is filled in with what the caller handed over.
     *
     * @param ?string $step the step of a map $text stands in, null when that is not known or it stands in none
     * @param list<string> $joined the stages that `{{input}}` in it is made of
     */
    public function fill(string $text, string $stage, ?string $step = null, array $joined = []): bool
    {
        return self::reads($text, [
            ...$this->names,
            ...$this->inside[$stage] ?? [],
            ...array_keys(array_filter(FilledNames::OF, fn (string $holds): bool => $this->hold($holds, $stage, $step, $joined))),
        ]);
    }

    /**
     * Whether what the engine fills in there is the caller's.
     *
     * @param FilledNames::HOLDS_* $holds
     * @param list<string> $joined
     */
    private function hold(string $holds, string $stage, ?string $step, array $joined): bool
    {
        $after = $this->after[$stage] ?? [];

        // No default: whoever adds a kind of name says here whose it is.
        return match ($holds) {
            FilledNames::HOLDS_ITEM => \in_array($stage, $this->given, true),
            FilledNames::HOLDS_ROUNDS => \in_array($stage, $this->names, true),
            FilledNames::HOLDS_STEP => $step === null ? $after !== [] : \in_array($step, $after, true),
            FilledNames::HOLDS_JOIN => array_intersect($joined, $this->names) !== [],
            // An error is among those that only quote him.
            FilledNames::HOLDS_ANSWERS, FilledNames::HOLDS_FILE, FilledNames::HOLDS_NUMBER, FilledNames::HOLDS_RUN => false,
        };
    }

    /** {@see fill()}, also where the caller's words are only some of those that are filled in. */
    private function tells(string $text, string $stage, ?string $step): bool
    {
        return $this->fill($text, $stage, $step)
            || self::reads($text, [...$this->quoting, ...(\in_array($stage, $this->quoting, true) ? array_keys(FilledNames::OF, FilledNames::HOLDS_ROUNDS, true) : [])]);
    }

    /** @param list<string> $names */
    private static function reads(string $text, array $names): bool
    {
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $text, $tokens);
        foreach ($tokens[1] as $token) {
            foreach ($names as $name) {
                if (preg_match('/^' . preg_quote($name, '/') . '(?:[.\/]|$)/D', $token) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function once(array $names): array
    {
        return array_values(array_unique($names));
    }

    /**
     * Whether $prompt says nothing but what the caller handed over.
     *
     * @param list<string> $joined the stages that `{{input}}` in it is made of
     */
    public function areAll(string $prompt, string $stage, array $joined = []): bool
    {
        return $this->fill($prompt, $stage, joined: $joined)
            && preg_match('/[\p{L}\p{N}]/u', (string) preg_replace('/\{\{[^{}]*\}\}/', '', $prompt)) !== 1;
    }

    /**
     * Whether the caller's words say anything of what $argv runs, as far as can
     * be told: they do unless each stands where {@see CommandData} knows a
     * word for data. The directory is his as well when a script is looked up in it.
     *
     * @param list<string> $argv as the file has it
     * @param ?string $cwd as the file has it
     * @param ?string $root the project's directory
     * @param ?list<string> $filled the words as they are run, once that is known
     * @param ?string $step the step of a map it is, or null
     */
    public function command(array $argv, string $stage, ?string $cwd = null, ?string $root = null, ?array $filled = null, ?string $step = null): bool
    {
        if ($cwd !== null && $this->tells($cwd, $stage, $step) && !CommandData::anywhere($argv[0] ?? '')) {
            return true;
        }
        foreach ($argv as $at => $word) {
            if ($this->tells($word, $stage, $step) && !CommandData::isData($argv, $at, $root, $cwd, $filled)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The keys of an included workflow whose value the caller filled in.
     *
     * @param array<array-key, mixed> $with
     * @return list<string>
     */
    public function handedOn(array $with, string $stage): array
    {
        $keys = [];
        foreach ($with as $key => $value) {
            $parts = [$value];
            array_walk_recursive($parts, function (mixed $part) use ($key, $stage, &$keys): void {
                if (is_string($part) && $this->tells($part, $stage, null)) {
                    $keys[(string) $key] = true;
                }
            });
        }

        return array_map('strval', array_keys($keys));
    }
}
