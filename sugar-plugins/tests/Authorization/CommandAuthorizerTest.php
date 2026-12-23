<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerException;
use SugarCraft\Plugins\Authorization\AuthorizerFailure;
use SugarCraft\Plugins\Authorization\CommandAuthorizer;
use SugarCraft\Plugins\Authorization\DetachedCommand;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Tests\Support\Scratch;
use SugarCraft\Plugins\Tests\Support\Settle;

/** Runs real programs: small shell scripts that touch nothing outside the test's own directory. */
final class CommandAuthorizerTest extends TestCase
{
    private const YES = '{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"},"grants":["role:staff"]}';

    private string $dir;
    private StreamSelectLoop $loop;

    protected function setUp(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('The programs of this test are shell scripts.');
        }
        $this->dir = Scratch::dir('authorizer');
        $this->loop = new StreamSelectLoop();
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    private function script(string $body): string
    {
        $path = Scratch::put($this->dir . '/lookup-' . \bin2hex(\random_bytes(4)), "#!/bin/sh\n{$body}\n");
        \chmod($path, 0700);

        return $path;
    }

    private static function jane(): PersonIdentity
    {
        return new PersonIdentity('msteams', 't-1', 'u-1', 'jane@example.com', 'jane@example.com', 'Jane');
    }

    private function ask(CommandAuthorizer $authorizer, ?PersonIdentity $person = null, ?string $pinned = null): AuthorizerAnswer|\Throwable
    {
        $settled = null;
        $authorizer->authorize($person ?? self::jane(), $pinned)->then(
            static function (AuthorizerAnswer $answer) use (&$settled): void {
                $settled = $answer;
            },
            static function (\Throwable $e) use (&$settled): void {
                $settled = $e;
            },
        );
        self::assertTrue(Settle::await($this->loop, 20_000, static function () use (&$settled): bool {
            return $settled !== null;
        }), 'the lookup never settled');

        return $settled;
    }

    private function lookup(string $script, float $timeout = 10.0): AuthorizerAnswer|\Throwable
    {
        return $this->ask(new CommandAuthorizer([$script], $timeout, $this->loop));
    }

    public function testReadsTheAnswerOfAProgram(): void
    {
        $answer = $this->lookup($this->script("cat >/dev/null; echo '" . self::YES . "'"));

        self::assertInstanceOf(AuthorizerAnswer::class, $answer);
        self::assertSame('42', $answer->account);
        self::assertSame(['role:staff'], $answer->grants);
    }

    public function testTheProgramGetsTheRequestOnStdinAndNothingInItsArguments(): void
    {
        $script = $this->script("cat > '{$this->dir}/stdin'; printf '%s\\n' \"\$@\" > '{$this->dir}/argv'; echo '" . self::YES . "'");
        $person = new PersonIdentity('msteams', 't-1', 'u-1', "x'\$(touch\${IFS}pwned)'@example.com", null, '$(touch pwned); `id`');
        $authorizer = new CommandAuthorizer([$script, '--flag=$(touch pwned)', '; touch pwned'], 10.0, $this->loop);
        $this->ask($authorizer, $person, '42');

        $request = \json_decode((string) \file_get_contents($this->dir . '/stdin'), true);
        self::assertSame('u-1', $request['userId']);
        self::assertSame('$(touch pwned); `id`', $request['name']);
        self::assertSame('42', $request['pinnedAccount']);
        self::assertSame("--flag=\$(touch pwned)\n; touch pwned\n", \file_get_contents($this->dir . '/argv'), 'no shell may read the argument list');
    }

    public function testTheProgramSeesNothingOfTheBotsEnvironmentOrWorkspace(): void
    {
        \putenv('SUGAR_PLUGINS_TEST_TOKEN=hunter2');
        try {
            $this->lookup($this->script("env > '{$this->dir}/env'; pwd > '{$this->dir}/cwd'; cat >/dev/null; echo '" . self::YES . "'"));
        } finally {
            \putenv('SUGAR_PLUGINS_TEST_TOKEN');
        }

        $names = \array_map(static fn (string $line): string => \explode('=', $line)[0], \file($this->dir . '/env', \FILE_IGNORE_NEW_LINES) ?: []);
        // The shell adds PWD, SHLVL and _ by itself.
        self::assertSame([], \array_values(\array_diff($names, ['PATH', 'LANG', 'PWD', 'OLDPWD', 'SHLVL', '_'])));
        self::assertSame("/\n", \file_get_contents($this->dir . '/cwd'));
    }

    /** @return iterable<string, array{string, AuthorizerFailure}> */
    public static function failures(): iterable
    {
        yield 'no output' => ['cat >/dev/null', AuthorizerFailure::Malformed];
        yield 'text around the answer' => ["echo hello; echo '" . self::YES . "'", AuthorizerFailure::Malformed];
        yield 'a yes with exit status 1' => ["echo '" . self::YES . "'; exit 1", AuthorizerFailure::Failed];
        yield 'killed by a signal' => ["echo '" . self::YES . "'; kill -9 \$\$", AuthorizerFailure::Failed];
        yield 'too long' => ["head -c 70000 /dev/zero | tr '\\0' ' '; echo '" . self::YES . "'", AuthorizerFailure::TooLong];
        yield 'endless output' => ['while :; do echo xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx; done', AuthorizerFailure::TooLong];
        yield 'a process that keeps the output open' => ["sleep 60 & echo '" . self::YES . "'", AuthorizerFailure::LeftProcesses];
    }

    #[DataProvider('failures')]
    public function testAFailingProgramIsAnErrorAndNeverAnAnswer(string $body, AuthorizerFailure $failure): void
    {
        $error = $this->lookup($this->script($body));

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertSame($failure, $error->failure);
    }

    public function testWhatTheProgramPrintsStaysOutOfTheMessage(): void
    {
        $error = $this->lookup($this->script("echo 'password hunter2' >&2; echo hunter2; exit 3"));

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertStringContainsString('status 3', $error->getMessage());
        self::assertStringNotContainsString('hunter2', $error->getMessage());
        self::assertStringNotContainsString($this->dir, $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    public function testMuchErrorOutputDoesNotSpoilAnAnswer(): void
    {
        $answer = $this->lookup($this->script("cat >/dev/null; head -c 200000 /dev/zero >&2; echo '" . self::YES . "'"));

        self::assertInstanceOf(AuthorizerAnswer::class, $answer);
    }

    public function testAProgramThatDoesNotExistIsAnError(): void
    {
        $error = $this->lookup($this->dir . '/missing');

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertStringNotContainsString($this->dir, $error->getMessage());
    }

    public function testAHangingProgramIsKilledWithEverythingItStarted(): void
    {
        // Neither the shell nor its child reacts to the polite signal.
        $script = $this->script("trap '' TERM; (trap '' TERM; echo \$\$ > '{$this->dir}/ignored'; exec sleep 300) & echo \"\$\$ \$!\" > '{$this->dir}/pids'; wait");
        $error = $this->lookup($script, 0.5);

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertSame(AuthorizerFailure::TimedOut, $error->failure);
        $this->assertGone(\explode(' ', \trim((string) \file_get_contents($this->dir . '/pids'))));
    }

    public function testAProcessLeftBehindIsKilledEvenAfterAnAnswer(): void
    {
        $script = $this->script("sleep 300 >/dev/null 2>&1 </dev/null & echo \$! > '{$this->dir}/pids'; echo '" . self::YES . "'");

        self::assertInstanceOf(AuthorizerAnswer::class, $this->lookup($script));
        $this->assertGone([\trim((string) \file_get_contents($this->dir . '/pids'))]);
    }

    public function testTheLoopKeepsRunningDuringALookup(): void
    {
        // The program waits for a file that only a timer of this loop writes.
        $ready = $this->dir . '/ready';
        $script = $this->script("while [ ! -e '{$ready}' ]; do sleep 0.01; done; echo '" . self::YES . "'");
        $this->loop->addTimer(0.05, static fn () => \touch($ready));

        self::assertInstanceOf(AuthorizerAnswer::class, $this->lookup($script, 15.0));
    }

    public function testOnlySoManyProgramsRunAtOnceAndOnlySoManyPeopleWait(): void
    {
        $go = $this->dir . '/go';
        $script = $this->script("echo x >> '{$this->dir}/started'; while [ ! -e '{$go}' ]; do sleep 0.02; done; echo '" . self::YES . "'");
        $authorizer = new CommandAuthorizer([$script], 15.0, $this->loop);

        $answers = 0;
        $busy = 0;
        for ($i = 0; $i < CommandAuthorizer::MAX_RUNNING + CommandAuthorizer::MAX_WAITING + 3; $i++) {
            $authorizer->authorize(new PersonIdentity('msteams', 't', "u-{$i}", 'jane@example.com'), null)->then(
                static function () use (&$answers): void {
                    $answers++;
                },
                static function (AuthorizerException $e) use (&$busy): void {
                    self::assertSame(AuthorizerFailure::Busy, $e->failure);
                    $busy++;
                },
            );
        }
        self::assertSame(3, $busy);

        $started = fn (): int => \count(@\file($this->dir . '/started') ?: []);
        self::assertTrue(Settle::await($this->loop, 15_000, static fn (): bool => $started() >= CommandAuthorizer::MAX_RUNNING));
        self::assertSame(CommandAuthorizer::MAX_RUNNING, $started());

        \touch($go);
        self::assertTrue(Settle::await($this->loop, 60_000, static function () use (&$answers): bool {
            return $answers === CommandAuthorizer::MAX_RUNNING + CommandAuthorizer::MAX_WAITING;
        }));
    }

    public function testClosingKillsWhatRunsAndStartsNothingMore(): void
    {
        $script = $this->script("trap '' TERM; sleep 300 & echo \"\$\$ \$!\" >> '{$this->dir}/pids'; wait");
        $authorizer = new CommandAuthorizer([$script], 60.0, $this->loop);
        $failures = [];
        $ask = static function (int $i) use ($authorizer, &$failures): void {
            $authorizer->authorize(new PersonIdentity('msteams', 't', "u-{$i}", 'jane@example.com'), null)->catch(
                static function (AuthorizerException $e) use (&$failures): void {
                    $failures[] = $e->failure->value;
                },
            );
        };
        $people = CommandAuthorizer::MAX_RUNNING + 3;
        for ($i = 0; $i < $people; $i++) {
            $ask($i);
        }
        $lines = fn (): array => @\file($this->dir . '/pids', \FILE_IGNORE_NEW_LINES) ?: [];
        self::assertTrue(Settle::await($this->loop, 15_000, static fn (): bool => \count($lines()) === CommandAuthorizer::MAX_RUNNING));

        $authorizer->close();
        self::assertSame(\array_fill(0, $people, 'stopped'), $failures, 'settled at once, those still waiting included');
        // Without another turn of the loop, because the bot may be past its last one.
        $pids = \explode(' ', \implode(' ', $lines()));
        $until = \hrtime(true) + 10_000_000_000;
        while (\array_filter($pids, static fn (string $pid): bool => self::isRunning((int) $pid)) !== [] && \hrtime(true) < $until) {
            \usleep(2000);
        }
        $this->assertGone($pids);

        $ask(99);
        self::assertCount($people + 1, $failures);
        $this->loop->run();
        self::assertCount(CommandAuthorizer::MAX_RUNNING, $lines());
    }

    public function testACallerThatGivesUpEndsTheProgram(): void
    {
        $script = $this->script("echo \$\$ > '{$this->dir}/pids'; exec sleep 300");
        $promise = (new CommandAuthorizer([$script], 60.0, $this->loop))->authorize(self::jane(), null);
        $failure = null;
        $promise->catch(static function (AuthorizerException $e) use (&$failure): void {
            $failure = $e->failure;
        });
        self::assertTrue(Settle::await($this->loop, 15_000, fn (): bool => \trim((string) @\file_get_contents($this->dir . '/pids')) !== ''));
        $promise->cancel();

        self::assertSame(AuthorizerFailure::Stopped, $failure);
        $this->assertGone([\trim((string) \file_get_contents($this->dir . '/pids'))]);
    }

    public function testWithoutSetsidPhpItselfDetachesTheProgram(): void
    {
        if (!\function_exists('pcntl_exec')) {
            self::markTestSkipped('needs ext-pcntl');
        }
        [$argv, $leads] = DetachedCommand::wrap([$this->script('ps -o pid= -o pgid= -p $$; printf "%s" "$1"'), 'a b'], []);
        self::assertTrue($leads);
        self::assertSame(\PHP_BINARY, $argv[0]);

        $child = \proc_open($argv, [1 => ['pipe', 'w']], $pipes);
        [$ids, $argument] = \explode("\n", (string) \stream_get_contents($pipes[1]));
        \proc_close($child);
        [$pid, $group] = \preg_split('/\s+/', \trim($ids));
        self::assertSame($pid, $group);
        self::assertSame('a b', $argument);
    }

    /** @param list<string> $pids */
    private function assertGone(array $pids): void
    {
        self::assertNotSame([], $pids);
        foreach ($pids as $pid) {
            self::assertGreaterThan(1, (int) $pid);
            self::assertTrue(
                Settle::await($this->loop, 10_000, static fn (): bool => !self::isRunning((int) $pid)),
                "process {$pid} is still there",
            );
        }
    }

    private static function isRunning(int $pid): bool
    {
        if (!\posix_kill($pid, 0)) {
            return false;
        }
        // An orphan nobody has collected yet still has an entry, but it runs no more.
        $stat = @\file_get_contents("/proc/{$pid}/stat");

        return $stat === false || \preg_match('/\) Z /', $stat) !== 1;
    }
}
