<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Git\TerminalGate;

/**
 * The launcher's terminal gate as a pure truth table (candy-git-055,
 * candy-git-124): a stdout that is no terminal must be REFUSED without ever
 * asking the probe, on every OS - probing there would hijack
 * `candy-git | cat` onto an unrelated screen (and hang a piped test runner
 * that has a controlling terminal or a Windows console). STDOUT/STDIN
 * constants are consumed as identity sentinels by the boot shape; the test
 * passes the real streams as unopened doubles.
 *
 * @internal
 */
final class TerminalGateTest extends TestCase
{
    /** Never called on paths that must refuse blind. */
    private static function explodingProbe(): callable
    {
        return static function (): ?array {
            throw new \LogicException('a stdout that is no terminal must not open one');
        };
    }

    private static function nullProbe(): callable
    {
        return static fn(): ?array => null;
    }

    public function testBothStreamsTerminalsBootUntouched(): void
    {
        $gate = TerminalGate::decide(true, true, false, self::explodingProbe());
        self::assertTrue($gate['boot']);
        self::assertNull($gate['streams'], 'null means STDIN/STDOUT stay as-is');
        self::assertNull($gate['key']);
    }

    /** @return array<string, array{0: bool}> */
    public static function stdinShapes(): array
    {
        return ['stdin is the terminal' => [true], 'stdin is redirected too' => [false]];
    }

    /**
     * The probe would answer on a Windows CI runner: it has a console nobody
     * sits at. Asking it made the program start there and wait for a key.
     *
     * @dataProvider stdinShapes
     */
    public function testAPipedStdoutRefusesNamedlyWithoutProbing(bool $inTty): void
    {
        $gate = TerminalGate::decide(false, $inTty, false, self::explodingProbe());
        self::assertFalse($gate['boot']);
        self::assertSame('cli.piped_stdout', $gate['key']);
    }

    public function testMinttysOwnPipesAreRefusedWithoutBlamingAPipe(): void
    {
        $gate = TerminalGate::decide(false, false, true, self::explodingProbe());
        self::assertFalse($gate['boot']);
        self::assertSame('cli.needs_tty', $gate['key']);
    }

    public function testARedirectedStdinIsRescuedWhenATerminalIsReachable(): void
    {
        $ttyIn = fopen('php://memory', 'rb');
        $ttyOut = fopen('php://memory', 'wb');
        self::assertNotFalse($ttyIn);
        self::assertNotFalse($ttyOut);
        $gate = TerminalGate::decide(true, false, false, static fn(): ?array => [$ttyIn, $ttyOut]);
        self::assertTrue($gate['boot']);
        self::assertNotNull($gate['streams']);
        self::assertSame($ttyIn, $gate['streams'][0], 'the key channel is rescued');
        self::assertSame(STDOUT, $gate['streams'][1], 'a real tty stdout is kept, not swapped');
    }

    public function testARedirectedStdinNamesTheMissingEndWhenNoTerminalIs(): void
    {
        $gate = TerminalGate::decide(true, false, false, self::nullProbe());
        self::assertFalse($gate['boot']);
        self::assertSame('cli.needs_tty_input', $gate['key'], 'the output end is fine - say which end is missing');
    }
}
