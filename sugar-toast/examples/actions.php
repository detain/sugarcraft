<?php

declare(strict_types=1);

/**
 * sugar-toast — the interactive surface: progress update-in-place, action
 * buttons with their hit-test geometry, the [+N more] action fold, and a
 * custom alert type from a registry.
 *
 * These are the doors the README documents but no other demo ran: the three
 * shipped examples (basic, types, accessibility) cover positions, types,
 * symbol sets, durations/ttl and the accessibility knobs.
 *
 * Run: php examples/actions.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Core\Util\Color;
use SugarCraft\Toast\{Action, AlertTypeDefinition, AlertTypeRegistry, Position, Toast, ToastType};

// Background — simulate an app viewport
$bgLines = [];
for ($i = 0; $i < 20; $i++) {
    $bgLines[] = '  Application content line ' . ($i + 1);
}
$bg = \implode("\n", $bgLines);

/** Print the first few rows of a frame — where a top-anchored box lives. */
function topRows(string $frame, int $count): string
{
    return \implode("\n", \array_slice(\explode("\n", $frame), 0, $count)) . "\n";
}

/** Print the last few rows of a frame — where an over-tall box's fold is. */
function tailRows(string $frame, int $count): string
{
    return \implode("\n", \array_slice(\explode("\n", $frame), -$count)) . "\n";
}

echo "=== Progress update-in-place (same id, same box) ===\n\n";

$progress = Toast::new(50)->withPosition(Position::TopLeft);
foreach ([0.15, 0.65, 1.0] as $value) {
    // Re-queuing under a stable id replaces the live box at its slot — it is
    // an update, not an append, so it consumes no extra maxConcurrent slot.
    $progress = $progress->progressToast(ToastType::Info, 'Downloading…', $value, id: 'download');
    echo \sprintf('  %.0f%%', $value * 100) . "\n";
    echo topRows($progress->view($bg, 80, 20), 5) . "\n";
}
// Finished — retire it without filing a dismissal into history.
$progress = $progress->removeAlert('download');
echo '  queue after removeAlert(): ' . \count($progress->activeAlerts()) . " box(es)\n\n";

echo "=== Action buttons and their hit-test rects ===\n\n";

$fired = null;
$toast = Toast::new(50)
    ->withPosition(Position::TopLeft)
    ->alert(ToastType::Error, 'Connection lost', actions: [
        Action::new('Retry', static function () use (&$fired): void {
            $fired = 'Retry';
        }),
        Action::new('Cancel', static function () use (&$fired): void {
            $fired = 'Cancel';
        }),
    ]);

$frame = $toast->view($bg, 80, 20);
echo topRows($frame, 6) . "\n";

// The rects are in the same absolute frame coordinates view() composited in,
// so a host maps a terminal click straight onto them.
$rects = $toast->actionRects($bg, 80, 20);
foreach ($rects as $rect) {
    \printf(
        "  [%s] row %d col %d width %d\n",
        $rect['action']->label,
        $rect['row'],
        $rect['col'],
        $rect['width'],
    );
}

// Dispatch the button covering the first rect's own cell.
$hit = $toast->actionAt($rects[0]['col'], $rects[0]['row'], $bg, 80, 20);
if ($hit !== null) {
    ($hit->callback)();
}
echo '  actionAt() dispatched: ' . ($fired ?? '(nothing)') . "\n\n";

echo "=== The [+N more] action fold ===\n\n";

// MAX_ACTIONS_PER_ALERT is 64, so a 66-button alert ends in a fold row.
$many = [];
for ($i = 1; $i <= 66; $i++) {
    $many[] = Action::new("Opt{$i}", static function (): void {});
}
$folded = Toast::new(50)
    ->withPosition(Position::TopLeft)
    ->alert(ToastType::Warning, 'Sixty-six ways to act', actions: $many);
echo tailRows($folded->view($bg, 80, 24), 3) . "\n";

// The fold is a rect flagged by a non-zero fold count, never a button:
// actionAt() will not return it. A hotkey table enumerating rects skips it.
$fold = null;
foreach ($folded->actionRects($bg, 80, 24) as $rect) {
    if ($rect['fold'] > 0) {
        $fold = $rect;
        \printf("  fold rect: alertIndex %d hides %d buttons\n", $rect['alertIndex'], $rect['fold']);
    }
}

// The mouse door is expandAt() on the fold row's own cell; the keyboard door
// is withActionsExpanded($alertIndex). Both return a NEW Toast.
if ($fold !== null) {
    $expanded = $folded->expandAt($fold['col'], $fold['row'], $bg, 80, 24);
    if ($expanded !== null) {
        echo "  after expandAt():\n";
        echo tailRows($expanded->view($bg, 80, 24), 3) . "\n";
    }
}

echo "=== A custom alert type from a registry ===\n\n";

$registry = AlertTypeRegistry::new()->with(
    AlertTypeDefinition::new('deploy', '🚀', Color::hex('#a855f7'), base: ToastType::Success)
);
$deployed = Toast::new(50)
    ->withPosition(Position::TopLeft)
    ->withTypeRegistry($registry)
    ->alert('deploy', 'v2.4 is live');   // string type resolves registry-first
echo $deployed->view($bg, 80, 20) . "\n";
$carried = $deployed->activeAlerts()[0];
echo '  ->type is the base severity: ' . $carried->type->name . "\n";
echo '  ->definition carries the key: ' . $carried->definition?->key . "\n";
