<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Internal;

use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\OptionKind;
use SugarCraft\Cli\ParseOptions;
use SugarCraft\Cli\ParsedArgs;
use SugarCraft\Cli\UsageError;
use SugarCraft\Cli\UsageErrorKind;
use SugarCraft\Cli\ValueSource;
use SugarCraft\Cli\ValueType;

/**
 * The parse engine behind {@see CommandSpec::parse()}. Kept apart so the spec
 * stays a plain value object; the rules are documented there.
 *
 * @internal
 */
final class SpecParser
{
    private const TRUE_WORDS = ['1', 'true', 'yes', 'on'];
    private const FALSE_WORDS = ['0', 'false', 'no', 'off'];
    private const SWITCH_TRUE_WORDS = ['1', 'true', 'yes'];
    private const SWITCH_FALSE_WORDS = ['0', 'false', 'no'];

    /** @var list<UsageError> errors kept by a collect-errors parse */
    private array $errors = [];

    /**
     * Every recorded occurrence under kept spellings, in argv order. The long
     * name rides along because one spelling can name two options: a
     * non-persistent ancestor's `-n` before the subcommand, the leaf's after.
     *
     * @var list<array{0: string, 1: string, 2: mixed}>  [typed spelling, long name, value]
     */
    private array $spelled = [];

    /** @var array<string, true> long names whose argv occurrence failed or was skipped as a missing value's stand-in */
    private array $failed = [];

    /** @var array<string, string> long name => the spelling argv first typed */
    private array $firstSpelling = [];

    /** @var list<array{index: int, name: string, token: string}> every accepted option occurrence, in argv order */
    private array $optionPositions = [];

    /** @var array<string, int> long name => argv index of the token of its first accepted occurrence */
    private array $firstToken = [];

    private function __construct(private readonly ParseOptions $mode) {}

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    public static function parse(CommandSpec $root, array $argv, array $env, ?ParseOptions $mode = null): ParsedArgs|UsageError
    {
        // Validate every command path up front, so a malformed spec throws
        // whatever argv says instead of only once argv parses cleanly.
        self::assertTree([$root]);

        return (new self($mode ?? ParseOptions::new()))->run($root, $argv, $env);
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private function run(CommandSpec $root, array $argv, array $env): ParsedArgs|UsageError
    {
        /** @var list<CommandSpec> $path */
        $path = [$root];
        $names = [$root->name()];
        [$long, $short] = self::visible($path);

        /** @var array<string, list<mixed>> $given  long name => converted argv values (a flag records true) */
        $given = [];
        /** @var array<string, int> $firstSeen  long name => argv index of first occurrence */
        $firstSeen = [];
        $arguments = [];
        /** @var list<int> $positions  argv index of each entry of $arguments */
        $positions = [];
        /** @var list<int> $verbPositions  argv index of each subcommand on $path after the root */
        $verbPositions = [];
        // Verbs anywhere: the positionals typed before a verb belong to the
        // command they follow, so each command on the path counts its own
        // against its own limits. $owned[k] is $path[k]'s count; the leaf
        // owns the arguments from $leafStart on.
        /** @var list<int> $owned */
        $owned = [];
        $leafStart = 0;
        $endOfOptions = false;
        $count = count($argv);

        for ($i = 0; $i < $count; $i++) {
            $token = $argv[$i];
            if ($endOfOptions) {
                $arguments[] = $token;
                $positions[] = $i;
                continue;
            }
            if ($token === '--') {
                $endOfOptions = true;
                continue;
            }
            if ($token === '-' && $this->mode->loneDashUnknown()) {
                $stop = $this->fail($this->unknownOption('-', null, $token, $names, null, $i));
                if ($stop !== null) {
                    return $stop;
                }
                continue;
            }

            if (str_starts_with($token, '--')) {
                $eq = strpos($token, '=');
                $name = $eq === false ? substr($token, 2) : substr($token, 2, $eq - 2);
                $inline = $eq === false ? null : substr($token, $eq + 1);
                $spelling = '--' . $name;
                $option = $long[$name] ?? null;
                if ($option === null) {
                    $suggestion = Suggest::closest($name, array_keys($long));
                    $stop = $this->fail($this->unknownOption('--' . $name, $suggestion === null ? null : '--' . $suggestion, $token, $names, $spelling, $i));
                    if ($stop !== null) {
                        return $stop;
                    }
                    continue;
                }
                if (!$option->takesValue()) {
                    $value = true;
                    if ($inline !== null) {
                        $value = $option->switchValues() ? self::switchWord($inline) : null;
                        if ($value === null) {
                            $this->failed[$option->name()] = true;
                            $stop = $this->fail($option->switchValues()
                                ? $this->invalid($option, $inline, 'one of ' . implode(', ', [...self::SWITCH_TRUE_WORDS, ...self::SWITCH_FALSE_WORDS]), null, $names, $spelling, $i)
                                : $this->error(UsageErrorKind::UnexpectedValue, [
                                    'option' => $option->display(),
                                    'value' => $inline,
                                ], $names, $option->name(), $spelling, $i));
                            if ($stop !== null) {
                                return $stop;
                            }
                            continue;
                        }
                    }
                    $this->record($given, $firstSeen, $option, $value, $i, $spelling, $token);
                    continue;
                }
                $at = $i;
                $taken = $this->takeValue($option, $inline, $argv, $i, $names, $spelling, $long, $short);
                if ($taken instanceof UsageError) {
                    return $taken;
                }
                if ($taken !== null) {
                    $this->record($given, $firstSeen, $option, $taken[0], $i, $spelling, $token, $at);
                }
                continue;
            }

            if (
                strlen($token) > 1
                && $token[0] === '-'
                && ($this->mode->dashValuesAsOptions() || !(is_numeric($token) && !isset($short[$token[1]])))
            ) {
                if ($this->mode->shortGroupingOff()) {
                    // `-x` names a short option and is never split into a
                    // group; only a value option takes the rest of the token
                    // as its attached value (`-mgpt`, `-m=gpt`).
                    // Attached short values off: no value rides in the
                    // token, so anything past `-x` makes it unknown.
                    $option = $short[$token[1]] ?? null;
                    if ($option !== null && $this->flagGivenEqualsValue($option, $token, 2)) {
                        $stop = $this->fail($this->unexpectedShortValue($option, $token, 2, $names, $i));
                        if ($stop !== null) {
                            return $stop;
                        }
                        continue;
                    }
                    if ($option !== null && strlen($token) > 2 && (!$option->takesValue() || $this->mode->attachedShortValuesOff())) {
                        $option = null;
                    }
                    if ($option === null) {
                        $stop = $this->fail($this->unknownOption($token, null, $token, $names, $token, $i));
                        if ($stop !== null) {
                            return $stop;
                        }
                        continue;
                    }
                    if (!$option->takesValue()) {
                        $this->record($given, $firstSeen, $option, true, $i, $token, $token);
                        continue;
                    }
                    $spelling = substr($token, 0, 2);
                    $rest = substr($token, 2);
                    $raw = $rest === '' ? null : ($rest[0] === '=' ? substr($rest, 1) : $rest);
                    $at = $i;
                    $taken = $this->takeValue($option, $raw, $argv, $i, $names, $spelling, $long, $short);
                    if ($taken instanceof UsageError) {
                        return $taken;
                    }
                    if ($taken !== null) {
                        $this->record($given, $firstSeen, $option, $taken[0], $i, $spelling, $token, $at);
                    }
                    continue;
                }

                $cluster = substr($token, 1);
                // Attached short values off: a value option the group does
                // not end with would take the rest as its value, so the
                // whole token is one unknown option, judged before any of
                // its letters is recorded.
                if ($this->mode->attachedShortValuesOff() && self::attachesShortValue($cluster, $short)) {
                    $stop = $this->fail($this->unknownOption($token, null, $token, $names, $token, $i));
                    if ($stop !== null) {
                        return $stop;
                    }
                    continue;
                }
                $length = strlen($cluster);
                for ($j = 0; $j < $length; $j++) {
                    $char = $cluster[$j];
                    $spelling = '-' . $char;
                    $option = $short[$char] ?? null;
                    if ($option === null) {
                        $stop = $this->fail($this->unknownOption($spelling, null, $token, $names, $spelling, $i));
                        if ($stop !== null) {
                            return $stop;
                        }
                        // Only a collecting parse gets here: it judges the
                        // rest of the group too, so every unknown letter of
                        // `-xz` is reported, not just the first.
                        continue;
                    }
                    if ($this->flagGivenEqualsValue($option, $token, $j + 2)) {
                        // The rest of the token is the flag's value, so it
                        // ends the group like a value option's would.
                        $stop = $this->fail($this->unexpectedShortValue($option, $token, $j + 2, $names, $i));
                        if ($stop !== null) {
                            return $stop;
                        }
                        break;
                    }
                    if (!$option->takesValue()) {
                        $this->record($given, $firstSeen, $option, true, $i, $spelling, $token);
                        continue;
                    }
                    // A value option ends the cluster: the rest of it is the
                    // value (`-mgpt`, `-m=gpt`), else the next token is.
                    $rest = substr($cluster, $j + 1);
                    $raw = $rest === '' ? null : ($rest[0] === '=' ? substr($rest, 1) : $rest);
                    $at = $i;
                    $taken = $this->takeValue($option, $raw, $argv, $i, $names, $spelling, $long, $short);
                    if ($taken instanceof UsageError) {
                        return $taken;
                    }
                    if ($taken !== null) {
                        $this->record($given, $firstSeen, $option, $taken[0], $i, $spelling, $token, $at);
                    }
                    break;
                }
                continue;
            }

            $current = $path[count($path) - 1];
            if (($arguments === [] || $this->mode->verbsAnywhere()) && $current->subcommands() !== []) {
                $sub = $current->subcommand($token);
                if ($sub !== null) {
                    $verbPositions[] = $i;
                    $owned[] = count($arguments) - $leafStart;
                    $leafStart = count($arguments);
                    $path[] = $sub;
                    $names[] = $sub->name();
                    [$long, $short] = self::visible($path);
                    continue;
                }
                if ($current->effectiveMaxArguments() === 0) {
                    $stop = $this->fail($this->error(UsageErrorKind::UnknownCommand, [
                        'command' => implode(' ', $names),
                        'given' => $token,
                        'suggestion' => Suggest::closest($token, array_keys($current->subcommands())),
                    ], $names, null, null, $i));
                    if ($stop !== null) {
                        return $stop;
                    }
                    continue;
                }
            }
            $arguments[] = $token;
            $positions[] = $i;
        }

        return $this->resolve($path, $names, $given, $firstSeen, $arguments, $positions, $verbPositions, $owned, $leafStart, $env);
    }

    /**
     * The value of a value option: `$raw` when argv attached one, else the
     * next token, which `$i` then moves past.
     *
     * @param list<string> $argv
     * @param list<string> $names
     * @param array<string, Option> $long  the options visible here, by long name
     * @param array<string, Option> $short  the options visible here, by short char
     * @return array{0: mixed}|UsageError|null  [value] when it parsed; the
     *         error to stop the parse with; null when an error was collected
     */
    private function takeValue(Option $option, ?string $raw, array $argv, int &$i, array $names, string $spelling, array $long, array $short): array|UsageError|null
    {
        // Every error points at the option's own token, even once `$i` has
        // moved past it to the value or the value's stand-in.
        $at = $i;
        if ($raw === null) {
            $next = $argv[$i + 1] ?? null;
            if ($next === null || $this->looksLikeOption($next)) {
                if ($option->optionalValue()) {
                    return [null];
                }
                $params = ['option' => $option->display()];
                if ($this->mode->typedErrors()) {
                    $params['next'] = $next;
                }
                // The option-shaped token stood where the value belonged, so
                // a collecting parse takes it as the value's stand-in and
                // moves on, unless it is told to judge that token too.
                // A bare `--` is never skipped: it still ends the options.
                if ($next !== null && $next !== '--' && $this->mode->collectErrors() && !$this->mode->continueAfterMissingValue()) {
                    $i++;
                    $this->markStandIn($next, $long, $short);
                }
                $this->failed[$option->name()] = true;
                return $this->fail($this->error(UsageErrorKind::MissingValue, $params, $names, $option->name(), $spelling, $at));
            }
            $raw = $argv[++$i];
        }
        if ($raw === '' && $option->nonEmpty()) {
            $this->failed[$option->name()] = true;
            return $this->fail($this->error(UsageErrorKind::EmptyValue, [
                'option' => $option->display(),
            ], $names, $option->name(), $spelling, $at));
        }
        $value = $this->convert($option, $raw, null, $names, $spelling, $at);
        if ($value instanceof UsageError) {
            $this->failed[$option->name()] = true;
            return $this->fail($value);
        }
        return [$value];
    }

    /**
     * @param list<CommandSpec> $path
     * @param list<string> $names
     * @param array<string, list<mixed>> $given
     * @param array<string, int> $firstSeen
     * @param list<string> $arguments
     * @param list<int> $positions  argv index of each entry of $arguments
     * @param list<int> $verbPositions  argv index of each subcommand on $path after the root
     * @param list<int> $owned  the positional count of each command before the leaf
     * @param int $leafStart  the index in $arguments where the leaf's own begin
     * @param array<string, string> $env
     */
    private function resolve(
        array $path,
        array $names,
        array $given,
        array $firstSeen,
        array $arguments,
        array $positions,
        array $verbPositions,
        array $owned,
        int $leafStart,
        array $env,
    ): ParsedArgs|UsageError {
        $options = self::pathOptions($path);
        self::assertRules($path, $options);
        // The leaf's parse: its own options plus persistent ancestors, as
        // only withPersistent() options carry into a subcommand. A
        // non-persistent ancestor option argv typed at its own command's
        // level takes no part in it: it silences no env fallback, triggers
        // no requires() and counts toward no conflict at the subcommand. It
        // can only meet a requirement a leaf-parse option triggers.
        [$leafOptions] = self::visible($path);

        // A flag argv switched off (`--json=no`, Option::withSwitchValues())
        // is still given, but it is off: it triggers no requires(), meets no
        // requirement, joins no conflict and silences no partner's variable.
        $switchedOff = [];
        foreach ($given as $name => $occurrences) {
            $option = $options[$name];
            if (!$option->takesValue() && ($option->repeatable()
                ? !in_array(true, $occurrences, true)
                : $occurrences[count($occurrences) - 1] === false)) {
                $switchedOff[$name] = true;
            }
        }

        $suppressed = [];
        foreach ($path as $spec) {
            foreach ($spec->conflictSets() as $set) {
                if (array_intersect($set, array_keys(array_diff_key(array_intersect_key($given, $leafOptions), $switchedOff))) !== []) {
                    foreach ($set as $member) {
                        $suppressed[$member] = true;
                    }
                }
            }
        }

        $values = [];
        $sources = [];
        foreach ($options as $name => $option) {
            if (isset($given[$name])) {
                $sources[$name] = ValueSource::Argv;
                if (!isset($leafOptions[$name])) {
                    continue;
                }
                $occurrences = $given[$name];
                // A flag's occurrence is true, or false from a switch word
                // (Option::withSwitchValues()): the last one decides, and a
                // repeatable flag counts the true ones.
                $values[$name] = match (true) {
                    !$option->takesValue() && $option->repeatable() => count(array_filter($occurrences, static fn (mixed $on): bool => $on === true)),
                    !$option->takesValue() => $occurrences[count($occurrences) - 1],
                    $option->repeatable() => $occurrences,
                    default => $occurrences[count($occurrences) - 1],
                };
                continue;
            }

            // Not part of the subcommand's parse: no value key, so ParsedArgs
            // rejects the name like any other undeclared one.
            if (!isset($leafOptions[$name])) {
                continue;
            }

            $envName = $option->env();
            $raw = $envName === null || isset($suppressed[$name]) ? null : ($env[$envName] ?? null);
            if (is_string($raw) && $raw !== '') {
                $value = $this->convertEnv($option, $raw, $envName, $names);
                if ($value instanceof UsageError) {
                    // The variable is set: its own error says what is wrong,
                    // so the option is not also reported missing.
                    $this->failed[$name] = true;
                    $stop = $this->fail($value);
                    if ($stop !== null) {
                        return $stop;
                    }
                    $values[$name] = self::emptyValue($option);
                    continue;
                }
                if ($value === null) {
                    // A falsy flag variable switches the flag off over its
                    // default; it reports no source, so the rules ignore it.
                    $values[$name] = $option->repeatable() ? 0 : false;
                    continue;
                }
                $values[$name] = $value;
                $sources[$name] = ValueSource::Env;
                continue;
            }

            if ($option->default() !== null) {
                $default = $option->default();
                // A repeatable option keeps the shape argv gives it: a value
                // option's scalar default is wrapped in a list, and a flag's
                // bool default becomes a count (true is 1, false is 0).
                $values[$name] = match (true) {
                    $option->takesValue() && $option->repeatable() && !is_array($default) => [$default],
                    !$option->takesValue() && $option->repeatable() && is_bool($default) => (int) $default,
                    default => $default,
                };
                $sources[$name] = ValueSource::Default;
                continue;
            }
            $values[$name] = self::emptyValue($option);
        }

        $present = static fn (string $name): bool => ($sources[$name] ?? null) === ValueSource::Argv
            || ($sources[$name] ?? null) === ValueSource::Env;
        // What the rules see: given and not switched off.
        $on = static fn (string $name): bool => $present($name) && !isset($switchedOff[$name]);
        // The variable an option's value came from, so a rule error can name
        // it: the user typed neither option when both came from the env.
        $envSource = static fn (string $name): ?string => ($sources[$name] ?? null) === ValueSource::Env
            ? $options[$name]->env()
            : null;

        // A non-persistent ancestor option outside the leaf's parse can
        // still meet a requirement a leaf-parse option triggers: a variable
        // its command would accept counts as given, though the value stays
        // out of the subcommand's parse. Otherwise the error would name an
        // option the environment already supplies. A variable that fails
        // conversion comes back as the InvalidValue the ancestor itself
        // would report.
        $suppliedAbove = function (string $name) use ($leafOptions, $given, $suppressed, $options, $env, $names): bool|UsageError {
            if (isset($leafOptions[$name]) || isset($given[$name]) || isset($suppressed[$name])) {
                return false;
            }
            $envName = $options[$name]->env();
            $raw = $envName === null ? '' : ($env[$envName] ?? '');
            if ($envName === null || $raw === '') {
                return false;
            }
            $value = $this->convertEnv($options[$name], $raw, $envName, $names);
            return $value instanceof UsageError ? $value : $value !== null;
        };

        foreach ($path as $spec) {
            foreach ($spec->conflictSets() as $set) {
                $hits = [];
                $hitEnv = [];
                foreach ($set as $member) {
                    // A member outside the leaf's parse is not part of the
                    // subcommand, so it cannot make the subcommand conflict.
                    if (isset($leafOptions[$member]) && $on($member)) {
                        $hits[] = $member;
                        $hitEnv[$member] = $envSource($member);
                    }
                }
                if (count($hits) < 2) {
                    continue;
                }
                usort($hits, static fn (string $a, string $b): int => ($firstSeen[$a] ?? PHP_INT_MAX) <=> ($firstSeen[$b] ?? PHP_INT_MAX));
                $stop = $this->fail($this->error(UsageErrorKind::ConflictingOptions, [
                    'option' => '--' . $hits[0],
                    'other' => '--' . $hits[1],
                    'env' => $hitEnv[$hits[0]],
                    'otherEnv' => $hitEnv[$hits[1]],
                ], $names, $hits[0], $this->firstSpelling[$hits[0]] ?? null, $this->firstToken[$hits[0]] ?? null));
                if ($stop !== null) {
                    return $stop;
                }
            }
        }

        // An option whose argv occurrence already failed was typed: its own
        // error says what is wrong, so it is not also reported missing.
        foreach ($leafOptions as $option) {
            if ($option->required() && !$present($option->name()) && !isset($this->failed[$option->name()])) {
                // A conflict set silenced this env variable: telling the user
                // to set it would be wrong, since it already is.
                $envName = $option->env();
                $silenced = $envName !== null && isset($suppressed[$option->name()]) && ($env[$envName] ?? '') !== '';
                $stop = $this->fail($this->error(UsageErrorKind::MissingOption, [
                    'option' => $option->display(),
                    'env' => $silenced ? null : $envName,
                ], $names, $option->name()));
                if ($stop !== null) {
                    return $stop;
                }
            }
        }

        foreach ($path as $spec) {
            foreach ($spec->requirements() as $name => $needs) {
                // An all-digit name comes back from the array key as an int.
                $name = (string) $name;
                // A trigger outside the leaf's parse is not part of the
                // subcommand, whether argv typed it before the subcommand or
                // its variable is set, so it enforces nothing there.
                if (!isset($leafOptions[$name]) || !$on($name)) {
                    continue;
                }
                $triggerEnv = $envSource($name);
                foreach ($needs as $need) {
                    if ($on($need) || isset($this->failed[$need])) {
                        continue;
                    }
                    $above = $suppliedAbove($need);
                    if ($above instanceof UsageError) {
                        $stop = $this->fail($above);
                        if ($stop !== null) {
                            return $stop;
                        }
                        continue;
                    }
                    if (!$above) {
                        $stop = $this->fail($this->error(UsageErrorKind::MissingRequirement, [
                            'option' => '--' . $name,
                            'requires' => '--' . $need,
                            'env' => $triggerEnv,
                        ], $names, $name, $this->firstSpelling[$name] ?? null, $this->firstToken[$name] ?? null));
                        if ($stop !== null) {
                            return $stop;
                        }
                    }
                }
            }
        }

        // A command before the verb takes only the positionals typed before
        // it, so only its maximum applies: its minimum is for a run that
        // stops at it, and with no positionals it was never asked for any.
        // Each level's positionals sit together in $arguments, so the error
        // points at the first one past the maximum.
        $levelStart = 0;
        foreach ($owned as $level => $ownCount) {
            $max = $path[$level]->effectiveMaxArguments();
            if ($max !== null && $ownCount > $max) {
                $levelNames = array_slice($names, 0, $level + 1);
                $stop = $this->fail($this->error(UsageErrorKind::TooManyArguments, [
                    'command' => implode(' ', $levelNames),
                    'max' => $max,
                    'given' => $ownCount,
                ], $levelNames, null, null, $positions[$levelStart + $max]));
                if ($stop !== null) {
                    return $stop;
                }
            }
            $levelStart += $ownCount;
        }

        $leaf = $path[count($path) - 1];
        $argumentCount = count($arguments) - $leafStart;
        if ($argumentCount < $leaf->minArguments()) {
            $stop = $this->fail($this->error(UsageErrorKind::TooFewArguments, [
                'command' => implode(' ', $names),
                'min' => $leaf->minArguments(),
                'given' => $argumentCount,
            ], $names));
            if ($stop !== null) {
                return $stop;
            }
        }
        $max = $leaf->effectiveMaxArguments();
        if ($max !== null && $argumentCount > $max) {
            $stop = $this->fail($this->error(UsageErrorKind::TooManyArguments, [
                'command' => implode(' ', $names),
                'max' => $max,
                'given' => $argumentCount,
            ], $names, null, null, $positions[$leafStart + $max]));
            if ($stop !== null) {
                return $stop;
            }
        }

        $parsed = ParsedArgs::new(
            $names,
            $values,
            array_intersect_key($sources, $leafOptions),
            $arguments,
            $this->leafSpellings($leafOptions),
            $positions,
            $verbPositions,
            $this->optionPositions,
        );
        return $this->errors === [] ? $parsed : UsageError::collected($this->errors, $parsed);
    }

    /**
     * The kept spellings of the options in the leaf's parse.
     *
     * @param array<array-key, Option> $leafOptions
     * @return array<array-key, list<mixed>>
     */
    private function leafSpellings(array $leafOptions): array
    {
        $spellings = [];
        foreach ($this->spelled as [$spelling, $name, $value]) {
            if (isset($leafOptions[$name])) {
                $spellings[$spelling][] = $value;
            }
        }
        return $spellings;
    }

    /**
     * Keep an error and go on when collecting errors; otherwise hand it back
     * as the parse's answer.
     */
    private function fail(UsageError $error): ?UsageError
    {
        if (!$this->mode->collectErrors()) {
            return $error;
        }
        $this->errors[] = $error;
        return null;
    }

    /** The bool a switch word stands for, or null for any other word. */
    private static function switchWord(string $raw): ?bool
    {
        $word = strtolower($raw);
        return match (true) {
            in_array($word, self::SWITCH_TRUE_WORDS, true) => true,
            in_array($word, self::SWITCH_FALSE_WORDS, true) => false,
            default => null,
        };
    }

    /**
     * Run the spec checks of {@see resolve()} and {@see visible()} for every
     * path in the command tree rooted at the end of `$path`.
     *
     * @param list<CommandSpec> $path
     */
    private static function assertTree(array $path): void
    {
        self::visible($path);
        self::assertRules($path, self::pathOptions($path));
        foreach ($path[count($path) - 1]->subcommands() as $sub) {
            self::assertTree([...$path, $sub]);
        }
    }

    /**
     * Records the options a skipped stand-in token names as typed: the user
     * did type them, so a required or requires() check must not report them
     * missing on top of the missing value the stand-in already caused.
     *
     * @param array<string, Option> $long
     * @param array<string, Option> $short
     */
    private function markStandIn(string $token, array $long, array $short): void
    {
        if (str_starts_with($token, '--')) {
            $eq = strpos($token, '=');
            $option = $long[$eq === false ? substr($token, 2) : substr($token, 2, $eq - 2)] ?? null;
            if ($option !== null) {
                $this->failed[$option->name()] = true;
            }
            return;
        }
        if ($this->mode->shortGroupingOff()) {
            $option = $short[$token[1]] ?? null;
            if ($option !== null && (strlen($token) === 2 || $this->flagGivenEqualsValue($option, $token, 2) || ($option->takesValue() && !$this->mode->attachedShortValuesOff()))) {
                $this->failed[$option->name()] = true;
            }
            return;
        }
        $cluster = substr($token, 1);
        // The parse would have read this whole token as one unknown option.
        if ($this->mode->attachedShortValuesOff() && self::attachesShortValue($cluster, $short)) {
            return;
        }
        // Read the group as the parse would have: past an unknown character,
        // through the first value option, whose value the rest would be.
        $length = strlen($cluster);
        for ($j = 0; $j < $length; $j++) {
            $option = $short[$cluster[$j]] ?? null;
            if ($option === null) {
                continue;
            }
            $this->failed[$option->name()] = true;
            if ($option->takesValue() || $this->flagGivenEqualsValue($option, $token, $j + 2)) {
                return;
            }
        }
    }

    /**
     * Whether, under short flag values unexpected, a short flag is given an
     * equals value: `$token[$at]` is the `=` right after its letter.
     */
    private function flagGivenEqualsValue(Option $option, string $token, int $at): bool
    {
        return $this->mode->shortFlagValuesUnexpected()
            && !$option->takesValue()
            && ($token[$at] ?? '') === '=';
    }

    /**
     * The unexpected-value error of a short flag given an equals value: the
     * value is the rest of the token after the `=` at `$token[$at]`.
     *
     * @param list<string> $names
     */
    private function unexpectedShortValue(Option $option, string $token, int $at, array $names, int $position): UsageError
    {
        $this->failed[$option->name()] = true;
        return $this->error(UsageErrorKind::UnexpectedValue, [
            'option' => $option->display(),
            'value' => substr($token, $at + 1),
        ], $names, $option->name(), '-' . $token[$at - 1], $position);
    }

    /**
     * Whether a short group carries an attached value: a value option in it
     * is followed by more of the token, which the default parse would take
     * as that option's value (`-mgpt`, `-m=gpt`, `-vmgpt`).
     *
     * @param array<string, Option> $short
     */
    private static function attachesShortValue(string $cluster, array $short): bool
    {
        $last = strlen($cluster) - 1;
        for ($j = 0; $j < $last; $j++) {
            $option = $short[$cluster[$j]] ?? null;
            if ($option !== null && $option->takesValue()) {
                return true;
            }
        }
        return false;
    }

    /**
     * An unknown-option error. Under raw unknown tokens its params also
     * carry `token`, the whole argv token the option came from as typed.
     *
     * @param list<string> $names
     */
    private function unknownOption(string $option, ?string $suggestion, string $token, array $names, ?string $spelling, int $position): UsageError
    {
        $params = ['option' => $option, 'suggestion' => $suggestion];
        if ($this->mode->rawUnknownTokens()) {
            $params['token'] = $token;
        }
        return $this->error(UsageErrorKind::UnknownOption, $params, $names, null, $spelling ?? $option, $position);
    }

    /**
     * Options recognized at the end of `$path`: the leaf's own, plus the
     * persistent options of every ancestor.
     *
     * @param list<CommandSpec> $path
     * @return array{0: array<string, Option>, 1: array<string, Option>}  [long, short]
     */
    private static function visible(array $path): array
    {
        $long = [];
        $short = [];
        $last = count($path) - 1;
        foreach ($path as $depth => $spec) {
            foreach ($spec->options() as $name => $option) {
                if ($depth !== $last && !$option->persistent()) {
                    continue;
                }
                if (isset($long[$name])) {
                    throw new \LogicException(sprintf('Option "--%s" is declared twice on the command path "%s".', $name, self::pathName($path)));
                }
                $long[$name] = $option;
                $char = $option->short();
                if ($char !== null) {
                    if (isset($short[$char])) {
                        throw new \LogicException(sprintf('Short option "-%s" is declared twice on the command path "%s".', $char, self::pathName($path)));
                    }
                    $short[$char] = $option;
                }
            }
        }
        return [$long, $short];
    }

    /**
     * Every option declared along the path, keyed by long name.
     *
     * @param list<CommandSpec> $path
     * @return array<string, Option>
     */
    private static function pathOptions(array $path): array
    {
        $options = [];
        foreach ($path as $spec) {
            foreach ($spec->options() as $name => $option) {
                if (isset($options[$name])) {
                    throw new \LogicException(sprintf('Option "--%s" is declared twice on the command path "%s".', $name, self::pathName($path)));
                }
                $options[$name] = $option;
            }
        }
        return $options;
    }

    /**
     * @param list<CommandSpec> $path
     * @param array<string, Option> $options
     */
    private static function assertRules(array $path, array $options): void
    {
        foreach ($path as $spec) {
            $named = array_merge(array_keys($spec->requirements()), ...array_values($spec->requirements()), ...$spec->conflictSets());
            foreach ($named as $name) {
                if (!isset($options[$name])) {
                    throw new \LogicException(sprintf('Rule on "%s" names undeclared option "--%s".', $spec->name(), $name));
                }
            }
            // The effective maximum: a command with subcommands and no
            // withMaxArguments() takes none, so any minimum is unsatisfiable.
            $max = $spec->effectiveMaxArguments();
            if ($max !== null && $spec->minArguments() > $max) {
                throw new \LogicException(sprintf(
                    '"%s" requires at least %d arguments but accepts at most %d.',
                    $spec->name(),
                    $spec->minArguments(),
                    $max,
                ));
            }
        }
    }

    /** The value of an option nothing supplied, in the shape argv would give it. */
    private static function emptyValue(Option $option): mixed
    {
        return match (true) {
            !$option->takesValue() && $option->repeatable() => 0,
            !$option->takesValue() => false,
            $option->repeatable() => [],
            default => null,
        };
    }

    /**
     * `$index` orders conflicts as it always has: for a value taken from the
     * next token it is that token's index. `$at`, where the option's own
     * token stood, is what the option positions and the errors report.
     *
     * @param array<string, list<mixed>> $given
     * @param array<string, int> $firstSeen
     */
    private function record(array &$given, array &$firstSeen, Option $option, mixed $value, int $index, string $spelling, string $token, ?int $at = null): void
    {
        $at ??= $index;
        $given[$option->name()][] = $value;
        $this->optionPositions[] = ['index' => $at, 'name' => $option->name(), 'token' => $token];
        $this->firstToken[$option->name()] ??= $at;
        $firstSeen[$option->name()] ??= $index;
        $this->firstSpelling[$option->name()] ??= $spelling;
        if ($this->mode->keptSpellings()) {
            $this->spelled[] = [$spelling, $option->name(), $value];
        }
    }

    /**
     * A token that cannot be a value: anything option-shaped except `-`
     * (stdin by convention) and, unless dash values count as options,
     * negative numbers. `--name=-x` passes a dash-leading value explicitly.
     */
    private function looksLikeOption(string $token): bool
    {
        return strlen($token) > 1 && $token[0] === '-' && ($this->mode->dashValuesAsOptions() || !is_numeric($token));
    }

    /**
     * @param list<string> $names
     */
    private function convert(Option $option, string $raw, ?string $env, array $names, ?string $spelling = null, ?int $position = null): mixed
    {
        $choices = $option->choices();
        if ($choices !== []) {
            if (!in_array($raw, $choices, true)) {
                return $this->error(UsageErrorKind::InvalidChoice, [
                    'option' => $option->display(),
                    'value' => $raw,
                    'choices' => $choices,
                    'suggestion' => Suggest::closest($raw, $choices),
                    'env' => $env,
                ], $names, $option->name(), $spelling, $position);
            }
            $enum = $option->enum();
            if ($enum !== null) {
                foreach ($enum::cases() as $case) {
                    if ((string) $case->value === $raw) {
                        return $case;
                    }
                }
            }
        }

        return match ($option->type()) {
            ValueType::String => $raw,
            // `0 + $raw` turns an out-of-range digit string into a float, so
            // overflow is rejected instead of saturating like `(int)` does.
            ValueType::Int => preg_match('/^[+-]?\d+\z/', $raw) === 1 && is_int(0 + $raw)
                ? 0 + $raw
                : $this->invalid($option, $raw, 'an integer', $env, $names, $spelling, $position),
            // is_numeric() without its surrounding whitespace, so ` 1.5` is
            // rejected as Int rejects ` 5`. `1e400` matches but casts to INF;
            // reject it like Int overflow.
            ValueType::Float => preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?\z/', $raw) === 1
                && is_finite((float) $raw)
                ? (float) $raw
                : $this->invalid($option, $raw, 'a number', $env, $names, $spelling, $position),
        };
    }

    /**
     * Environment value of an option; null when a flag's variable is falsy,
     * which the caller resolves to the flag being off, even over a default.
     *
     * @param list<string> $names
     */
    private function convertEnv(Option $option, string $raw, string $env, array $names): mixed
    {
        if ($option->kind() === OptionKind::Flag) {
            $word = strtolower(trim($raw));
            if (in_array($word, self::TRUE_WORDS, true)) {
                return $option->repeatable() ? 1 : true;
            }
            if (in_array($word, self::FALSE_WORDS, true)) {
                return null;
            }
            return $this->invalid($option, $raw, 'one of ' . implode(', ', [...self::TRUE_WORDS, ...self::FALSE_WORDS]), $env, $names);
        }
        $value = $this->convert($option, $raw, $env, $names);
        if ($value instanceof UsageError) {
            return $value;
        }
        return $option->repeatable() ? [$value] : $value;
    }

    /** @param list<string> $names */
    private function invalid(Option $option, string $raw, string $expected, ?string $env, array $names, ?string $spelling = null, ?int $position = null): UsageError
    {
        return $this->error(UsageErrorKind::InvalidValue, [
            'option' => $option->display(),
            'value' => $raw,
            'expected' => $expected,
            'env' => $env,
        ], $names, $option->name(), $spelling, $position);
    }

    /**
     * Under typed errors, every error also names the option's long name and
     * the spelling argv typed (each null when there is none). Every error
     * records the argv index of its token, outside the params so they stay
     * as they were.
     *
     * @param array<string, mixed> $params
     * @param list<string> $names
     */
    private function error(UsageErrorKind $kind, array $params, array $names, ?string $name = null, ?string $spelling = null, ?int $position = null): UsageError
    {
        if ($this->mode->typedErrors()) {
            $params['name'] = $name;
            $params['spelling'] = $spelling;
        }
        return UsageError::new($kind, $params, $names, $position);
    }

    /** @param list<CommandSpec> $path */
    private static function pathName(array $path): string
    {
        return implode(' ', array_map(static fn (CommandSpec $spec): string => $spec->name(), $path));
    }
}
