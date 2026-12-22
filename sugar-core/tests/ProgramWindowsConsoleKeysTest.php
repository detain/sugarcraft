<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Tests\Util\Tty\FakeKernel32;
use SugarCraft\Core\Util\Tty\Kernel32Interface;
use SugarCraft\Core\Util\Tty\WindowsBackend;

/**
 * A program that keeps its stdout for data (`$x = candy-scriptui choose a b`)
 * opens the console itself and passes the input side in. Its keys must come
 * from the console's records like everyone else's: select() calls a console
 * readable for a focus or resize record, and the fread() after it blocks the
 * loop until the next key.
 */
final class ProgramWindowsConsoleKeysTest extends TestCase
{
    protected function setUp(): void
    {
        WindowsBackend::resetStaticState();
    }

    protected function tearDown(): void
    {
        WindowsBackend::resetStaticState();
    }

    public function testACallersOwnConsoleStreamIsReadAsRecords(): void
    {
        $fake = new FakeKernel32();
        $fake->setConsoleModeStderr(0x0003);
        WindowsBackend::setTestKernel32($fake);
        $console = WindowsBackend::openTty();
        self::assertNotNull($console);
        $fake->setReadConsoleInputSequence([
            ['type' => Kernel32Interface::WINDOW_BUFFER_SIZE_EVENT],
            ['type' => Kernel32Interface::KEY_EVENT, 'keyDown' => true, 'repeat' => 1, 'vk' => 0x51, 'char' => 0x71, 'ctrl' => 0],
        ]);

        $model = new class () implements Model {
            use SubscriptionCapable;

            public string $typed = '';

            public function init(): ?\Closure
            {
                return null;
            }

            public function update(Msg $msg): array
            {
                if (!$msg instanceof KeyMsg) {
                    return [$this, null];
                }
                $next = clone $this;
                $next->typed .= $msg->rune;

                return [$next, Cmd::quit()];
            }

            public function view(): string
            {
                return 'keys';
            }
        };

        $loop = new StreamSelectLoop();
        $output = fopen('php://memory', 'w+');
        self::assertNotFalse($output);
        $program = new Program($model, new ProgramOptions(
            catchInterrupts: false,
            // The stream under the fake console is this process's stdin, which
            // may well be at its end: only the records can bring the key.
            exitOnStdinEof: false,
            input: $console[0],
            output: $output,
            loop: $loop,
            windowSize: ['cols' => 80, 'rows' => 24],
        ));
        // Reached only when the key never arrives; the test then fails below.
        $loop->addTimer(10.0, static fn () => $program->quit());

        $final = $program->run();

        self::assertObjectHasProperty('typed', $final);
        self::assertSame('q', $final->typed);
    }
}
