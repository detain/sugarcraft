<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Animation\AnsiArt;
use SugarCraft\Animation\ArtLibrary;
use SugarCraft\Animation\LibraryEntry;

final class ArtLibraryTest extends TestCase
{
    private const STATIC_ART = "\x1b[31mAB\x1b[0m\n";

    private const ANIM_ART = "\x1b[?25l\x1b[32mA\x1b[0m\n\x1b[1A\r\x1b[33mB\x1b[0m\n\x1b[?25h";

    /** Distinct glyph ('D') so cascade leg picks are observable, same 2x1 shape. */
    private const DELTA_256_ART = "\x1b[35mD2\x1b[0m\n";

    private string $dir;

    /** @var list<string> extra temp dirs created per-test, removed in tearDown */
    private array $extraDirs = [];

    private function makeDir(array $matrix): string
    {
        $dir = sys_get_temp_dir() . '/artlib-' . uniqid('t', true);
        mkdir($dir, 0o700);
        foreach ($matrix as $name => $bytes) {
            file_put_contents($dir . '/' . $name, $bytes);
        }
        $this->extraDirs[] = $dir;

        return $dir;
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/artlib-' . uniqid('t', true);
        mkdir($this->dir, 0o700);
        $matrix = [
            'logo-alpha-tc-2x1.ansi' => self::STATIC_ART,
            'logo-alpha-anim-tc-2x1.ansi' => self::ANIM_ART,
            'logo-alpha-16-2x1.ansi' => self::STATIC_ART,
            'logo-beta-256-2x1.ansi' => self::STATIC_ART,
            'logo-gamma-anim-tc-2x1.ansi' => self::ANIM_ART,
            'logo-delta-16-2x1.ansi' => self::STATIC_ART,
            'logo-delta-256-2x1.ansi' => self::DELTA_256_ART,
            'logo-epsilon-anim-256-2x1.ansi' => self::ANIM_ART,
            'logo-epsilon-16-2x1.ansi' => self::STATIC_ART,
            'logo-dwarf-skinny-tc-2x1.ansi' => self::STATIC_ART,
            // unparsable names must be skipped silently:
            'notalogo-anim-tc-2x2.ansi' => self::STATIC_ART,
            'logo-baddepth-xterm-2x1.ansi' => self::STATIC_ART,
            'logo-nodims-tc.ansi' => self::STATIC_ART,
            'notes.txt' => 'ignore me',
        ];
        foreach ($matrix as $name => $bytes) {
            file_put_contents($this->dir . '/' . $name, $bytes);
        }
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, ...$this->extraDirs] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testFromDirIndexesMatchingNamesAndSkipsJunk(): void
    {
        $library = ArtLibrary::fromDir($this->dir);
        $entries = $library->entries();

        self::assertCount(9, $entries, 'alpha x3, beta, gamma, delta x2, epsilon x2; skinny excluded, junk skipped');
        foreach ($entries as $entry) {
            self::assertFileExists($entry->path);
            self::assertContains($entry->depth, ['16', '256', 'tc']);
            self::assertSame(2, $entry->width);
            self::assertSame(1, $entry->height);
        }
    }

    public function testSkinnyExcludedByDefaultIncludedOnRequest(): void
    {
        self::assertNotContains('dwarf', ArtLibrary::fromDir($this->dir)->slugs());
        self::assertContains('dwarf', ArtLibrary::fromDir($this->dir, true)->slugs());
    }

    public function testSlugsAreSortedUniqueWithoutVariantSuffixes(): void
    {
        self::assertSame(
            ['alpha', 'beta', 'delta', 'epsilon', 'gamma'],
            ArtLibrary::fromDir($this->dir)->slugs(),
            'anim/static variants group under the bare design slug',
        );
    }

    public function testSkinnyAndAnimSuffixNormalisationKeepsDimensions(): void
    {
        $library = ArtLibrary::fromDir($this->dir, true);
        $byPath = [];
        foreach ($library->entries() as $entry) {
            $byPath[basename($entry->path)] = $entry;
        }
        self::assertSame('dwarf', $byPath['logo-dwarf-skinny-tc-2x1.ansi']->slug);
        self::assertTrue($byPath['logo-dwarf-skinny-tc-2x1.ansi']->skinny, 'skinny axis carried on the entry');
        self::assertFalse($byPath['logo-gamma-anim-tc-2x1.ansi']->skinny);
        self::assertFalse($byPath['logo-dwarf-skinny-tc-2x1.ansi']->animated);
        self::assertTrue($byPath['logo-gamma-anim-tc-2x1.ansi']->animated);
    }

    public function testFromDirMissingDirectoryThrows(): void
    {
        $this->expectException(RuntimeException::class);
        ArtLibrary::fromDir($this->dir . '-nope');
    }

    public function testCascadePrefersAnimationAtExactDepth(): void
    {
        $library = ArtLibrary::fromDir($this->dir);
        $art = $library->pick('alpha', 'tc');
        self::assertInstanceOf(AnsiArt::class, $art);
        self::assertTrue($art->isAnimated(), 'anim@tc beats static@tc and every other depth');
    }

    public function testCascadeStaticFirstWhenAnimationNotPreferred(): void
    {
        $art = ArtLibrary::fromDir($this->dir)->pick('alpha', 'tc', false);
        self::assertNotNull($art);
        self::assertFalse($art->isAnimated());
    }

    public function testCascadeFallsToNearestOtherDepthAnimationBeforeOtherKind(): void
    {
        $library = ArtLibrary::fromDir($this->dir);

        // epsilon has only anim@256 and static@16: at tc the ANIM cascade leg
        // must win over the STATIC leg regardless of depth adjacency.
        $preferAnim = $library->pick('epsilon', 'tc', true);
        self::assertNotNull($preferAnim);
        self::assertTrue($preferAnim->isAnimated(), 'anim@256 chosen over static@16');

        $preferStatic = $library->pick('epsilon', 'tc', false);
        self::assertNotNull($preferStatic);
        self::assertFalse($preferStatic->isAnimated(), 'static@16 chosen when animation de-prioritised');
    }

    public function testCascadeDepthOnlySlugAndDepthOrder(): void
    {
        $library = ArtLibrary::fromDir($this->dir);

        // gamma is anim-only at tc; asking for 16 must still resolve it.
        $art = $library->pick('gamma', '16');
        self::assertNotNull($art, 'anim-only slug resolves at every depth via cascade');
        self::assertTrue($art->isAnimated());

        // beta is static-only at 256.
        self::assertNotNull($library->pick('beta', '16'));

        // delta is static at 256 AND 16 (genuinely multi-candidate): requesting
        // tc must walk the fallback adjacent-first and land on 256, never jump
        // two rungs to 16. Reversing the tc cascade leg to [16, 256] reddens.
        $delta = $library->pick('delta', 'tc');
        self::assertNotNull($delta);
        self::assertFalse($delta->isAnimated());
        self::assertSame('D', $delta->frameCells(0)[0][0]->glyph, 'adjacent 256 rung wins over distant 16');
    }

    public function testDepthCascadeIsAdjacentFirstFromEveryRung(): void
    {
        // theta: static at tc ('T' glyph) and 16 ('O' glyph), none at 256.
        // iota: static at tc ('I') and 256 ('N'), none at 16.
        // mu: static at 256 ('R') and 16 ('P'), none at tc.
        $dir = $this->makeDir([
            'logo-theta-tc-2x1.ansi' => "\x1b[31mTT\x1b[0m\n",
            'logo-theta-16-2x1.ansi' => "\x1b[32mOO\x1b[0m\n",
            'logo-iota-tc-2x1.ansi' => "\x1b[33mII\x1b[0m\n",
            'logo-iota-256-2x1.ansi' => "\x1b[34mNN\x1b[0m\n",
            'logo-mu-256-2x1.ansi' => "\x1b[36mRR\x1b[0m\n",
            'logo-mu-16-2x1.ansi' => "\x1b[90mPP\x1b[0m\n",
        ]);
        $library = ArtLibrary::fromDir($dir);

        // From 256 the richer neighbour comes first: theta -> tc, not 16.
        self::assertSame('T', self::glyph($library->pick('theta', '256')), '256 cascade prefers tc over 16');
        // From 16 the ADJACENT rung comes first: iota -> 256, never jump to tc
        // (this is the leg the old fixed tc,256,16 order got wrong for 16).
        self::assertSame('N', self::glyph($library->pick('iota', '16')), '16 cascade prefers 256 over tc');
        // From tc adjacent-first: mu -> 256, never jump two rungs to 16.
        self::assertSame('R', self::glyph($library->pick('mu', 'tc')), 'tc cascade prefers 256 over 16');
    }

    public function testSkinnyAndWideVariantsNeverCollide(): void
    {
        $dir = $this->makeDir([
            'logo-zeta-tc-2x1.ansi' => "\x1b[31mWW\x1b[0m\n",            // wide static@tc
            'logo-zeta-skinny-tc-2x1.ansi' => "\x1b[32mSS\x1b[0m\n",     // skinny static@tc — same slot!
            'logo-eta-skinny-16-2x1.ansi' => "\x1b[33mEE\x1b[0m\n",      // skinny-only slug
            'logo-kappa-16-2x1.ansi' => "\x1b[34mKK\x1b[0m\n",           // wide@16 only...
            'logo-kappa-skinny-tc-2x1.ansi' => "\x1b[35mJJ\x1b[0m\n",    // ...plus skinny@tc exact
        ]);

        // Without skinny: the wide entry stands alone, nothing overwritten.
        $wide = ArtLibrary::fromDir($dir);
        self::assertCount(2, $wide->entries());
        self::assertSame('W', self::glyph($wide->pick('zeta', 'tc')));
        self::assertNull($wide->pick('eta', '16'), 'skinny-only slug is invisible when excluded');

        // With skinny: both forms coexist; pick prefers the NON-skinny axis and
        // the depth cascade never crosses into skinny art (kappa@tc resolves to
        // the wide 16 render, not the exact-depth skinny 'J').
        $both = ArtLibrary::fromDir($dir, true);
        self::assertCount(5, $both->entries());
        self::assertSame('W', self::glyph($both->pick('zeta', 'tc')), 'wide wins over skinny in the same slot');
        self::assertSame('E', self::glyph($both->pick('eta', '16')), 'skinny-only slug still resolves');
        self::assertSame('K', self::glyph($both->pick('kappa', 'tc')), 'wide axis is exhausted before skinny');
    }

    private static function glyph(?AnsiArt $art): string
    {
        self::assertNotNull($art, 'cascade must resolve the fixture slug');

        return $art->frameCells(0)[0][0]->glyph;
    }

    public function testPickUnknownSlugReturnsNull(): void
    {
        self::assertNull(ArtLibrary::fromDir($this->dir)->pick('ghost', 'tc'));
    }

    public function testPickUnknownDepthTagThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ArtLibrary::fromDir($this->dir)->pick('alpha', 'xterm');
    }

    public function testParsedArtIsMemoisedPerPath(): void
    {
        $library = ArtLibrary::fromDir($this->dir);
        self::assertSame($library->pick('delta', '16'), $library->pick('delta', '16'), 'process-lifetime parse cache');
    }

    public function testProfileTagMapping(): void
    {
        self::assertSame('tc', ArtLibrary::profileTag(ColorProfile::TrueColor));
        self::assertSame('256', ArtLibrary::profileTag(ColorProfile::Ansi256));
        self::assertSame('16', ArtLibrary::profileTag(ColorProfile::Ansi));
        self::assertSame('16', ArtLibrary::profileTag(ColorProfile::Ascii));
        self::assertSame('16', ArtLibrary::profileTag(ColorProfile::NoTty));
    }

    public function testManifestMergeEnrichesByKeyedByFilename(): void
    {
        $manifest = $this->dir . '/logos.jsonl';
        file_put_contents($manifest, implode("\n", [
            // the manifest slug quirk: animated rows carry '-anim' in slug — must be ignored
            json_encode(['filename' => 'logo-alpha-anim-tc-2x1.ansi', 'slug' => 'alpha-anim', 'description' => 'Anim alpha row', 'tags' => ['anim', 'tc']]),
            'this line is not json',
            json_encode(['description' => 'no filename key']),
            json_encode(['filename' => 'logo-dwarf-skinny-tc-2x1.ansi', 'slug' => 'dwarf', 'description' => 'excluded file', 'tags' => []]),
            json_encode(['filename' => 'logo-alpha-tc-2x1.ansi', 'slug' => 'alpha', 'description' => 'Static row', 'tags' => 'not-a-list']),
        ]));

        $library = ArtLibrary::fromDir($this->dir)->mergeManifest($manifest);

        self::assertSame('Anim alpha row', $library->description('alpha'), 'first matching row wins per slug');
        self::assertSame(['anim', 'tc'], $library->tags('alpha'));
        self::assertSame('', $library->description('dwarf'), 'excluded skinny file is not enriched');
        self::assertSame([], $library->tags('beta'), 'slug with no manifest row stays empty');
    }

    public function testManifestMergeToleratesMissingFile(): void
    {
        $library = ArtLibrary::fromDir($this->dir)->mergeManifest($this->dir . '/absent.jsonl');
        self::assertSame('', $library->description('alpha'));
        self::assertSame([], $library->tags('alpha'));
    }

    /**
     * SA-X2 (audit 032): an oversize manifest is skipped like an absent one —
     * no throw, no partial enrichment (even a valid first row must not land,
     * the whole file was distrusted), and the read itself is capped so
     * tolerance never pays an unbounded slurp.
     */
    public function testOversizedManifestIsSkippedWithoutThrowingOrPoisoning(): void
    {
        $manifest = $this->dir . '/bloated.jsonl';
        $row = json_encode(['filename' => 'logo-alpha-tc-2x1.ansi', 'slug' => 'alpha', 'description' => 'must not land', 'tags' => ['poison']]);
        // 4 MiB gate + 1 witness byte past it.
        file_put_contents($manifest, $row . "\n" . str_repeat('x', 4 * 1024 * 1024 + 1));

        $library = ArtLibrary::fromDir($this->dir)->mergeManifest($manifest);

        self::assertSame('', $library->description('alpha'), 'oversize manifest is tolerated as absent — no row lands');
        self::assertSame([], $library->tags('alpha'));
    }

    /**
     * SA-X2 boundary arm: EXACTLY at the gate is honest input, not oversize
     * padding — the file must still merge.
     */
    public function testManifestExactlyAtTheSizeGateStillMerges(): void
    {
        $manifest = $this->dir . '/at-gate.jsonl';
        $row = json_encode(['filename' => 'logo-alpha-tc-2x1.ansi', 'slug' => 'alpha', 'description' => 'at gate', 'tags' => []]);
        // Row line + one junk line sized so the TOTAL is exactly 4 MiB;
        // trailing junk rows are the pre-existing malformed-row skip, not a
        // size refusal.
        $pad = 4 * 1024 * 1024 - strlen($row) - 2;
        file_put_contents($manifest, $row . "\n" . str_repeat('x', $pad) . "\n");

        $library = ArtLibrary::fromDir($this->dir)->mergeManifest($manifest);

        self::assertSame('at gate', $library->description('alpha'), 'at-cap is accepted; only past-cap skips');
    }

    public function testRandomSlugIsUniformOverCascadeResolvableSlugsViaInjectedRng(): void
    {
        $library = ArtLibrary::fromDir($this->dir);
        $seen = [];
        $library->randomSlug('tc', true, function (int $n) use (&$seen): int {
            $seen[] = $n;
            return 2;
        });
        self::assertSame([5], $seen, 'candidates are the five resolvable slugs');
        self::assertSame('alpha', $library->randomSlug('tc', true, static fn (int $n): int => 0));
        self::assertSame('delta', $library->randomSlug('tc', true, static fn (int $n): int => 2));
        self::assertSame('gamma', $library->randomSlug('tc', true, static fn (int $n): int => $n - 1));
    }

    public function testRandomSlugRejectsOutOfRangeRngResult(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ArtLibrary::fromDir($this->dir)->randomSlug('tc', true, static fn (int $n): int => $n);
    }

    public function testRandomSlugUnknownDepthTagThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ArtLibrary::fromDir($this->dir)->randomSlug('rainbow');
    }

    public function testPickRandomReturnsArtForChosenSlug(): void
    {
        $art = ArtLibrary::fromDir($this->dir)->pickRandom('tc', true, static fn (int $n): int => 4);
        self::assertInstanceOf(AnsiArt::class, $art);
        self::assertTrue($art->isAnimated(), 'index 4 of the sorted candidates is gamma, anim-only at tc');
    }

    public function testEmptyLibraryYieldsNothing(): void
    {
        $empty = sys_get_temp_dir() . '/artlib-empty-' . uniqid('t', true);
        mkdir($empty, 0o700);
        try {
            $library = ArtLibrary::fromDir($empty);
            self::assertSame([], $library->slugs());
            self::assertNull($library->pickRandom('tc'));
            self::assertNull($library->randomSlug('tc'));
            self::assertNull($library->pick('anything', '16'));
        } finally {
            @rmdir($empty);
        }
    }

    public function testDefaultRngStaysInCandidateRange(): void
    {
        $library = ArtLibrary::fromDir($this->dir);
        $slugs = $library->slugs();
        for ($i = 0; $i < 30; $i++) {
            self::assertContains($library->randomSlug('tc'), $slugs);
        }
    }


    // ---- sa-S26: clone-mint manifest, LibraryEntry VO, size door, miss polarity ----

    /** One-cell art carrying `$glyph`, so a cascade leg is observable. */
    private static function oneCell(string $glyph): string
    {
        return "\x1b[31m{$glyph}\x1b[0m\n";
    }

    /**
     * sugar-animation-048: the manifest door is a mint, not a mutation.
     * `mergeManifest()` returned the receiver it had just changed, so
     * `$b = $a->mergeManifest($m)` aliased `$a`; the clone-mint leaves the
     * original's enrichment empty and hands back a distinct object.
     */
    public function testWithManifestMintsACopyAndLeavesTheOriginalUntouched(): void
    {
        $manifest = $this->dir . '/logos.jsonl';
        file_put_contents($manifest, json_encode([
            'filename' => 'logo-alpha-tc-2x1.ansi',
            'slug' => 'alpha',
            'description' => 'Minted row',
            'tags' => ['mint'],
        ]));

        $original = ArtLibrary::fromDir($this->dir);
        $minted = $original->withManifest($manifest);

        self::assertNotSame($original, $minted, 'withManifest is a mint, not the receiver');
        self::assertSame('', $original->description('alpha'), 'the original never saw the enrichment');
        self::assertSame([], $original->tags('alpha'));
        self::assertSame('Minted row', $minted->description('alpha'));
        self::assertSame(['mint'], $minted->tags('alpha'));
        self::assertSame($original->slugs(), $minted->slugs(), 'the catalog itself is carried across');
    }

    /**
     * sugar-animation-048: the `@deprecated` alias stays byte-equivalent in
     * both of its promises while it is live — it still mutates and returns
     * the receiver (the shape candy-top pins), and it still reaches exactly
     * the same state `withManifest()` reaches. The two doors are welded
     * together here so the alias cannot drift out from under its removal
     * notice.
     */
    public function testDeprecatedMergeManifestAliasStaysEquivalentToWithManifest(): void
    {
        $manifest = $this->dir . '/logos.jsonl';
        file_put_contents($manifest, implode("\n", [
            json_encode(['filename' => 'logo-alpha-anim-tc-2x1.ansi', 'slug' => 'alpha-anim', 'description' => 'Anim row', 'tags' => ['anim']]),
            'not json at all',
            json_encode(['filename' => 'logo-beta-256-2x1.ansi', 'slug' => 'beta', 'description' => 'Beta row', 'tags' => ['b']]),
        ]));

        $merged = ArtLibrary::fromDir($this->dir)->mergeManifest($manifest);
        $minted = ArtLibrary::fromDir($this->dir)->withManifest($manifest);

        self::assertSame($merged->slugs(), $minted->slugs(), 'same catalog, same slug set');
        foreach ($merged->slugs() as $slug) {
            self::assertSame(
                $merged->description($slug),
                $minted->description($slug),
                "alias equivalence on description('{$slug}')",
            );
            self::assertSame($merged->tags($slug), $minted->tags($slug), "alias equivalence on tags('{$slug}')");
        }

        // The alias's own contract, pinned as the difference the mint removed.
        $base = ArtLibrary::fromDir($this->dir);
        self::assertSame($base, $base->mergeManifest($manifest), 'the alias still returns the receiver it changed');
        self::assertSame('Anim row', $base->description('alpha'), 'and still enriches in place');
    }

    /**
     * The alias's silent no-ops are equivalence too: an absent manifest, an
     * unreadable one and an oversize one must leave BOTH doors on the same
     * untouched state (SA-X2's tolerance contract, now welded across the
     * clone-mint).
     */
    public function testAliasAndMintShareTheSilentNoOpOutcomes(): void
    {
        $bloated = $this->dir . '/bloated.jsonl';
        file_put_contents($bloated, str_repeat('x', 4 * 1024 * 1024 + 1));

        foreach ([$this->dir . '/absent.jsonl', $bloated] as $path) {
            $merged = ArtLibrary::fromDir($this->dir)->mergeManifest($path);
            $minted = ArtLibrary::fromDir($this->dir)->withManifest($path);
            foreach ($merged->slugs() as $slug) {
                self::assertSame($merged->description($slug), $minted->description($slug), "no-op equivalence for {$path}");
                self::assertSame('', $minted->description($slug), 'nothing enriched on the skipped read');
            }
        }
    }

    /**
     * sugar-animation-049: `entries()` hands out `LibraryEntry` values — the
     * raw array-shape leak is gone, and every field the file name encodes is
     * reachable under a name.
     */
    public function testEntriesHandOutLibraryEntryValues(): void
    {
        $entries = ArtLibrary::fromDir($this->dir, true)->entries();
        self::assertNotEmpty($entries);
        foreach ($entries as $entry) {
            self::assertInstanceOf(LibraryEntry::class, $entry);
            $name = basename($entry->path);
            self::assertStringStartsWith('logo-', $name);
            self::assertStringEndsWith(
                '-' . $entry->depth . '-' . $entry->width . 'x' . $entry->height . '.ansi',
                $name,
                'the VO fields are the file name, restated under names'
            );
            self::assertSame(str_contains($name, '-skinny-'), $entry->skinny);
            self::assertSame(str_contains($name, '-anim-'), $entry->animated);
        }
    }

    /**
     * `LibraryEntry::fits()` is the fit door's whole rule, and it is
     * INCLUSIVE on both axes: a variant exactly the size of the box fits.
     * Pinned on the VO so a `<` slip cannot hide inside the cascade.
     */
    public function testLibraryEntryFitsIsInclusiveOnBothAxes(): void
    {
        $entry = LibraryEntry::new('box', '/tmp/box.ansi', 'tc', false, false, 20, 8);

        self::assertTrue($entry->fits(20, 8), 'exact is a fit');
        self::assertTrue($entry->fits(21, 9), 'roomier is a fit');
        self::assertFalse($entry->fits(19, 8), 'one column short is not');
        self::assertFalse($entry->fits(20, 7), 'one row short is not');
        self::assertFalse($entry->fits(0, 0), 'an empty box fits nothing');
        self::assertFalse($entry->fits(-1, 100), 'a negative budget fits nothing');
    }

    /**
     * sugar-animation-049: the size-aware picker's geometry table. The fit
     * door is consulted per rung, so the cascade ORDER is `pick()`'s and only
     * oversized rungs drop out — including across the kind and skinny axes.
     *
     * | box   | expect | why                                             |
     * |-------|--------|-------------------------------------------------|
     * | 60x8  | A      | anim@tc fits: preferred kind, exact depth        |
     * | 60x8* | M      | preferAnimated=false → static@tc                 |
     * | 20x8  | D      | both tc rungs too wide → 256 rung (adjacent)     |
     * | 10x4  | S      | …and 256 too wide → 16 rung                      |
     * | 9x4   | null   | every wide rung too big, skinny axis excluded    |
     * | 5x8†  | K      | skinny axis reached only once the wide one is out|
     *
     * (*) static-preferred; (†) skinny-inclusive catalog.
     */
    public function testPickFittingWalksTheCascadeThroughTheFitDoor(): void
    {
        $dir = $this->makeDir([
            'logo-mega-anim-tc-60x8.ansi' => self::oneCell('A'),
            'logo-mega-tc-60x8.ansi' => self::oneCell('M'),
            'logo-mega-256-20x8.ansi' => self::oneCell('D'),
            'logo-mega-16-10x4.ansi' => self::oneCell('S'),
        ]);

        $lib = ArtLibrary::fromDir($dir);
        self::assertSame('A', self::glyph($lib->pickFitting('mega', 'tc', 60, 8)), 'exact depth, preferred kind');
        self::assertSame('M', self::glyph($lib->pickFitting('mega', 'tc', 60, 8, false)), 'static preferred');
        self::assertSame('D', self::glyph($lib->pickFitting('mega', 'tc', 20, 8)), 'too-wide rung drops to the adjacent depth');
        self::assertSame('S', self::glyph($lib->pickFitting('mega', 'tc', 10, 4)), 'and again to the far depth');
        self::assertNull($lib->pickFitting('mega', 'tc', 9, 4), 'nothing on the wide axis fits');
        self::assertSame('A', self::glyph($lib->pick('mega', 'tc')), 'pick() is untouched by the door: same rung, box ignored');
        self::assertSame('M', self::glyph($lib->pick('mega', 'tc', false)), 'and the static rung it lands on is the one the door saw first');

        // Exact depth still wins when it is the one that fits, even though a
        // bigger rung exists at another depth.
        self::assertSame('S', self::glyph(ArtLibrary::fromDir($dir)->pickFitting('mega', '16', 60, 8)));

        $skinny = $this->makeDir([
            'logo-mega-tc-60x8.ansi' => self::oneCell('M'),
            'logo-mega-skinny-tc-5x8.ansi' => self::oneCell('K'),
        ]);
        self::assertSame('M', self::glyph(ArtLibrary::fromDir($skinny, true)->pickFitting('mega', 'tc', 60, 8)), 'wide wins when both fit');
        self::assertSame('K', self::glyph(ArtLibrary::fromDir($skinny, true)->pickFitting('mega', 'tc', 5, 8)), 'skinny axis is reached only after the wide axis is exhausted');
        self::assertNull(ArtLibrary::fromDir($skinny)->pickFitting('mega', 'tc', 5, 8), 'with skinny excluded, a 5-wide box has nothing to land on');
    }

    /**
     * The fit test reads the dimensions ALREADY IN THE INDEX — the file
     * name's own WxH leg — so a rung that is too small to fit never pays a
     * parse. Pinned by making the file unreadable after indexing: the miss
     * answers null from the index, the hit is the one that reaches disk.
     */
    public function testPickFittingDecidesFromTheIndexBeforeAnyParse(): void
    {
        $dir = $this->makeDir(['logo-gone-tc-40x8.ansi' => self::oneCell('G')]);
        $lib = ArtLibrary::fromDir($dir);
        @unlink($dir . '/logo-gone-tc-40x8.ansi');

        self::assertNull(
            $lib->pickFitting('gone', 'tc', 20, 8),
            'a rung the box cannot hold is dropped from the index, so the vanished file is never opened',
        );

        // The complementary arm: clear the fit door and the same vanished
        // file is reached — and it throws, because the door is not what
        // answers for a missing document.
        try {
            $lib->pickFitting('gone', 'tc', 40, 8);
            self::fail('the parse leg must reach disk once the fit door passes');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('gone', $e->getMessage(), 'the refusal names the artwork, not the box');
        }
    }

    /**
     * sugar-animation-058: every null the family can hand out, pinned by
     * kind. One reason per door, except `pickFitting()`, whose two reasons
     * are separated by the `pick()` tell rather than a reason channel.
     */
    public function testMissPolarityIsOneReasonPerDoor(): void
    {
        $dir = $this->makeDir([
            'logo-here-tc-40x8.ansi' => self::oneCell('H'),
            'logo-here-16-4x2.ansi' => self::oneCell('h'),
        ]);
        $lib = ArtLibrary::fromDir($dir);

        // pick(): null ⟺ unknown slug, and NOTHING else. The depth leg is
        // total, so a known slug resolves at every tag — the miss kind the
        // finding named ("right slug, wrong depth") is not reachable.
        self::assertNull($lib->pick('ghost', 'tc'), 'unknown slug is the one null reason pick() has');
        self::assertNotNull($lib->pick('here', '256'), 'a slug authored only at tc+16 still resolves at 256');
        self::assertNotNull($lib->pick('here', '16'));

        // randomSlug()/pickRandom(): null ⟺ an empty catalog, nothing else.
        $emptyDir = $this->makeDir(['notes.txt' => 'junk only']);
        $empty = ArtLibrary::fromDir($emptyDir);
        self::assertSame([], $empty->slugs());
        self::assertNull($empty->randomSlug('tc'), 'empty catalog is the one null reason randomSlug() has');
        self::assertNull($empty->pickRandom('tc'), 'and pickRandom() inherits it');
        self::assertNull($empty->pick('anything', 'tc'));
        self::assertNull($empty->pickFitting('anything', 'tc', 100, 100));

        // pickFitting(): two reasons, told apart by the pick() tell.
        self::assertNull($lib->pickFitting('ghost', 'tc', 100, 100), 'reason one: no such design');
        self::assertNull($lib->pick('ghost', 'tc'), '…and the tell says so: pick() misses the same slug too');
        self::assertNull($lib->pickFitting('here', 'tc', 3, 1), 'reason two: the design exists, nothing of it fits');
        self::assertNotNull($lib->pick('here', 'tc'), '…and the tell clears it: pick() resolves the slug');

        // The throw channels are not misses: an unknown tag is a caller bug.
        foreach (['pick', 'pickFitting', 'randomSlug', 'pickRandom'] as $door) {
            $this->expectException(InvalidArgumentException::class);
            try {
                match ($door) {
                    'pick' => $lib->pick('here', 'rainbow'),
                    'pickFitting' => $lib->pickFitting('here', 'rainbow', 80, 20),
                    'randomSlug' => $lib->randomSlug('rainbow'),
                    'pickRandom' => $lib->pickRandom('rainbow'),
                };
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('unknown depth tag', $e->getMessage(), "{$door} refuses an unknown tag loudly");
                throw $e;
            }
            self::fail("{$door} accepted an unknown depth tag");
        }
    }

    /**
     * A non-positive budget is a real layout state ("no room for a logo"),
     * answered with the miss rather than a throw — and it misses for every
     * slug that exists, which is what separates it from a caller bug.
     */
    public function testZeroAndNegativeBudgetsAnswerTheMissNotAThrow(): void
    {
        $lib = ArtLibrary::fromDir($this->dir);

        self::assertNull($lib->pickFitting('alpha', 'tc', 0, 0));
        self::assertNull($lib->pickFitting('alpha', 'tc', -5, 100));
        self::assertNull($lib->pickFitting('alpha', 'tc', 100, -5));
        self::assertNotNull($lib->pick('alpha', 'tc'), 'the slug is known; the box simply holds nothing');
    }

    // ---- real candy-top corpus (integration pins, skipped when absent) ----

    private const CORPUS_DIR = __DIR__ . '/../../candy-top/logo';

    public function testRealCorpusIndexesTwentyWideSlugs(): void
    {
        $library = $this->corpusLibrary();
        self::assertGreaterThanOrEqual(20, count($library->slugs()));
        foreach ($library->entries() as $entry) {
            self::assertStringNotContainsString('-skinny-', basename($entry->path));
        }
    }

    public function testRealCorpusWideAnimatedTruecolorFilesAllParseAsAnimated(): void
    {
        $library = $this->corpusLibrary();
        $count = 0;
        foreach ($library->entries() as $entry) {
            if (!$entry->animated || $entry->depth !== 'tc') {
                continue;
            }
            $art = AnsiArt::fromFile($entry->path);
            self::assertGreaterThanOrEqual(2, $art->frameCount(), $entry->path . ' must hold >= 2 frames');
            self::assertTrue($art->isAnimated());
            self::assertSame($entry->height, $art->height(), 'filename height matches row count');
            self::assertSame($entry->width, $art->width(), 'filename width matches max cell count');
            $count++;
        }
        self::assertGreaterThanOrEqual(10, $count, 'the corpus ships many anim-tc files');
    }

    public function testRealCorpusCascadeResolvesEverySlugAtEveryDepth(): void
    {
        $library = $this->corpusLibrary();
        foreach ($library->slugs() as $slug) {
            foreach (['tc', '256', '16'] as $depth) {
                self::assertNotNull(
                    $library->pick($slug, $depth),
                    "slug '{$slug}' must resolve at depth '{$depth}' via cascade",
                );
            }
        }
    }

    public function testRealCorpusManifestMergeEnrichesEverySlug(): void
    {
        $library = $this->corpusLibrary()
            ->mergeManifest(self::CORPUS_DIR . '/logos.jsonl');
        foreach ($library->slugs() as $slug) {
            self::assertNotSame('', $library->description($slug), "manifest should describe '{$slug}'");
        }
    }

    public function testRealCorpusDecoGiltSixteenCarriesInheritedBackgroundOnFgOnlyRuns(): void
    {
        // The diagnosed defect shape, pinned on a live file: the header row
        // opens ESC[40;32m and later runs set ONLY the foreground (ESC[91m,
        // ESC[97m) — a terminal keeps painting them on black, so every cell
        // must resolve with bg=40 in its canonical style.
        $art = $this->corpusArt('logo-art-deco-gilt-16-76x9.ansi');
        $row = $art->frameCells(0)[0];

        self::assertSame('╭', $row[0]->glyph);
        self::assertSame("\x1b[32;40m", $row[0]->sgr, 'opening run resolves fg+bg canonically');
        self::assertSame('¹', $row[3]->glyph);
        self::assertSame("\x1b[91;40m", $row[3]->sgr, 'ESC[91m keeps the carried black background');
        self::assertSame('c', $row[4]->glyph);
        self::assertSame("\x1b[97;40m", $row[4]->sgr, 'ESC[97m run: white-on-BLACK, not white-on-default');
        self::assertSame('u', $row[6]->glyph);
        self::assertSame("\x1b[97;40m", $row[6]->sgr);
    }

    public function testRealCorpusDecoGiltAnimTruecolorInheritsBackgroundAcrossFrames(): void
    {
        // anim-tc header: ESC[48;2;0;0;0;38;2;...m opens, every later run is
        // fg-only — the rgb black bg must survive into every following cell.
        $art = $this->corpusArt('logo-art-deco-gilt-anim-tc-76x9.ansi');
        self::assertGreaterThanOrEqual(2, $art->frameCount());
        $row = $art->frameCells(0)[0];

        self::assertSame("\x1b[38;2;85;109;89;48;2;0;0;0m", $row[0]->sgr);
        self::assertSame("\x1b[38;2;238;238;238;48;2;0;0;0m", $row[4]->sgr, 'cpu label: fg swapped, rgb bg inherited');

        $later = $art->frameCells(1)[0];
        self::assertNotSame('', $later[0]->sgr, 'frame 1 inherits the document state, never resets per-frame');
        self::assertStringContainsString('48;2;0;0;0', $later[0]->sgr, 'bg carried across the frame header');
    }

    private function corpusArt(string $file): AnsiArt
    {
        $path = self::CORPUS_DIR . '/' . $file;
        if (!is_file($path)) {
            $this->markTestSkipped('candy-top logo corpus not present beside sugar-animation');
        }

        return AnsiArt::fromFile($path);
    }

    private function corpusLibrary(): ArtLibrary
    {
        if (!is_dir(self::CORPUS_DIR)) {
            $this->markTestSkipped('candy-top logo corpus not present beside sugar-animation');
        }

        return ArtLibrary::fromDir(self::CORPUS_DIR);
    }

    public function testNotADirectoryRefusalCarriesTheHouseVoice(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'anim-notadir');
        try {
            ArtLibrary::fromDir($file);
            $this->fail('expected a RuntimeException refusal');
        } catch (RuntimeException $e) {
            // Locale-independent: every language starts with the ASCII brand
            // voice and interpolates the offending path.
            $this->assertStringStartsWith('sugar-animation', $e->getMessage());
            $this->assertStringContainsString($file, $e->getMessage());
        } finally {
            @unlink($file);
        }
    }
}
