<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * How {@see LogReader} treats the bytes of each line before it parses one:
 * `LogReader::new($path)->withLineMode(LineMode::Raw)`.
 *
 * Trimmed is the default and what a log viewer wants. Raw, the raw-line mode,
 * is for a reader that must answer each line exactly as written. It shares
 * only its per-line rules below with candy-code's audit log reader, not the
 * choice of which lines are the last $n: in both modes a torn final line
 * (no newline yet) is still answered by tail(), where that reader drops it,
 * and the backwards read has no fixed window, where LogTailWindow drops a
 * first line its window cut. Moving such a reader onto Raw changes what it
 * answers for an in-flight write. The byte-window mode,
 * `LogReader::tailWindow($n, ByteWindow::new())`, is the read that drops
 * the torn line and reads a growing window at the end of the file the way
 * that reader does (with no cap, unbounded for a line longer than the
 * window; {@see LogReader::withMaxLineBytes()} closes that
 * [sugar-log-033]); with Raw it
 * takes the same lines that reader takes from one file.
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
enum LineMode: string
{
    /**
     * Every carriage return at the end of the line, before its newline, is
     * dropped, and a line that is empty or whitespace only is not a record:
     * it is skipped and does not count toward the reader's $n or $limit.
     */
    case Trimmed = 'trimmed';

    /**
     * The raw-line mode. A carriage return before the newline stays on the
     * line, and a line of whitespace only (a lone carriage return included)
     * is a record that counts toward $n and $limit like any other. Only a
     * line with no bytes at all is still skipped, which is also what keeps
     * the empty piece after the file's last newline from becoming a record.
     */
    case Raw = 'raw';
}
