<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\ParsedArgs;
use SugarCraft\Cli\ParseOptions;
use SugarCraft\Cli\UsageError;
use SugarCraft\Cli\UsageErrorKind;
use SugarCraft\Cli\ValueSource;
use SugarCraft\Cli\ValueType;

/**
 * The opt-in parser modes of {@see ParseOptions} and the per-option modes of
 * {@see Option}, one section per mode, each against the default it replaces.
 */
final class ParseModesTest extends TestCase
{
    private static function spec(): CommandSpec
    {
        return CommandSpec::new('app')
            ->withOption(Option::value('model')->withShort('m'))
            ->withOption(Option::flag('verbose')->withShort('v'))
            ->withOption(Option::flag('print')->withShort('p'))
            ->withOption(Option::value('max-cost')->withType(ValueType::Float));
    }

    // ---- the default is unchanged ----

    public function testEmptyParseOptionsMatchTheDefaultParse(): void
    {
        $spec = self::spec()->withSubcommand(CommandSpec::new('run'))->withMaxArguments(null);
        $cases = [
            ['-pv', '-mgpt', 'x'],
            ['--max-cost', '-5', '-5'],
            ['foo', 'run'],
            ['--bogus', '--other'],
            ['--model'],
            ['--verbose=yes'],
            ['--model='],
        ];
        foreach ($cases as $argv) {
            self::assertEquals($spec->parse($argv, []), $spec->parse($argv, [], ParseOptions::new()), implode(' ', $argv));
        }
    }

    public function testParseOptionsStartWithEveryModeOff(): void
    {
        $options = ParseOptions::new();

        self::assertFalse($options->collectErrors());
        self::assertFalse($options->dashValuesAsOptions());
        self::assertFalse($options->verbsAnywhere());
        self::assertFalse($options->shortGroupingOff());
        self::assertFalse($options->keptSpellings());
        self::assertFalse($options->typedErrors());
        self::assertFalse($options->continueAfterMissingValue());
    }

    public function testEveryWitherReturnsANewInstanceAndCanTurnItsModeOff(): void
    {
        $base = ParseOptions::new();
        $checks = [
            'withCollectErrors' => 'collectErrors',
            'withDashValuesAsOptions' => 'dashValuesAsOptions',
            'withVerbsAnywhere' => 'verbsAnywhere',
            'withShortGroupingOff' => 'shortGroupingOff',
            'withKeptSpellings' => 'keptSpellings',
            'withTypedErrors' => 'typedErrors',
            'withContinueAfterMissingValue' => 'continueAfterMissingValue',
        ];
        foreach ($checks as $wither => $accessor) {
            $on = $base->{$wither}();
            self::assertNotSame($base, $on);
            self::assertTrue($on->{$accessor}(), $wither);
            self::assertFalse($base->{$accessor}(), $wither . ' left the original alone');
            self::assertFalse($on->{$wither}(false)->{$accessor}(), $wither . '(false)');
        }
    }

    // ---- (1) collect errors ----

    public function testDefaultStopsAtTheFirstErrorAndHasNoPartial(): void
    {
        $error = $this->error(self::spec(), ['--aaa', '--bbb']);

        self::assertSame([$error], $error->errors());
        self::assertNull($error->partial());
    }

    public function testCollectErrorsReportsEveryUnknownOption(): void
    {
        $options = ParseOptions::new()->withCollectErrors();
        $error = $this->error(self::spec()->withMaxArguments(null), ['--aaa', '-v', '--bbb=1', '-x', 'pos'], $options);

        self::assertSame(UsageErrorKind::UnknownOption, $error->kind());
        self::assertSame('unknown option "--aaa"', $error->message());
        self::assertSame(
            ['--aaa', '--bbb', '-x'],
            array_map(static fn (UsageError $e): ?string => $e->option(), $error->errors()),
        );
        $partial = $error->partial();
        self::assertInstanceOf(ParsedArgs::class, $partial);
        self::assertTrue($partial->value('verbose'));
        self::assertSame(['pos'], $partial->arguments());
    }

    public function testCollectErrorsReportsEveryUnknownLetterOfAShortGroup(): void
    {
        $options = ParseOptions::new()->withCollectErrors();
        $error = $this->error(self::spec(), ['-xpz'], $options);

        self::assertSame(
            ['-x', '-z'],
            array_map(static fn (UsageError $e): ?string => $e->option(), $error->errors()),
        );
        self::assertSame('-x', $this->error(self::spec(), ['-xpz'])->option(), 'the default still stops at the first');
    }

    public function testCollectErrorsGathersRuleErrorsAfterTokenErrors(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('token')->withRequired())
            ->withMaxArguments(0);
        $error = $this->error($spec, ['--nope', 'extra'], ParseOptions::new()->withCollectErrors());

        self::assertSame(
            [UsageErrorKind::UnknownOption, UsageErrorKind::MissingOption, UsageErrorKind::TooManyArguments],
            array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors()),
        );
        self::assertCount(1, $error->errors()[1]->errors(), 'only the first error carries the list');
    }

    public function testCollectErrorsWithNoErrorReturnsParsedArgs(): void
    {
        $parsed = self::spec()->parse(['-v', '--model', 'gpt'], [], ParseOptions::new()->withCollectErrors());

        self::assertInstanceOf(ParsedArgs::class, $parsed);
        self::assertSame('gpt', $parsed->value('model'));
    }

    public function testCollectedNeedsAtLeastOneError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UsageError::collected([], ParsedArgs::new(['app'], [], [], []));
    }

    // ---- (2) optional value ----

    public function testOptionalValueMayBeAbsent(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('resume')->withShort('r')->withOptionalValue())
            ->withOption(Option::flag('verbose'));

        $bare = $this->ok($spec, ['--resume']);
        self::assertTrue($bare->has('resume'));
        self::assertNull($bare->value('resume'));
        self::assertSame(ValueSource::Argv, $bare->source('resume'));

        $beforeOption = $this->ok($spec, ['--resume', '--verbose']);
        self::assertTrue($beforeOption->has('resume'));
        self::assertNull($beforeOption->value('resume'));
        self::assertTrue($beforeOption->value('verbose'));

        self::assertSame('abc', $this->ok($spec, ['--resume', 'abc'])->value('resume'));
        self::assertSame('', $this->ok($spec, ['--resume='])->value('resume'));
        self::assertNull($this->ok($spec, ['-r'])->value('resume'));
        self::assertTrue($this->ok($spec, ['-r'])->has('resume'));
        self::assertFalse($this->ok($spec, [])->has('resume'));
    }

    public function testWithoutOptionalValueABareValueOptionIsMissingItsValue(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::value('resume'));

        self::assertSame(UsageErrorKind::MissingValue, $this->error($spec, ['--resume'])->kind());
    }

    public function testOptionalValueAppliesToValueOptionsOnly(): void
    {
        $this->expectException(\LogicException::class);
        Option::flag('verbose')->withOptionalValue();
    }

    public function testOptionalValueAccessor(): void
    {
        self::assertFalse(Option::value('resume')->optionalValue());
        self::assertTrue(Option::value('resume')->withOptionalValue()->optionalValue());
    }

    // ---- (3) option-like values are not values ----

    public function testDefaultTakesANegativeNumberAsAValueAndAPositional(): void
    {
        $parsed = $this->ok(self::spec()->withMaxArguments(null), ['--max-cost', '-5', '-7']);

        self::assertSame(-5.0, $parsed->value('max-cost'));
        self::assertSame(['-7'], $parsed->arguments());
    }

    public function testDashValuesAsOptionsMakesANegativeNumberAMissingValue(): void
    {
        $options = ParseOptions::new()->withDashValuesAsOptions();

        $error = $this->error(self::spec(), ['--max-cost', '-5'], $options);
        self::assertSame(UsageErrorKind::MissingValue, $error->kind());
        self::assertSame('--max-cost', $error->option());
    }

    public function testDashValuesAsOptionsNeverTakesANegativeNumberAsAPositional(): void
    {
        $options = ParseOptions::new()->withDashValuesAsOptions();
        $error = $this->error(self::spec()->withMaxArguments(null), ['-5'], $options);

        self::assertSame(UsageErrorKind::UnknownOption, $error->kind());
        self::assertSame('-5', $error->option());
    }

    public function testDashValuesAsOptionsStillAcceptsAnInlineDashValue(): void
    {
        $options = ParseOptions::new()->withDashValuesAsOptions();

        self::assertSame(-5.0, $this->ok(self::spec(), ['--max-cost=-5'], $options)->value('max-cost'));
        self::assertSame(['-'], $this->ok(self::spec()->withMaxArguments(null), ['-'], $options)->arguments());
    }

    // ---- (4) reject empty values per option ----

    public function testNonEmptyRejectsAnEmptyArgvValue(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::value('model')->withShort('m')->withNonEmpty());

        foreach ([['--model='], ['--model', ''], ['-m='], ['-m', '']] as $argv) {
            $error = $this->error($spec, $argv);
            self::assertSame(UsageErrorKind::EmptyValue, $error->kind(), implode(' ', $argv));
            self::assertSame('option "--model" needs a non-empty value', $error->message());
            self::assertSame(['option' => '--model'], $error->params());
        }
        self::assertSame('gpt', $this->ok($spec, ['--model=gpt'])->value('model'));
    }

    public function testWithoutNonEmptyAnEmptyValueIsAccepted(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::value('model'));

        self::assertSame('', $this->ok($spec, ['--model='])->value('model'));
    }

    public function testNonEmptyAppliesToValueOptionsOnly(): void
    {
        self::assertFalse(Option::value('model')->nonEmpty());
        self::assertTrue(Option::value('model')->withNonEmpty()->nonEmpty());
        $this->expectException(\LogicException::class);
        Option::flag('verbose')->withNonEmpty();
    }

    // ---- (5) boolean switch values ----

    public function testSwitchValuesAcceptBooleanWords(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::flag('safe-mode')->withSwitchValues());

        foreach (['true', 'YES', '1'] as $word) {
            self::assertTrue($this->ok($spec, ['--safe-mode=' . $word])->value('safe-mode'), $word);
        }
        foreach (['false', 'No', '0'] as $word) {
            $parsed = $this->ok($spec, ['--safe-mode=' . $word]);
            self::assertFalse($parsed->value('safe-mode'), $word);
            self::assertTrue($parsed->has('safe-mode'), 'an explicit off is still given');
        }
        self::assertFalse($this->ok($spec, ['--safe-mode', '--safe-mode=false'])->value('safe-mode'), 'the last one decides');
        self::assertTrue($this->ok($spec, ['--safe-mode'])->value('safe-mode'));
    }

    public function testSwitchValuesRejectOtherWords(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::flag('safe-mode')->withSwitchValues());
        $error = $this->error($spec, ['--safe-mode=on']);

        self::assertSame(UsageErrorKind::InvalidValue, $error->kind());
        self::assertSame('invalid value "on" for option "--safe-mode": expected one of 1, true, yes, 0, false, no', $error->message());
    }

    public function testWithoutSwitchValuesAFlagRejectsAValue(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::flag('safe-mode'));

        self::assertSame(UsageErrorKind::UnexpectedValue, $this->error($spec, ['--safe-mode=true'])->kind());
    }

    public function testRepeatableSwitchCountsOnlyTrueOccurrences(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::flag('verbose')->withRepeatable()->withSwitchValues());

        self::assertSame(2, $this->ok($spec, ['--verbose', '--verbose=no', '--verbose=yes'])->value('verbose'));
    }

    public function testASwitchedOffFlagTriggersNoRequirement(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::flag('verbose')->withSwitchValues())
            ->withOption(Option::value('log-file'))
            ->requires('verbose', 'log-file');

        $parsed = $this->ok($spec, ['--verbose=no']);
        self::assertFalse($parsed->value('verbose'));
        self::assertTrue($parsed->has('verbose'));
        self::assertSame(UsageErrorKind::MissingRequirement, $this->error($spec, ['--verbose=no', '--verbose=yes'])->kind(), 'the last one decides');
    }

    public function testASwitchedOffFlagJoinsNoConflictAndMeetsNoRequirement(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::flag('json')->withSwitchValues())
            ->withOption(Option::flag('text')->withEnv('APP_TEXT'))
            ->withOption(Option::flag('pretty'))
            ->conflicts('json', 'text')
            ->requires('pretty', 'json');

        self::assertTrue($this->ok($spec, ['--json=no', '--text'])->value('text'));
        self::assertTrue($this->ok($spec, ['--json=false'], null, ['APP_TEXT' => '1'])->value('text'), 'an off flag silences no partner variable');
        self::assertSame(UsageErrorKind::ConflictingOptions, $this->error($spec, ['--json=yes', '--text'])->kind());
        self::assertSame(UsageErrorKind::MissingRequirement, $this->error($spec, ['--pretty', '--json=0'])->kind());
    }

    public function testSwitchValuesApplyToFlagsOnly(): void
    {
        self::assertFalse(Option::flag('verbose')->switchValues());
        self::assertTrue(Option::flag('verbose')->withSwitchValues()->switchValues());
        $this->expectException(\LogicException::class);
        Option::value('model')->withSwitchValues();
    }

    // ---- (6) verbs anywhere ----

    public function testVerbsAnywhereSelectsASubcommandAfterAPositional(): void
    {
        $spec = CommandSpec::new('app')
            ->withMaxArguments(null)
            ->withSubcommand(CommandSpec::new('doctor'))
            ->withSubcommand(CommandSpec::new('session'));

        $default = $this->ok($spec, ['foo', 'doctor']);
        self::assertSame(['app'], $default->command());
        self::assertSame(['foo', 'doctor'], $default->arguments());

        $anywhere = $this->ok($spec, ['foo', 'doctor', 'session'], ParseOptions::new()->withVerbsAnywhere());
        self::assertSame(['app', 'doctor'], $anywhere->command());
        self::assertSame(['foo', 'session'], $anywhere->arguments(), 'a second verb is data once the first has no subcommands');
    }

    public function testVerbsAnywhereStillNeedsTheCommandToAcceptThePositional(): void
    {
        $spec = CommandSpec::new('app')->withSubcommand(CommandSpec::new('doctor'));

        $error = $this->error($spec, ['foo', 'doctor'], ParseOptions::new()->withVerbsAnywhere());
        self::assertSame(UsageErrorKind::UnknownCommand, $error->kind());
    }

    public function testVerbsAnywhereHoldsPositionalsBeforeTheVerbToTheirOwnCommandsMaximum(): void
    {
        $spec = CommandSpec::new('tool')
            ->withMaxArguments(1)
            ->withSubcommand(CommandSpec::new('doctor')->withMaxArguments(null));
        $anywhere = ParseOptions::new()->withVerbsAnywhere();

        $error = $this->error($spec, ['foo', 'bar', 'doctor'], $anywhere);
        self::assertSame(UsageErrorKind::TooManyArguments, $error->kind());
        self::assertSame('tool', $error->params()['command']);
        self::assertSame(1, $error->params()['max']);
        self::assertSame(2, $error->params()['given']);

        $parsed = $this->ok($spec, ['foo', 'doctor', 'x', 'y'], $anywhere);
        self::assertSame(['tool', 'doctor'], $parsed->command());
        self::assertSame(['foo', 'x', 'y'], $parsed->arguments());
    }

    public function testVerbsAnywhereCountsOnlyPositionalsAfterTheVerbAgainstTheSubcommand(): void
    {
        $anywhere = ParseOptions::new()->withVerbsAnywhere();

        $noneAllowed = CommandSpec::new('tool')
            ->withMaxArguments(1)
            ->withSubcommand(CommandSpec::new('doctor')->withMaxArguments(0));
        self::assertSame(['foo'], $this->ok($noneAllowed, ['foo', 'doctor'], $anywhere)->arguments());

        $oneNeeded = CommandSpec::new('tool')
            ->withMaxArguments(1)
            ->withSubcommand(CommandSpec::new('doctor')->withMinArguments(1));
        $error = $this->error($oneNeeded, ['target', 'doctor'], $anywhere);
        self::assertSame(UsageErrorKind::TooFewArguments, $error->kind());
        self::assertSame('tool doctor', $error->params()['command']);
        self::assertSame(0, $error->params()['given']);
    }

    // ---- (7) short grouping off ----

    public function testShortGroupingOffDoesNotSplitAGroup(): void
    {
        $options = ParseOptions::new()->withShortGroupingOff();

        $default = $this->ok(self::spec(), ['-pv']);
        self::assertTrue($default->value('print'));
        self::assertTrue($default->value('verbose'));

        $error = $this->error(self::spec(), ['-pv'], $options);
        self::assertSame(UsageErrorKind::UnknownOption, $error->kind());
        self::assertSame('-pv', $error->option());

        $parsed = $this->ok(self::spec(), ['-p', '-v', '-m', 'gpt'], $options);
        self::assertTrue($parsed->value('print'));
        self::assertTrue($parsed->value('verbose'));
        self::assertSame('gpt', $parsed->value('model'));
    }

    public function testShortGroupingOffStillTakesAValueOptionsAttachedValue(): void
    {
        $options = ParseOptions::new()->withShortGroupingOff()->withKeptSpellings();

        $attached = $this->ok(self::spec(), ['-mgpt'], $options);
        self::assertSame('gpt', $attached->value('model'));
        self::assertSame(['-m' => ['gpt']], $attached->spellings());
        self::assertSame('gpt', $this->ok(self::spec(), ['-m=gpt'], $options)->value('model'));
        self::assertSame('-vx', $this->error(self::spec(), ['-vx'], $options)->option(), 'a flag takes no attached tail');
    }

    // ---- (8) short spelling kept ----

    public function testKeptSpellingsKeepShortAndLongSpellingsApart(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::flag('global'))
            ->withSubcommand(
                CommandSpec::new('gc')
                    ->withOption(Option::flag('dry-run')->withShort('n'))
                    ->withOption(Option::flag('force')->withShort('f'))
                    ->withOption(Option::value('limit')->withShort('l')),
            );
        $argv = ['--global', 'gc', '-n', '--force', '-f', '-l', '5', '--limit=6'];

        self::assertSame([], $this->ok($spec, $argv)->spellings(), 'the default records no spellings');

        $parsed = $this->ok($spec, $argv, ParseOptions::new()->withKeptSpellings());
        self::assertSame(
            ['-n' => [true], '--force' => [true], '-f' => [true], '-l' => ['5'], '--limit' => ['6']],
            $parsed->spellings(),
            'a non-persistent ancestor option is not part of the parse',
        );
        self::assertTrue($parsed->value('dry-run'));
        self::assertSame('6', $parsed->value('limit'));
    }

    public function testKeptSpellingsDropAnOutsideOptionSharingTheLeafsSpelling(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('name')->withShort('n'))
            ->withSubcommand(
                CommandSpec::new('doctor')
                    ->withOption(Option::value('number')->withShort('n')->withType(ValueType::Int)),
            );

        $parsed = $this->ok($spec, ['-n', 'a', 'doctor', '-n', '3'], ParseOptions::new()->withKeptSpellings());

        self::assertSame(['-n' => [3]], $parsed->spellings());
        self::assertSame(3, $parsed->value('number'));
    }

    public function testDashValuesAsOptionsStillTakesALoneDashAsAValue(): void
    {
        $parsed = $this->ok(self::spec(), ['--model', '-'], ParseOptions::new()->withDashValuesAsOptions());

        self::assertSame('-', $parsed->value('model'));
    }

    public function testParsedArgsCarriesSpellingsItWasBuiltWith(): void
    {
        $args = ParsedArgs::new(['app'], ['force' => true], ['force' => ValueSource::Argv], [], ['-f' => [true]]);

        self::assertSame(['-f' => [true]], $args->spellings());
        self::assertSame([], ParsedArgs::new(['app'], [], [], [])->spellings());
    }

    // ---- (9) typed error kinds ----

    public function testTypedErrorsCarryTheNameAndTypedSpelling(): void
    {
        $spec = self::spec()
            ->withOption(Option::value('count')->withType(ValueType::Int)->withEnv('APP_COUNT'))
            ->withOption(Option::value('key')->withNonEmpty())
            ->withOption(Option::value('token')->withRequired());
        $typed = ParseOptions::new()->withTypedErrors();
        $cases = [
            [['--bogus=1'], [], UsageErrorKind::UnknownOption, null, '--bogus'],
            [['-x'], [], UsageErrorKind::UnknownOption, null, '-x'],
            [['--token=t', '-m'], [], UsageErrorKind::MissingValue, 'model', '-m'],
            [['--token=t', '--verbose=1'], [], UsageErrorKind::UnexpectedValue, 'verbose', '--verbose'],
            [['--token=t', '--key='], [], UsageErrorKind::EmptyValue, 'key', '--key'],
            [['--token=t', '--count', 'x'], [], UsageErrorKind::InvalidValue, 'count', '--count'],
            [['--token=t'], ['APP_COUNT' => 'x'], UsageErrorKind::InvalidValue, 'count', null],
            [[], [], UsageErrorKind::MissingOption, 'token', null],
        ];
        foreach ($cases as [$argv, $env, $kind, $name, $spelling]) {
            $error = $this->error($spec, $argv, $typed, $env);
            $label = implode(' ', $argv);
            self::assertSame($kind, $error->kind(), $label);
            self::assertSame($name, $error->optionName(), $label);
            self::assertSame($spelling, $error->spelling(), $label);
            self::assertArrayHasKey('name', $error->params(), $label);
            self::assertArrayHasKey('spelling', $error->params(), $label);
        }
    }

    public function testTypedMissingValueNamesTheTokenInItsPlace(): void
    {
        $typed = ParseOptions::new()->withTypedErrors();

        self::assertSame('--verbose', $this->error(self::spec(), ['--model', '--verbose'], $typed)->params()['next']);
        self::assertArrayHasKey('next', $this->error(self::spec(), ['--model'], $typed)->params());
        self::assertNull($this->error(self::spec(), ['--model'], $typed)->params()['next']);
    }

    public function testDefaultErrorsCarryNoTypedParams(): void
    {
        $error = $this->error(self::spec(), ['-m', '--verbose']);

        self::assertSame(['option' => '--model'], $error->params());
        self::assertNull($error->optionName());
        self::assertNull($error->spelling());
        self::assertSame('option "--model" needs a value', $error->message());
    }

    // ---- (10) continue after a missing value ----

    public function testCollectErrorsSkipsTheTokenInAMissingValuesPlace(): void
    {
        $collect = ParseOptions::new()->withCollectErrors();
        $error = $this->error(self::spec(), ['--model', '--bogus', '--model', '--verbose'], $collect);

        self::assertSame(
            [UsageErrorKind::MissingValue, UsageErrorKind::MissingValue],
            array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors()),
        );
        self::assertFalse($error->partial()?->value('verbose'));
    }

    public function testCollectErrorsDoesNotReportARequiredStandInMissing(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('name'))
            ->withOption(Option::value('model')->withShort('m')->withRequired())
            ->withMaxArguments(0);
        $collect = ParseOptions::new()->withCollectErrors();

        foreach ([['--name', '--model', 'gpt'], ['--name', '--model=gpt'], ['--name', '-m', 'gpt']] as $argv) {
            $error = $this->error($spec, $argv, $collect);
            $kinds = array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors());
            self::assertNotContains(UsageErrorKind::MissingOption, $kinds, implode(' ', $argv));
            self::assertSame(UsageErrorKind::MissingValue, $kinds[0], implode(' ', $argv));
        }
    }

    public function testCollectErrorsDoesNotReportARequiresStandInMissing(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('a'))
            ->withOption(Option::value('b'))
            ->withOption(Option::flag('x')->withShort('x'))
            ->withOption(Option::flag('y')->withShort('y'))
            ->requires('a', 'x', 'y');
        $collect = ParseOptions::new()->withCollectErrors();

        foreach ([['--a', '1', '--b', '--x', '--y'], ['--a', '1', '--b', '-xy']] as $argv) {
            $error = $this->error($spec, $argv, $collect);
            $kinds = array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors());
            self::assertNotContains(UsageErrorKind::MissingRequirement, $kinds, implode(' ', $argv));
            self::assertContains(UsageErrorKind::MissingValue, $kinds, implode(' ', $argv));
        }
    }

    public function testCollectErrorsStillReportsARequiredOptionTheStandInDidNotName(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('name'))
            ->withOption(Option::flag('verbose'))
            ->withOption(Option::value('model')->withRequired());
        $error = $this->error($spec, ['--name', '--verbose'], ParseOptions::new()->withCollectErrors());

        self::assertSame(
            [UsageErrorKind::MissingValue, UsageErrorKind::MissingOption],
            array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors()),
        );
    }

    public function testCollectErrorsNeverSkipsTheEndOfOptionsMarkerAsAStandIn(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('name'))
            ->withMaxArguments(1);
        $error = $this->error($spec, ['--name', '--', '--weird'], ParseOptions::new()->withCollectErrors());

        self::assertSame(
            [UsageErrorKind::MissingValue],
            array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors()),
        );
        self::assertSame(['--weird'], $error->partial()?->arguments());
    }

    public function testCollectErrorsDoesNotReportATypedRequiredOptionMissing(): void
    {
        $required = CommandSpec::new('app')
            ->withOption(Option::value('count')->withType(ValueType::Int)->withRequired());
        $requiredBy = CommandSpec::new('app')
            ->withOption(Option::value('count')->withType(ValueType::Int))
            ->withOption(Option::flag('all'))
            ->requires('all', 'count');
        $collect = ParseOptions::new()->withCollectErrors();
        $kinds = fn (CommandSpec $spec, array $argv): array => array_map(
            static fn (UsageError $e): UsageErrorKind => $e->kind(),
            $this->error($spec, $argv, $collect)->errors(),
        );

        self::assertSame([UsageErrorKind::InvalidValue], $kinds($required, ['--count', 'abc']));
        self::assertSame([UsageErrorKind::MissingValue], $kinds($required, ['--count']));
        self::assertSame([UsageErrorKind::MissingOption], $kinds($required, []), 'an untyped required option is still missing');
        self::assertSame([UsageErrorKind::InvalidValue], $kinds($requiredBy, ['--all', '--count', 'abc']), 'nor missing as a requirement');
        self::assertSame([UsageErrorKind::MissingRequirement], $kinds($requiredBy, ['--all']));
    }

    public function testCollectErrorsDoesNotReportAnOptionWithAnInvalidEnvValueMissing(): void
    {
        $required = CommandSpec::new('app')
            ->withOption(Option::value('max')->withType(ValueType::Int)->withRequired()->withEnv('APP_MAX'));
        $requiredBy = CommandSpec::new('app')
            ->withOption(Option::value('key')->withType(ValueType::Int)->withEnv('APP_KEY'))
            ->withOption(Option::flag('model'))
            ->requires('model', 'key');
        $collect = ParseOptions::new()->withCollectErrors();
        $kinds = fn (CommandSpec $spec, array $argv, array $env): array => array_map(
            static fn (UsageError $e): UsageErrorKind => $e->kind(),
            $this->error($spec, $argv, $collect, $env)->errors(),
        );

        self::assertSame([UsageErrorKind::InvalidValue], $kinds($required, [], ['APP_MAX' => 'abc']));
        self::assertSame([UsageErrorKind::InvalidValue], $kinds($requiredBy, ['--model'], ['APP_KEY' => 'abc']), 'nor missing as a requirement');
        self::assertSame([UsageErrorKind::MissingOption], $kinds($required, [], []), 'an unset variable is still missing');
    }

    public function testContinueAfterMissingValueJudgesTheNextToken(): void
    {
        $continue = ParseOptions::new()->withCollectErrors()->withContinueAfterMissingValue();
        $error = $this->error(self::spec(), ['--model', '--bogus', '--model', '--verbose'], $continue);

        self::assertSame(
            ['--model', '--bogus', '--model'],
            array_map(static fn (UsageError $e): ?string => $e->option(), $error->errors()),
        );
        self::assertTrue($error->partial()?->value('verbose'));
    }

    public function testContinueAfterMissingValueWithDashValuesNeverKeepsANegativeNumber(): void
    {
        $options = ParseOptions::new()->withCollectErrors()->withContinueAfterMissingValue()->withDashValuesAsOptions();
        $error = $this->error(self::spec()->withMaxArguments(null), ['--max-cost', '-5'], $options);

        self::assertSame(
            [UsageErrorKind::MissingValue, UsageErrorKind::UnknownOption],
            array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors()),
        );
        self::assertSame([], $error->partial()?->arguments());
    }

    public function testContinueAfterMissingValueAloneChangesNothing(): void
    {
        $argv = ['--model', '--bogus'];

        self::assertEquals(
            self::spec()->parse($argv, []),
            self::spec()->parse($argv, [], ParseOptions::new()->withContinueAfterMissingValue()),
        );
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private function ok(CommandSpec $spec, array $argv, ?ParseOptions $options = null, array $env = []): ParsedArgs
    {
        $result = $spec->parse($argv, $env, $options);
        self::assertInstanceOf(ParsedArgs::class, $result, $result instanceof UsageError ? $result->message() : '');
        return $result;
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private function error(CommandSpec $spec, array $argv, ?ParseOptions $options = null, array $env = []): UsageError
    {
        $result = $spec->parse($argv, $env, $options);
        self::assertInstanceOf(UsageError::class, $result, implode(' ', $argv));
        return $result;
    }
}
