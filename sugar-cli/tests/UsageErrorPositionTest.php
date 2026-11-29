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
use SugarCraft\Cli\ValueType;

/**
 * The argv index every usage error records ({@see UsageError::position()}),
 * additive to its kind, params and message.
 */
final class UsageErrorPositionTest extends TestCase
{
    private static function spec(): CommandSpec
    {
        return CommandSpec::new('app')
            ->withOption(Option::value('model')->withShort('m')->withNonEmpty())
            ->withOption(Option::flag('verbose')->withShort('v'))
            ->withOption(Option::flag('json'))
            ->withOption(Option::flag('plain'))
            ->withOption(Option::value('key')->withEnv('APP_KEY'))
            ->withOption(Option::value('cert'))
            ->withOption(Option::value('turns')->withType(ValueType::Int)->withEnv('APP_TURNS'))
            ->withOption(Option::value('effort')->withChoices(['low', 'high']))
            ->conflicts('json', 'plain')
            ->requires('key', 'cert');
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private static function error(CommandSpec $spec, array $argv, ?ParseOptions $options = null, array $env = []): UsageError
    {
        $result = $spec->parse($argv, $env, $options);
        self::assertInstanceOf(UsageError::class, $result);
        return $result;
    }

    public function testAnErrorAboutATokenPointsAtIt(): void
    {
        $cases = [
            [['a', '--bogus'], UsageErrorKind::UnknownOption, 1],
            [['-v', '-vx'], UsageErrorKind::UnknownOption, 1],
            [['-v', '--verbose=1'], UsageErrorKind::UnexpectedValue, 1],
            [['-v', '--model'], UsageErrorKind::MissingValue, 1],
            [['-v', '--model', '--json'], UsageErrorKind::MissingValue, 1],
            [['-v', '-m', ''], UsageErrorKind::EmptyValue, 1],
            [['-v', '--turns', 'abc'], UsageErrorKind::InvalidValue, 1],
            [['-v', '--effort=mid'], UsageErrorKind::InvalidChoice, 1],
            [['-v', '-vm', ''], UsageErrorKind::EmptyValue, 1],
        ];
        foreach ($cases as [$argv, $kind, $position]) {
            $error = self::error(self::spec(), $argv);
            self::assertSame($kind, $error->kind(), implode(' ', $argv));
            self::assertSame($position, $error->position(), implode(' ', $argv));
        }
    }

    public function testAnUnknownCommandPointsAtItsPositional(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::flag('verbose')->withShort('v'))
            ->withSubcommand(CommandSpec::new('run'));
        $error = self::error($spec, ['-v', 'rnu']);

        self::assertSame(UsageErrorKind::UnknownCommand, $error->kind());
        self::assertSame(1, $error->position());
    }

    public function testAConflictPointsAtTheFirstOptionArgvTyped(): void
    {
        $error = self::error(self::spec(), ['x', '--plain', '--json']);

        self::assertSame(UsageErrorKind::ConflictingOptions, $error->kind());
        self::assertSame('--plain', $error->option());
        self::assertSame(1, $error->position());
    }

    public function testARequirementPointsAtTheOptionTokenNotItsValue(): void
    {
        $error = self::error(self::spec(), ['-v', '--key', 'k']);

        self::assertSame(UsageErrorKind::MissingRequirement, $error->kind());
        self::assertSame(1, $error->position());
    }

    public function testAnErrorNoSingleTokenCausedHasNoPosition(): void
    {
        $fromEnv = self::error(self::spec(), [], null, ['APP_TURNS' => 'abc']);
        self::assertSame(UsageErrorKind::InvalidValue, $fromEnv->kind());
        self::assertNull($fromEnv->position());

        $requirementFromEnv = self::error(self::spec(), [], null, ['APP_KEY' => 'k']);
        self::assertSame(UsageErrorKind::MissingRequirement, $requirementFromEnv->kind());
        self::assertNull($requirementFromEnv->position());

        $required = self::error(CommandSpec::new('app')->withOption(Option::value('model')->withRequired()), ['x']);
        self::assertSame(UsageErrorKind::MissingOption, $required->kind());
        self::assertNull($required->position());

        $tooFew = self::error(CommandSpec::new('app')->withMinArguments(2), ['x']);
        self::assertSame(UsageErrorKind::TooFewArguments, $tooFew->kind());
        self::assertNull($tooFew->position());
    }

    public function testTooManyArgumentsPointsAtTheFirstExtraPositional(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('model'))
            ->withMaxArguments(2);

        $error = self::error($spec, ['a', '--model', 'm', 'b', 'c', 'd']);
        self::assertSame(UsageErrorKind::TooManyArguments, $error->kind());
        self::assertSame(4, $error->position());

        $collected = self::error($spec, ['a', 'b', 'c', '--model'], ParseOptions::new()->withCollectErrors());
        self::assertSame(
            [[UsageErrorKind::MissingValue, 3], [UsageErrorKind::TooManyArguments, 2]],
            array_map(static fn (UsageError $e): array => [$e->kind(), $e->position()], $collected->errors()),
        );
    }

    public function testTooManyArgumentsBeforeAVerbPointsAtThatCommandsFirstExtraPositional(): void
    {
        $spec = CommandSpec::new('tool')
            ->withMaxArguments(1)
            ->withSubcommand(CommandSpec::new('doctor')->withMaxArguments(1));
        $anywhere = ParseOptions::new()->withVerbsAnywhere();

        $before = self::error($spec, ['foo', 'bar', 'doctor', 'x'], $anywhere);
        self::assertSame(UsageErrorKind::TooManyArguments, $before->kind());
        self::assertSame('tool', $before->params()['command']);
        self::assertSame(1, $before->position());

        $leaf = self::error($spec, ['foo', 'doctor', 'x', 'y'], $anywhere);
        self::assertSame(UsageErrorKind::TooManyArguments, $leaf->kind());
        self::assertSame('tool doctor', $leaf->params()['command']);
        self::assertSame(3, $leaf->position());
    }

    public function testEachCollectedErrorCarriesItsOwnPosition(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('model')->withPersistent())
            ->withSubcommand(CommandSpec::new('run'));
        $collect = ParseOptions::new()->withCollectErrors();

        $a = self::error($spec, ['run', '--x', '--model', '--y'], $collect);
        $b = self::error($spec, ['--model', '--y', 'run', '--x'], $collect);

        self::assertSame([1, 2], array_map(static fn (UsageError $e): ?int => $e->position(), $a->errors()));
        self::assertSame([UsageErrorKind::UnknownOption, UsageErrorKind::MissingValue], array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $a->errors()));
        self::assertSame([0, 3], array_map(static fn (UsageError $e): ?int => $e->position(), $b->errors()));
        self::assertSame([UsageErrorKind::MissingValue, UsageErrorKind::UnknownOption], array_map(static fn (UsageError $e): UsageErrorKind => $e->kind(), $b->errors()));
        self::assertSame(1, $a->position(), 'the first error keeps its position on the collected result');
    }

    public function testTheParamsAndMessageAreUnchanged(): void
    {
        $error = self::error(self::spec(), ['-v', '--bogus']);

        self::assertSame(['option' => '--bogus', 'suggestion' => null], $error->params());
        self::assertSame('unknown option "--bogus"', $error->message());
        self::assertSame(1, $error->position());
    }

    public function testNewWithoutAPositionHasNone(): void
    {
        self::assertNull(UsageError::new(UsageErrorKind::UnknownOption, ['option' => '--x'], ['app'])->position());
    }

    public function testNewAndCollectedKeepGivenPositions(): void
    {
        $first = UsageError::new(UsageErrorKind::UnknownOption, ['option' => '--x'], ['app'], 4);
        $second = UsageError::new(UsageErrorKind::MissingValue, ['option' => '--model'], ['app'], 2);
        $collected = UsageError::collected([$first, $second], ParsedArgs::new(['app'], [], [], []));

        self::assertSame(4, $first->position());
        self::assertSame([4, 2], array_map(static fn (UsageError $e): ?int => $e->position(), $collected->errors()));
    }
}
