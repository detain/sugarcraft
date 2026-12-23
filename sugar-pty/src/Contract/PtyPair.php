<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Contract;

/**
 * A paired master and slave PTY endpoint.
 *
 * @see portable-pty.PtyPair
 */
interface PtyPair
{
    /**
     * The master leg. creack/pty returns the pair positionally from
     * `Open()` rather than through accessors.
     *
     * @see creack/pty.Open()
     */
    public function master(): MasterPty;

    /**
     * The slave leg (same positional-return shape as {@see self::master()}).
     *
     * @see creack/pty.Open()
     */
    public function slave(): SlavePty;
}
