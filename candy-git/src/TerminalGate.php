<?php

declare(strict_types=1);

namespace SugarCraft\Git;

/**
 * The launcher's terminal-access decision, as one pure truth table, the same
 * on every OS.
 *
 * The UI is drawn on stdout, so a stdout that is not a terminal refuses, and
 * the probe is never asked: opening the controlling terminal instead would
 * HIJACK a `candy-git | cat` caller's screen rather than respect the pipe
 * (`/dev/tty`), and on Windows it opens the console of ANY process that has
 * one (CONIN$/CONOUT$), so a run with redirected output drew into a console
 * nobody looked at and waited forever for a key.
 *
 * A redirected stdin alone is different: the screen is there and only the key
 * channel is missing (`candy-git < file`, candy-git-124), so the probe
 * (Tty::openTty) supplies it, and the refusal comes only when it has none.
 *
 * Under mintty (Git for Windows' default terminal) without ConPTY, native
 * Windows PHP's std streams are named pipes in front of the window
 * (candy-git-055). Nothing can be drawn there either, but the user piped
 * nothing, so that refusal does not blame a pipe.
 */
final class TerminalGate
{
    /**
     * @param bool $minttyPipes a native Windows process under mintty, whose
     *        std streams are pipes without anyone having redirected them
     * @param callable():?array{0:resource,1:resource} $openTty lazily opens
     *        the controlling terminal; asked only when stdout is a terminal
     *        and stdin is not.
     * @return array{boot: bool, streams: ?array{0:resource, 1:resource}, key: ?string}
     *         `streams` null means "boot on STDIN/STDOUT"; `key` names the
     *         refusal message when boot is false.
     */
    public static function decide(bool $outTty, bool $inTty, bool $minttyPipes, callable $openTty): array
    {
        if (!$outTty) {
            return ['boot' => false, 'streams' => null, 'key' => $minttyPipes ? 'cli.needs_tty' : 'cli.piped_stdout'];
        }

        if ($inTty) {
            return ['boot' => true, 'streams' => null, 'key' => null];
        }

        $tty = $openTty();

        if ($tty === null) {
            return ['boot' => false, 'streams' => null, 'key' => 'cli.needs_tty_input'];
        }

        // stdout is a terminal already: only the key channel is swapped.
        return ['boot' => true, 'streams' => [$tty[0], STDOUT], 'key' => null];
    }
}
