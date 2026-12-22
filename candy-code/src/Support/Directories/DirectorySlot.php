<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

/**
 * One child process that looks at directories, as {@see DirectorySlots} counts it.
 *
 * DELIBERATELY MUTABLE: the live record of one process.
 *
 * @internal
 */
final class DirectorySlot
{
    /** Whether it is past its time, which says that $path does not answer. */
    public bool $late = false;

    /** @var list<string> the directories it asks about after this one */
    public array $next = [];

    /**
     * @param string $path the directory it asks about now
     * @param string $client who it works for
     */
    public function __construct(public string $path, public readonly string $client)
    {
    }
}
