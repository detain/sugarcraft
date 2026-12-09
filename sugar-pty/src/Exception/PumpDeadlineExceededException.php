<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Exception;

use SugarCraft\Pty\Lang;
use SugarCraft\Pty\PtyException;

/**
 * Raised when {@see \SugarCraft\Pty\Posix\PosixPump::run()} is given an
 * exit deadline and the child has not exited when it lapses.
 *
 * This is the loud failure that replaces a hang. A run without that deadline
 * keeps the pump-family contract (no internal bound, the caller bounds it),
 * and a test built on such a run can only hang. With the deadline, the same
 * stall fails with a name, the elapsed time and the count of bytes that did arrive.
 *
 * The pump never kills the child: it hands back whatever is still alive, and
 * {@see $childRunning} says whether that is the case. The caller kills and
 * reaps it, exactly as it would after a `-1` return.
 *
 * Original work: no upstream counterpart.
 */
final class PumpDeadlineExceededException extends PtyException
{
    public function __construct(
        string $message,
        public readonly float $deadlineSec,
        public readonly float $elapsedSec,
        public readonly int $readBytes,
        public readonly bool $childRunning,
    ) {
        parent::__construct($message);
    }

    /**
     * Build the exception for a run whose exit deadline lapsed.
     *
     * @param int $readBytes bytes the run read from the master before giving up
     */
    public static function forChild(float $deadlineSec, float $elapsedSec, int $readBytes, bool $childRunning): self
    {
        return new self(
            Lang::t('pump.exit_deadline_exceeded', [
                'deadline' => \sprintf('%.3f', $deadlineSec),
                'elapsed' => \sprintf('%.3f', $elapsedSec),
                'read' => (string) $readBytes,
                'state' => $childRunning ? 'still running' : 'exited during the final drain',
            ]),
            $deadlineSec,
            $elapsedSec,
            $readBytes,
            $childRunning,
        );
    }
}
