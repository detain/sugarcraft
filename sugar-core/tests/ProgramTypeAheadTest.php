<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\LineFeedMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Tests\Support\LoggingModel;
use SugarCraft\Pty\Posix\PosixPtySystem;

/**
 * Until raw mode is on, the terminal turns the Enter key's carriage return into
 * a line feed. Those bytes are read afterwards, when a line feed means Ctrl+J.
 */
final class ProgramTypeAheadTest extends TestCase
{
    public function testAnEnterTypedBeforeRawModeIsAnEnterAndALaterLineFeedIsNot(): void
    {
        if (\PHP_OS_FAMILY === 'Windows' || !is_writable('/dev/ptmx')) {
            $this->markTestSkipped('needs a POSIX pty');
        }
        $pair = (new PosixPtySystem())->open();
        $in = fopen($pair->slave()->path(), 'r+');
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($in);
        $this->assertNotFalse($out);

        // Cooked mode: the driver stores this Enter as a line feed.
        $pair->master()->write("a\r");

        $loop = new StreamSelectLoop();
        $loop->addTimer(0.2, static fn () => $pair->master()->write("b\n\r"));
        $loop->addTimer(5.0, static fn () => $loop->stop()); // safety net
        $program = new Program(new LoggingModel(initCmd: Cmd::tick(0.6, static fn (): Msg => new QuitMsg())), new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: $in,
            output: $out,
            loop: $loop,
        ));

        try {
            $program->run();
        } finally {
            fclose($in);
            fclose($out);
            $pair->master()->close();
        }

        $keys = array_values(array_filter($program->model()->log, static fn (Msg $m): bool => $m instanceof KeyMsg));
        $this->assertSame(
            ['a', 'enter', 'b', 'line feed', 'enter'],
            array_map(static fn (KeyMsg $m): string => $m instanceof LineFeedMsg ? 'line feed' : $m->string(), $keys),
        );
    }
}
