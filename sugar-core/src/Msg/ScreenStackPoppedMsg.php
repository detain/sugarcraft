<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\Msg;

/**
 * Carried from {@see \SugarCraft\Core\Cmd\PopScreenCmd} back into the
 * Program's dispatch loop. A pop carries no payload: the stack owner (a
 * {@see \SugarCraft\Core\ScreenStackCapable} root) performs the pop on
 * its own stack and records the new state there — this Msg only names
 * the event. Unlike {@see ScreenStackPushedMsg}, which hands over the
 * pushed Screen, nothing can be read off this one.
 *
 * @internal Not for construction by app models — {@see \SugarCraft\Core\Cmd\PopScreenCmd}
 *           is the only producer; the root model handles the delivered Msg.
 */
final class ScreenStackPoppedMsg implements Msg
{
}
