<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\WorktreeContents;
use SugarCraft\Code\Agents\WorktreeInspection;

/**
 * What cannot be told about a tree is said, never read as "nothing there".
 * The kinds of work themselves are covered through the manager, in
 * {@see WorktreeManagerReleaseTest}.
 */
final class WorktreeContentsTest extends TestCase
{
    public function testADirectoryGitCannotReadIsNeverEmptyOrUnused(): void
    {
        $nowhere = sys_get_temp_dir() . '/sc-no-tree-' . bin2hex(random_bytes(5));

        $contents = WorktreeContents::of($nowhere, $nowhere);
        $this->assertTrue($contents->unclear);
        $this->assertFalse($contents->isEmpty());

        $inspection = WorktreeInspection::of($nowhere, 'agent-x', '', $nowhere);
        $this->assertFalse($inspection->isUnused());
        $this->assertFalse($inspection->hasLanded());
        $this->assertFalse($inspection->branchIsSpare());
        $this->assertSame(['something that could not be checked'], $inspection->reasonsToKeep());
    }

    public function testALongListOfFilesIsCut(): void
    {
        $this->assertSame('a, b', WorktreeContents::names(['a', 'b']));
        $this->assertSame('caf?.txt', WorktreeContents::names(["caf\xe9.txt"]), 'a note is valid UTF-8 whatever a file is called');
        $this->assertSame('a, b, c, d, e, …', WorktreeContents::names(['a', 'b', 'c', 'd', 'e', 'f', 'g']));
    }
}
