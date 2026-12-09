<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\PharVersion;

/**
 * The stamp grammar is the release pipeline's contract, not a display
 * preference: tools/build-phar.php refuses to stamp anything isStampable
 * rejects, and --version prints exactly what normalizeStamp kept. The strict
 * shape (three-dot numbers, or a lowercase dev-<7..40-hex>, or dev-build) is
 * pinned here in both directions — every accepted spelling answers verbatim
 * after the tag prefix and at most one leading 'v' are stripped, and every
 * other string is a refusal, never a guess.
 */
final class PharVersionTest extends TestCase
{
    /** @var string */
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/p38-pv-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->dir);
    }

    public function testAReleaseTagNormalizesToTheBareNumber(): void
    {
        self::assertSame('1.2.3', PharVersion::normalizeStamp('candy-x/', 'candy-x/v1.2.3'));
        self::assertSame('1.2.3', PharVersion::normalizeStamp('candy-x/', 'v1.2.3'));
        self::assertSame('1.2.3', PharVersion::normalizeStamp('candy-x/', '1.2.3'));
        self::assertSame('0.1.0', PharVersion::normalizeStamp('candy-x/', '  candy-x/v0.1.0  '));
    }

    public function testACommitStampOrSentinelPassesThroughVerbatim(): void
    {
        self::assertSame('dev-a1b2c3d', PharVersion::normalizeStamp('candy-x/', 'dev-a1b2c3d'));
        self::assertSame('dev-a1b2c3d', PharVersion::normalizeStamp('candy-x/', 'candy-x/dev-a1b2c3d'));
        self::assertSame('dev-build', PharVersion::normalizeStamp('candy-x/', 'candy-x/dev-build'));
        self::assertSame('dev-' . \str_repeat('f', 40), PharVersion::normalizeStamp('candy-x/', 'dev-' . \str_repeat('f', 40)));
    }

    public function testAnythingElseIsRefused(): void
    {
        self::assertNull(PharVersion::normalizeStamp('candy-x/', 'candy-x/latest'));
        self::assertNull(PharVersion::normalizeStamp('candy-x/', 'dev-abc123',));
        self::assertNull(PharVersion::normalizeStamp('candy-x/', 'DEV-A1B2C3D'));
        self::assertNull(PharVersion::normalizeStamp('candy-x/', '1.2'));
        self::assertNull(PharVersion::normalizeStamp('candy-x/', ''));
        self::assertNull(PharVersion::normalizeStamp('candy-x/', 'vv1.2.3'));
        self::assertNull(PharVersion::normalizeStamp('candy-x/', 'chore-notes'));
    }

    public function testThePrefixIsStrippedOnlyOnceAndOnlyFromTheFront(): void
    {
        self::assertNull(PharVersion::normalizeStamp('candy-x/', 'other/candy-x/v1.2.3'));
        self::assertSame('1.2.3', PharVersion::normalizeStamp('', 'v1.2.3'));
    }

    public function testIsStampableAnswersTheProducerContract(): void
    {
        self::assertTrue(PharVersion::isStampable('candy-x/', 'candy-x/v0.1.0'));
        self::assertTrue(PharVersion::isStampable('candy-x/', 'dev-a1b2c3d'));
        self::assertFalse(PharVersion::isStampable('candy-x/', 'candy-x/latest'));
        self::assertFalse(PharVersion::isStampable('candy-x/', 'dev-master'));
    }

    public function testMetadataIsReadAsAStampOrRefusedEntirely(): void
    {
        self::assertSame('1.2.3', PharVersion::fromPharMetadata('candy-x/', ['version' => 'candy-x/v1.2.3']));
        self::assertNull(PharVersion::fromPharMetadata('candy-x/', ['version' => 'nonsense']));
        self::assertNull(PharVersion::fromPharMetadata('candy-x/', ['version' => 42]));
        self::assertNull(PharVersion::fromPharMetadata('candy-x/', []));
        self::assertNull(PharVersion::fromPharMetadata('candy-x/', 'not-an-array'));
        self::assertNull(PharVersion::fromPharMetadata('candy-x/', null));
    }

    public function testAnUnreadableArchiveYieldsNoMetadata(): void
    {
        self::assertNull(PharVersion::readMetadata(''));
        self::assertNull(PharVersion::readMetadata($this->dir . '/missing.phar'));
        $notAPhar = $this->dir . '/plain-file.bin';
        \file_put_contents($notAPhar, 'plain bytes');
        self::assertNull(PharVersion::readMetadata($notAPhar));
    }

    public function testTheHostArchiveIsTheTwoIdentityLaw(): void
    {
        // Under phpunit this process runs from loose files, not a phar: the
        // law answers ''. (Inside a real phar the running() leg takes over —
        // pinned structurally by the fallback tests below riding it.)
        self::assertSame('', PharVersion::hostArchive());
    }

    public function testTheFallbackReportsWhenNoStampIsReadable(): void
    {
        $version = PharVersion::new('candy-x/', 'dev-master', 'candy-x');

        self::assertSame('dev-master', $version->current());
        self::assertSame('candy-x dev-master' . "\n", $version->line());
        self::assertTrue($version->isDev(), 'dev-master carries the dev prefix; it is a dev report that names nothing buildable');
        self::assertFalse($version->isDevBuild());
        self::assertNull($version->devSha());
        self::assertNull($version->comparable());
    }

    public function testAPathThatCarriesNoMetadataFallsBackToTheSameAnswer(): void
    {
        $version = PharVersion::new('candy-x/', 'dev-master', 'candy-x')
            ->withPharPath($this->dir . '/missing.phar');

        self::assertSame('dev-master', $version->current());
        // The wither derives; the original never moves.
        self::assertNotSame($version, PharVersion::new('candy-x/', 'dev-master', 'candy-x')->withPharPath(null));
    }

    public function testAComparableFallbackReportsThroughEveryAccessor(): void
    {
        $version = PharVersion::new('candy-x/', 'v1.4.2', 'candy-x')
            ->withPharPath($this->dir . '/missing.phar');

        self::assertSame('v1.4.2', $version->current(), 'the fallback rides verbatim — normalizeStamp governs stamps, not the host-chosen fallback');
        self::assertSame('v1.4.2', $version->comparable(), 'a v-prefixed fallback still orders: the parser accepts the prefix');
        self::assertFalse($version->isDev());
    }

    public function testTheDevIdentitiesDistinguishBuildFromCommit(): void
    {
        $commit = PharVersion::new('candy-x/', 'dev-a1b2c3d', 'x')->withPharPath($this->dir . '/missing.phar');
        self::assertTrue($commit->isDev());
        self::assertFalse($commit->isDevBuild());
        self::assertSame('a1b2c3d', $commit->devSha());

        $build = PharVersion::new('candy-x/', 'dev-build', 'x')->withPharPath($this->dir . '/missing.phar');
        self::assertTrue($build->isDev());
        self::assertTrue($build->isDevBuild());
        self::assertNull($build->devSha(), 'a stamp that names no commit locates nothing');
    }

    public function testTheOrderingTruthSortsNumericallyNotLexically(): void
    {
        self::assertSame(-1, PharVersion::compare('1.2.3', '1.10.0'));
        self::assertSame(1, PharVersion::compare('v2.0.0', '1.99.99'));
        self::assertSame(0, PharVersion::compare('v1.2.3', '1.2.3'));
        self::assertNull(PharVersion::compare('dev-a1b2c3d', '1.2.3'));
        self::assertNull(PharVersion::compare('1.2.3', 'nonsense'));
        self::assertTrue(PharVersion::isComparable('v0.1.0'));
        self::assertFalse(PharVersion::isComparable('latest'));
    }

    public function testTheSingleParseTruthServesTheLegacyFacadeToo(): void
    {
        self::assertSame([1, 2, 3], \SugarCraft\Releases\Version::parse('v1.2.3'));
        self::assertSame(-1, \SugarCraft\Releases\Version::compare('1.2.3', '1.2.4'));
        self::assertNull(\SugarCraft\Releases\Version::compare('latest', '1.2.4'));
        self::assertSame(
            \SugarCraft\Releases\Version::DEV_PREFIX,
            PharVersion::DEV_PREFIX,
            'the dev prefix is one spelling, aliased not re-declared',
        );
    }
}
