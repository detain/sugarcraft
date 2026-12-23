<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Screen;
use SugarCraft\Core\ScreenStack;
use SugarCraft\Core\SubscriptionCapable;

final class NamedMsg implements Msg
{
    public function __construct(public readonly string $name)
    {
    }
}

/**
 * Immutable, as models are: what it has seen is in the instance update()
 * returns, so a result the program drops is missing from it.
 */
final class SeenNamesModel implements Model
{
    use SubscriptionCapable;

    /**
     * @param \Closure(string, self): ?\Closure $on the Cmd for a message, after whatever it does meanwhile
     * @param list<string>                      $seen
     */
    public function __construct(
        private readonly ?\Closure $initCmd,
        private readonly \Closure $on,
        public readonly array $seen = [],
    ) {
    }

    public function init(): ?\Closure
    {
        return $this->initCmd;
    }

    public function update(Msg $msg): array
    {
        $name = match (true) {
            $msg instanceof NamedMsg => $msg->name,
            $msg instanceof ExceptionMsg => 'failed: ' . $msg->exception->getMessage(),
            default => null,
        };
        if ($name === null) {
            return [$this, null];
        }

        $cmd = ($this->on)($name, $this);

        return [new self($this->initCmd, $this->on, [...$this->seen, $name]), $cmd];
    }

    public function view(): string
    {
        return implode(' ', $this->seen);
    }
}

/**
 * A message that arrives while an update() is running, because user code in it
 * settled a promise the program waits for, is handled when that cycle is over.
 */
final class ProgramMessageDuringUpdateTest extends TestCase
{
    /** @var list<resource> */
    private array $streams = [];

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->streams = [];
    }

    public function testBothTheRunningUpdateAndTheMessageThatCameInItCount(): void
    {
        $deferred = new Deferred();
        $model = new SeenNamesModel(
            Cmd::batch(Cmd::promise(static fn () => $deferred->promise()), Cmd::send(new NamedMsg('tick'))),
            static function (string $name) use ($deferred): ?\Closure {
                if ($name === 'tick') {
                    $deferred->resolve(new NamedMsg('settled'));

                    return Cmd::send(new NamedMsg('from the tick'));
                }

                return $name === 'from the tick' ? Cmd::quit() : null;
            },
        );

        self::assertSame(['tick', 'settled', 'from the tick'], $this->finalModel($model)->seen);
    }

    public function testSeveralKeepTheirOrder(): void
    {
        $deferred = [new Deferred(), new Deferred(), new Deferred()];
        $model = new SeenNamesModel(
            Cmd::batch(
                ...array_map(static fn (Deferred $d): \Closure => Cmd::promise(static fn () => $d->promise()), $deferred),
                ...[Cmd::send(new NamedMsg('tick'))],
            ),
            static function (string $name) use ($deferred): ?\Closure {
                if ($name === 'tick') {
                    $deferred[2]->resolve(new NamedMsg('first'));
                    $deferred[0]->reject(new \RuntimeException('second'));
                    $deferred[1]->resolve(new NamedMsg('third'));
                }

                return $name === 'third' ? Cmd::quit() : null;
            },
        );

        self::assertSame(['tick', 'first', 'failed: second', 'third'], $this->finalModel($model)->seen);
    }

    public function testAMessageIsNotLostWhenTheUpdateItCameInThrows(): void
    {
        $deferred = new Deferred();
        $absorbed = [];
        $model = new SeenNamesModel(
            Cmd::batch(Cmd::promise(static fn () => $deferred->promise()), Cmd::send(new NamedMsg('tick'))),
            static function (string $name) use ($deferred): ?\Closure {
                if ($name === 'tick') {
                    $deferred->resolve(new NamedMsg('settled'));

                    throw new \RuntimeException('broken update');
                }

                return Cmd::quit();
            },
        );

        $final = $this->finalModel($model, static function (\Throwable $t) use (&$absorbed): void {
            $absorbed[] = $t->getMessage();
        });

        self::assertSame(['settled'], $final->seen);
        self::assertSame(['broken update'], $absorbed);
    }

    /** With the default handler a throw still ends the program at once. */
    public function testAThrowNobodyHandlesEndsTheProgramAndLeavesNothingBehind(): void
    {
        $deferred = new Deferred();
        $calls = [];
        $model = new SeenNamesModel(
            Cmd::batch(Cmd::promise(static fn () => $deferred->promise()), Cmd::send(new NamedMsg('tick'))),
            static function (string $name) use ($deferred, &$calls): ?\Closure {
                $calls[] = $name;
                $deferred->resolve(new NamedMsg('settled'));

                throw new \RuntimeException('broken update');
            },
        );
        $loop = new StreamSelectLoop();

        try {
            $this->finalModel($model, null, $loop);
            self::fail('the throw did not come out of run()');
        } catch (\RuntimeException $e) {
            self::assertSame('broken update', $e->getMessage());
        }

        // The loop is shared with other code and goes on after the program.
        $loop->futureTick(static function () use ($loop): void {
            $loop->futureTick(static fn () => $loop->stop());
        });
        $loop->run();
        self::assertSame(['tick'], $calls);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function whoTellsOfIt(): iterable
    {
        yield 'a command without a word for it' => [false, 'failed: broken update'];
        yield 'a command that has its own' => [true, 'the waiting one failed'];
    }

    /**
     * With the default handler: what a message throws that had to wait is its
     * own failure, not that of the command whose result was just handled.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('whoTellsOfIt')]
    public function testAWaitingMessageThatThrowsIsAFailureOfItsOwn(bool $ownWord, string $told): void
    {
        [$running, $waiting] = [new Deferred(), new Deferred()];
        $command = static fn (Deferred $d, ?string $failure): \Closure => static fn (): AsyncCmd => new AsyncCmd(
            $d->promise(),
            onFailure: $failure === null ? null : static fn (): Msg => new NamedMsg($failure),
        );
        $model = new SeenNamesModel(
            Cmd::batch(
                $command($running, 'the running one failed'),
                $command($waiting, $ownWord ? 'the waiting one failed' : null),
                Cmd::tick(0.0, static function () use ($running): ?Msg {
                    $running->resolve(new NamedMsg('running'));

                    return null;
                }),
            ),
            static function (string $name) use ($waiting, $told): ?\Closure {
                if ($name === 'running') {
                    $waiting->resolve(new NamedMsg('waiting'));
                }
                if ($name === 'waiting') {
                    throw new \RuntimeException('broken update');
                }

                return $name === $told ? Cmd::quit() : null;
            },
        );

        self::assertSame(['running', $told], $this->finalModel($model)->seen);
    }

    /** It ends neither the program nor the messages behind it, and a model that cannot take the news is not told for ever. */
    public function testWhatCameBehindAMessageThatThrowsIsHandled(): void
    {
        $deferred = [new Deferred(), new Deferred()];
        $calls = [];
        $model = new SeenNamesModel(
            Cmd::batch(
                ...array_map(static fn (Deferred $d): \Closure => Cmd::promise(static fn () => $d->promise()), $deferred),
                ...[Cmd::send(new NamedMsg('tick'))],
            ),
            static function (string $name) use ($deferred, &$calls): ?\Closure {
                $calls[] = $name;
                if ($name === 'tick') {
                    $deferred[0]->resolve(new NamedMsg('first'));
                    $deferred[1]->resolve(new NamedMsg('second'));
                } elseif ($name !== 'second') {
                    throw new \RuntimeException('no');
                }

                return $name === 'second' ? Cmd::quit() : null;
            },
        );

        self::assertSame(['tick', 'second'], $this->finalModel($model)->seen);
        self::assertSame(['tick', 'first', 'failed: no', 'second'], $calls);
    }

    public function testWhatCameBeforeAQuitIsHandledAndWhatCameAfterItIsNot(): void
    {
        $deferred = [new Deferred(), new Deferred(), new Deferred()];
        $model = new SeenNamesModel(
            Cmd::batch(
                ...array_map(static fn (Deferred $d): \Closure => Cmd::promise(static fn () => $d->promise()), $deferred),
                ...[Cmd::send(new NamedMsg('tick'))],
            ),
            static function (string $name) use ($deferred): ?\Closure {
                if ($name === 'tick') {
                    $deferred[0]->resolve(new NamedMsg('before'));
                    $deferred[1]->resolve(new Msg\QuitMsg());
                    $deferred[2]->resolve(new NamedMsg('after'));
                }

                return null;
            },
        );

        self::assertSame(['tick', 'before'], $this->finalModel($model)->seen);
    }

    /** Each update() brings the next message; a timer still gets its turn. */
    public function testAModelWhoseEveryUpdateBringsAMessageDoesNotStarveTheLoop(): void
    {
        $loop = new StreamSelectLoop();
        $program = null;
        $seen = 0;
        $dispatch = new \ReflectionMethod(Program::class, 'dispatch');
        $model = new SeenNamesModel(
            Cmd::send(new NamedMsg('again')),
            static function (string $name) use (&$program, &$seen, $dispatch): ?\Closure {
                // Far more than the ticks before the timer need.
                if (++$seen < 200_000) {
                    $dispatch->invoke($program, new NamedMsg('again'));
                }

                return null;
            },
        );
        // Not the growing list of the names: only the count matters here.
        $model = new class ($model) implements Model {
            use SubscriptionCapable;

            public function __construct(private readonly SeenNamesModel $inner)
            {
            }

            public function init(): ?\Closure
            {
                return $this->inner->init();
            }

            public function update(Msg $msg): array
            {
                return [$this, $this->inner->update($msg)[1]];
            }

            public function view(): string
            {
                return '';
            }
        };
        $program = new Program($model, $this->options($loop));
        $loop->addTimer(0.0, static fn () => $program->kill());
        $program->run();

        self::assertGreaterThan(0, $seen);
        self::assertLessThan(200_000, $seen);
    }

    public function testAPushedScreenKeepsItsOwnUpdateToo(): void
    {
        $deferred = new Deferred();
        $screen = new SeenNamesModel(
            null,
            static function (string $name) use ($deferred): ?\Closure {
                if ($name === 'tick') {
                    $deferred->resolve(new NamedMsg('settled'));
                }

                return $name === 'settled' ? Cmd::quit() : null;
            },
        );
        $root = new class (
            Cmd::batch(Cmd::promise(static fn () => $deferred->promise()), Cmd::send(new NamedMsg('tick'))),
            (new ScreenStack())->push(new Screen($screen, 'screen')),
        ) implements Model, \SugarCraft\Core\ScreenStackCapable {
            use SubscriptionCapable;

            public function __construct(private readonly \Closure $cmd, public ScreenStack $screens)
            {
            }

            public function screens(): ScreenStack
            {
                return $this->screens;
            }

            public function init(): ?\Closure
            {
                return $this->cmd;
            }

            public function update(Msg $msg): array
            {
                return [$this, null];
            }

            public function view(): string
            {
                return '';
            }
        };
        $loop = new StreamSelectLoop();
        $program = new Program($root, $this->options($loop));
        // The active screen's init() is the one that runs; the root's Cmds go in by hand.
        (new \ReflectionMethod(Program::class, 'scheduleCmd'))->invoke($program, $root->init());
        $guard = $loop->addTimer(10.0, static fn () => $loop->stop());
        $final = $program->run();
        $loop->cancelTimer($guard);

        self::assertInstanceOf($root::class, $final);
        self::assertSame(['tick', 'settled'], $final->screens->current()->model->seen);
    }

    private function finalModel(SeenNamesModel $model, ?\Closure $handler = null, ?StreamSelectLoop $loop = null): SeenNamesModel
    {
        $loop ??= new StreamSelectLoop();
        $program = new Program($model, $this->options($loop));
        if ($handler !== null) {
            $program = $program->withExceptionHandler($handler);
        }
        $guard = $loop->addTimer(10.0, static fn () => $loop->stop());
        try {
            $final = $program->run();
        } finally {
            $loop->cancelTimer($guard);
        }
        self::assertInstanceOf(SeenNamesModel::class, $final);

        return $final;
    }

    private function options(StreamSelectLoop $loop): ProgramOptions
    {
        $sockets = stream_socket_pair(Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        $output = fopen('php://memory', 'w+');
        self::assertNotFalse($output);
        $this->streams = [...$this->streams, ...$sockets, $output];

        return new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: $sockets[0],
            output: $output,
            loop: $loop,
        );
    }
}
