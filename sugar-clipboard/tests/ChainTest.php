<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Chain;

/**
 * Pins the fallback chain's pure law: the candidate matrix, the first-success
 * stop, the honest no-tool outcome, and the ceiling guards. No test in this
 * file can spawn a process — candidates come from fake probes and every
 * copy() call installs a runner seam, so no real spawn exists and no
 * wall-clock is ever waited on (the deadline machinery belongs to the real
 * path, which mirrors sugar-core's published shape).
 */
final class ChainTest extends TestCase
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

    public function testTmuxSessionReturnsOnlyTheTmuxPairEvenOnDarwinWithX11(): void
    {
        $candidates = Chain::plan('Darwin', self::env([
            'TMUX' => '/tmp/tmux-1000/default,42,0',
            'DISPLAY' => ':0',
        ]), self::identityProbe());

        self::assertSame([
            ['tmux', 'load-buffer', '-w', '-'],
            ['tmux', 'load-buffer', '-'],
        ], $candidates, 'sugar-core law: a tmux session replaces the whole plan — the load-buffer pair is the credible route');
    }

    public function testTmuxProgramWithoutSocketAlsoLocksThePlanToTmux(): void
    {
        $candidates = Chain::plan('Linux', self::env([
            'TERM_PROGRAM' => 'tmux',
            'DISPLAY' => ':0',
        ]), self::identityProbe());

        self::assertSame([
            ['tmux', 'load-buffer', '-w', '-'],
            ['tmux', 'load-buffer', '-'],
        ], $candidates, 'TERM_PROGRAM=tmux is the same law even without TMUX — the sugar-core superset over candy-code\'s TMUX-only gate');
    }

    public function testDarwinPlansPbcopy(): void
    {
        self::assertSame(
            [['pbcopy']],
            Chain::plan('Darwin', self::env(), self::identityProbe())
        );
    }

    public function testWindowsPlansClipThenPowerShell(): void
    {
        self::assertSame([
            ['clip'],
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', 'Set-Clipboard -Value ([Console]::In.ReadToEnd())'],
        ], Chain::plan('Windows', self::env(), self::identityProbe()));
    }

    public function testWslPutsPowerShellFirstThenTheX11Arms(): void
    {
        $candidates = Chain::plan('Linux', self::env([
            'WSL_INTEROP' => '/run/interop/1',
            'DISPLAY' => ':0',
        ]), self::identityProbe());

        self::assertSame([
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', 'Set-Clipboard -Value ([Console]::In.ReadToEnd())'],
            ['xclip', '-selection', 'clipboard'],
            ['xsel', '--clipboard', '--input'],
        ], $candidates);
    }

    public function testWaylandWinsOverX11WhenBothAreSet(): void
    {
        $candidates = Chain::plan('Linux', self::env([
            'WAYLAND_DISPLAY' => 'wayland-1',
            'DISPLAY' => ':0',
        ]), self::identityProbe());

        self::assertSame([
            ['wl-copy'],
            ['xclip', '-selection', 'clipboard'],
            ['xsel', '--clipboard', '--input'],
        ], $candidates);
    }

    public function testBareX11PlansXclipThenXsel(): void
    {
        self::assertSame([
            ['xclip', '-selection', 'clipboard'],
            ['xsel', '--clipboard', '--input'],
        ], Chain::plan('Linux', self::env(['DISPLAY' => ':0']), self::identityProbe()));
    }

    public function testNoSessionEvidencePlansNothing(): void
    {
        self::assertSame([], Chain::plan('Linux', self::env(), self::identityProbe()));
    }

    public function testUnlocatableBinariesAreDropped(): void
    {
        $absent = static fn (string $binary): ?string => null;
        self::assertSame([], Chain::plan('Darwin', self::env(), $absent));

        // A probe answering with the empty string is as absent as null.
        $blank = static fn (string $binary): string => '';
        self::assertSame([], Chain::plan('Darwin', self::env(), $blank));
    }

    public function testLocatorResolvesAPlantedExecutableByPathList(): void
    {
        $dir = sys_get_temp_dir() . '/sugar-clipboard-locator-' . getmypid() . '-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0700, true));
        $tool = $dir . '/clipboard-demo-tool';
        self::assertTrue(file_put_contents($tool, "#!/bin/sh\nexit 0\n") !== false);
        self::assertTrue(chmod($tool, 0755));

        try {
            $locate = Chain::locator($dir);
            self::assertSame($tool, $locate('clipboard-demo-tool'));
            self::assertNull($locate('clipboard-missing-tool'));
            self::assertNull($locate(''));
        } finally {
            @unlink($tool);
            @rmdir($dir);
        }
    }

    public function testLocatorAcceptsAbsolutePathsDirectly(): void
    {
        $locate = Chain::locator('/sugar-clipboard-not-a-real-dir');
        self::assertSame('/bin/sh', $locate('/bin/sh'), 'a full path is honoured by the fallback branch (is_file + is_executable)');
        self::assertNull($locate('/definitely/not/a/real/binary'), 'an absent absolute path resolves to null, never a guess');
    }

    public function testCopyStopsAtTheFirstSuccessAndRecordsEveryAttempt(): void
    {
        $seen = [];
        $runner = static function (array $argv, string $text) use (&$seen): bool {
            $seen[] = [$argv, $text];
            return count($seen) >= 2;
        };
        $chain = Chain::new('Linux', self::env(['DISPLAY' => ':0']), self::identityProbe(), $runner);

        $attempts = $chain->copy('payload');

        self::assertCount(2, $attempts, 'xclip failed, xsel succeeded — the walk stops there and never reaches a third');
        self::assertSame('xclip', $attempts[0]->mechanism());
        self::assertFalse($attempts[0]->succeeded());
        self::assertSame('xsel', $attempts[1]->mechanism());
        self::assertTrue($attempts[1]->succeeded());
        self::assertSame([['xclip', '-selection', 'clipboard']], array_map(static fn ($pair) => $pair[0], array_slice($seen, 0, 1)));
        self::assertSame('payload', $seen[0][1], 'the full text rides to every tool — clipping is the OSC 52 leg only');
        self::assertTrue(Chain::succeeded($attempts));
    }

    public function testCopyReportsEveryAttemptWhenNoneSucceed(): void
    {
        $chain = Chain::new('Linux', self::env(['DISPLAY' => ':0']), self::identityProbe(),
            static fn (array $argv, string $text): bool => false);

        $attempts = $chain->copy('payload');

        self::assertCount(2, $attempts);
        self::assertFalse($attempts[0]->succeeded());
        self::assertFalse($attempts[1]->succeeded());
        self::assertFalse(Chain::succeeded($attempts), 'the honest no-tool outcome — copy never throws over it');
    }

    public function testCopyOfEmptyTextAttemptsNothing(): void
    {
        $called = false;
        $chain = Chain::new('Darwin', self::env(), self::identityProbe(),
            static function (array $argv, string $text) use (&$called): bool {
                $called = true;
                return true;
            });

        self::assertSame([], $chain->copy(''));
        self::assertFalse($called, 'empty text is refused before a single candidate runs (sugar-core parity)');
    }

    public function testWithoutCandidatesCopyNeverReachesASpawn(): void
    {
        $chain = Chain::new('Linux', self::env(['DISPLAY' => ':0']), static fn (string $binary): ?string => null);

        self::assertSame([], $chain->candidates());
        self::assertSame([], $chain->copy('payload'), 'no locatable tool is the honest empty plan, and the real path is never entered');
    }

    public function testDefaultsMatchTheSugarCoreBudgets(): void
    {
        $chain = Chain::new();
        self::assertSame(1.0, $chain->timeoutSeconds());
        self::assertSame(0.25, $chain->terminateGraceSeconds());
        self::assertSame(0.25, $chain->killGraceSeconds());
        self::assertSame(PHP_OS_FAMILY, $chain->osFamily());
    }

    public function testCeilingGuardsRefuseSillyBudgets(): void
    {
        $chain = Chain::new();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('a clipboard attempt timeout must be greater than 0 and at most 60 seconds');
        $chain->withTimeoutSeconds(0.0);
    }

    public function testCeilingGuardsRefuseOverlongTimeouts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Chain::new()->withTimeoutSeconds(61.0);
    }

    public function testCeilingGuardsRefuseNegativeGraces(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Chain::new()->withTerminateGraceSeconds(-1.0);
    }

    public function testCeilingGuardsRefuseOverlongGraces(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Chain::new()->withKillGraceSeconds(31.0);
    }

    public function testWithersAreImmutable(): void
    {
        $chain = Chain::new();
        $faster = $chain->withTimeoutSeconds(0.5);

        self::assertNotSame($chain, $faster);
        self::assertSame(1.0, $chain->timeoutSeconds(), 'the original keeps its budget');
        self::assertSame(0.5, $faster->timeoutSeconds());

        $runner = static fn (array $argv, string $text): bool => true;
        $armed = $chain->withRunner($runner);
        self::assertNotSame($chain, $armed);
        $disarmed = $armed->withoutRunner();
        self::assertNotSame($armed, $disarmed);
        self::assertSame([], $disarmed->withPathProbe(static fn (): ?string => null)
            ->withEnvironment(self::env())
            ->copy('x'), 'withoutRunner() restores the real path — with an empty plan it still spawns nothing');
    }

    public function testSnapshotEnvironmentCarriesTheSixGatingKeys(): void
    {
        $snapshot = Chain::snapshotEnvironment();

        foreach (['TMUX', 'TERM_PROGRAM', 'WAYLAND_DISPLAY', 'DISPLAY', 'WSL_INTEROP', 'WSL_DISTRO_NAME'] as $key) {
            self::assertArrayHasKey($key, $snapshot);
            self::assertIsString($snapshot[$key]);
        }
    }
}
