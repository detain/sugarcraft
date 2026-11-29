<?php

declare(strict_types=1);

namespace SugarCraft\Cli;

use SugarCraft\Core\Concerns\Mutable;

/**
 * Opt-in parser modes for {@see CommandSpec::parse()}. `ParseOptions::new()`
 * has every mode off, and a parse given it (or given no options at all)
 * behaves exactly as the default rules in the {@see CommandSpec} docblock.
 * Each `with*()` turns on one mode:
 *
 * - **Collect errors** ({@see withCollectErrors()}): keep parsing after an
 *   error. The returned {@see UsageError} is the first one, and
 *   {@see UsageError::errors()} lists every error in the order found
 *   (argv tokens left to right, then the rule checks);
 *   {@see UsageError::partial()} carries the values that did parse. An
 *   option-shaped token that stands where a missing value belonged is
 *   skipped as that value's stand-in and not judged, so an unknown option
 *   in that place is not reported unless
 *   {@see withContinueAfterMissingValue()} is on too.
 * - **Option-like values are not values** ({@see withDashValuesAsOptions()}):
 *   a token that starts with `-` is never taken as an option's value, and a
 *   negative number is option-shaped too, so `--max-cost -5` is a missing
 *   value and `-5` is never a positional. `--name=-5` still passes one. A
 *   lone `-` (stdin by convention) is the exception: it is still a value.
 * - **Verbs anywhere** ({@see withVerbsAnywhere()}): a subcommand is
 *   recognized after other positionals, so `foo doctor` selects `doctor`
 *   with the positional `foo`. A positional belongs to the command it
 *   follows: the command before the verb must accept it, and its
 *   {@see CommandSpec::withMaxArguments()} limits how many it takes, while
 *   the subcommand's minimum and maximum count only the positionals after
 *   the verb. {@see ParsedArgs::arguments()} still lists them all in argv
 *   order.
 * - **Short grouping off** ({@see withShortGroupingOff()}): a short option
 *   must stand alone as `-x`. `-pv` is not split into `-p -v`: the whole
 *   token is an unknown option. A value option still takes an attached
 *   value, so `-mgpt` and `-m=gpt` pass `gpt` to `-m`.
 * - **Short spelling kept** ({@see withKeptSpellings()}): the result records
 *   the spelling argv typed for every option ({@see ParsedArgs::spellings()}),
 *   so `-n` and `--dry-run` stay distinct keys even though both set
 *   `dry-run`.
 * - **Typed error kinds** ({@see withTypedErrors()}): every error also
 *   carries the option's long name and its typed spelling
 *   ({@see UsageError::optionName()}, {@see UsageError::spelling()}), and a
 *   missing value names the token that stood in its place, so a caller can
 *   render its own message per {@see UsageErrorKind}.
 * - **Continue after a missing value** ({@see withContinueAfterMissingValue()}):
 *   with collect errors, the option-shaped token after a missing value is
 *   judged on its own instead of skipped as the value's stand-in. Without
 *   collect errors the first error ends the parse, so this mode changes
 *   nothing on its own.
 * - **Attached short values off** ({@see withAttachedShortValuesOff()}): a
 *   short value option takes its value only from the next token, never from
 *   the rest of its own. `-mgpt`, `-m=gpt` and a group such as `-vmgpt` are
 *   each one unknown option, named as the whole token. `-m gpt` and a group
 *   that ends in the value option (`-vm gpt`) still pass `gpt`.
 * - **Raw unknown tokens** ({@see withRawUnknownTokens()}): an unknown
 *   option's error also carries the whole argv token it came from, as typed
 *   ({@see UsageError::token()}): `--bogus=1` keeps its `=1`, and an unknown
 *   letter of a short group names the group's token.
 * - **Lone dash unknown** ({@see withLoneDashUnknown()}): a lone `-`
 *   standing on its own is an unknown option instead of a positional. It is
 *   still taken as an option's value (`--input -`), and after `--` it is a
 *   positional like any other token.
 * - **Short flag values unexpected** ({@see withShortFlagValuesUnexpected()}):
 *   a short flag directly followed by `=` is a
 *   {@see UsageErrorKind::UnexpectedValue} error for that flag, the text
 *   after the `=` as its value, the way `--force=x` is for a long flag. So
 *   `-f=x` reports that `--force` takes no value (the error names the long
 *   flag as every option error does; {@see UsageError::spelling()} gives
 *   `-f` under typed errors) instead of reading `=` and `x` as more short
 *   options; in a group, `-vf=x` records `-v` first. A switch
 *   word is still rejected (`-f=yes`): {@see Option::withSwitchValues()}
 *   covers the long spelling only. Without the mode, a group reads the `=`
 *   as one more short option, an unknown `-=`, and short grouping off
 *   reports the whole `-f=x` as unknown.
 *
 * Whatever the modes, the result records where argv placed each positional,
 * each subcommand and each option occurrence
 * ({@see ParsedArgs::argumentPositions()},
 * {@see ParsedArgs::commandPositions()}, {@see ParsedArgs::optionPositions()}),
 * and each usage error records the argv index of its token
 * ({@see UsageError::position()}).
 *
 * The per-option modes live on {@see Option}: an optional value
 * ({@see Option::withOptionalValue()}), a rejected empty value
 * ({@see Option::withNonEmpty()}) and boolean switch values
 * ({@see Option::withSwitchValues()}).
 *
 * Immutable: every `with*()` returns a new instance.
 *
 * Original work: no charmbracelet upstream parses argv.
 */
final class ParseOptions
{
    use Mutable;

    private function __construct(
        private readonly bool $collectErrors,
        private readonly bool $dashValuesAsOptions,
        private readonly bool $verbsAnywhere,
        private readonly bool $shortGroupingOff,
        private readonly bool $keptSpellings,
        private readonly bool $typedErrors,
        private readonly bool $continueAfterMissingValue,
        private readonly bool $attachedShortValuesOff,
        private readonly bool $rawUnknownTokens,
        private readonly bool $loneDashUnknown,
        private readonly bool $shortFlagValuesUnexpected,
    ) {}

    /** Every mode off: the default parse rules. */
    public static function new(): self
    {
        return new self(false, false, false, false, false, false, false, false, false, false, false);
    }

    /** Collect errors: keep parsing after an error and report every one. */
    public function withCollectErrors(bool $on = true): self
    {
        return $this->mutate(['collectErrors' => $on]);
    }

    /** Option-like values are not values: a dash-leading token, a negative number included, is never a value (a lone `-` still is). */
    public function withDashValuesAsOptions(bool $on = true): self
    {
        return $this->mutate(['dashValuesAsOptions' => $on]);
    }

    /** Verbs anywhere: a subcommand is recognized after other positionals. */
    public function withVerbsAnywhere(bool $on = true): self
    {
        return $this->mutate(['verbsAnywhere' => $on]);
    }

    /** Short grouping off: `-pv` is one unknown option, not `-p -v`. */
    public function withShortGroupingOff(bool $on = true): self
    {
        return $this->mutate(['shortGroupingOff' => $on]);
    }

    /** Short spelling kept: record the spelling argv typed for each option. */
    public function withKeptSpellings(bool $on = true): self
    {
        return $this->mutate(['keptSpellings' => $on]);
    }

    /** Typed error kinds: every error carries the option's long name and typed spelling. */
    public function withTypedErrors(bool $on = true): self
    {
        return $this->mutate(['typedErrors' => $on]);
    }

    /** Continue after a missing value: with collect errors, judge the token after a missing value. */
    public function withContinueAfterMissingValue(bool $on = true): self
    {
        return $this->mutate(['continueAfterMissingValue' => $on]);
    }

    /** Attached short values off: `-mgpt` and `-m=gpt` are one unknown option; `-m gpt` still passes a value. */
    public function withAttachedShortValuesOff(bool $on = true): self
    {
        return $this->mutate(['attachedShortValuesOff' => $on]);
    }

    /** Raw unknown tokens: an unknown option's error carries its whole argv token, `=value` included. */
    public function withRawUnknownTokens(bool $on = true): self
    {
        return $this->mutate(['rawUnknownTokens' => $on]);
    }

    /** Lone dash unknown: a lone `-` on its own is an unknown option, not a positional (it is still a value). */
    public function withLoneDashUnknown(bool $on = true): self
    {
        return $this->mutate(['loneDashUnknown' => $on]);
    }

    /** Short flag values unexpected: `-f=x` on a short flag is an unexpected value, not an unknown option. */
    public function withShortFlagValuesUnexpected(bool $on = true): self
    {
        return $this->mutate(['shortFlagValuesUnexpected' => $on]);
    }

    public function collectErrors(): bool
    {
        return $this->collectErrors;
    }

    public function dashValuesAsOptions(): bool
    {
        return $this->dashValuesAsOptions;
    }

    public function verbsAnywhere(): bool
    {
        return $this->verbsAnywhere;
    }

    public function shortGroupingOff(): bool
    {
        return $this->shortGroupingOff;
    }

    public function keptSpellings(): bool
    {
        return $this->keptSpellings;
    }

    public function typedErrors(): bool
    {
        return $this->typedErrors;
    }

    public function continueAfterMissingValue(): bool
    {
        return $this->continueAfterMissingValue;
    }

    public function attachedShortValuesOff(): bool
    {
        return $this->attachedShortValuesOff;
    }

    public function rawUnknownTokens(): bool
    {
        return $this->rawUnknownTokens;
    }

    public function loneDashUnknown(): bool
    {
        return $this->loneDashUnknown;
    }

    public function shortFlagValuesUnexpected(): bool
    {
        return $this->shortFlagValuesUnexpected;
    }
}
