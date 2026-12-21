<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Middleware\Auth;

use SugarCraft\SshServer\CancellationException;
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\DeadlineExceededException;
use SugarCraft\SshServer\Middleware\Auth\KeyboardInteractive;
use SugarCraft\SshServer\Session;
use PHPUnit\Framework\TestCase;

final class KeyboardInteractiveTest extends TestCase
{
    private function session(): Session
    {
        return new Session(
            user: 'alice', clientHost: '127.0.0.1', clientPort: 1, serverHost: '127.0.0.1',
            serverPort: 22, term: 'xterm', cols: 80, rows: 24, tty: null,
            command: null, lang: 'C.UTF-8',
        );
    }

    private function makeStdin(string $data): mixed
    {
        $s = fopen('php://memory', 'r+');
        $this->assertNotFalse($s);
        fwrite($s, $data);
        rewind($s);
        return $s;
    }

    private function stdout(): array
    {
        $w = fopen('php://memory', 'w+');
        $this->assertNotFalse($w);
        return [$w, fn() => $this->readAll($w)];
    }

    private function readAll($r): string
    {
        rewind($r);
        return (string) stream_get_contents($r);
    }

    private function stderr(): array
    {
        $w = fopen('php://memory', 'w+');
        $this->assertNotFalse($w);
        return [$w, fn() => $this->readAll($w)];
    }

    /**
     * A selectable stdin the audit-054 pins need: a socket pair stays
     * open with no data, which is exactly the dead-but-connected peer
     * the old blocking read parked on forever. The returned closer MUST
     * run in a finally.
     *
     * @return array{resource, resource, callable(): void}
     */
    private function silentPeerStream(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_SOCK_STREAM);
        $this->assertIsArray($pair);
        return [$pair[0], $pair[1], static function () use ($pair): void {
            fclose($pair[0]);
            fclose($pair[1]);
        }];
    }

    public function testAStalledPeerIsRefusedAtTheIdleCapInsteadOfParkingForever(): void
    {
        // Audit sugar-ssh-server-054: a dead-but-connected peer that never
        // sends a newline and never disconnects used to hold the process
        // open indefinitely — LoginGraceTime belongs to the pre-auth
        // exchange and had already expired. The idle cap ends the exchange
        // on the same refusal path an EOF always used.
        [$stdin, $peer, $close] = $this->silentPeerStream();
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Secret?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err,
            promptIdleCap: 0.05,
        );
        $reached = false;
        $started = microtime(true);
        try {
            $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
                $reached = true;
            });
        } finally {
            $close();
        }
        $elapsed = microtime(true) - $started;

        $this->assertFalse($reached, 'a stalled peer must never authenticate');
        $this->assertStringContainsString('Authentication failed', $readErr());
        $this->assertLessThan(2.0, $elapsed, 'the idle cap must end the read, not a parked fgets');
    }

    public function testTheContextDeadlineBringsTheReadWindowDownUnderAFakeClock(): void
    {
        // The deadline arm of the bound, pinned without wall-clock sleeps
        // (S43 policy): the injected clock stands past the context's real
        // deadline, so readLine must refuse the window before select()
        // ever waits. The stream itself is a stalled peer — the shape the
        // deadline exists to survive.
        [$stdin, $peer, $close] = $this->silentPeerStream();
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $base = (float) (new \DateTimeImmutable())->format('U.u');
        $ki = new KeyboardInteractive(
            [['prompt' => 'Secret?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err,
            promptIdleCap: 30.0,
            clock: static fn (): float => $base + 31.0,
        );
        $ctx = Context::background()->withDeadline(new \DateTimeImmutable('+10 seconds'));
        $reached = false;
        $started = microtime(true);
        try {
            $ki->handle($ctx, $this->session(), function () use (&$reached): void {
                $reached = true;
            });
        } finally {
            $close();
        }
        $elapsed = microtime(true) - $started;

        $this->assertFalse($reached);
        $this->assertStringContainsString('Authentication failed', $readErr());
        $this->assertLessThan(
            0.2,
            $elapsed,
            'the fake clock already stands past the deadline — not a single select() slice may elapse',
        );
    }

    public function testAnAnswerArrivingInsideTheWindowCompletesOverASelectableStream(): void
    {
        // The pass-side of the byte read: readiness-driven reads must
        // still assemble the line (including CRLF trim) exactly as the
        // legacy fgets did.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_SOCK_STREAM);
        $this->assertIsArray($pair);
        fwrite($pair[1], "hunter2\r\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Secret?']],
            null,
            stdout: $out,
            stdin: $pair[0],
            stderr: $err,
            promptIdleCap: 5.0,
        );
        $reached = false;
        try {
            $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
                $reached = true;
            });
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }

        $this->assertTrue($reached, 'a timely answer must still authenticate');
    }

    public function testAnOversizedLineIsRefusedOnTheSelectablePathToo(): void
    {
        // The length bound must survive the read rewrite: a peer that
        // writes past MAX_RESPONSE_BYTES without a newline is refused by
        // length, not slurped or waited out.
        [$stdin, $peer, $close] = $this->silentPeerStream();
        $this->assertNotFalse(fwrite($peer, str_repeat('a', KeyboardInteractive::MAX_RESPONSE_BYTES + 1)));
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Secret?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err,
            promptIdleCap: 0.05,
        );
        $reached = false;
        try {
            $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
                $reached = true;
            });
        } finally {
            $close();
        }

        $this->assertFalse($reached);
        $this->assertStringContainsString('Authentication failed', $readErr());
    }

    public function testTheIdleCapDoorRefusesNonPositiveNumbers(): void
    {
        foreach ([0.0, -1.0, \NAN, -\INF] as $bad) {
            $threw = false;
            try {
                new KeyboardInteractive(
                    [['prompt' => 'x']],
                    null,
                    promptIdleCap: $bad,
                );
            } catch (\InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, \sprintf('promptIdleCap(%s) must be refused', \var_export($bad, true)));
        }
    }

    public function testPassesThroughWhenNoValidatorAndAllPromptsAnswered(): void
    {
        $stdin = $this->makeStdin("answer1\nanswer2\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'First?', 'echo' => true], ['prompt' => 'Second?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertTrue($reached);
    }

    public function testACancelledContextAbortsTheExchangeAtThePromptBoundary(): void
    {
        // audit sugar-ssh-server-017: the guard fires before the first
        // fgets too, so a cancelled session never waits on an answer it
        // has disowned. The challenges were already written by handle();
        // the exchange dies as the context's own error — not a silent
        // "auth failed" refusal, and $next is never reached.
        $stdin = $this->makeStdin("answer1\nanswer2\n");
        [$out, $readOut] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'First?', 'echo' => true], ['prompt' => 'Second?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $ctx = Context::background()->withCancelable();
        $this->assertTrue($ctx->cancel());
        $reached = false;

        try {
            $ki->handle($ctx, $this->session(), function () use (&$reached): void {
                $reached = true;
            });
            $this->fail('a dead context must not complete the exchange');
        } catch (CancellationException $e) {
            $this->assertFalse($reached);
            $this->assertStringContainsString('First?', $readOut());
            $this->assertSame('', $readErr());
        }
    }

    public function testAnExpiredDeadlineContextAbortsAsADeadlineErrorNotACancellation(): void
    {
        // The error raised is the chain's own (audit 017): err() on an
        // expired deadline answers DeadlineExceededException, and the
        // challenge loop must forward that identity, not launder it into
        // the bare-cancellation shape.
        $stdin = $this->makeStdin("answer1\nanswer2\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'First?'], ['prompt' => 'Second?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );

        $this->expectException(DeadlineExceededException::class);
        $ki->handle(
            Context::background()->withDeadline(new \DateTimeImmutable('-1 second')),
            $this->session(),
            function (): void {
                $this->fail('a dead context must not reach the next hop');
            }
        );
    }

    public function testRejectsWhenValidatorReturnsFalse(): void
    {
        $stdin = $this->makeStdin("wrong\n");
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Password?']],
            fn($responses) => $responses[0] === 'correct',
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertFalse($reached);
        $this->assertStringContainsString('Authentication failed', $readErr());
    }

    public function testAcceptsWhenValidatorReturnsTrue(): void
    {
        $stdin = $this->makeStdin("correct\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Password?']],
            fn($responses) => $responses[0] === 'correct',
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertTrue($reached);
    }

    public function testStoresResponsesInContext(): void
    {
        $stdin = $this->makeStdin("r1\nr2\nr3\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Q1'], ['prompt' => 'Q2'], ['prompt' => 'Q3']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $receivedCtx = null;
        $ki->handle(Context::background(), $this->session(), function (Context $c, Session $s) use (&$receivedCtx): void {
            $receivedCtx = $c;
        });
        $this->assertNotNull($receivedCtx);
        $responses = $receivedCtx->value('auth.ki.responses');
        $this->assertSame(['r1', 'r2', 'r3'], $responses);
    }

    public function testWritesPromptCountThenPromptsToStdout(): void
    {
        $stdin = $this->makeStdin("\n");
        [$out, $readOut] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Enter PIN:', 'echo' => false]],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $ki->handle(Context::background(), $this->session(), function (): void {});
        $output = $readOut();
        $this->assertStringContainsString('Enter PIN:', $output);
    }

    public function testCallsNextWithDerivedContext(): void
    {
        $stdin = $this->makeStdin("x\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Q?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $original = Context::background()->withValue('existing', 'key');
        $derived = null;
        $ki->handle($original, $this->session(), function (Context $c, Session $s) use (&$derived): void {
            $derived = $c;
        });
        $this->assertNotNull($derived);
        $this->assertSame('key', $derived->value('existing'));
        $this->assertSame(['x'], $derived->value('auth.ki.responses'));
    }

    public function testWritesRfc4256WireFormatWithNameInstructionAndCount(): void
    {
        $stdin = $this->makeStdin("\n");
        [$out, $readOut] = $this->stdout();
        [$err] = $this->stderr();

        $ki = new KeyboardInteractive(
            [['prompt' => 'Enter PIN:', 'echo' => false]],
            null,
            'Login',
            'Please enter your PIN',
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );

        $ki->handle(Context::background(), $this->session(), function (): void {});

        $output = $readOut();
        $lines = explode("\n", rtrim($output, "\n"));

        // RFC 4256: Name, Instruction, NumberOfPrompts, then per-prompt Prompt + Echo flag
        $this->assertSame('Login', $lines[0]);
        $this->assertSame('Please enter your PIN', $lines[1]);
        $this->assertSame('1', $lines[2]);
        $this->assertSame('Enter PIN:', $lines[3]);
        $this->assertSame('false', $lines[4]);
    }

    public function testEchoFlagFalseWrittenForNonEchoPrompt(): void
    {
        $stdin = $this->makeStdin("\n");
        [$out, $readOut] = $this->stdout();
        [$err] = $this->stderr();

        $ki = new KeyboardInteractive(
            [['prompt' => 'Password:', 'echo' => false]],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );

        $ki->handle(Context::background(), $this->session(), function (): void {});

        $output = $readOut();
        // The 'false' flag line must appear after the prompt line.
        $this->assertStringContainsString("Password:\n", $output);
        $this->assertStringContainsString("false\n", $output);
    }

    public function testEchoFlagTrueWrittenForEchoPrompt(): void
    {
        $stdin = $this->makeStdin("\n");
        [$out, $readOut] = $this->stdout();
        [$err] = $this->stderr();

        $ki = new KeyboardInteractive(
            [['prompt' => 'Username:', 'echo' => true]],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );

        $ki->handle(Context::background(), $this->session(), function (): void {});

        $output = $readOut();
        $this->assertStringContainsString("Username:\n", $output);
        $this->assertStringContainsString("true\n", $output);
    }

    public function testMultiPromptWireFormat(): void
    {
        $stdin = $this->makeStdin("a\nb\n");
        [$out, $readOut] = $this->stdout();
        [$err] = $this->stderr();

        $ki = new KeyboardInteractive(
            [
                ['prompt' => 'First:', 'echo' => true],
                ['prompt' => 'Second:', 'echo' => false],
            ],
            null,
            'Auth',
            'Step 1 of 2',
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );

        $ki->handle(Context::background(), $this->session(), function (): void {});

        $output = $readOut();
        $lines = explode("\n", rtrim($output, "\n"));

        $this->assertSame('Auth', $lines[0]);
        $this->assertSame('Step 1 of 2', $lines[1]);
        $this->assertSame('2', $lines[2]);
        $this->assertSame('First:', $lines[3]);
        $this->assertSame('true', $lines[4]);
        $this->assertSame('Second:', $lines[5]);
        $this->assertSame('false', $lines[6]);
    }

    public function testEofMidExchangeRejectsWithoutCallingNext(): void
    {
        // Two prompts, one answer, then EOF — the client hung up.
        $stdin = $this->makeStdin("only-one\n");
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'First?'], ['prompt' => 'Second?']],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertFalse($reached, 'a hung-up exchange must never reach $next');
        $this->assertStringContainsString('Authentication failed', $readErr());
    }

    public function testEofBeforeAnyResponseNeverConsultsValidator(): void
    {
        // Client disconnects without answering: the completeness gate in
        // handle() must reject BEFORE the validator sees a short list.
        $stdin = $this->makeStdin('');
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $validatorConsulted = false;
        $ki = new KeyboardInteractive(
            [['prompt' => 'Password?']],
            function (array $responses) use (&$validatorConsulted): bool {
                $validatorConsulted = true;
                return true;
            },
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertFalse($validatorConsulted, 'short exchange must be rejected before the validator runs');
        $this->assertFalse($reached);
        $this->assertStringContainsString('Authentication failed', $readErr());
    }

    public function testConstructorRefusesANonResourceStdinAtTheBoundary(): void
    {
        // Injected streams are validated in the
        // constructor — a bad stdin fails fast here, not deep inside
        // the first fgets().
        $this->expectException(\InvalidArgumentException::class);

        new KeyboardInteractive(
            [['prompt' => 'Password?']],
            stdin: 'not-a-stream',
        );
    }

    public function testHiddenPromptSaysTheTerminalIsNotSilenced(): void
    {
        $stdin = $this->makeStdin("hunter2\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Password?', 'echo' => false]],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });

        $written = $this->readAll($out);
        $this->assertTrue($reached);
        // The flag is a label; the promise the user needs is the sentence.
        $this->assertStringContainsString('not silenced', $written);
        $this->assertStringNotContainsString('keyboardinteractive.input_visible', $written);
    }

    public function testAnEchoedExchangeNeverClaimsToBeHidden(): void
    {
        $stdin = $this->makeStdin("visible\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Asset tag?', 'echo' => true]],
            null,
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $ki->handle(Context::background(), $this->session(), function (): void {
        });

        // The warning is for hidden input only: attaching it to an ordinary
        // prompt would train everyone to ignore it.
        $this->assertStringNotContainsString('not silenced', $this->readAll($out));
    }

    public function testAnOversizedAnswerRefusesTheExchange(): void
    {
        $asked = [];
        $stdin = $this->makeStdin(str_repeat('a', 5000) . "\n");
        [$out] = $this->stdout();
        [$err, $readErr] = $this->stderr();
        $ki = new KeyboardInteractive(
            [['prompt' => 'Token?']],
            function (array $responses) use (&$asked): bool {
                $asked[] = $responses;
                return true;
            },
            stdout: $out,
            stdin: $stdin,
            stderr: $err
        );
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });

        // A line longer than the bound is refused rather than slurped, and
        // the validator never sees a truncated fragment of a secret.
        $this->assertFalse($reached);
        $this->assertSame([], $asked);
        $this->assertStringContainsString('Authentication failed', $readErr());
    }

    public function testABarePromptStringIsHonoured(): void
    {
        $stdin = $this->makeStdin("answer\n");
        [$out] = $this->stdout();
        [$err] = $this->stderr();
        $ki = new KeyboardInteractive(['Token?'], null, stdout: $out, stdin: $stdin, stderr: $err);
        $reached = false;
        $ki->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });

        $written = $this->readAll($out);
        $this->assertTrue($reached);
        $this->assertStringContainsString('Token?', $written);
    }

    public function testAMalformedChallengeIsRefusedAtConstruction(): void
    {
        // Operator-authored config, so a nonsense entry is a programming
        // error: saying so at construction beats an exchange that cannot
        // complete (audit MINOR 22).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a prompt string');

        new KeyboardInteractive([['test' => 'wrong key']]);
    }
}
