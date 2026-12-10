<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

/**
 * The image-paste ladder: the read tools a host credibly has.
 *
 * {@see Chain} copies text OUT; this class plans how an image comes back IN -
 * the screenshot a grab tool parked on the clipboard, read by the same family
 * of native commands, in the `pngpaste` → `wl-paste` → `xclip` order. Like the
 * chain it is a PLAN, not a spawn: the matrix and nothing else lives here, so
 * the caller (candy-code's `Support/ClipboardImage`) keeps the destination
 * file descriptor, the scrubbed child environment, and the deadline - each
 * read arm needs a different handoff (`pngpaste` takes the destination as an
 * argument; `wl-paste`/`xclip` write the image to stdout), and no uniform
 * runner could serve both.
 *
 * The laws this class owns:
 * - PLAN ONLY. No proc_open, no timers, no throwing. Determinism by
 *   construction: {@see plan()} answers the same list for the same inputs.
 * - ARGV, NEVER A SHELL. The same rule {@see Chain} holds on the copy side:
 *   argv arrays whose first element the probe resolved.
 * - STICKING ARMS. The environment tests stack rather than exclude, matching
 *   the ladder the copy side already trusts: an X11 session forwarded into a
 *   Wayland box credibly has both tools, and trying the X11 one after a
 *   failed Wayland read is the point, not a race.
 *
 * Deliberate absences, pinned by the suite so a future edit cannot drift
 * them silently:
 * - NO TMUX ARM. tmux buffers carry text; tmux paste-buffer has no image
 *   semantics, so an arm here would be a promise the buffer cannot keep.
 *   (The copy chain's tmux arm stops its ladder; this one simply never
 *   starts it.)
 * - NO WINDOWS ARM. Reading a PNG off the Windows clipboard needs inline
 *   C# through PowerShell - a one-liner shell, which is exactly what the
 *   argv-only law forbids - and no vendored argv tool does the job. Linux
 *   under WSL stays on the X11/Wayland arms it already has.
 */
final class Paste
{
    /**
     * Substitution token a caller replaces with the destination path when it
     * dispatches a {@see self::plan()} row that carries it ({@code pngpaste}
     * wants the file named; the stdout arms never contain it).
     */
    public const DESTINATION_PLACEHOLDER = '{dest}';

    /** No instances: this is a matrix, not a session. */
    private function __construct()
    {
    }

    /**
     * The candidate ladder for this host: every argv as it would run, in
     * preference order, with argv[0] replaced by the located absolute path.
     * A row containing {@see self::DESTINATION_PLACEHOLDER} takes the image
     * destination as an argument; every other row writes the image bytes to
     * stdout.
     *
     * @param array<string, string> $environment keys read: WAYLAND_DISPLAY, DISPLAY
     * @param callable(string):?string $locate binary → absolute path, or null when absent
     * @return list<list<string>>
     */
    public static function plan(string $osFamily, array $environment, callable $locate): array
    {
        $value = static fn (string $key): string => (string) ($environment[$key] ?? '');
        $candidates = [];
        $add = static function (string $binary, string ...$args) use (&$candidates, $locate): void {
            $path = $locate($binary);
            if ($path === null || $path === '') {
                return;
            }

            $candidates[] = array_merge([$path], $args);
        };

        if ($osFamily === 'Darwin') {
            $add('pngpaste', self::DESTINATION_PLACEHOLDER);
        }

        if ($value('WAYLAND_DISPLAY') !== '') {
            $add('wl-paste', '--no-newline', '--type', 'image/png');
        }

        if ($value('DISPLAY') !== '') {
            $add('xclip', '-selection', 'clipboard', '-target', 'image/png', '-out');
        }

        return $candidates;
    }
}
