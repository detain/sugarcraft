<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Files\Entry;
use SugarCraft\Files\Manager;

/**
 * D27 (UPSTREAM-PLAN ruling A): `Ctrl+D` reports the cursor row's
 * recursive byte total in the status line — on demand, while the
 * listing keeps its DIR token. The walk's anti-cycle law (lstat, so
 * symlinked directories are never descended) is pinned with a fixture
 * whose link points back at an ancestor: a followed walk would hang,
 * the honest walk answers a stable sum.
 */
final class ManagerDirSizeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candyfiles-dirsize-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/sub', 0700, true);
        mkdir($this->dir . '/deep', 0700, true);
        file_put_contents($this->dir . '/sub/a.txt', 'aaa');
        file_put_contents($this->dir . '/sub/b.txt', 'bbbbb');
        file_put_contents($this->dir . '/deep/c.txt', 'ccccccc');
        file_put_contents($this->dir . '/plain.txt', 'ninechars');
        // Cyclic by design: points at the tree root's parent-of-root via
        // an absolute self-reference. lstat keeps it a link; a stat-based
        // walk would re-enter sub forever.
        @symlink($this->dir . '/sub', $this->dir . '/sub/back-to-self');
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isLink()) {
                @unlink($f->getPathname());
            } else {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
        }
        @rmdir($this->dir);
    }

    private function press(Manager $m, string $rune): Manager
    {
        [$m] = $m->update(new KeyMsg(KeyType::Char, $rune, ctrl: true));
        return $m;
    }

    /** Park the cursor on the named row, wherever the sort lands it. */
    private function gotoRow(Manager $m, string $name): Manager
    {
        for ($i = 0; $i < 12; $i++) {
            if ($m->activePane()->currentEntry()?->name === $name) {
                return $m;
            }
            [$m] = $m->update(new KeyMsg(KeyType::Down));
        }
        $this->fail("cursor never reached row '{$name}'");
    }

    public function testDirectoryRowAnswersRecursiveTotalInStatus(): void
    {
        $m = $this->press($this->gotoRow(Manager::start($this->dir, $this->dir), 'deep'), 'd');
        $this->assertSame('total for deep: 7B', $m->status);
    }

    public function testSymlinkInsideTreeIsSkippedNotFollowed(): void
    {
        // sub holds 3+5 bytes of regular files plus a self-link; a
        // followed walk would recurse forever, the lstat walk answers 8B.
        $m = $this->press($this->gotoRow(Manager::start($this->dir, $this->dir), 'sub'), 'd');
        $this->assertSame('total for sub: 8B', $m->status);
    }

    public function testFileAndSentinelRowsAreSilentNoOps(): void
    {
        $onFile = $this->gotoRow(Manager::start($this->dir, $this->dir), 'plain.txt');
        $this->assertSame($onFile, $this->press($onFile, 'd'));
        $onParent = $this->gotoRow(Manager::start($this->dir, $this->dir), '..');
        $this->assertSame($onParent, $this->press($onParent, 'd'));
    }

    public function testListingStillShowsTheDirTokenNotATotal(): void
    {
        // The refusal half of ruling A: totals live in the status line
        // only — the rendered listing never grows one.
        $m = $this->gotoRow(Manager::start($this->dir, $this->dir), 'deep');
        $this->assertStringContainsString('DIR', $m->view());
        $this->assertStringNotContainsString('total for', $m->view());
        // After the report, the total rides the status line ONLY: the
        // deep/ listing row still answers with its DIR token.
        $after = $this->press($m, 'd');
        $this->assertStringContainsString('total for deep: 7B', $after->view());
        $deepRow = null;
        foreach (explode("\n", $after->view()) as $row) {
            if (str_contains($row, 'deep/')) {
                $deepRow = $row;
            }
        }
        $this->assertNotNull($deepRow, 'the deep/ row vanished from the listing');
        $this->assertStringContainsString('DIR', $deepRow);
        $this->assertStringNotContainsString('7B', $deepRow);
        $this->assertStringNotContainsString('total for', $deepRow);
    }

    public function testUnopenableRootAnswersNull(): void
    {
        $missing = $this->dir . '/no-such-tree-' . bin2hex(random_bytes(4));
        $this->assertNull(Entry::recursiveSize($missing));
        $this->assertNotNull(Entry::recursiveSize($this->dir));
    }

    public function testCtrlDInsideTextEntryNeverLeaksTheTotal(): void
    {
        // The prompt grammar owns the keyboard; Ctrl+D is not a rune
        // there, so the status must stay the prompt line.
        [$armed] = Manager::start($this->dir, $this->dir)
            ->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
        $after = $this->press($armed, 'd');
        $this->assertStringNotContainsString('total for', $after->status);
        $this->assertStringContainsString('Open:', $after->status);
    }
}
