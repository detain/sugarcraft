<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The README advertises `examples/debug.php` and `examples/adapter.php` as
 * the fuller walkthrough of the parser and the adapter, but nothing in this
 * suite executed either one: `php -l` guards syntax only, so an adapter or
 * handler rename would leave the advertised examples dead while every pin
 * stayed green.
 *
 * Both examples are straight-line scripts — they read no STDIN, call no
 * exit() — so each is required in-process under an output buffer and its
 * printed walkthrough is asserted against the event families and adapter
 * behaviours the README names. The anchors below were pinned from the real
 * output of `php examples/debug.php` / `php examples/adapter.php`, not
 * from the prose.
 */
final class ExamplesSmokeTest extends TestCase
{
    public function testDebugExampleWalksEveryAdvertisedEventFamily(): void
    {
        $out = $this->runExample(__DIR__ . '/../examples/debug.php');

        // The README promises one stream per Handler event family: print/CSI,
        // execute, ESC, OSC, OSC 8 raw payloads, DCS, APC, C1 introducers.
        // One section header per family is the walkthrough's shape.
        foreach ([
            '== print + CSI (SGR)',
            '== execute',
            '== ESC (RI)',
            '== OSC (title)',
            '== OSC 8 (raw payload)',
            '== DCS',
            '== APC (kitty frame shape)',
            '== OSC via C1 introducer',
        ] as $anchor) {
            self::assertStringContainsString(
                $anchor,
                $out,
                'examples/debug.php no longer prints its "' . $anchor . '" walkthrough section',
            );
        }

        // Three content anchors carry the semantic promises the prose makes:
        // OSC 8 arrives RAW on the handler path (the adapter decodes it, see
        // the other example), the APC frame logs under its own kind, and the
        // C1 introducer dispatches the same osc payload an ESC-introduced
        // frame would — without an ESC.
        self::assertStringContainsString("-> [osc] '8;id=x;https://example.org'", $out);
        self::assertStringContainsString("-> [apc] 'Gf=1;AAA'", $out);
        self::assertStringContainsString("-> [osc] '0;title via C1'", $out);
    }

    public function testAdapterExampleDrivesTheThreeAdvertisedBehaviours(): void
    {
        $out = $this->runExample(__DIR__ . '/../examples/adapter.php');

        // 1. DECSET multi-mode fan-out: `CSI ? 1000 ; 1006 h` calls decset()
        //    once per mode parameter, private-marker prefix byte on every call.
        self::assertStringContainsString('== DECSET fan-out: CSI ? 1000 ; 1006 h', $out);
        self::assertStringContainsString('-> decset(1000, prefix=0x3F (?))', $out);
        self::assertStringContainsString('-> decset(1006, prefix=0x3F (?))', $out);

        // 2. The OSC 8 open/close decode out of the raw oscDispatch payload.
        self::assertStringContainsString("-> hyperlink('https://example.org', id: 'cr') — open", $out);
        self::assertStringContainsString("-> hyperlink('') — close", $out);

        // 3. The sieve and its $fallback escape hatch: the no-fallback section
        //    proves the header exists, and the fallback section proves BEL and
        //    the ESC family surface again once a fallback Handler is wired.
        self::assertStringContainsString('== The sieve: BEL + ESC family, no fallback', $out);
        self::assertStringContainsString('-> fallback recovered [execute] 7', $out);
        self::assertStringContainsString('-> fallback recovered [esc] {"final":77,"intermediate":0}', $out);
    }

    /**
     * Require one example and return its stdout. `require` (not a subprocess)
     * is safe here because both scripts terminate on their own — verified at
     * the time this guard was written — and the lib's autoload chain is
     * idempotent under a second `require` from inside the example.
     */
    private function runExample(string $path): string
    {
        self::assertFileExists($path);

        ob_start();
        try {
            require $path;
        } finally {
            $out = (string) ob_get_clean();
        }

        self::assertNotSame('', $out, basename($path) . ' printed nothing — the walkthrough died silently');

        return $out;
    }
}
