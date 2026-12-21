<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\Edit\EditMatcher;
use SugarCraft\Diff\Reader\ScanRowKind;
use SugarCraft\Diff\Reader\UnifiedScan;

/**
 * Documentation is a pinned surface. These arms guard the literals the
 * docs-fix-era review found false: the invented elision-less hunk header,
 * the founding claim that every SugarCraft patch surface shares this one
 * implementation, phantom {@see} targets, the README quickstart's rendered
 * output, and the absence of the `Patch`/`Edit\*` families from a surface that
 * documents every other public class. They re-derive from the shipped files
 * (and the engine itself — constants, enum cases, the matcher's stage list) so
 * a future edit that reintroduces any of those shapes, or retunes a number the
 * prose quotes, goes red here, not in a human review.
 */
final class DocsTruthTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    /** The shape the library NEVER emits: GNU and git both drop a `,1` count. */
    private const FALSE_ELISION_LITERAL = '@@ -1,1 +1,1 @@';

    /** The overclaim the docs-fix era deleted (only the scan half unifies; the gutter view stays app-side). */
    private const FALSE_SHARED_CLAIM = 'shares one faithful implementation';

    /** M1: the Fidelity bullet's generalisation the scanner does not honour. */
    private const FALSE_EXTENDED_HEADER_CLAIM = 'extended header lines scan as file headers';

    /** sugar-diff-026: live git quotes the WHOLE label — prefix included. */
    private const FALSE_PREFIX_OUTSIDE_CLAIM = 'keeps the prefix outside';

    /** How the README's prose spells a small count. */
    private const NUMERALS = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'];

    private static function readme(): string
    {
        return (string) file_get_contents(self::ROOT . '/README.md');
    }

    /**
     * Every doc surface this guard family pins: the lib README always, plus
     * the repo-root docs/_data body — which only exists in a monorepo
     * checkout. In a standalone split-repo clone the arms run README-only
     * instead of going red on a missing-file warning (sugar-diff-012); the
     * monorepo keeps its fail-loud drift behaviour.
     *
     * @return non-empty-list<string>
     */
    private static function docsSurfaces(): array
    {
        $path = self::ROOT . '/../docs/_data/sugar-diff.body.html';
        if (!is_file($path)) {
            return [self::readme()];
        }

        return [self::readme(), (string) file_get_contents($path)];
    }

    public function test_the_docs_never_print_the_elision_less_hunk_header(): void
    {
        foreach (self::docsSurfaces() as $index => $document) {
            self::assertStringNotContainsString(
                self::FALSE_ELISION_LITERAL,
                $document,
                "document {$index} teaches a header shape the writer never emits",
            );
        }
    }

    public function test_the_readme_quickstart_output_is_what_the_engine_renders(): void
    {
        $expected = "--- a/file.txt\n+++ b/file.txt\n@@ -1 +1 @@\n-Hello World\n+Hello PHP\n";

        self::assertSame($expected, Diff::compute("Hello World\n", "Hello PHP\n")->unified('file.txt'));

        foreach (self::docsSurfaces() as $document) {
            self::assertStringContainsString("// @@ -1 +1 @@\n// -Hello World\n// +Hello PHP", $document);
        }
    }

    public function test_the_docs_do_not_claim_one_shared_surface_implementation(): void
    {
        self::assertStringNotContainsString(self::FALSE_SHARED_CLAIM, self::readme());
        // …and both docs now state the D1a fold as LANDED: the gutter
        // delegates, so the old own-copy disclosure must be gone while
        // delegation wording is present in every doc surface.
        foreach (self::docsSurfaces() as $document) {
            self::assertStringNotContainsString(
                'keeps its own copy',
                $document,
                'the pre-fold own-copy disclosure must not survive the landed D1a fold',
            );
            self::assertTrue(
                stripos($document, 'delegat') !== false,
                'the docs must state the DiffGutter delegation as landed',
            );
        }
    }

    public function test_the_readme_states_the_true_extended_header_rule(): void
    {
        // The scanner recognises `diff `, `index ` and out-of-hunk `--- `/
        // `+++ ` only; `similarity index`/`rename from`/`old mode` rows carry
        // none of those prefixes, so the old blanket claim was false and the
        // corrected rule must stay on one physical line (the wrap-sensitive
        // needle below).
        $readme = self::readme();

        self::assertStringNotContainsString(self::FALSE_EXTENDED_HEADER_CLAIM, $readme);
        self::assertStringContainsString(
            'scanned as unnumbered out-of-hunk rows',
            $readme,
            'the corrected extended-header rule must live in the README, unwrapped',
        );
    }

    public function test_the_docs_do_not_claim_git_keeps_the_prefix_outside_the_quotes(): void
    {
        // sugar-diff-026: live git 2.43 emits '--- "a/w\"ird.txt"' — the
        // a//b/ prefix rides INSIDE the quoted label, so the old README claim
        // taught a divergence that does not exist. The false literal must
        // never return to a doc surface; the tie-disclosure counterpart
        // (sugar-diff-030) must stay in the README.
        foreach (self::docsSurfaces() as $document) {
            self::assertStringNotContainsString(
                self::FALSE_PREFIX_OUTSIDE_CLAIM,
                $document,
                'git quotes the whole label including the prefix — the probe is pinned in tests/Writer/UnifiedFormatQuotingTest.php',
            );
        }

        self::assertStringContainsString(
            'byte-applied',
            self::readme(),
            'the tie-placement divergence disclosure must stay on the README surface',
        );
    }

    public function test_the_source_carries_no_phantom_method_sees_targets(): void
    {
        // Diff retains hunks as a readonly PROPERTY and materializes the row
        // sequence through the derived lines() accessor (sugar-diff-021-era);
        // an unresolvable {@see} is a docs time-bomb — neither the never-
        // existing bare-method spellings nor the pre-laziness property shape
        // may creep back into a docblock.
        $phantoms = ['{@see hunks()}', '{@see unified()}', '{@see Diff::$lines}'];

        foreach (self::sourceFiles() as $file => $text) {
            foreach ($phantoms as $phantom) {
                self::assertStringNotContainsString($phantom, $text, $file);
            }
        }
    }

    /** @return array<string,string> every shipped source file, keyed by path */
    private static function sourceFiles(): array
    {
        $files = [];
        $walk = static function (string $dir) use (&$walk, &$files): void {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_dir($path)) {
                    $walk($path);
                } elseif (str_ends_with($path, '.php')) {
                    $files[$path] = (string) file_get_contents($path);
                }
            }
        };
        $walk(self::ROOT . '/src');

        self::assertGreaterThan(5, count($files), 'the source walk must see the shipped files');

        return $files;
    }

    public function test_the_readme_numerals_match_the_shipped_constants(): void
    {
        // sugar-diff-STEP-20 re-armed these: the README quotes the budgets and
        // the gates as NUMERALS, so a retuned constant (or a renamed default)
        // must move the prose in the same commit instead of leaving a doc that
        // teaches a number the engine no longer uses.
        $readme = self::readme();

        self::assertStringContainsString(
            'DEFAULT_CONTEXT_LINES` = ' . DiffOptions::DEFAULT_CONTEXT_LINES,
            $readme,
            'the context default the README quotes is the shipped constant',
        );

        foreach ([
            'DEFAULT_MAX_LCS_CELLS' => DiffOptions::DEFAULT_MAX_LCS_CELLS,
            'DEFAULT_MAX_MYERS_CELLS' => DiffOptions::DEFAULT_MAX_MYERS_CELLS,
        ] as $name => $cells) {
            // The prose groups the six-figure budgets with a space, so the pin
            // derives the same spelling rather than hard-coding a literal.
            $spelled = number_format($cells, 0, ',', ' ');

            self::assertStringContainsString(
                $name . '` = ' . $spelled,
                $readme,
                $name . ' moved out of the README',
            );

            foreach (self::docsSurfaces() as $index => $document) {
                self::assertStringContainsString(
                    $spelled,
                    $document,
                    'document ' . $index . ' never carries the ' . $name . ' budget',
                );
            }
        }

        self::assertStringContainsString(
            'the ' . UnifiedScan::MAX_LINE_NUMBER_DIGITS . '-digit start gate',
            $readme,
            'the scanner digit gate is quoted as a numeral in the README',
        );

        self::assertStringContainsString(
            self::NUMERALS[count(ScanRowKind::cases())] . ' unbacked cases',
            $readme,
            'the row-vocabulary case count is spelled out in the README',
        );
    }

    public function test_the_readme_lists_the_edit_chain_in_the_shipped_stage_order(): void
    {
        // sugar-diff-004's acceptance is not just that the chain is named — the
        // ORDER is the documented contract (the strictest stage must get first
        // refusal), so the README's spelled-out chain re-derives from the
        // shipped one. Inserting, renaming or reordering a stage goes red here.
        $stages = EditMatcher::new()->stages();
        $chain = implode(' → ', array_map(static fn (string $s): string => '`' . $s . '`', $stages));

        self::assertStringContainsString(
            $chain,
            self::readme(),
            'the README must spell the shipped chain in the order it runs',
        );

        self::assertStringContainsString(
            self::NUMERALS[count($stages)] . ' shipped stages',
            self::readme(),
            'the chain length the README quotes is the shipped chain',
        );
    }

    public function test_the_docs_never_repeat_the_patch_and_edit_absence(): void
    {
        // sugar-diff-004: two shipped public families had ZERO presence on both
        // hand-written surfaces while candy-code and candy-git consumed them —
        // the absence itself was the doc lie. Every surface must name both
        // families and the one verb that applies an edit.
        foreach (self::docsSurfaces() as $index => $document) {
            foreach (['Patch', 'EditMatcher', 'EditMatch', 'applyTo('] as $needle) {
                self::assertStringContainsString(
                    $needle,
                    $document,
                    'document ' . $index . ' does not document the ' . $needle . ' surface',
                );
            }
        }
    }

    public function test_the_caliber_supersession_marker_survives(): void
    {
        // The reversed zero-anchor rule is corrected by APPENDING a dated
        // supersession (the file's own never-delete law) — the marker is what
        // tells readers the quoted shape is the inverted one.
        $learnings = (string) file_get_contents(self::ROOT . '/CALIBER_LEARNINGS.md');

        self::assertStringContainsString('SUPERSEDED', $learnings);
        self::assertStringContainsString('must never be', $learnings);
    }
}
