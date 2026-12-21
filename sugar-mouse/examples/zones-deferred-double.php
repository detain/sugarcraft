<?php

declare(strict_types=1);

/**
 * Reference app-layer deferral of the double-click — the copyable escape
 * from the README "Thinking twice" trap. `MultiClickTracker` fires
 * `DoubleClickMsg` the moment the second press lands, and a third press
 * cannot take it back, so a double = word / triple = line editor must
 * not act on the double directly: it holds the word action until the
 * remaining click window closes with no third press. Below is that
 * state machine in its minimum: pending action, deadline, cancel path.
 *
 * The tracker's `?callable $now` constructor seam carries a scripted
 * clock so one run is deterministic. A real app arms its own scheduler
 * (event-loop timer, tick message) for the remaining interval instead
 * of the scripted advance here — the shape of the pending/cancel state
 * is the part to copy, not the clock.
 *
 *   php examples/zones-deferred-double.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\Msg\DoubleClickMsg;
use SugarCraft\Mouse\Zones\Msg\TripleClickMsg;
use SugarCraft\Mouse\Zones\MultiClickTracker;

$mgr = Manager::new();
echo $mgr->scan($mgr->mark('editor', 'the quick brown fox')) . "\n\n";

$intervalMs = 500; // the tracker default; apps surface it as a setting (README, Accessibility)
$t          = 0.0; // scripted clock, seconds
$tracker    = MultiClickTracker::new($mgr, $intervalMs, static function () use (&$t): float {
    return $t;
});

/** Pending deferred action: null, or ['label' => string, 'due' => float]. */
$pending = null;

$fireDue = static function () use (&$pending, &$t): void {
    if ($pending !== null && $t >= $pending['due']) {
        echo "  window closed, no third press → {$pending['label']} selected\n";
        $pending = null;
    }
};

// Each press lands 0.1 s after the previous event; a wait step advances
// the clock by its payload (seconds) and then checks deadlines.
$script = [
    ['press', 5.0],  // single click inside 'editor'
    ['press', 7.0],  // second press → DoubleClickMsg: word HELD, not fired
    ['press', 9.0],  // third press → TripleClickMsg: word REVOKED, line wins
    ['wait', 0.6],   // window long expired; nothing is pending
    ['press', 6.0],  // interval elapsed since the streak → first press of a new one
    ['press', 8.0],  // second press → DoubleClickMsg again: word HELD
    ['wait', 0.6],   // window closes with no third press → word FIRES
];

foreach ($script as [$step, $payload]) {
    if ($step === 'wait') {
        $t += $payload;
        $fireDue();
        continue;
    }
    $t += 0.1;
    [$tracker, $msg] = $tracker->update(
        new MouseMsg((int) $payload, 1, MouseButton::Left, MouseAction::Press)
    );
    if ($msg instanceof DoubleClickMsg) {
        // Do NOT select the word here — the third press may still land.
        // Hold it until the full interval has passed since this press.
        $pending = ['label' => 'word', 'due' => $t + $intervalMs / 1000];
        echo "  double landed → word selection HELD (due at t="
            . number_format($pending['due'], 1) . "s)\n";
    } elseif ($msg instanceof TripleClickMsg) {
        if ($pending !== null) {
            echo "  triple landed → pending {$pending['label']} REVOKED\n";
            $pending = null;
        }
        echo "  line selected\n";
    }
    $fireDue();
}

if ($pending !== null) {
    echo "  (script ended with a pending {$pending['label']} action)\n";
}
