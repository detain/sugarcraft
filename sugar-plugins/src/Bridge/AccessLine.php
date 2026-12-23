<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

/** What a bot with access control on tells the chat, beside what it always tells. */
enum AccessLine: string
{
    /** A command the sender's policy does not list; `name` says which. */
    case Command = 'command';

    /** The sender lost their access between writing and the moment their message was to be used. */
    case Ended = 'ended';

    /** The running turn was stopped, because somebody's access changed. */
    case Stopped = 'stopped';
}
