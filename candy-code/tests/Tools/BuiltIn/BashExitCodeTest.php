<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools\BuiltIn;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * #4: a Bash result carries the process exit status as structure, so the
 * transcript can print `exit N`, and a failed run's text ends with the same
 * status so the model never has to guess why a call was flagged an error.
 */
final class BashExitCodeTest extends TestCase
{
    public function testASuccessfulCommandReportsZero(): void
    {
        $result = (new Bash())->execute(['command' => 'echo ok', 'id' => 'c_ok']);

        self::assertFalse($result->isError());
        self::assertSame(0, $result->exitCode());
        self::assertStringContainsString('ok', $result->content());
    }

    public function testAFailingCommandReportsItsOwnExitStatus(): void
    {
        $result = (new Bash())->execute(['command' => 'echo nope; exit 3', 'id' => 'c_fail']);

        self::assertTrue($result->isError());
        self::assertSame(3, $result->exitCode());
        self::assertStringContainsString('nope', $result->content(), 'the output the model reads is still the command output');
    }

    /**
     * The session-review case: the last step of a pipeline printed `0` and
     * exited 1, and the error-flagged result held only normal output. The
     * status now ends the text the model reads, as well as riding the field.
     */
    public function testAFailedRunEndsWithItsExitStatusLine(): void
    {
        $result = (new Bash())->execute(['command' => 'echo 0; exit 1', 'id' => 'c_grep']);

        self::assertSame("0\n[exit status 1]", $result->content());
        self::assertSame(1, $result->exitCode());
    }

    public function testASilentFailureAnswersWithTheStatusAlone(): void
    {
        $result = (new Bash())->execute(['command' => 'exit 5', 'id' => 'c_five']);

        self::assertSame('[exit status 5]', $result->content());
        self::assertSame(5, $result->exitCode());
    }

    public function testASuccessCarriesNoStatusLine(): void
    {
        $result = (new Bash())->execute(['command' => 'echo fine', 'id' => 'c_fine']);

        self::assertStringNotContainsString('[exit status', $result->content());
    }

    /** A command bash saw die of a signal reports 128+N; the line names the signal. */
    public function testASignalDeathIsNamed(): void
    {
        $result = (new Bash())->execute(['command' => 'sh -c \'kill -TERM $$\'; exit $?', 'id' => 'c_sig']);

        self::assertTrue($result->isError());
        self::assertStringEndsWith('the command was killed by signal 15 (SIGTERM)]', $result->content());
    }

    /** The trailer is paid for inside the cap, so the stated bound still holds. */
    public function testTheTrailerFitsInsideTheOutputCap(): void
    {
        $result = (new Bash(maxOutputBytes: 400))->execute(['command' => 'seq 1 2000; exit 2', 'id' => 'c_cap']);

        self::assertLessThanOrEqual(400, \strlen($result->content()));
        self::assertStringEndsWith("\n[exit status 2]", $result->content());
    }
}
