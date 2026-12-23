<?php

/**
 * candy-tetris/tests/ConvHygieneTest.php
 */

declare(strict_types=1);

namespace SugarCraft\Tetris\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Convention hygiene, pinned (candy-tetris-076/-078/-080): the shapes a
 * reviewer should never have to re-find. Files here fail loudly at the
 * convention, not three reads later.
 *
 *  - declare-first: `declare(strict_types=1);` is the first statement of
 *    every src file — the leading docblock rides AFTER it (the P2-era
 *    KeyMap shape was the verified pattern; five Support files predated
 *    it and are now reflowed).
 *  - every private function carries its own header: no orphaned
 *    docblocks adrift above the wrong body, no headerless methods (the
 *    pre-MA-23 block sat above handleIntro while stepGame ran bare).
 *  - Game::mutate is public BY CONTRACT, not by accident: the docblock
 *    carries @internal, names the one friend that blocks protected
 *    (VsGame's seat bookkeeping), and this census proves the friend
 *    sites are still there — delete them, and the honest next step is
 *    visibility, which this test will then demand a rewrite of, not a
 *    silent drift.
 */
final class ConvHygieneTest extends TestCase
{
    /** @return list<string> */
    private static function srcFiles(): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../src'));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        self::assertNotEmpty($files, 'the src census found no files at all');

        return $files;
    }

    public function testEverySrcFileDeclaresStrictTypesAsItsFirstStatement(): void
    {
        foreach (self::srcFiles() as $file) {
            $lines = explode("\n", (string) file_get_contents($file));
            $name = basename($file);
            self::assertSame('<?php', $lines[0], "$name must open with the PHP tag");
            self::assertSame('', $lines[1], "$name keeps one blank line after the tag");
            self::assertSame(
                'declare(strict_types=1);',
                $lines[2],
                "$name must declare strict types before any docblock or namespace (candy-tetris-080)",
            );
        }
    }

    public function testTheOrphanedDispatchHeaderCameHomeAndMutateCarriesItsContract(): void
    {
        $game = (string) file_get_contents(__DIR__ . '/../src/Game.php');

        // -076: the pre-MA-23 block moved to the body it describes.
        self::assertStringNotContainsString(
            'pre-MA-23 dispatch body, unchanged',
            $game,
            'the orphaned header must not float above handleIntro again (candy-tetris-076)',
        );
        $home = strpos($game, 'The live dispatch body');
        $step = strpos($game, 'private function stepGame');
        self::assertNotFalse($home, 'stepGame must carry the dispatch header it was orphaned from');
        self::assertNotFalse($step);
        self::assertLessThan($step, $home, 'the header sits above its own function');
        self::assertLessThan(400, $step - $home, 'the header belongs to stepGame, not to some body between');

        // -078: the contract is written where the visibility cannot go.
        $internal = strpos($game, '@internal Model plumbing only');
        $mutate = strpos($game, 'public function mutate');
        self::assertNotFalse($internal, 'mutate must state its @internal contract');
        self::assertNotFalse($mutate);
        self::assertLessThan($mutate, $internal, 'the contract rides mutate\'s own docblock');
        $contract = substr($game, $internal, $mutate - $internal);
        self::assertStringNotContainsString('function ', $contract, 'nothing but the docblock separates them');
        self::assertStringContainsString('VsGame', $contract, 'the friend that blocks protected is named');
        self::assertStringContainsString('garbageStream', $contract, 'why the canonical trait cannot host Game is stated');
    }

    /**
     * candy-tetris-037/-041/-009/-001 (STEP-37): the README's own standard is
     * "piece" (24+ uses); the one prose seat that said "tetromino" was fixed
     * to match. Pin the vocabulary so a re-introduction goes red here, not in
     * the next review round. The seat bans the PROSE word and exempts class
     * names and citations, so the guard reads the README with its code
     * stripped: naming the public enum (`Tetromino::color()`) or a test file
     * (`tests/TetrominoTest.php`) is legal copy, calling a piece a tetromino
     * in a sentence is not.
     */
    public function testTheReadmeSaysPieceNotTetromino(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        self::assertNotSame('', $readme, 'the README census found an empty file');

        // The two prose pins also prove the strip left the document standing:
        // an unbalanced fence would empty $prose and make the ban vacuous.
        $prose = self::readmeProse($readme);
        self::assertStringContainsString(
            'per-piece background style',
            $prose,
            'the fixed seat keeps its meaning after the sweep (candy-tetris-037)',
        );
        self::assertStringContainsString(
            'ghost-piece',
            $prose,
            'the compound term the same sentence carries is untouched',
        );

        self::assertStringNotContainsString(
            'tetromino',
            strtolower($prose),
            'prose says "piece"; "tetromino" is retired from the README prose (candy-tetris-041)',
        );
        self::assertGreaterThanOrEqual(
            24,
            preg_match_all('/piece/i', $readme),
            'the document\'s own standard is "piece" — if this floor ever breaks, the sweep lost its anchor (candy-tetris-009)',
        );
    }

    public function testTheTetrominoBanExemptsACitationButNotAProseUse(): void
    {
        $citation = "Colour comes from `Tetromino::color()`; see `tests/TetrominoTest.php`.\n"
            . "```php\n\$shape = Tetromino::I;\n```\n";
        self::assertStringNotContainsString(
            'tetromino',
            strtolower(self::readmeProse($citation)),
            'a cited class name must not trip the ban — the exemption the seat grants has to live in the guard',
        );

        self::assertStringContainsString(
            'tetromino',
            strtolower(self::readmeProse("The tetromino sits on the board.\n")),
            'a prose use must survive the strip, or the ban has nothing to read',
        );
    }

    /**
     * The README's prose with its code removed: fenced blocks and inline
     * backtick spans carry identifiers, and identifiers are what candy-tetris-041
     * exempts from the vocabulary ban.
     */
    private static function readmeProse(string $readme): string
    {
        $prose = (string) preg_replace('/^```.*?^```[^\r\n]*\r?\n?/ms', '', $readme);

        return (string) preg_replace('/`[^`\r\n]*`/', '', $prose);
    }

    public function testTheFriendAccessTheContractNamesStillExists(): void
    {
        $vs = (string) file_get_contents(__DIR__ . '/../src/VsGame.php');

        // VsGame::mutate is private; every public-game mutate call in this
        // file is the seat bookkeeping the @internal contract exempts.
        // If this census ever answers zero, tighten Game::mutate to
        // protected and update the contract — do not let it go stale.
        $friend = preg_match_all(
            '/\$(?:freshPair|pausedPlayer|finalPlayer|overPlayer|overComputer|stepped|grown|computer|player)\b[^=\n]*->mutate\(/',
            $vs,
        );
        self::assertGreaterThanOrEqual(5, $friend, 'the documented friend sites vanished — revisit visibility');
    }
}
