<?php

declare(strict_types=1);

namespace App;

use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * Demo Model — a counter you can drive with ↑ / ↓ and quit with `q`,
 * `Esc`, or Ctrl+C (all three are pinned in the matrix — the frame's
 * hint line names the three exit mechanisms, not the matching rule:
 * lowercase `q` under any modifier except ctrl, Esc under any
 * modifier, and Ctrl+C — the rune-exact gap is the teaching surface
 * the `shouldQuit()` comment and CounterTest spell out).
 *
 * Picked deliberately as the "hello, world" of TUI development: small
 * enough to read in one screen, but exercises every piece of the
 * runtime: Model immutability, Msg dispatch, Cmd::quit() shutdown,
 * keyboard handling, and sugar-style / SugarCraft\Style styling in view().
 *
 * The Model is immutable — `update()` returns a *new* Counter
 * rather than mutating $n. This is the Elm-style Model–Update–View
 * architecture SugarCraft is built on: state lives in value objects,
 * transitions are pure functions, side effects (timers, HTTP, file
 * I/O) get scheduled as Cmds.
 *
 * Not every Msg is a key: the harness also dispatches `WindowSizeMsg`
 * (at startup and on every resize) and `ExceptionMsg` (the async
 * failure channel — anything scheduled via `Cmd::promise()` reports
 * through it, `WorkerCmd`-backed promises included).
 * The demo ignores both — honestly, since it renders one fixed box and
 * arms no promises — but a real app capturing layout or surfacing
 * errors handles them BEFORE the key filter; see the arms sketched in
 * `update()` and the README's "Beyond keys" note.
 *
 * To extend:
 *   1. Add a field to the constructor (e.g. `int $step = 1`).
 *   2. Add a Msg handler in update() that returns a new Model with
 *      the field updated. (Key events only? Define your own Msg
 *      class and route it — the contract accepts any Msg.)
 *   3. Reflect the new state in view().
 *   4. Extend the quit/key matrix in tests/CounterTest.php to match —
 *      the pinned matrix is this template's test reference.
 */
final class Counter implements Model
{
    /** One shared immutable frame decoration — built on first render, never per frame. */
    private static ?Style $frameStyle = null;

    public function __construct(public readonly int $n = 0) {}

    /** Mirrors charmbracelet/bubbletea-app-template/Model.init — a null return just means "no startup Cmd". */
    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        // Beyond keys — sketch the two non-key arms a real app usually
        // needs, BEFORE the key filter:
        // if ($msg instanceof \SugarCraft\Core\Msg\WindowSizeMsg) {
        //     return [new self($this->n), null]; // or store $msg->cols/$msg->rows for layout
        // }
        // if ($msg instanceof \SugarCraft\Core\Msg\ExceptionMsg) {
        //     // Cmd::promise() failures land HERE and nowhere else — a real
        //     // app logs or renders the error instead of swallowing it.
        // }
        if ($msg instanceof KeyMsg === false) {
            // The demo has no layout to recompute and no promises to fail on,
            // so every non-key Msg is genuinely a no-op — see the class
            // docblock before copying this arm into an app that grows either.
            return [$this, null];
        }
        // Mirrors charmbracelet/bubbletea-app-template/Program.update
        // quit with q (any modifier except ctrl), Esc, or ctrl+c
        if ($this->shouldQuit($msg)) {
            return [$this, Cmd::quit()];
        }
        return [match ($msg->type) {
            KeyType::Up   => new self($this->n + 1),
            KeyType::Down => new self($this->n - 1),
            default       => $this,
        }, null];
    }

    // Returns a plain string here; the Model contract also allows a
    // \SugarCraft\Core\View for per-frame extras (cursor, window
    // title, colors — alt-screen itself is ProgramOptions):
    // return new \SugarCraft\Core\View($frame, windowTitle: 'count ' . $this->n);
    //
    // Trust boundary: Program writes the frame to the terminal
    // UNMEDIATED, so anything interpolated here must be trusted. Text
    // from files, the network, or user input goes through a sugar-core
    // sanitizer first — use SugarCraft\Core\Util\Sanitize, then the
    // policy the destination calls for: Sanitize::untrusted() strips
    // terminal-control payload but deliberately preserves the
    // private-use arena U+E000-U+F8FF (legitimate image-overlay
    // markers and Nerd Font glyphs live there);
    // Sanitize::untrustedForDisplay() adds CR-to-LF conversion and
    // invisible-format marking, the multi-line-panes policy;
    // Sanitize::untrustedForMarkedFrames() additionally sweeps the
    // sugar-mouse zone sentinels U+E000/U+E001 — the sweep a frame
    // carrying View image-layer / ImageOverlay::marker() / Panes
    // markers needs, because forged zone markers ride exactly those
    // two bytes. Raw SGR and OSC-8 payload is an injection surface
    // under any of the three, not payload. This note is the detail;
    // the README's "Trust boundary" keeps the short form, and the
    // fleet-wide law is hubbed in docs/TRUST-BOUNDARY.md.
    // Mirrors charmbracelet/bubbletea-app-template/Model.view — the
    // current frame, rendered as a plain string here.
    // The frame's strings go through Lang::t() — one key pair
    // (frame.count / frame.hint) in lang/<code>.php, English being the
    // fallback. Copy that shape for your own UI text: add keys to lang/en.php,
    // mirror them in every other locale file (the LocaleParityTest guard
    // fails on drift), and call T::setLocale(T::detect()) at boot, as
    // bin/start does.
    public function view(): string
    {
        $body = Lang::t('frame.count', ['n' => $this->n]) . "\n" . Lang::t('frame.hint');

        return self::frameStyle()->render($body);
    }

    /**
     * The frame decoration is built ONCE and reused (CALIBER
     * [gotcha:candy-starter-style-rebuild]): Style is an immutable value
     * object, so constructing it per frame only manufactures throwaways
     * at render rate. A memoized static style is the pattern for any
     * constant decoration; per-frame content styling rides inline
     * sugar-style instead.
     */
    private static function frameStyle(): Style
    {
        return self::$frameStyle ??= Style::new()
            ->border(Border::rounded())
            ->padding(1, 2);
    }

    /**
     * No charmbracelet/bubbletea-app-template counterpart: the live-source
     * seam is SugarCraft-specific — see the README's "Getting Msgs in".
     */
    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * Quit matrix: plain `q` under any modifier EXCEPT ctrl, Esc under any
     * modifier, or ctrl+c. Every design point here is WHY, and every one is
     * pinned cell-by-cell in CounterTest's quit matrix:
     * - the q-arm tests the rune EXACTLY against 'q' and demands
     *   `ctrl === false`, so alt+q/shift+q still quit while ctrl+q (which
     *   the decoder surfaces escaped as Char 'q' with ctrl: true) never
     *   does — the modifier-exact gap on q is deliberate teaching surface;
     * - the Escape arm ignores modifiers entirely (ctrl+Esc quits);
     * - both rune arms pin KeyType::Char, so a decoder that populates runes
     *   on named keys cannot fire them off-type (Ctrl+C as Enter+'c' is a
     *   no-op, not a quit).
     */
    private function shouldQuit(KeyMsg $msg): bool
    {
        if ($msg->type === KeyType::Char && $msg->rune === 'q' && $msg->ctrl === false) {
            return true;
        }
        if ($msg->type === KeyType::Escape) {
            return true;
        }
        if ($msg->type === KeyType::Char && $msg->ctrl && $msg->rune === 'c') {
            return true;
        }
        return false;
    }
}
