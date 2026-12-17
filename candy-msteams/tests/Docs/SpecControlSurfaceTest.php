<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Docs;

use CandyCode\Bundles\MsTeams\MsTeams\Cards;
use CandyCode\Bundles\MsTeams\MsTeams\Jwt;
use CandyCode\Bundles\MsTeams\Support\QueueGate;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use PHPUnit\Framework\TestCase;

/**
 * candy-msteams-STEP-06 (findings candy-msteams-006/-013/-014/-015/-023):
 * docs/SPEC.md §9.x and §8.1 once carried control-surface numbers that ran
 * against the shipped code — §9.5 credited bindings with the SEEN ledger's
 * 7-day keep (the binding keep is 180 days), §9.2 called `queue` the default
 * (the router's fallback is `steer`), §9.6 spelled the card vocabulary
 * `reject` with `deny` as its alias (the typed/echoed words are
 * `once|always|deny`, and `deny` maps to an internal `reject`), and §8.1
 * claimed replay was checked (there is deliberately no `jti` cache). Those
 * rows are cured; this guard re-derives every figure from the shipped
 * constants, source sites and parse behavior so none can drift back under
 * the doc's feet (same law as SpecPairingLawTest for §7.3).
 */
final class SpecControlSurfaceTest extends TestCase
{
    private const SPEC = __DIR__ . '/../../docs/SPEC.md';

    public function testSectionNineFiveStatesBothKeepsAndTheCadence(): void
    {
        $section = $this->section('§9.5');

        // The horizons are constants/defaults; move the SPEC row with the code.
        self::assertSame(180, SessionMap::BINDING_KEEP_DAYS, 'this guard\'s "180-day" phrasing assumes the shipped binding keep; move the SPEC row with the constant');
        self::assertSame(
            7,
            (new \ReflectionMethod(SessionMap::class, 'pruneSeen'))->getParameters()[0]->getDefaultValue(),
            'this guard\'s "7-day keep" phrasing assumes the seen-prune default; move the SPEC row with the default',
        );
        self::assertSame(
            SessionMap::BINDING_KEEP_DAYS,
            (new \ReflectionMethod(SessionMap::class, 'pruneBindings'))->getParameters()[0]->getDefaultValue(),
            'pruneBindings must keep defaulting to BINDING_KEEP_DAYS — the SPEC row names that constant',
        );

        self::assertStringContainsString('180-day keep', $section, '§9.5 must state the binding keep the constant carries');
        self::assertStringContainsString('7-day keep', $section, '§9.5 must state the seen-ledger keep the default carries');
        self::assertStringContainsString('6 h', $section, '§9.5 must state the prune cadence');
        self::assertStringNotContainsString(
            '7-day keep)',
            $section,
            'the old parenthetical folded the 7-day SEEN keep onto the binding prune — the two keeps must stay separate clauses',
        );

        // The cadence is a literal at the channel root; the row says 6 h.
        $channel = (string) \file_get_contents(\dirname(__DIR__, 2) . '/src/MsTeamsChannel.php');
        self::assertMatchesRegularExpression(
            '/addPeriodicTimer\(21600\.0/',
            $channel,
            '§9.5\'s "6 h cadence" assumes the 21600 s periodic prune tick; move the SPEC row with the timer',
        );
    }

    public function testSectionNineTwoNamesSteerAsTheDefaultWithTheGateFigures(): void
    {
        $section = $this->section('§9.2');

        self::assertStringContainsString('`steer` — the default', $section, '§9.2 must name steer first, as the shipped fallback does');
        self::assertStringNotContainsString('`queue` — the default', $section, 'queue is the idle/no-mention mode, never the configured default');

        $router = (string) \file_get_contents(\dirname(__DIR__, 2) . '/src/Bridge/ConversationRouter.php');
        self::assertMatchesRegularExpression(
            "/\\\$this->policy\\['queue'\\]\\['mode'\\] \\?\\? 'steer'/",
            $router,
            '§9.2\'s default assumes the router\'s ?? \'steer\' fallback; move the SPEC row with the policy read',
        );

        self::assertSame(500, QueueGate::DEFAULT_DEBOUNCE_MS, 'this guard\'s "500 ms" phrasing assumes the shipped debounce default; move the SPEC row with the constant');
        self::assertSame(20, QueueGate::DEFAULT_MAX_PENDING, 'this guard\'s "cap 20" phrasing assumes the shipped pending cap; move the SPEC row with the constant');
        self::assertStringContainsString('500 ms', $section, '§9.2 must state the debounce window the constant carries');
        self::assertStringContainsString('cap 20', $section, '§9.2 must state the pending cap the constant carries');
    }

    public function testSectionNineSixVocabularyMatchesTheShippedVerdictMap(): void
    {
        $section = $this->section('§9.6');

        // The typed/echoed words are the VERDICTS keys, in order.
        self::assertSame(
            ['once', 'always', 'deny'],
            \array_keys(Cards::VERDICTS),
            'this guard\'s vocabulary row assumes the once|always|deny keys; move the SPEC row with the map',
        );
        self::assertStringContainsString('`once | always | deny`', $section, '§9.6 must state the vocabulary the map carries');
        self::assertStringContainsString('internal `reject`', $section, '§9.6 must keep naming reject as the internal verdict deny maps to');
        self::assertSame('reject', Cards::VERDICTS['deny'], 'the doc\'s "deny maps to reject" row assumes this mapping; move the SPEC row with the map');
    }

    public function testTheApproveDoorsBehaveTheWaySectionNineSixStates(): void
    {
        // candy-msteams-015: the old row ran the alias backwards for the bare
        // path. Live behavior, both doors:
        self::assertSame(
            ['askId' => 'ask_1', 'verdict' => 'once'],
            Cards::parseTextApprove('/approve ask_1'),
            'a bare /approve is an explicit typed act and keeps its once default',
        );
        self::assertSame(
            ['askId' => 'ask_1', 'verdict' => 'reject'],
            Cards::parseTextApprove('/approve ask_1 deny'),
            'typed deny must land on the internal reject verdict, not once',
        );
        self::assertNull(
            Cards::parseTextApprove('/approve ask_1 reject'),
            'reject is internal vocabulary — the typed door accepts only once|always|deny',
        );
        self::assertNull(
            Cards::parseSubmitValue([Cards::DATA_KEY => 'ask_1']),
            'SEC-8: a card submit with no verdict word fails CLOSED — it must not resolve to once',
        );
        self::assertSame(
            'reject',
            Cards::parseSubmitValue([Cards::DATA_KEY => 'ask_1', 'verdict' => 'deny'])['verdict'],
            'the echoed deny word maps to reject on the submit door too',
        );
    }

    public function testSectionEightOneStatesTheReplayPostureAndLeeway(): void
    {
        $section = $this->section('§8.1');

        self::assertSame(60, Jwt::CLOCK_LEEWAY_SECONDS, 'this guard\'s "60-second leeway" phrasing assumes the shipped clock leeway; move the SPEC row with the constant');
        self::assertStringContainsString('60-second', $section, '§8.1 must state the leeway the constant carries');
        self::assertStringContainsString('jti', $section, '§8.1 must name the replay-cache absence, not claim replay is checked');
        self::assertStringNotContainsString('signature verification + issuer + audience + expiry + replay', $section, 'replay is NOT one of the checks; the row that listed it as one is the defect this guard pins cured');
    }

    /** The named section's body, up to the next `## §` heading. */
    private function section(string $heading): string
    {
        $spec = (string) \file_get_contents(self::SPEC);
        $start = \strpos($spec, '## ' . $heading);
        self::assertNotFalse($start, "SPEC keeps its {$heading} heading — this guard is meaningless without it");

        $rest = \substr($spec, $start + 1);
        $end = \strpos($rest, "\n## §");
        self::assertNotFalse($end, "SPEC keeps a heading after {$heading} to bound the section");

        return \substr($rest, 0, $end);
    }
}
