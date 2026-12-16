<?php

declare(strict_types=1);

namespace SugarCraft\Top\Overlay;

use SugarCraft\Core\Msg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Top\Collect\ProcessControl;
use SugarCraft\Top\Lang;
use SugarCraft\Top\Msg\OpenOverlayMsg;
use SugarCraft\Top\View\Ink;

/**
 * Factories for btop's menus (src/btop_menu.cpp `menuFunc`) and the Cmds
 * that carry out their side effects — the one place a key, a panel or a
 * menu entry asks for a menu, so later phases swap an implementation here
 * without touching the callers.
 *
 * The main menu's Options entry and the App's `o` / `F2` keys open the
 * options menu through {@see options()}.
 */
final class Menus
{
    private function __construct()
    {
    }

    public static function main(): Overlay
    {
        return MainMenu::new();
    }

    public static function help(): Overlay
    {
        return HelpMenu::new();
    }

    /**
     * btop's options menu ({@see OptionsMenu}): every option by tab, edited
     * in place and written through {@see OverlayResult::$set}.
     */
    public static function options(): Overlay
    {
        return OptionsMenu::new();
    }

    /**
     * btop's `warning`-style box (the options menu's msgBox shape) for a
     * config problem btop itself only logs: a config.conf that could not be
     * written mid-session, or a value a `ctrl+r` reload rejected.
     *
     * STEP-19 law record (candy-top-019): this is the only Width::wrap seat
     * reachable from the App update arms, and every caller is a one-shot
     * config-warning event — the write-refusal arm, its WindowSizeMsg
     * surfacing (finding 139's queue, cleared before the box opens), and
     * the reload refusal in reloaded() — never a per-frame path. A future
     * caller wrapping at paint cadence would break the law this box
     * exists under.
     */
    public static function warning(string $reason): Overlay
    {
        // Finding 136: the old 74-cell cut lopped the tail of the reason —
        // exactly where the config-write diagnostic names its cause
        // (`...: Permission denied`, `...: No space left on device`). Wrap
        // to box width instead; the msgBox grows one line per wrapped row.
        // mb_strlen (code points) keeps the width rule simple: a reason
        // past 68 code points gets the full 78-wide box, 74 usable cells.
        $lines = \explode("\n", Width::wrap($reason, 74));

        return MsgBox::ok(
            min(78, mb_strlen($reason) + 10),
            Lang::t('overlay.title.warning'),
            static fn (Ink $ink): array => $lines,
        );
    }

    /**
     * The honest OS-boundary notice {@see \SugarCraft\Top\Collect\Platform::isSupported()}
     * arms the app with on an untested host (Darwin, OpenBSD, NT): btop has
     * native macOS collectors since 1.1.0 and OpenBSD since 1.3.0, while
     * candy-top routes every non-Linux/non-FreeBSD OS onto the Linux /proc
     * collectors, which read nothing there. Saying so beats lying in 100 %
     * `n/a`. Always-shown like the size notice: it is the app's truth until
     * dismissed.
     */
    public static function unsupported(string $os): Overlay
    {
        return MsgBox::ok(
            60,
            Lang::t('overlay.title.warning'),
            static fn (Ink $ink): array => [
                MenuDraw::cut(Lang::t('app.unsupported.os', ['os' => $os]), 54),
                MenuDraw::cut(Lang::t('app.unsupported.degrade'), 54),
                MenuDraw::cut(Lang::t('app.unsupported.tested'), 54),
            ],
            alwaysShown: true,
        );
    }

    /**
     * Finding 145: candy-top's process controls (kill, signal, renice) are
     * actuators on the OS, and under euid 0 they reach every PID on the
     * machine — btop ships the same blunt warning for the same reason.
     * Same always-shown Ok box as the OS notice; it is advisory, not a
     * lockout (root is a legitimate way to run a monitor).
     */
    public static function rootAdvisory(): Overlay
    {
        return MsgBox::ok(
            60,
            Lang::t('overlay.title.warning'),
            static fn (Ink $ink): array => [
                MenuDraw::cut(Lang::t('app.root.running'), 54),
                MenuDraw::cut(Lang::t('app.root.scope'), 54),
                MenuDraw::cut(Lang::t('app.root.hedge'), 54),
            ],
            alwaysShown: true,
        );
    }

    /**
     * btop Menu::sizeError: a 45-wide `error` box — "Terminal size too
     * small to display menu or box!". Shown when a box toggle (or a
     * shown_boxes write) would not fit, and in place of any menu the
     * terminal is too small for.
     */
    public static function sizeError(): Overlay
    {
        return MsgBox::ok(
            45,
            Lang::t('overlay.title.error'),
            static fn (Ink $ink): array => [
                MenuDraw::BOLD . $ink->gradient('used', 100) . Lang::t('overlay.size.error') . $ink->fg('main_fg') . MenuDraw::UNBOLD,
                Lang::t('overlay.size.line1'),
                Lang::t('overlay.size.line2'),
            ],
            true,
        );
    }

    /**
     * btop Menu::signalSend (`t` = SIGTERM, `k` = SIGKILL): a 50-wide
     * Yes/No box titled with the signal's name; Yes sends it.
     */
    public static function signalSend(ProcessControl $control, int $pid, string $name, int $signal): Overlay
    {
        $sigName = Signals::name($signal);
        $title = $signal > 1 && $signal <= 32 && $signal !== 17 && $sigName !== null ? $sigName : Lang::t('overlay.title.signal');
        $name = MenuDraw::cut(MenuDraw::clean($name), 16);

        return MsgBox::confirm(
            50,
            $title,
            static fn (Ink $ink): array => [
                MenuDraw::BOLD . $ink->fg('main_fg') . Lang::t('overlay.signal.send') . MenuDraw::UNBOLD . $ink->fg('hi_fg') . $signal
                    . ($sigName !== null ? $ink->fg('main_fg') . ' (' . $sigName . ')' : ''),
                MenuDraw::BOLD . $ink->fg('main_fg') . Lang::t('overlay.signal.to_pid') . MenuDraw::UNBOLD . $ink->fg('hi_fg') . $pid
                    . $ink->fg('main_fg') . ' (' . $name . ')' . MenuDraw::RESET,
            ],
            self::sendSignal($control, $pid, $signal),
        );
    }

    /**
     * btop Menu::signalReturn: the 50-wide `error` box for a failed
     * kill() — EINVAL, EPERM, ESRCH or "Unknown error! (errno: n)".
     */
    public static function signalReturn(int $errno): Overlay
    {
        $text = match ($errno) {
            Signals::EINVAL => Lang::t('overlay.signal.einval'),
            Signals::EPERM => Lang::t('overlay.signal.eperm'),
            Signals::ESRCH => Lang::t('overlay.signal.esrch'),
            default => Lang::t('overlay.signal.unknown', ['errno' => $errno]),
        };

        return MsgBox::ok(
            50,
            Lang::t('overlay.title.error'),
            static fn (Ink $ink): array => [
                MenuDraw::BOLD . $ink->gradient('used', 100) . Lang::t('overlay.signal.failure') . $ink->fg('main_fg') . MenuDraw::UNBOLD,
                $text . MenuDraw::RESET,
            ],
        );
    }

    /**
     * The Cmd that sends `$signal` to `$pid` (btop `kill()` inside
     * signalChoose / signalSend): null on success, else an
     * {@see OpenOverlayMsg} with the failure box. A pid below 1 never
     * reaches kill() — btop reports it as ESRCH.
     */
    public static function sendSignal(ProcessControl $control, int $pid, int $signal): \Closure
    {
        return static function () use ($control, $pid, $signal): ?Msg {
            $errno = $pid < 1 ? Signals::ESRCH : $control->signal($pid, $signal);

            return $errno === 0 ? null : new OpenOverlayMsg(self::signalReturn($errno));
        };
    }

    /** The Cmd that renices `$pid` (btop Proc::set_priority); a failure opens the failure box. */
    public static function renice(ProcessControl $control, int $pid, int $nice): \Closure
    {
        return static function () use ($control, $pid, $nice): ?Msg {
            $errno = $control->renice($pid, $nice);

            return $errno === 0 ? null : new OpenOverlayMsg(self::signalReturn($errno));
        };
    }
}
