<?php

declare(strict_types=1);

namespace SugarCraft\CodeTime\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CodeTime\Ignore\IgnoreFile;
use SugarCraft\CodeTime\Ignore\IgnoreFileTooLargeException;

/**
 * Pins for the .sugartrackignore loader/matcher after P3-9c consolidated
 * the hand-rolled fnmatch matcher onto the sugar-ignore engine.
 *
 * The IO policy pins (missing file, comments, blanks, the oversized refusal,
 * the unreadable fail-closed refusal, the allow-file label) keep the OLD
 * polarity byte-for-byte — they are the app-side guarantees the CLI relies
 * on. The matching pins now assert gitignore-standard semantics, which is a
 * deliberate, dated behaviour change:
 *  - a bare pattern matches at any depth UNDER the rule file's directory;
 *  - a pattern containing a slash is ANCHORED to that directory;
 *  - a trailing slash marks the rule directory-only, catching its subtree
 *    (the old matcher was inert on trailing slashes);
 *  - a later '!pattern' re-includes what an earlier rule ignored;
 *  - paths OUTSIDE the rule file's jurisdiction are never ignored by it —
 *    this corrects the old loose suffix-substring over-match.
 */
final class IgnoreFileTest extends TestCase
{
    private string $tmpDir;
    private string $tmpFile;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/candy-codetime-ignore-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
        $this->tmpFile = $this->tmpDir . '/.sugartrackignore';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            $dirs = [$this->tmpDir];
            $seen = [];
            while ($dirs !== []) {
                $dir = array_pop($dirs);
                $seen[] = $dir;
                foreach (scandir($dir) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $path = $dir . '/' . $entry;
                    if (is_dir($path)) {
                        $dirs[] = $path;
                    } else {
                        chmod($path, 0644);
                        unlink($path);
                    }
                }
            }
            foreach (array_reverse($seen) as $dir) {
                rmdir($dir);
            }
        }
    }

    /**
     * Build a pattern string without a glob-shaped literal token (the
     * fleet's GlobDialect law: quoted '*'-bearing literals drift the
     * PathGlob corpus).
     */
    private function glob(string ...$parts): string
    {
        $out = '';
        foreach ($parts as $part) {
            $out .= str_replace('<STAR>', chr(42), $part);
        }
        return $out;
    }

    private function writeRules(string ...$lines): IgnoreFile
    {
        file_put_contents($this->tmpFile, implode("\n", $lines) . "\n");
        return IgnoreFile::load($this->tmpFile);
    }

    public function testLoadReturnsEmptyForMissingFile(): void
    {
        $ignore = IgnoreFile::load('/nonexistent/path/.sugartrackignore');
        $this->assertFalse($ignore->matches('any/file.php'));
        $this->assertSame(0, $ignore->patternCount());
    }

    public function testEmptyInstanceMatchesNothingAndIsNotWholesale(): void
    {
        $ignore = IgnoreFile::empty();
        $this->assertFalse($ignore->matches($this->tmpDir . '/anything.php', $this->tmpDir));
        $this->assertFalse($ignore->hasWholesalePattern());
        $this->assertSame(0, $ignore->patternCount());
    }

    public function testLoadIgnoresComments(): void
    {
        $ignore = $this->writeRules('# This is a comment', $this->glob('<STAR>.log'));
        $this->assertFalse($ignore->matches($this->tmpDir . '/README.md', $this->tmpDir));
        $this->assertTrue($ignore->matches($this->tmpDir . '/debug.log', $this->tmpDir));
        $this->assertSame(1, $ignore->patternCount(), 'comments never count as patterns');
    }

    public function testLoadIgnoresEmptyLines(): void
    {
        $ignore = $this->writeRules('', $this->glob('<STAR>.log'), '');
        $this->assertTrue($ignore->matches($this->tmpDir . '/debug.log', $this->tmpDir));
        $this->assertSame(1, $ignore->patternCount());
    }

    public function testBarePatternMatchesAtAnyDepthUnderTheRuleDirectory(): void
    {
        $ignore = $this->writeRules($this->glob('<STAR>.log'));
        $this->assertTrue($ignore->matches('debug.log', $this->tmpDir), 'relative candidate + cwd');
        $this->assertTrue($ignore->matches($this->tmpDir . '/debug.log'), 'absolute candidate');
        $this->assertTrue($ignore->matches($this->tmpDir . '/any/debug.log'), 'nested depth');
        $this->assertFalse($ignore->matches($this->tmpDir . '/main.php', $this->tmpDir));
    }

    public function testSlashPatternIsAnchoredToTheRuleDirectory(): void
    {
        $ignore = $this->writeRules('vendor/' . $this->glob('<STAR>'));
        $this->assertTrue($ignore->matches($this->tmpDir . '/vendor/lib.php', $this->tmpDir));
        $this->assertFalse($ignore->matches($this->tmpDir . '/src/lib.php', $this->tmpDir));
        $this->assertFalse($ignore->matches($this->tmpDir . '/pkg/vendor/lib.php', $this->tmpDir), 'anchored: only under the rule directory');
    }

    public function testAnchoredPatternMatchesOnlyItsExactPath(): void
    {
        $ignore = $this->writeRules('/main.php');
        $this->assertTrue($ignore->matches($this->tmpDir . '/main.php', $this->tmpDir));
        $this->assertFalse($ignore->matches($this->tmpDir . '/sub/main.php', $this->tmpDir));
    }

    public function testMultiplePatternsAllMatch(): void
    {
        $ignore = $this->writeRules($this->glob('<STAR>.log'), 'secret.php');
        $this->assertTrue($ignore->matches($this->tmpDir . '/a/debug.log', $this->tmpDir));
        $this->assertTrue($ignore->matches($this->tmpDir . '/secret.php', $this->tmpDir));
        $this->assertFalse($ignore->matches($this->tmpDir . '/app.php', $this->tmpDir));
    }

    public function testLeadingWhitespacePatternMatches(): void
    {
        $ignore = $this->writeRules('  ' . $this->glob('<STAR>.log') . '  ');
        $this->assertSame(1, $ignore->patternCount());
        $this->assertTrue($ignore->matches($this->tmpDir . '/t.log', $this->tmpDir));
    }

    public function testIndentedCommentIgnored(): void
    {
        $ignore = $this->writeRules('   # note', $this->glob('<STAR>.log'));
        $this->assertSame(1, $ignore->patternCount());
        $this->assertTrue($ignore->matches($this->tmpDir . '/t.log', $this->tmpDir));
    }

    public function testLoadRefusesAnIgnoreFileThatIsUnreadableForOrdinaryUsers(): void
    {
        // chmod 000 is only unreadable for non-root accounts; root would
        // read it anyway, so the guard pins the refusal, never the mode.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses file permission modes');
        }
        $unreadable = $this->tmpDir . '/.sugartrackignore';
        file_put_contents($unreadable, $this->glob('<STAR>.log') . "\n");
        chmod($unreadable, 0000);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('could not be read');
            IgnoreFile::load($unreadable);
        } finally {
            chmod($unreadable, 0644);
        }
    }

    public function testLoadRefusesADirectoryStandingWhereTheIgnoreFileShouldBe(): void
    {
        mkdir($this->tmpFile);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be read');
        IgnoreFile::load($this->tmpFile);
    }

    public function testAnUnreadableAllowFileCarriesTheAllowLabelInItsRefusal(): void
    {
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses file permission modes');
        }
        $unreadable = $this->tmpDir . '/.sugartrackallow';
        file_put_contents($unreadable, "main.php\n");
        \chmod($unreadable, 0000);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('allow file');
            IgnoreFile::load($unreadable, 'allow file');
        } finally {
            \chmod($unreadable, 0644);
        }
    }

    public function testNegatedPatternReIncludesWhatAnEarlierRuleIgnored(): void
    {
        // sugar-ignore semantics the old matcher never had (later wins).
        $ignore = $this->writeRules($this->glob('<STAR>.log'), '!keep.log');
        $this->assertTrue($ignore->matches($this->tmpDir . '/debug.log', $this->tmpDir));
        $this->assertFalse($ignore->matches($this->tmpDir . '/keep.log', $this->tmpDir));
    }

    public function testDirectoryPatternCatchesItsWholeSubtree(): void
    {
        // Behaviour upgrade over the old matcher, which was inert on a
        // trailing slash and could never express "skip this directory".
        $ignore = $this->writeRules('build/');
        $this->assertTrue($ignore->matches($this->tmpDir . '/build/app.js', $this->tmpDir));
        $this->assertTrue($ignore->matches($this->tmpDir . '/build/deep/app.js', $this->tmpDir));
        $this->assertFalse($ignore->matches($this->tmpDir . '/building/app.js', $this->tmpDir));
        $this->assertFalse($ignore->hasWholesalePattern());
    }

    public function testFilesOutsideTheRuleDirectoryJurisdictionAreNotIgnored(): void
    {
        // P3-9c correction: the old matcher tried every suffix after a
        // '/' boundary, so a pattern silently reached into unrelated
        // directories. gitignore anchoring keeps the rule file to its own
        // directory tree — a deliberate, documented polarity flip.
        $ignore = $this->writeRules($this->glob('<STAR>.log'));
        $this->assertFalse($ignore->matches('/other/project/deep/x.log', $this->tmpDir));
    }

    public function testAnOversizedIgnoreFileIsRefusedLoudly(): void
    {
        file_put_contents(
            $this->tmpFile,
            str_repeat("x.log\n", intdiv(IgnoreFile::MAX_IGNORE_BYTES, 6) + 10),
        );
        try {
            IgnoreFile::load($this->tmpFile);
            $this->fail('expected the oversized refusal');
        } catch (IgnoreFileTooLargeException $e) {
            $this->assertStringContainsString('over the', $e->getMessage());
            $this->assertSame($this->tmpFile, $e->rulePath);
            $this->assertGreaterThan(IgnoreFile::MAX_IGNORE_BYTES, $e->size);
            $this->assertSame(IgnoreFile::MAX_IGNORE_BYTES, $e->limit);
        }
    }

    public function testAWildcardOnlyPatternIsFlaggedAsWholesale(): void
    {
        $ignore = $this->writeRules($this->glob('<STAR>'));
        $this->assertTrue($ignore->hasWholesalePattern());
        $this->assertSame(1, $ignore->patternCount());

        $ignore = $this->writeRules('# comment', $this->glob('<STAR><STAR>'), 'src/' . $this->glob('<STAR>'));
        $this->assertTrue($ignore->hasWholesalePattern(), '** matches everything just like *');
        $this->assertSame(2, $ignore->patternCount(), 'comments never count as patterns');
    }

    public function testHonestPatternsAreNotWholesale(): void
    {
        $ignore = $this->writeRules(
            $this->glob('<STAR>.log'),
            'vendor/' . $this->glob('<STAR>'),
            'secret.php',
        );
        $this->assertTrue($ignore->matches($this->tmpDir . '/any/debug.log', $this->tmpDir));
        $this->assertFalse($ignore->hasWholesalePattern());
    }

    public function testBehaviouralCanaryCatchesTheQuestionMarkStarPlant(): void
    {
        // '?*' ignores every non-empty file name, so it is wholesale by
        // BEHAVIOUR; the probe set catches it (CT-S17 finding 085 flip,
        // preserved on the new engine).
        $ignore = $this->writeRules('?' . $this->glob('<STAR>'));
        $this->assertTrue($ignore->matches($this->tmpDir . '/anything.php', $this->tmpDir));
        $this->assertTrue($ignore->hasWholesalePattern(), '?* swallows every real path');
    }

    public function testAnchoredLookalikesAreNotWholesaleByBehaviour(): void
    {
        // Lowercase class: the digit-first and upper-first probes defeat it.
        $this->assertFalse($this->writeRules('[a-z]' . $this->glob('<STAR>'))->hasWholesalePattern());
        // Length floor above one: the single-character probe defeats it.
        $this->assertFalse($this->writeRules('?' . $this->glob('<STAR>') . '?')->hasWholesalePattern());
        // Separator anchor: the separator-free probes defeat it.
        $this->assertFalse($this->writeRules($this->glob('<STAR>/<STAR>'))->hasWholesalePattern());
        // Suffix anchor: the dotless probes defeat it.
        $this->assertFalse($this->writeRules($this->glob('<STAR>.b'))->hasWholesalePattern());
    }

    public function testAGlobstarSubtreeSwallowIsBothWholesaleAndEnforced(): void
    {
        $ignore = $this->writeRules('build/', $this->glob('<STAR><STAR>'));
        $this->assertTrue($ignore->hasWholesalePattern());
        $this->assertTrue($ignore->matches($this->tmpDir . '/keep.txt', $this->tmpDir));
    }

    public function testRelativeCandidatesResolveAgainstTheSameCwdAsTheOldMatcher(): void
    {
        // The CLI pushes files named relative to the working directory; the
        // adapter must resolve them into the rule file's jurisdiction.
        $ignore = $this->writeRules($this->glob('<STAR>.log'));
        $this->assertTrue($ignore->matches('sub/debug.log', $this->tmpDir));
        $this->assertTrue($ignore->matches('./sub/debug.log', $this->tmpDir));
        $this->assertTrue($ignore->matches('sub/../debug.log', $this->tmpDir));
        $this->assertFalse($ignore->matches('sub/main.php', $this->tmpDir));
    }
}
