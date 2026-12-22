<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\GitHead;

final class GitHeadTest extends TestCase
{
    use RemovesTempDirHoldingLockSidecarsTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/candy-githead-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.git/refs/heads/ai', 0o700, true);
    }

    protected function tearDown(): void
    {
        self::removeTempTree($this->root);
    }

    public function testABranchIsReadFromItsRefFileThenFromPackedRefs(): void
    {
        file_put_contents($this->root . '/.git/HEAD', "ref: refs/heads/ai/x\n");
        self::assertNull(GitHead::of($this->root), 'an unborn branch has no commit');

        file_put_contents($this->root . '/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n"
            . str_repeat('1', 40) . " refs/heads/ai/xy\n" . str_repeat('2', 40) . " refs/heads/ai/x\n^" . str_repeat('3', 40) . "\n");
        self::assertSame(str_repeat('2', 40), GitHead::of($this->root));

        file_put_contents($this->root . '/.git/refs/heads/ai/x', str_repeat('4', 40) . "\n");
        self::assertSame(str_repeat('4', 40), GitHead::of($this->root), 'the loose file is the newer one');
    }

    public function testADetachedHeadIsTheCommitItselfAndAnythingElseIsNone(): void
    {
        file_put_contents($this->root . '/.git/HEAD', str_repeat('a', 40) . "\n");
        self::assertSame(str_repeat('a', 40), GitHead::of($this->root));

        file_put_contents($this->root . '/secret', str_repeat('b', 40));
        foreach (["ref: refs/../../secret\n", "ref: /etc/passwd\n", 'abc', ''] as $head) {
            file_put_contents($this->root . '/.git/HEAD', $head);
            self::assertNull(GitHead::of($this->root), $head);
        }
        self::assertNull(GitHead::of($this->root . '/.git'), 'not a checkout');
    }

    public function testALinkedWorktreeReadsItsOwnHeadAndTheSharedBranches(): void
    {
        $linked = $this->root . '/linked';
        $gitDir = $this->root . '/.git/worktrees/linked';
        mkdir($linked);
        mkdir($gitDir, 0o700, true);
        file_put_contents($this->root . '/.git/HEAD', str_repeat('a', 40));
        file_put_contents($this->root . '/.git/refs/heads/ai/x', str_repeat('c', 40));
        file_put_contents($gitDir . '/HEAD', "ref: refs/heads/ai/x\n");
        file_put_contents($gitDir . '/gitdir', $linked . "/.git\n");
        file_put_contents($linked . '/.git', "gitdir: {$gitDir}\n");

        self::assertSame(str_repeat('c', 40), GitHead::of($linked));
    }
}
