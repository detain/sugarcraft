<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * How {@see LogReader} treats the bytes of each line before it parses one:
 * `LogReader::new($path)->withLineMode(LineMode::Raw)`.
 *
 * Trimmed is the default and what a log viewer wants. Raw, the raw-line mode,
 * is for a reader that must answer the same lines another tail of the same
 * file answers byte for byte (candy-code's audit log reader keeps both rules
 * below), so the two never disagree on what the last $n lines are.
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
enum LineMode: string
{
    /**
     * A carriage return before the newline is dropped from the line, and a
     * line that is empty or whitespace only is not a record: it is skipped
     * and does not count toward the reader's $n or $limit.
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
