<?php

declare(strict_types=1);

namespace SugarCraft\Mail\Tests\Support;

use React\EventLoop\Loop;
use SugarCraft\Async\ChildRun;
use SugarCraft\Mail\Email;
use SugarCraft\Mail\Support\OffLoopSender;
use PHPUnit\Framework\TestCase;

/**
 * The D11-A send seam: a settled child answers with the transport name on
 * STDOUT, a failing child with its (control-swept) message on STDERR, and a
 * malformed envelope is a protocol refusal. Children here are tiny PHP stubs
 * via the argvOverride seam — no network, no fake transports.
 */
final class OffLoopSenderTest extends TestCase
{
    /**
     * Drives the shared loop until the send promise settles, then returns the
     * resolved transport name or rethrows the rejection.
     *
     * @param \React\Promise\PromiseInterface<string> $promise resolves with the transport name (the send() contract)
     */
    private function settle(\React\Promise\PromiseInterface $promise): string
    {
        /** @var array{0: string, 1: string|\Throwable}|null $outcome */
        $outcome = null;
        $promise->then(
            static function (string $transport) use (&$outcome): void {
                $outcome = ['ok', $transport];
            },
            static function (\Throwable $error) use (&$outcome): void {
                $outcome = ['err', $error];
            },
        );

        $loop = Loop::get();
        $stop = $loop->addPeriodicTimer(0.01, static function () use ($loop, &$outcome): void {
            if ($outcome !== null) {
                $loop->stop();
            }
        });
        $loop->run();
        $loop->cancelTimer($stop);

        $this->assertNotNull($outcome, 'the send promise never settled');
        if ($outcome[0] === 'err') {
            throw $outcome[1];
        }

        return (string) $outcome[1];
    }

    /** @param list<string> $argv */
    private function sendWith(array $argv, ?string $stdin = null): string
    {
        $email = new Email(['me@example.com'], ['you@example.com'], 'subject', 'body');

        return $this->settle(OffLoopSender::send($email, [], null, $argv));
    }

    public function testASuccessfulChildResolvesWithItsTransportName(): void
    {
        $transport = $this->sendWith([PHP_BINARY, '-r', 'fwrite(STDOUT,"smtp\n");']);

        $this->assertSame('smtp', $transport);
    }

    public function testAFailingChildRejectsWithItsStderrText(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $this->sendWith([PHP_BINARY, '-r', 'fwrite(STDERR,"boom");exit(3);']);
    }

    public function testAFailureWithoutStderrTextFallsBackToTheTransportMessage(): void
    {
        $this->expectException(\RuntimeException::class);
        // candy-mail-006: the fallback is catalog copy now, not a raw fragment.
        $this->expectExceptionMessage('Mail transport failed with no error text from the send');

        $this->sendWith([PHP_BINARY, '-r', 'exit(1);']);
    }

    public function testControlBytesNeverRideTheRejectedMessage(): void
    {
        try {
            $this->sendWith([PHP_BINARY, '-r', 'fwrite(STDERR,"li\tne\x1b[31m!");exit(4);']);
            $this->fail('expected a rejection');
        } catch (\RuntimeException $e) {
            $this->assertSame('li ne [31m!', $e->getMessage());
        }
    }

    public function testTheWorkerScriptIsThePackageOwnBin(): void
    {
        $this->assertSame(
            \dirname(__DIR__, 2) . '/bin/candy-mail',
            OffLoopSender::workerPath(),
            'the child re-enters this package through its own CLI'
        );
    }

    public function testAQuotedTransportRefusalSurvivesTheHopUnchanged(): void
    {
        // A config refusal (no host, no key) is the deterministic offline
        // failure a real child will always raise — its message must reach the
        // caller without a double prefix, exactly as the CLI prints it.
        $previousHost = \getenv('CANDY_MAIL_SMTP_HOST');
        $previousKey = \getenv('RESEND_API_KEY');
        \putenv('CANDY_MAIL_SMTP_HOST');
        \putenv('RESEND_API_KEY');
        unset($_ENV['CANDY_MAIL_SMTP_HOST'], $_ENV['RESEND_API_KEY']);

        try {
            $email = new Email(['me@example.com'], ['you@example.com'], 'subject', 'body');
            $this->expectException(\RuntimeException::class);

            $this->settle(OffLoopSender::send($email, []));
        } finally {
            \putenv(false !== $previousHost ? 'CANDY_MAIL_SMTP_HOST=' . $previousHost : 'CANDY_MAIL_SMTP_HOST');
            \putenv(false !== $previousKey ? 'RESEND_API_KEY=' . $previousKey : 'RESEND_API_KEY');
            if (false !== $previousHost) {
                $_ENV['CANDY_MAIL_SMTP_HOST'] = $previousHost;
            }
        }
    }

    public function testTheChildEnvironmentForwardsBothBareApiKeys(): void
    {
        // candy-mail-008: MailgunTransport's ctor reads the bare
        // MAILGUN_API_KEY exactly as ResendTransport reads RESEND_API_KEY,
        // so the closed child allowlist must forward both — identical
        // setups then behave the same on the in-process and off-loop
        // paths. Absence stays absence: nothing is injected, and a name
        // outside the allowlist never rides through.
        $vars = ['RESEND_API_KEY', 'MAILGUN_API_KEY', 'CANDY_NOTMAIL_SECRET'];
        $prior = [];
        foreach ($vars as $name) {
            $prior[$name] = \getenv($name);
            \putenv($name);
            unset($_ENV[$name]);
        }

        try {
            \putenv('RESEND_API_KEY=rs-test-key');
            \putenv('MAILGUN_API_KEY=mg-test-key');
            \putenv('CANDY_NOTMAIL_SECRET=not-forwarded');

            $env = OffLoopSender::childEnvironment();
            $this->assertSame('rs-test-key', $env['RESEND_API_KEY'] ?? null, 'RESEND_API_KEY rides the allowlist');
            $this->assertSame('mg-test-key', $env['MAILGUN_API_KEY'] ?? null, 'MAILGUN_API_KEY rides the allowlist');
            $this->assertArrayNotHasKey('CANDY_NOTMAIL_SECRET', $env, 'the allowlist is closed: an unlisted name never crosses');

            \putenv('MAILGUN_API_KEY');
            unset($_ENV['MAILGUN_API_KEY']);
            $this->assertArrayNotHasKey('MAILGUN_API_KEY', OffLoopSender::childEnvironment(), 'an absent key is not injected');
        } finally {
            foreach ($vars as $name) {
                if (false !== $prior[$name]) {
                    \putenv($name . '=' . $prior[$name]);
                    $_ENV[$name] = $prior[$name];
                } else {
                    \putenv($name);
                    unset($_ENV[$name]);
                }
            }
        }
    }

    public function testAMalformedEnvelopeIsRefusedBeforeAnyDial(): void
    {
        // The real worker refuses when the transport cannot be built, but the
        // envelope must at least carry the attachment through STDIN parsing:
        // a truncated envelope is refused as BAD-ENVELOPE before any dial.
        $result = ChildRun::new([PHP_BINARY, OffLoopSender::workerPath(), OffLoopSender::WORKER_VERB])
            ->withStdin('{not json')
            ->withEnv(OffLoopSender::childEnvironment())
            ->run();

        $this->assertSame(1, $result->exitCode);
        $this->assertStringContainsString('BAD-ENVELOPE', $result->stderr);
    }
}
