<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use InvalidArgumentException;
use SugarCraft\Animation\AnimationSchedule;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\GifFrame;
use SugarCraft\Animation\GifEncoder;

/**
 * Time-addressable playback for an animated GIF payload.
 *
 * Decoding happens once, up front; every later question ("which frame is
 * on screen at t?") is a read of the sugar-animation
 * {@see AnimationSchedule} VO built from the frame list — sa-S09
 * (sugar-animation-018) retired this class's parallel delay engine (its
 * own DEFAULT_DELAY_CS = 10 fallback and its own accrual walk) so the
 * lib's ONE delay-0 policy and prefix-sum table are the single truth here
 * too. Nothing arms a timer — a clock-driven caller ticks, reads
 * frameAt(), and repaints when the answer changes. The GIF is the video
 * format this presenter speaks: mp4 would need sugar-video, which sits
 * outside this library's dependency closure on purpose.
 */
final class AnimationPresenter
{
    /** @var list<Frame> */
    private readonly array $frames;

    /**
     * The lib's schedule table: prefix sums of the frame periods, delay-0
     * semantics included (sa-S09, sugar-animation-018). Finding
     * sugar-dashboard-263's "sum once, not per lookup" law rides it — the
     * VO builds its table once at the mint.
     */
    private readonly AnimationSchedule $schedule;

    /**
     * Re-encoded single-frame GIFs by frame index. Post-decode frames are
     * immutable, so the encoder output for an index can never change and
     * renderAt() was paying a full pixel walk plus an encoder run on every
     * repaint of the same position (finding sugar-dashboard-134).
     *
     * @var array<int, string>
     */
    private array $encodedFrames = [];

    /**
     * @internal test seam — counts real single-frame encodes, never production logic.
     */
    private static int $frameEncodes = 0;

    /**
     * @param list<Frame> $frames
     */
    private function __construct(array $frames, private readonly ?int $loopPlays)
    {
        $this->frames = $frames;
        $this->schedule = AnimationSchedule::fromFrames($frames);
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
        return $this->schedule->cycleSeconds();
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
        $index = $this->frameIndexAt($elapsedSeconds);

        return $index === null ? null : $this->frames[$index];
    }

    /**
     * Which frame owns the given playback position, as an index into frames().
     */
    private function frameIndexAt(float $elapsedSeconds): ?int
    {
        if ($this->frames === []) {
            return null;
        }

        if ($elapsedSeconds < 0.0) {
            throw new InvalidArgumentException('Playback time cannot be negative.');
        }

        $cycle = $this->schedule->cycleSeconds();
        if (
            $this->loopPlays !== null
            && $cycle > 0.0
            && $elapsedSeconds >= $cycle * $this->loopPlays
        ) {
            return null;
        }

        return $this->schedule->frameAt($elapsedSeconds);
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
        $index = $this->frameIndexAt($elapsedSeconds);
        if ($index === null) {
            return '';
        }

        $frame = $this->frames[$index];

        if (! $frame->hasRgba()) {
            return '';
        }

        return $graphics->render($this->encodedGif($index, $frame), $imageId, $cellsX, $cellsY, $cellsW, $cellsH);
    }

    /**
     * The frame's captured pixels as a standalone single-frame GIF.
     *
     * Cached by index: the decoder hands out immutable frames, so a repaint at
     * the same playback position used to re-walk every pixel and re-run the
     * encoder for byte-identical output (finding sugar-dashboard-134).
     */
    private function encodedGif(int $index, Frame $frame): string
    {
        if (isset($this->encodedFrames[$index])) {
            return $this->encodedFrames[$index];
        }

        self::$frameEncodes++;

        return $this->encodedFrames[$index] = GifEncoder::new()
            ->withDifferencing(false)
            ->encode([GifFrame::new($frame->rgbaWidth, $frame->rgbaHeight, self::rgbTriplets($frame->rgbaBytes()), 0)]);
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
