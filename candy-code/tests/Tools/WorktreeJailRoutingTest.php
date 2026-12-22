<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\PathJail;
use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Edit;
use SugarCraft\Code\Tools\BuiltIn\Glob;
use SugarCraft\Code\Tools\BuiltIn\Grep;
use SugarCraft\Code\Tools\BuiltIn\Ls;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Tests for worktree PathJail routing in Edit/Read/Bash tools.
 *
 * When a Teammate has isolation:worktree and a worktreePath, all file
 * operations must be routed through the worktree's PathJail instance.
 *
 * @see Edit
 * @see Read
 * @see Bash
 */
final class WorktreeJailRoutingTest extends TestCase
{
    private string $worktreeRoot;
    private string $outsideRoot;
    private PathJail $worktreeJail;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/candy_code_wtjail_' . uniqid((string) getmypid(), true);
        $this->worktreeRoot = $base . '/worktree';
        $this->outsideRoot = $base . '/outside';
        mkdir($this->worktreeRoot, 0777, true);
        mkdir($this->outsideRoot, 0777, true);

        $this->worktreeJail = new PathJail($this->worktreeRoot, new PathJailConfig());
    }

    protected function tearDown(): void
    {
        $this->rrmdir(dirname($this->worktreeRoot));
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            }
        }
        rmdir($dir);
    }

    // =========================================================================
    // Edit — worktree jail routing
    // =========================================================================

    public function testEditWithWorktreeJailAcceptsRelativePathInWorktree(): void
    {
        $testFile = $this->worktreeRoot . '/test.txt';
        file_put_contents($testFile, 'Hello World');

        $edit = new Edit(null, 1048576, $this->worktreeJail);

        $result = $edit->execute([
            'id' => 'call_edit_1',
            'file_path' => 'test.txt',
            'old_string' => 'World',
            'new_string' => 'PHP',
        ]);

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('updated', $result->content());
        $this->assertSame('Hello PHP', file_get_contents($testFile));
    }

    public function testEditWithWorktreeJailAcceptsAbsolutePathInWorktree(): void
    {
        $testFile = $this->worktreeRoot . '/abs_test.txt';
        file_put_contents($testFile, 'Hello World');

        $edit = new Edit(null, 1048576, $this->worktreeJail);

        $result = $edit->execute([
            'id' => 'call_edit_abs',
            'file_path' => $testFile,
            'old_string' => 'World',
            'new_string' => 'PHP',
        ]);

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('updated', $result->content());
    }

    public function testEditWithWorktreeJailRejectsPathOutsideWorktree(): void
    {
        $outsideFile = $this->outsideRoot . '/secret.txt';
        file_put_contents($outsideFile, 'secret data');

        $edit = new Edit(null, 1048576, $this->worktreeJail);

        $result = $edit->execute([
            'id' => 'call_edit_escape',
            'file_path' => $outsideFile,
            'old_string' => 'secret',
            'new_string' => 'REPLACED',
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
        // Original file must be untouched
        $this->assertSame('secret data', file_get_contents($outsideFile));
    }

    public function testEditWithWorktreeJailRejectsDotDotEscape(): void
    {
        $testFile = $this->worktreeRoot . '/safe.txt';
        file_put_contents($testFile, 'safe content');

        $edit = new Edit(null, 1048576, $this->worktreeJail);

        $result = $edit->execute([
            'id' => 'call_edit_dotdot',
            'file_path' => '../outside/escape.txt',
            'old_string' => 'safe',
            'new_string' => 'REPLACED',
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
    }

    // =========================================================================
    // Read — worktree jail routing
    // =========================================================================

    public function testReadWithWorktreeJailAcceptsRelativePathInWorktree(): void
    {
        $testFile = $this->worktreeRoot . '/readme.txt';
        file_put_contents($testFile, 'readable content');

        $read = new Read(null, 1048576, $this->worktreeJail);

        $result = $read->execute([
            'id' => 'call_read_1',
            'file_path' => 'readme.txt',
        ]);

        $this->assertFalse($result->isError());
        $this->assertSame('1: readable content', $result->content());
    }

    public function testReadWithWorktreeJailAcceptsAbsolutePathInWorktree(): void
    {
        $testFile = $this->worktreeRoot . '/abs_readme.txt';
        file_put_contents($testFile, 'absolute readable');

        $read = new Read(null, 1048576, $this->worktreeJail);

        $result = $read->execute([
            'id' => 'call_read_abs',
            'file_path' => $testFile,
        ]);

        $this->assertFalse($result->isError());
        $this->assertSame('1: absolute readable', $result->content());
    }

    public function testReadWithWorktreeJailRejectsPathOutsideWorktree(): void
    {
        $outsideFile = $this->outsideRoot . '/secret.txt';
        file_put_contents($outsideFile, 'secret data');

        $read = new Read(null, 1048576, $this->worktreeJail);

        $result = $read->execute([
            'id' => 'call_read_escape',
            'file_path' => $outsideFile,
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
    }

    public function testReadWithWorktreeJailRejectsDotDotEscape(): void
    {
        $read = new Read(null, 1048576, $this->worktreeJail);

        $result = $read->execute([
            'id' => 'call_read_dotdot',
            'file_path' => '../outside/secret.txt',
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
    }

    public function testReadWithWorktreeJailEmptyPathReturnsWorktreeRoot(): void
    {
        $read = new Read(null, 1048576, $this->worktreeJail);

        $result = $read->execute([
            'id' => 'call_read_empty',
            'file_path' => '',
        ]);

        // Empty path resolves to worktree root which is a directory, not a file
        $this->assertTrue($result->isError());
    }

    // =========================================================================
    // The path that gets OPENED is the path that got CHECKED
    //
    // Read/Edit used to prove containment with isAllowed(), which realpath()s
    // its argument, and then re-open the UNRESOLVED string. Two different
    // paths, so a symlink component swapped in between was read from somewhere
    // the jail never approved. Both now resolve once and use the canonical
    // result (P8.14/15).
    // =========================================================================

    public function testReadOpensTheResolvedPathWhenTheTargetIsASymlink(): void
    {
        file_put_contents($this->worktreeRoot . '/target.txt', 'canonical bytes');
        HostFs::symlinkOrSkip($this->worktreeRoot . '/target.txt', $this->worktreeRoot . '/link.txt');

        $result = (new Read(null, 1048576, $this->worktreeJail))->execute([
            'id' => 'call_read_symlink',
            'file_path' => 'link.txt',
        ]);

        $this->assertFalse($result->isError());
        $this->assertSame('1: canonical bytes', $result->content());
    }

    public function testReadRejectsSymlinkInsideWorktreePointingOutside(): void
    {
        file_put_contents($this->outsideRoot . '/secret.txt', 'secret data');
        HostFs::symlinkOrSkip($this->outsideRoot . '/secret.txt', $this->worktreeRoot . '/leak.txt');

        $result = (new Read(null, 1048576, $this->worktreeJail))->execute([
            'id' => 'call_read_symlink_escape',
            'file_path' => 'leak.txt',
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
        $this->assertStringNotContainsString('secret data', $result->content());
    }

    public function testEditRejectsSymlinkInsideWorktreePointingOutside(): void
    {
        file_put_contents($this->outsideRoot . '/secret.txt', 'secret data');
        HostFs::symlinkOrSkip($this->outsideRoot . '/secret.txt', $this->worktreeRoot . '/leak.txt');

        $result = (new Edit(null, 1048576, $this->worktreeJail))->execute([
            'id' => 'call_edit_symlink_escape',
            'file_path' => 'leak.txt',
            'old_string' => 'secret',
            'new_string' => 'PWNED',
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
        $this->assertSame('secret data', file_get_contents($this->outsideRoot . '/secret.txt'));
    }

    /**
     * A write may not be aimed through a BROKEN symlink: the ancestor walk
     * cannot see it (is_dir() and realpath() both say "missing"), so it used
     * to hand back an in-jail-looking path whose write follows the link out of
     * the jail as soon as the link's target exists.
     */
    public function testWriteRejectsCreationUnderADanglingSymlink(): void
    {
        HostFs::symlinkOrSkip($this->outsideRoot . '/not-created-yet', $this->worktreeRoot . '/dangling');

        $result = (new Write(null, $this->worktreeJail))->execute([
            'id' => 'call_write_dangling',
            'file_path' => 'dangling/planted.txt',
            'content' => 'PWNED',
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('outside worktree', $result->content());
        $this->assertFalse(is_dir($this->outsideRoot . '/not-created-yet'));
    }

    // =========================================================================
    // A NUL byte is a tool error, not an uncaught ValueError
    //
    // realpath()/filesize() THROW on a NUL byte rather than failing, so these
    // used to escape execute() as a crash the model never saw as a result.
    // =========================================================================

    /**
     * Every tool × every jail wiring, because the guard is per-CALL-SITE.
     *
     * The screen inside {@see \SugarCraft\Code\Tools\PathJail} is the
     * load-bearing one and has its own direct coverage in
     * {@see PathJailContractParityTest::testEveryEntryPointRejectsANulByte()}.
     * These rows pin the other half: each tool answers in its own vocabulary
     * ('file_path'/'path') on EVERY branch, including the no-jail branch, which
     * never reaches the algorithm at all and so is the one place a missing
     * guard still crashes.
     *
     * @return iterable<string, array{string, string}> case key, argument name
     */
    public static function nulByteCallers(): iterable
    {
        yield 'Read, workspace root' => ['read-root', 'file_path'];
        yield 'Read, worktree jail' => ['read-worktree', 'file_path'];
        yield 'Read, no jail at all' => ['read-none', 'file_path'];
        yield 'Edit, workspace root' => ['edit-root', 'file_path'];
        yield 'Edit, worktree jail' => ['edit-worktree', 'file_path'];
        yield 'Edit, no jail at all' => ['edit-none', 'file_path'];
        yield 'Write, workspace root' => ['write-root', 'file_path'];
        yield 'Write, worktree jail' => ['write-worktree', 'file_path'];
        yield 'Write, no jail at all' => ['write-none', 'file_path'];
        yield 'Glob, workspace root' => ['glob-root', 'path'];
        yield 'Glob, no jail at all' => ['glob-none', 'path'];
        yield 'Grep, workspace root' => ['grep-root', 'path'];
        yield 'Grep, no jail at all' => ['grep-none', 'path'];
    }

    /**
     * @dataProvider nulByteCallers
     */
    public function testNulByteInPathIsReportedAsAToolError(string $case, string $field): void
    {
        $bad = "a\0.txt";
        $jail = $this->worktreeJail;
        $root = $this->worktreeRoot;

        $result = match ($case) {
            'read-root' => (new Read($root))->execute(['id' => 'n', $field => $bad]),
            'read-worktree' => (new Read(null, 1048576, $jail))->execute(['id' => 'n', $field => $bad]),
            'read-none' => (new Read())->execute(['id' => 'n', $field => $bad]),
            'edit-root' => (new Edit($root))->execute(['id' => 'n', $field => $bad, 'old_string' => 'a', 'new_string' => 'b']),
            'edit-worktree' => (new Edit(null, 1048576, $jail))->execute(['id' => 'n', $field => $bad, 'old_string' => 'a', 'new_string' => 'b']),
            'edit-none' => (new Edit())->execute(['id' => 'n', $field => $bad, 'old_string' => 'a', 'new_string' => 'b']),
            'write-root' => (new Write($root))->execute(['id' => 'n', $field => $bad, 'content' => 'x']),
            'write-worktree' => (new Write(null, $jail))->execute(['id' => 'n', $field => $bad, 'content' => 'x']),
            'write-none' => (new Write())->execute(['id' => 'n', $field => $bad, 'content' => 'x']),
            'glob-root' => (new Glob($root))->execute(['id' => 'n', 'pattern' => '*.php', $field => $bad]),
            'glob-none' => (new Glob())->execute(['id' => 'n', 'pattern' => '*.php', $field => $bad]),
            'grep-root' => (new Grep($root))->execute(['id' => 'n', 'pattern' => 'x', $field => $bad]),
            'grep-none' => (new Grep())->execute(['id' => 'n', 'pattern' => 'x', $field => $bad]),
        };

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('NUL byte', $result->content());
    }

    /**
     * A non-string `file_path` is a tool error, not a `TypeError` out of
     * `execute()`.
     *
     * The NUL screen above is the first thing `Read::execute()` does, and it
     * sits ABOVE the try/catch that used to turn this into a readable result —
     * so adding it silently converted `file_path: 123` from a caught
     * `clearstatcache()` complaint into an uncaught throw. `Runtime` catches
     * `\Throwable` around both of its `$tool->execute()` call sites, but
     * `ToolRegistry::execute()` does not, and a crash is not a verdict.
     *
     * @dataProvider nonStringPaths
     */
    public function testNonStringPathIsReportedAsAToolError(mixed $path): void
    {
        foreach ([new Read(), new Read($this->worktreeRoot), new Read(null, 1048576, $this->worktreeJail)] as $read) {
            $result = $read->execute(['id' => 'n', 'file_path' => $path]);

            $this->assertTrue($result->isError());
            $this->assertStringContainsString('must be a string', $result->content());
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonStringPaths(): iterable
    {
        yield 'int' => [123];
        yield 'array' => [['a']];
        yield 'false' => [false];
        yield 'float' => [1.5];
    }

    // =========================================================================
    // A jail whose configured root is reached through a symlink
    //
    // The migration tripwire for Read/Edit. The predicate they used to call —
    // isAllowed() as it was written before P8.14/15 — compared realpath($path)
    // against the RAW $agentWorktreePath, so a worktree spelled through a
    // symlink denied every file inside itself. Both tools now go through the
    // shared algorithm, which canonicalises the ROOT as well as the path.
    // =========================================================================

    public function testReadAcceptsAnInJailFileThroughASymlinkedWorktreeRoot(): void
    {
        file_put_contents($this->worktreeRoot . '/through-link.txt', 'canonical bytes');
        $jail = $this->symlinkedJail();

        $result = (new Read(null, 1048576, $jail))->execute([
            'id' => 'call_read_linked_root',
            'file_path' => 'through-link.txt',
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame('1: canonical bytes', $result->content());
    }

    public function testEditAcceptsAnInJailFileThroughASymlinkedWorktreeRoot(): void
    {
        $target = $this->worktreeRoot . '/through-link-edit.txt';
        file_put_contents($target, 'Hello World');
        $jail = $this->symlinkedJail();

        $result = (new Edit(null, 1048576, $jail))->execute([
            'id' => 'call_edit_linked_root',
            'file_path' => 'through-link-edit.txt',
            'old_string' => 'World',
            'new_string' => 'PHP',
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame('Hello PHP', file_get_contents($target));
    }

    /**
     * The other half of the same claim: a symlinked root does not weaken the
     * jail. Without this, the two tests above could be satisfied by a jail that
     * simply stopped checking.
     */
    public function testASymlinkedWorktreeRootStillRejectsEscapes(): void
    {
        file_put_contents($this->outsideRoot . '/secret.txt', 'secret data');
        $jail = $this->symlinkedJail();

        foreach (['../outside/secret.txt', $this->outsideRoot . '/secret.txt'] as $escape) {
            $result = (new Read(null, 1048576, $jail))->execute([
                'id' => 'call_read_linked_escape',
                'file_path' => $escape,
            ]);

            $this->assertTrue($result->isError(), "allowed '{$escape}'");
            $this->assertStringContainsString('outside worktree', $result->content());
        }
    }

    /** A jail bound to a symlink pointing at the worktree, not to the worktree. */
    private function symlinkedJail(): PathJail
    {
        $link = dirname($this->worktreeRoot) . '/worktree-link';
        if (!is_link($link)) {
            HostFs::symlinkOrSkip($this->worktreeRoot, $link);
        }

        return new PathJail($link, new PathJailConfig());
    }

    // =========================================================================
    // Bash — worktree jail routing
    // =========================================================================

    /**
     * Bash asks the jail for its root outright instead of getting the same
     * string out of an edge case of the unchecked join helper.
     */
    public function testBashUsesTheJailRootVerbatim(): void
    {
        $result = (new Bash(null, $this->worktreeJail))->execute([
            'id' => 'call_bash_root',
            'command' => 'pwd -P',
        ]);

        $this->assertFalse($result->isError());
        $this->assertSame(HostFs::slashed(realpath($this->worktreeJail->root())), HostFs::slashed(trim($result->content())));
    }

    public function testBashWithWorktreeJailChangesToWorktreeDirectory(): void
    {
        $bash = new Bash(null, $this->worktreeJail);

        $result = $bash->execute([
            'id' => 'call_bash_pwd',
            'command' => 'pwd',
        ]);

        $this->assertFalse($result->isError());
        $this->assertStringContainsString(HostFs::slashed($this->worktreeRoot), HostFs::slashed($result->content()));
    }

    public function testBashWithWorktreeJailRunsGitCommandsInWorktree(): void
    {
        // Initialize a git repo in the worktree
        chdir($this->worktreeRoot);
        exec('git init -q 2>/dev/null');
        exec('git config user.email "test@test.com" 2>/dev/null');
        exec('git config user.name "Test" 2>/dev/null');
        file_put_contents($this->worktreeRoot . '/file.txt', 'content');
        exec('git -C ' . escapeshellarg($this->worktreeRoot) . ' add . 2>/dev/null');
        exec('git -C ' . escapeshellarg($this->worktreeRoot) . ' commit -q -m "init" 2>/dev/null');

        $bash = new Bash(null, $this->worktreeJail);

        $result = $bash->execute([
            'id' => 'call_bash_git',
            'command' => 'git status --short',
        ]);

        $this->assertFalse($result->isError());
        // Should show nothing untracked/unchanged since everything is committed
        $this->assertSame('', trim($result->content()));
    }

    public function testBashWorktreeJailTakesPrecedenceOverRoot(): void
    {
        // Create a root directory that differs from the worktree
        $rootDir = sys_get_temp_dir() . '/candy_code_root_' . uniqid((string) getmypid(), true);
        mkdir($rootDir, 0777, true);

        try {
            $bash = new Bash($rootDir, $this->worktreeJail);

            $result = $bash->execute([
                'id' => 'call_bash_precedence',
                'command' => 'pwd',
            ]);

            // worktreeJail should take precedence over root
            $this->assertStringContainsString(HostFs::slashed($this->worktreeRoot), HostFs::slashed($result->content()));
        } finally {
            rmdir($rootDir);
        }
    }

    public function testBashWithoutWorktreeJailFallsBackToRoot(): void
    {
        $rootDir = sys_get_temp_dir() . '/candy_code_fallback_' . uniqid((string) getmypid(), true);
        mkdir($rootDir, 0777, true);

        try {
            $bash = new Bash($rootDir);

            $result = $bash->execute([
                'id' => 'call_bash_fallback',
                'command' => 'pwd',
            ]);

            $this->assertStringContainsString(HostFs::slashed($rootDir), HostFs::slashed($result->content()));
        } finally {
            rmdir($rootDir);
        }
    }

    // =========================================================================
    // Fallback — no jail set, original behavior preserved
    // =========================================================================

    public function testEditWithoutJailFallsBackToRootJail(): void
    {
        $rootDir = sys_get_temp_dir() . '/candy_code_fallback_edit_' . uniqid((string) getmypid(), true);
        mkdir($rootDir, 0777, true);

        try {
            $testFile = $rootDir . '/fallback.txt';
            file_put_contents($testFile, 'fallback content');

            $edit = new Edit($rootDir);

            $result = $edit->execute([
                'id' => 'call_edit_fallback',
                'file_path' => $testFile,
                'old_string' => 'fallback',
                'new_string' => 'WORKS',
            ]);

            $this->assertFalse($result->isError());
            $this->assertSame('WORKS content', file_get_contents($testFile));
        } finally {
            $this->rrmdir($rootDir);
        }
    }

    public function testReadWithoutJailFallsBackToRootJail(): void
    {
        $rootDir = sys_get_temp_dir() . '/candy_code_fallback_read_' . uniqid((string) getmypid(), true);
        mkdir($rootDir, 0777, true);

        try {
            $testFile = $rootDir . '/read_fallback.txt';
            file_put_contents($testFile, 'fallback read');

            $read = new Read($rootDir);

            $result = $read->execute([
                'id' => 'call_read_fallback',
                'file_path' => 'read_fallback.txt',
            ]);

            $this->assertFalse($result->isError());
            $this->assertSame('1: fallback read', $result->content());
        } finally {
            $this->rrmdir($rootDir);
        }
    }

    // ─── Parent read root and private scratch directory ───────────────

    private function jailWithParentAndScratch(string $scratch): PathJail
    {
        return new PathJail(
            $this->worktreeRoot,
            (new PathJailConfig())->withReadRoots([$this->outsideRoot])->withScratchDir($scratch),
        );
    }

    public function testAWorktreeAgentReadsTheParentCheckoutButCannotWriteIt(): void
    {
        $scratch = dirname($this->worktreeRoot) . '/scratch';
        mkdir($scratch);
        file_put_contents($this->outsideRoot . '/plan.md', 'the plan');
        $jail = $this->jailWithParentAndScratch($scratch);

        $read = (new Read(null, worktreeJail: $jail))->execute(['id' => 'r', 'file_path' => $this->outsideRoot . '/plan.md']);
        $this->assertFalse($read->isError(), $read->content());
        $this->assertStringContainsString('the plan', $read->content());

        $write = (new Write(null, $jail))->execute(['id' => 'w', 'file_path' => $this->outsideRoot . '/plan.md', 'content' => 'x']);
        $this->assertTrue($write->isError());
        $this->assertStringContainsString('outside worktree', $write->content());
        $this->assertStringContainsString('read-only for you', $write->content());
        $this->assertSame('the plan', file_get_contents($this->outsideRoot . '/plan.md'));
    }

    public function testAWorktreeAgentWritesAndReadsItsScratchDirectory(): void
    {
        $scratch = dirname($this->worktreeRoot) . '/scratch';
        mkdir($scratch);
        $jail = $this->jailWithParentAndScratch($scratch);

        $write = (new Write(null, $jail))->execute(['id' => 'w', 'file_path' => $scratch . '/verdict.md', 'content' => 'VERDICT: ok']);
        $this->assertFalse($write->isError(), $write->content());
        $this->assertSame('VERDICT: ok', file_get_contents($scratch . '/verdict.md'));

        $read = (new Read(null, worktreeJail: $jail))->execute(['id' => 'r', 'file_path' => $scratch . '/verdict.md']);
        $this->assertFalse($read->isError(), $read->content());

        // A relative name is always the worktree's, never the scratch's.
        $relative = (new Read(null, worktreeJail: $jail))->execute(['id' => 'r2', 'file_path' => 'verdict.md']);
        $this->assertTrue($relative->isError());
    }

    public function testTheWorktreeRefusalNamesTheJailAndTheScratchDirectory(): void
    {
        $scratch = dirname($this->worktreeRoot) . '/scratch';
        mkdir($scratch);
        $jail = $this->jailWithParentAndScratch($scratch);
        $elsewhere = sys_get_temp_dir() . '/nowhere-' . uniqid((string) getmypid(), true) . '/x.txt';

        $result = (new Read(null, worktreeJail: $jail))->execute(['id' => 'r', 'file_path' => $elsewhere]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString($elsewhere, $result->content());
        $this->assertStringContainsString($this->worktreeRoot, $result->content());
        $this->assertStringContainsString($scratch, $result->content());
        $this->assertStringContainsString('Bash, where you have it, refuses a command naming a path outside the worktree or the scratch directory too', $result->content());
    }

    public function testBashExportsTheScratchDirectoryAsTmpdir(): void
    {
        $scratch = dirname($this->worktreeRoot) . '/scratch';
        mkdir($scratch);
        $bash = new Bash(null, $this->jailWithParentAndScratch($scratch));

        $result = $bash->execute(['id' => 'b', 'command' => 'printf %s "$TMPDIR"']);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame($scratch, $result->content());
        $this->assertStringContainsString('$TMPDIR is your private scratch directory ' . $scratch, $bash->description());
        $this->assertStringContainsString('deleted after the cleanup period', $bash->description(), 'nobody may take it for a place that keeps a result');
        $this->assertTrue($bash->isWorktreeJailed());
    }

    /**
     * @return iterable<string, array{class-string, \Closure(string): array<string, string>}>
     */
    public static function readTools(): iterable
    {
        yield 'Read' => [Read::class, static fn (string $path): array => ['file_path' => $path]];
        yield 'Grep' => [Grep::class, static fn (string $path): array => ['path' => $path, 'pattern' => 'x']];
        yield 'Glob' => [Glob::class, static fn (string $path): array => ['path' => $path, 'pattern' => '*']];
        yield 'Ls' => [Ls::class, static fn (string $path): array => ['path' => $path]];
    }

    /**
     * The jail says "no" to an escape and to a path it cannot resolve. Only
     * the first may be worded as an escape.
     *
     * @param class-string $class
     * @param \Closure(string): array<string, string> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('readTools')]
    public function testAMissingPathIsNamedAsMissingAndNotAsAnEscape(string $class, \Closure $arguments): void
    {
        $root = $this->worktreeRoot . '/repo';
        mkdir($root . '/src/Tools', 0777, true);
        touch($root . '/src/Toolbox.php');
        touch($root . "/src/odd\nname");
        HostFs::symlinkOrSkip($this->outsideRoot, $root . '/escape');
        HostFs::symlinkOrSkip($this->outsideRoot . '/gone', $root . '/dangling');
        $jail = new PathJail($root, new PathJailConfig());

        foreach (['root' => new $class(root: $root), 'worktree' => new $class(worktreeJail: $jail)] as $kind => $tool) {
            $say = static fn (string $path): string => (static function (ToolResult $result): string {
                self::assertTrue($result->isError());

                return $result->content();
            })($tool->execute(['id' => 'a'] + $arguments($path)));

            foreach ([$root . '/src/Tols/deep/x', 'src/Tols/deep/x', $root . '/src/../src/Tols'] as $path) {
                $message = $say($path);
                self::assertStringStartsWith("Error: no such file or directory: $path. The nearest existing directory is $root/src; it holds: Tools/, Toolbox.php", $message, $kind);
                self::assertStringNotContainsString("\n", $message, 'a file name cannot break the line');
            }

            $outside = $kind === 'root' ? 'Error: path outside workspace root:' : 'Error: path outside worktree:';
            foreach ([$this->outsideRoot . '/gone', '../../gone', $root . '/escape/gone', $root . '/dangling', $root . '/dangling/x', $root . '-sibling'] as $path) {
                self::assertStringStartsWith($outside, $say($path), "$kind: $path");
            }
        }
    }

    /** Without a path a search starts at the tool's own root: the worktree for an isolated agent. */
    public function testASearchWithoutAPathCoversTheToolsOwnRoot(): void
    {
        file_put_contents($this->worktreeRoot . '/here.txt', "x\n");
        $jail = new PathJail($this->worktreeRoot, new PathJailConfig());

        foreach ([[Grep::class, ['pattern' => 'x']], [Glob::class, ['pattern' => '*.txt']], [Ls::class, []]] as [$class, $arguments]) {
            self::assertNotContains('path', (new $class())->inputSchema()['required']);
            foreach ([new $class(root: $this->worktreeRoot), new $class(root: $this->outsideRoot, worktreeJail: $jail)] as $tool) {
                foreach ([$arguments, $arguments + ['path' => '']] as $call) {
                    $result = $tool->execute($call + ['id' => 'a', 'description' => 'probe']);
                    self::assertFalse($result->isError(), $result->content());
                    self::assertStringContainsString('here.txt', $result->content());
                }
            }
        }
    }

    public function testManyNamesAreCutToTheClosestAndAReadOfADirectoryNamesTheRightTools(): void
    {
        foreach (range(10, 40) as $n) {
            touch($this->worktreeRoot . "/file-$n.txt");
        }
        $read = new Read(root: $this->worktreeRoot);

        $missing = $read->execute(['id' => 'a', 'file_path' => 'file-33.tx'])->content();
        self::assertStringContainsString('it holds: file-33.txt, ', $missing);
        self::assertStringContainsString('(the closest 10 of ', $missing);

        $directory = $read->execute(['id' => 'b', 'file_path' => $this->worktreeRoot]);
        self::assertTrue($directory->isError());
        self::assertStringContainsString('is a directory, not a file. List it with Ls, or find files in it with Glob.', $directory->content());
    }

    public function testTheWorkspaceRootRefusalNamesTheRootAndTheWayOut(): void
    {
        $message = \SugarCraft\Code\Tools\FileToolConfinement::outsideRoot('/etc/hosts', '/repo');

        $this->assertStringStartsWith('Error: path outside workspace root: /etc/hosts is not under /repo.', $message);
        $this->assertStringContainsString('Bash is not confined to it', $message);
        $this->assertSame(
            ['/refs', '/skills'],
            \SugarCraft\Code\Tools\FileToolConfinement::fallbackRoots(['/refs'], ['/refs', '/skills'], null),
            'the fallback list keeps order and collapses duplicates',
        );
    }

    public function testSiblingRunsUnderTheParentCheckoutStayUnreadable(): void
    {
        $parent = $this->outsideRoot;
        $runs = $parent . '/.candy-code/worktrees';
        $own = $runs . '/me';
        $sibling = $runs . '/other';
        $ownScratch = $runs . '/.scratch/me';
        $siblingScratch = $runs . '/.scratch/other';
        foreach ([$own, $sibling, $ownScratch, $siblingScratch] as $dir) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($parent . '/plan.md', "needle in the plan\n");
        file_put_contents($own . '/mine.md', "needle in my tree\n");
        file_put_contents($sibling . '/theirs.md', "needle in their tree\n");
        file_put_contents($ownScratch . '/notes.md', "needle in my notes\n");
        file_put_contents($siblingScratch . '/verdict.md', "needle in their verdict\n");
        $jail = new PathJail(
            (string) realpath($own),
            (new PathJailConfig())->withReadRoots([$parent])->withScratchDir((string) realpath($ownScratch))->withHiddenRoots([$runs]),
        );
        $read = new Read(null, worktreeJail: $jail);

        $this->assertFalse($read->execute(['id' => 'r', 'file_path' => $parent . '/plan.md'])->isError());
        $this->assertFalse($read->execute(['id' => 'r', 'file_path' => $ownScratch . '/notes.md'])->isError());
        $this->assertTrue($read->execute(['id' => 'r', 'file_path' => $sibling . '/theirs.md'])->isError(), 'a sibling run\'s tree');
        $this->assertTrue($read->execute(['id' => 'r', 'file_path' => $siblingScratch . '/verdict.md'])->isError(), 'a sibling run\'s scratch');

        $grep = (new Grep($parent, worktreeJail: $jail))->execute(['pattern' => 'needle', 'path' => $parent, 'include_ignored' => true, 'description' => 'search']);
        $this->assertStringContainsString('needle in the plan', $grep->content());
        $this->assertStringNotContainsString('their', $grep->content());
        $mine = (new Grep($parent, worktreeJail: $jail))->execute(['pattern' => 'needle', 'path' => '.', 'description' => 'search']);
        $this->assertStringContainsString('needle in my tree', $mine->content(), 'the own tree under the hidden directory still searches');

        $glob = (new Glob($parent, worktreeJail: $jail))->execute(['pattern' => '**/*.md', 'path' => $parent, 'include_ignored' => true, 'description' => 'list']);
        $this->assertStringContainsString('plan.md', $glob->content());
        $this->assertStringNotContainsString('theirs.md', $glob->content());
        $this->assertStringNotContainsString('verdict.md', $glob->content());
    }

    public function testOnlyStageCaptureDirectoriesOfTheRunsDirectoryAreReadable(): void
    {
        $running = $this->outsideRoot . '/workflows/.running';
        mkdir($running . '/plan-1.stages', 0777, true);
        file_put_contents($running . '/plan-1.stages/0-child.txt', 'the capture');
        file_put_contents($running . '/plan-1.json', '{"secret":"run record"}');
        $read = new Read($this->worktreeRoot, harnessReadRoots: [$running . \SugarCraft\Code\Tools\FileToolConfinement::CAPTURE_DIRS]);

        $capture = $read->execute(['id' => 'r', 'file_path' => $running . '/plan-1.stages/0-child.txt']);
        $this->assertFalse($capture->isError(), $capture->content());
        $this->assertStringContainsString('the capture', $capture->content());
        $this->assertTrue($read->execute(['id' => 'r', 'file_path' => $running . '/plan-1.json'])->isError(), 'the run record beside the captures');

        mkdir($running . '/plan-2.stages');
        file_put_contents($running . '/plan-2.stages/0-later.txt', 'a later run');
        $this->assertFalse($read->execute(['id' => 'r', 'file_path' => $running . '/plan-2.stages/0-later.txt'])->isError(), 'a run started after the tools were built');
    }
}
