<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

/**
 * Why a {@see DirectoryBrowser} would not resolve a path: {@see $reason} is
 * one of the REASON_* kinds, the message a sentence for a person.
 */
final class DirectoryBrowserException extends \RuntimeException
{
    public const REASON_NOT_FOUND = 'dir_not_found';

    public const REASON_NOT_DIRECTORY = 'not_a_directory';

    public const REASON_OUTSIDE_ROOT = 'outside_browse_root';

    /** Its disk or network share did not answer in time; it may be there all the same. */
    public const REASON_SLOW = 'dir_slow';

    /** Too many directories are being looked at to look at this one as well ({@see DirectorySlots}). */
    public const REASON_BUSY = 'dirs_busy';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
