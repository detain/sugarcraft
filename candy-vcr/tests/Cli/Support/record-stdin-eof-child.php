<?php

declare(strict_types=1);

// Child for RecordCommandStdinEofTest. Records a command with stdin already
// at EOF (the shape of `candy-vcr record -- <cmd> < /dev/null`) and prints
// "rc=<code>" once RecordCommand returns. STDOUT of the record goes to
// /dev/null, which always takes the bytes, so only the stdin-EOF path is in
// play. Modes:
//   silent  - `sleep 3; echo done`: silent past the stdin-EOF grace and the
//             old 2 s exit window, then exits 0 on its own.
//   chatty  - a child that never stops writing, recorded under a 64 KiB
//             post-EOF output cap.

require __DIR__ . '/../../../vendor/autoload.php';

use SugarCraft\Vcr\Cli\RecordCommand;

[, $cassette, $mode] = $argv;
$cmd = match ($mode) {
    'silent' => ['/bin/sh', '-c', 'sleep 3; echo done'],
    'chatty' => [\PHP_BINARY, '-r', 'for (;;) { echo str_repeat("x", 1023), "\n"; }'],
    default => null,
};
if ($cmd === null) {
    \fwrite(\STDERR, "unknown mode {$mode}\n");
    exit(90);
}

$stdin = \fopen('/dev/null', 'r');
$sink = \fopen('/dev/null', 'w');
$rc = (new RecordCommand($stdin, 64 * 1024))->run(
    ['--force', '--output', $cassette, '--', ...$cmd],
    $sink,
    \STDERR,
);
\fwrite(\STDOUT, "rc={$rc}\n");
