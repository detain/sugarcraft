<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

/**
 * Why {@see Drain::untilEof()} stopped pulling a master.
 *
 * The three cases name the stop reasons the README's raw-material loop
 * teaches as the EOF/exit/expired taxonomy, so a caller branches on a
 * type instead of re-deriving why a drain ended. Each case is honest
 * about what the master did NOT say: only {@see self::Quiet()} is a
 * confirmed EOF; the other two mean bytes may still be in flight.
 *
 * No charmbracelet upstream: the taxonomy mirrors this package's own
 * read contract (`''` is EOF and ONLY EOF, null is "nothing this
 * instant" — see Contract\MasterPty::read()).
 */
enum DrainOutcome
{
    /** The master reported confirmed EOF (`''`): every slave closed and the kernel buffer drained. */
    case Quiet;

    /** The wall-clock budget lapsed before EOF arrived; the child may still be producing. */
    case Deadline;

    /** The byte cap was collected before EOF arrived; the tail is still unread. */
    case Capped;
}
