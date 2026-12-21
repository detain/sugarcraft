<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Renderer\ChafaBinary;
use SugarCraft\Image\Renderer\ChafaRenderer;
use SugarCraft\Image\Tests\Support\RootDropLeg;

/**
 * Finding 112's structural cure: every chafa sink is created inside a
 * lib-owned 0700 scratch directory that sweeps its own strays at first
 * use — the DiskCache mc-* idiom ported to the renderer. Sinks that
 * survive a kill -9 in bare /tmp were uncountable and unsweepable;
 * inside the owned directory they are reaped by the next process that
 * touches chafa.
 *
 * Hermetic law: the owned directory is REMOVED in setUp/tearDown, so
 * every pin sees a fresh creation (and the creation-time sweep it
 * proves). A pre-existing directory this uid does not own would refuse
 * the whole premise — the arm skips there rather than lying.
 */
final class ChafaRendererScratchDirTest extends TestCase
{
    private const GIF_B64 = 'R0lGODlhAQABAIAAAMLCwgAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==';

    private ?string $dir = null;

    private ?string $overrideBackup = null;

    private ?string $stubDir = null;

    /** The owned-scratch path this suite manipulates (system temp root + name). */
    private function ownedDir(): string
    {
        return $this->dir ??= sys_get_temp_dir() . '/sugar-image-chafa';
    }

    protected function setUp(): void
    {
        $armed = getenv(ChafaBinary::ENV_OVERRIDE);
        $this->overrideBackup = $armed === false ? null : $armed;

        $this->removeOwnedDir();
        ChafaRenderer::reset();
    }

    protected function tearDown(): void
    {
        ChafaRenderer::resetScratch();
        ChafaRenderer::reset();

        if ($this->dir !== null) {
            if (is_dir($this->dir) && @fileowner($this->dir) === (function_exists('posix_getuid') ? posix_getuid() : 0)) {
                foreach (@glob($this->dir . '/*') ?: [] as $stray) {
                    @unlink($stray);
                }
                @rmdir($this->dir);
            }
        }
        if ($this->stubDir !== null) {
            @unlink($this->stubDir . '/chafa');
            @rmdir($this->stubDir);
        }
        if ($this->overrideBackup !== null) {
            putenv(ChafaBinary::ENV_OVERRIDE . '=' . $this->overrideBackup);
        } else {
            putenv(ChafaBinary::ENV_OVERRIDE);
        }
    }

    private function removeOwnedDir(): void
    {
        $dir = $this->ownedDir();
        if (!is_dir($dir)) {
            return;
        }
        if (function_exists('posix_getuid') && @fileowner($dir) !== posix_getuid()) {
            $this->markTestSkipped('a foreign process owns the scratch dir; the owned-dir premise is unavailable');
        }
        foreach (@glob($dir . '/*') ?: [] as $stray) {
            @unlink($stray);
        }
        @rmdir($dir);
    }

    private function sinkDir(): string
    {
        $method = new ReflectionMethod(ChafaRenderer::class, 'sinkDir');
        $method->setAccessible(true);

        return $method->invoke(null);
    }

    public function testTheFirstSinkRequestCreatesAnOwnedZeroSevenZeroZeroDirectory(): void
    {
        $sink = $this->sinkDir();

        $this->assertSame($this->ownedDir(), $sink, 'the owned directory, not bare /tmp');
        $this->assertDirectoryExists($sink);
        $this->assertSame('0700', substr(sprintf('%o', (int) fileperms($sink)), -4));
    }

    public function testStaleStraysAreSweptAtFirstUseAndFreshOnesSurvive(): void
    {
        $dir = $this->sinkDir(); // creates + sweeps an empty dir

        $staleFrame = $dir . '/chafaSTALE1a2b';
        $staleErr   = $dir . '/schafaerrSTALE3c4d';
        $freshFrame = $dir . '/chafaFRESH5e6f';
        foreach ([$staleFrame, $staleErr, $freshFrame] as $stray) {
            file_put_contents($stray, 'x');
        }
        $old = time() - 3600;
        touch($staleFrame, $old);
        touch($staleErr, $old);

        ChafaRenderer::reset(); // fresh process shape: the memo is empty, creation-time sweep runs again

        $again = $this->sinkDir();
        $this->assertSame($dir, $again);
        $this->assertFileDoesNotExist($staleFrame, 'a dead process chafa scratch must not outlive its grace');
        $this->assertFileDoesNotExist($staleErr, 'the same for abandoned stderr sinks');
        $this->assertFileExists($freshFrame, 'within grace a file may belong to a LIVE process — leave it');

        @unlink($freshFrame);
    }

    /**
     * scratchFile's self-heal is what makes the sweep safe against a
     * long-running process whose reused scratch outlived the grace:
     * a vanished path is re-created, not trusted.
     */
    public function testTheSweepIsSafeUnderneathALiveReusedScratch(): void
    {
        $this->plantExitThreeStub();
        ChafaRenderer::reset();

        $source = ImageSource::fromString((string) base64_decode(self::GIF_B64));
        $renderer = new ChafaRenderer();
        try {
            $renderer->render($source, 8, 8);
        } catch (\RuntimeException) {
            // the stub refuses at exit 3; the scratch write happened first
        }

        $scratch = ChafaRenderer::currentScratchPath();
        $this->assertNotNull($scratch);
        $this->assertStringStartsWith($this->ownedDir() . '/', $scratch, 'the reused scratch lives inside the owned dir');
        $this->assertFileExists($scratch);

        // Simulate another process's creation-time sweep stealing it
        // mid-session: the next scratchFile call must re-create, never
        // hand the child a path that no longer exists.
        @unlink($scratch);

        $scratchFile = new ReflectionMethod(ChafaRenderer::class, 'scratchFile');
        $scratchFile->setAccessible(true);
        $path = (string) $scratchFile->invoke(null, (string) base64_decode(self::GIF_B64));
        $this->assertFileExists($path, 'a scratch that vanished is re-created, never reported as written');
        $this->assertStringStartsWith($this->ownedDir() . '/', $path);
    }

    public function testALoosenedOrForeignDirectoryIsRefusedForBareSystemTemp(): void
    {
        if (!function_exists('posix_getuid')) {
            $this->markTestSkipped('without ext-posix our own uid is unreadable and the gate cannot be adjudicated here');
        }

        if (posix_getuid() === 0) {
            $this->refusalLegUnderDroppedChild();

            return;
        }

        $sink = $this->sinkDir();
        $this->assertSame($this->ownedDir(), $sink);

        chmod($sink, 0777); // someone loosened it — a shared scratch is exactly the planted-dir door

        ChafaRenderer::reset();
        $fallback = $this->sinkDir();

        $this->assertSame(sys_get_temp_dir(), $fallback, 'a stranger-mode directory must NOT be trusted — old behaviour, no silent adoption');

        // The refusal must be sticky-correct after the dir is fixed too.
        ChafaRenderer::reset();
        chmod($this->ownedDir(), 0700);
        $this->assertSame($this->ownedDir(), $this->sinkDir());
    }

    /**
     * Root CI shape (si-S24 / sugar-image-014): the arm does NOT skip —
     * the refusals run inside a forked child that has irreversibly
     * dropped to uid 65534, for whom the root-owned scratch is exactly
     * the stranger the gate must refuse. posix_setuid, not the seat's
     * quoted posix_seteuid: sinkDir() compares posix_getuid() — the
     * REAL uid — so an euid-only drop would leave that comparison
     * untouched. Green-under-root therefore carries the named verdicts
     * below, and only an infeasible drop on a root host skips, loudly.
     */
    private function refusalLegUnderDroppedChild(): void
    {
        $sink = $this->sinkDir();
        $this->assertSame($this->ownedDir(), $sink, 'root creates its own 0700 scratch before the plant');

        chmod($sink, 0777); // the planted shared scratch — the exact named threat

        [$plantedFeasible, $planted] = RootDropLeg::run(fn (): string => $this->sinkDirVerdict());
        if (!$plantedFeasible) {
            // ACCEPTED-UNCOVERED (2026-12-21, si-S24): root host AND the
            // uid drop refused here — the arm names its verdict rather
            // than pretending green.
            $this->markTestSkipped('ACCEPTED-UNCOVERED: root host, uid-drop leg infeasible — ' . $planted);
        }
        $this->assertSame('REFUSED', $planted, 'named verdict: the planted-0777 scratch is refused by the uid-dropped child');

        // The ownership leg: restored to exact 0700, the dir is still a
        // stranger's to the dropped child — mode alone must not adopt it.
        chmod($this->ownedDir(), 0700);
        [$foreignFeasible, $foreign] = RootDropLeg::run(fn (): string => $this->sinkDirVerdict());
        if (!$foreignFeasible) {
            $this->markTestSkipped('ACCEPTED-UNCOVERED: root host, uid-drop leg infeasible — ' . $foreign);
        }
        $this->assertSame('REFUSED', $foreign, 'named verdict: a root-owned 0700 scratch is foreign to uid ' . RootDropLeg::DROP_UID);

        // Sticky-correct at full privilege too: the root parent re-adopts
        // its own exact-0700 directory once the child has said its piece.
        ChafaRenderer::reset();
        $this->assertSame($this->ownedDir(), $this->sinkDir(), 'named verdict: root re-adopts its own exact-0700 scratch');
    }

    /** sinkDir() under the CURRENT process identity: REFUSED is the fallback to bare system temp. */
    private function sinkDirVerdict(): string
    {
        ChafaRenderer::reset(); // the child must not inherit the parent's memo

        return $this->sinkDir() === sys_get_temp_dir() ? 'REFUSED' : 'ADOPTED';
    }

    /**
     * sugar-image-084: without ext-posix our own uid cannot be read, so
     * ownership cannot be proven — the absent/stubbed posix arm must
     * refuse the directory exactly like an unreadable owner (sinkDir
     * falls back to bare system temp), never compare the directory's uid
     * against itself and adopt a foreign-owned 0700 impostor. The seam
     * is invoked directly because no runtime can un-define a loaded
     * extension on a host that has one.
     */
    public function testTheAbsentPosixArmRefusesEvenAZeroSevenZeroZeroDirectory(): void
    {
        $trusted = new ReflectionMethod(ChafaRenderer::class, 'sinkDirTrusted');
        $trusted->setAccessible(true);

        $mine    = function_exists('posix_getuid') ? posix_getuid() : 0;
        $foreign = $mine + 1;

        // $selfUid === null is the absent posix arm: a 0700 directory
        // is refused whatever its owner — the proof cannot be made.
        $this->assertFalse(
            $trusted->invoke(null, $foreign, 040700, null),
            'a foreign-owned 0700 dir must not be trusted without ext-posix',
        );
        $this->assertFalse(
            $trusted->invoke(null, $mine, 040700, null),
            'nor may an ours-owned dir be trusted on an unprovable own uid',
        );

        // The readable-uid arms keep their posture: ours is trusted,
        // a stranger's is refused.
        $this->assertTrue($trusted->invoke(null, $mine, 040700, $mine));
        $this->assertFalse(
            $trusted->invoke(null, $foreign, 040700, $mine),
            'a foreign owner is refused even at exact 0700 mode',
        );
    }

    public function testTheProbeBannerSinkLivesInTheOwnedDirectory(): void
    {
        // A successful probe answers --version, writes the banner sink,
        // unlinks it after the settle; the dir must still be the owned one.
        $this->plantBannerStub('chafa 7.7.7');

        $this->assertTrue(ChafaRenderer::available());

        $dirProp = new ReflectionProperty(ChafaRenderer::class, 'sinkDir');
        $dirProp->setAccessible(true);
        $this->assertSame($this->ownedDir(), $dirProp->getValue());
        $this->assertSame(
            [],
            @glob($this->ownedDir() . '/schafaout*') ?: [],
            'the banner sink is unlinked on both doors — no stray is created by a healthy probe',
        );
    }

    private function plantExitThreeStub(): void
    {
        $this->plantBannerStub(null);
    }

    private function plantBannerStub(?string $banner): void
    {
        $this->stubDir = sys_get_temp_dir() . '/s6-stub-' . getmypid() . '-' . uniqid();
        mkdir($this->stubDir, 0700, true);
        $stub = $this->stubDir . '/chafa';
        $body = $banner === null
            ? "#!/bin/sh\nexit 3\n"
            : "#!/bin/sh\nif [ \"\$1\" = \"--version\" ]; then printf '%s\\n' '" . $banner . "'; exit 0; fi\nexit 3\n";
        file_put_contents($stub, $body);
        chmod($stub, 0700);
        putenv(ChafaBinary::ENV_OVERRIDE . '=' . $stub);
    }
}
