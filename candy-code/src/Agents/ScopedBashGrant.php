<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Permissions\ShellAssignments;
use SugarCraft\Code\Permissions\ShellCompound;
use SugarCraft\Code\Permissions\ShellWords;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\Tool;

/**
 * What an agent whose grant scopes Bash (`Bash(git log *)`, `Bash(php -l *)`)
 * may run, and how to tell it so.
 *
 * A line is covered when EVERY command it joins with `|`, `&&`, `||`, `;` or a
 * newline is covered on its own: by one of the declared patterns, or — when
 * the agent may also read any file (an unscoped `Read` and nothing denying
 * reads) — because it only reads inside the project (user decision
 * 2026-12-21). An agent that can `Read` and `Grep` gains no reach from `cat`
 * and `grep`; one without `Read` keeps exactly its patterns, and so does one
 * imported from a file that refuses every other command by name
 * ({@see AgentPreset::$bashPatternsOnly}).
 *
 * "Only reads" is {@see ReadOnlyCommands::autoAllows()}, the judgement the
 * session itself auto-allows by, and the walk over the parts is
 * {@see SessionPermissionMemo::coversBySegments()}: no second command list and
 * no second parser. Both fail closed — a line they cannot parse, a
 * substitution, a file redirection or an unknown command is not covered.
 *
 * This only answers "did the agent ask for this capability": its denylist is
 * checked before it, and the session's hooks and permission gate after it
 * ({@see AgentManager::grantRefusalFor()}).
 */
final class ScopedBashGrant
{
    /** What may join the commands of a covered line. Not `&`: a background job outlives the judgement. */
    private const JOINERS = ['|', '&&', '||', ';', "\n"];

    /**
     * Builtins that change the shell the rest of the line runs in. After one
     * that only a declared pattern covers (`Bash(cd *)`, `Bash(export *)`), a
     * later `cat x` is no longer the in-project read it looks like.
     */
    private const SHELL_STATE = [
        'cd', 'pushd', 'popd', 'export', 'declare', 'typeset', 'readonly', 'local', 'unset', 'alias', 'unalias',
        'set', 'shopt', 'enable', 'hash', 'builtin', 'command', 'eval', 'exec', 'source', '.', 'trap',
    ];

    /** Words that open a compound statement's part in front of its command. */
    private const LEADING_KEYWORDS = ['do', 'then', 'else', 'elif', 'if', 'while', 'until', 'time', '!', '{'];

    /** The most of one command a refusal quotes. */
    private const QUOTED_COMMAND_CELLS = 120;

    /**
     * @param list<PermissionRule> $rules the declared `Bash(...)` patterns
     */
    private function __construct(
        private readonly array $rules,
        private readonly bool $coversReads,
    ) {}

    /**
     * The scoped grant in an agent's lists, or null when they do not scope
     * Bash: it is not declared, or it is declared without a pattern as well.
     *
     * @param array<array-key, mixed> $declarations validated `tools` entries
     * @param array<array-key, mixed> $denials      validated `disallowedTools` entries
     * @param bool $patternsOnly {@see AgentPreset::$bashPatternsOnly}: no cover for read-only commands
     */
    public static function from(array $declarations, array $denials, bool $patternsOnly = false): ?self
    {
        $rules = [];
        $reads = false;
        foreach ($declarations as $declaration) {
            $rule = new PermissionRule((string) $declaration, PermissionAction::Allow);
            $scoped = $rule->argumentPattern() !== null;
            if (PermissionRule::matchesToolName($rule->toolNamePattern(), 'Bash')) {
                if (!$scoped) {
                    return null;
                }
                $rules[] = $rule;
            }
            $reads = $reads || (!$scoped && PermissionRule::matchesToolName($rule->toolNamePattern(), 'Read'));
        }
        if ($rules === []) {
            return null;
        }

        // A preset that denies any reading (`Read(secrets/*)`, `Grep`) must
        // not get it back through `cat`: Bash calls are never matched against
        // those rules, so the read-only cover goes as a whole.
        foreach ($denials as $denial) {
            $name = (new PermissionRule((string) $denial, PermissionAction::Deny))->toolNamePattern();
            if (PermissionRule::matchesToolName($name, 'Read') || PermissionRule::matchesToolName($name, 'Grep')) {
                $reads = false;
            }
        }

        return new self($rules, $reads && !$patternsOnly);
    }

    /** Whether read-only commands are covered: the grant allows it and the user's setting is on. */
    public function coversReads(): bool
    {
        return $this->coversReads && ReadOnlyCommands::autoAllowEnabled();
    }

    /**
     * Whether a `tools` list scopes Bash and leaves reading out.
     *
     * @param array<array-key, mixed> $declarations validated `tools` entries
     */
    public static function isWithoutReads(array $declarations): bool
    {
        return self::from($declarations, [])?->coversReads === false;
    }

    public function covers(string $command, ?string $projectRoot): bool
    {
        $call = new ToolCall('Bash', ['command' => $command]);
        // Judged on the whole line: a second command that needs the option
        // refuses the line, and the refusal asks for separate calls.
        $rules = array_values(array_filter($this->rules, static fn (PermissionRule $rule): bool => !GitPatternLimit::exceeds($rule, $call)));
        foreach ($rules as $rule) {
            if ($rule->matches($call, true, $projectRoot)) {
                return true;
            }
        }

        $reads = strlen($command) <= PermissionGate::MAX_REASONED_COMMAND_BYTES
            && $this->coversReads()
            && !self::changesTheShell($command, $projectRoot);

        return ($reads && ReadOnlyCommands::autoAllows($command, $projectRoot))
            || SessionPermissionMemo::coversBySegments($rules, $call, $projectRoot, $reads, self::JOINERS);
    }

    /**
     * Why {@see covers()} refused $command, naming the first part that is not
     * covered, and what would be — for the model, which rewrites the call.
     */
    public function refusal(string $command, ?string $projectRoot): string
    {
        return $this->uncoveredPart($command, $projectRoot) . '. Every command in a pipe or chain must '
            . ($this->coversReads()
                ? 'match one of those Bash patterns or only read files inside the project (cat, ls, grep, head, git log and the like)'
                : 'match one of those Bash patterns')
            . '; run the allowed parts as their own calls';
    }

    /**
     * The lines a run's system prompt carries about its Bash tool, or null
     * when neither list scopes Bash or the run has no Bash. A tool schema has
     * no field for "git commands only", so without this the agent learns its
     * grant one refusal at a time.
     *
     * @param list<Tool> $tools the run's roster
     * @param ?Agent $starter the agent whose lists bind as well, when there is one
     */
    public static function promptNote(Agent $agent, array $tools, ?Agent $starter = null): ?string
    {
        if ($starter !== null) {
            $own = self::promptNote($agent, $tools);
            $theirs = self::promptNote($starter, $tools);
            if ($theirs === null || $theirs === $own) {
                return $own;
            }

            return ltrim($own . "\n") . sprintf('The limits of agent "%s", which started you, hold as well: ', $starter->name) . $theirs;
        }

        if (!in_array('Bash', array_map(static fn (Tool $tool): string => $tool->name(), $tools), true)) {
            return null;
        }

        $lines = [];
        $grant = self::from($agent->tools, $agent->disallowedTools, $agent->bashPatternsOnly);
        if ($grant !== null) {
            $lines[] = 'Your Bash tool runs only these commands: ' . self::patternList($grant->rules) . '.';
            if ($grant->coversReads()) {
                $lines[] = 'It also runs commands that only read files inside the project: '
                    . ReadOnlyCommands::autoAllowSummary() . '.';
            }
            $lines[] = 'Every command joined by |, &&, ||, ; or a newline must be allowed on its own.'
                . ' Writing a file with > or tee, $(...), backticks and a background & are refused.'
                . ($grant->coversReads() ? '' : ' Use your other tools, not Bash, to read and search files.');
        }

        $denied = [];
        foreach ($agent->disallowedTools as $denial) {
            $rule = new PermissionRule((string) $denial, PermissionAction::Deny);
            if ($rule->argumentPattern() !== null && PermissionRule::matchesToolName($rule->toolNamePattern(), 'Bash')) {
                $denied[] = $rule;
            }
        }
        if ($denied !== []) {
            $lines[] = 'Your Bash tool refuses any line that contains one of these commands: ' . self::patternList($denied) . '.';
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /** @param list<PermissionRule> $rules */
    private static function patternList(array $rules): string
    {
        return implode(', ', array_map(static fn (PermissionRule $rule): string => '`' . $rule->argumentPattern() . '`', $rules));
    }

    /** Whether a command only a declared pattern can cover changes the shell for the commands after it. */
    private static function changesTheShell(string $command, ?string $projectRoot): bool
    {
        $parsed = ShellWords::parse($command);
        foreach ($parsed->commands as $index => $words) {
            $flags = $parsed->expandable[$index] ?? [];
            $dollars = $parsed->dollars[$index] ?? [];
            while ($words !== [] && in_array($words[0], self::LEADING_KEYWORDS, true)) {
                array_shift($words);
                array_shift($flags);
                array_shift($dollars);
            }
            $program = $words[0] ?? '';
            if (!in_array($program, self::SHELL_STATE, true) && preg_match('/^\w+(?:\[[^]]*\])?\+?=/', $program) !== 1
                && !ShellAssignments::reachesLaterCommands($words, $flags, $dollars, $parsed->sources[$index] ?? '')) {
                continue;
            }
            if (!ReadOnlyCommands::autoAllows(trim($parsed->sources[$index] ?? ''), $projectRoot)) {
                return true;
            }
        }

        return false;
    }

    private function uncoveredPart(string $command, ?string $projectRoot): string
    {
        $parsed = ShellWords::parse($command);
        if (!$parsed->complete) {
            return 'the command line does not parse';
        }
        foreach ([...$parsed->substitutions, ...$parsed->parameterExpansions] as $opener) {
            return sprintf('it uses `%s`, which can hide another command', $opener);
        }
        if (in_array('&', $parsed->operators, true)) {
            return 'it starts a background job with `&`';
        }

        $items = ShellCompound::parse($parsed);
        $parts = $items !== null && ShellCompound::hasCompound($items)
            ? array_column(ShellCompound::simpleCommands($items), 'source')
            : $parsed->sources;
        foreach ($parts as $index => $part) {
            $part = trim((string) $part);
            if ($part === '' || $this->covers($part, $projectRoot)) {
                continue;
            }
            foreach (ShellWords::parse($part)->redirections as $redirection) {
                if (!ShellWords::isInertRedirection($redirection)) {
                    return sprintf('"%s" redirects with `%s`', self::quoted($part), $redirection['op']);
                }
            }

            $options = GitPatternLimit::optionsIn($part);
            if ($options !== []) {
                return sprintf(
                    '"%s" has, or may expand to, %s, which writes a file or runs another program and which no pattern names (put file names after `--`)',
                    self::quoted($part),
                    implode(' or ', $options),
                );
            }

            return sprintf('"%s" is not allowed', self::quoted($part));
        }

        return 'the way the line combines its commands is not allowed';
    }

    private static function quoted(string $part): string
    {
        return \SugarCraft\Core\Util\Width::clipCells(trim((string) preg_replace('/\s+/', ' ', $part)), self::QUOTED_COMMAND_CELLS);
    }
}
