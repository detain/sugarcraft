<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the lib-local suite figure pair advertised in README.md.
 *
 * candy-files runs its suite lib-local and its totals are not part of the
 * repository-wide pinned count, so the README pair used to be hand-typed —
 * and it silently drifted (README said 618/10308 while the real suite ran
 * 627/10449). This test makes the advertised promise mechanically true: the
 * README numeral pair and the committed artifact at tests/Config/suite-figure.json
 * must state the same pair, and the artifact must be well-formed.
 *
 * Parse-and-compare only: the guard never shells out to PHPUnit from inside
 * the suite. The artifact carries the totals of the last real
 * `vendor/bin/phpunit` run in this directory, the same maintained-artifact
 * shape the flagship uses for its assertions axis
 * (candy-code/tests/Config/ReadmeSuiteFigureDriftTest.php).
 *
 * Related: candy-files-STEP-03.
 */
final class SuiteFigureDriftTest extends TestCase
{
    /** README band shape "- <n> tests / <m> assertions — ..."; the pair is asserted, never quoted here. */
    private const README_PATH = __DIR__ . '/../README.md';

    private const ARTIFACT_PATH = __DIR__ . '/Config/suite-figure.json';

    private const PAIR_PATTERN = '/- (\d+) tests \/ (\d+) assertions/';

    public function testTheCommittedArtifactIsWellFormed(): void
    {
        $contents = @file_get_contents(self::ARTIFACT_PATH);
        $this->assertIsString(
            $contents,
            'the committed suite figure artifact is missing; candy-files totals live only in README.md otherwise'
        );

        $decoded = json_decode($contents, true);
        $this->assertIsArray($decoded, 'the suite figure artifact is not valid JSON');

        $this->assertIsInt($decoded['tests'] ?? null);
        $this->assertIsInt($decoded['assertions'] ?? null);
        $this->assertGreaterThan(0, $decoded['tests']);
        $this->assertGreaterThan(0, $decoded['assertions']);
    }

    public function testTheReadmePairMatchesTheCommittedArtifact(): void
    {
        $readme = (string) file_get_contents(self::README_PATH);

        $matches = [];
        preg_match_all(self::PAIR_PATTERN, $readme, $matches, PREG_SET_ORDER);
        $this->assertCount(
            1,
            $matches,
            'README must carry exactly one "<n> tests / <m> assertions" pair; the advertised band moved or duplicated'
        );

        $artifact = json_decode((string) file_get_contents(self::ARTIFACT_PATH), true);

        $this->assertSame(
            (int) $artifact['tests'],
            (int) $matches[0][1],
            'README test count drifted from the committed suite figure artifact'
        );
        $this->assertSame(
            (int) $artifact['assertions'],
            (int) $matches[0][2],
            'README assertion count drifted from the committed suite figure artifact'
        );
    }

    public function testTheReadmePairIsAdvertisedAsGuarded(): void
    {
        $readme = (string) file_get_contents(self::README_PATH);

        $this->assertTrue(str_contains($readme, 'tests/SuiteFigureDriftTest.php'));
        $this->assertTrue(str_contains($readme, 'tests/Config/suite-figure.json'));
        $this->assertFalse(
            str_contains($readme, 'hand-typed'),
            'the README must not advertise the pair as hand-typed now that a guard pins it'
        );
    }
}
