<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * The shared containment predicate, tested where it lives.
 *
 * Its callers -- FOUR files as measured this session
 * (`grep -rn '\SugarCraft\Core\Util\PathJail::' src/`): {@see \SugarCraft\Code\Workflows\WorkflowRegistry},
 * {@see \SugarCraft\Code\Skills\SkillLoader},
 * {@see \SugarCraft\Code\Agents\AgentPresetRegistry} and
 * {@see \SugarCraft\Code\Commands\CommandLoader} -- each pin it through their
 * own fixtures, and that is the right place to prove a TIER behaves. It is the
 * wrong place to prove the PREDICATE does: none of them can reach a boundary
 * of `/`, and the difference between {@see \SugarCraft\Core\Util\PathJail::within()} and
 * {@see \SugarCraft\Core\Util\PathJail::below()} is a single `bool` that only the equality case
 * distinguishes. Both arms of that case are asserted here, in both directions,
 * because the class doc-block's whole claim is that they differ.
 */
final class PathJailContainmentTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/sc_contained_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/root/inner/deeper', 0o700, true);
        mkdir($this->dir . '/outside', 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->dir);

        parent::tearDown();
    }

    public function testAPathBelowTheBoundaryIsContainedByBothQuestions(): void
    {
        $root = $this->dir . '/root';

        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($root . '/inner', $root));
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::below($root . '/inner', $root));
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($root . '/inner/deeper', $root));
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::below($root . '/inner/deeper', $root));
    }

    public function testAPathOutsideTheBoundaryIsContainedByNeither(): void
    {
        $root = $this->dir . '/root';

        $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($this->dir . '/outside', $root));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($this->dir . '/outside', $root));
    }

    /**
     * The one case the two methods answer differently, and the reason the class
     * has two methods at all: a repository committing
     * `.candy-code/workflows -> ..` resolves its workflows directory exactly
     * onto the checkout root, which `within()` accepted and `below()` refuses.
     */
    public function testEqualityIsContainedForAnEntryAndRefusedForATrustAnchor(): void
    {
        $root = $this->dir . '/root';

        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($root, $root));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($root, $root));
    }

    /**
     * Equality is decided on the RESOLVED paths, so a link pointing at the
     * boundary is the same answer as the boundary spelled literally -- which is
     * the spelling an attacker actually has, since they commit a link and not a
     * path.
     */
    public function testEqualityIsDecidedAfterResolutionNotOnTheSpelling(): void
    {
        $root = $this->dir . '/root';
        HostFs::symlinkOrSkip($root, $this->dir . '/link-to-root');
        HostFs::symlinkOrSkip('..', $root . '/inner/up');

        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($this->dir . '/link-to-root', $root));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($this->dir . '/link-to-root', $root));

        // `inner/up` resolves to `root`, so it is the boundary, not something
        // inside it -- a string comparison of the unresolved path would have
        // called it contained by both.
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($root . '/inner/up', $root));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($root . '/inner/up', $root));
    }

    /**
     * The trailing separator on both sides, without which the boundary is
     * decorative: `<dir>/rootevil` shares `<dir>/root` as a string prefix.
     */
    public function testASiblingSharingTheBoundarysNamePrefixIsNotContained(): void
    {
        mkdir($this->dir . '/rootevil', 0o700, true);

        $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($this->dir . '/rootevil', $this->dir . '/root'));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($this->dir . '/rootevil', $this->dir . '/root'));
    }

    /**
     * A boundary of `/` contains every absolute path, and it is the arm the
     * `rtrim()` in compare() would otherwise break: `rtrim('/', '/')` is the
     * empty string, so the separator is appended rather than assumed.
     *
     * Reachable in production through `--root /`, which
     * {@see \SugarCraft\Code\Cli\ArgvParser} accepts because `/` is a
     * directory; {@see \SugarCraft\Code\Workflows\WorkflowRegistry} then hands
     * it here as the trust anchor.
     */
    public function testTheFilesystemRootAsBoundaryContainsEveryResolvablePath(): void
    {
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($this->dir . '/root', '/'));
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::below($this->dir . '/root', '/'));

        // ...and is still refused as its own trust anchor, by the same
        // equality rule as any other directory.
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within('/', '/'));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below('/', '/'));
    }

    /**
     * An unresolvable side is refused rather than treated as absent: a dangling
     * link is not something to read, and a boundary that does not resolve is
     * not a boundary. Both methods, because "false when either side will not
     * resolve" is a claim the class doc-block makes about the pair.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unresolvableSides')]
    public function testAnUnresolvableSideIsRefusedByBothQuestions(bool $danglingPath, bool $missingBoundary): void
    {
        $root = $this->dir . '/root';
        HostFs::symlinkOrSkip($this->dir . '/nothing-here', $root . '/dangling');

        $path = $danglingPath ? $root . '/dangling' : $root . '/inner';
        $boundary = $missingBoundary ? $this->dir . '/no-such-dir' : $root;

        $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($path, $boundary));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($path, $boundary));
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function unresolvableSides(): array
    {
        return [
            'dangling entry, real boundary' => [true, false],
            'real entry, missing boundary' => [false, true],
            'both unresolvable' => [true, true],
        ];
    }

    /**
     * The empty string is the shape {@see \SugarCraft\Code\Workflows\WorkflowRegistry}'s
     * expandPath() used to produce for `--root /`, and `realpath('')` is the
     * process CWD rather than `false` -- so without compare()'s explicit guard
     * an empty boundary anchors containment at `getcwd()` and an empty path is
     * judged as `getcwd()`. Asserted from a CWD deliberately set to an ancestor
     * of the fixture, which is the arrangement under which the CWD fallback
     * would answer TRUE and so the only one that can tell the guard apart from
     * the fallback happening to disagree.
     */
    public function testTheEmptyStringIsNeverABoundaryAndNeverAContainedPath(): void
    {
        $root = $this->dir . '/root';
        $originalCwd = getcwd();
        $this->assertNotFalse($originalCwd);

        // Stand INSIDE the fixture, one level below $root: that is the one
        // arrangement in which the CWD fallback would answer TRUE for both
        // spellings -- `<cwd>/deeper` is below the CWD, and the CWD is below
        // $root -- so a false here distinguishes the guard from the fallback
        // merely happening to disagree.
        chdir((string) realpath($root . '/inner'));

        try {
            $cwd = (string) getcwd();
            $this->assertTrue(\SugarCraft\Core\Util\PathJail::below($cwd . '/deeper', $cwd));
            $this->assertTrue(\SugarCraft\Core\Util\PathJail::below($cwd, $root));

            $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($cwd . '/deeper', ''));
            $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($cwd . '/deeper', ''));
            $this->assertFalse(\SugarCraft\Core\Util\PathJail::below('', $root));
            $this->assertFalse(\SugarCraft\Core\Util\PathJail::within('', $root));
        } finally {
            chdir($originalCwd);
        }
    }

    /**
     * A NUL byte is refused by answer, not by exception. ContainedPath threw a
     * ValueError here because realpath() does, and the PL-2b owner decision (option
     * a) adopted sugar-core's `false` instead: every call site treats it as
     * outside the boundary, which is the refusal branch it already takes.
     */
    public function testANulByteIsOutsideTheBoundaryByAnswerNotByException(): void
    {
        $root = $this->dir . '/root';

        $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($root . "/in\0ner", $root));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($root . "/in\0ner", $root));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($root . '/inner', "$root\0"));
        $this->assertFalse(\SugarCraft\Core\Util\PathJail::below($root . '/inner', "$root\0"));
    }

    /**
     * THE THIRD LIMIT, executable. `PathJail` documents its TOCTOU window
     * and its unresolvable-path behaviour; the hard link was the one bound not
     * written beside them, and a limit stated only in prose is a limit the next
     * reviewer rediscovers.
     *
     * Both questions answer TRUE for a hard link inside the boundary to a file
     * outside it, and reading it returns the outside file's bytes. That is
     * `realpath()` behaving correctly rather than failing: a hard link is not a
     * reference to another path, it is a second name for the same inode, and
     * there is no "original" to resolve to.
     *
     * OUT OF SCOPE, and since E40 the class doc-block says so on two grounds
     * rather than inherited: a CLONE cannot deliver a hard link (git can neither
     * represent nor commit one), which decides every clone-reading caller; and
     * the one caller whose writer set is NOT just a clone — Bootstrap's
     * `.mcp.json` grant, reachable by co-resident writers and prior-session
     * `Write`/`Bash` — gains nothing from a link, because the same actor can
     * write the config bytes in place, and the trust gate, not containment, is
     * what stops servers starting. Asserted as the CURRENT answer, not as a
     * desirable one — if that calculus changes, this is the assertion that will
     * have to move, and it will say so by failing.
     */
    public function testAHardLinkIsNotSeenByEitherQuestion(): void
    {
        $root = $this->dir . '/root';
        file_put_contents($this->dir . '/outside/secret.txt', "HARD-LINK-BYTES\n");

        if (!@link($this->dir . '/outside/secret.txt', $root . '/hard.txt')) {
            $this->markTestSkipped('this filesystem does not support hard links');
        }

        $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($root . '/hard.txt', $root));
        $this->assertTrue(\SugarCraft\Core\Util\PathJail::below($root . '/hard.txt', $root));
        $this->assertSame(
            fileinode($this->dir . '/outside/secret.txt'),
            fileinode($root . '/hard.txt'),
            'one inode, two names — which is why there is nothing for realpath() to resolve',
        );
        $this->assertSame("HARD-LINK-BYTES\n", file_get_contents($root . '/hard.txt'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        // is_link() BEFORE is_dir(): a link to a directory satisfies both, and
        // recursing through it would delete the target's contents rather than
        // the link -- these fixtures deliberately contain links to their own
        // ancestors, so that recursion does not terminate either.
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                unlink($path);
                continue;
            }

            $this->removeDirectory($path);
        }

        rmdir($dir);
    }
}
