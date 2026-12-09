<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\UpdateOptions;

/**
 * The candy-top argv grammar, lifted verbatim into the lib so the top engine
 * can delete its inline parser in its c-step: bare verb flags, the equals
 * form of --channel ONLY, last valid wins, and the FIRST invalid channel
 * value outranks every later valid one (validate reports it before any
 * operand, exactly as the old inline loop did).
 */
final class UpdateOptionsFromArgvListTest extends TestCase
{
    public function testAnEmptyListIsPlainInstallIntent(): void
    {
        $options = UpdateOptions::fromArgvList([]);

        self::assertNull($options->validate());
        self::assertFalse($options->check);
        self::assertFalse($options->rollback);
        self::assertFalse($options->allowUnsigned);
        self::assertNull($options->channel);
    }

    public function testTheBareVerbFlagsSetTheirSwitches(): void
    {
        $check = UpdateOptions::fromArgvList(['--check']);
        self::assertTrue($check->check);
        self::assertFalse($check->rollback);

        $back = UpdateOptions::fromArgvList(['--rollback']);
        self::assertTrue($back->rollback);

        $loose = UpdateOptions::fromArgvList(['--allow-unsigned']);
        self::assertTrue($loose->allowUnsigned);
    }

    public function testTheEqualsFormOfChannelIsTheOnlyAcceptedForm(): void
    {
        self::assertSame('stable', UpdateOptions::fromArgvList(['--channel=stable'])->channel);
        self::assertSame('latest', UpdateOptions::fromArgvList(['--channel=latest'])->channel);

        $bare = UpdateOptions::fromArgvList(['--channel']);
        self::assertNull($bare->channel);
        self::assertSame(['--channel'], $bare->operands);
        self::assertSame('selfupdate.unexpected_operand', $bare->validate()[0] ?? 'none');
    }

    public function testTheLastValidChannelWins(): void
    {
        self::assertSame('latest', UpdateOptions::fromArgvList(['--channel=stable', '--channel=latest'])->channel);
    }

    public function testTheFirstInvalidChannelIsReportedEvenAfterAValidOne(): void
    {
        $problem = UpdateOptions::fromArgvList(['--channel=stable', '--channel=nope', '--channel=latest'])->validate();

        self::assertSame('selfupdate.channel_invalid', $problem[0]);
        self::assertSame('nope', $problem[1]['value']);
    }

    public function testUnknownFlagsAndBareTokensBecomeOperands(): void
    {
        $options = UpdateOptions::fromArgvList(['extra', '--bogus']);

        self::assertSame(['extra', '--bogus'], $options->operands);
        $problem = $options->validate();
        self::assertSame('selfupdate.unexpected_operand', $problem[0]);
        self::assertSame('extra', $problem[1]['operand'], 'the first stray names itself, like the old loop');
    }

    public function testExclusiveFlagsStillRefuseThroughTheParsedList(): void
    {
        $problem = UpdateOptions::fromArgvList(['--check', '--rollback'])->validate();
        self::assertSame('selfupdate.flags_exclusive', $problem[0]);

        $mixed = UpdateOptions::fromArgvList(['--check', '--allow-unsigned'])->validate();
        self::assertSame('selfupdate.flags_exclusive', $mixed[0]);
    }

    public function testChannelIsValidatedAgainstTheVerbItCarries(): void
    {
        self::assertSame('stable', UpdateOptions::fromArgvList(['--channel=stable', '--check'])->channel);
        self::assertTrue(UpdateOptions::fromArgvList(['--channel=latest', '--check'])->check);
    }

}
