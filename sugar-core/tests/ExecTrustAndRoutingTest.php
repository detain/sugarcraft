<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\ExecRequest;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\ExecMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;

/**
 * Probe model for the exec routing pins: records every Msg the Program
 * dispatches so the test can assert the ExecMsg/ExceptionMsg order.
 */
final class ExecTrustProbeModel implements Model
{
    use \SugarCraft\Core\SubscriptionCapable;

    /** @var list<Msg> */
    public array $seen = [];

    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{0: Model, 1: ?\Closure}
     */
    public function update(Msg $msg): array
    {
        $this->seen[] = $msg;
        return [$this, null];
    }

    public function view(): string
    {
        return 'exec-trust';
    }
}

/**
 * H01 / sugar-core-007 + -010 + -038: the exec channel's trust split,
 * completion routing and credential redaction.
 *
 *  (a) a throwing $onComplete no longer swallows the default ExecMsg and
 *      its throw reaches the withExceptionHandler() seat (routeThrowable);
 *  (b) the argv arm never reaches /bin/sh -c — a metacharacter-bearing
 *      argument lands at the child verbatim, and the named factories
 *      record the provenance on ExecRequest->trust;
 *  (c) exec failure messages name the child via the redacted label only:
 *      a token like hunter2 in the command line never appears.
 */
final class ExecTrustAndRoutingTest extends TestCase
{
    /**
     * @return array{0: Program, 1: resource} the writer end must stay
     *         referenced while the program exists.
     */
    private function makeProgram(ExecTrustProbeModel $model): array
    {
        $sockets = stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        [$in, $writer] = $sockets;
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        $program = new Program($model, new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: $in,
            output: $out,
            loop: new StreamSelectLoop(),
        ));
        return [$program, $writer];
    }

    private function runExec(Program $program, ExecRequest $req): void
    {
        $m = new \ReflectionMethod(Program::class, 'runExec');
        $m->setAccessible(true);
        $m->invoke($program, $req);
    }

    // ─── (a) sugar-core-007: completion routing ────────────────────────────

    public function testThrowingOnCompleteStillDispatchesExecMsgAndRoutesThrowable(): void
    {
        $model  = new ExecTrustProbeModel();
        $caught = [];
        [$program, $writer] = $this->makeProgram($model);
        $program = $program->withExceptionHandler(static function (\Throwable $t) use (&$caught): void {
            $caught[] = $t->getMessage();
        });

        $this->runExec($program, new ExecRequest(
            ['true'],
            true,
            static fn (int $exit, string $out, string $err, ?\Throwable $error): ?Msg => throw new \RuntimeException('complete-boom'),
        ));

        $this->assertSame(['complete-boom'], $caught, 'the user completion is a routeThrowable() seat');
        $this->assertInstanceOf(ExecMsg::class, $model->seen[0] ?? null, 'the default ExecMsg must still reach the model');
        $this->assertInstanceOf(ExceptionMsg::class, $model->seen[1] ?? null, 'the throw must surface as an ExceptionMsg');
        $this->assertSame('complete-boom', $model->seen[1]->exception->getMessage());
        $this->assertCount(2, $model->seen, 'nothing else may be dispatched');
    }

    public function testNonThrowingOnCompleteStillDispatchesItsMsgAfterExecMsg(): void
    {
        $model = new ExecTrustProbeModel();
        [$program, $writer] = $this->makeProgram($model);

        $marker = new class implements Msg {};
        $this->runExec($program, new ExecRequest(
            ['true'],
            true,
            static fn (int $exit, string $out, string $err, ?\Throwable $error): Msg => $marker,
        ));

        $this->assertInstanceOf(ExecMsg::class, $model->seen[0] ?? null);
        $this->assertSame($marker, $model->seen[1] ?? null, 'the completion Msg follows the default ExecMsg');
    }

    // ─── (b) sugar-core-010: trust split ───────────────────────────────────

    public function testArgvArmNeverReachesTheShell(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX metacharacter semantics only');
        }
        $model = new ExecTrustProbeModel();
        [$program, $writer] = $this->makeProgram($model);

        // A shell would split this on ';' and run `echo pwned`; the argv
        // arm hands the whole string to printf as ONE argument.
        $this->runExec($program, new ExecRequest(['printf', 'hello; echo pwned'], true));

        $exec = $model->seen[0] ?? null;
        $this->assertInstanceOf(ExecMsg::class, $exec);
        $this->assertSame(0, $exec->exitCode);
        $this->assertSame('hello; echo pwned', $exec->stdout, 'the metacharacter must land verbatim, never interpreted');
    }

    public function testExecArgvAndExecShellRecordProvenance(): void
    {
        $argvReq  = (Cmd::execArgv(['ls', '-la']))();
        $shellReq = (Cmd::execShell('ls -la'))();
        $this->assertInstanceOf(ExecRequest::class, $argvReq);
        $this->assertInstanceOf(ExecRequest::class, $shellReq);
        $this->assertSame(ExecRequest::TRUST_ARGV, $argvReq->trust);
        $this->assertSame(ExecRequest::TRUST_SHELL, $shellReq->trust);
    }

    public function testLegacyExecDerivesTrustFromTheCommandType(): void
    {
        // Pre-split callers (TabScopeTest's `new ExecRequest('printf ready')`,
        // the closed-descriptor probe family) keep their meaning: the
        // discriminator derives from the union arm when not named.
        $this->assertSame(ExecRequest::TRUST_ARGV, (new ExecRequest(['true']))->trust);
        $this->assertSame(ExecRequest::TRUST_SHELL, (new ExecRequest('true'))->trust);
        $this->assertSame(ExecRequest::TRUST_ARGV, (Cmd::exec(['ls']))()->trust);
        $this->assertSame(ExecRequest::TRUST_SHELL, (Cmd::exec('ls'))()->trust);
    }

    // ─── (c) sugar-core-038: credential redaction ──────────────────────────

    public function testProcOpenFailureMessageNeverCarriesTheCommandLine(): void
    {
        $model = new ExecTrustProbeModel();
        [$program, $writer] = $this->makeProgram($model);

        // Measured: proc_open() returns false for an argv list whose first
        // element is not an executable, so this reaches the redacted throw.
        $this->runExec($program, new ExecRequest(['no-such-binary-xyz', 'hunter2'], true));

        $exec = $model->seen[0] ?? null;
        $this->assertInstanceOf(ExecMsg::class, $exec);
        $this->assertNotNull($exec->error, 'the failed spawn must surface as an error on the ExecMsg');
        $message = $exec->error->getMessage();
        $this->assertStringNotContainsString('hunter2', $message, 'a credential token must never ride the failure message');
        $this->assertStringContainsString('no-such-binary-xyz', $message, 'the program basename stays for diagnosis');
    }

    public function testExecFailureLabelRedactsShellLinesAndStaysCapped(): void
    {
        $label = new \ReflectionMethod(Program::class, 'execFailureLabel');
        $label->setAccessible(true);

        $this->assertSame(
            'mysql (+3 args)',
            $label->invoke(null, 'mysql --user=root --password=hunter2 appdb'),
            'a shell line is reduced to program + arg count',
        );
        $this->assertSame('vim', $label->invoke(null, 'vim'));
        $this->assertSame('cat (+1 args)', $label->invoke(null, ['cat', '/tmp/x']));
        $this->assertSame('<empty command>', $label->invoke(null, ''));

        $long = $label->invoke(null, ['runner', str_repeat('a', 200)]);
        $this->assertLessThanOrEqual(83, strlen($long), 'label + ellipsis is length-capped');
        $this->assertStringNotContainsString(str_repeat('a', 100), $long);
    }

    public function testDeadlineMessageUsesTheRedactedLabel(): void
    {
        // Source pin: the deadline throw must feed execFailureLabel(), not
        // the raw command — the behavioral shape is the same ExecMsg error
        // slot the proc_open arm above proves.
        $src = (string) file_get_contents(\dirname(__DIR__) . '/src/Program.php');
        $this->assertSame(
            1,
            preg_match('/exec_deadline_exceeded.*?\'cmd\'\s*=>\s*self::execFailureLabel\(\$cmd\)/s', $src),
            'the deadline message must interpolate the redacted label only',
        );
        $this->assertStringNotContainsString("implode(' ', \$cmd)", $src);
    }
}
