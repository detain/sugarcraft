<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\Msg;

/**
 * Sentinel that asks the runtime to stop the loop. The teardown path is
 * the one Ctrl-C triggers, but the exit channel does NOT distinguish the
 * two: `Program::stopSignal()` is set only by the OS-signal path
 * (SIGINT/SIGTERM/SIGHUP), so a dispatched InterruptMsg leaves it null
 * and a well-behaved bin still exits 0 — the same as a graceful
 * {@see QuitMsg}. The only delivered difference is the cassette marker:
 * QuitMsg records one, InterruptMsg does not.
 *
 * Mirrors charmbracelet/bubbletea.InterruptMsg.
 *
 * A cooperative stop-mark that would split the exit codes is a runtime
 * change outside this msg group (sugar-core-060).
 */
final class InterruptMsg implements Msg
{
}
