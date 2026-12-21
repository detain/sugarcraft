<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use OutOfRangeException;
use RuntimeException;
use SugarCraft\Animation\AnsiArt;
use SugarCraft\Animation\ArtLibrary;
use SugarCraft\Animation\ArtLoop;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\Lang;
use SugarCraft\Animation\Player;
use Throwable;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the per-library i18n Lang wrapper.
 */
final class LangTest extends TestCase
{
    protected function setUp(): void
    {
        // Ensure the T registry is fresh for each test so we don't get
        // cross-contamination from a previously-loaded 'animation' namespace.
        \SugarCraft\Core\I18n\T::reset();
    }

    public function testTranslateKnownKey(): void
    {
        $result = Lang::t('decoder.no_file', ['path' => '/tmp/test.gif']);
        $this->assertStringContainsString('sugar-animation', $result);
        $this->assertStringContainsString('/tmp/test.gif', $result);
    }

    public function testTranslateAnotherKnownKey(): void
    {
        $result = Lang::t('decoder.no_gd');
        $this->assertSame('sugar-animation: install the GD image extension (ext-gd) to decode GIFs - .ansi art playback does not need it', $result);
    }

    public function testParameterInterpolation(): void
    {
        $result = Lang::t('decoder.grid_too_large', ['max' => '100000']);
        $this->assertStringContainsString('100000', $result);
    }

    public function testUnknownKeyFallsBackToNamespacedKey(): void
    {
        // T::translate falls back to the namespaced key when no translation exists.
        $result = Lang::t('nonexistent.key');
        $this->assertSame('animation.nonexistent.key', $result);
    }

    public function testEmptyParamsDoesNotCrash(): void
    {
        $result = Lang::t('decoder.not_gif');
        $this->assertNotEmpty($result);
        $this->assertIsString($result);
    }

    public function testNamespaceIsAnimation(): void
    {
        // The full key seen by T is "animation.decoder.no_gd".
        $result = Lang::t('decoder.no_gd');
        // The underlying T registry stores files under the flip namespace.
        $this->assertStringContainsString('sugar-animation', $result);
    }

    /**
     * SA-L2 (audit 025): locale key parity, fail-closed by construction.
     * Every lang/*.php catalog must carry EXACTLY the key set of en.php —
     * both directions. A new locale file joins the census automatically,
     * and a key added to en alone goes red here instead of silently
     * falling back to English at runtime. No count is asserted: the
     * census on disk is the definition of the roster.
     */
    public function testAllLocalesCarryExactlyTheEnglishKeySet(): void
    {
        $files = glob(__DIR__ . '/../lang/*.php');
        $this->assertNotEmpty($files, 'the lang/ census found no catalogs');
        $english = require __DIR__ . '/../lang/en.php';
        $this->assertIsArray($english);
        $this->assertNotEmpty($english);

        $drift = [];
        foreach ($files as $file) {
            if (basename($file) === 'en.php') {
                continue;
            }
            $catalog = require $file;
            $this->assertIsArray($catalog, basename($file) . ' must return an array');
            $missing = array_diff(array_keys($english), array_keys($catalog));
            $extra = array_diff(array_keys($catalog), array_keys($english));
            if ($missing !== [] || $extra !== []) {
                $drift[] = sprintf(
                    '%s: missing [%s] extra [%s]',
                    basename($file),
                    implode(',', $missing),
                    implode(',', $extra),
                );
            }
        }

        $this->assertSame([], $drift, 'locale key drift from en.php:');
    }

    /**
     * The 24 refusal keys minted by the SA-S14 Lang-routing sweep. Named
     * here as a roster so the census below can pin the sweep itself, not
     * just the every-or-none invariant.
     *
     * @return list<string>
     */
    private static function s14RefusalKeys(): array
    {
        return [
            'ansiart.empty',
            'ansiart.split_failed',
            'ansiart.no_renderable',
            'ansiart.too_many_cells',
            'ansiart.frame_out_of_range',
            'artloop.frame_count',
            'artloop.cycle_overflow',
            'artloop.cycle_stalled',
            'artloop.elapsed_finite',
            'artloop.elapsed_negative',
            'artloop.duration_finite',
            'artloop.duration_negative',
            'artlibrary.unknown_depth',
            'artlibrary.rng_range',
            'player.poll_interval',
            'player.poll_delay',
            'player.start_index',
            'player.fixed_fps',
            'player.max_seconds',
            'player.loops',
            'gifencoder.loops_negative',
            'gifencoder.loops_max',
            'gifencoder.no_frames',
            'gifencoder.frame_mismatch',
        ];
    }

    /**
     * SA-S14 (b): the sweep's roster is present in EVERY shipped locale —
     * the general key-set census fails closed on drift either way, this
     * names the mint so a deletion elsewhere cannot cancel an addition
     * inside one locale's diff.
     */
    public function testS14RefusalKeysAreMintedInEveryLocale(): void
    {
        $files = glob(__DIR__ . '/../lang/*.php');
        $this->assertNotEmpty($files);
        $drift = [];
        foreach ($files as $file) {
            $catalog = require $file;
            $missing = array_diff(self::s14RefusalKeys(), array_keys($catalog));
            if ($missing !== []) {
                $drift[basename($file)] = implode(',', $missing);
            }
        }
        $this->assertSame([], $drift, 'locales missing SA-S14 refusal keys:');
    }

    /**
     * SA-S14 (-047): the unit split at the catalog level — the cell-budget
     * voice names cells, the byte-ceiling voice does not, and the two keys
     * are observably different strings.
     */
    public function testCellAndByteRefusalsCarryTheirOwnUnits(): void
    {
        $en = require __DIR__ . '/../lang/en.php';
        $this->assertStringContainsString('cells', $en['ansiart.too_many_cells']);
        $this->assertStringNotContainsString('cells', $en['ansiart.too_large']);
        $this->assertNotSame($en['ansiart.too_many_cells'], $en['ansiart.too_large']);
        $this->assertSame(
            'sugar-animation: too many cells (maximum 200000 cells)',
            Lang::t('ansiart.too_many_cells', ['max' => '200000']),
        );
    }

    /**
     * SA-S14 (-047) at the live door: an over-budget .ansi walk (inside the
     * byte ceiling, past the cell budget) must refuse in CELLS — the base
     * probe for the defect was the 200000-cell message reading as bytes.
     */
    public function testTheLiveCellBudgetRefusalDoesNotReadAsBytes(): void
    {
        $overBudget = str_repeat('a', AnsiArt::MAX_CELLS + 1);
        // The byte ceiling must stay open for this probe: the cell arm
        // is the only door that can fire on a 200 KB resident string.
        $this->assertLessThanOrEqual(Decoder::MAX_INPUT_BYTES, strlen($overBudget));
        try {
            AnsiArt::fromString($overBudget);
            $this->fail('the cell budget must refuse an over-budget walk');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringStartsWith('sugar-animation: ', $message);
            $this->assertStringContainsString((string) AnsiArt::MAX_CELLS, $message);
            $this->assertStringContainsString('cells', $message);
            $this->assertStringNotContainsString('input too large', $message);
            $this->assertStringNotContainsString('MiB', $message);
        }
    }

    /**
     * SA-S14 (-006, evidence :262): the out-of-range path a host's frame
     * stepping drives an end user into is localized like every refusal.
     */
    public function testFrameOutOfRangeRefusalIsLocalized(): void
    {
        $art = AnsiArt::fromString('A');
        try {
            $art->frameCells(9);
            $this->fail('frameCells() must refuse an unknown frame index');
        } catch (OutOfRangeException $e) {
            $message = $e->getMessage();
            $this->assertStringStartsWith('sugar-animation: ', $message);
            $this->assertStringContainsString('frame 9', $message);
            $this->assertStringContainsString('0..0', $message);
        }
    }

    /**
     * SA-S14 (-006): one voice across the swept families. Every host-facing
     * refusal from the five swept classes reads with the documented
     * `sugar-animation:` prefix — no `AnsiArt:`/`ArtLoop:`/`ArtLibrary:`
     * class-prefixed English survives at these doors.
     */
    public function testSweptRefusalDoorsCarryTheSingleVoice(): void
    {
        $frame = Frame::new([[[0, 0, 0]]], delay: 10);
        $dir = sys_get_temp_dir() . '/lang-voice-' . uniqid('t', true);
        mkdir($dir, 0o700);
        $refusals = [];
        try {
            $collect = static function (callable $door) use (&$refusals): void {
                try {
                    $door();
                } catch (Throwable $e) {
                    $refusals[] = $e->getMessage();
                }
            };
            $collect(static fn () => AnsiArt::fromString(''));
            $collect(static fn () => AnsiArt::fromString("\n\n\n"));
            $collect(static fn () => ArtLibrary::fromDir($dir)->pick('x', 'bogus'));
            $collect(static fn () => ArtLoop::new(0));
            $collect(static fn () => ArtLoop::new(2, -1.0));
            $collect(static fn () => ArtLoop::new(2, 1.0)->frameAt(-1.0));
            $collect(static fn () => GifEncoder::new()->withLoops(-1));
            $collect(static fn () => GifEncoder::new()->withLoops(65536));
            $collect(static fn () => GifEncoder::new()->encode([]));
            $collect(static fn () => Player::new([$frame])->withFixedFps(-1.0));
            $collect(static fn () => Player::new([$frame])->withMaxSeconds(0.0));
            $collect(static fn () => Player::new([$frame])->withLoops(0));
        } finally {
            rmdir($dir);
        }

        $this->assertCount(12, $refusals, 'every swept door must refuse');
        foreach ($refusals as $message) {
            $this->assertStringStartsWith('sugar-animation: ', $message);
            $this->assertDoesNotMatchRegularExpression(
                '/^sugar-animation: (AnsiArt|ArtLoop|ArtLibrary):/',
                $message,
                'class-prefixed English must not survive the sweep',
            );
        }
    }
}
