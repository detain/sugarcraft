<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Docs;

use CandyCode\Bundles\MsTeams\Support\PairingCodes;
use PHPUnit\Framework\TestCase;

/**
 * candy-msteams-STEP-01 (findings candy-msteams-001/-003): docs/SPEC.md §7.3
 * once claimed codes are "minted by `/pair`" and expire "on a fifteen minute
 * window" — false on both axes. `/pair` is the approver's redeem command
 * (the help row at lang/en.php:39; the stranger's entry is the first-DM
 * notice, `channels.msteams.pairing.code_line`), and the shared-law TTL is
 * one hour (`PairingCodes::TTL_SECONDS` = 3600, mirrored by the README
 * "Pairing and approvers" paragraph). This guard re-derives the section's
 * claims from the shipped constants and the en.php catalog so the doc cannot
 * drift back under the code's feet.
 */
final class SpecPairingLawTest extends TestCase
{
    private const SPEC = __DIR__ . '/../../docs/SPEC.md';

    public function testSpecCarriesNoFifteenMinuteClaimAnywhere(): void
    {
        self::assertStringNotContainsString(
            'fifteen',
            \strtolower((string) \file_get_contents(self::SPEC)),
            'the pairing TTL is one hour in the shipped law; no SPEC row may claim a fifteen-minute window',
        );
    }

    public function testSectionNamesTheRealMintingPathNotTheApproverCommand(): void
    {
        $section = $this->section73();

        self::assertStringContainsString('first DM', $section, 'a stranger\'s first DM mints the code — the section must name that path, not "/pair" as the minter');
        self::assertStringNotContainsString('minted by `/pair`', $section, '/pair is the approver\'s redeem surface, never the minting one');
    }

    public function testTtlAndPendingCapPhrasesAreDerivedFromTheShippedConstants(): void
    {
        self::assertSame(3600, PairingCodes::TTL_SECONDS, 'this guard\'s "one hour" phrasing assumes a 3600s TTL; move the SPEC row with the constant');
        self::assertSame(3, PairingCodes::MAX_PENDING, 'this guard\'s "at most three" phrasing assumes a three-row cap; move the SPEC row with the constant');

        $section = $this->section73();
        self::assertStringContainsString('one hour', $section, '§7.3 must state the TTL the constant carries');
        self::assertStringContainsString('at most three', $section, '§7.3 must state the pending cap the constant carries');
    }

    public function testRedeemSpellingMatchesTheApproverHelpRowInTheCatalog(): void
    {
        $catalog = require \dirname(__DIR__, 2) . '/lang/en.php';
        $help = $catalog['channels.msteams.help.cmd.pair'] ?? '';

        self::assertStringContainsString('/pair approve', $help, 'the help row must keep advertising the redeem shape this guard mirrors into SPEC');
        self::assertStringContainsString('/pair approve', $this->section73(), '§7.3 must name the same redeem command the catalog advertises to approvers');

        $codeLine = $catalog['channels.msteams.pairing.code_line'] ?? '';
        self::assertStringContainsString('expires in 1 hour', $codeLine, 'the requester notice carries the one-hour expiry this guard pins SPEC against');
    }

    public function testReadmeAndSpecAgreeOnTtlAndPendingCap(): void
    {
        $readme = (string) \file_get_contents(\dirname(__DIR__, 2) . '/README.md');

        foreach (['one hour', 'at most three'] as $phrase) {
            self::assertStringContainsString($phrase, $readme, 'the README pairing paragraph must keep the figure this guard cross-checks SPEC against');
            self::assertStringContainsString($phrase, $this->section73(), 'SPEC §7.3 must state the same figure as the README');
        }
    }

    /** The §7.3 body, up to the next section heading. */
    private function section73(): string
    {
        $spec = (string) \file_get_contents(self::SPEC);
        $start = \strpos($spec, '## §7.3');
        self::assertNotFalse($start, 'SPEC keeps its §7.3 heading — this guard is meaningless without it');

        $rest = \substr($spec, $start + 1);
        $end = \strpos($rest, "\n## §");
        self::assertNotFalse($end, 'SPEC keeps a heading after §7.3 to bound the section');

        return \substr($rest, 0, $end);
    }
}
