<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\PathJail;
use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Code\Tools\PathJailInterface;

/**
 * Tests for PathJail - path isolation layer for agent worktrees.
 */
final class PathJailTest extends TestCase
{
    private string $worktreePath;

    protected function setUp(): void
    {
        $this->worktreePath = sys_get_temp_dir() . '/pathjail_test_' . uniqid('', true);
        mkdir($this->worktreePath, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->worktreePath);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $entries = array_diff(@scandir($path) ?: [], ['.', '..']);
        foreach ($entries as $entry) {
            $entryPath = $path . '/' . $entry;
            if (is_dir($entryPath)) {
                $this->removeDirectory($entryPath);
            } else {
                unlink($entryPath);
            }
        }
        rmdir($path);
    }

    // -------------------------------------------------------------------------
    // jailPath() - the contained canonical path, or an exception
    // -------------------------------------------------------------------------

    public function testJailPathRelativePath(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $result = $jail->jailPath('src/Agents/Thing.php');
        $this->assertSame(HostFs::native($this->worktreePath . '/src/Agents/Thing.php'), $result);
    }

    /**
     * Audit F-J5: jailPath() used to hand back `<root>/../foo.txt` and
     * `/etc/passwd` unchanged — a name promising containment over an
     * unchecked join. It now refuses both.
     */
    public function testJailPathRefusesADotDotEscape(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->expectException(\InvalidArgumentException::class);
        $jail->jailPath('../foo.txt');
    }

    public function testJailPathRefusesAnAbsolutePathOutsideTheWorktree(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('/etc/passwd');
        $jail->jailPath('/etc/passwd');
    }

    public function testJailPathEmptyPath(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $result = $jail->jailPath('');
        $this->assertSame(HostFs::native($this->worktreePath), $result);
    }

    // -------------------------------------------------------------------------
    // isAllowed() - checks containment within worktree
    // -------------------------------------------------------------------------

    public function testIsAllowedPathInsideWorktree(): void
    {
        $subdir = $this->worktreePath . '/src/Agents';
        mkdir($subdir, 0755, true);
        file_put_contents($subdir . '/Thing.php', '<?php');

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertTrue($jail->isAllowed($subdir . '/Thing.php'));
        $this->assertTrue($jail->isAllowed($this->worktreePath . '/src'));
        $this->assertTrue($jail->isAllowed($this->worktreePath));
    }

    public function testIsAllowedPathOutsideWorktree(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertFalse($jail->isAllowed('/etc/passwd'));
        $this->assertFalse($jail->isAllowed('/tmp'));
        $this->assertFalse($jail->isAllowed('/usr'));
    }

    public function testIsAllowedNonexistentPath(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertFalse($jail->isAllowed($this->worktreePath . '/nonexistent/file.txt'));
    }

    public function testIsAllowedPathWithParentTraversal(): void
    {
        $subdir = $this->worktreePath . '/src';
        mkdir($subdir, 0755, true);

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        // A path that uses .. to escape the worktree
        $this->assertFalse($jail->isAllowed($subdir . '/../etc/passwd'));
        $this->assertFalse($jail->isAllowed($this->worktreePath . '/../sibling_dir'));
    }

    public function testIsAllowedSymlinkPointsToOutside(): void
    {
        // Create a file outside the worktree
        $outsideDir = sys_get_temp_dir() . '/pathjail_outside_' . uniqid('', true);
        mkdir($outsideDir, 0755, true);
        $outsideFile = $outsideDir . '/real.txt';
        file_put_contents($outsideFile, 'content');

        // Create a symlink inside the worktree that points to the outside file
        $symlinkPath = $this->worktreePath . '/link.txt';
        HostFs::symlinkOrSkip($outsideFile, $symlinkPath);

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        // The symlink path is inside the worktree, but realpath resolves through
        // the symlink to the actual target which is outside — so access is denied.
        $this->assertFalse($jail->isAllowed($symlinkPath));

        // Clean up
        unlink($symlinkPath);
        unlink($outsideFile);
        rmdir($outsideDir);
    }

    public function testIsAllowedSymlinkPointsInside(): void
    {
        // Create a directory outside the worktree
        $outsideDir = sys_get_temp_dir() . '/pathjail_outside_' . uniqid('', true);
        mkdir($outsideDir, 0755, true);
        $outsideFile = $outsideDir . '/real.txt';
        file_put_contents($outsideFile, 'content');

        // Create a symlink inside the worktree pointing to outside
        $symlinkPath = $this->worktreePath . '/link.txt';
        HostFs::symlinkOrSkip($outsideFile, $symlinkPath);

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        // The symlink path is inside the worktree, so it would pass the check
        // However, realpath() resolves it to the actual file outside
        $this->assertFalse($jail->isAllowed($symlinkPath));

        // Clean up
        unlink($symlinkPath);
        unlink($outsideFile);
        rmdir($outsideDir);
    }

    // -------------------------------------------------------------------------
    // Integration: jailPath + isAllowed
    // -------------------------------------------------------------------------

    public function testJailPathThenIsAllowedRoundTrip(): void
    {
        $subdir = $this->worktreePath . '/src/Agents';
        mkdir($subdir, 0755, true);
        file_put_contents($subdir . '/Thing.php', '<?php');

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $jailed = $jail->jailPath('src/Agents/Thing.php');
        $this->assertTrue($jail->isAllowed($jailed));
    }

    // -------------------------------------------------------------------------
    // Bound contract (P8.14) - one call, fail-closed
    // -------------------------------------------------------------------------

    public function testImplementsTheSharedBoundJailContract(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertInstanceOf(PathJailInterface::class, $jail);
        $this->assertSame($this->worktreePath, $jail->root());
        $this->assertInstanceOf(PathJailConfig::class, $jail->config());
    }

    public function testExpandPathIsTheUncheckedJoin(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertSame($this->worktreePath . '/a.txt', $jail->expandPath('a.txt'));
        $this->assertSame('/etc/passwd', $jail->expandPath('/etc/passwd'));
        $this->assertSame($this->worktreePath, $jail->expandPath(''));
        $this->assertSame($this->worktreePath . '/../x', $jail->expandPath('../x'));
    }

    public function testResolveSettlesContainmentInASingleCall(): void
    {
        file_put_contents($this->worktreePath . '/inside.txt', 'x');

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertSame(
            realpath($this->worktreePath . '/inside.txt'),
            $jail->resolve('inside.txt'),
        );
        // The whole point of the single-call form: an absolute path outside the
        // jail is rejected here, without the caller remembering isAllowed().
        $this->assertNull($jail->resolve('/etc/passwd'));
        $this->assertNull($jail->resolve('../escaped.txt'));
    }

    public function testResolveDirRejectsAnythingThatIsNotAnExistingInJailDirectory(): void
    {
        mkdir($this->worktreePath . '/sub', 0o755, true);

        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertSame(realpath($this->worktreePath . '/sub'), $jail->resolveDir('sub'));
        $this->assertNull($jail->resolveDir('missing'));
        $this->assertNull($jail->resolveDir('/etc'));
    }

    public function testResolveForCreateAcceptsMissingParentsButNotEscapes(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        $this->assertNotNull($jail->resolveForCreate('a/b/c/new.txt'));
        $this->assertNull($jail->resolveForCreate('nope/../../escaped.txt'));
        $this->assertNull($jail->resolveForCreate('/etc/passwd'));
    }

    public function testIsAllowedStaysExistenceStrictForNewFiles(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        // Write depends on this: isAllowed() must keep answering false for a
        // file that does not exist yet, so creation routes at resolveForCreate()
        // rather than quietly passing an unproven path.
        $this->assertFalse($jail->isAllowed($this->worktreePath . '/notyet.txt'));
        $this->assertNotNull($jail->resolveForCreate('notyet.txt'));
    }

    public function testIsAllowedTreatsAnEmptyPathAsTheJailRoot(): void
    {
        $jail = new PathJail($this->worktreePath, new PathJailConfig());

        // Consistent with expandPath(''), which has always meant "the root".
        $this->assertTrue($jail->isAllowed(''));
    }
}
