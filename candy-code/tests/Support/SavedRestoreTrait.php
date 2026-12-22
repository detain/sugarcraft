<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/** A restore the way `/rewind --files` runs one: the files as they are now are saved first. */
trait SavedRestoreTrait
{
    /**
     * @param array<string, mixed> $workspace
     * @return array{status: string, written: int, deleted: int, reason: string}
     */
    private static function restore(WorkspaceCheckpointer $checkpointer, array $workspace): array
    {
        return $checkpointer->restore($workspace, $checkpointer->capture('saved-first', 0, $workspace));
    }
}
