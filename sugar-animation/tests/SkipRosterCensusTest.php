<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The suite's skip-roster census: WHICH tests are allowed to opt out of
 * running, by name, checked bidirectionally against what actually happened.
 *
 * Mirrors the house SuiteSkipRoster genre — exemplar
 * {@see \SugarCraft\Code\Tests\Support\SuiteSkipRoster} +
 * `candy-code/tests/SuiteSkipRosterTest.php` (the genre was minted in
 * sugar-crush at 73dece8b47, "assert the suite's skip roster by name instead
 * of by eye (E438)"; sugar-crush no longer exists in this tree, so candy-code
 * is the living exemplar this file was read against).
 *
 * ## Why this exists at all
 *
 * The exemplar's argument transfers verbatim: "the suite skips exactly N
 * tests" is the cheap proof that a run was WHOLE and that the assertion
 * total beside it means something. sugar-animation has 52 non-comment
 * `markTestSkipped` call sites plus one class-level `@requires extension gd` — 82 distinct
 * `Class::method` skip keys across five gate families — and until this file
 * the number was checked by eye and asserted nowhere. A new environment
 * gate appearing anywhere in `tests/` silently re-bases the figure
 * (421/22565 on a full Linux box with ext-gd, 0 skips) and every comparison
 * made against it.
 *
 * ## Why it is a CENSUS and not a count
 *
 * Same law as the exemplar: the roster is a SET compared by identity, and
 * the difference is reported in BOTH directions.
 *
 *   1. a skip whose `Class::method` is not on the effective roster -> red;
 *   2. more skip EVENTS than distinct keys (a second data-provider row of
 *      an already-rostered method collapsing to one key)           -> red;
 *   3. a rostered test that RAN and did not skip — the count moving DOWN
 *      is a re-base too                                            -> red;
 *   4. an entire test CLASS opting out (`TestSuite\Skipped`) — no
 *      `Class::method` exists to roster it, so it is unconditionally
 *      red; sugar-animation has no class-level gate today, and the day
 *      one appears is a suite-floor decision, not an absorption.
 *
 * ## How this lib's shape differs from the exemplar, stated rather than
 * ## left to be discovered
 *
 * candy-code arms its roster from `tests/bootstrap.php` and `exit(1)`s from
 * a shutdown handler, because its phpunit.xml bootstraps that file. Here
 * phpunit.xml still bootstraps `vendor/autoload.php` (rewiring it was outside
 * this step's file locks), so the main run cannot be guarded in-process —
 * and a plain test method placed in `tests/` could only ever see the skips
 * that ran BEFORE it, which the exemplar's doc-block calls "a guard that
 * looks like a guard and is not one". The mechanism instead is OBSERVATION
 * FROM A CHILD: this file runs the whole suite once in a child `phpunit`
 * booted through `tests/bootstrap.php` (the genre's fixture idiom, mirroring
 * the exemplar's `runChildSuite()`), which records the two skip event
 * families to a JSON log; the census — checks 1-4 — is judged HERE, in the
 * parent, where a red is a named test failure rather than an anonymous
 * shutdown exit code. A future step that points phpunit.xml at
 * `tests/bootstrap.php` can promote the recorder into the exemplar's
 * enforcing shape without touching this table; the recorder deliberately
 * does not enforce today.
 *
 * The child run excludes this class by group (`--exclude-group
 * skip-roster-census`), so the census never observes itself, and a hard
 * recursion guard fails loud if the exclusion ever stops working.
 *
 * ## The five gate families and their adjudication
 *
 * Every family is a CONDITIONAL roster entry lifted by a predicate that
 * mirrors the test bodies' own gates (the exemplar's law: "the predicate IS
 * the body gate, so roster and skip cannot drift"):
 *
 *  - `gd` (71 keys): every `ext-gd not available` / `decode-back needs
 *    ext-gd` body gate, the `setUp()`-level gd gates (DecoderLocalColor,
 *    GifFrameDifferencing, GifLzw, PerFrameTiming), PixelRowsTest's
 *    class-level `@requires extension gd` (MEASURED on this box, PHPUnit
 *    10.5.67: a class `@requires` emits one `Test\Skipped` PER method,
 *    below the `Tests:` total — rosterable by key, unlike a
 *    `TestSuite\Skipped`), and the LZW-assembly fallback inside
 *    DecoderCompositingTest's two-frame test (a GD build whose `imagegif`
 *    output does not round-trip; it rides the same key as that test's gd
 *    gate, so on a gd-present box it would surface as an unrostered skip —
 *    the right verdict, because a GD encoder that cannot emit its own
 *    fixture re-bases the suite and a human should look). With ext-gd
 *    PRESENT — this box and the ubuntu CI legs — the family lifts whole
 *    and the census's live assertion is `gd-skipped == 0`.
 *  - `tty` (2 keys): AdaptiveSizeTest's two fallback-box tests skip when
 *    `posix_isatty(STDOUT)` is TRUE (the ioctl path answers, not the
 *    fallback). In the JUDGED child the shape is pinned by construction:
 *    the child's descriptor 1 is a proc_open pipe, so the family lifts
 *    deterministically and the two tests run. A developer running the MAIN
 *    suite from a terminal sees them skip — that is the expected-when-
 *    degraded entry, documented here, unenforced for the main run for the
 *    bootstrap-wiring reason above.
 *  - `pty` (4 keys): RendererAdaptiveSizeDescriptorTest's `setUp()` gates
 *    (POSIX separator, ext-ffi + ext-posix, proc_open). Lifted wherever a
 *    pty can be built — this box and every ubuntu runner (sugar-animation
 *    is in neither `WINDOWS_LIBS` nor `MACOS_LIBS` in
 *    `scripts/affected-libs.php`, so CI never runs a shape where they
 *    skip; the entries are for developer boxes).
 *  - `corpus` (6 keys): ArtLibraryTest's real-corpus legs, gated on
 *    `../candy-top/logo` being present beside sugar-animation. Lifted in
 *    the monorepo (it is); rostered in a standalone split-repo install
 *    where the candy-top sibling is absent — the honest
 *    expected-when-degraded record, not a pretence that the corpus tests
 *    never skip.
 *  - `goldens` (1 key): GifEncoderTest's differenced-vs-full length leg,
 *    gated on the two committed golden fixtures existing. Lifted while
 *    they are on disk; rostered if a fixture is ever struck.
 *
 * ## What mutation reddens, which is the acceptance
 *
 * A new `markTestSkipped` anywhere in `tests/*Test.php` reddens
 * {@see testEverySkipSiteOnDiskIsRosteredAndEveryRosterEntryIsBackedByASite}
 * immediately (its key is not on the roster, or its site count is off)
 * whether or not its gate ever fires on any runner — the static leg is
 * sort-order-blind, which is what the live child run alone cannot be.
 * Deleting a gate reddens the same leg from the other side (a rostered
 * key with no site behind it), and a gate whose family message is unknown
 * throws rather than being guessed.
 */
#[Group('skip-roster-census')]
final class SkipRosterCensusTest extends TestCase
{
    private const TEST_NAMESPACE = 'SugarCraft\\Animation\\Tests\\';

    private const FAMILY_GD       = 'gd';
    private const FAMILY_TTY      = 'tty';
    private const FAMILY_PTY      = 'pty';
    private const FAMILY_CORPUS   = 'corpus';
    private const FAMILY_GOLDENS  = 'goldens';

    /** The candy-top logo corpus ArtLibraryTest's real-corpus legs read. */
    private const CORPUS_DIR = __DIR__ . '/../../candy-top/logo';

    /**
     * The full roster: every `Class::method` this suite is allowed to skip,
     * keyed to its gate family. The census child run judges the environment-
     * computed subset ({@see expectedForEnvironment()}); the static site leg
     * judges this whole table against the disk.
     *
     * @var array<string,string>
     */
    private const EXPECTED = [
        // ---- family `gd`: lifted whole while extension_loaded('gd').
        self::TEST_NAMESPACE . 'AnimationTimingParityTest::testDecoderKeepsInheritPreviousSemanticsUnfloored'                                => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testCanvasRgbaEqualsLegacyCellGridAtOneToOne'                                          => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testDefaultBytesRouteCarriesNoCapture'                                                 => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testEncoderRoundTripCarriesDelaysAndLoopPolicy'                                            => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testEncoderRoundTripPreservesFrameCountAndDimensions'                                      => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testGatesThrowBeforeIteration'                                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testMultiFrameRoutesAgree'                                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecodeBytesParityTest::testStaticGifRoutesAgree'                                                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCapWiringTest::testGridCapMessageIsDerivedFromTheCellsConstant'                                        => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCapWiringTest::testJointCellBudgetBoundaryIsAcceptedNotRejected'                                       => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCapWiringTest::testJointCellBudgetRejectsProductBeyondTheCap'                                          => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCapWiringTest::testScreenCapBoundaryIsAcceptedNotRejected'                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCapWiringTest::testScreenCapRejectsCraftedOversizedHeader'                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testAllDisposalMethodsAreAccepted'                                                    => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testDisposalPreviousRestoresFromSnapshot'                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testDisposalPreviousRestoresPriorFramePixels'                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testFailedFrameBindsNoDisposalAndKeepsGoodPixels'                                     => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testFrameCapTruncatesLongAnimation'                                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testNonZeroLeftTopIsStoredInFrameInfos'                                               => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testSnapshotCopyCountEqualsNeededNotFrames'                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderCompositingTest::testTwoFrameGifWithOffsetCompositesCorrectly'                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderHugeDescriptorTest::testHostileHugeDescriptorDecodesClippedOnASelfGuardedBudget'                       => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderLocalColorTest::testAssembledFrameWritesDescriptorBeforeLocalTable'                                    => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderLocalColorTest::testEveryFrameDecodesThroughItsOwnLocalTable'                                          => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderLocalColorTest::testLocalColorTableOverridesGlobalTable'                                               => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderLocalColorTest::testMixedGlobalAndLocalFramesWithOffsetAndWideTable'                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderSampleTest::testGifWithOnlyTrailerNoWarning'                                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderSampleTest::testNoImageDescriptorReturnsEmptyFramesGracefully'                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeHandlesLargeLzwSubBlocks'                                                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeHandlesTruncatedGraphicControlExtension'                                               => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeHandlesTruncatedSubBlockOverrun'                                                       => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeReturnsCorrectDimensions'                                                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeReturnsFrames'                                                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeThrowsNotGifForHeaderShorterThanLogicalScreenDescriptor'                               => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeThrowsRuntimeExceptionForZeroWidthScreen'                                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeThrowsTruncatedForGlobalColorTableBeyondEof'                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecodeThrowsTruncatedForImageDescriptorCutShortByEof'                                        => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testDecoderResolvesPaletteColorsToRgb'                                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testOversizedGridKeepsTheTooLargeKey'                                                            => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testRejectsNegativeCellGrid'                                                                     => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testRejectsOversizedCellGrid'                                                                    => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testRejectsZeroCellGrid'                                                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTest::testZeroSizedGridNamesTheTooSmallKey'                                                            => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTransparencyTest::testDecoderReadsAbsentTransparencyAsFalse'                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTransparencyTest::testDecoderReadsDisposalMethodFromGce'                                               => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTransparencyTest::testDecoderReadsTransparencyFromGce'                                                 => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'DecoderTransparencyTest::testDecoderReturnsNullCellsForTransparentPixels'                                     => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifFrameDifferencingTest::testDifferencedAndFullStreamsDecodeToTheSameDisplay'                                => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifFrameDifferencingTest::testDifferencingStaysTrueWhenAPaletteSnapsAwayColours'                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifFrameDifferencingTest::testTheFirstFrameRectIsTheWholeCanvasInBothModes'                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifLzwTest::testColourReductionIsDeterministicAndSnapsToTheNearestSurvivor'                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifLzwTest::testLzwClearCodeSpaceOverflowStillDecodes'                                                        => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifLzwTest::testLzwClearOnFullContinuationRoundTripsByteExactly'                                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'GifLzwTest::testStripesRoundTripThroughTheLzwStream'                                                          => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'IncrementalSamplingTest::testCanvasRgbaBytesMatchNaiveGrab'                                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'IncrementalSamplingTest::testCarriedCellsAfterPartialPaint'                                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'IncrementalSamplingTest::testDisposalPreviousRestoreResamplesFullGrid'                                        => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'IncrementalSamplingTest::testStraddlingPaintReSamplesIntersectedCell'                                         => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testDecodeReturnsTwoFrames'                                                               => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testFirstFrameHasCorrectDelay'                                                            => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testFrameDelayIsNotAlwaysZero'                                                            => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testFrameDelaysAreDistinctAcrossThreeFrames'                                              => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testFramesHaveDistinctDelays'                                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testFramesStillRenderCorrectly'                                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testSecondFrameHasCorrectDelay'                                                           => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PerFrameTimingTest::testSingleFrameWithoutGceUsesDefaultDelay'                                                => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testColorRowsRefusesPaletteImages'                                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testColorsResolvesPaletteThroughTheMapNotTheBytes'                                             => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testGifFrameFromGdImageMatchesTheBulkReader'                                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testPaletteIndexRowsEqualThePixelIndices'                                                      => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testReaderRefusesTheWrongImageKind'                                                            => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testStridePaddingIsStrippedForEveryRowWidth'                                                   => self::FAMILY_GD,
        self::TEST_NAMESPACE . 'PixelRowsTest::testTruecolorRowsEqualTheMaskedPixelReads'                                                     => self::FAMILY_GD,

        // ---- family `tty`: rostered while the JUDGED run's STDOUT is a tty.
        // The census child's descriptor 1 is a proc_open pipe, so the family
        // lifts deterministically there; a main-suite run from a terminal
        // skips both (documented, unenforced — see the class doc-block).
        self::TEST_NAMESPACE . 'AdaptiveSizeTest::testAdaptiveSizeFallsBackToTheDocumentedBoxWhenStdoutIsNotATty' => self::FAMILY_TTY,
        self::TEST_NAMESPACE . 'AdaptiveSizeTest::testAdaptiveSizeFallbackIgnoresReservedRowsBeyondTheBox' => self::FAMILY_TTY,

        // ---- family `pty`: rostered wherever a POSIX pty cannot be built.
        self::TEST_NAMESPACE . 'RendererAdaptiveSizeDescriptorTest::testItAnswersTheDocumentedFallbackWhenDescriptorOneIsNotATerminalEvenThoughDescriptorTwoIs' => self::FAMILY_PTY,
        self::TEST_NAMESPACE . 'RendererAdaptiveSizeDescriptorTest::testItStillAnswersWhenStderrIsRedirectedToAFile' => self::FAMILY_PTY,
        self::TEST_NAMESPACE . 'RendererAdaptiveSizeDescriptorTest::testReservedRowsSubtractFromTheQueriedHeight' => self::FAMILY_PTY,
        self::TEST_NAMESPACE . 'RendererAdaptiveSizeDescriptorTest::testTheSizeComesFromTheTerminalOnDescriptorOneAndNotDescriptorTwo' => self::FAMILY_PTY,

        // ---- family `corpus`: rostered while ../candy-top/logo is absent.
        self::TEST_NAMESPACE . 'ArtLibraryTest::testRealCorpusCascadeResolvesEverySlugAtEveryDepth' => self::FAMILY_CORPUS,
        self::TEST_NAMESPACE . 'ArtLibraryTest::testRealCorpusDecoGiltAnimTruecolorInheritsBackgroundAcrossFrames' => self::FAMILY_CORPUS,
        self::TEST_NAMESPACE . 'ArtLibraryTest::testRealCorpusDecoGiltSixteenCarriesInheritedBackgroundOnFgOnlyRuns' => self::FAMILY_CORPUS,
        self::TEST_NAMESPACE . 'ArtLibraryTest::testRealCorpusIndexesTwentyWideSlugs' => self::FAMILY_CORPUS,
        self::TEST_NAMESPACE . 'ArtLibraryTest::testRealCorpusManifestMergeEnrichesEverySlug' => self::FAMILY_CORPUS,
        self::TEST_NAMESPACE . 'ArtLibraryTest::testRealCorpusWideAnimatedTruecolorFilesAllParseAsAnimated' => self::FAMILY_CORPUS,

        // ---- family `goldens`: rostered while the two gif-crawl fixtures are absent.
        self::TEST_NAMESPACE . 'GifEncoderTest::testDifferencedGoldensAreShorterThanTheFullFrameGoldens' => self::FAMILY_GOLDENS,
    ];

    /**
     * The pinned shape of the site census: the number of non-comment
     * `markTestSkipped` call sites under `tests/` (this file's own
     * occurrences are probe-fixture strings and are excluded, for the reason
     * recorded at the scan). A new site on an ALREADY-rostered key cannot
     * change the key set — this count is what catches it.
     */
    private const EXPECTED_SITE_COUNT = 54;

    public function testEverySkipSiteOnDiskIsRosteredAndEveryRosterEntryIsBackedByASite(): void
    {
        $census = self::deriveSiteCensus();

        $derived = array_keys($census['keys']);
        sort($derived);
        $expected = array_keys(self::EXPECTED);
        sort($expected);

        self::assertSame(
            $expected,
            $derived,
            'the markTestSkipped/@requires sites on disk and the skip roster have diverged (add a row '
            . 'with its family / remove a stale row — the census is bidirectional: an unrostered site '
            . 'reddens, and a rostered key with no site behind it reddens too)',
        );
        self::assertSame(
            self::EXPECTED_SITE_COUNT,
            $census['sites'],
            'the number of markTestSkipped call sites moved without moving the roster — a second gate '
            . 'inside an already-rostered method is invisible to the key-set comparison and is exactly '
            . 'what this count pins (the LZW-assembly fallback riding DecoderCompositingTest::'
            . 'testTwoFrameGifWithOffsetCompositesCorrectly is the one such pair today)',
        );

        foreach (self::EXPECTED as $key => $family) {
            self::assertSame(
                $family,
                $census['keys'][$key] ?? null,
                $key . ' is rostered under family ' . $family . ' but its site on disk reads as '
                . var_export($census['keys'][$key] ?? null, true) . ' — move the family decision here, '
                . 'do not reword the message to fit',
            );
        }
    }

    /**
     * A roster is a set of names, and a name rots — the exemplar's
     * `testEveryRosterEntryNamesATestThatExists` transfers unchanged: a
     * renamed or deleted gated test must redden HERE, not silently start
     * describing nothing.
     */
    public function testEveryRosterEntryNamesATestThatExists(): void
    {
        self::assertNotSame([], self::EXPECTED, 'the roster is empty');

        foreach (self::EXPECTED as $entry => $family) {
            self::assertNotSame('', $family, $entry . ' is on the roster with no gate family');

            [$class, $method] = explode('::', $entry, 2);
            self::assertTrue(class_exists($class), 'the skip roster names class ' . $class . ', which does not exist');
            self::assertTrue(
                method_exists($class, $method),
                'the skip roster names ' . $entry . ', which does not exist. A rostered test was renamed '
                . 'or deleted: update ' . self::class . '::EXPECTED.',
            );
        }
    }

    /**
     * The `gd` family's BOTH polarities, and the exemplar's law that a gate
     * lifts only its OWN family: with gd absent every gd key joins and no
     * other family moves; with gd present (this box) the family is empty.
     */
    public function testTheGdGateMovesOnlyItsOwnFamilyInBothPolarities(): void
    {
        $gdKeys = array_keys(array_filter(self::EXPECTED, static fn (string $f): bool => $f === self::FAMILY_GD));
        self::assertCount(73, $gdKeys, 'the gd family shrank or grew without this pin moving');

        $degraded = self::expectedForEnvironment(['gd' => true, 'tty' => false, 'pty' => false, 'corpus' => false, 'goldens' => false]);
        self::assertEqualsCanonicalizing($gdKeys, $degraded, 'a gd-less shape must roster exactly the gd family');

        $full = self::expectedForEnvironment(['gd' => false, 'tty' => true, 'pty' => true, 'corpus' => true, 'goldens' => true]);
        $otherFamilies = array_values(array_diff(array_keys(self::EXPECTED), $gdKeys));
        self::assertEqualsCanonicalizing($otherFamilies, $full, 'the fully-degraded-minus-gd shape must roster every other family and no gd key');

        self::assertSame([], array_values(array_intersect($full, $gdKeys)), 'the gd lift leaked into the other families');
    }

    /**
     * The degraded-runner shape the acceptance names, exercised through the
     * static table rather than by actually lacking the extension: every
     * family predicate is a boolean the census can be handed, so the
     * expected roster for a tty runner, a ffi-less box, a split-repo
     * checkout with no candy-top beside it, or a fixture-less tree is all
     * enumerable here — and each rides only its own gate.
     */
    public function testEachConditionalGateLiftsOnlyItsOwnEntryFamily(): void
    {
        $baseline = self::expectedForEnvironment();

        foreach ([self::FAMILY_TTY, self::FAMILY_PTY, self::FAMILY_CORPUS, self::FAMILY_GOLDENS] as $family) {
            $keys = array_keys(array_filter(self::EXPECTED, static fn (string $f): bool => $f === $family));
            self::assertNotSame([], $keys, $family . ' has no rostered keys');

            $lifted = self::expectedForEnvironment([$family => false]);
            self::assertSame(
                [],
                array_values(array_intersect($lifted, $keys)),
                $family . ' keys rode the effective roster even with its gate answering that the tests RUN',
            );

            $rostered = self::expectedForEnvironment([$family => true]);
            self::assertEqualsCanonicalizing(
                array_values(array_unique(array_merge($baseline, $keys))),
                $rostered,
                $family . ' degraded shape must add exactly its own keys to the baseline roster',
            );
        }
    }

    /**
     * The census diff itself, both polarities, on synthetic recordings — the
     * exemplar's lesson that a green "the run was clean" is worth nothing
     * unless the same file proves the scanner still sees a dirty one.
     */
    public function testTheCensusDiffRedsInBothDirectionsAndNamesTheSuiteSkipFamily(): void
    {
        $clean = self::censusDiff(['A::one'], ['A::one'], ['A::one' => 'm'], []);
        self::assertSame([], $clean, 'a run whose skips match the roster exactly was judged dirty');

        $offRoster = self::censusDiff(['A::one'], ['A::one', 'B::two'], ['A::one' => 'm', 'B::two' => 'n'], []);
        self::assertSame(['SKIPPED BUT NOT ON THE ROSTER: B::two'], $offRoster);

        $stoppedSkipping = self::censusDiff(['A::one', 'B::two'], ['A::one'], ['A::one' => 'm'], []);
        self::assertSame(['ON THE ROSTER BUT RAN WITHOUT SKIPPING: B::two'], $stoppedSkipping);

        $rows = self::censusDiff(['A::one'], ['A::one'], ['A::one#0' => 'row 0', 'A::one#1' => 'row 1'], []);
        self::assertCount(1, $rows, 'two events collapsing to one key must report exactly the count violation');
        self::assertStringContainsString('SKIP EVENT COUNT IS 2, DISTINCT KEYS IS 1', $rows[0]);

        $classSkipped = self::censusDiff([], [], [], ['A' => 'setUpBeforeClass opted out']);
        self::assertSame(['AN ENTIRE TEST CLASS SKIPPED: A: setUpBeforeClass opted out'], $classSkipped);
    }

    /**
     * THE SELF-PIN: the whole suite, run once in a child phpunit booted
     * through tests/bootstrap.php, skips EXACTLY the environment roster —
     * and on a box with ext-gd (this box; `php -m | grep gd`) that roster is
     * empty, so the live assertion is `gd-gated skips == 0` and `skips == 0`.
     */
    public function testTheFullSuiteChildRunSkipsExactlyTheEnvironmentRoster(): void
    {
        $this->guardNotAChildRun();

        $result = $this->runFullSuiteChild();

        self::assertSame(
            0,
            $result['rc'],
            "the census child run of the suite did not exit 0, so its skip log judges nothing useful.\n"
            . $result['output'],
        );
        self::assertIsArray($result['log'], 'the recorder wrote no parseable log — suspect tests/bootstrap.php registration');

        $expected  = self::expectedForEnvironment();
        $keys      = array_keys($result['log']['keys']);
        $violations = self::censusDiff($expected, $keys, $result['log']['skipped'], $result['log']['suiteSkipped']);

        self::assertSame([], $violations, implode(\PHP_EOL, $violations) . \PHP_EOL . $result['output']);

        $gdKeys = array_keys(array_filter(self::EXPECTED, static fn (string $f): bool => $f === self::FAMILY_GD));
        self::assertSame(
            [],
            array_values(array_intersect($keys, $gdKeys)),
            'ext-gd is loaded on this box, yet a gd-family key skipped — the recorder saw a skip the '
            . 'environment predicate said could not happen',
        );
    }

    /**
     * The genre's fixture idiom, END TO END: a synthetic child run skipping
     * OFF the roster must be RECORDED as such, and an otherwise identical
     * clean run must not. This is the liveness proof for the recorder chain
     * — facade registration from tests/bootstrap.php, event delivery, the
     * shutdown write — that no synthetic recording above can give.
     */
    public function testAChildProbeSkippingOffRosterIsRecordedAndACleanOneIsNot(): void
    {
        $dirty = $this->runChildSuite(
            <<<'PHP'
                public function testSomethingWeSuddenlyStoppedRunning(): void
                {
                    $this->markTestSkipped('a brand-new environment gate nobody put on the roster');
                }
                PHP,
        );
        $clean = $this->runChildSuite(
            <<<'PHP'
                public function testSomethingWeSuddenlyStoppedRunning(): void
                {
                    $this->assertTrue(true);
                }
                PHP,
        );

        $probeKey = self::TEST_NAMESPACE . 'SkipRosterProbe\\SkipRosterProbeTest::testSomethingWeSuddenlyStoppedRunning';

        self::assertSame(
            [],
            array_keys($clean['log']['keys']),
            "the NEGATIVE control recorded a skip, so the dirty run below proves nothing about the census.\n"
            . $clean['output'],
        );
        self::assertSame([$probeKey], array_keys($dirty['log']['keys']), $dirty['output']);
        self::assertSame(
            // The probe child holds ONLY the probe class, so it is judged
            // against the empty roster: direction 1 is the whole question
            // here, and judging it against expectedForEnvironment() would
            // turn every never-reached rostered key into a false
            // stopped-skipping line on a gd-less box.
            ['SKIPPED BUT NOT ON THE ROSTER: ' . $probeKey],
            self::censusDiff([], array_keys($dirty['log']['keys']), $dirty['log']['skipped'], []),
            'the census diff failed to name the off-roster probe skip it exists to name',
        );
        self::assertStringContainsString(
            'a brand-new environment gate nobody put on the roster',
            $dirty['log']['skipped'][$probeKey] ?? '',
        );
    }

    /**
     * Check 4, END TO END: a class opting out wholesale lands in the
     * `TestSuite\Skipped` family, which has no key to roster and is
     * unconditionally a violation — the exemplar's measured lesson that the
     * printed `Skipped: N` line ADDS the two event families and a guard
     * watching only `Test\Skipped` is blind to the larger re-base.
     */
    public function testAChildProbeWhoseWholeClassSkipsIsRecordedInTheSuiteSkipFamily(): void
    {
        $result = $this->runChildSuite(
            <<<'PHP'
                public static function setUpBeforeClass(): void
                {
                    self::markTestSkipped('a class-level gate nobody can put on the roster');
                }

                public function testOne(): void
                {
                    $this->assertTrue(true);
                }

                public function testTwo(): void
                {
                    $this->assertTrue(true);
                }
                PHP,
        );

        self::assertNotSame([], $result['log']['suiteSkipped'], "an entire class skipped and the recorder's "
            . "TestSuite\\Skipped bucket stayed empty — the guard is blind to the larger re-base.\n" . $result['output']);
        self::assertSame([], array_keys($result['log']['keys']), 'a class-level skip must not also mint per-test skip keys');

        $violations = self::censusDiff([], [], $result['log']['skipped'], $result['log']['suiteSkipped']);
        self::assertStringContainsString('AN ENTIRE TEST CLASS SKIPPED', $violations[0] ?? '');
        self::assertStringContainsString('SkipRosterProbeTest', $violations[0] ?? '');
    }

    /**
     * If the census ever runs INSIDE its own census child, the child-spawning
     * legs would recurse (each level re-runs the full suite). The group
     * exclusion is what prevents it; this makes the failure loud instead of
     * infinite.
     */
    private function guardNotAChildRun(): void
    {
        if (getenv('SA_SKIP_ROSTER_CHILD') === '1') {
            self::fail(
                'the census class ran inside a child phpunit that was supposed to exclude it — '
                . '--exclude-group skip-roster-census stopped working and the next step would be an '
                . 'infinite spawn of the full suite',
            );
        }
    }

    /**
     * The roster this census judges against: EXPECTED minus every family
     * whose gate answers that the tests RUN. The booleans are the shapes the
     * test bodies themselves branch on (the exemplar's "the predicate IS the
     * body gate" law), and every one can be overridden so the degraded
     * runner is enumerable without needing a degraded runner.
     *
     * @param array<string,bool>|null $overrides family => does-it-skip
     *
     * @return list<string> the rostered Class::method keys, sorted
     */
    public static function expectedForEnvironment(?array $overrides = null): array
    {
        $skips = ($overrides ?? []) + [
            self::FAMILY_GD      => !extension_loaded('gd'),
            // The judged child's STDOUT is a proc_open pipe, always; see the
            // class doc-block's tty adjudication.
            self::FAMILY_TTY     => false,
            self::FAMILY_PTY     => !self::ptyBuildable(),
            self::FAMILY_CORPUS  => !self::corpusPresent(),
            self::FAMILY_GOLDENS => !self::goldensPresent(),
        ];

        $roster = [];
        foreach (self::EXPECTED as $key => $family) {
            if ($skips[$family] === true) {
                $roster[] = $key;
            }
        }

        sort($roster);

        return $roster;
    }

    /** Mirror of RendererAdaptiveSizeDescriptorTest::setUp()'s three gates, in order. */
    public static function ptyBuildable(): bool
    {
        return \PHP_OS_FAMILY !== 'Windows'
            && \DIRECTORY_SEPARATOR === '/'
            && extension_loaded('ffi')
            && function_exists('posix_isatty')
            && function_exists('proc_open');
    }

    /**
     * Mirror of ArtLibraryTest's two corpus helpers: corpusLibrary() gates on
     * the directory, corpusArt() on the exact files — the family lifts only
     * when every one of those reads present, because any single absence
     * mints a skip event.
     */
    public static function corpusPresent(): bool
    {
        return is_dir(self::CORPUS_DIR)
            && is_file(self::CORPUS_DIR . '/logo-art-deco-gilt-16-76x9.ansi')
            && is_file(self::CORPUS_DIR . '/logo-art-deco-gilt-anim-tc-76x9.ansi');
    }

    /** Mirror of GifEncoderTest::testDifferencedGoldensAreShorterThanTheFullFrameGoldens()'s fixture loop. */
    public static function goldensPresent(): bool
    {
        return is_file(__DIR__ . '/fixtures/gif-crawl-differenced.golden')
            && is_file(__DIR__ . '/fixtures/gif-crawl-full.golden');
    }

    /**
     * The bidirectional census, checks 1-4, as report lines: empty means the
     * recorded skips are exactly the roster.
     *
     * @param list<string>            $expectedKeys
     * @param list<string>            $recordedKeys
     * @param array<string,string>    $recordedEvents raw event id => message
     * @param array<string,string>    $suiteSkipped   suite name => message
     *
     * @return list<string>
     */
    public static function censusDiff(array $expectedKeys, array $recordedKeys, array $recordedEvents, array $suiteSkipped): array
    {
        $expected  = array_flip($expectedKeys);
        $recorded  = array_flip(array_unique($recordedKeys));
        $out       = [];

        foreach (array_keys($recorded) as $key) {
            if (!isset($expected[$key])) {
                $out[] = 'SKIPPED BUT NOT ON THE ROSTER: ' . $key;
            }
        }

        foreach (array_keys($expected) as $key) {
            if (!isset($recorded[$key])) {
                $out[] = 'ON THE ROSTER BUT RAN WITHOUT SKIPPING: ' . $key;
            }
        }

        if (count($recordedEvents) !== count($recorded) && $recorded !== []) {
            $out[] = sprintf(
                'SKIP EVENT COUNT IS %d, DISTINCT KEYS IS %d (a rostered method skipping in more than '
                . 'one data-provider row lands here)',
                count($recordedEvents),
                count($recorded),
            );
        }

        foreach ($suiteSkipped as $suiteName => $message) {
            $out[] = 'AN ENTIRE TEST CLASS SKIPPED: ' . $suiteName . ': ' . $message;
        }

        return $out;
    }

    /**
     * Walk every `tests/*Test.php` and derive, from the source, the set of
     * event keys the suite CAN skip and the family each site's message
     * adjudicates it into. `setUp()` gates expand to the class's test
     * methods, helper gates (requireGd, corpusArt, corpusLibrary) expand to
     * their call sites, and a class-level `@requires extension X` expands to
     * the class's test methods (MEASURED: it emits one Test\Skipped per
     * method — rosterable by key, unlike a TestSuite\Skipped).
     *
     * @return array{keys: array<string,string>, sites: int}
     */
    private static function deriveSiteCensus(): array
    {
        $files = glob(__DIR__ . '/*Test.php');
        sort($files);

        $keys  = [];
        $sites = 0;

        foreach ($files as $file) {
            if (basename($file) === 'SkipRosterCensusTest.php') {
                // This file's markTestSkipped occurrences are PROBE-FIXTURE
                // STRINGS inside heredocs — the census's own test data, not
                // gates. Self-exclusion is honest because the runtime legs
                // observe a child that EXCLUDES this class, so a real gate
                // added here would surface as an off-roster skip in the live
                // census rather than hide.
                continue;
            }

            $lines = (array) file($file);

            if (!preg_match('/^(?:final )?class (\w+)/m', implode('', $lines), $m)) {
                throw new \LogicException('no class declaration found in ' . $file);
            }
            $class = $m[1];
            if ($class !== basename($file, '.php')) {
                throw new \LogicException($file . ' declares ' . $class . ' — the census derives FQCNs from file names');
            }

            $methodAt    = [];
            $testMethods = [];
            $current     = null;
            foreach ($lines as $i => $line) {
                if (preg_match('/^\s*(?:public|protected|private)?\s*(?:static\s+)?function\s+(\w+)\s*\(/', $line, $m)) {
                    $current = $m[1];
                    if (str_starts_with($current, 'test')) {
                        $testMethods[] = $current;
                    }
                }
                $methodAt[$i] = $current;
            }

            foreach ($lines as $i => $line) {
                $trimmed = trim($line);
                if (
                    !str_contains($line, 'markTestSkipped')
                    || str_starts_with($trimmed, '*')
                    || str_starts_with($trimmed, '//')
                    || str_starts_with($trimmed, '/*')
                ) {
                    continue;
                }

                $sites++;

                if (!preg_match("/markTestSkipped\(\s*'([^']*)'/", $line, $m)) {
                    throw new \LogicException(
                        'cannot read the message of the skip site at ' . basename($file) . ':' . ($i + 1)
                        . ' — the census parses single-quoted literals; reword the site or extend the parser deliberately',
                    );
                }

                $family  = self::familyForSkipMessage($m[1]);
                $gated   = $methodAt[$i];
                $targets = match (true) {
                    $gated === 'setUp' || $gated === 'setUpBeforeClass' => $testMethods,
                    $gated !== null && str_starts_with($gated, 'test')  => [$gated],
                    default                                             => self::callersOf($lines, $methodAt, (string) $gated),
                };

                if ($targets === []) {
                    throw new \LogicException('the skip gate ' . $class . '::' . $gated . ' has no callers — a skip nobody reaches is dead code, not a roster entry');
                }

                foreach ($targets as $target) {
                    $key = self::TEST_NAMESPACE . $class . '::' . $target;
                    if (isset($keys[$key]) && $keys[$key] !== $family) {
                        throw new \LogicException($key . ' is gated by two families (' . $keys[$key] . ' and ' . $family . ') — adjudicate one');
                    }
                    $keys[$key] = $family;
                }
            }

            foreach ($lines as $line) {
                if (preg_match('/@requires\s+extension\s+(\w+)/', $line, $m)) {
                    $family = $m[1] === 'gd' ? self::FAMILY_GD : self::familyForSkipMessage('requires-' . $m[1]);
                    foreach ($testMethods as $target) {
                        $keys[self::TEST_NAMESPACE . $class . '::' . $target] = $family;
                    }
                }
            }
        }

        ksort($keys);

        return ['keys' => $keys, 'sites' => $sites];
    }

    /**
     * @param list<string>     $lines
     * @param array<int,?string> $methodAt
     *
     * @return list<string>
     */
    private static function callersOf(array $lines, array $methodAt, string $helper): array
    {
        $callers = [];
        foreach ($lines as $i => $line) {
            if (str_contains($line, '$this->' . $helper . '(')) {
                $caller = $methodAt[$i] ?? null;
                if ($caller !== null && str_starts_with($caller, 'test')) {
                    $callers[$caller] = true;
                }
            }
        }

        return array_keys($callers);
    }

    /**
     * The family a skip MESSAGE adjudicates to. An unknown message throws —
     * a new gate family is a decision made HERE, in the same change as the
     * roster row and its predicate, never a guess at scan time.
     */
    private static function familyForSkipMessage(string $message): string
    {
        return match (true) {
            str_contains($message, 'ext-gd'),
            str_contains($message, 'multi-frame GIF')            => self::FAMILY_GD,
            str_contains($message, 'STDOUT is a TTY')            => self::FAMILY_TTY,
            str_contains($message, 'pseudo-terminals'),
            str_contains($message, 'ext-ffi'),
            str_contains($message, 'proc_open() is disabled')    => self::FAMILY_PTY,
            str_contains($message, 'candy-top logo corpus')      => self::FAMILY_CORPUS,
            str_contains($message, 'goldens not yet baselined')  => self::FAMILY_GOLDENS,
            default => throw new \LogicException(
                'unknown skip gate: ' . $message . ' — a new environment family needs a FAMILIES '
                . 'predicate, roster rows, and adjudication comments in this file before it can exist',
            ),
        };
    }

    /**
     * Run the FULL suite in a child phpunit through tests/bootstrap.php,
     * minus this census class, with the recorder pointed at a temp log.
     *
     * @return array{rc:int, output:string, log:array<string,mixed>}
     */
    private function runFullSuiteChild(): array
    {
        $root = \dirname(__DIR__);
        $log  = $this->freshLogPath();

        return $this->spawn(
            $root,
            [
                '-d', 'auto_prepend_file=',
                $root . '/vendor/phpunit/phpunit/phpunit',
                '--configuration', $root . '/phpunit.xml',
                '--bootstrap', $root . '/tests/bootstrap.php',
                '--exclude-group', 'skip-roster-census',
                '--cache-directory', \dirname($log) . '/.sa-census-cache',
                '--no-progress',
            ],
            $log,
        );
    }

    /**
     * Run one synthetic probe class through a real child phpunit that boots
     * from THIS suite's tests/bootstrap.php — the exemplar's runChildSuite()
     * idiom, sandboxed by exact path and removed by exact path.
     *
     * @return array{rc:int, output:string, log:array<string,mixed>}
     */
    private function runChildSuite(string $body): array
    {
        $root = \dirname(__DIR__);

        $stem = tempnam(sys_get_temp_dir(), 'sa_census_probe_');
        self::assertIsString($stem);
        unlink($stem);
        $dir = $stem . '.d';
        self::assertTrue(mkdir($dir, 0o700), 'could not create the child suite sandbox');

        $log        = $stem . '.log';
        $testFile   = $dir . '/SkipRosterProbeTest.php';
        $configFile = $dir . '/phpunit.xml';

        try {
            file_put_contents(
                $testFile,
                "<?php\n\ndeclare(strict_types=1);\n\n"
                . 'namespace SugarCraft\\Animation\\Tests\\SkipRosterProbe;' . "\n\n"
                . "use PHPUnit\\Framework\\TestCase;\n\n"
                . "final class SkipRosterProbeTest extends TestCase\n{\n"
                . $body . "\n}\n",
            );

            file_put_contents(
                $configFile,
                '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<phpunit bootstrap="' . htmlspecialchars($root . '/tests/bootstrap.php', \ENT_XML1)
                . '" colors="false" cacheDirectory="' . htmlspecialchars($dir . '/.cache', \ENT_XML1) . '">'
                . "\n  <testsuites><testsuite name=\"probe\"><directory>"
                . htmlspecialchars($dir, \ENT_XML1)
                . "</directory></testsuite></testsuites>\n</phpunit>\n",
            );

            return $this->spawn(
                $root,
                [
                    '-d', 'auto_prepend_file=',
                    $root . '/vendor/phpunit/phpunit/phpunit',
                    '--configuration', $configFile,
                    '--no-progress',
                ],
                $log,
            );
        } finally {
            @unlink($testFile);
            @unlink($configFile);
            @unlink($log);
            $cache = $dir . '/.cache';
            if (is_dir($cache)) {
                foreach ((array) scandir($cache) as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        @unlink($cache . '/' . $entry);
                    }
                }
                @rmdir($cache);
            }
            @rmdir($dir);
        }
    }

    /**
     * @param list<string> $argv phpunit arguments after PHP_BINARY
     *
     * @return array{rc:int, output:string, log:array<string,mixed>}
     */
    private function spawn(string $cwd, array $argv, string $log): array
    {
        $priorLog   = getenv('SA_SKIP_ROSTER_LOG');
        $priorChild = getenv('SA_SKIP_ROSTER_CHILD');

        putenv('SA_SKIP_ROSTER_LOG=' . $log);
        putenv('SA_SKIP_ROSTER_CHILD=1');

        try {
            $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open([\PHP_BINARY, ...$argv], $descriptors, $pipes, $cwd);
            self::assertIsResource($process, 'could not start the child phpunit');

            $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $rc = proc_close($process);

            $raw = file_get_contents($log);
            self::assertIsString($raw, 'the recorder wrote no log at ' . $log . ' — bootstrap.php did not arm or did not flush');

            $decoded = json_decode($raw, true);
            self::assertIsArray($decoded, 'the recorder log is not JSON: ' . $raw);

            return ['rc' => $rc, 'output' => $output, 'log' => $decoded];
        } finally {
            $priorLog === false ? putenv('SA_SKIP_ROSTER_LOG') : putenv('SA_SKIP_ROSTER_LOG=' . $priorLog);
            $priorChild === false ? putenv('SA_SKIP_ROSTER_CHILD') : putenv('SA_SKIP_ROSTER_CHILD=' . $priorChild);
            @unlink($log);
        }
    }

    private function freshLogPath(): string
    {
        $stem = tempnam(sys_get_temp_dir(), 'sa_census_');
        self::assertIsString($stem);

        return $stem . '.json';
    }
}
