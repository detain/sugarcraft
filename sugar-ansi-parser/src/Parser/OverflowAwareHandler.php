<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Parser;

/**
 * Opt-in declaration that a {@see Handler} wants the string-payload truncation
 * signal PUSHED at the moment the parser clips a payload, instead of polling
 * {@see Parser::stringOverflowed()} from inside the dispatch that carries it.
 *
 * The parser caps each DCS/OSC/SOS/PM/APC payload at its `maxStringBuffer`
 * and drops the bytes past it. That truth has always been readable through the
 * pull accessor — but only inside the dispatch window: a truncation-aware
 * consumer had to hold a reference to the parser, read the flag mid-dispatch,
 * and re-learn the window rule (the flag is cleared by the consuming dispatch
 * and discarded unread when a prelude is abandoned) through a differently
 * shaped door than the one subparameters got. {@see SubparamsAwareHandler}
 * closed exactly this gap for the parameter grouping flags (finding
 * sugar-ansi-parser-012 names the asymmetry); this interface is the overflow
 * half of the same symmetric door.
 *
 * The push fires at the two clip sites themselves — the per-byte `put()` drop
 * and the bulk sweep's clipped run — so it necessarily precedes the dispatch
 * whose payload the clip truncated, and the callback carries the cap as an
 * argument: the handler is told, in the same call chain that shows it the
 * bytes, that some of them never arrived. There is no window to miss and no
 * back-reference to go stale — window-stale-free by construction.
 *
 * One deliberate asymmetry with the pull: because the push rides the clip
 * event, a string that floods and is THEN abandoned without dispatching
 * (cross-type C1 cancel, {@see Parser::discard()}) has already pushed. That
 * is the push reporting the stream fact — payload bytes really were dropped —
 * where the pull's discard-unread rule guards the dispatch window, not the
 * stream. A consumer that only wants truncations attached to a dispatch
 * buffers the flag from the push and consumes it in its own dispatch leg; the
 * push ordering above makes that buffer unambiguous (one episode, one push,
 * push strictly before its dispatch).
 *
 * Like {@see BulkPrintHandler} and {@see SubparamsAwareHandler}, this is
 * deliberately a capability interface extending {@see Handler} rather than a
 * method on it: the parser resolves it once in its constructor via
 * `instanceof`, and handlers outside this repository that never implemented it
 * keep compiling — adding a required method to `Handler` would be a load-time
 * fatal for every existing implementation. Not implementing it is a complete
 * answer: non-opted handlers are dispatched with zero behaviour change, and
 * {@see Parser::stringOverflowed()} stays public and byte-compatible for BC.
 *
 * The contract on the call:
 *
 *  - It fires at most once per overflow episode — the false→true transition
 *    of the latch — not once per dropped byte: a 64 KiB+1 OSC payload pushes
 *    one call, not one per byte past the cap. A fresh string that floods
 *    again arms a fresh episode and pushes again (every dispatch, cancel and
 *    clear path resets the latch).
 *  - Both clip routes share the one edge, so a payload that crosses the cap
 *    mid-sweep and keeps dropping byte-per-byte after it still pushes once.
 *  - The `int` argument is the parser's configured `maxStringBuffer` cap in
 *    bytes — the length the payload was clipped to, not the payload's
 *    attempted length.
 *  - Exactly one sink receives it: the {@see Handler} instance passed to
 *    {@see Parser::__construct()}. A capable handler nested behind a plain
 *    wrapper receives nothing — the same sink law {@see SubparamsAwareHandler}
 *    documents.
 *
 * Lib-original — charmbracelet/x/ansi has no truncation push sink; upstream
 * consumers read parser state directly, which is the pull-window shape this
 * door replaces.
 */
interface OverflowAwareHandler extends Handler
{
    /**
     * Receive the truncation signal: the payload of the string sequence now
     * being accumulated hit the cap and further payload bytes are being
     * dropped. Called immediately at the clip, before the dispatch that will
     * carry the truncated payload.
     *
     * @param int $maxBytes The parser's string-buffer cap, in bytes — the
     *                      length the payload was clipped to.
     */
    public function stringOverflow(int $maxBytes): void;
}
