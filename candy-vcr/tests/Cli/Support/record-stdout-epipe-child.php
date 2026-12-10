<?php

declare(strict_types=1);

// Child for RecordCommandStdoutEpipeTest. Records a child that never stops
// writing into a STDOUT whose reader is already gone, the shape of
// `candy-vcr record -- seq 100000 | head -n 1`. The pump's write to STDOUT
// fails with EPIPE and run() returns -1 with the child alive and nobody left
// reading the master. Prints "rc=<code>" once RecordCommand returns; a
// RecordCommand that waits on that child without a bound never gets there,
// and the parent test's deadline fails it instead of hanging the suite.

require __DIR__ . '/../../../vendor/autoload.php';

use SugarCraft\Vcr\Cli\RecordCommand;

$cassette = $argv[1];
$pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
if ($pair === false) {
    \fwrite(\STDERR, "stream_socket_pair failed\n");
    exit(90);
}
[$sink, $reader] = $pair;
\fclose($reader);

$stdin = \fopen('/dev/null', 'r');
if ($stdin === false) {
    \fwrite(\STDERR, "cannot open /dev/null for reading\n");
    exit(90);
}
$rc = (new RecordCommand($stdin))->run(
    ['--force', '--output', $cassette, '--', \PHP_BINARY, '-r', 'for (;;) { echo str_repeat("x", 1023), "\n"; }'],
    $sink,
    \STDERR,
);
\fwrite(\STDOUT, "rc={$rc}\n");
