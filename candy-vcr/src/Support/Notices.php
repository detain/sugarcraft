<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Support;

/**
 * The library's one stderr voice for non-fatal fallback notices.
 *
 * A reader that keeps its default on malformed input used to go quiet about
 * it (finding candy-vcr-018): the tape played, the rows it had dropped were
 * simply missing, and nothing named the file that lost them. One line per
 * fallback — naming the offending path and stating the default that was
 * kept — is what turns that amnesia into a diagnosable event.
 *
 * The render pipeline has its own channel for the same job
 * ({@see \SugarCraft\Vcr\Encode\TapeToGif::warnings()}, VCR-COPY-05), because
 * there a console output object is already in hand. A format reader has no
 * such seam: it is called from library code with no stream to write to, so
 * it writes to the process error stream directly — the shape
 * {@see \SugarCraft\Vcr\Format\CassetteLoader::writeTapeWarnings()} already
 * uses for load-time diagnostics. Carrying the `candy-vcr <surface>: ` label
 * is legitimate here and only here: a direct writer is never re-wrapped by a
 * CLI catch, which is why `ThrowPrefixCensusTest` scopes its ban to throws.
 *
 * Passing $stream (a memory handle in the pins) is the test seam; production
 * callers omit it and get STDERR.
 */
final class Notices
{
    private function __construct()
    {
    }

    /**
     * Write one `candy-vcr <surface>: warning: <message>` line.
     *
     * Never throws and never fatalises: a notice that cannot be written must
     * not turn a load that worked into a failure the caller has to explain.
     *
     * @param string      $surface Which door is speaking (`asciinema`, `player`, …).
     * @param string      $message The notice body — it must name the path.
     * @param resource|null $stream Override sink; null resolves to the process STDERR.
     */
    public static function warn(string $surface, string $message, mixed $stream = null): void
    {
        $handle = $stream ?? (defined('STDERR') ? \STDERR : @fopen('php://stderr', 'wb'));
        if (!is_resource($handle)) {
            return;
        }

        fwrite($handle, "candy-vcr {$surface}: warning: {$message}\n");
    }
}
