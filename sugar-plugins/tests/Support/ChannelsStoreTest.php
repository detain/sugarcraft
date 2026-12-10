<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Plugins\Support\ChannelsStore;

/**
 * The shared channels.json read/write discipline, ported from both channel
 * bundles' mirror suites. The ancestor-refusal flag gets a leg for EACH
 * posture: the loud refusal Discord carries (a locked directory must not
 * masquerade as an unconfigured store) and the silent-fresh Teams carries,
 * so neither bundle's shipped behavior drifts through the dedupe.
 */
final class ChannelsStoreTest extends TestCase
{
    private string $dir;

    private string $path;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/p10c-store-' . \getmypid() . '-' . \uniqid('', true);
        \mkdir($this->dir, 0o700, true);
        $this->path = $this->dir . '/channels.json';
    }

    protected function tearDown(): void
    {
        @\unlink($this->path);
        @\unlink($this->path . '.partial');
        @\rmdir($this->dir);
    }

    private function store(bool $refuseAncestor = true): ChannelsStore
    {
        return new ChannelsStore($this->path, $refuseAncestor, new FileCredentialWriter($this->path));
    }

    public function testAbsentStoreReadsAsAnEmptyRecord(): void
    {
        $store = $this->store();
        $this->assertSame([], $store->read());
        $this->assertNull($store->account([], 'discord', 'default'));
        $this->assertSame([], $store->accounts('discord'));
    }

    public function testUnsearchableParentRefusesLoudlyWithTheFlagOn(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || \posix_geteuid() === 0) {
            $this->markTestSkipped('mode bits and the search law are POSIX-only, and root bypasses them.');
        }
        $locked = $this->dir . '/locked';
        \mkdir($locked, 0o700);
        $store = new ChannelsStore($locked . '/channels.json', true, new FileCredentialWriter($locked . '/channels.json'));
        try {
            \chmod($locked, 0o000);
            $this->expectException(RuntimeException::class);
            $store->read();
        } finally {
            \chmod($locked, 0o700);
            @\rmdir($locked);
        }
    }

    public function testUnsearchableParentMessageNamesTheBlocker(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || \posix_geteuid() === 0) {
            $this->markTestSkipped('mode bits and the search law are POSIX-only, and root bypasses them.');
        }
        $locked = $this->dir . '/locked';
        \mkdir($locked, 0o700);
        \chmod($locked, 0o000);
        try {
            $store = new ChannelsStore($locked . '/channels.json', true);
            try {
                $store->read();
                $this->fail('the locked ancestor must refuse loudly, not read as fresh');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('cannot be searched', $e->getMessage());
                $this->assertStringContainsString($locked, $e->getMessage());
            }
        } finally {
            \chmod($locked, 0o700);
            @\rmdir($locked);
        }
    }

    public function testUnsearchableParentStaysSilentlyFreshWithTheFlagOff(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || \posix_geteuid() === 0) {
            $this->markTestSkipped('mode bits and the search law are POSIX-only, and root bypasses them.');
        }
        $locked = $this->dir . '/locked';
        \mkdir($locked, 0o700);
        try {
            \chmod($locked, 0o000);
            $store = new ChannelsStore($locked . '/channels.json', false);
            $this->assertSame([], $store->read());
        } finally {
            \chmod($locked, 0o700);
            @\rmdir($locked);
        }
    }

    public function testWritesLandZeroSixZeroZeroAndStoreRawValues(): void
    {
        $store = $this->store();
        $store->writePairing('discord', 'default', [], [], ['token' => ' bot-t ']);
        $this->assertSame(0o600, \fileperms($this->path) & 0o777);
        $row = $store->account($store->read(), 'discord', 'default');
        // The store never trims: the boundary trim is the Discord door's law.
        $this->assertSame(' bot-t ', $row['token']);
    }

    public function testGroupAccessibleFileIsRefusedNotWarned(): void
    {
        \file_put_contents($this->path, '{"version":1,"platforms":[]}');
        \chmod($this->path, 0o640);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('chmod 600');
        $this->store()->read();
    }

    public function testForeignVersionRefuses(): void
    {
        \file_put_contents($this->path, \json_encode(['version' => 2, 'platforms' => []]));
        \chmod($this->path, 0o600);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported version');
        $this->store()->read();
    }

    public function testDirectoryAtThePathIsRefused(): void
    {
        \mkdir($this->path);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('is not a regular file');
            $this->store()->read();
        } finally {
            @\rmdir($this->path);
        }
    }

    public function testMutateGuardsHoldTheWholeRecordLaw(): void
    {
        $store = $this->store();
        try {
            $store->mutate(static fn (): string => 'nope');
            $this->fail('a mutation must return the whole record');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('must return the whole record', $e->getMessage());
        }
        try {
            $store->mutate(static fn (array $data): array => ['version' => 9]);
            $this->fail('a mutation must keep the shipped version');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('must keep version 1', $e->getMessage());
        }
    }

    public function testStoreWithoutAWriterRefusesToWrite(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('host writer');
        (new ChannelsStore($this->path, true))->mutate(static fn (array $data): array => $data);
    }

    public function testForeignTopLevelKeysSurviveAndAllowlistsDedupe(): void
    {
        (new FileCredentialWriter($this->path))->mutate(static fn (): array => [
            'seenEntrypoints' => ['x' => true],
            'platforms' => [],
        ]);
        $store = $this->store();
        $store->writePairing('discord', 'work', [
            'CODE1001' => ['userId' => 'p1', 'createdAt' => 1, 'expiresAt' => 999, 'lastReminderAt' => 1],
        ], ['p0', 'p0', 42], ['token' => 'wt']);
        $contents = $store->read();
        $this->assertArrayHasKey('seenEntrypoints', $contents);
        $row = $store->account($contents, 'discord', 'work');
        $this->assertSame('wt', $row['token']);
        $this->assertSame(['CODE1001'], \array_keys($row['pairingPending']));
        $this->assertSame(['p0', '42'], $store->allowUsers('discord', 'work'));
        $store->writePairing('discord', 'work', [], ['p0']);
        $this->assertSame(['work'], $store->accounts('discord'));
        $this->assertSame('wt', $store->account($store->read(), 'discord', 'work')['token']);
    }

    public function testAccountsAreSortedAndBlanksFiltered(): void
    {
        $store = $this->store();
        $store->writePairing('discord', 'zeta', [], [], ['token' => 'z']);
        $store->writePairing('discord', 'alpha', [], [], ['token' => '']);
        $store->writePairing('discord', 'mid', [], [], ['token' => 'm']);
        $this->assertSame(['alpha', 'mid', 'zeta'], $store->accounts('discord'));
    }
}
