<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

/**
 * The outcome of one bounded read window from {@see Expect::collectWindow()}.
 *
 * `retained` and `dropped` are the session totals AFTER this window, which is
 * what keeps one byte budget across every step of a scripted session rather
 * than one cap per step.
 *
 * `next` is the Expect the following window runs on: the same master and
 * state, with the buffer this window consumed cleared. Expect is readonly, so
 * the instance that made this window still holds that buffer.
 * {@see ExpectSession} adopts `next` and the totals as its own state, which is
 * why a scripted session is built on it and this VO is what the low-level
 * {@see Expect::collectWindow()} leg hands back.
 */
final class ExpectWindow
{
    /**
     * @param string $output      bytes retained by this window, under the cap
     * @param ?bool  $matched     null when no regex was asked for; true when the
     *                            regex matched the retained output; false otherwise
     * @param bool   $childExited the child was seen gone during or at the end of the window
     * @param bool   $wallHit     the window closed because the wall deadline passed
     *                            without a match or a child exit
     * @param int    $retained    session total of retained bytes after this window
     * @param int    $dropped     session total of bytes refused by the cap after this window
     * @param bool   $eof         the master reached EOF during the window, so no more output can follow
     * @param ?Expect $next       the Expect to run the next window on, buffer already consumed
     */
    public function __construct(
        public readonly string $output,
        public readonly ?bool $matched,
        public readonly bool $childExited,
        public readonly bool $wallHit,
        public readonly int $retained,
        public readonly int $dropped,
        public readonly bool $eof = false,
        public readonly ?Expect $next = null,
    ) {
    }
}
