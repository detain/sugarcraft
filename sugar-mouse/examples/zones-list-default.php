<?php

declare(strict_types=1);

/**
 * Clickable list with focus-on-click, the frame-loop prune, and the
 * mode-teardown pairing. Mirrors bubblezone's `list-default` example.
 * Each row is its own zone; a synthetic mouse event is dispatched
 * against the manager, and `anyInBounds()` returns the matched zone.
 * The model uses that to refocus the cursor.
 *
 * Act two is the part the upstream example cannot show: `scan()` MERGES
 * into the registry, so a zone whose row scrolled out of the frame
 * stays clickable as a ghost hit target until the app prunes it. The
 * frame loop here runs `idsAbsentFromFrame()` + `clear()` after the
 * re-scan, and the same click that fired the ghost resolves to a miss
 * one frame later.
 *
 * The whole run is wrapped in the mode-lifecycle pairing from README's
 * "Mouse-tracking modes": the enable bytes go out up front and the
 * off-bytes sibling (`clickTrackingAnsi(false)`) rides a `finally`, so
 * the disable happens on every exit path — including an uncaught throw.
 *
 * The third act drives the same cursor with keyboard messages only: the
 * row the click reached is also reachable with Down/Enter, because a
 * zone-driven action without a no-pointer route is a dead end for
 * keyboard users (README's Accessibility section — focus policy lives
 * app-side; this lib ships the hit-testing).
 *
 *   php examples/zones-list-default.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Manager;

$items = [
    'Strawberry',
    'Sour Cherry',
    'Lemon Lollipop',
    'Bubblegum',
    'Mint Toffee',
];

$mgr = Manager::new();

// Mode lifecycle (README "Mouse-tracking modes"): whoever writes the
// enable bytes owns the disable on every exit path. This script IS the
// frame runner, so the pairing is enable before the try, off-bytes in
// the finally. A throw between the two still emits `?1006l ?1000l`.
fwrite(STDOUT, $mgr->clickTrackingAnsi(true));

try {
    // --- act one: frame 1, five rows, a click focuses one of them. ---
    // Each item is wrapped in its own zone id so a click can be routed to
    // the right row without computing y-coords by hand.
    $rendered = [];
    $cursor = 1; // currently highlighted row, 0-based.
    foreach ($items as $i => $label) {
        $marker = $i === $cursor ? '>' : ' ';
        $rendered[] = $mgr->mark("item:{$i}", "{$marker} {$label}");
    }
    echo $mgr->scan(implode("\n", $rendered)) . "\n";

    // Pretend a mouse click landed on row index 3 (col 1, row 4 — 1-based).
    $click = new MouseMsg(1, 4, MouseButton::Left, MouseAction::Press);
    $hit   = $mgr->anyInBounds($click);

    if ($hit !== null) {
        $idx = (int) substr($hit->id, 5);
        echo "\n  click hit zone: {$hit->id}  (focus → {$items[$idx]})\n";
        $cursor = $idx;
    } else {
        echo "\n  click missed every row\n";
    }

    // --- act two: the list scrolls. Row 0 falls off the top and an
    // unmarked header takes its place; only rows 1-4 are re-marked. ---
    $frame2 = ['Fruit menu:'];
    $seen   = [];
    foreach ([1, 2, 3, 4] as $i) {
        $marker = $i === $cursor ? '>' : ' ';
        $frame2[] = $mgr->mark("item:{$i}", "{$marker} {$items[$i]}");
        // ids as registered on this manager — full spellings, prefix included.
        $seen[] = "item:{$i}";
    }
    echo "\n" . $mgr->scan(implode("\n", $frame2)) . "\n";

    // Click where the scrolled-off row used to be. Row 1 is no zone in
    // this frame, yet the merged registry still resolves the cell — this
    // is the invisible hit target README's merge warning is about.
    $ghostClick = new MouseMsg(1, 1, MouseButton::Left, MouseAction::Press);
    $ghost = $mgr->anyInBounds($ghostClick);
    echo "\n  before prune: click on row 1 hits " . ($ghost?->id ?? 'miss')
        . "  (its row left the frame)\n";

    // The prune seam: every registered id absent from this frame,
    // dropped. Opt-in by design — scan() never forgets on its own.
    foreach ($mgr->idsAbsentFromFrame($seen) as $stale) {
        $mgr->clear($stale);
    }
    $ghost = $mgr->anyInBounds($ghostClick);
    echo '  after prune:  click on row 1 hits ' . ($ghost?->id ?? 'miss') . "\n";

    // --- act three: keyboard twin: move the same cursor with arrow keys + Enter. ---
    // No manager, no zone lookup — focus walks the list by index, and the
    // zones re-mark so the NEXT render shows the new highlight. A real app
    // runs this in its update() on KeyMsg; here it is scripted.
    $cursor = 0;
    $script = [
        new KeyMsg(KeyType::Down, rune: ''),
        new KeyMsg(KeyType::Down, rune: ''),   //  -> row 2 ("Lemon Lollipop")
        new KeyMsg(KeyType::Enter, rune: ''),  // fires the focused row
    ];
    foreach ($script as $msg) {
        if ($msg->type === KeyType::Down) {
            $cursor = min($cursor + 1, count($items) - 1);
        } elseif ($msg->type === KeyType::Enter) {
            echo "  keyboard focus lands on: {$items[$cursor]} (row {$cursor})\n";
        }
    }
} finally {
    // The off-bytes sibling of the enable above — the LIFO disable pair
    // `?1006l ?1000l`. It runs on return AND on an uncaught throw, which
    // is the crash-safe half of the lifecycle rule.
    fwrite(STDOUT, $mgr->clickTrackingAnsi(false));
}
