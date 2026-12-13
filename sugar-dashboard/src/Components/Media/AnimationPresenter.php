<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use InvalidArgumentException;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\GifFrame;
use SugarCraft\Animation\GifEncoder;

/**
 * Time-addressable playback for an animated GIF payload.
 *
 * Decoding happens once, up front; every later question ("which frame is
 * on screen at t?") is pure arithmetic over the stored frame list. Nothing
 * here arms a timer — a clock-driven caller ticks, reads frameAt(), and
 * repaints when the answer changes. The GIF is the video format this
 * presenter speaks: mp4 would need sugar-video, which sits outside this
 * library's dependency closure on purpose.
 */
final class AnimationPresenter
{
    /** Delay a frame carries when its Graphic Control Extension says none. */
    private const DEFAULT_DELAY_CS = 10;

    /** @var list<Frame> */
    private readonly array $frames;

    private readonly float $cycleSeconds;

    /**
     * @param list<Frame> $frames
     */
    private function __construct(array $frames, private readonly ?int $loopPlays)
    {
        $this->frames = $frames;

        $centis = 0;
        foreach ($frames as $frame) {
            $centis += $frame->delay > 0 ? $frame->delay : self::DEFAULT_DELAY_CS;
        }
        $this->cycleSeconds = $centis / 100;
    }

    /**
     * Decode once, keeping each frame's full-resolution RGBA capture.
     *
     * @throws InvalidArgumentException on anything that is not GIF bytes
     * @throws \RuntimeException when ext-gd is unavailable or the payload fails the decoder's bounds
     */
    public static function fromBytes(string $gifBytes, int $cellsW, int $cellsH): self
    {
        if (GraphicsPresenter::sniffMime($gifBytes) !== 'image/gif') {
            throw new InvalidArgumentException(
                'AnimationPresenter decodes GIF bytes only; still images go through GraphicsPresenter::render().'
            );
        }

        $frames = [];
        foreach (Decoder::decodeBytes($gifBytes, $cellsW, $cellsH, true) as $frame) {
            $frames[] = $frame;
        }

        return new self($frames, Decoder::loopCount($gifBytes));
    }

    /**
     * @return list<Frame>
     */
    public function frames(): array
    {
        return $this->frames;
    }

    public function frameCount(): int
    {
        return count($this->frames);
    }

    /**
     * Total playthroughs, null meaning "loop forever".
     */
    public function loopPlays(): ?int
    {
        return $this->loopPlays;
    }

    public function cycleSeconds(): float
    {
        return $this->cycleSeconds;
    }

    /**
     * The frame on screen at the given playback position.
     *
     * A finite loop count turns time past the last playthrough into null
     * (the animation is over and the caller should stop repainting); an
     * endless one wraps forever.
     */
    public function frameAt(float $elapsedSeconds): ?Frame
    {
        if ($this->frames === []) {
            return null;
        }

        if ($elapsedSeconds < 0.0) {
            throw new InvalidArgumentException('Playback time cannot be negative.');
        }

        if (
            $this->loopPlays !== null
            && $this->cycleSeconds > 0.0
            && $elapsedSeconds >= $this->cycleSeconds * $this->loopPlays
        ) {
            return null;
        }

        $position = $this->cycleSeconds > 0.0 ? fmod($elapsedSeconds, $this->cycleSeconds) : 0.0;

        $accrued = 0.0;
        foreach ($this->frames as $frame) {
            $accrued += ($frame->delay > 0 ? $frame->delay : self::DEFAULT_DELAY_CS) / 100;
            if ($position < $accrued) {
                return $frame;
            }
        }

        return $this->frames[count($this->frames) - 1];
    }

    /**
     * Transmit one playback position through the graphics ladder.
     *
     * Frames without an RGBA capture (the cell grid is text-renderable but
     * not protocol-transmittable) and finished playthroughs return the
     * empty string, leaving the caller's placeholder in place.
     */
    public function renderAt(
        float $elapsedSeconds,
        GraphicsPresenter $graphics,
        int $imageId = 1,
        int $cellsX = 0,
        int $cellsY = 0,
        int $cellsW = 0,
        int $cellsH = 0,
    ): string {
        $frame = $this->frameAt($elapsedSeconds);
        if ($frame === null) {
            return '';
        }

        if (! $frame->hasRgba()) {
            return '';
        }

        $gif = GifEncoder::new()
            ->withDifferencing(false)
            ->encode([GifFrame::new($frame->rgbaWidth(), $frame->rgbaHeight(), self::rgbTriplets($frame->rgbaBytes()), 0)]);

        return $graphics->render($gif, $imageId, $cellsX, $cellsY, $cellsW, $cellsH);
    }

    /**
     * Drop the alpha byte from each captured pixel (transparent pixels have
     * already been flattened by the decoder's capture).
     *
     * @return list<int>
     */
    private static function rgbTriplets(string $rgba): array
    {
        $pixels = [];
        $length = strlen($rgba);
        for ($i = 0; $i + 3 < $length; $i += 4) {
            $pixels[] = (ord($rgba[$i]) << 16) | (ord($rgba[$i + 1]) << 8) | ord($rgba[$i + 2]);
        }

        return $pixels;
    }
}
