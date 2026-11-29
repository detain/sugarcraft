<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * Where a {@see ByteWindow} stops growing: the boundary rule of the
 * byte-window mode, `LogReader::tailWindow($n, ByteWindow::new())`.
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
enum WindowBoundary: string
{
    /**
     * Growth stops once the window starts at offset 0 or just after a
     * newline, so its first byte begins a whole line and no cut fragment
     * of an older line is ever read as a record. This is the rule
     * candy-code's audit log reader walks back by.
     */
    case LineStart = 'line-start';
}
