<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server;

use SugarCraft\Log\LogTailWindow;

/**
 * The shared tail reader for the server's own 0600 log file.
 *
 * Two doors read a server.log through the SAME code (C-WEB-5.f): the CLI
 * `serve logs` verb ({@see \SugarCraft\Code\Cli\Serve::logs()}, which keeps
 * its own lstat refusal branch because it owns its exit codes and Lang
 * messages) and the admin-scoped `server.logs` RPC
 * ({@see \SugarCraft\Code\Protocol\Methods\ServerMethods}, which answers a
 * flattened, capped {@see self::answer()}). Lifting the byte-window read
 * here keeps the two from ever disagreeing about WHICH bytes the tail is.
 *
 * Trust boundary, settled by the owner (plan §6.1 ruling R13): every line
 * {@see ErrorLog} writes says the log lines "go to the 0600 server.log and
 * never onto the wire" — and that law holds unchanged for every surface
 * except exactly one. The owner accepted Admin-scope log lines on the wire:
 * the `server.logs` RPC reads them, flattened ({@see ErrorLog::flatten()},
 * control bytes collapsed, each line clipped to its message bound) and
 * capped by line count and total bytes, behind {@see Scope::Admin}. Log
 * lines can quote prompts or paths, so the Admin door is the whole gate;
 * an Admin principal can already stop the server and read its transcripts,
 * which the same lines cannot out-secret. When the live file is absent or
 * not a regular file (a foreground launch never wrote one, or something was
 * planted at its name), the answer is the empty list with the `no_log`
 * machine reason token — never prose, because server text stays
 * untranslated and the browser maps the token to its own chrome string.
 */
final class LogTail
{
    /** How far back from the end of a single file {@see self::tail()} reads. */
    public const WINDOW_BYTES = 256 * 1024;

    /** Lines `server.logs` answers with when the request names none. */
    public const DEFAULT_LINES = 100;

    /** The most lines any `server.logs` answer carries. */
    public const MAX_LINES = 200;

    /** The most bytes (joined, flattened) any `server.logs` answer carries. */
    public const ANSWER_MAX_BYTES = 32_768;

    /** Machine reason token: this server has no regular server.log to read. */
    public const REASON_NO_LOG = 'no_log';

    private function __construct()
    {
    }

    /**
     * The last $count lines of $path and the byte offset reading stopped at.
     *
     * The read is sugar-log's {@see LogTailWindow}, held to {@see self::WINDOW_BYTES}:
     * blank lines kept and counted, a carriage return kept on its line, the
     * window's first (possibly partial) line dropped when the file outruns
     * it, the offset taken from the handle that read the window, and an
     * unopenable path answering no lines at offset 0.
     *
     * The read is the ONE file at $path: the SL-ROT-1 generation walk is
     * bound off here (cure 2026-12-09) so `serve logs` answers exactly the
     * bytes of the file it follows and the offset stays that file's size
     * for a resume. The cross-generation law lives in {@see self::answer()}.
     *
     * The public surface is kept as it was before the read moved onto the
     * window, for direct callers that do not pre-check: $count is applied
     * as `array_slice($lines, -$count)` over every line in the window, so 0
     * answers every line and a negative count drops that many from the
     * front instead of throwing, and a symlink at $path is followed to its
     * target (the window itself refuses one by lstat). Two path shapes do
     * answer differently from the old fopen() read: a directory now answers
     * no lines at offset 0 rather than its fstat size, and a fifo answers
     * no lines at offset 0 rather than blocking in fopen(). Both current
     * callers lstat-check a regular file and ask for at least one line
     * first, so none of these differences reaches them.
     *
     * @return array{0: list<string>, 1: int}
     */
    public static function tail(string $path, int $count): array
    {
        $target = \realpath($path);
        [$lines, $offset] = LogTailWindow::new($target === false ? $path : $target)
            ->withWindowBytes(self::WINDOW_BYTES)
            ->withMaxGenerations(0)
            ->lines(\PHP_INT_MAX);

        return [\array_slice($lines, -$count), $offset];
    }

    /**
     * The wire answer for one state directory: the newest $count flattened
     * lines across the rotated generations a server writes
     * ({@see StateDir::rotateLog()} stacks `server.log` over `.1` over `.2`),
     * trimmed from the OLDEST end until the joined answer fits
     * {@see self::ANSWER_MAX_BYTES}.
     *
     * The live file's regular-file shape is the door: absent, or a symlink,
     * fifo or directory planted at `server.log`, and the answer is the empty
     * list with {@see self::REASON_NO_LOG}. The generations are read as ONE
     * bounded walk through {@see LogTailWindow}: it stops at the first
     * missing or non-regular generation, and at the ceiling
     * {@see StateDir::LOG_FILES} itself keeps (live over `.1` over `.2` —
     * {@see StateDir::rotateLog()}), so a file planted past the retained
     * stack never reaches the wire. The live file alone decides whether a
     * log exists. Cure 2026-12-09 (SL-ROT-1): reading each generation
     * through its own tail() double-counted the stack and walked past that
     * ceiling.
     *
     * @return array{lines: list<string>, reason: ?string}
     */
    public static function answer(string $stateDir, int $count): array
    {
        $live = \rtrim($stateDir, '/') . '/' . StateDir::LOG_FILE;
        if (!self::isRegular($live)) {
            return ['lines' => [], 'reason' => self::REASON_NO_LOG];
        }

        $want = \max(1, \min($count, self::MAX_LINES));

        [$lines] = LogTailWindow::new($live)
            ->withWindowBytes(self::WINDOW_BYTES)
            ->withMaxGenerations(StateDir::LOG_FILES - 1)
            ->lines($want);

        /** @var list<string> $newestFirst flattened lines, newest first */
        $newestFirst = [];
        for ($index = \count($lines) - 1; $index >= 0 && \count($newestFirst) < $want; --$index) {
            $newestFirst[] = ErrorLog::flatten($lines[$index]);
        }

        /** @var list<string> $kept newest-first subset inside the byte budget */
        $kept = [];
        $bytes = 0;
        foreach ($newestFirst as $line) {
            $cost = \strlen($line) + ($kept === [] ? 0 : 1);
            if ($bytes + $cost > self::ANSWER_MAX_BYTES) {
                break;
            }

            $bytes += $cost;
            $kept[] = $line;
        }

        return ['lines' => \array_reverse($kept), 'reason' => null];
    }

    /**
     * The regular-file shape check both doors run before reading — lstat,
     * never stat, so a symlink at the log name is refused rather than
     * followed out of the state dir.
     */
    private static function isRegular(string $path): bool
    {
        \clearstatcache(true, $path);
        $stat = @\lstat($path);

        return $stat !== false && ((int) $stat['mode'] & 0o170000) === 0o100000;
    }
}
