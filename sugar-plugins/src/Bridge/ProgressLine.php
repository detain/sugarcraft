<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

/**
 * Which open progress line ("working…") of a conversation a text may take
 * over. A conversation has one line at a time, and it is that of the message
 * that opened it. What answers another message is posted beside it.
 */
enum ProgressLine
{
    /** The reply of a turn, or the answer to the very message that opened the line. */
    case Any;

    /** The answer of a command, which comes without a turn. */
    case OfACommand;

    /** A refusal that comes late: the turn of what it refuses never began. */
    case WithoutATurn;
}
