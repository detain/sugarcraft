<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Host;

/**
 * Whether the sender of a chat message may answer approvals.
 *
 * A channel plugin knows who sent a message, and the host knows what the message would run. The
 * plugin passes this along with each {@see HostServices::sendTurn()} and
 * {@see HostServices::execCommand()}, and the host decides with it: a typed command that would
 * need an approval runs when its sender could have given that approval.
 */
enum ApprovalRight: string
{
    /** The sender may not answer approvals. Also the word for a sender nobody can name. */
    case None = 'none';

    /** No approver is named, so anyone the channel serves may answer once. */
    case Open = 'open';

    /** The sender is on the approver list. */
    case Named = 'named';

    /**
     * The right of a prompt several people wrote: the lowest of theirs, so nobody's words borrow
     * the right of the person they were merged with. No author at all is {@see None}.
     */
    public static function lowest(self ...$rights): self
    {
        foreach ([self::None, self::Open, self::Named] as $right) {
            if (\in_array($right, $rights, true)) {
                return $right;
            }
        }

        return self::None;
    }
}
