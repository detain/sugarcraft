<?php

/**
 * English (default) translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Usage: candy-ansi-inspect [file]...\n  or:  cmd | candy-ansi-inspect\n  or:  candy-ansi-inspect [--help | -h]\n  or:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nOptions:\n      --json          report the segments as a JSON array\n      --show-offsets  prefix each report line with its byte offset\n      --version       print version information and exit\n  -h, --help          display this help and exit",
    // Bulk header: the GNU tail `==> path <==` convention.
    // Format chrome, not prose — identical in every catalogue.
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: cannot read: {path}",
    'cli.wrapper_note' => "  (stream wrappers such as php:// or data:// are not accepted)",
    'cli.pty_unavailable' => "candy-ansi-inspect: cannot start a pseudo-terminal: {reason}",
];
