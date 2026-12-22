<?php

declare(strict_types=1);

/**
 * The board of the drive-board example: a JSON list of rows in plan/board.json,
 * `[{"id": "a", "task": "…", "status": "pending"}]`, and the three commands the
 * workflow calls. Copy it to tools/board.php of your project, or put a script
 * of your own in its place that keeps the same two promises:
 *
 * - it exits non-zero when it did nothing. A command stage is judged by that
 *   alone, so a `book` that booked no row and exits 0 counts as a success;
 * - what a later stage is to read goes to stdout as JSON.
 *
 *   php tools/board.php claim   --run ID [--take N]   pending rows become running
 *   php tools/board.php book    --run ID --from FILE  rows on which work landed become done or review
 *   php tools/board.php release --run ID              the run's rows that still run become pending
 *
 * A run that failed still owns its rows, for a resume. Release them by hand when
 * nobody will resume it.
 */

/** @param array<string, mixed> $said */
$end = static function (int $exit, array $said): never {
    fwrite($exit === 0 ? STDOUT : STDERR, json_encode($said, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    exit($exit);
};

$command = $argv[1] ?? '';
$options = [];
for ($i = 2; $i < $argc; $i += 2) {
    $options[ltrim($argv[$i], '-')] = $argv[$i + 1] ?? '';
}
$run = $options['run'] ?? '';
if (!in_array($command, ['claim', 'book', 'release'], true) || $run === '') {
    $end(2, ['error' => 'usage: board.php claim|book|release --run ID [--take N] [--from FILE]']);
}

// One process at a time reads and writes the board.
$file = @fopen('plan/board.json', 'r+');
if ($file === false || !flock($file, LOCK_EX)) {
    $end(1, ['error' => 'plan/board.json cannot be opened']);
}
$rows = json_decode((string) stream_get_contents($file), true);
if (!is_array($rows)) {
    $end(1, ['error' => 'plan/board.json holds no list of rows']);
}

$steps = [];
if ($command === 'book') {
    $driven = json_decode((string) @file_get_contents($options['from'] ?? ''), true);
    foreach ($driven['items'] ?? [] as $item) {
        $steps[$item['key']] = $item['steps'] ?? [];
    }
}

$changed = [];
foreach ($rows as &$row) {
    $owned = $row['status'] === 'running' && ($row['run'] ?? '') === $run;
    if ($command === 'claim' && $row['status'] === 'pending' && count($changed) < (int) ($options['take'] ?? PHP_INT_MAX)) {
        $row = ['status' => 'running', 'run' => $run] + $row;
    } elseif ($command === 'book' && $owned && ($steps[$row['id']]['work']['data']['landed'] ?? false) === true) {
        $row['status'] = ($steps[$row['id']]['review']['data']['approve'] ?? false) === true ? 'done' : 'review';
    } elseif ($command === 'release' && $owned) {
        $row = ['status' => 'pending', 'run' => ''] + $row;
    } else {
        continue;
    }
    $changed[] = $row;
}
unset($row);

// Releasing finds nothing to do when all went well, and that is no failure.
if ($changed === [] && $command !== 'release') {
    $end(1, ['error' => $command === 'claim' ? 'no row is pending' : "nothing landed on a row of run {$run}"]);
}
rewind($file);
ftruncate($file, 0);
fwrite($file, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
fclose($file);
$end(0, ['rows' => $changed]);
