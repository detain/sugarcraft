<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Edit;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Edit\BlockAnchorMatcher;
use SugarCraft\Diff\Edit\EditMatch;
use SugarCraft\Diff\Edit\EditMatcher;
use SugarCraft\Diff\Edit\ExactMatcher;
use SugarCraft\Diff\Edit\IndentFlexibleMatcher;
use SugarCraft\Diff\Edit\IndentShift;
use SugarCraft\Diff\Edit\LineTrimmedMatcher;
use SugarCraft\Diff\Edit\MatchStage;
use SugarCraft\Diff\Edit\UnicodeNormalisedMatcher;
use SugarCraft\Diff\Edit\WhitespaceNormalisedMatcher;

/**
 * Roadmap 3.I-1: the fuzzy matcher chain behind Edit, stage by stage.
 *
 * Every stage is driven with an input only it (and nothing stricter) can
 * match, and the assertions read the stage the chain REPORTS, the span it
 * chose in the file's own spelling, and the replacement it built — so a stage
 * that silently stopped running, or ran out of order, shows up as the wrong
 * name rather than as a green edit made for the wrong reason.
 */
final class EditMatcherChainTest extends TestCase
{
    public function testTheStagesRunStrictestFirst(): void
    {
        self::assertSame(
            ['exact', 'uniform-indent', 'line-trimmed', 'whitespace-normalised', 'block-anchor', 'unicode-normalised'],
            EditMatcher::new()->stages(),
        );
    }

    public function testExactWinsBeforeAnyLooserStage(): void
    {
        $match = self::match("foo();\n  foo();\n", 'foo();', 'bar();');

        self::assertSame(EditMatcher::STAGE_EXACT, $match->stage);
        self::assertSame(2, $match->count, 'exact reports every occurrence; replace_all is the caller\'s rule');
        self::assertNull($match->offset);
        self::assertNull($match->note);
    }

    public function testLineTrimmedTakesAPerLineIndentationMismatchAndPlacesNewAtTheFilesDepth(): void
    {
        $content = "function f()\n{\n    if (\$x) {\n            return 1;\n    }\n}\n";
        // Trailing spaces and a different, non-uniform indentation per line.
        $old = "if (\$x) {  \n    return 1;\n}";
        $new = "if (\$x) {\n    return 2;\n}";

        $match = self::match($content, $old, $new);

        self::assertSame(EditMatcher::STAGE_LINE_TRIMMED, $match->stage);
        self::assertSame("    if (\$x) {\n            return 1;\n    }", $match->oldString, 'the span is the file\'s own lines');
        self::assertSame("    if (\$x) {\n        return 2;\n    }", $match->newString);
        self::assertStringContainsString('line-trimmed match', (string) $match->note);
        self::assertStringContainsString('re-indented from no indentation to 4 spaces', (string) $match->note);
        self::assertSame(
            "function f()\n{\n    if (\$x) {\n        return 2;\n    }\n}\n",
            $match->applyTo($content),
        );
    }

    public function testACrlfFileKeepsItsLineEndings(): void
    {
        $content = "a\r\n  b  \r\nc\r\n";
        $match = self::match($content, "a\nb\nc", "a\nB\nc");

        self::assertSame(EditMatcher::STAGE_LINE_TRIMMED, $match->stage);
        self::assertSame("a\r\nB\r\nc\r\n", $match->applyTo($content));
    }

    public function testWhitespaceNormalisedMatchesARetypedRunInsideALine(): void
    {
        $content = "\$total = sum(\$a,   \$b) + 1;\n";

        $match = self::match($content, ' sum($a, $b) ', ' max($a, $b) ');

        self::assertSame(EditMatcher::STAGE_WHITESPACE, $match->stage);
        self::assertSame('sum($a,   $b)', $match->oldString);
        self::assertSame("\$total = max(\$a, \$b) + 1;\n", $match->applyTo($content), 'the run, not the line, and no stray spaces');
    }

    public function testWhitespaceNormalisedMatchesMultiLineBlocksWithCollapsedRuns(): void
    {
        $content = "x  =  1;\ny =\t2;\n";

        $match = self::match($content, "x = 1;\ny = 2;", "x = 3;\ny = 4;");

        self::assertSame(EditMatcher::STAGE_WHITESPACE, $match->stage);
        self::assertSame("x = 3;\ny = 4;\n", $match->applyTo($content));
    }

    public function testBlockAnchorFindsAParaphrasedMiddleBetweenExactEnds(): void
    {
        $content = implode("\n", [
            'function total(array $items): int',
            '{',
            '    $sum = 0;',
            '    foreach ($items as $item) {',
            '        $sum += $item->price;',
            '    }',
            '    return $sum;',
            '}',
            '',
        ]);
        $old = implode("\n", [
            'function total(array $items): int',
            '{',
            '    $sum = 0;',
            '    foreach ($items as $it) {',
            '        $sum += $it->price;',
            '    }',
            '    return $sum;',
            '}',
        ]);

        $match = self::match($content, $old, "function total(array \$items): int\n{\n    return 0;\n}");

        self::assertSame(EditMatcher::STAGE_BLOCK_ANCHOR, $match->stage);
        self::assertStringContainsString('$item->price', $match->oldString, 'the span is the file\'s text, not old_string');
        self::assertMatchesRegularExpression('/with the 6 line\(s\) between them \d+% alike/', (string) $match->note);
        self::assertSame("function total(array \$items): int\n{\n    return 0;\n}\n", $match->applyTo($content));
    }

    public function testBlockAnchorBelowTheThresholdIsNoMatch(): void
    {
        $content = "start\nalpha beta gamma\ndelta epsilon\nend\n";

        self::assertNull(EditMatcher::new()->match($content, "start\nnothing like it at all\nzzz qqq\nend", 'x'));
        self::assertGreaterThanOrEqual(0.65, BlockAnchorMatcher::THRESHOLD);
    }

    public function testBlockAnchorSimilarityChargesMissingLines(): void
    {
        self::assertSame(1.0, BlockAnchorMatcher::similarity([], []));
        self::assertSame(1.0, BlockAnchorMatcher::similarity(['a', 'b'], ['a', 'b']));
        self::assertSame(0.5, BlockAnchorMatcher::similarity(['a', 'b'], ['a']));
    }

    public function testUnicodeNormalisedMatchesSmartQuotesAndDashesInEitherDirection(): void
    {
        $content = "echo \u{201C}it\u{2019}s done\u{201D}; // a \u{2014} b\n";

        $match = self::match($content, 'echo "it\'s done"; // a - b', 'echo "ok";');
        self::assertSame(EditMatcher::STAGE_UNICODE, $match->stage);
        self::assertSame("echo \u{201C}it\u{2019}s done\u{201D}; // a \u{2014} b", $match->oldString, 'the span is the file\'s spelling');
        self::assertSame("echo \"ok\";\n", $match->applyTo($content));

        $reverse = self::match("say 'hi' -- now\n", "say \u{2018}hi\u{2019} --\u{00A0}now", 'x');
        self::assertSame(EditMatcher::STAGE_UNICODE, $reverse->stage);
        self::assertSame("say 'hi' -- now", $reverse->oldString);
    }

    public function testAUnicodeMatchNeverStartsOrEndsInsideAnExpandedCharacter(): void
    {
        // `…` folds to `...`; `..` lies inside that expansion and must not match.
        self::assertNull(EditMatcher::new()->match("wait\u{2026} done\n", 'wait.. done', 'x'));
        self::assertNull(EditMatcher::new()->match("a\u{2026}b\n", '..b', 'x'));
    }

    public function testAnAmbiguousFuzzyStageIsRefusedWithTheLineOfEveryCandidate(): void
    {
        $content = "  a();\n  b();\n    a();\n    b();\n";

        $match = self::match($content, " a();\n b();", " x();\n y();");

        self::assertTrue($match->isRefused());
        self::assertSame(2, $match->count);
        self::assertSame([1, 3], $match->lines);
        self::assertSame(EditMatcher::STAGE_UNIFORM_INDENT, $match->stage, 'the FIRST ambiguous stage is the one reported');
        self::assertStringContainsString('it matches 2 places (starting at lines 1, 3)', (string) $match->refusal);
        self::assertStringContainsString('never applied to more than one place, replace_all included', (string) $match->refusal);
    }

    /**
     * sugar-diff-002: a refusal lists at most MAX_LISTED candidate lines, so
     * it computes line numbers for those alone — the pin asserts the
     * algorithmic leg count (boxed lines), not wall time; the 3 MB bench
     * lives in the lane scratch. The message keeps naming the full count and
     * the trimmed tail byte-for-byte as before.
     */
    public function testARefusalBoxesOnlyTheListedLinesAndNamesTheRest(): void
    {
        $content = str_repeat("  a();\n  b();\n", 100);

        $match = self::match($content, " a();\n b();", ' x();\n y();');

        self::assertTrue($match->isRefused());
        self::assertSame(EditMatcher::STAGE_UNIFORM_INDENT, $match->stage);
        self::assertSame(100, $match->count, 'the full candidate count is still reported');
        self::assertSame(
            [1, 3, 5, 7, 9, 11, 13, 15],
            $match->lines,
            'at most MAX_LISTED lines are boxed, never the full candidate list',
        );
        self::assertStringContainsString(
            'it matches 100 places (starting at lines 1, 3, 5, 7, 9, 11, 13, 15 and 92 more)',
            (string) $match->refusal,
            'the listed lines and the and-N-more tail are unchanged in shape',
        );
    }

    public function testADisproportionateBlockIsRefused(): void
    {
        $old = implode("\n", ['begin', 'l1', 'l2', 'l3', 'l4', 'l5', 'l6', 'l7', 'end']);
        $content = implode("\n", ['begin', 'l1', 'l2', 'l3', 'l4', 'l5', 'l6', 'l7', 'x1', 'x2', 'x3', 'end', '']);

        $match = self::match($content, $old, 'replacement');

        self::assertTrue($match->isRefused());
        self::assertSame(EditMatcher::STAGE_BLOCK_ANCHOR, $match->stage);
        self::assertStringContainsString('the only near match (lines 1-12) is 12 line(s)', (string) $match->refusal);
        self::assertStringContainsString('too different to apply without guessing', (string) $match->refusal);
    }

    public function testIsDisproportionateMatchJudgesLinesAndNonWhitespaceBytes(): void
    {
        self::assertFalse(EditMatcher::isDisproportionateMatch("a\nb\nc", "  a\n  b\n  c"));
        self::assertFalse(EditMatcher::isDisproportionateMatch("a\nb\nc\nd", "a\nb\nc\nd\ne\nf"), 'two extra lines is within the floor');
        self::assertTrue(EditMatcher::isDisproportionateMatch("a\nb\nc\nd", "a\nb\nc\nd\ne\nf\ng"));
        self::assertTrue(EditMatcher::isDisproportionateMatch('short', str_repeat('long text ', 20)));
        self::assertTrue(EditMatcher::isDisproportionateMatch(str_repeat('long text ', 20), 'short'));
    }

    public function testANewStringThatCannotBePlacedAtTheFilesDepthIsNotAMatch(): void
    {
        // b() sits shallower than the block old_string describes.
        self::assertNull(EditMatcher::new()->match("{\n    a();\n    z();\n}\n", "  a();\n  z();", "  a();\nb();"));
    }

    private static function match(string $content, string $old, string $new): EditMatch
    {
        $match = EditMatcher::new()->match($content, $old, $new);
        self::assertNotNull($match, 'no stage matched');

        return $match;
    }

    /**
     * ISS-062: the exact stage used to hand back the model's new_string
     * unadapted — its CRLF conversion lives in adapt(), which only the
     * fuzzy stages consult because only they see the matched block's bytes.
     * A one-line old_string never shows anyone a CRLF pair, so the file
     * itself is asked: a provably-CRLF file passes its endings down.
     */
    public function testTheExactStageHandsAOneLineMatchTheFilesCrlf(): void
    {
        $match = EditMatcher::new()->match("a\r\nb\r\nc\r\n", 'b', "b\nX");

        self::assertNotNull($match);
        self::assertTrue($match->isExact());
        self::assertSame("b\r\nX", $match->newString);
        self::assertSame("a\r\nb\r\nX\r\nc\r\n", $match->applyTo("a\r\nb\r\nc\r\n"));
    }

    /**
     * The same rule's polarity pair: nothing less than a PURE CRLF file
     * converts — an LF file, a mixed file (no provable house style) and a
     * replacement that already spells CRLF or has no newline to convert all
     * stay byte-identical. Guessing at a mixed file is how an editor
     * rewrites lines nobody asked it to touch.
     */
    public function testOnlyAProvableCrlfFileInheritsItsEndings(): void
    {
        self::assertSame("b\nX", EditMatcher::new()->match("a\nb\nc\n", 'b', "b\nX")?->newString);
        self::assertSame("b\nX", EditMatcher::new()->match("a\r\nb\nc\r\n", 'b', "b\nX")?->newString);
        self::assertSame("b\r\nX", EditMatcher::new()->match("a\r\nb\r\nc\r\n", 'b', "b\r\nX")?->newString);
        self::assertSame('B', EditMatcher::new()->match("a\r\nb\r\nc\r\n", 'b', 'B')?->newString);
    }

    /**
     * sugar-diff-010: the exact stage's whole decision is the occurrence
     * count, and its early return consumes no candidates and no positions
     * (an exact match is applied by value — `EditMatch::$offset` stays null
     * even for a single hit), so `match()` answers it through substr_count()
     * before distinct() ever runs. This structural pin is what "restoring
     * distinct-on-exact" reddens: the substr_count call must precede the
     * first self::distinct() in the method body.
     */
    public function testTheExactStageCountsThroughSubstrCountBeforeAnyCandidateIsBoxed(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/Edit/EditMatcher.php');
        $start = strpos($src, 'public function match(');
        $end = strpos($src, 'public static function isDisproportionateMatch');
        self::assertIsInt($start);
        self::assertIsInt($end);
        $body = substr($src, $start, $end - $start);

        $countAt = strpos($body, 'substr_count($content, $old)');
        $distinctAt = strpos($body, 'self::distinct(');
        self::assertIsInt($countAt, 'the exact stage must route its count decision through substr_count');
        self::assertIsInt($distinctAt, 'the fuzzy stages still dedup through distinct()');
        self::assertLessThan(
            $distinctAt,
            $countAt,
            '-010: substr_count short-circuits the exact stage before distinct() boxes a candidate per hit',
        );
    }

    /**
     * sugar-diff-010: every stage emits its candidates in ascending offset
     * order, so distinct() detects that and skips the usort instead of
     * sorting an already-sorted list once per match. The per-stage emission
     * this pin drives is what makes the detection fire.
     */
    public function testEveryStageEmitsItsCandidatesInAscendingOffsetOrder(): void
    {
        $cases = [
            'exact' => [
                new ExactMatcher(),
                "aa\nbb\naa\n",
                'aa',
                'cc',
            ],
            'uniform-indent' => [
                new IndentFlexibleMatcher(),
                "  a();\n  b();\n    a();\n    b();\n",
                " a();\n b();",
                " x();\n y();",
            ],
            'line-trimmed' => [
                new LineTrimmedMatcher(),
                "f()\n{\n    if (\$x) {\n            return 1;\n    }\n}\ng()\n{\n   if (\$x) {\n     return 1;\n   }\n}\n",
                "if (\$x) {\n    return 1;\n}",
                "if (\$x) {\n    return 2;\n}",
            ],
            'whitespace-normalised' => [
                new WhitespaceNormalisedMatcher(),
                "x  =  1;\ny =\t2;\nq\nx   =   1;\ny =  2;\n",
                "x = 1;\ny = 2;",
                "x = 3;\ny = 4;",
            ],
            'block-anchor' => [
                new BlockAnchorMatcher(),
                "start\nalpha1\nend\nzzz\nstart\nalpha2\nend\n",
                "start\nalphaX\nend",
                'replaced',
            ],
            'unicode-normalised' => [
                new UnicodeNormalisedMatcher(),
                "say \u{201C}hi\u{201D};\nq\nsay \u{201C}hi\u{201D};\n",
                'say "hi";',
                'say "ok";',
            ],
        ];

        foreach ($cases as $name => [$stage, $content, $old, $new]) {
            self::assertInstanceOf(MatchStage::class, $stage);
            $offsets = array_map(static fn ($c): int => $c->offset, $stage->find($content, $old, $new));
            self::assertGreaterThanOrEqual(2, count($offsets), "{$name}: fixture must offer at least two candidates to pin emission order");
            $sorted = $offsets;
            sort($sorted);
            self::assertSame($sorted, $offsets, "{$name}: candidates arrive ascending, so distinct() skips the sort");
        }
    }

    /**
     * sugar-diff-010: the structural half of the ascending-emit pin — the
     * usort inside distinct() must stay behind the pre-sorted detection, not
     * run unconditionally against every match.
     */
    public function testDistinctSortsOnlyWhenAStageBreaksTheAscendingPromise(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/Edit/EditMatcher.php');
        $start = strpos($src, 'private static function distinct(');
        $end = strpos($src, 'private static function listLines');
        self::assertIsInt($start);
        self::assertIsInt($end);
        $body = substr($src, $start, $end - $start);

        self::assertSame(
            1,
            preg_match('/if \(!\$ascending\) \{\s*usort\(/s', $body),
            '-010: the usort is guarded by ascending detection; restoring the unconditional sort reddens this pin',
        );
    }

    /**
     * sugar-diff-010: the count substr_count answers is the count the
     * candidate loop used to count — non-overlapping occurrences, one hit
     * applying correctly at its place despite carrying no position.
     */
    public function testTheExactCountIsTheNonOverlappingOccurrenceCount(): void
    {
        self::assertSame(2, EditMatcher::new()->match('aaaa', 'aa', 'b')?->count, 'aa in aaaa: two non-overlapping hits');

        $content = str_repeat('x', 10000);
        $match = EditMatcher::new()->match($content, 'xx', 'y');
        self::assertNotNull($match);
        self::assertTrue($match->isExact());
        self::assertSame(5000, $match->count);
        self::assertNull($match->offset, 'an exact match is applied by value, so no position is recovered');

        $single = EditMatcher::new()->match("alpha\nTARGET beta\nomega\n", 'TARGET beta', 'CHANGED beta');
        self::assertNotNull($single);
        self::assertSame(1, $single->count, 'a count-1 exact match applies correctly');
        self::assertSame("alpha\nCHANGED beta\nomega\n", $single->applyTo("alpha\nTARGET beta\nomega\n"));
    }

    /**
     * sugar-diff-024: a refused match is evidence for the error message, not
     * an edit. Before the guard, applyTo() fell into the by-value arm (the
     * refusal carries no offset) and str_replaced the model's `old_string`
     * over EVERY occurrence the matcher had just refused. The predicate and
     * the guard behind it are pinned together.
     */
    public function testApplyToOnAnAmbiguousRefusalThrowsAndNamesTheKind(): void
    {
        $content = "  a();\n  b();\n    a();\n    b();\n";
        $match = self::match($content, " a();\n b();", " x();\n y();");

        self::assertTrue($match->isRefused(), 'the predicate still reports the refusal');

        try {
            $match->applyTo($content);
            self::fail('applyTo() must refuse a refused match');
        } catch (\LogicException $e) {
            self::assertStringContainsString('refused ambiguity match', $e->getMessage(), 'the message names the refusal kind');
            self::assertStringContainsString('it matches 2 places', $e->getMessage(), 'the refusal sentence rides along');
        }
    }

    /** sugar-diff-024: the other refusal kind gets its own named throw. */
    public function testApplyToOnADisproportionateRefusalThrowsAndNamesTheKind(): void
    {
        $old = implode("\n", ['begin', 'l1', 'l2', 'l3', 'l4', 'l5', 'l6', 'l7', 'end']);
        $content = implode("\n", ['begin', 'l1', 'l2', 'l3', 'l4', 'l5', 'l6', 'l7', 'x1', 'x2', 'x3', 'end', '']);

        $match = self::match($content, $old, 'replacement');
        self::assertTrue($match->isRefused());

        try {
            $match->applyTo($content);
            self::fail('applyTo() must refuse a refused match');
        } catch (\LogicException $e) {
            self::assertStringContainsString('refused disproportion match', $e->getMessage());
            self::assertStringContainsString('too different to apply', $e->getMessage());
        }
    }

    /**
     * sugar-diff-011/018: the BOM domain is bound to the match. A fuzzy match
     * made against BOM-prefixed bytes records the state, its offset is a
     * position in the stripped body, and applyTo() hands back the RAW domain
     * byte-exactly (mark preserved, edit at the proven place); the same chain
     * run on BOM-less bytes stays byte-exact in its own domain.
     */
    public function testABomPrefixedFileMatchesInStrippedCoordsAndAppliesByteExactOnRaw(): void
    {
        $body = "x  =  1;\n";
        $raw = IndentShift::BOM . $body;

        $match = self::match($raw, 'x = 1;', 'x = 3;');
        self::assertSame(EditMatcher::STAGE_WHITESPACE, $match->stage);
        self::assertTrue($match->bomPresent, 'the matched domain is recorded on the match');
        self::assertSame(0, $match->offset, 'the offset is in the stripped body, not counted past the mark');
        self::assertSame(IndentShift::BOM . "x = 3;\n", $match->applyTo($raw));

        $plain = self::match($body, 'x = 1;', 'x = 3;');
        self::assertFalse($plain->bomPresent);
        self::assertSame("x = 3;\n", $plain->applyTo($body));
    }

    /**
     * sugar-diff-018 polarity: the BOM mark inside `old_string` (a model that
     * echoed the U+FEFF it saw on line 1) is stripped for matching, and the
     * recorded domain is the FILE's, not the old_string's.
     */
    public function testABomInsideOldStringMatchesWithTheFilesOwnDomain(): void
    {
        $noMark = "alpha\nTARGET beta\n";
        $match = self::match($noMark, IndentShift::BOM . 'TARGET beta', 'CHANGED beta');
        self::assertSame(EditMatcher::STAGE_EXACT, $match->stage);
        self::assertSame('TARGET beta', $match->oldString, 'the mark is stripped from the model side too');
        self::assertFalse($match->bomPresent, 'the file never carried a mark');
        self::assertSame("alpha\nCHANGED beta\n", $match->applyTo($noMark));

        $withMark = IndentShift::BOM . $noMark;
        $marked = self::match($withMark, IndentShift::BOM . 'TARGET beta', 'CHANGED beta');
        self::assertTrue($marked->bomPresent);
        self::assertSame(IndentShift::BOM . "alpha\nCHANGED beta\n", $marked->applyTo($withMark));
    }

    /**
     * sugar-diff-011: crossing the domain downward — a match made against
     * BOM-prefixed bytes handed the stripped body — throws instead of
     * silently placing the edit three bytes late.
     */
    public function testApplyToOnStrippedBytesForABomMatchThrows(): void
    {
        $body = "x  =  1;\n";
        $match = self::match(IndentShift::BOM . $body, 'x = 1;', 'x = 3;');

        try {
            $match->applyTo($body);
            self::fail('applyTo() must refuse bytes outside the matched BOM domain');
        } catch (\LogicException $e) {
            self::assertStringContainsString('made against BOM-prefixed bytes to BOM-less bytes', $e->getMessage());
        }
    }

    /** sugar-diff-011: the same hazard upward, with the message mirrored. */
    public function testApplyToOnBomPrefixedBytesForABomlessMatchThrows(): void
    {
        $body = "x  =  1;\n";
        $match = self::match($body, 'x = 1;', 'x = 3;');

        try {
            $match->applyTo(IndentShift::BOM . $body);
            self::fail('applyTo() must refuse bytes outside the matched BOM domain');
        } catch (\LogicException $e) {
            self::assertStringContainsString('made against BOM-less bytes to BOM-prefixed bytes', $e->getMessage());
        }
    }

    /**
     * sugar-diff-018: direct byte pins for the BOM helpers, in the mutation-
     * pair style of the CRLF pins — each rule fires only on a LEADING mark.
     */
    public function testHasBomRecognisesOnlyTheLeadingMark(): void
    {
        self::assertTrue(IndentShift::hasBom(IndentShift::BOM . 'x'));
        self::assertFalse(IndentShift::hasBom('x'));
        self::assertFalse(IndentShift::hasBom(''));
        self::assertFalse(IndentShift::hasBom('body' . IndentShift::BOM . 'tail'), 'a mid-file mark is content, not a mark');
        self::assertFalse(IndentShift::hasBom("\xEF\xBB"), 'two of the three bytes are not a mark');
    }

    /** sugar-diff-018: stripBom's byte pins — only a leading mark is removed. */
    public function testStripBomRemovesOnlyALeadingMark(): void
    {
        self::assertSame('body', IndentShift::stripBom(IndentShift::BOM . 'body'));
        self::assertSame('body', IndentShift::stripBom('body'), 'a mark-less file is returned untouched');
        self::assertSame('', IndentShift::stripBom(IndentShift::BOM));
        self::assertSame('x' . IndentShift::BOM, IndentShift::stripBom('x' . IndentShift::BOM));
    }

    /**
     * sugar-diff-018: inheritBom's polarity pair — it mirrors an existing
     * mark, never doubles one, and a BOM-less file never gains a mark.
     */
    public function testInheritBomMirrorsAnExistingMarkAndNeverAddsOne(): void
    {
        self::assertSame(IndentShift::BOM . 'r', IndentShift::inheritBom(IndentShift::BOM . 'f', 'r'));
        self::assertSame('r', IndentShift::inheritBom('f', 'r'), 'a BOM-less file never gains a mark');
        self::assertSame(IndentShift::BOM . 'r', IndentShift::inheritBom(IndentShift::BOM . 'f', IndentShift::BOM . 'r'), 'doubling is corruption');
        self::assertSame('r', IndentShift::inheritBom('', 'r'));
    }

    /**
     * sugar-diff-018: the empty-old-string guard at the top of match() (and
     * its BOM-only twin after the strip) — grep-proven unpinned before this.
     */
    public function testAnEmptyOldStringIsNeverAMatch(): void
    {
        self::assertNull(EditMatcher::new()->match("alpha\nbeta\n", '', 'new'));
        self::assertNull(EditMatcher::new()->match("alpha\nbeta\n", IndentShift::BOM, 'new'), 'a BOM-only old_string strips to empty');
    }

}
