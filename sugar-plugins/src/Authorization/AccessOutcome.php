<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** Whether a person may use the bot. Only {@see Allowed} lets anything through. */
enum AccessOutcome: string
{
    case Allowed = 'allowed';
    /** The answer is no, and asking again right away gives the same. */
    case Refused = 'refused';
    /** Nobody could say. The person is refused, but may try again. */
    case Unavailable = 'unavailable';
}
