<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Paste;

/**
 * Pins the image-paste ladder's pure law: the candidate matrix, the two
 * handoff shapes (argument vs stdout), the stacking-arms polarity, and the
 * two deliberate absences (tmux, Windows). No test in this file can spawn a
 * process — {@see Paste::plan()} is pure by design, and candidates come from
 * fake probes only.
 */
final class PasteTest extends TestCase
{
    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private static function env(array $overrides = []): array
    {
        return array_merge([
            'TMUX' => '',
            'TERM_PROGRAM' => '',
            'WAYLAND_DISPLAY' => '',
            'DISPLAY' => '',
            'WSL_INTEROP' => '',
            'WSL_DISTRO_NAME' => '',
        ], $overrides);
    }

    /**
     * An identity probe: every binary name resolves to itself, so the matrix
     * asserts read as the command lines they are.
     */
    private static function identityProbe(): \Closure
    {
        return static fn (string $binary): string => $binary;
    }

    public function testDarwinPlansPngpasteCarryingTheDestinationPlaceholder(): void
    {
        self::assertSame(
            [['pngpaste', '{dest}']],
            Paste::plan('Darwin', self::env(), self::identityProbe()),
            'pngpaste names the file — the caller substitutes Paste::DESTINATION_PLACEHOLDER before spawning'
        );
        self::assertSame('{dest}', Paste::DESTINATION_PLACEHOLDER);
    }

    public function testWaylandPlansWlPasteOnStdoutWithoutAnyPlaceholder(): void
    {
        $candidates = Paste::plan('Linux', self::env(['WAYLAND_DISPLAY' => 'wayland-0']), self::identityProbe());

        self::assertSame(
            [['wl-paste', '--no-newline', '--type', 'image/png']],
            $candidates
        );
        self::assertStringNotContainsString(
            Paste::DESTINATION_PLACEHOLDER,
            $candidates[0][0] . ' ' . ($candidates[0][1] ?? ''),
            'the wl-paste arm is a STDOUT arm — a stray {dest} argument would ask wl-paste to paste into a file named literally'
        );
    }

    public function testX11PlansXclipOnStdoutWithoutAnyPlaceholder(): void
    {
        $candidates = Paste::plan('Linux', self::env(['DISPLAY' => ':0']), self::identityProbe());

        self::assertSame(
            [['xclip', '-selection', 'clipboard', '-target', 'image/png', '-out']],
            $candidates
        );
        self::assertNotContains(Paste::DESTINATION_PLACEHOLDER, $candidates[0], 'the xclip arm is a STDOUT arm too');
    }

    public function testArmsStackInPreferenceOrderRatherThanExclude(): void
    {
        self::assertSame(
            [
                ['pngpaste', '{dest}'],
                ['wl-paste', '--no-newline', '--type', 'image/png'],
                ['xclip', '-selection', 'clipboard', '-target', 'image/png', '-out'],
            ],
            Paste::plan('Darwin', self::env(['WAYLAND_DISPLAY' => 'wayland-0', 'DISPLAY' => ':0']), self::identityProbe()),
            'sticking arms (chain parity): a session credibly has several readers, and trying the next after a failed read is the design'
        );
    }

    public function testHeadlessPlansNothing(): void
    {
        self::assertSame([], Paste::plan('Linux', self::env(), self::identityProbe()));
        self::assertSame([], Paste::plan('Windows', self::env(), self::identityProbe()));
    }

    public function testTmuxNeverAddsAnImageArm(): void
    {
        // The copy chain's tmux arm REPLACES its ladder; the read side has no
        // tmux answer at all, so a tmux session keeps whatever display arms
        // exist (and none, on a pure tmux headless host).
        self::assertSame([], Paste::plan('Linux', self::env([
            'TMUX' => '/tmp/tmux-1000/default,42,0',
            'TERM_PROGRAM' => 'tmux',
        ]), self::identityProbe()));

        self::assertSame(
            [['xclip', '-selection', 'clipboard', '-target', 'image/png', '-out']],
            Paste::plan('Linux', self::env(['TMUX' => '/tmp/tmux-1000/default,42,0', 'DISPLAY' => ':0']), self::identityProbe())
        );
    }

    public function testWslNeverAddsAnImageArm(): void
    {
        // Pinned absence: Windows clipboard reads need inline C# (a shell),
        // so even a WSL session gets no special arm — only the display arms
        // its environment actually carries.
        self::assertSame([], Paste::plan('Linux', self::env([
            'WSL_INTEROP' => '/run/interop/1',
            'WSL_DISTRO_NAME' => 'Ubuntu',
        ]), self::identityProbe()));
    }

    public function testUnlocatedBinariesDropTheirRowsAndLocatedPathsBecomeArgvZero(): void
    {
        $locate = static fn (string $binary): ?string => $binary === 'wl-paste' ? null : '/usr/bin/' . $binary;

        self::assertSame(
            [
                ['/usr/bin/pngpaste', '{dest}'],
                ['/usr/bin/xclip', '-selection', 'clipboard', '-target', 'image/png', '-out'],
            ],
            Paste::plan('Darwin', self::env(['WAYLAND_DISPLAY' => 'wayland-0', 'DISPLAY' => ':0']), $locate),
            'the probe owns absence (row dropped) and argv[0] is the located absolute path (no PATH lookup at spawn time)'
        );

        self::assertSame([], Paste::plan('Linux', self::env(['DISPLAY' => ':0']), static fn (): ?string => null));
    }
}
