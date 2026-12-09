<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Support;
use SugarCraft\Clipboard\Terminal;

final class TerminalTest extends TestCase
{
    /** @return array<string,string> */
    private static function env(array $overrides = []): array
    {
        $base = [];
        foreach (Terminal::snapshotEnvironment() as $key => $default) {
            $base[$key] = '';
        }

        return array_merge($base, $overrides);
    }

    public function testHeadlineAcceptedFamilies(): void
    {
        foreach (['iTerm.app', 'WezTerm', 'kitty', 'ghostty'] as $program) {
            $terminal = Terminal::new(self::env(['TERM_PROGRAM' => $program]), null, true);
            self::assertSame(Support::Accepted, $terminal->detect(), $program);
        }
    }

    public function testWindowsTerminalIsAccepted(): void
    {
        $terminal = Terminal::new(self::env(['WT_SESSION' => 'a-guid']), null, true);
        self::assertSame(Support::Accepted, $terminal->detect());
    }

    public function testNamedTermValuesAreAccepted(): void
    {
        foreach (['xterm-kitty', 'alacritty', 'foot', 'foot-direct', 'wezterm', 'contour', 'xterm-ghostty', 'wxterm'] as $term) {
            $terminal = Terminal::new(self::env(['TERM' => $term]), null, true);
            self::assertSame(Support::Accepted, $terminal->detect(), $term);
        }
    }

    public function testDumbTerminalIsRefused(): void
    {
        $terminal = Terminal::new(self::env(['TERM' => 'dumb']), null, true);
        self::assertSame(Support::Refused, $terminal->detect());
    }

    public function testAppleTerminalIsRefusedBecauseItIgnoresOsc52(): void
    {
        $terminal = Terminal::new(self::env(['TERM_PROGRAM' => 'Apple_Terminal']), null, true);
        self::assertSame(Support::Refused, $terminal->detect());
    }

    public function testNonTtyStdoutIsRefusedBeforeAnyEnvironmentLookup(): void
    {
        // No pty means nowhere credible for the escape sequence to land.
        $terminal = Terminal::new(self::env(['TERM_PROGRAM' => 'iTerm.app']), null, false);
        self::assertSame(Support::Refused, $terminal->detect());
        self::assertStringContainsString('not a terminal', $terminal->reason());
    }

    public function testOverrideWinsOverEverythingIncludingNoTty(): void
    {
        $terminal = Terminal::new(self::env(['TERM' => 'dumb']), Support::Accepted, false);
        self::assertSame(Support::Accepted, $terminal->detect());
        self::assertStringContainsString('override', $terminal->reason());
    }

    public function testTmuxIsConditional(): void
    {
        // Bare tmux: OSC 52 only escapes if set-clipboard is configured; the native
        // 'tmux load-buffer' chain is the credible route.
        $tmuxed = Terminal::new(self::env(['TMUX' => '/tmp/tmux-1000/default,123,0']), null, true);
        self::assertSame(Support::Conditional, $tmuxed->detect());

        $programmatic = Terminal::new(self::env(['TERM_PROGRAM' => 'tmux']), null, true);
        self::assertSame(Support::Conditional, $programmatic->detect());
        self::assertStringContainsString('tmux', $programmatic->reason());
    }

    public function testScreenIsConditional(): void
    {
        $terminal = Terminal::new(self::env(['STY' => '512.pts-0.host']), null, true);
        self::assertSame(Support::Conditional, $terminal->detect());
    }

    public function testVscodeIsConditional(): void
    {
        $terminal = Terminal::new(self::env(['TERM_PROGRAM' => 'vscode']), null, true);
        self::assertSame(Support::Conditional, $terminal->detect());
    }

    public function testBareXtermIsConditionalPendingAllowWindowOps(): void
    {
        $terminal = Terminal::new(self::env(['TERM' => 'xterm-256color']), null, true);
        self::assertSame(Support::Conditional, $terminal->detect());
        self::assertStringContainsString('allowWindowOps', $terminal->reason());
    }

    public function testUnrecognisedTerminalIsUnknown(): void
    {
        $terminal = Terminal::new(self::env(['TERM' => 'vt100']), null, true);
        self::assertSame(Support::Unknown, $terminal->detect());
    }

    public function testTmuxBeatsAnAcceptedEmulatorNameBecausePassthroughIsTheGate(): void
    {
        $terminal = Terminal::new(self::env([
            'TMUX' => '/tmp/tmux-1000/default,123,0',
            'TERM_PROGRAM' => 'iTerm.app',
        ]), null, true);
        self::assertSame(Support::Conditional, $terminal->detect());
    }

    public function testWithoutExplicitTtyAnswerTheRealStreamDecides(): void
    {
        // stdoutIsTty null resolves stream_isatty(STDOUT) at detect() time; whatever the
        // answer, the verdict must be one of the two consistent shapes.
        $isTty = stream_isatty(STDOUT);
        $terminal = Terminal::new(self::env(['TERM_PROGRAM' => 'iTerm.app']), null, null);
        self::assertSame($isTty ? Support::Accepted : Support::Refused, $terminal->detect());
    }

    public function testImmutability(): void
    {
        $original = Terminal::new(self::env(['TERM' => 'vt100']), null, true);
        $pinned = $original->withOsc52Support(Support::Accepted);
        self::assertNotSame($original, $pinned);
        self::assertSame(Support::Unknown, $original->detect());
        self::assertSame(Support::Accepted, $pinned->detect());

        $withTty = $original->withStdoutIsTty(false);
        self::assertSame(Support::Refused, $withTty->detect());
        self::assertSame(Support::Unknown, $original->detect());
    }

    public function testEnvironmentAccessorReturnsTheSnapshot(): void
    {
        $terminal = Terminal::new(self::env(['TERM' => 'foot']), null, true);
        self::assertSame('foot', $terminal->environment()['TERM']);
    }

    public function testOverrideAccessor(): void
    {
        $terminal = Terminal::new(self::env(), Support::Refused, true);
        self::assertSame(Support::Refused, $terminal->override());
        self::assertNull((Terminal::new(self::env(), null, true))->override());
    }

    public function testSnapshotEnvironmentCoversTheWholeDecisionSurface(): void
    {
        $snapshot = Terminal::snapshotEnvironment();
        foreach (['TMUX', 'TERM_PROGRAM', 'STY', 'WT_SESSION', 'TERM'] as $key) {
            self::assertArrayHasKey($key, $snapshot);
            self::assertIsString($snapshot[$key]);
        }
    }
}
