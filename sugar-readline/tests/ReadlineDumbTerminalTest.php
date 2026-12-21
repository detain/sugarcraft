<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Input\Event;
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Input\InputDriver;
use SugarCraft\Input\KeyModifier;
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

/**
 * S-23 (findings 023, 093): the pump must read the room. On a TTY with
 * TERM=dumb (or an unrecognized class) no private-mode pushes and no
 * escape frames; on non-TTY sinks Ctrl+L clears below instead of wiping
 * the screen with escapes that corrupt captured streams.
 *
 * S-06 (findings 020, 051, 054) extends the same gate: a Windows console
 * host with no TERM at all is capable when its own environment attests to
 * a real terminal, the trusted family list admits the modern emulators and
 * matches `st` by name rather than by substring, and `ansi` is no longer
 * trusted. Every arm here is behavioural - a real pts child, the actual
 * mode pushes on the transcript - because the classification only exists
 * for a TTY sink.
 *
 * @see \SugarCraft\Readline\Readline::dumbTerminal()
 */
final class ReadlineDumbTerminalTest extends TestCase
{
    /** The bytes a capable terminal is sent at run() entry. */
    private const PASTE_ON = "\x1b[?2004h";
    private const KITTY_PUSH = "\x1b[>1u";

    /**
     * The Windows attestations are always cleared before a case sets its
     * own: this box's environment may carry TERM_PROGRAM (tmux sets it),
     * and a pin that "no TERM means dumb" is only honest when nothing else
     * attests to a terminal.
     */
    private const BLANK_ATTESTATIONS = ['-u WT_SESSION', '-u ConEmuTermName', '-u TERM_PROGRAM'];

    /**
     * @param array<string, string> $envSet   forced for this case only
     * @param list<string>          $envUnset additionally removed
     */
    private function runPtsChild(string $termEnv, array $envSet = [], array $envUnset = []): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('util-linux script(1) harness is Linux-shaped here');
        }
        $probe = trim((string) @shell_exec('command -v script 2>/dev/null'));
        if ($probe === '') {
            $this->markTestSkipped('script(1) unavailable');
        }

        $child = __DIR__ . '/Support/dumb_probe_child.php';
        self::assertFileExists($child);

        // `env` stops parsing options at the first NAME=value word, so every
        // -u must precede every assignment.
        $unsets = array_merge(
            ['-u COLUMNS', '-u LINES'],
            self::BLANK_ATTESTATIONS,
            $envUnset,
            $termEnv === '' ? ['-u TERM'] : [],
        );
        $sets = [];
        foreach ($envSet as $name => $value) {
            $sets[] = $name . '=' . escapeshellarg((string) $value);
        }
        if ($termEnv !== '') {
            $sets[] = 'TERM=' . escapeshellarg($termEnv);
        }
        $session = tempnam(sys_get_temp_dir(), 'srdumb');
        self::assertIsString($session);

        $inner = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child);
        $command = "printf 'hi\\r' | script -q -e -c "
            . escapeshellarg('env ' . implode(' ', $unsets) . ($sets === [] ? '' : ' ' . implode(' ', $sets)) . ' ' . $inner)
            . ' ' . escapeshellarg($session) . ' >/dev/null 2>&1';

        try {
            exec($command);
            $output = (string) file_get_contents($session);
        } finally {
            @unlink($session);
        }

        if (str_contains($output, 'NOTTY')) {
            $this->markTestSkipped('pts harness degraded on this box');
        }

        return $output;
    }

    /**
     * A scripted driver that ends the run on its own: the queue closes with
     * a submitting Enter, so run() returns before any idle null (an
     * exhausted injected driver never EOFs — S-13 hang law).
     *
     * @param list<Event> $events
     */
    private function scriptedDriver(array $events): InputDriver
    {
        return new class($events) implements InputDriver {
            /** @param list<Event> $events */
            public function __construct(private readonly array $events)
            {
            }

            private int $i = 0;

            public function read(): Event|null
            {
                return $this->events[$this->i++] ?? null;
            }
        };
    }

    // (a) classification: only a TTY sink can be dumb

    public function testNullOutputIsNeverDumb(): void
    {
        $method = new \ReflectionMethod(Readline::class, 'dumbTerminal');
        $this->assertNull($method->invoke(null, null));
    }

    public function testNonTtySinkIsNotClassifiedDumb(): void
    {
        // A socket pair is not a TTY: its frames are the artifact, whatever
        // TERM claims. The gate keys on stream_isatty, never on TERM alone.
        $previous = getenv('TERM');
        putenv('TERM=dumb');
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        try {
            $method = new \ReflectionMethod(Readline::class, 'dumbTerminal');
            $this->assertNull($method->invoke(null, $pair[0]));
        } finally {
            if ($previous === false) {
                putenv('TERM');
            } else {
                putenv('TERM=' . $previous);
            }
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    // (b) the interactive truth, via real pts children

    public function testDumbTerminalGetsNoEscapeBytes(): void
    {
        $output = $this->runPtsChild('dumb');
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output, 'the run must complete');
        $this->assertStringNotContainsString("\x1b[", $output, 'TERM=dumb must see zero escape frames');
        $this->assertStringContainsString('> ', $output, 'the plain prompt still paints');
    }

    public function testUnknownTerminalClassAlsoGetsNoEscapeBytes(): void
    {
        // TERM unset: an unknown class is classified escape-unsafe (fail
        // quiet, not fail noisy).
        $output = $this->runPtsChild('');
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output);
        $this->assertStringNotContainsString("\x1b[", $output, 'unset TERM is an unknown class — no escapes');
    }

    public function testKnownTerminalStillGetsEscapeFrames(): void
    {
        // Control leg: the silence above is gating, not a dead pump.
        $output = $this->runPtsChild('xterm-256color');
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output);
        $this->assertStringContainsString("\x1b[", $output, 'a known terminal still gets repaint escapes');
    }

    // (b2) finding 020: a Windows console has no TERM, so the host's own
    // environment is the evidence — consulted before the unset fallback.

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function windowsAttestations(): array
    {
        return [
            'Windows Terminal' => [['WT_SESSION' => '1c4a1a2e-9d3f-4b7a-9a1f-7d2e5f6a7b8c']],
            'ConEmu' => [['ConEmuTermName' => '{8b7f1e2a-0a1b-4c5d-9e8f-1a2b3c4d5e6f}']],
            'iTerm-style TERM_PROGRAM' => [['TERM_PROGRAM' => 'iTerm.app']],
        ];
    }

    #[DataProvider('windowsAttestations')]
    public function testAHostAttestationWithoutTermPushesTheModes(array $envSet): void
    {
        // The footgun the branch closes is not cosmetic: with bracketed
        // paste off, a multi-line paste feeds bare LF bytes that each fire
        // submit. So the pin is the push bytes themselves, not "some escape".
        $output = $this->runPtsChild('', $envSet);
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output);
        $this->assertStringContainsString(self::PASTE_ON, $output, 'an attested console must get the bracketed-paste push');
        $this->assertStringContainsString(self::KITTY_PUSH, $output, 'an attested console must get the kitty disambiguate push');
    }

    public function testAnEmptyAttestationValueAttestsNothing(): void
    {
        // Fail closed: `WT_SESSION=` is a variable that exists and says
        // nothing, so the unset-TERM fallback still applies.
        $output = $this->runPtsChild('', ['WT_SESSION' => '']);
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output);
        $this->assertStringNotContainsString("\x1b[", $output, 'an empty attestation may not open the escape path');
    }

    public function testAnExplicitDumbTermOutranksTheHostAttestation(): void
    {
        // The operator's own verdict wins: TERM=dumb is plain frames even
        // inside Windows Terminal, which is what the finding's safety
        // story needs (no private-mode bytes on a surface told not to take them).
        $output = $this->runPtsChild('dumb', ['WT_SESSION' => '1c4a1a2e-9d3f-4b7a-9a1f-7d2e5f6a7b8c']);
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output);
        $this->assertStringNotContainsString("\x1b[", $output, 'TERM=dumb stays plain even under an attested console');
    }

    // (b3) finding 051: the trusted family list.

    /**
     * @return array<string, array{0: string}>
     */
    public static function trustedTermSpellings(): array
    {
        return [
            'foot' => ['foot'],
            'foot-extra' => ['foot-extra'],
            'wezterm' => ['wezterm'],
            'contour' => ['contour'],
            'iterm' => ['iterm'],
            'st (exact)' => ['st'],
            'st-16color (anchored prefix)' => ['st-16color'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function untrustedTermSpellings(): array
    {
        return [
            // The old free-substring `st` arm admitted all three.
            'contains st mid-word' => ['notusethis'],
            'xst' => ['xst'],
            'test' => ['test'],
            // Finding 054: a baseline ECMA-48 interpreter defines no DEC
            // private modes, so it must not be sent any.
            'ansi' => ['ansi'],
        ];
    }

    #[DataProvider('trustedTermSpellings')]
    public function testATrustedFamilyStillGetsEscapeFrames(string $term): void
    {
        $output = $this->runPtsChild($term);
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output);
        $this->assertStringContainsString("\x1b[", $output, $term . ' is CSI-capable and must not be demoted');
    }

    #[DataProvider('untrustedTermSpellings')]
    public function testAnUntrustedTermReceivesNoModePush(string $term): void
    {
        $output = $this->runPtsChild($term);
        self::assertIsString($output);
        $this->assertStringContainsString('FINAL submitted=', $output, 'the plain path still completes the run');
        $this->assertStringNotContainsString(self::PASTE_ON, $output, $term . ' must not be pushed ?2004h');
        $this->assertStringNotContainsString(self::KITTY_PUSH, $output, $term . ' must not be pushed >1u');
        $this->assertStringNotContainsString("\x1b[", $output, $term . ' rides plain frames entirely');
    }

    // (b4) the rosters themselves, pinned in-process so a box without
    // script(1) still holds the shape of the gate.

    public function testTheAttestedHostRosterNamesTheThreeConsoleSignals(): void
    {
        $roster = (new \ReflectionClass(Readline::class))->getConstant('CAPABLE_ENV_SIGNALS');
        self::assertIsArray($roster);
        self::assertSame(['WT_SESSION', 'ConEmuTermName', 'TERM_PROGRAM'], $roster);
    }

    public function testTheTrustedFamilyRosterDropsAnsiAndTheBareStSubstring(): void
    {
        $roster = (new \ReflectionClass(Readline::class))->getConstant('CAPABLE_TERM_FAMILIES');
        self::assertIsArray($roster);
        foreach (['foot', 'wezterm', 'contour', 'iterm'] as $modern) {
            self::assertContains($modern, $roster, $modern . ' is fully CSI-capable and belongs on the list');
        }
        self::assertNotContains('ansi', $roster, 'a baseline ECMA-48 interpreter must not be trusted with private modes');
        self::assertNotContains('st', $roster, '`st` is matched by name, never as a free substring');
    }

    // (c) finding 093: Ctrl+L on a sink clears below, never wipes

    public function testCtrlLOnNonTtySinkClearsBelowNotScreen(): void
    {
        $memory = fopen('php://memory', 'w+b');
        self::assertIsResource($memory);

        $driver = $this->scriptedDriver([
            new KeyEvent('l', KeyModifier::ctrl(), "\x0c"),
            new KeyEvent('Enter', KeyModifier::none(), "\r"),
        ]);

        (new Readline($driver))->run(new TextPrompt('> '), $memory);

        rewind($memory);
        $captured = (string) stream_get_contents($memory);
        fclose($memory);

        $this->assertStringNotContainsString("\x1b[2J", $captured, 'the scene clear must not reach a log sink');
        $this->assertStringContainsString("\x1b[0J", $captured, 'clear-below keeps frames flowing');
    }

    // (d) plain painter

    public function testPlainViewStripsEscapeSequences(): void
    {
        $method = new \ReflectionMethod(Readline::class, 'plainView');
        $styled = "\x1b[1;36mName:\x1b[0m \x1b[7m\x1b[0m";
        $this->assertSame('Name: ', $method->invoke(null, $styled));
    }
}
