<?php

declare(strict_types=1);

/**
 * SugarReadline — interactive TTY demo via sugar-input.
 *
 * Demonstrates real TTY keypress handling: arrow keys, Ctrl+chars,
 * Escape, and bracketed paste — through Readline::interactive(), which
 * flips the terminal out of canonical mode around the loop and restores it
 * on every exit path (cooked discipline would eat Enter, Backspace and
 * Ctrl+ chords; see the README's "Terminal mode" section).
 *
 * Run: php examples/interactive.php
 * (Requires a TTY — on a pipe the raw-mode step is skipped and the loop
 * exits at EOF instead of spinning.)
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;
use SugarCraft\Readline\History\InMemoryHistory;

echo "=== Interactive Readline Demo ===\n";
echo "Try: type text, arrow keys, Ctrl+A/E, Ctrl+R search, Tab, Enter to submit, Esc to abort\n";
echo "Paste: select text and paste (bracketed paste mode)\n";
echo "Type 'quit' to exit.\n\n";

// Raw-mode handling is the library's job: Readline::interactive() around
// each run flips the terminal through sugar-core's `Tty` facade — raw mode
// in-process (ICANON/ECHO/ISIG/IXON cleared), Ctrl+C and Ctrl+S must arrive
// as ordinary bytes — the README's "Terminal mode" section explains why each
// flag is load-bearing — and it restores on every exit path, shutdown backstop
// included. Passing the
// configured $readline keeps the owned STDIN pump — and its already-decoded
// trailing bytes — alive between iterations.

$history = new InMemoryHistory();

// Handler notices go through printAbove(), NOT a bare echo. The pump paints
// the prompt's frame and remembers how many rows it took; an echo from a
// handler lands below that frame, and the next repaint climbs back over the
// notice and draws the prompt on top of it — the announce flickers out
// mid-session. printAbove() writes above the frame and redraws it underneath,
// so both stay legible. The handlers run inside the object handed to
// interactive() below, so they reach it through $live rather than a stale
// clone from the fluent chain.
$live = null;

$readline = Readline::fromStdin()
    ->onKey('ctrl_c', function ($event) use (&$live) {
        // Notification only; the prompt aborts through its own binding.
        $live->printAbove('[Ctrl+C — abort]');
    })
    ->onPaste(function ($event) use (&$live) {
        $live->printAbove('[pasted: ' . strlen($event->content) . ' chars]');
    })
    ->onFocus(function ($event) use (&$live) {
        $live->printAbove('[' . ($event->gained ? 'focus gained' : 'focus lost') . ']');
    });

$live = $readline;

// Simple interactive loop. run() paints the prompt's view() as it changes;
// omitting the output argument paints STDOUT — STDOUT is spelled here only
// because the configured pump rides the third positional parameter.
$prompt = TextPrompt::new('> ')->withHistory($history);

while (true) {
    $result = Readline::interactive($prompt, STDOUT, $readline);

    if ($result->aborted) {
        echo "\n[aborted — empty input]\n";
        break;
    }

    if (!$result->submitted) {
        // True EOF: the owned pump has nothing left to read.
        echo "\n[end of input]\n";
        break;
    }

    $value = $result->value;
    echo "\n[submitted: '$value']\n";

    if ($value === 'quit') {
        echo "Goodbye!\n";
        break;
    }

    $prompt = TextPrompt::new('> ')->withHistory($history);
}
