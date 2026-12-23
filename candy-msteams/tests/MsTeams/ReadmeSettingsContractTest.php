<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeams\Jwt;
use PHPUnit\Framework\TestCase;

/**
 * candy-msteams-STEP-05 (findings candy-msteams-016/-036): the README prose
 * bullet and settings-table row for `access.allowBots`, and the row for
 * `outbound.textChunkLimit`, are the operator-facing contract — and the
 * reader compares raw string literals, so a spelling advertised there that
 * the code does not honour (or a hazard left unstated) silently mis-configures
 * a deployment. This pin keeps the two sides from drifting apart again:
 * every spelling the account reader actually compares must be advertised in
 * BOTH README places, the JSON-boolean hazard must be spelled out, and the
 * chunk-limit sentence must agree with the reader's fallback numbers
 * (floor 100, default 3800) read live out of the source.
 *
 * Finding candy-msteams-005 (rate-limiter bucket eviction) is code-side and
 * owned by candy-msteams-STEP-11; this file deliberately pins nothing from
 * RateLimiter.php.
 */
final class ReadmeSettingsContractTest extends TestCase
{
    public function testEveryComparedBotModeSpellingIsAdvertisedInBothReadmePlaces(): void
    {
        $compared = $this->comparedBotModes();
        self::assertSame(['mentions', 'true'], $compared, 'the reader must compare exactly the literals this guard knows about; if you added a spelling, advertise it in the README rows and update this roster');

        $row = $this->tableRow('access.allowBots');
        $prose = $this->proseBlock('access.allowBots');

        foreach ($compared as $spelling) {
            self::assertStringContainsString('`"' . $spelling . '"`', $row, sprintf('the settings table must advertise the accepted spelling "%s" the reader compares', $spelling));
            self::assertStringContainsString('"' . $spelling . '"', $prose, sprintf('the prose bullet must advertise the accepted spelling "%s" the reader compares', $spelling));
        }

        self::assertStringContainsString('"false"', $row, 'the explicit refuse-all spelling must be advertised in the table row');
        self::assertStringContainsString('"false"', $prose, 'the explicit refuse-all spelling must be advertised in the prose bullet');
        self::assertStringContainsString('case-sensitively', $prose, 'the contract is exact string comparison; the prose must say so');
    }

    public function testTheJsonBooleanHazardIsSpelledOut(): void
    {
        $row = $this->tableRow('access.allowBots');
        $prose = $this->proseBlock('access.allowBots');

        self::assertStringContainsString('"1"', $row, 'the table row must warn that an unquoted JSON true arrives as the string "1"');
        self::assertStringContainsString('"1"', $prose, 'the prose bullet must warn that an unquoted JSON true arrives as the string "1"');
        self::assertStringContainsString('strictest reading', $prose, 'the prose bullet must state the outcome of the hazard: no bot is ever counted');
    }

    public function testTheTextChunkLimitRowAgreesWithTheFallbackNumbersInTheSource(): void
    {
        $source = $this->accountSource();
        $nestedAt = \strpos($source, "\$limit = \$this->nested('outbound', 'textChunkLimit', ");
        self::assertNotFalse($nestedAt, 'the reader must derive textChunkLimit through nested() — if you renamed it, update this guard and the README row together');

        $body = (string) \substr($source, $nestedAt, 400);

        self::assertSame(1, \preg_match("/nested\\('outbound', 'textChunkLimit', (\\d+)\\)/", $body, $nested), 'the nested() default must stay parseable for this guard');
        $default = (int) $nested[1];

        self::assertSame(1, \preg_match('/\$limit >= (\d+)/', $body, $floorMatch), 'the floor leg of the ternary must stay parseable for this guard');
        $floor = (int) $floorMatch[1];

        self::assertSame(1, \preg_match('/\$limit : (\d+);/', $body, $fallbackMatch), 'the fallback leg of the ternary must stay parseable for this guard');
        $fallback = (int) $fallbackMatch[1];

        self::assertSame($default, $fallback, 'the fallback the ternary returns and the nested() default are the same number and the README advertises one default cell');

        $row = $this->tableRow('outbound.textChunkLimit');
        $cells = \explode('|', $row);
        self::assertCount(5, $cells, 'the settings table row must keep the | key | default | note | shape');
        self::assertSame('`' . $default . '`', \trim($cells[2]), 'the default cell must equal the nested() default in the source');

        $note = \trim($cells[3]);
        self::assertStringContainsString('below ' . $floor, $note, 'the row must name the real floor the reader honours');
        self::assertStringContainsString('non-integer', $note, 'the row must say that the wrong type falls back, not that it is clamped');
        self::assertStringContainsString('default `' . $fallback . '`', $note, 'the row must name the value a below-floor or non-integer setting falls back to');
    }

    public function testTheRetiredUnderMinimumPhrasingNeverReturns(): void
    {
        self::assertStringNotContainsString('Minimum 100', $this->readme(), 'finding candy-msteams-036: "Minimum 100" implied clamping; the reader actually falls back to the default — the lie must not come back');
    }

    public function testTheApprovalsNoteNeverCreditsTheCoreWithReadingTtlMinutes(): void
    {
        $readme = $this->readme();

        self::assertStringNotContainsString(
            '`approvals.approvers` and `approvals.ttlMinutes`' . "\n" . 'are read here as well as re-checked in the core',
            $readme,
            'candy-msteams-STEP-02 audit: the core re-checks `approvers` on every answer but has no `ttlMinutes` reader at all, so the two keys must never share one "re-checked in the core" predicate',
        );
        self::assertStringContainsString('MsTeamsAccount::approvalTtlSeconds()', $readme, 'the note must name the bundle-side reader that actually interprets ttlMinutes');
        self::assertStringContainsString('AskExpiry::ASK_EXPIRY_SECONDS', $readme, 'the note must say the core contributes only the clamp ceiling, never a read of the key');
    }

    public function testTheRosterTroubleshootingEntryNamesTheDeferredDialEventTheChannelLogs(): void
    {
        $bullet = $this->bulletCarrying('jwks_roster_unavailable');
        $source = (string) \file_get_contents(\dirname(__DIR__, 2) . '/src/MsTeamsChannel.php');

        self::assertStringContainsString("'channels.msteams.jwks_roster_fetch_failed'", $source, 'the deferred dial must still log the event this entry advertises');
        self::assertStringContainsString('deferred to the event loop', $source, 'a cold roster must still fail closed on the request path');
        self::assertStringContainsString('channels.msteams.jwks_roster_fetch_failed', $bullet, 'candy-msteams-STEP-12 audit: an operator greps for the fetch failure, so the troubleshooting entry must name it');
        self::assertMatchesRegularExpression('/cold[^.]*refus/', $bullet, 'the entry must state that activities arriving on a cold roster are refused while it warms');
        self::assertSame(60, Jwt::ROSTER_FAILURE_SECONDS, 'the 60-second negative cache this entry advertises is this constant; move the prose with it');
        self::assertSame(300, Jwt::ROSTER_REFRESH_SECONDS, 'the 5-minute refresh this entry advertises is this constant; move the prose with it');
    }

    /** The one README bullet block that carries `$needle` (continuation lines included). */
    private function bulletCarrying(string $needle): string
    {
        $current = null;

        foreach (\explode("\n", $this->readme()) as $line) {
            if (\str_starts_with($line, '- ')) {
                if ($current !== null && \str_contains($current, $needle)) {
                    return $current;
                }
                $current = $line;

                continue;
            }

            if ($line === '' || \str_starts_with($line, '#')) {
                if ($current !== null && \str_contains($current, $needle)) {
                    return $current;
                }
                $current = null;

                continue;
            }

            if ($current !== null) {
                $current .= "\n" . $line;
            }
        }

        self::fail(\sprintf('README troubleshooting must carry a bullet mentioning %s', $needle));
    }

    /** @return list<string> literals the reader compares for allowBots, in source order, deduplicated */
    private function comparedBotModes(): array
    {
        $line = $this->sourceLine("\$allowBots = \$botsMode ===");
        self::assertGreaterThanOrEqual(1, \preg_match_all("/\\\$botsMode === '([^']*)'/", $line, $matches), 'the allowBots comparison must expose at least one literal for this guard');

        $literals = \array_values(\array_unique($matches[1]));
        \sort($literals);

        return $literals;
    }

    private function tableRow(string $key): string
    {
        foreach (\explode("\n", $this->readme()) as $line) {
            if (\str_starts_with($line, '| `' . $key . '` |')) {
                return $line;
            }
        }

        self::fail(sprintf('README settings table must carry a row for `%s`', $key));
    }

    private function proseBlock(string $key): string
    {
        $lines = \explode("\n", $this->readme());
        foreach ($lines as $index => $line) {
            if (\str_starts_with($line, '- `' . $key . '`')) {
                $block = '';
                for ($i = $index; $i < \count($lines); $i++) {
                    if ($i > $index && ($lines[$i] === '' || \str_starts_with($lines[$i], '- ') || \str_starts_with($lines[$i], 'Example:'))) {
                        break;
                    }
                    $block .= $lines[$i] . "\n";
                }

                return $block;
            }
        }

        self::fail(sprintf('README prose must carry a bullet for `%s`', $key));
    }

    private function sourceLine(string $needle): string
    {
        foreach (\explode("\n", $this->accountSource()) as $line) {
            if (\str_contains($line, $needle)) {
                return $line;
            }
        }

        self::fail(sprintf('MsTeamsAccount.php must contain a line carrying %s', $needle));
    }

    private function accountSource(): string
    {
        $path = \dirname(__DIR__, 2) . '/src/MsTeams/MsTeamsAccount.php';
        self::assertFileExists($path);

        return (string) \file_get_contents($path);
    }

    private function readme(): string
    {
        $path = \dirname(__DIR__, 2) . '/README.md';
        self::assertFileExists($path);

        return (string) \file_get_contents($path);
    }
}
