<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

/**
 * Session-owning resident overlay driver — the place render state LIVES.
 *
 * The whole point of sugar-overlay's diff machinery (the {@see RenderSession}
 * row-reuse of sugar-overlay-006 and the {@see SegmentMemo} backdrop/foreground
 * tokenize memo) is that it pays off ACROSS paints. Every one of those caches
 * rides the objects a {@see Veil} carries, so a host that mints a fresh
 * `Veil::new()` per frame keeps none of them: each new instance re-tokenizes
 * the world, primes a full emit and ships the whole undimmed frame again —
 * correct, but it pays the full frame's cost every tick (sugar-overlay-005).
 *
 * This class is the door that makes the right habit the easy one. Hold ONE
 * driver in program state, exactly as you would hold one Veil, and call
 * {@see self::render()} each tick: it owns a single Veil — and through it one
 * RenderSession and one SegmentMemo — for the driver's whole life, so the
 * second paint of an unchanged frame re-walks zero rows and emits a delta,
 * not the world. The economics are pinned in a test, not prose
 * (see {@see OverlayDriverTest}).
 *
 * The door set follows the sugar-core Model idiom so the driver drops into an
 * `update()`/`view()` loop by shape:
 *
 *  - {@see self::render()} — composite one frame (the view()/redraw call);
 *  - {@see self::lastScannableFrame()} — the FULL frame to feed
 *    {@see Veil::scan()} (a delta carries no zone markers, so hit-testing on
 *    the diffing path must scan THIS, never what render() just returned);
 *  - {@see self::resize()} — the screen changed underneath (a WindowSizeMsg,
 *    or a child process that owned stdout): forget the remembered frame so the
 *    next render() resynchronises with a full emit.
 *
 * A driver is deliberately NOT immutable and carries no `with*()` setters: it
 * is the mutable companion to the immutable Veil, the same role
 * {@see RenderSession} plays one level down. Configure the veil you want at
 * {@see self::new()} and vary the CONTENT per render() call — that is the axis
 * a resident modal moves on each tick. For an appearance change mid-flight,
 * derive a clone off {@see self::veil()} (`->withBackdrop(...)`): every
 * `with*()` clone shares the same RenderSession and SegmentMemo by design, so
 * the retention survives the swap.
 *
 * @see RenderSession
 * @see SegmentMemo
 */
final class OverlayDriver
{
    /** The one veil this driver paints through — and with it the session + memo it owns across renders. */
    private readonly Veil $veil;

    private function __construct(Veil $veil)
    {
        $this->veil = $veil;
    }

    /**
     * A resident driver over $veil, or a default {@see Veil::new()} when none
     * is given. Pass the veil already configured (backdrop, border, placement)
     * — the driver keeps that one instance and its render state for its whole
     * life.
     */
    public static function new(?Veil $veil = null): self
    {
        return new self($veil ?? Veil::new());
    }

    /**
     * Composite $foreground over $background through the held veil, at the
     * veil's own {@see Veil::placement()}.
     *
     * The first call (and every call after a {@see self::resize()}) returns the
     * full frame and remembers it; a later call whose canvas dimensions are
     * unchanged returns the cell diff against the remembered frame — and an
     * unchanged re-composite ships zero bytes. That is the retention paying
     * off: the same content painted twice on one driver re-walks no rows and
     * re-segments no backdrop.
     */
    public function render(string $foreground, string $background): string
    {
        return $this->veil->place($foreground, $background);
    }

    /**
     * The FULL frame behind the most recent {@see self::render()}, or null if
     * nothing has painted yet.
     *
     * On the diffing path render() returns a cursor-addressed delta that
     * carries no zone markers, so hit-testing must scan THIS string — feed it
     * to {@see Veil::scan()} (or sugar-mouse's Scanner) and then
     * {@see Veil::hit()}. This is the driver's lastScannableFrame door.
     */
    public function lastScannableFrame(): ?string
    {
        return $this->veil->lastFullFrame();
    }

    /**
     * Forget the remembered frame so the next {@see self::render()} comes out
     * full — the WindowSizeMsg / "the screen changed underneath" handler.
     *
     * Delegates to {@see Veil::resetPreviousFrame()}, which also re-arms the
     * empty-scrim tripwire for the lineage: a reset is a fresh start.
     */
    public function resize(): void
    {
        $this->veil->resetPreviousFrame();
    }

    /** The veil this driver owns — scan()/hit() it after {@see self::render()}. */
    public function veil(): Veil
    {
        return $this->veil;
    }
}
