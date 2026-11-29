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
 * The opt-in modes {@see ParseOptions::withAttachedShortValuesOff()},
 * {@see ParseOptions::withRawUnknownTokens()} and
 * {@see ParseOptions::withLoneDashUnknown()}, one section per mode, each
 * against the default it replaces.
 */
final class ParseModesArgvContractTest extends TestCase
{
    private static function spec(): CommandSpec
    {
        return CommandSpec::new('app')
            ->withMaxArguments(null)
            ->withOption(Option::value('print')->withShort('p'))
            ->withOption(Option::value('model')->withShort('m'))
            ->withOption(Option::flag('verbose')->withShort('v'));
    }

    private static function parsed(CommandSpec $spec, array $argv, ?ParseOptions $options = null): ParsedArgs
    {
        $result = $spec->parse($argv, [], $options);
        self::assertInstanceOf(ParsedArgs::class, $result, $result instanceof UsageError ? $result->message() : '');
        return $result;
    }

    private static function error(CommandSpec $spec, array $argv, ?ParseOptions $options = null): UsageError
    {
        $result = $spec->parse($argv, [], $options);
        self::assertInstanceOf(UsageError::class, $result);
        return $result;
    }

    // ---- the default is unchanged ----

    public function testTheNewModesStartOff(): void
    {
        $options = ParseOptions::new();

        self::assertFalse($options->attachedShortValuesOff());
        self::assertFalse($options->rawUnknownTokens());
        self::assertFalse($options->loneDashUnknown());
    }

    public function testEveryNewWitherReturnsANewInstanceAndCanTurnItsModeOff(): void
    {
        $base = ParseOptions::new();
        $checks = [
            'withAttachedShortValuesOff' => 'attachedShortValuesOff',
            'withRawUnknownTokens' => 'rawUnknownTokens',
            'withLoneDashUnknown' => 'loneDashUnknown',
        ];
        foreach ($checks as $wither => $accessor) {
            $on = $base->{$wither}();
            self::assertNotSame($base, $on);
            self::assertTrue($on->{$accessor}(), $wither);
            self::assertFalse($base->{$accessor}(), $wither . ' left the original alone');
            self::assertFalse($on->{$wither}(false)->{$accessor}(), $wither . '(false)');
        }
    }

    public function testTheDefaultParseOfTheNewCasesIsUnchanged(): void
    {
        $default = self::parsed(self::spec(), ['-px', '-p=y', '-vmgpt', '-']);
        self::assertSame('y', $default->value('print'));
        self::assertSame('gpt', $default->value('model'));
        self::assertTrue($default->value('verbose'));
        self::assertSame(['-'], $default->arguments());

        $error = self::error(self::spec(), ['--bogus=1']);
        self::assertSame(['option' => '--bogus', 'suggestion' => null], $error->params());
        self::assertNull($error->token());
        self::assertSame('unknown option "--bogus"', $error->message());

        foreach ([['-px'], ['--bogus=1'], ['-'], ['-vmgpt', 'a']] as $argv) {
            self::assertEquals(self::spec()->parse($argv, []), self::spec()->parse($argv, [], ParseOptions::new()), implode(' ', $argv));
        }
    }

    // ---- attached short values off ----

    public function testAttachedShortValueIsOneUnknownOption(): void
    {
        $options = ParseOptions::new()->withAttachedShortValuesOff();

        foreach (['-px', '-p=x'] as $token) {
            $error = self::error(self::spec(), [$token, 'hello'], $options);
            self::assertSame(UsageErrorKind::UnknownOption, $error->kind(), $token);
            self::assertSame($token, $error->option());
            self::assertSame('unknown option "' . $token . '"', $error->message());
        }
    }

    public function testAttachedShortValuesOffStillTakesTheNextToken(): void
    {
        $options = ParseOptions::new()->withAttachedShortValuesOff();

        $parsed = self::parsed(self::spec(), ['-p', 'x', '-vm', 'gpt', 'rest'], $options);

        self::assertSame('x', $parsed->value('print'));
        self::assertSame('gpt', $parsed->value('model'), 'a group that ends in the value option takes the next token');
        self::assertTrue($parsed->value('verbose'));
        self::assertSame(['rest'], $parsed->arguments());
    }

    public function testAGroupWithAnAttachedValueIsOneUnknownOptionAndRecordsNoLetter(): void
    {
        $options = ParseOptions::new()->withAttachedShortValuesOff()->withCollectErrors();

        $error = self::error(self::spec(), ['-vmgpt', 'a'], $options);

        self::assertSame(['-vmgpt'], array_map(static fn (UsageError $e): ?string => $e->option(), $error->errors()));
        $partial = $error->partial();
        self::assertInstanceOf(ParsedArgs::class, $partial);
        self::assertFalse($partial->value('verbose'), 'no letter of the unknown token is recorded');
        self::assertNull($partial->value('model'));
        self::assertSame(['a'], $partial->arguments());
    }

    public function testAttachedShortValuesOffWithShortGroupingOff(): void
    {
        $options = ParseOptions::new()->withAttachedShortValuesOff()->withShortGroupingOff();

        self::assertSame('-mgpt', self::error(self::spec(), ['-mgpt'], $options)->option());
        self::assertSame('gpt', self::parsed(self::spec(), ['-m', 'gpt'], $options)->value('model'));
        self::assertSame(
            'gpt',
            self::parsed(self::spec(), ['-mgpt'], ParseOptions::new()->withShortGroupingOff())->value('model'),
            'grouping off alone still takes the attached value',
        );
    }

    public function testAnAttachedValueStandInDoesNotCountAsTyped(): void
    {
        $spec = CommandSpec::new('app')
            ->withOption(Option::value('model'))
            ->withOption(Option::value('prompt')->withShort('p')->withRequired());
        $kinds = static fn (UsageError $error): array => array_map(
            static fn (UsageError $e): UsageErrorKind => $e->kind(),
            $error->errors(),
        );

        $collect = ParseOptions::new()->withCollectErrors();
        self::assertSame(
            [UsageErrorKind::MissingValue],
            $kinds(self::error($spec, ['--model', '-pfoo'], $collect)),
            'by default the stand-in typed --prompt',
        );
        self::assertSame(
            [UsageErrorKind::MissingValue, UsageErrorKind::MissingOption],
            $kinds(self::error($spec, ['--model', '-pfoo'], $collect->withAttachedShortValuesOff())),
            'with attached values off the stand-in was one unknown token, not --prompt',
        );
        self::assertSame(
            [UsageErrorKind::MissingValue, UsageErrorKind::MissingOption],
            $kinds(self::error($spec, ['--model', '-pfoo'], $collect->withAttachedShortValuesOff()->withShortGroupingOff())),
        );
    }

    // ---- raw unknown tokens ----

    public function testRawUnknownTokensKeepTheLongTokenAsTyped(): void
    {
        $options = ParseOptions::new()->withRawUnknownTokens();

        $error = self::error(self::spec(), ['--bogus=1'], $options);

        self::assertSame('--bogus', $error->option());
        self::assertSame('--bogus=1', $error->token());
        self::assertSame('--bogus=1', $error->params()['token']);
        self::assertSame('unknown option "--bogus"', $error->message(), 'the message is unchanged');
    }

    public function testRawUnknownTokensNameTheShortGroupToken(): void
    {
        $options = ParseOptions::new()->withRawUnknownTokens();

        $grouped = self::error(self::spec(), ['-vxz'], $options);
        self::assertSame('-x', $grouped->option());
        self::assertSame('-vxz', $grouped->token());

        $alone = self::error(self::spec(), ['-vx'], $options->withShortGroupingOff());
        self::assertSame('-vx', $alone->option());
        self::assertSame('-vx', $alone->token());

        $attached = self::error(self::spec(), ['-px'], $options->withAttachedShortValuesOff());
        self::assertSame('-px', $attached->token());
    }

    public function testRawUnknownTokensLeaveOtherErrorsAlone(): void
    {
        $error = self::error(self::spec(), ['--model'], ParseOptions::new()->withRawUnknownTokens());

        self::assertSame(UsageErrorKind::MissingValue, $error->kind());
        self::assertNull($error->token());
        self::assertArrayNotHasKey('token', $error->params());
    }

    public function testRawUnknownTokensWithTypedErrorsCarryBoth(): void
    {
        $options = ParseOptions::new()->withRawUnknownTokens()->withTypedErrors();

        $error = self::error(self::spec(), ['--bogus=1'], $options);

        self::assertSame('--bogus=1', $error->token());
        self::assertSame('--bogus', $error->spelling());
        self::assertNull($error->optionName());
    }

    // ---- lone dash unknown ----

    public function testLoneDashIsAnUnknownOption(): void
    {
        $error = self::error(self::spec(), ['hello', '-'], ParseOptions::new()->withLoneDashUnknown());

        self::assertSame(UsageErrorKind::UnknownOption, $error->kind());
        self::assertSame('-', $error->option());
        self::assertSame('unknown option "-"', $error->message());
    }

    public function testLoneDashIsStillAValueAndAPositionalAfterTheEndOfOptions(): void
    {
        $options = ParseOptions::new()->withLoneDashUnknown();

        $parsed = self::parsed(self::spec(), ['--model', '-', '-p', '-', '--', '-'], $options);

        self::assertSame('-', $parsed->value('model'));
        self::assertSame('-', $parsed->value('print'));
        self::assertSame(['-'], $parsed->arguments());
        self::assertSame([5], $parsed->argumentPositions());
    }

    public function testLoneDashUnknownWithCollectErrorsAndRawTokens(): void
    {
        $options = ParseOptions::new()->withLoneDashUnknown()->withCollectErrors()->withRawUnknownTokens();

        $error = self::error(self::spec(), ['-', 'a', '-v'], $options);

        self::assertSame('-', $error->token());
        self::assertCount(1, $error->errors());
        $partial = $error->partial();
        self::assertInstanceOf(ParsedArgs::class, $partial);
        self::assertSame(['a'], $partial->arguments());
        self::assertSame([1], $partial->argumentPositions());
        self::assertTrue($partial->value('verbose'));
    }
}
