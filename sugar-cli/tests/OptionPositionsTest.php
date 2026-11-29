<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\ParsedArgs;
use SugarCraft\Cli\ParseOptions;
use SugarCraft\Cli\UsageError;

/**
 * The argv index, long name and token of each option occurrence that every
 * parse records ({@see ParsedArgs::optionPositions()}), additive to the
 * default result.
 */
final class OptionPositionsTest extends TestCase
{
    private static function parsed(CommandSpec $spec, array $argv, ?ParseOptions $options = null): ParsedArgs
    {
        $result = $spec->parse($argv, [], $options);
        self::assertInstanceOf(ParsedArgs::class, $result, $result instanceof UsageError ? $result->message() : '');
        return $result;
    }

    private static function root(): CommandSpec
    {
        return CommandSpec::new('app')
            ->withOption(Option::value('model')->withShort('m'))
            ->withOption(Option::flag('verbose')->withShort('v')->withRepeatable())
            ->withOption(Option::flag('print')->withShort('p'))
            ->withOption(Option::flag('version'))
            ->withOption(Option::value('output-format'));
    }

    public function testEachSpellingRecordsItsTokenIndexNameAndText(): void
    {
        $parsed = self::parsed(self::root(), ['a', '--model', 'gpt', '-v', '--model=x', '-mgpt', '-m=y', 'b']);

        self::assertSame([
            ['index' => 1, 'name' => 'model', 'token' => '--model'],
            ['index' => 3, 'name' => 'verbose', 'token' => '-v'],
            ['index' => 4, 'name' => 'model', 'token' => '--model=x'],
            ['index' => 5, 'name' => 'model', 'token' => '-mgpt'],
            ['index' => 6, 'name' => 'model', 'token' => '-m=y'],
        ], $parsed->optionPositions());
    }

    public function testAValueInTheNextTokenPointsAtTheOptionBeforeIt(): void
    {
        $parsed = self::parsed(self::root(), ['-m', 'gpt', '--output-format', 'json']);

        self::assertSame([0, 2], array_column($parsed->optionPositions(), 'index'));
    }

    public function testEveryLetterOfAGroupNamesTheGroupToken(): void
    {
        $parsed = self::parsed(self::root(), ['-vpm', 'gpt', '-vv']);

        self::assertSame([
            ['index' => 0, 'name' => 'verbose', 'token' => '-vpm'],
            ['index' => 0, 'name' => 'print', 'token' => '-vpm'],
            ['index' => 0, 'name' => 'model', 'token' => '-vpm'],
            ['index' => 2, 'name' => 'verbose', 'token' => '-vv'],
            ['index' => 2, 'name' => 'verbose', 'token' => '-vv'],
        ], $parsed->optionPositions());
    }

    public function testOptionOrderIsToldApartThoughTheValuesAreTheSame(): void
    {
        $first = self::parsed(self::root(), ['-p', '--version']);
        $last = self::parsed(self::root(), ['--version', '-p']);

        self::assertSame($first->values(), $last->values(), 'the resolved values do not tell them apart');
        self::assertSame(['print', 'version'], array_column($first->optionPositions(), 'name'));
        self::assertSame(['version', 'print'], array_column($last->optionPositions(), 'name'));
    }

    public function testAnOptionIsPlacedAgainstThePositionals(): void
    {
        $before = self::parsed(self::root(), ['-p', '--output-format', 'json', 'hello']);
        $after = self::parsed(self::root(), ['hello', '-p', '--output-format', 'json']);

        self::assertSame([0, 1], array_column($before->optionPositions(), 'index'));
        self::assertSame([3], $before->argumentPositions());
        self::assertSame([1, 2], array_column($after->optionPositions(), 'index'));
        self::assertSame([0], $after->argumentPositions());
    }

    public function testAnAncestorOptionBeforeTheVerbIsListed(): void
    {
        $early = self::parsed(CommandSpec::new('app')
            ->withOption(Option::value('prompt')->withShort('p'))
            ->withSubcommand(CommandSpec::new('doctor')), ['-p', 'x', 'doctor']);
        $late = self::parsed(CommandSpec::new('app')
            ->withOption(Option::value('prompt')->withShort('p')->withPersistent())
            ->withSubcommand(CommandSpec::new('doctor')), ['doctor', '-p', 'x']);

        self::assertSame([['index' => 0, 'name' => 'prompt', 'token' => '-p']], $early->optionPositions());
        self::assertSame(2, $early->verbPosition());
        self::assertSame([['index' => 1, 'name' => 'prompt', 'token' => '-p']], $late->optionPositions());
        self::assertSame(0, $late->verbPosition());
    }

    public function testTheEndOfOptionsAndPositionalsAreNotOccurrences(): void
    {
        $parsed = self::parsed(self::root(), ['-v', '--', '--model', 'x']);

        self::assertSame([['index' => 0, 'name' => 'verbose', 'token' => '-v']], $parsed->optionPositions());
        self::assertSame([2, 3], $parsed->argumentPositions());
    }

    public function testASwitchedOffFlagIsStillAnOccurrence(): void
    {
        $spec = CommandSpec::new('app')->withOption(Option::flag('json')->withSwitchValues());
        $parsed = self::parsed($spec, ['--json=no']);

        self::assertSame([['index' => 0, 'name' => 'json', 'token' => '--json=no']], $parsed->optionPositions());
    }

    public function testAFailedOccurrenceIsLeftOutOfACollectedPartial(): void
    {
        $error = self::root()->parse(['-v', '--bogus', '--model'], [], ParseOptions::new()->withCollectErrors());

        self::assertInstanceOf(UsageError::class, $error);
        $partial = $error->partial();
        self::assertInstanceOf(ParsedArgs::class, $partial);
        self::assertSame([['index' => 0, 'name' => 'verbose', 'token' => '-v']], $partial->optionPositions());
    }

    public function testShortGroupingOffRecordsTheWholeToken(): void
    {
        $parsed = self::parsed(self::root(), ['-p', '-m=gpt'], ParseOptions::new()->withShortGroupingOff());

        self::assertSame([
            ['index' => 0, 'name' => 'print', 'token' => '-p'],
            ['index' => 1, 'name' => 'model', 'token' => '-m=gpt'],
        ], $parsed->optionPositions());
    }

    public function testNoOptionsRecordNoOccurrences(): void
    {
        self::assertSame([], self::parsed(self::root(), ['a', 'b'])->optionPositions());
    }

    public function testNewWithoutOptionPositionsReportsNone(): void
    {
        self::assertSame([], ParsedArgs::new(['app'], [], [], [])->optionPositions());
    }

    public function testNewKeepsGivenOptionPositions(): void
    {
        $entries = [['index' => 2, 'name' => 'model', 'token' => '-m']];
        $args = ParsedArgs::new(['app'], [], [], [], [], null, null, $entries);

        self::assertSame($entries, $args->optionPositions());
    }

    public function testNewRejectsAMalformedOptionPosition(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Each option position needs an int "index" and a string "name" and "token".');
        ParsedArgs::new(['app'], [], [], [], [], null, null, [['index' => '2', 'name' => 'model', 'token' => '-m']]);
    }
}
