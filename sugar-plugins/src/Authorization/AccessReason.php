<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Why somebody was let in or not, as a word for the operator's log.
 *
 * It is not for the chat: telling a stranger "the directory does not know you"
 * apart from "your account has no profile" says whether an account exists.
 */
enum AccessReason: string
{
    case Granted = 'granted';
    case Guest = 'guest';
    case NoEmail = 'no-email';
    case EmailDomain = 'email-domain';
    case NotInDirectory = 'not-in-directory';
    case OtherAccount = 'other-account';
    case NoProfile = 'no-profile';
    case LookupFailed = 'lookup-failed';
}
