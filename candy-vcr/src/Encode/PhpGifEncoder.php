<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Encode;

use SugarCraft\Animation\GifEncoder as CanonicalGifEncoder;
use SugarCraft\Animation\GifFrame;

/**
 * PHP GIF encoder: app-side adapter over the canonical sugar-animation encoder.
 *
 * P3-2c-vcr (2026-12-10): the hand-rolled GIF89a assembly that lived here
 * (header, NETSCAPE loop extension, per-frame Graphic Control + Local Color
 * Table + LZW emitter) was replaced by delegation to the canonical
 * {@see CanonicalGifEncoder} hardened in P3-2 (chain-21: dirty-rect
 * differencing, cached renderer, BMP palette/bpp fixes, LZW pin). The lib's
 * byte layout is lineage-faithful — same header, the same NETSCAPE loop-0
 * block, per-frame GCE with the same centisecond clamp, whole-canvas
 * descriptor + 256-entry LCT, and the same integer-keyed trie LZW — so the
 * committed golden .php.gif bytes and this class's byte-stability pins stay
 * unmoved by the replacement.
 *
 * withDifferencing(false) is deliberate: the golden contract is byte-identity
 * with the pre-P3-2 output, and whole-frame records keep the seek-friendly
 * descriptor stream {@see PhpGifEncoderLctTest} scans. Dirty-rect savings
 * remain a lib-side capability pinned by sugar-animation's own suite.
 *
 * withLoops(0) preserves the original infinite-loop spelling: the lib omits
 * the NETSCAPE extension only for a single-play request, and every consumer
 * of this encoder wants the looped tape.
 *
 * Host-invariance ([ci-fix F4] lineage): colour reduction and palette
 * ordering are plain PHP arithmetic on the frame's own RGB values — the same
 * contract this class's old writeImageBlock/buildPalette carried, now living
 * in the canonical encoder — so identical input rasters still produce
 * identical GIF bytes on every host. The old path once delegated reduction to
 * libgd's imagetruecolortopalette(), whose palette ordering varies with the
 * libgd build; that regression stays pinned against by the lib's determinism
 * test. The only remaining host dependency is the upstream truecolor raster
 * itself, which VisualRegressionTest gates with GOLDEN_RASTER_FINGERPRINT.
 *
 * No upstream counterpart: charmbracelet/vhs delegates GIF assembly wholly
 * to ffmpeg; a pure-PHP encoder fallback is original to SugarCraft.
 */
final class PhpGifEncoder implements GifEncoder
{
    public function encode(
        array $pngPaths,
        string $outputPath,
        int $fps = 30,
        ?array $durations = null,
    ): bool {
        if ($pngPaths === []) {
            throw new \RuntimeException('No frames provided to encode');
        }
        // The int-casting door. buildDelayArray divides by
        // $fps twice (1000/$fps and the durations fallback); fps <= 0 there
        // is a division hazard surfaced as a hang rather than a message.
        // Reject at entry, where the argument is named — and before the
        // first frame is loaded, so a bad fps on missing paths still names
        // the fps, not the file.
        if ($fps <= 0) {
            throw new \InvalidArgumentException(
                "fps must be a positive finite number of frames per second, got {$fps}"
            );
        }

        $frameCount = count($pngPaths);
        $delayCentiseconds = $this->buildDelayArray($durations, $fps, $frameCount);

        $frames = [];
        foreach ($pngPaths as $i => $path) {
            $image = $this->loadPng($path);
            if ($image === false) {
                throw new \RuntimeException($i === 0
                    ? 'Failed to load first frame: ' . $path
                    : 'Failed to load frame ' . $i . ': ' . $path);
            }

            try {
                // delayMs = cs * 10 round-trips exactly through the
                // canonical graphicControl() (round(delayMs / 10), then the
                // same [1, 65535] clamp the old per-frame GCE writer applied).
                $frames[] = GifFrame::fromGdImage($image, $delayCentiseconds[$i] * 10);
            } finally {
                imagedestroy($image);
            }
        }

        $bytes = CanonicalGifEncoder::new()
            ->withDifferencing(false)
            ->withLoops(0)
            ->encode($frames);
        file_put_contents($outputPath, $bytes);

        // The return MUST re-stat: encodeAtomically() reserves $outputPath with
        // fopen('x') and hands it to us over an already-open SplFileObject, and
        // BOTH seed PHP's global stat cache with the creation-time size 0. The
        // bare filesize() below would then read the stale 0 and return false
        // for a fully written GIF (the write itself is real — the rename that
        // follows moved the bytes). Clearing the path's cache makes the bool
        // the honest verdict its @return contract promises.
        clearstatcache(true, $outputPath);
        return is_file($outputPath) && filesize($outputPath) > 0;
    }

    public function isAvailable(): bool
    {
        return extension_loaded('gd');
    }

    public function name(): string
    {
        return 'php';
    }

    /**
     * Per-frame delay in centiseconds, matching the old writer's math: an
     * explicit durations list wins (missing tail falls back to 1000/$fps ms),
     * otherwise one uniform delay derived from fps.
     *
     * @param list<int>|null $durations
     * @return list<int>
     */
    private function buildDelayArray(?array $durations, int $fps, int $frameCount): array
    {
        if ($durations !== null) {
            $result = [];
            for ($i = 0; $i < $frameCount; $i++) {
                $ms = $durations[$i] ?? (1000 / $fps);
                $result[] = (int) round($ms / 10);
            }
            return $result;
        }

        $delay = (int) round(1000 / $fps / 10);
        return array_fill(0, $frameCount, $delay);
    }

    private function loadPng(string $path): \GdImage|false
    {
        if (!is_file($path)) {
            return false;
        }

        return @imagecreatefrompng($path);
    }
}
