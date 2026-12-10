<?php

/**
 * English (default) translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Usage: candy-ansi-inspect [file]...\n  or:  cmd | candy-ansi-inspect\n  or:  candy-ansi-inspect [--help | -h]",
    // Bulk header: the GNU tail `==> path <==` convention.
    // Format chrome, not prose — identical in every catalogue.
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: cannot read: {path}",
    'cli.wrapper_note' => "  (stream wrappers such as php:// or data:// are not accepted)",
    'cli.pty_unavailable' => "candy-ansi-inspect: cannot start a pseudo-terminal: {reason}",
];
