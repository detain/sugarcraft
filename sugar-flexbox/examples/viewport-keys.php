<?php

// A scrollable log driven KEYBOARD-FIRST through the COMPLETE live
// binding map — the executable half of the README Accessibility key
// table. The sugar-flexbox wrapper forwards update() verbatim to the
// canonical sugar-forms viewport, so the spellings below are exactly
// what a real key handler dispatches: Up/k, Down/j, Left/h, Right/l,
// PageUp/b, PageDown/Space/f, Ctrl+u, Ctrl+d, Home/g, End/G —
// nineteen live key bindings across the ten scroll verbs — plus both
// wheel directions. A keyboard path exists for every mouse gesture and
// the wheel answers exactly like the arrow it mirrors; an operator on a
// serial console (or a screen reader's key echo) navigates the same
// states a mouse user reaches. Mouse wheel support rides sugar-core Msg
// objects, and update() answers the next state — it mutates nothing,
// and at rest (smooth scroll off, the default) navigation arms no
// command. The same Msg objects serve a headless test: drive update()
// and check the offsets, no terminal required. The checks below THROW
// rather than assert(): the snippet suite runs plain `php`, where
// zend.assertions may compile assert() away.

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Flexbox\Viewport;

// 60 rows of 40 cells into a 22x6 box: 54 rows of vertical travel
// (60 - height) and 18 cells of horizontal travel (40 - width), so
// every verb — the horizontal pair included — has room to move.
$log = implode("\n", array_map(
    static fn (int $n): string => sprintf('log line %02d', $n) . str_repeat('.', 29),
    range(1, 60),
));

$top = Viewport::fromContent($log, 22, 6);

/** Dispatch one Msg, insist navigation arms no command at rest. */
$drive = static function (Viewport $vp, Msg $msg, string $label): Viewport {
    [$next, $cmd] = $vp->update($msg);
    if ($cmd !== null) {
        throw new RuntimeException("{$label}: at rest, navigation must arm no command");
    }

    return $next;
};

/** Compare the reached offsets; print the row; throw on drift. */
$check = static function (string $label, Viewport $got, int $y, int $x): void {
    if ($got->yOffset() !== $y || $got->xOffset() !== $x) {
        throw new RuntimeException(sprintf(
            '%s: expected y=%d x=%d, got y=%d x=%d',
            $label,
            $y,
            $x,
            $got->yOffset(),
            $got->xOffset(),
        ));
    }
    printf("%-10s -> y=%2d x=%2d\n", $label, $got->yOffset(), $got->xOffset());
};

echo "initial frame (y=0 x=0):\n", $top->view(), "\n\n";

// Seed states the table reads: one page down, one step right, at bottom.
$paged   = $drive($top, new KeyMsg(KeyType::PageDown), 'seed PageDown');
$righted = $drive($top, new KeyMsg(KeyType::Right), 'seed Right');
$bottom  = $drive($top, new KeyMsg(KeyType::End), 'seed End');

echo "complete live binding map (key -> resulting offsets):\n";
$cases = [
    // [label, start, msg, expected yOffset, expected xOffset]
    ['Down',     $top,     new KeyMsg(KeyType::Down),                    1,  0],
    ['j',        $top,     new KeyMsg(KeyType::Char, 'j'),               1,  0],
    ['Up',       $paged,   new KeyMsg(KeyType::Up),                      5,  0],
    ['k',        $paged,   new KeyMsg(KeyType::Char, 'k'),               5,  0],
    ['Right',    $top,     new KeyMsg(KeyType::Right),                   0,  6],
    ['l',        $top,     new KeyMsg(KeyType::Char, 'l'),               0,  6],
    ['Left',     $righted, new KeyMsg(KeyType::Left),                    0,  0],
    ['h',        $righted, new KeyMsg(KeyType::Char, 'h'),               0,  0],
    ['PageUp',   $paged,   new KeyMsg(KeyType::PageUp),                  0,  0],
    ['b',        $paged,   new KeyMsg(KeyType::Char, 'b'),               0,  0],
    ['PageDown', $top,     new KeyMsg(KeyType::PageDown),                6,  0],
    ['Space',    $top,     new KeyMsg(KeyType::Space),                   6,  0],
    ['f',        $top,     new KeyMsg(KeyType::Char, 'f'),               6,  0],
    ['Ctrl+u',   $paged,   new KeyMsg(KeyType::Char, 'u', ctrl: true),   3,  0],
    ['Ctrl+d',   $top,     new KeyMsg(KeyType::Char, 'd', ctrl: true),   3,  0],
    ['Home',     $bottom,  new KeyMsg(KeyType::Home),                    0,  0],
    ['g',        $bottom,  new KeyMsg(KeyType::Char, 'g'),               0,  0],
    ['End',      $top,     new KeyMsg(KeyType::End),                     54, 0],
    ['G',        $top,     new KeyMsg(KeyType::Char, 'G'),               54, 0],
];
foreach ($cases as [$label, $start, $msg, $y, $x]) {
    $check($label, $drive($start, $msg, $label), $y, $x);
}

// Mouse parity: one wheel notch down moves exactly the configured
// delta (3 lines by default) — both input paths address the same
// offsets, and every move has an Undo: scroll back with the opposite
// wheel notch or the opposite arrow key.
$wheeled = $drive($top, new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press), 'wheel down');
echo "\n";
$check('wheel dn', $wheeled, 3, 0);
$check('wheel up', $drive($wheeled, new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press), 'wheel up'), 0, 0);

echo "\nbottom frame (End, y=54):\n", $bottom->view(), "\n";
