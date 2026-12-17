<?php

declare(strict_types=1);

/**
 * Canonical modal focus-trap recipe.
 *
 * The README's "Modals and focus traps" section, made runnable: a background
 * ring of three panels, a dialog that opens over it, and the full lifecycle —
 * capture the focused id with current() and the traversable set with
 * enabledIds(), wall the background off one chained disable() at a time,
 * register() the dialog and focus() into it, then release by re-enabling the
 * background BEFORE unregistering the dialog and refocusing the saved panel.
 *
 *   php examples/modal-trap.php
 *
 * Keys: m opens the dialog, x closes it, Tab / Shift-Tab traverse (with the
 * dialog up, traversal stays inside it — the wall is the trap), q quits. With
 * no TTY the script draws one frame and exits 0, so it is safe to run
 * headless.
 *
 * sugar-focus itself carries no rendering — this example hand-rolls the ANSI
 * so the library stays dependency-free, and paints the same
 * isFocused() && isEnabled() conjunction the README tells consumers to use,
 * so a focus parked on a walled panel never lights up.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use SugarCraft\Focus\FocusRing;

$panels = ['sidebar', 'editor', 'preview'];
$ring   = FocusRing::of(...$panels);

// The ring holds every piece of state a trap needs — these two host variables
// plus the dialog id are the whole bookkeeping.
$saved      = null;  // focused id captured when the dialog opened
$background = [];    // enabled ids captured when the dialog opened
$dialog     = null;  // registered dialog id while the modal is up, else null

$esc   = "\x1b";
$reset = "{$esc}[0m";

/**
 * One frame: the background panels, the dialog when it is up, and a footer
 * announcing the focused id and the traversable set.
 */
$render = static function (FocusRing $ring, ?string $dialog, string $note = '') use ($panels, $esc, $reset): void {
    // Home the cursor and clear the screen so each redraw overwrites the last.
    $out = "{$esc}[H{$esc}[2J";
    $out .= "{$esc}[1msugar-focus — modal focus trap{$reset}\n";
    $out .= "{$esc}[90mm: open dialog   x: close dialog   Tab: next   Shift-Tab: previous   q: quit{$reset}\n\n";

    foreach ($panels as $id) {
        $enabled = $ring->isEnabled($id);
        $lit     = $enabled && $ring->isFocused($id);
        $dot     = $lit ? "{$esc}[1;96m●{$reset}" : ' ';
        $style   = $lit ? "{$esc}[1;97m" : ($enabled ? "{$esc}[37m" : "{$esc}[90m");
        $state   = $lit ? 'focus' : ($enabled ? 'idle' : ($dialog !== null ? 'walled off' : 'disabled'));
        $out .= sprintf("%s  %s%s%s  %s\n", $dot, $style, str_pad($id, 10), $reset, $state);
    }

    if ($dialog !== null) {
        $lit    = $ring->isEnabled($dialog) && $ring->isFocused($dialog);
        $dot    = $lit ? "{$esc}[1;93m●{$reset}" : ' ';
        $status = $lit ? 'focus — Tab stays inside' : 'parked';
        $out .= "\n{$dot}  {$esc}[1m[{$dialog}]{$reset}  dialog  {$status}\n";
    }

    $current = $ring->current() ?? '(none)';
    $enabled = implode(', ', $ring->enabledIds());
    $out .= "\n{$esc}[96m● focused: {$current}{$reset}  {$esc}[90m(traversable: {$enabled}){$reset}";
    if ($note !== '') {
        $out .= "  {$esc}[33m[{$note}]{$reset}";
    }
    $out .= "\n";

    fwrite(STDOUT, $out);
};

// Non-interactive fallback (piped stdin / no TTY): draw one frame and exit so
// the script never blocks on a read that can't arrive.
if (!stream_isatty(STDIN)) {
    $render($ring, $dialog);
    exit(0);
}

$sttyState = trim((string) shell_exec('stty -g 2>/dev/null'));
$restored  = false;
$restore   = static function () use ($sttyState, &$restored): void {
    // Idempotent: reached both by the explicit call at the end of the loop and
    // by the shutdown handler below. fd0 must be /dev/tty — see the long note
    // in examples/focus-ring.php, which this recipe shares a terminal with.
    if ($restored) {
        return;
    }
    $restored = true;

    $pipes = [];
    $process = proc_open(
        $sttyState !== '' ? ['stty', $sttyState] : ['stty', 'sane'],
        [['file', '/dev/tty', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
    );
    if (is_resource($process)) {
        proc_close($process);
    }
    fwrite(STDOUT, "\x1b[?25h"); // ensure the cursor is visible again
};
register_shutdown_function($restore);

// Raw-ish mode so keys land immediately. -isig matters as much as -echo: with
// signals still armed, Ctrl+C raises SIGINT and the shutdown restore races the
// kill; with -isig it arrives as an ordinary byte the loop quits on.
shell_exec('stty -echo -icanon -isig min 1 time 0 2>/dev/null');
fwrite(STDOUT, "\x1b[?25l"); // hide the cursor while animating

$render($ring, $dialog);

$buffer = '';
while (true) {
    // Read into a persistent buffer and consume whole events from it, so two
    // Tabs typed quickly (one "\t\t" read) and a shift-Tab straddling a read
    // boundary both survive — the same event framing examples/focus-ring.php
    // uses.
    $chunk = fread(STDIN, 8);
    if ($chunk === '' || $chunk === false) {
        // A blocking `min 1` read returns 0 bytes/false only on hangup; the
        // previous `continue` spun hot forever once the tty closed.
        break;
    }
    $buffer .= $chunk;

    while ($buffer !== '') {
        if ($buffer[0] === "\x1b") {
            if (strlen($buffer) === 1) {
                break; // lone ESC so far — wait for the rest of the sequence
            }
            if (str_starts_with($buffer, "\x1b[Z")) {
                $ring = $ring->previous();
                $buffer = substr($buffer, 3);
                $render($ring, $dialog);
                continue;
            }
            // Any other ESC-led byte: drop just the ESC and re-enter on the
            // remainder, so a stray ESC before 'q' cannot eat the quit.
            $buffer = substr($buffer, 1);
            continue;
        }

        $byte = $buffer[0];
        $buffer = substr($buffer, 1);
        if ($byte === 'q' || $byte === "\x03" || $byte === "\x04") {
            break 2; // 'q', Ctrl-C or Ctrl-D (all delivered as bytes — see -isig above)
        }
        if ($byte === 'm') {
            if ($dialog !== null) {
                $render($ring, $dialog, 'dialog already open — register() would no-op');
                continue;
            }

            // Open: capture, wall the background off, add the dialog, focus
            // into it. disable()/enable() take ONE id each — surplus
            // positional args are silently dropped, never an error — so the
            // wall is built one chained call at a time.
            $saved      = $ring->current();
            $background = $ring->enabledIds();
            $trap       = $ring;
            foreach ($background as $id) {
                $trap = $trap->disable($id);
            }

            // A dialog id that is already registered is background, not
            // dialog: register() is a silent no-op on a duplicate and focus()
            // then refuses it behind the wall you just built — so mint an id
            // that cannot collide with a panel.
            $dialog = $trap->has('dialog') ? 'dialog-2' : 'dialog';

            // disable() never moves focus — it is pure metadata — so between
            // the wall and the focus() below the ring is briefly parked on
            // the walled $saved. Entering the dialog lifts it out.
            $ring = $trap->register($dialog)->focus($dialog);
            $render($ring, $dialog, 'dialog open — background walled off');
            continue;
        }
        if ($byte === 'x') {
            if ($dialog === null) {
                $render($ring, $dialog, 'no dialog to close');
                continue;
            }

            // Close: background back FIRST, then the dialog goes away, then
            // focus lands on the saved panel. Order matters twice over:
            // focus() refuses a disabled region, so the saved id must be
            // re-enabled before it can accept focus; and unregister() of the
            // FOCUSED region lands on the nearest enabled survivor, so
            // bringing the background back first keeps that landing from
            // stranding focus on a neighbour when the saved panel is gone.
            foreach ($background as $id) {
                $ring = $ring->enable($id);
            }
            $ring   = $ring->unregister($dialog);
            $dialog = null;

            // current() is null on an empty ring, and focus() takes a string
            // — hand null to nothing. A dialog opened over a ring where the
            // saved id has since disappeared restores via focusFirst().
            $ring = $saved !== null && $ring->isEnabled($saved)
                ? $ring->focus($saved)
                : $ring->focusFirst();
            $render($ring, $dialog, 'dialog closed — focus restored');
            continue;
        }
        if ($byte === "\t") {
            // next() and previous() skip disabled regions and wrap, so with
            // the background walled off Tab cannot carry focus out of the
            // dialog — the trap is the disabled set, no extra machinery.
            $ring = $ring->next();
            $render($ring, $dialog);
        }
    }
}

$restore();
fwrite(STDOUT, "\n");
