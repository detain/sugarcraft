<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

use InvalidArgumentException;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\MouseButton;

/**
 * The mouse-side counterpart to the keyboard roster.
 *
 * SGR mouse reports arrive from Core's InputReader as Msg mouse messages
 * carrying a button and an action; this class names each gesture the dashboard
 * can react to with a stable chord token, so a host can rebind mouse behavior
 * with the same grammar it uses for keys ("WheelUp:refresh"). Side buttons
 * (Backward/Forward) and the button-less variants stay untokenized on purpose:
 * they have no default meaning here, and inventing a token for a gesture the
 * model cannot route would promise a binding that never fires.
 *
 * The default map mirrors the arrow-key conventions the roster already uses:
 * the wheel scrolls the focus ring, a left click cycles it forward, a right
 * click opens the palette, and a middle click refreshes.
 *
 * The roster's 'help' verb — the one the printed '?' hint advertises — is
 * reachable from any bound gesture: InputModel::withMouseActions() accepts
 * 'help' as a routing target, so a host that wants a mouse-opened help
 * sheet binds one (MouseInputTest pins the route). No default gesture owns
 * it, because every untokenized-or-null mouse event here is release- or
 * motion-shaped: it fires after every click and would advertise a help
 * sheet that pops open on ordinary use.
 */
final class MouseChords
{
    public const MOUSE_LEFT = 'MouseLeft';
    public const MOUSE_RIGHT = 'MouseRight';
    public const MOUSE_MIDDLE = 'MouseMiddle';
    public const MOUSE_RELEASE = 'MouseRelease';
    public const WHEEL_UP = 'WheelUp';
    public const WHEEL_DOWN = 'WheelDown';
    public const MOUSE_MOTION = 'MouseMotion';

    /**
     * Every token a mouse binding may name, in display order.
     *
     * @var list<string>
     */
    private const TOKENS = [
        self::MOUSE_LEFT,
        self::MOUSE_RIGHT,
        self::MOUSE_MIDDLE,
        self::MOUSE_RELEASE,
        self::WHEEL_UP,
        self::WHEEL_DOWN,
        self::MOUSE_MOTION,
    ];

    /**
     * The gesture an incoming mouse message stands for, or null when the
     * message describes a gesture this vocabulary leaves inert.
     */
    public static function tokenFor(MouseMsg $msg): ?string
    {
        return match (true) {
            $msg instanceof MouseWheelMsg => match ($msg->button) {
                MouseButton::WheelUp => self::WHEEL_UP,
                MouseButton::WheelDown => self::WHEEL_DOWN,
                default => null,
            },
            $msg instanceof MouseClickMsg => match ($msg->button) {
                MouseButton::Left => self::MOUSE_LEFT,
                MouseButton::Middle => self::MOUSE_MIDDLE,
                MouseButton::Right => self::MOUSE_RIGHT,
                default => null,
            },
            $msg instanceof MouseReleaseMsg => self::MOUSE_RELEASE,
            $msg instanceof MouseMotionMsg => self::MOUSE_MOTION,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function allChords(): array
    {
        return self::TOKENS;
    }

    public static function isValidChord(string $token): bool
    {
        return in_array($token, self::TOKENS, true);
    }

    /**
     * Parse a "Token:action" binding string written by a host or config file.
     *
     * Fails loudly on any shape the router could not honor: an unknown token,
     * a missing separator, or an empty verb.
     *
     * @return array{0: string, 1: string}
     */
    public static function parse(string $chord): array
    {
        $seats = explode(':', $chord);

        if (count($seats) !== 2) {
            throw new InvalidArgumentException(
                "Mouse chord '{$chord}' must read exactly 'Token:action'.",
            );
        }

        [$token, $action] = [trim($seats[0]), trim($seats[1])];

        if (! self::isValidChord($token)) {
            throw new InvalidArgumentException(
                "Unknown mouse chord token '{$token}'; expected one of " . implode(', ', self::TOKENS) . '.',
            );
        }

        if ($action === '') {
            throw new InvalidArgumentException(
                "Mouse chord '{$chord}' names no action after the separator.",
            );
        }

        return [$token, $action];
    }

    /**
     * The out-of-the-box routing table: chord token => roster id, with null
     * marking the gestures that stay inert unless a host binds them.
     *
     * @return array<string, ?string>
     */
    public static function defaultActions(): array
    {
        return [
            self::MOUSE_LEFT => 'focus.next',
            self::MOUSE_RIGHT => 'palette',
            self::MOUSE_MIDDLE => 'refresh',
            self::MOUSE_RELEASE => null,
            self::WHEEL_UP => 'focus.prev',
            self::WHEEL_DOWN => 'focus.next',
            self::MOUSE_MOTION => null,
        ];
    }
}
