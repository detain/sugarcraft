<?php

declare(strict_types=1);

/**
 * Child-process probe for RawModeTest, run by the phpunit parent inside a
 * real pty via `script -q -e -c`. The parent asserts on the JSON this
 * prints to stdout.
 *
 * Why a child: this host's /dev/pts pairing semantics (master inode vs
 * slave index) cannot be relied on to build a slave stream in-process,
 * and `script` is the house idiom (see closed_descriptor_zero_probe.php)
 * for handing a genuine terminal discipline to the code under test.
 *
 * Modes:
 *  - roundtrip: preset a non-sane state (-ixon), snapshot, enable,
 *    snapshot, disable, snapshot. The exact-restore contract lives in
 *    the byte identity of before/after plus the raw flag in mid.
 *  - hostile: PATH stripped of stty; enable() must throw, not no-op.
 *  - bsdshim: PATH fronted by a shim stty that rejects -F and rewrites
 *    the BSD -f spelling to the GNU one, with the OS-family seam
 *    claiming Darwin; the flag fallback must land raw mode on the real
 *    pty slave and restore the exact snapshot.
 */

namespace SugarCraft\Core\Tests\Util;

require __DIR__ . '/../../vendor/autoload.php';

use SugarCraft\Core\Util\RawMode;

$mode = $argv[1] ?? '';

/** @return array{0: string, 1: int} */
$capture = static function (string $args): array {
    $out = [];
    $status = -1;
    \exec('stty -F /dev/tty ' . \escapeshellarg($args) . ' 2>/dev/null', $out, $status);
    return [\trim(\implode("\n", $out)), $status];
};

if ($mode === 'roundtrip') {
    $preset = $capture('-ixon');
    $before = $capture('-g');
    $verify = $capture('-g');
    try {
        RawMode::enable(STDIN);
        $mid = $capture('-g');
        RawMode::disable(STDIN);
        $after = $capture('-g');
        echo \json_encode([
            'preset_status' => $preset[1],
            'verify' => $verify[0],
            'before' => $before[0],
            'before_status' => $before[1],
            'mid' => $mid[0],
            'mid_status' => $mid[1],
            'after' => $after[0],
            'after_status' => $after[1],
        ]), "\n";
        exit(0);
    } catch (\Throwable $t) {
        echo \json_encode(['error' => $t::class, 'message' => $t->getMessage()]), "\n";
        exit(2);
    }
}

if ($mode === 'hostile') {
    $dir = \sys_get_temp_dir() . '/raw-mode-empty-path-' . \getmypid();
    if (!\is_dir($dir)) {
        \mkdir($dir, 0700, true);
    }
    \putenv('PATH=' . $dir);
    try {
        RawMode::enable(STDIN);
        echo \json_encode(['noThrow' => true]), "\n";
        exit(3);
    } catch (\Throwable $t) {
        // Restore PATH before reporting so the shutdown backstop (if any
        // snapshot sneaked in) is not the thing under test.
        \putenv('PATH=' . \getenv('ORIG_PATH'));
        \rmdir($dir);
        echo \json_encode(['threw' => $t::class, 'message' => $t->getMessage()]), "\n";
        exit(0);
    }
}

if ($mode === 'bsdshim') {
    $realStty = \trim((string) \shell_exec('command -v stty'));
    if ($realStty === '') {
        echo \json_encode(['error' => 'no-stty']), "\n";
        exit(5);
    }
    $dir = \sys_get_temp_dir() . '/raw-mode-bsd-shim-' . \getmypid();
    if (!\is_dir($dir)) {
        \mkdir($dir, 0700, true);
    }
    $shim = $dir . '/stty';
    \file_put_contents($shim, "#!/bin/sh\n"
        . "if [ \"\$1\" = \"-F\" ]; then echo 'stty: illegal option -- F' >&2; exit 1; fi\n"
        . "if [ \"\$1\" = \"-f\" ]; then shift; set -- -F \"\$@\"; fi\n"
        . 'exec ' . \escapeshellarg($realStty) . " \"\$@\"\n");
    \chmod($shim, 0755);
    $origPath = (string) \getenv('PATH');
    \putenv('PATH=' . $dir . ':' . $origPath);
    RawMode::armOsForTesting('Darwin');
    // Readbacks travel through the shim's -f leg, so they prove the
    // settings landed on the device rather than on the rejected flag.
    $captureBsd = static function (string $args): array {
        $out = [];
        $status = -1;
        \exec('stty -f /dev/tty ' . \escapeshellarg($args) . ' 2>/dev/null', $out, $status);
        return [\trim(\implode("\n", $out)), $status];
    };
    try {
        $before = $captureBsd('-g');
        RawMode::enable(STDIN);
        $mid = $captureBsd('-g');
        RawMode::disable(STDIN);
        $after = $captureBsd('-g');
        echo \json_encode([
            'before' => $before[0],
            'before_status' => $before[1],
            'mid' => $mid[0],
            'mid_status' => $mid[1],
            'after' => $after[0],
            'after_status' => $after[1],
        ]), "\n";
        exit(0);
    } catch (\Throwable $t) {
        echo \json_encode(['threw' => $t::class, 'message' => $t->getMessage()]), "\n";
        exit(0);
    } finally {
        RawMode::armOsForTesting(null);
        \putenv('PATH=' . $origPath);
        @\unlink($shim);
        @\rmdir($dir);
    }
}

echo \json_encode(['error' => 'unknown-mode', 'message' => $mode]), "\n";
exit(4);
