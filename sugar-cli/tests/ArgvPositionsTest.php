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
 * The argv index of each positional and subcommand that every parse records
 * ({@see ParsedArgs::argumentPositions()}, {@see ParsedArgs::commandPositions()},
 * {@see ParsedArgs::verbPosition()}), additive to the default result.
 */
final class ArgvPositionsTest extends TestCase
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
            ->withOption(Option::flag('verbose')->withShort('v'));
    }

    public function testPositionalsRecordTheirArgvIndex(): void
    {
        $parsed = self::parsed(self::root(), ['a', '-v', '--model', 'gpt', 'b', '-mx', 'c']);

        self::assertSame(['a', 'b', 'c'], $parsed->arguments());
        self::assertSame([0, 4, 6], $parsed->argumentPositions());
        self::assertSame([], $parsed->commandPositions());
        self::assertNull($parsed->verbPosition());
    }

    public function testAPositionalAfterTheEndOfOptionsCountsTheSeparator(): void
    {
        $parsed = self::parsed(self::root(), ['x', '--', '-v', '-']);

        self::assertSame(['x', '-v', '-'], $parsed->arguments());
        self::assertSame([0, 2, 3], $parsed->argumentPositions());
    }

    public function testEverySubcommandOnThePathRecordsItsIndex(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::flag('verbose')->withShort('v')->withPersistent())
            ->withSubcommand(CommandSpec::new('remote')->withSubcommand(CommandSpec::new('add')));
        $parsed = self::parsed($spec, ['remote', '-v', 'add', 'origin', 'url']);

        self::assertSame(['app', 'remote', 'add'], $parsed->command());
        self::assertSame([0, 2], $parsed->commandPositions());
        self::assertSame(2, $parsed->verbPosition());
        self::assertSame([3, 4], $parsed->argumentPositions());
    }

    public function testVerbsAnywhereTellsWhereTheVerbStoodAmongThePositionals(): void
    {
        $spec = CommandSpec::new('app')
            ->withMaxArguments(null)
            ->withSubcommand(CommandSpec::new('doctor'));
        $options = ParseOptions::new()->withVerbsAnywhere();

        $before = self::parsed($spec, ['foo', 'doctor', 'bar'], $options);
        $after = self::parsed($spec, ['foo', 'bar', 'doctor'], $options);

        self::assertSame($before->arguments(), $after->arguments(), 'the merged positionals are unchanged');
        self::assertSame([0, 2], $before->argumentPositions());
        self::assertSame(1, $before->verbPosition());
        self::assertSame([0, 1], $after->argumentPositions());
        self::assertSame(2, $after->verbPosition());
    }

    public function testTheVerbIndexSeparatesAVerbAfterAnOptionFromOneBeforeIt(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('print')->withShort('p')->withPersistent())
            ->withSubcommand(CommandSpec::new('run')->withMaxArguments(null));

        $late = self::parsed($spec, ['-p', 'x', 'run']);
        $early = self::parsed($spec, ['run', 'y', '-p', 'x']);

        self::assertSame(2, $late->verbPosition());
        self::assertSame([], $late->argumentPositions());
        self::assertSame(0, $early->verbPosition());
        self::assertSame([1], $early->argumentPositions());
    }

    public function testAPromptBeforeTheOptionsIsToldFromOneAfterThem(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::flag('print')->withShort('p'))
            ->withOption(Option::value('output-format'));

        $first = self::parsed($spec, ['hello world', '-p', '--output-format', 'json']);
        $last = self::parsed($spec, ['-p', '--output-format', 'json', 'hello world']);

        self::assertSame($first->arguments(), $last->arguments());
        self::assertSame([0], $first->argumentPositions());
        self::assertSame([3], $last->argumentPositions());
    }

    public function testACollectedPartialCarriesThePositions(): void
    {
        $spec = self::root()->withSubcommand(CommandSpec::new('run')->withMaxArguments(null));
        $error = $spec->parse(['run', '--bogus', 'a'], [], ParseOptions::new()->withCollectErrors());

        self::assertInstanceOf(UsageError::class, $error);
        $partial = $error->partial();
        self::assertInstanceOf(ParsedArgs::class, $partial);
        self::assertSame([2], $partial->argumentPositions());
        self::assertSame(0, $partial->verbPosition());
    }

    public function testNewWithoutPositionsReportsNone(): void
    {
        $args = ParsedArgs::new(['app', 'run'], [], [], ['a']);

        self::assertSame([], $args->argumentPositions());
        self::assertSame([], $args->commandPositions());
        self::assertNull($args->verbPosition());
    }

    public function testNewKeepsGivenPositions(): void
    {
        $args = ParsedArgs::new(['app', 'run'], [], [], ['a', 'b'], [], [1, 3], [0]);

        self::assertSame([1, 3], $args->argumentPositions());
        self::assertSame([0], $args->commandPositions());
        self::assertSame(0, $args->verbPosition());
    }

    public function testNewRejectsAnArgumentPositionCountThatDoesNotMatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected 2 argument positions, got 1.');
        ParsedArgs::new(['app'], [], [], ['a', 'b'], [], [0]);
    }

    public function testNewRejectsACommandPositionCountThatDoesNotMatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected 0 command positions, got 1.');
        ParsedArgs::new(['app'], [], [], [], [], [], [0]);
    }
}
