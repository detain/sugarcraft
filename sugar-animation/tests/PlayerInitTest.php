<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;
use SugarCraft\Core\Cmd;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Player::init() and Player::subscriptions().
 */
final class PlayerInitTest extends TestCase
{
    private function frames(int $n): array
    {
        $f = [];
        for ($i = 0; $i < $n; $i++) {
            $f[] = Frame::new([[[($i * 30) % 255, 0, 0]]], delay: 10);
        }
        return $f;
    }

    /**
     * init() must return null when the frame list is empty.
     */
    public function testInitReturnsNullForEmptyFrames(): void
    {
        $p = Player::new([]);
        $this->assertNull($p->init());
    }

    /**
     * init() must return null when the player starts in paused state.
     */
    public function testInitReturnsNullWhenPaused(): void
    {
        $p = Player::new($this->frames(3), paused: true);
        $this->assertNull($p->init());
    }

    /**
     * init() must return a tick closure when frames exist and playback is not paused.
     */
    public function testInitReturnsTickForActivePlayback(): void
    {
        $p = Player::new($this->frames(3));
        $result = $p->init();
        $this->assertNotNull($result);
        $this->assertInstanceOf(\Closure::class, $result);

        // Invoking the closure yields a TickRequest with the correct interval.
        $tickRequest = $result();
        $this->assertInstanceOf(\SugarCraft\Core\TickRequest::class, $tickRequest);
        // Frame delay is 10 centiseconds = 0.1 seconds.
        $this->assertEqualsWithDelta(0.1, $tickRequest->seconds, 0.001);
    }

    /**
     * subscriptions() always returns null (no async subscriptions needed).
     */
    public function testSubscriptionsReturnsNull(): void
    {
        $p = Player::new($this->frames(3));
        $this->assertNull($p->subscriptions());
    }

    /**
     * glyphOnly() density path: when adjacent cells share the same color in
     * density preset, only the glyph (no SGR) must be emitted.
     * This is the "run coalescing" optimisation tested for SOLID, now for DENSITY.
     */
    public function testGlyphOnlyDensityCoalescesRuns(): void
    {
        // Three cells in a row, all the same mid-gray colour.
        // In density mode the ramp index is identical for all three,
        // so the second and third cell should go through glyphOnly().
        $f = Frame::new([[[128, 128, 128], [128, 128, 128], [128, 128, 128]]]);
        $r = Renderer::withConstraints(1, 3);
        $out = $r->renderFrame($f, Renderer::PRESET_DENSITY);

        // Strip all ANSI escapes to count raw glyph characters.
        $glyphs = preg_replace('/\033\[[0-9;]+m/', '', $out);
        // Three cells → three glyph characters (one per cell).
        $this->assertSame(3, strlen($glyphs),
            'Three same-luminance cells in density mode must emit three glyphs');

        // The full SGR+glyph for the first cell appears once.
        // Luminance for 128,128,128 ≈ 127.5 → ramp index ≈ 5 of 10 → '@'.
        // Only the FIRST cell should have the full truecolor SGR; cells 2+ use glyphOnly.
        $sgrCount = preg_match_all('/\033\[38;2;128;128;128m/', $out);
        $this->assertSame(1, $sgrCount,
            'Full SGR must appear only once; subsequent cells use glyphOnly');
    }

    /**
     * Player::view() output must include a status line even when the renderer
     * is constrained and clamps the output — the status line is always appended.
     *
     * Re-pinned by SA-P1 (audit 013): the overlay now clamps to the renderer's
     * budget, so at a 2-column budget the full English text is legitimately
     * gone — what must survive is the presence of the row and its fit to the
     * budget. The intact text is then pinned at a width the core fits. (The
     * truncated two-cell rendering happens to spell "fr" — it is the first
     * two cells of the English line, not the French locale.)
     */
    public function testViewAlwaysIncludesStatusLine(): void
    {
        $f = Frame::new([[[255, 0, 0], [0, 255, 0], [0, 0, 255]]]);
        $r = Renderer::withConstraints(1, 2); // clamp columns to 2
        $p = Player::new([$f], renderer: $r);
        $view = $p->view();

        $lines  = explode("\n", rtrim($view, "\n"));
        $status = (string) end($lines);
        $this->assertNotSame('', $status, 'a status row is emitted even at a 2-col budget');
        $this->assertLessThanOrEqual(2, \SugarCraft\Core\Util\Width::string($status), 'and never exceeds the budget');

        $roomy = (Player::new([$f], renderer: Renderer::withConstraints(1, 40)))->view();
        $this->assertStringContainsString('frame 1/1', $roomy);
        $this->assertStringContainsString('playing', $roomy);
    }

    /**
     * When paused is true, init() returns null and the player stays paused.
     * update(TickMsg) must also not advance the index when paused.
     */
    public function testTickDoesNotAdvanceWhenPaused(): void
    {
        $p = Player::new($this->frames(3), paused: true);
        $this->assertNull($p->init());
        [$p2, $cmd] = $p->update(new \SugarCraft\Animation\TickMsg());
        $this->assertSame(0, $p2->index,
            'TickMsg must not advance index when paused');
        $this->assertNull($cmd);
    }

    /**
     * SA-P2 (audit 034/019): view() before the first WindowSizeMsg must
     * render into the conservative 23-row box plus the status line, not the
     * frame's native height — the pre-fix `Renderer::new()` fallback flooded
     * a 40-row art onto a 24-row screen and the first real size message
     * rearranged the whole layout.
     */
    public function testViewWithoutRendererSeedsTheConservativeBox(): void
    {
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = [[($i * 30) % 256, 0, 0]];
        }
        $tall = Frame::new($rows, delay: 10);

        $out = (Player::new([$tall]))->view();
        $lines = explode("\n", rtrim($out, "\n"));

        $this->assertCount(24, $lines, '23 clamped art rows + the status row');
        $this->assertStringContainsString('frame 1/1', end($lines), 'the status line still rides along');
    }

    // ------------------------------------------------------------------
    // sa-S04 (sugar-animation-010): REDUCE_MOTION default policy. The
    // seat's three pins — paused-start under REDUCE_MOTION=1, unaffected
    // default, explicit opt-out — plus the probe's env polarity and the
    // two desktop-config file legs. All hermetic: the door and the probe
    // take the house env-map / config-dir overrides, so the ambient
    // environment of the runner never decides a verdict.
    // ------------------------------------------------------------------

    /** @var list<string> temp fixture dirs registered for cleanup */
    private array $s04TempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->s04TempDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $walk = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($walk as $node) {
                $node->isDir() ? @rmdir($node->getPathname()) : @unlink($node->getPathname());
            }
            @rmdir($dir);
        }
        $this->s04TempDirs = [];

        parent::tearDown();
    }

    /**
     * A temp config dir containing one file (relative path inside it).
     * Registered for tearDown cleanup.
     */
    private function s04ConfigDir(string $relPath, string $contents): string
    {
        $dir = sys_get_temp_dir() . '/sa-s04-' . bin2hex(random_bytes(6));
        $this->s04TempDirs[] = $dir;
        $sub  = dirname($relPath);
        foreach ([$dir, $sub === '.' ? null : $dir . '/' . $sub] as $leg) {
            if ($leg !== null && !is_dir($leg) && !mkdir($leg, 0777, true) && !is_dir($leg)) {
                $this->fail("could not create fixture dir {$leg}");
            }
        }
        if (file_put_contents($dir . '/' . $relPath, $contents) === false) {
            $this->fail("could not write fixture {$relPath}");
        }

        return $dir;
    }

    /** Pin 1: the armed door under REDUCE_MOTION=1 starts the Player paused. */
    public function testAutoplayPauseStartsPausedUnderReduceMotion(): void
    {
        $p = Player::new($this->frames(3))
            ->withReducedMotionAutoplayPause(env: ['REDUCE_MOTION' => '1']);

        $this->assertTrue($p->paused, 'REDUCE_MOTION=1 must start the armed Player paused');
        $this->assertNull($p->init(), 'a paused start arms no autoplay tick');
    }

    /** Pin 2: the untouched default is config-free even under REDUCE_MOTION=1. */
    public function testDefaultPlayerIsUnaffectedByReduceMotionEnv(): void
    {
        $prev = getenv('REDUCE_MOTION');
        putenv('REDUCE_MOTION=1');
        try {
            $p = Player::new($this->frames(3));

            $this->assertFalse($p->paused, 'the shipped default ignores the environment');
            $this->assertNotNull($p->init(), 'and init() still arms the autoplay tick');
        } finally {
            if ($prev === false) {
                putenv('REDUCE_MOTION');
            } else {
                putenv("REDUCE_MOTION={$prev}");
            }
        }
    }

    /** Pin 3: `false` is the explicit opt-out — the env is not consulted. */
    public function testAutoplayPauseOptOutStaysPlaying(): void
    {
        $p = Player::new($this->frames(3))
            ->withReducedMotionAutoplayPause(false, ['REDUCE_MOTION' => '1']);

        $this->assertFalse($p->paused, 'the opt-out must not pause despite the env');
        $this->assertNotNull($p->init(), 'and the autoplay tick stays armed');
    }

    /** The door reaches the desktop-config legs too (silent env, KDE off). */
    public function testAutoplayPauseHonoursKdeConfigThroughTheDoor(): void
    {
        $dir = $this->s04ConfigDir('kdeglobals', "[KDE]\nAnimationDurationFactor=0\n");
        $p   = Player::new($this->frames(2))
            ->withReducedMotionAutoplayPause(env: ['REDUCE_MOTION' => ''], configDir: $dir);

        $this->assertTrue($p->paused, 'a silent env plus kdeglobals factor 0 must pause');
    }

    /** Env polarity: any non-negative spelling answers YES. */
    public function testProbeEnvAnswersYesForAnyNonNegativeValue(): void
    {
        $this->assertTrue(Player::reducedMotionRequested(['REDUCE_MOTION' => 'reduce']));
        $this->assertTrue(Player::reducedMotionRequested(['PREFERS_REDUCED_MOTION' => '1']));
    }

    /** Env polarity: the explicit negatives (case-insensitive) answer NO. */
    public function testProbeEnvExplicitNegativesAnswerNo(): void
    {
        foreach (['0', 'false', 'FALSE', 'no', 'off'] as $spelling) {
            $this->assertFalse(
                Player::reducedMotionRequested(['REDUCE_MOTION' => $spelling]),
                "REDUCE_MOTION={$spelling} must mean not-reduced",
            );
        }
    }

    /** An explicit env negative outranks the file legs. */
    public function testProbeEnvNegativeOutranksConfigFiles(): void
    {
        $dir = $this->s04ConfigDir('kdeglobals', "[KDE]\nAnimationDurationFactor=0\n");

        $this->assertFalse(
            Player::reducedMotionRequested(['REDUCE_MOTION' => '0'], $dir),
            'a shell-level REDUCE_MOTION=0 is the more specific signal',
        );
    }

    /** GNOME leg: gtk-enable-animations=false in settings.ini answers YES. */
    public function testProbeGnomeSettingsIniLeg(): void
    {
        $off = $this->s04ConfigDir('gtk-3.0/settings.ini', "[Settings]\ngtk-enable-animations=false\n");
        $on  = $this->s04ConfigDir('gtk-3.0/settings.ini', "[Settings]\ngtk-enable-animations=true\n");

        $this->assertTrue(Player::reducedMotionRequested(['REDUCE_MOTION' => ''], $off));
        $this->assertFalse(Player::reducedMotionRequested(['REDUCE_MOTION' => ''], $on));
    }

    /** KDE leg: factor <= 0 or animate=false answers YES; a real speed no. */
    public function testProbeKdeKdeglobalsLeg(): void
    {
        $factorOff  = $this->s04ConfigDir('kdeglobals', "[General]\n\n[KDE]\nAnimationDurationFactor=0.0\n");
        $animateOff = $this->s04ConfigDir('kdeglobals', "[KDE]\nanimate=false\n");
        $playing    = $this->s04ConfigDir('kdeglobals', "[KDE]\nAnimationDurationFactor=0.5\nanimate=true\n");

        $this->assertTrue(Player::reducedMotionRequested(['REDUCE_MOTION' => ''], $factorOff));
        $this->assertTrue(Player::reducedMotionRequested(['REDUCE_MOTION' => ''], $animateOff));
        $this->assertFalse(Player::reducedMotionRequested(['REDUCE_MOTION' => ''], $playing));
    }

    /** Nothing carries anywhere (silent env, no config dir): the answer is NO. */
    public function testProbeSilentWhenNoConventionCarries(): void
    {
        $missing = sys_get_temp_dir() . '/sa-s04-absent-' . bin2hex(random_bytes(6));

        $this->assertFalse(Player::reducedMotionRequested(['REDUCE_MOTION' => ''], $missing));
    }
}
