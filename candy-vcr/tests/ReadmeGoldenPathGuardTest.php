<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Tripwire for the cv-S10 maintenance block: the README must never name a
 * golden file that does not exist on disk.
 *
 * `tests/fixtures/session.roundtrip.golden` was a phantom — the round-trip
 * pins have always lived in test code (CoreEmitterRoundTripTest,
 * CassetteHeaderThemeRoundTripTest, DecompilerRoundTripTest), never as
 * fixtures — and the create-only re-record recipe told readers to `rm` a
 * file that was never there. These guards re-derive every
 * `tests/fixtures/*.golden` mention in the README against the fixtures
 * directory, so a reintroduced phantom path goes red.
 */
final class ReadmeGoldenPathGuardTest extends TestCase
{
    private const README = __DIR__ . '/../README.md';

    public function testReadmeNamesNoPhantomRoundtripGolden(): void
    {
        $readme = (string) file_get_contents(self::README);

        self::assertStringNotContainsString('roundtrip.golden', $readme);
    }

    public function testRefreshScriptNamesNoPhantomRoundtripGolden(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../scripts/refresh-goldens.php');

        self::assertStringNotContainsString('roundtrip.golden', $script);
    }

    public function testEveryFixturesGoldenNamedByReadmeExists(): void
    {
        $readme = (string) file_get_contents(self::README);
        preg_match_all('#tests/fixtures/[A-Za-z0-9._-]+\.golden#', $readme, $matches);

        self::assertNotEmpty($matches[0], 'the README should document at least one golden fixture');

        foreach (array_unique($matches[0]) as $relative) {
            self::assertFileExists(
                \dirname(__DIR__) . '/' . $relative,
                "README names a golden that does not exist on disk: {$relative}",
            );
        }
    }

    public function testRoundtripPinsLiveInTestCodeNotFixtures(): void
    {
        // The truth the README now states: round-trip coverage ships as
        // three test files pinning inline expectations, not as golden files.
        foreach ([
            'CoreEmitterRoundTripTest.php',
            'Format/CassetteHeaderThemeRoundTripTest.php',
            'Tape/DecompilerRoundTripTest.php',
        ] as $file) {
            self::assertFileExists(__DIR__ . '/' . $file);
        }
    }
}
