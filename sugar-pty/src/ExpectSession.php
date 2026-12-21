<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Contract\Child;

/**
 * A scripted PTY session that owns its own read cursor.
 *
 * Mirrors Python `pexpect.spawn`'s stateful read leg: one object holds the
 * buffer and the byte totals, so the caller never carries either between
 * steps. {@see Expect} is readonly, which means
 * {@see Expect::collectWindow()} can only hand back the successor cursor
 * ({@see ExpectWindow::$next}) and the successor totals
 * ({@see ExpectWindow::$retained}/{@see ExpectWindow::$dropped}) and leave the
 * carry to the caller — and a dropped carry is a silently wrong transcript,
 * never an error. This class is the carry: `window()` runs the next bounded
 * read on the cursor it holds, adopts the successor cursor and the successor
 * totals, and then hands back the window.
 *
 * The session is deliberately STATEFUL, and is the one leg of the expect API
 * that is. Advancing the cursor is its whole job; a `with*()` that returned a
 * new session would put the footgun straight back, since a caller could still
 * keep the old one. So it has no withers — `window()` moves `$this` and
 * returns what it read. `collectWindow()` stays the documented low-level leg
 * for a caller that keeps its own cursor, and {@see cursor()} hands that
 * cursor over at any point in the script.
 *
 * ```php
 * $session = Expect::on($master)
 *     ->session(maxBytes: 64_000, deadline: $wall, child: $child);
 *
 * $login = $session->window(2.0, '/login: /');
 * $master->write("alice\n");
 * $prompt = $session->window(2.0, '/# $/');
 *
 * echo $session->retained(), ' bytes kept, ', $session->dropped(), ' refused';
 * ```
 *
 * The byte cap is session-wide and this object is what makes that true:
 * `$maxBytes` is the ceiling over EVERY window, so a ten-step script cannot
 * collect ten caps. Once the cap has refused a byte the transcript has ended,
 * and every later window of the session reports nothing and counts everything
 * it was handed as dropped — the rule that keeps the transcript a byte prefix
 * of the child's stream however many steps run.
 */
final class ExpectSession
{
    /**
     * Window length `window()` waits for when the caller asks for no length:
     * long enough for a prompt to paint on a warm child, short enough that a
     * mis-scripted step cannot stall a whole plan on one default.
     */
    public const DEFAULT_WINDOW_SECONDS = 1.0;

    private Expect $cursor;

    private int $retained = 0;

    private int $dropped = 0;

    /**
     * @param float                       $deadline  Absolute wall deadline for the WHOLE
     *                                                session, as `microtime(true)` — what
     *                                                {@see Expect::session()} passes as
     *                                                `PHP_FLOAT_MAX` when given null, which
     *                                                means no wall deadline and every window
     *                                                waits its own length.
     * @param Child|null                  $child     Child whose exit ends every window early.
     * @param (\Closure(): void)|null     $heartbeat Fired once per read pass of every window.
     * @param (\Closure(string): void)|null $onChunk Raw bytes per read of every window, before retention.
     */
    public function __construct(
        Expect $cursor,
        private readonly int $maxBytes,
        private readonly float $deadline,
        private readonly ?Child $child = null,
        private readonly ?\Closure $heartbeat = null,
        private readonly ?\Closure $onChunk = null,
    ) {
        // Same law as Expect's `maxBuffer`: a cap at or below zero can only ever
        // refuse every byte, so the transcript is empty by construction and the
        // caller means something else. Fail loud rather than collect nothing.
        if ($maxBytes <= 0) {
            throw new \InvalidArgumentException("maxBytes must be > 0, got {$maxBytes}");
        }

        $this->cursor = $cursor;
    }

    /**
     * Run the next bounded read window on the cursor this session holds, then
     * move that cursor past it.
     *
     * Nothing threaded in, nothing to keep out: the cap, the wall deadline, the
     * child and the callbacks are the session's own, the running byte totals are
     * passed down and adopted back for you, and the successor cursor becomes this
     * session's cursor before the window is returned. So `window()` with no
     * arguments at all is a complete step, and two windows of one session can
     * neither report the same byte twice nor spend the cap twice.
     *
     * The window's own end conditions and the retention rule are
     * {@see Expect::collectWindow()}'s, unchanged — this is that leg with the
     * carry taken care of, not a second engine.
     *
     * @param float       $windowSeconds Window length from now, in seconds.
     * @param string|null $regex         PCRE matched against this window's retained
     *                                   output; null collects without matching. An
     *                                   invalid regex throws and leaves the session
     *                                   exactly where it was, so the step can be
     *                                   re-planned without losing its bytes.
     *
     * @throws \InvalidArgumentException on an invalid regex, before any state moves.
     */
    public function window(
        float $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
        ?string $regex = null,
    ): ExpectWindow {
        $window = $this->cursor->collectWindow(
            windowSeconds: $windowSeconds,
            deadline: $this->deadline,
            maxBytes: $this->maxBytes,
            retained: $this->retained,
            dropped: $this->dropped,
            regex: $regex,
            child: $this->child,
            heartbeat: $this->heartbeat,
            onChunk: $this->onChunk,
        );

        // Assigned before the window is handed back, so no caller ever observes a
        // session still pointing at bytes it has already reported. `next` is the
        // same instance when the window consumed nothing.
        $this->cursor = $window->next ?? $this->cursor;
        $this->retained = $window->retained;
        $this->dropped = $window->dropped;

        return $window;
    }

    /**
     * The Expect the next window runs on: this session's cursor, already past
     * every byte reported so far. It is what a caller hands to a leg that only
     * takes an Expect, such as the low-level `collectWindow()` for a final
     * drain under a deadline of its own.
     */
    public function cursor(): Expect
    {
        return $this->cursor;
    }

    /** Session total of retained bytes, as it stands after every window run so far. */
    public function retained(): int
    {
        return $this->retained;
    }

    /** Session total of bytes the cap has refused so far; non-zero ends the transcript. */
    public function dropped(): int
    {
        return $this->dropped;
    }
}
