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

/**
 * The opt-in short flag values unexpected mode
 * ({@see ParseOptions::withShortFlagValuesUnexpected()}): `-f=x` on a short
 * flag is an unexpected value, against the default that reads it as more
 * short options.
 */
final class ShortFlagValuesUnexpectedTest extends TestCase
{
    private static function spec(): CommandSpec
    {
        return CommandSpec::new('gc')
            ->withOption(Option::flag('force')->withShort('f'))
            ->withOption(Option::flag('verbose')->withShort('v'))
            ->withOption(Option::flag('safe')->withShort('s')->withSwitchValues())
            ->withOption(Option::value('model')->withShort('m'))
            ->withMaxArguments(null);
    }

    private static function mode(): ParseOptions
    {
        return ParseOptions::new()->withShortFlagValuesUnexpected();
    }

    /** @param list<string> $argv */
    private static function error(array $argv, ParseOptions $options): UsageError
    {
        $result = self::spec()->parse($argv, [], $options);
        self::assertInstanceOf(UsageError::class, $result);
        return $result;
    }

    public function testTheModeIsOffByDefaultAndTurnsOn(): void
    {
        self::assertFalse(ParseOptions::new()->shortFlagValuesUnexpected());
        self::assertTrue(self::mode()->shortFlagValuesUnexpected());
        self::assertFalse(self::mode()->withShortFlagValuesUnexpected(false)->shortFlagValuesUnexpected());
    }

    public function testTheDefaultReadsTheEqualsAsAnUnknownOption(): void
    {
        $error = self::error(['-f=x'], ParseOptions::new());

        self::assertSame(UsageErrorKind::UnknownOption, $error->kind());
        self::assertSame('-=', $error->option());
        self::assertEquals(self::spec()->parse(['-f=x'], []), self::spec()->parse(['-f=x'], [], ParseOptions::new()));
    }

    public function testAShortFlagGivenAnEqualsValueIsAnUnexpectedValue(): void
    {
        $error = self::error(['-f=x'], self::mode());

        self::assertSame(UsageErrorKind::UnexpectedValue, $error->kind());
        self::assertSame(['option' => '--force', 'value' => 'x'], $error->params());
        self::assertSame('option "--force" does not take a value', $error->message());
        self::assertSame(0, $error->position());
    }

    public function testAnEmptyEqualsValueIsUnexpectedToo(): void
    {
        $error = self::error(['-f='], self::mode());

        self::assertSame(UsageErrorKind::UnexpectedValue, $error->kind());
        self::assertSame('', $error->params()['value']);
    }

    public function testAGroupRecordsTheFlagsBeforeIt(): void
    {
        $error = self::error(['-vf=x'], self::mode()->withCollectErrors());

        self::assertCount(1, $error->errors(), 'the rest of the token is the value, not more letters');
        self::assertSame(UsageErrorKind::UnexpectedValue, $error->kind());
        self::assertSame(['option' => '--force', 'value' => 'x'], $error->params());
        $partial = $error->partial();
        self::assertInstanceOf(ParsedArgs::class, $partial);
        self::assertTrue($partial->value('verbose'));
        self::assertFalse($partial->value('force'));
        self::assertSame([['index' => 0, 'name' => 'verbose', 'token' => '-vf=x']], $partial->optionPositions());
    }

    public function testShortGroupingOffReportsTheFlagNotTheWholeToken(): void
    {
        $off = ParseOptions::new()->withShortGroupingOff();

        self::assertSame(UsageErrorKind::UnknownOption, self::error(['-f=x'], $off)->kind());
        $error = self::error(['-f=x'], $off->withShortFlagValuesUnexpected());
        self::assertSame(UsageErrorKind::UnexpectedValue, $error->kind());
        self::assertSame(['option' => '--force', 'value' => 'x'], $error->params());
        self::assertSame(UsageErrorKind::UnknownOption, self::error(['-fx'], $off->withShortFlagValuesUnexpected())->kind(), 'only an equals value is a value');
    }

    public function testASwitchWordIsUnexpectedOnTheShortSpelling(): void
    {
        $error = self::error(['-s=yes'], self::mode());

        self::assertSame(UsageErrorKind::UnexpectedValue, $error->kind());
        self::assertSame('yes', $error->params()['value']);
    }

    public function testTypedErrorsNameTheFlagAndItsShortSpelling(): void
    {
        $error = self::error(['a', '-vf=x'], self::mode()->withTypedErrors());

        self::assertSame('force', $error->optionName());
        self::assertSame('-f', $error->spelling());
        self::assertSame(1, $error->position());
    }

    public function testAValueOptionStillTakesItsEqualsValue(): void
    {
        $parsed = self::spec()->parse(['-m=gpt', '-vm=x'], [], self::mode());

        self::assertInstanceOf(ParsedArgs::class, $parsed);
        self::assertSame('x', $parsed->value('model'));
        self::assertTrue($parsed->value('verbose'));
    }

    public function testAPlainFlagGroupIsUnchanged(): void
    {
        $parsed = self::spec()->parse(['-vf', 'x'], [], self::mode());

        self::assertInstanceOf(ParsedArgs::class, $parsed);
        self::assertTrue($parsed->value('force'));
        self::assertSame(['x'], $parsed->arguments());
    }

    public function testAStandInGivenAnEqualsValueMarksOnlyItsFlagTyped(): void
    {
        // `-f=v` stands where `--model` wanted its value: the parse reads it
        // as `-f` with a value, so the `v` after the `=` names no option and
        // the required `--verbose` is still reported missing.
        $spec = CommandSpec::new('gc')
            ->withOption(Option::flag('force')->withShort('f')->withRequired())
            ->withOption(Option::flag('verbose')->withShort('v')->withRequired())
            ->withOption(Option::value('model'));
        $error = $spec->parse(['--model', '-f=v'], [], self::mode()->withCollectErrors());

        self::assertInstanceOf(UsageError::class, $error);
        self::assertSame(
            [UsageErrorKind::MissingValue, UsageErrorKind::MissingOption],
            array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $error->errors()),
        );
        self::assertSame('--verbose', $error->errors()[1]->option());
    }
}
