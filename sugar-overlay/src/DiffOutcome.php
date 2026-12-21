<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

/**
 * Which kind of emission {@see RenderSession::diff()} decided to hand back.
 *
 * The pre-SO-29 contract was a bare string whose empty value meant two
 * different things — a no-change delta and the cold prime that painted
 * nothing (sugar-overlay-018). The case split makes the two states
 * un-producible-by-accident: bytes ride {@see DiffResult::$bytes}.
 */
enum DiffOutcome
{
    /**
     * The session owed a whole frame — a {@see RenderSession::rememberFull()}
     * grant the driver did not take through
     * {@see RenderSession::beginFullFrame()} — and diff() honoured it:
     * {@see DiffResult::$bytes} is the full frame, already remembered.
     */
    case Full;

    /**
     * {@see DiffResult::$bytes} is the delta against the remembered frame —
     * possibly empty (sugar-cellbuffer DiffEncoder MM03: a no-change op
     * list encodes to zero bytes; painting nothing is exactly right).
     */
    case Delta;

    /**
     * The session has no baseline: nothing was painted and nothing was
     * remembered — the call mutated no state. Prime via
     * {@see RenderSession::rememberFull()} (or take the
     * {@see RenderSession::beginFullFrame()} gate) before expecting deltas.
     */
    case ColdPrime;
}
