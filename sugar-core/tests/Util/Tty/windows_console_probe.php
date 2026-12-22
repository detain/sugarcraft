<?php

declare(strict_types=1);

/**
 * Child-process probe for a real Windows console, driven by
 * {@see \SugarCraft\Core\Tests\Util\Tty\WindowsBackendTest}; never collected
 * by PHPUnit itself (the name does not end in `Test.php`).
 *
 * Why a child: under a CI runner none of PHPUnit's own std handles is a
 * console, so openTty() must answer null there. The parent starts this file
 * with its stdout on the console, as a program at a prompt has it, and the
 * opening, the raw mode and the size are the real ones and not the fake's.
 *
 * Usage: `php windows_console_probe.php <result-file>`; writes JSON.
 */

use SugarCraft\Core\Util\Tty;
use SugarCraft\Core\Util\Tty\Kernel32;
use SugarCraft\Core\Util\Tty\Kernel32Interface;
use SugarCraft\Core\Util\Tty\WindowsBackend;

require __DIR__ . '/../../../vendor/autoload.php';

$resultFile = $argv[1] ?? '';
if ($resultFile === '') {
    exit(64);
}

$report = [
    'stdin_is_console'  => stream_isatty(STDIN),
    'stdout_is_console' => stream_isatty(STDOUT),
];
$pair = Tty::openTty();
$report['opened'] = $pair !== null;

if ($pair !== null) {
    [$in, $out] = $pair;
    $report['keys_are_read_as_records'] = WindowsBackend::consoleInputFor($in) !== null;

    // Asked through a handle of the probe's own: what is checked is the
    // console, not what the backend believes it set.
    $kernel = Kernel32::self();
    $conin  = $kernel->createFile(
        'CONIN$',
        Kernel32Interface::GENERIC_READ | Kernel32Interface::GENERIC_WRITE,
        Kernel32Interface::FILE_SHARE_READ | Kernel32Interface::FILE_SHARE_WRITE,
    );

    $tty = new Tty($in);
    $report['mode_before'] = $kernel->getConsoleMode((int) $conin);
    $tty->enableRawMode();
    $report['mode_raw'] = $kernel->getConsoleMode((int) $conin);
    $report['size'] = $tty->size();
    $report['size_of_the_console'] = $kernel->getConsoleScreenBufferInfo($kernel->stdOut());
    $tty->restore();
    $report['mode_after'] = $kernel->getConsoleMode((int) $conin);

    // What Program does with the pair when it runs an editor.
    $editor = proc_open(
        [PHP_BINARY, '-n', '-r', 'exit(stream_isatty(STDIN) && stream_isatty(STDOUT) ? 7 : 8);'],
        [0 => $in, 1 => $out, 2 => ['file', 'NUL', 'w']],
        $pipes,
    );
    $report['editor_exit'] = is_resource($editor) ? proc_close($editor) : null;
}

file_put_contents($resultFile, json_encode($report, JSON_THROW_ON_ERROR));
