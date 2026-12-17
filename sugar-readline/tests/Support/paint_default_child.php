<?php

declare(strict_types=1);

/**
 * Child-process fixture for ReadlinePaintDefaultTest: drives two
 * successive run() calls over a piped stdin with the output argument
 * OMITTED (mode 'omitted') or EXPLICIT NULL (mode 'null'), so the parent
 * can tell paint-by-default from headless driving by the bytes the child
 * writes. The exit-7 idle sleeper mirrors ReadlinePumpReuseTest: a loop
 * left waiting on an empty-but-open pump fails fast and visibly.
 *
 * Modes 'interactive-omitted' / 'interactive-null' (sugar-readline-002)
 * pin the same polarity through the canonical Readline::interactive()
 * entry: one call, output OMITTED or EXPLICIT NULL, over the owned stdin
 * pump — the raw-mode flip is a stream_isatty-guarded no-op on a pipe.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

$mode = $argv[1] ?? 'omitted';

if ($mode === 'interactive-omitted' || $mode === 'interactive-null') {
    $result = $mode === 'interactive-null'
        ? Readline::interactive(TextPrompt::new('a: '), null)
        : Readline::interactive(TextPrompt::new('a: '));
    echo 'DONE|' . $result->value . "\n";
    exit(0);
}

$readline = new Readline(new StreamInputDriver(STDIN), static function (): never {
    echo "SPUN\n";
    exit(7);
});

$first  = $mode === 'null'
    ? $readline->run(TextPrompt::new('a: '), null)
    : $readline->run(TextPrompt::new('a: '));
$second = $mode === 'null'
    ? $readline->run(TextPrompt::new('b: '), null)
    : $readline->run(TextPrompt::new('b: '));

echo 'DONE|' . $first->value . '|' . $second->value . "\n";
