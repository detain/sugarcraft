<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\ColorProfile\AsyncProbe;
use SugarCraft\ColorProfile\ColorProfile;
use SugarCraft\ColorProfile\Probe;
use SugarCraft\ColorProfile\Probe\InfocmpBinary;

/**
 * @covers \SugarCraft\ColorProfile\Probe
 *
 * cp-S06 (sugar-colorprofile-003): every row answers from a hermetic injected
 * map — a NON-EMPTY array REPLACES the ambient environment entirely
 * ({@see \SugarCraft\ColorProfile\Env::resolve()}), so this suite no longer
 * mutates the real process environment at all. The old setUp/tearDown saved,
 * unset and restored twelve keys through the process-environment API; a pin
 * that forgot the dance (or a developer shell exporting FORCE_COLOR) could
 * leak a verdict into the next test. With injected maps each case carries its
 * own world and the ambient one is never touched.
 */
final class ProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // CP-02 hermeticity: drain the shared exec statics (without this the
        // per-TERM dump memo survives method — and file — boundaries) and
        // point the binary sniff at its ABSENT sentinel so phase-2 never
        // execs the host infocmp. The rows below then answer from the env
        // ladder alone: a host whose terminfo entries carry a name-position
        // Tc/RGB (kitty and ghostty ship those; some distros graft Tc onto
        // xterm-256color) can no longer flip an Ansi256 expectation to
        // TrueColor here. Genuine terminfo-promotion coverage stays
        // fixture-driven where it already lives (InfocmpEnvPurityTest's
        // stuffed Tc-printer) — it is not duplicated here.
        Probe::resetForTesting();
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, '');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Drain the stuffed sentinel + any recorded miss so the next suite
        // inherits a clean door (the in-suite hermetic idiom, CP-26 wave).
        Probe::resetForTesting();
        AsyncProbe::resetForTesting();
    }

    /**
     * @return array<string, array{0: array<string, string|null>, 1: ColorProfile}>
     */
    public static function colorProfileProvider(): array
    {
        return [
            // 1. CLICOLOR_FORCE=1 → TrueColor (overrides everything below)
            'clicolor_force_1 returns TrueColor' => [
                ['CLICOLOR_FORCE' => '1', 'TERM' => 'dumb', 'NO_COLOR' => '1'],
                ColorProfile::TrueColor,
            ],

            // 2. NO_COLOR set (any value) → Ascii (colorless rung — CP-05)
            'no_color set returns ascii' => [
                ['NO_COLOR' => '1', 'COLORTERM' => 'truecolor'],
                ColorProfile::Ascii,
            ],
            // no-color.org: NO_COLOR="" is UNSET — falls through (flipped with MT2;
            // since CP-10 the fall-through lands on the colorless floor).
            'no_color empty string is unset' => [
                ['NO_COLOR' => ''],
                ColorProfile::Ascii,
            ],

            // 3. CLICOLOR=0 → Ascii (colorless rung — CP-05)
            'clicolor_0 returns ascii' => [
                ['CLICOLOR' => '0'],
                ColorProfile::Ascii,
            ],

            // 4. TERM=dumb → Ascii (colorless rung — CP-05)
            'term_dumb returns ascii' => [
                ['TERM' => 'dumb'],
                ColorProfile::Ascii,
            ],

            // 5. COLORTERM=truecolor|24bit → TrueColor; yes → Ansi256 (CP-09)
            'colorterm_24bit returns TrueColor' => [
                ['COLORTERM' => '24bit'],
                ColorProfile::TrueColor,
            ],
            'colorterm_truecolor returns TrueColor' => [
                ['COLORTERM' => 'truecolor'],
                ColorProfile::TrueColor,
            ],
            'colorterm_yes returns Ansi256' => [
                ['COLORTERM' => 'yes'],
                ColorProfile::Ansi256,
            ],

            // 6. WT_SESSION set → TrueColor (Windows Terminal)
            'wt_session set returns TrueColor' => [
                ['WT_SESSION' => '1'],
                ColorProfile::TrueColor,
            ],

            // 7. GOOGLE_CLOUD_SHELL=true → TrueColor
            'google_cloud_shell true returns TrueColor' => [
                ['GOOGLE_CLOUD_SHELL' => 'true'],
                ColorProfile::TrueColor,
            ],

            // 8. TMUX set + screen → Ansi256
            'tmux set with screen returns Ansi256' => [
                ['TMUX' => '1234', 'TERM' => 'screen-256color'],
                ColorProfile::Ansi256,
            ],
            'tmux set with tmux → Ansi256' => [
                ['TMUX' => '1234', 'TERM' => 'tmux-256color'],
                ColorProfile::Ansi256,
            ],
            // 8. STY set + screen → Ansi256
            'sty set with screen returns Ansi256' => [
                ['STY' => '1234', 'TERM' => 'screen-256color'],
                ColorProfile::Ansi256,
            ],
            // 8. TMUX set but xterm-256color → falls through to Ansi256 via rule 9
            'tmux set with xterm-256color returns Ansi256' => [
                ['TMUX' => '1234', 'TERM' => 'xterm-256color'],
                ColorProfile::Ansi256,
            ],

            // 9. TERM=xterm-kitty → Ansi256
            'term_xterm_kitty returns Ansi256' => [
                ['TERM' => 'xterm-kitty'],
                ColorProfile::Ansi256,
            ],
            // 9. TERM=xterm-ghostty → Ansi256
            'term_xterm_ghostty returns Ansi256' => [
                ['TERM' => 'xterm-ghostty'],
                ColorProfile::Ansi256,
            ],
            // 9. TERM=*-256color → Ansi256
            'term_something_256color returns Ansi256' => [
                ['TERM' => 'xterm-256color'],
                ColorProfile::Ansi256,
            ],
            'term_screen_256color returns Ansi256' => [
                ['TERM' => 'screen-256color'],
                ColorProfile::Ansi256,
            ],

            // 10. TERM=xterm* → Ansi
            'term_xterm returns Ansi' => [
                ['TERM' => 'xterm'],
                ColorProfile::Ansi,
            ],
            'term_xterm_color returns Ansi' => [
                ['TERM' => 'xterm-color'],
                ColorProfile::Ansi,
            ],
            // 10. TERM=screen* → Ansi
            'term_screen returns Ansi' => [
                ['TERM' => 'screen'],
                ColorProfile::Ansi,
            ],
            // 10. TERM=tmux* → Ansi
            'term_tmux returns Ansi' => [
                ['TERM' => 'tmux'],
                ColorProfile::Ansi,
            ],

            // 11. Default (no TERM set) → colorless floor (CP-10). The
            // explicit null spells "TERM absent" HERMETICALLY: a bare []
            // would mean the ambient world under Env::resolve()'s grammar,
            // and this row must answer identically on every host.
            'default (no term set) floors colorless' => [
                ['TERM' => null],
                ColorProfile::Ascii,
            ],
            // CP-10 known-family parity: vt/linux ride the widened step-13 leg.
            'term_vt100 returns Ansi' => [
                ['TERM' => 'vt100'],
                ColorProfile::Ansi,
            ],
        ];
    }

    /**
     * @covers \SugarCraft\ColorProfile\Probe::colorProfile
     * @dataProvider colorProfileProvider
     */
    public function testColorProfile(array $env, ColorProfile $expected): void
    {
        $this->assertSame($expected, Probe::colorProfile($env));
    }

    /**
     * @covers \SugarCraft\ColorProfile\Probe::isNoColor
     */
    public function testIsNoColor(): void
    {
        $this->assertFalse(Probe::isNoColor(['NO_COLOR' => null]));

        $this->assertTrue(Probe::isNoColor(['NO_COLOR' => '1']));

        // no-color.org: set-but-empty means UNSET (MT2 cure; the old pin
        // disabled color for an exported empty variable).
        $this->assertFalse(Probe::isNoColor(['NO_COLOR' => '']));
    }

    /**
     * @covers \SugarCraft\ColorProfile\Probe::isForceColor
     */
    public function testIsForceColor(): void
    {
        $this->assertFalse(Probe::isForceColor(['CLICOLOR_FORCE' => null]));

        $this->assertTrue(Probe::isForceColor(['CLICOLOR_FORCE' => '1']));

        $this->assertFalse(Probe::isForceColor(['CLICOLOR_FORCE' => '0']));

        // CP-08 (XPLAT-02): the termenv/chafa grammar — the old literal
        // '1'-only reading silently stripped color for the spellings real
        // dotfiles and CI images export.
        $this->assertTrue(Probe::isForceColor(['CLICOLOR_FORCE' => 'true']));

        $this->assertTrue(Probe::isForceColor(['CLICOLOR_FORCE' => 'yes']));

        $this->assertTrue(Probe::isForceColor(['CLICOLOR_FORCE' => 'on']));

        // The empty export is the unset spelling (no-color.org semantics
        // shared with NO_COLOR); '0' stays the only falsy word.
        $this->assertFalse(Probe::isForceColor(['CLICOLOR_FORCE' => '']));
    }

    /**
     * @covers \SugarCraft\ColorProfile\Probe::reducedMotion
     */
    public function testReducedMotion(): void
    {
        $this->assertFalse(Probe::reducedMotion([
            'REDUCE_MOTION' => null,
            'PREFERS_REDUCED_MOTION' => null,
        ]));

        $this->assertTrue(Probe::reducedMotion(['REDUCE_MOTION' => '1']));

        // One variable does not cancel the other: the falsy REDUCE_MOTION
        // spelling yields to the positive PREFERS_REDUCED_MOTION (the
        // accessibility bias, intentional).
        $this->assertTrue(Probe::reducedMotion([
            'REDUCE_MOTION' => '0',
            'PREFERS_REDUCED_MOTION' => '1',
        ]));

        $this->assertFalse(Probe::reducedMotion([
            'REDUCE_MOTION' => null,
            'PREFERS_REDUCED_MOTION' => null,
        ]));
    }

    /**
     * cp-S06 hermetic pins on the async doors: the injected map replaces the
     * ambient world at the chain rung, and the loopless face resolves
     * in-place through the sync surface with the SAME map — so each answer
     * is derived from the argument alone, never from process env.
     */
    public function testAsyncColorProfileAnswersFromInjectedEnvWithoutPutenv(): void
    {
        // NO_COLOR suppression outranks the COLORTERM rung.
        $noColor = null;
        AsyncProbe::colorProfile(null, ['NO_COLOR' => '1', 'COLORTERM' => 'truecolor'])
            ->then(static function (ColorProfile $profile) use (&$noColor): void {
                $noColor = $profile;
            });
        $this->assertSame(ColorProfile::Ascii, $noColor, 'injected NO_COLOR answers the Ascii floor in place');

        // CLICOLOR_FORCE carries a force value on the termenv/chafa grammar.
        $forced = null;
        AsyncProbe::colorProfile(null, ['CLICOLOR_FORCE' => 'yes', 'TERM' => 'dumb'])
            ->then(static function (ColorProfile $profile) use (&$forced): void {
                $forced = $profile;
            });
        $this->assertSame(ColorProfile::TrueColor, $forced, 'injected CLICOLOR_FORCE=yes overrides TERM=dumb');

        // TERM_PROGRAM=iTerm.app rides chain step 8.
        $iterm = null;
        AsyncProbe::colorProfile(null, ['TERM_PROGRAM' => 'iTerm.app', 'TERM' => 'xterm'])
            ->then(static function (ColorProfile $profile) use (&$iterm): void {
                $iterm = $profile;
            });
        $this->assertSame(ColorProfile::TrueColor, $iterm, 'injected TERM_PROGRAM answers TrueColor');
    }

    /**
     * cp-S06: the loopless report door routes its injected map through the
     * TerminalProbe constructor's complete-replacement grammar — the
     * NO_COLOR suppression must terminate the capability ladder from the
     * argument alone, with no process env in sight.
     */
    public function testAsyncReportAnswersFromInjectedEnvWithoutPutenv(): void
    {
        $report = null;
        AsyncProbe::report(null, ['NO_COLOR' => '1', 'TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor'])
            ->then(static function ($r) use (&$report): void {
                $report = $r;
            });

        $this->assertNotNull($report, 'the loopless report settles in place');
        $this->assertTrue($report->has(\SugarCraft\ColorProfile\Probe\Capability::NoColor), 'injected NO_COLOR suppresses the report');
        $this->assertFalse($report->has(\SugarCraft\ColorProfile\Probe\Capability::TrueColor), 'no color rung survives a suppressed world');
    }

    /**
     * @covers \SugarCraft\ColorProfile\Probe::_reset
     */
    public function testResetClearsStaticCache(): void
    {
        // The old body was `_reset(); assertTrue(true)` — a tautology that
        // stayed green no matter what the seam did. Stuff BOTH statics the
        // seam owns, reset, and prove they actually drained. (CP-11 moved
        // the phase-2 verdict table into the exec door; it drains here.)
        $memo = new \ReflectionProperty(InfocmpBinary::class, 'dumpMemo');
        $memo->setValue(null, ['xterm' => "\tTc,\n", 'vt100' => null]);
        $path = new \ReflectionProperty(InfocmpBinary::class, 'path');
        $path->setValue(null, '/usr/bin/infocmp');

        Probe::resetForTesting();

        $this->assertSame([], $memo->getValue(), 'the shared dump memo must drain');
        $this->assertNull($path->getValue(), 'the binary-path memo must drain');
    }

    public function testDeprecatedUnderscoreAliasStillDrainsTheSeam(): void
    {
        // CP-42: `_reset()` survives only as a deprecated delegate. The smoke
        // pins the DELEGATE WIRING, not grandparent behavior — seed the exec
        // door's statics, drain through the alias, observe both empties.
        $memo = new \ReflectionProperty(InfocmpBinary::class, 'dumpMemo');
        $memo->setValue(null, ['alias-term' => null]);
        $path = new \ReflectionProperty(InfocmpBinary::class, 'path');
        $path->setValue(null, '/usr/bin/infocmp');

        Probe::_reset();

        $this->assertSame([], $memo->getValue(), 'the deprecated alias must reach the same drain');
        $this->assertNull($path->getValue(), 'the deprecated alias must clear the path too');
    }
}
