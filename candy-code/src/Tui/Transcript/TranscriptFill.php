<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use React\EventLoop\LoopInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\RenderFrame;

/**
 * Lays out the rows a frame left out, between the frames of a live program.
 *
 * {@see Renderer} paints only the end of a long transcript the first time it
 * meets it at a width, when somebody has promised to lay out the rest: this
 * is that promise. Each slice is short enough that typing and the spinner
 * never wait for it. Nothing on the screen depends on it, so nothing is
 * repainted when it is done, with one exception: a scroll that went far up
 * at once shows what a frame can paint without a pause, and this asks for the
 * next frame as soon as that gets further
 * ({@see Renderer::wantsRepaint()}).
 *
 * Only the interactive program installs it. Everybody else who renders a
 * frame has no loop to finish it on, and gets whole ones.
 */
final class TranscriptFill
{
    /** How long one slice may take, in nanoseconds; it overruns by one row at most. */
    private const SLICE_NS = 5_000_000;

    /** The same while somebody waits for the rows: a scroll further up than the frame shows. */
    private const WAITED_FOR_SLICE_NS = 10_000_000;

    /** Seconds the loop has to itself between two slices. */
    private const GAP_SECONDS = 0.002;

    private bool $armed = false;

    /** Whether this fill switched PHP's cycle collector off, and owes it back. */
    private bool $collectorOff = false;

    /** The frame a repaint was asked over, which is asked once. */
    private ?RenderFrame $repainting = null;

    /** @param \Closure(): void $repaint */
    private function __construct(private readonly LoopInterface $loop, private readonly \Closure $repaint)
    {
    }

    /**
     * Fill what frames leave out on $loop, until {@see uninstall()}.
     *
     * @param \Closure(): void $repaint has the program paint another frame of
     *        the state it is in
     */
    public static function install(LoopInterface $loop, \Closure $repaint): void
    {
        Renderer::leaveRowsTo((new self($loop, $repaint))->arm(...));
    }

    public static function uninstall(): void
    {
        Renderer::leaveRowsTo(null);
    }

    private function arm(): void
    {
        if ($this->armed) {
            return;
        }
        $this->armed = true;
        // Laying rows out makes garbage fast enough to set the collector off
        // every few slices, and each of its runs walks the whole session: a
        // tenth of a second on a very long one, where a slice is meant to be
        // five thousandths. It gets its turn once, when the fill is done.
        if (!$this->collectorOff && gc_enabled()) {
            gc_disable();
            $this->collectorOff = true;
        }
        $this->loop->addTimer(Renderer::publishedFrame()->scrolledShort() ? 0.0 : self::GAP_SECONDS, $this->slice(...));
    }

    private function slice(): void
    {
        $this->armed = false;
        try {
            $more = Renderer::fillTranscript(Renderer::publishedFrame()->scrolledShort() ? self::WAITED_FOR_SLICE_NS : self::SLICE_NS);
        } catch (\Throwable) {
            // A row that cannot be rendered fails the frame that needs it,
            // where the program reports it. Without this, every later frame
            // would leave the row out and fail here again.
            self::uninstall();
            $more = false;
        }
        if ($this->repainting !== Renderer::publishedFrame() && Renderer::wantsRepaint()) {
            $this->repainting = Renderer::publishedFrame();
            ($this->repaint)();
        }
        if ($more) {
            $this->arm();

            return;
        }
        $this->repainting = null;
        if ($this->collectorOff) {
            $this->collectorOff = false;
            gc_enable();
        }
    }
}
