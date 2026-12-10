<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Support\ChannelsStore;
use SugarCraft\Plugins\Support\PairingEngine;
use SugarCraft\Plugins\Support\TextSafety;

/**
 * Engine-level pins for the shared pairing-code state machine, run on the
 * 'discord' platform literal (the Teams door differs only in its wrapper
 * mapping, proved bundle-side). The channel bundles' mirror suites are the
 * source; the digit-key survival leg is the disclosed cure of the latent
 * Teams pruning bug (a code made only of digits rides JSON as an int key —
 * it must stay live, not be pruned as malformed).
 */
final class PairingEngineTest extends TestCase
{
    private string $dir;
    private string $path;
    private ChannelsStore $store;
    private TextSafety $safety;
    private PairingEngine $engine;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/p10c-pair-' . \getmypid() . '-' . \uniqid('', true);
        \mkdir($this->dir, 0o700, true);
        $this->path = $this->dir . '/channels.json';
        $this->store = new ChannelsStore($this->path, true, new FileCredentialWriter($this->path));
        $this->safety = new TextSafety();
        $this->engine = new PairingEngine($this->store, $this->safety, 'discord');
    }

    protected function tearDown(): void
    {
        @\unlink($this->path);
        @\unlink($this->path . '.partial');
        @\rmdir($this->dir);
    }

    public function testDigitOnlyCodesSurviveAReloadAsIntKeys(): void
    {
        $now = 1_700_000_000;
        $this->store->writePairing('discord', 'default', [
            '23456789' => ['userId' => 'peer-9', 'createdAt' => $now, 'expiresAt' => $now + 3600, 'lastReminderAt' => $now],
        ], []);
        $rows = $this->engine->pending('default', $now + 10);
        $this->assertCount(1, $rows);
        $this->assertSame('23456789', $rows[0]['code']);
        $this->assertSame(['state' => 'granted', 'userId' => 'peer-9'], $this->engine->approveState('default', '23456789', $now + 10));
    }

    public function testAFreshPeerMintsAnUnambiguousEightGlyphCode(): void
    {
        $result = $this->engine->request('default', 'peer-1', 1_700_000_000);
        $this->assertSame('new', $result['kind']);
        $code = (string) $result['code'];
        $this->assertSame(8, strlen($code));
        $this->assertMatchesRegularExpression('/^[' . PairingEngine::ALPHABET . ']{8}$/', $code);
    }

    public function testAnImmediateSecondRequestStaysSilentOnTheSameCode(): void
    {
        $first = $this->engine->request('default', 'peer-1', 1_700_000_000);
        $second = $this->engine->request('default', 'peer-1', 1_700_000_60);
        $this->assertSame('silent', $second['kind']);
        $this->assertSame($first['code'], $second['code']);
    }

    public function testAStaleReminderRowReopensTheWindowAndRestampsTheRow(): void
    {
        $now = 1_700_000_000;
        $this->store->writePairing('discord', 'default', [
            'ZZZZZZZZ' => ['userId' => 'peer-2', 'createdAt' => $now - 3700, 'expiresAt' => $now + 100, 'lastReminderAt' => $now - 3700],
        ], []);
        $result = $this->engine->request('default', 'peer-2', $now);
        $this->assertSame(['kind' => 'pending', 'code' => 'ZZZZZZZZ'], $result);
        $row = $this->store->account($this->store->read(), 'discord', 'default');
        $this->assertSame($now, (int) $row['pairingPending']['ZZZZZZZZ']['lastReminderAt']);
    }

    public function testThePendingCapAnswersFullWithoutACode(): void
    {
        $now = 1_700_000_000;
        foreach (['peer-1', 'peer-2', 'peer-3'] as $peer) {
            $this->assertSame('new', $this->engine->request('default', $peer, $now)['kind']);
        }
        $this->assertSame(['kind' => 'full'], $this->engine->request('default', 'peer-4', $now));
    }

    public function testApprovalGrantsInPinnedKeyOrderThenPairedUnknownAndEmptyFollow(): void
    {
        $now = 1_700_000_000;
        $minted = $this->engine->request('default', 'peer-1', $now);
        $granted = $this->engine->approveState('default', (string) $minted['code'], $now);
        $this->assertSame(['state' => 'granted', 'userId' => 'peer-1'], $granted);
        $this->assertTrue($this->engine->isPaired('default', 'peer-1'));
        $this->assertSame(['kind' => 'paired'], $this->engine->request('default', 'peer-1', $now + 5));
        $this->assertSame(['state' => 'unknown'], $this->engine->approveState('default', (string) $minted['code'], $now + 5));
        $this->assertSame([], $this->engine->pending('default', $now + 5));
    }

    public function testAnUnknownCodeAnswersUnknown(): void
    {
        $this->assertSame(['state' => 'unknown'], $this->engine->approveState('default', 'QQQQQQQQ', 1_700_000_000));
    }

    public function testAnIdLessCodeIsMalformedAndIsNeverBurned(): void
    {
        $now = 1_700_000_000;
        $this->store->writePairing('discord', 'default', [
            'BADCODE1' => ['userId' => '', 'createdAt' => $now, 'expiresAt' => $now + 3600, 'lastReminderAt' => $now],
        ], []);
        $this->assertSame(['state' => 'malformed'], $this->engine->approveState('default', 'BADCODE1', $now + 5));
        $this->assertSame(['state' => 'malformed'], $this->engine->approveState('default', 'BADCODE1', $now + 5));
        $this->assertCount(1, $this->engine->pending('default', $now + 5));
        $this->assertSame([], $this->engine->allowUsers('default'));
    }

    public function testRegisterLiveSecretsReRedactsCodesAcrossARestart(): void
    {
        $now = 1_700_000_000;
        $code = (string) $this->engine->request('default', 'peer-1', $now)['code'];
        $late = new TextSafety();
        $this->assertStringContainsString($code, $late->outbound('show ' . $code . ' here'));
        (new PairingEngine($this->store, $late, 'discord'))->registerLiveSecrets(['default'], $now + 1);
        $this->assertStringNotContainsString($code, $late->outbound('show ' . $code . ' here'));
    }

    public function testExpiredRowsArePrunedFromDiskNotJustFromMemory(): void
    {
        $this->store->writePairing('discord', 'default', [
            'EXPIRED1' => ['userId' => 'peer-x', 'createdAt' => 1000, 'expiresAt' => 4600, 'lastReminderAt' => 1000],
        ], []);
        $result = $this->engine->request('default', 'peer-y', 6000);
        $this->assertSame('new', $result['kind']);
        $raw = (string) @\file_get_contents($this->path);
        $this->assertStringNotContainsString('EXPIRED1', $raw);
        $this->assertCount(1, $this->engine->pending('default', 6000));
    }

    public function testAMintedCodeNeverRidesTheOutboundFilter(): void
    {
        $code = (string) $this->engine->request('default', 'peer-1', 1_700_000_000)['code'];
        $swept = $this->safety->outbound('show ' . $code . ' here');
        $this->assertStringNotContainsString($code, $swept);
        $this->assertStringContainsString('[redacted]', $swept);
    }

    public function testARebuiltEngineKeepsAnsweringTheSameLedger(): void
    {
        $now = 1_700_000_000;
        $minted = $this->engine->request('default', 'peer-1', $now);
        $rebuild = new PairingEngine(
            new ChannelsStore($this->path, true, new FileCredentialWriter($this->path)),
            new TextSafety(),
            'discord',
        );
        $again = $rebuild->request('default', 'peer-1', $now + 60);
        $this->assertSame('silent', $again['kind']);
        $this->assertSame($minted['code'], $again['code']);
        $this->assertSame('granted', $rebuild->approveState('default', (string) $minted['code'], $now + 60)['state']);
    }

    public function testTheStoreFileStaysPrivateAfterAMint(): void
    {
        $this->engine->request('default', 'peer-1', 1_700_000_000);
        $this->assertSame(0o600, \fileperms($this->path) & 0o777);
    }

    public function testTheAlphabetCarriesNoAmbiguousGlyphsAndTheMintRespectsIt(): void
    {
        $glyphs = str_split(PairingEngine::ALPHABET);
        $this->assertCount(32, array_unique($glyphs));
        foreach (['0', 'O', '1', 'I'] as $banned) {
            $this->assertNotContains($banned, $glyphs);
        }
        for ($draw = 0; $draw < 40; $draw++) {
            $code = $this->engine->mintCode([]);
            $this->assertSame(8, strlen($code));
            $this->assertMatchesRegularExpression('/^[' . PairingEngine::ALPHABET . ']{8}$/', $code);
        }
    }

    public function testACollisionAgainstTheLiveSetIsReminted(): void
    {
        $taken = ['ABCDEFGH' => ['userId' => 'peer-x']];
        $code = $this->engine->mintCode($taken);
        $this->assertNotSame('ABCDEFGH', $code);
        $this->assertSame(8, strlen($code));
    }
}
