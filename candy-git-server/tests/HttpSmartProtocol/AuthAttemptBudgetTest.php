<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\HttpSmartProtocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\HttpSmartProtocol\AuthAttemptBudget;

/**
 * @covers \SugarCraft\GitServer\HttpSmartProtocol\AuthAttemptBudget
 */
final class AuthAttemptBudgetTest extends TestCase
{
    private string $dir;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/auth-budget-test-' . \uniqid();
        \mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->dir);
        parent::tearDown();
    }

    private function ledgerDir(): string
    {
        // P4-6b section 4: the ledger is a DIRECTORY tree now — one tiny file
        // per bucket under peers/ and users/. Callers that never touch the
        // legacy file pass the default ('') so migration stays inert; only the
        // migration pins point a budget at a legacy state file.
        return $this->dir . '/auth-ledger';
    }

    private function budget(int $capacity = 3, int $refillSeconds = 60): AuthAttemptBudget
    {
        return new AuthAttemptBudget(
            $this->ledgerDir(),
            $capacity,
            $refillSeconds,
            fn (): float => $this->now,
        );
    }

    /**
     * Every bucket file in the ledger, across both families.
     *
     * @return list<string>
     */
    private function bucketFiles(): array
    {
        // Fail LOUD if the family directories this test names are not the
        // ones the class writes: a silent scandir miss would make every
        // emptiness assertion below vacuously green (the exact shape-change
        // hazard this file just re-learned).
        foreach (['peer', 'user'] as $family) {
            if (!\is_dir($this->ledgerDir() . '/' . $family)) {
                if ($this->anyBucketExists()) {
                    self::fail('ledger wrote buckets but not through ' . $family . '/ — path contract broken');
                }

                return []; // truly empty ledger: nothing charged yet
            }
        }

        $found = [];
        foreach (['peer', 'user'] as $family) {
            foreach (\scandir($this->ledgerDir() . '/' . $family) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $found[] = $family . '/' . $item;
            }
        }

        return $found;
    }

    private function bucketPath(string $family, string $identity): string
    {
        return $this->ledgerDir() . '/' . $family . '/'
            . \hash('sha256', \strtolower($identity)) . '.json';
    }

    /**
     * Anything at all under the ledger dir (beyond '.'/'..')? Used only to
     * distinguish 'the sweep deleted everything' from 'the class writes a
     * different layout than this test assumes'.
     */
    private function anyBucketExists(): bool
    {
        foreach (\scandir($this->ledgerDir()) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                return true;
            }
        }

        return false;
    }

    public function testChargeAllowsBurstThenDeniesWithRetryAfter(): void
    {
        $budget = $this->budget(capacity: 3);

        self::assertNull($budget->charge('10.0.0.1', 'alice'));
        self::assertNull($budget->charge('10.0.0.1', 'alice'));
        self::assertNull($budget->charge('10.0.0.1', 'alice'));
        // Empty: one token costs refillSeconds/capacity = 20 s.
        self::assertSame(20, $budget->charge('10.0.0.1', 'alice'));
    }

    public function testRefillReturnsOneTokenPerSlice(): void
    {
        $budget = $this->budget(capacity: 3, refillSeconds: 60);
        $budget->charge('p', 'u');
        $budget->charge('p', 'u');
        $budget->charge('p', 'u');
        self::assertSame(20, $budget->charge('p', 'u'));

        $this->now += 20.0; // exactly one token back
        self::assertNull($budget->charge('p', 'u'));
        self::assertSame(20, $budget->charge('p', 'u'));
    }

    public function testFullWindowRestoresCapacity(): void
    {
        $budget = $this->budget(capacity: 3);
        $budget->charge('p', 'u');
        $budget->charge('p', 'u');
        $budget->charge('p', 'u');
        self::assertSame(20, $budget->charge('p', 'u'));

        $this->now += 60.0;
        self::assertNull($budget->charge('p', 'u'));
        self::assertNull($budget->charge('p', 'u'));
        self::assertNull($budget->charge('p', 'u'));
    }

    public function testRefundReturnsTheTokenAndLeavesNoStaleRecord(): void
    {
        $budget = $this->budget(capacity: 2);
        self::assertNull($budget->charge('p', 'u'));
        $budget->refund('p', 'u');

        // Full again: the refund deleted the restored buckets (absence
        // IS full), so neither family holds any file...
        self::assertSame([], $this->bucketFiles(), 'a refunded-to-full ledger must hold no bucket files');
        // ...and the whole burst is available once more.
        self::assertNull($budget->charge('p', 'u'));
        self::assertNull($budget->charge('p', 'u'));
    }

    public function testPeerDimensionSpraysAcrossUsernamesButSharedBurst(): void
    {
        $budget = $this->budget(capacity: 2);
        // One peer, three different usernames: the PEER bucket is shared,
        // so rotation buys nothing beyond the burst.
        self::assertNull($budget->charge('9.9.9.9', 'alice'));
        self::assertNull($budget->charge('9.9.9.9', 'bob'));
        $denied = $budget->charge('9.9.9.9', 'carol');
        self::assertNotNull($denied, 'username rotation must not outrun the peer bucket');
    }

    public function testUsernameDimensionIsSharedAcrossPeers(): void
    {
        $budget = $this->budget(capacity: 2);
        self::assertNull($budget->charge('1.1.1.1', 'victim'));
        self::assertNull($budget->charge('2.2.2.2', 'victim'));
        // Third attacker, same username: the username bucket is empty even
        // though this peer has never been seen.
        self::assertNotNull($budget->charge('3.3.3.3', 'victim'));
    }

    public function testTornBucketFileFailsOpenAsFreshBuckets(): void
    {
        // P4-6b section 4: corruption is per-bucket now. A torn PEER file
        // reads as absent (fresh); the intact USER file keeps charging.
        $budget = $this->budget(capacity: 1);
        self::assertNull($budget->charge('p', 'u'));
        \file_put_contents($this->bucketPath('peer', 'p'), '{torn json');

        $this->now += 60.0; // user bucket refills: tokensAt clamps at capacity
        self::assertNull($budget->charge('p', 'u'), 'a torn bucket must allow, never lock out');
        self::assertSame(60, $budget->charge('p', 'u'), 'the intact user bucket still counts the burst');
    }

    public function testUnwritableStateFailsOpenAndRefundSurvives(): void
    {
        // Parent is a regular FILE: mkdir/fopen can never succeed here.
        $blocked = $this->dir . '/blocked';
        \file_put_contents($blocked, 'not-a-dir');
        $budget = new AuthAttemptBudget($blocked . '/auth-ledger', 3, 60, fn (): float => $this->now);

        self::assertNull($budget->charge('p', 'u'));
        $budget->refund('p', 'u'); // must not throw
    }

    public function testClockRegressionIsTreatedAsFull(): void
    {
        $budget = $this->budget(capacity: 2);
        $budget->charge('p', 'u');
        $budget->charge('p', 'u');
        self::assertSame(30, $budget->charge('p', 'u'));

        $this->now -= 500.0; // NTP step backwards
        self::assertNull($budget->charge('p', 'u'), 'a jumped-back clock must not punish the client');
    }

    public function testRefilledBucketsArePrunedFromTheLedger(): void
    {
        $budget = $this->budget(capacity: 1, refillSeconds: 10);
        self::assertNull($budget->charge('old-peer', 'old-user'));

        $this->now += 10.0; // old buckets are full again by the refill law
        self::assertNull($budget->charge('new-peer', 'new-user')); // a new bucket fires the sweep

        self::assertFileDoesNotExist($this->bucketPath('peer', 'old-peer'), 'an entry full by refill math must be unlinked');
        self::assertFileDoesNotExist($this->bucketPath('user', 'old-user'), 'an entry full by refill math must be unlinked');
        self::assertFileExists($this->bucketPath('peer', 'new-peer'), 'the fresh bucket rides the sweep');
    }

    public function testBucketNamesAreFixedWidthAgainstHeaderBloat(): void
    {
        $budget = $this->budget(capacity: 1);
        $huge = \str_repeat('u', 100000);
        $budget->charge($huge, $huge);
        foreach ($this->bucketFiles() as $name) {
            // family/ + 64-hex digest + .json — a wire-supplied identity must
            // never land raw in a file name.
            self::assertLessThan(200, \strlen($name), 'bucket name must stay fixed-width: ' . $name);
        }

        self::assertFileExists($this->bucketPath('peer', $huge));
        self::assertFileExists($this->bucketPath('user', $huge));
    }

    public function testLedgerIsSharedAcrossBudgetInstances(): void
    {
        $first = $this->budget(capacity: 2);
        self::assertNull($first->charge('p', 'u'));
        self::assertNull($first->charge('p', 'u'));

        // A separate process (the worker-per-request pool) sees the same
        // state through the same directory: the third charge is denied.
        $second = $this->budget(capacity: 2);
        self::assertSame(30, $second->charge('p', 'u'));
    }

    public function testLegacySharedFileMigratesOnceIntoPerBucketFiles(): void
    {
        $legacy = $this->dir . '/' . AuthAttemptBudget::LEGACY_FILE_NAME;
        $peerKey = \hash('sha256', 'old-peer');
        $userKey = \hash('sha256', 'old-user');
        \file_put_contents($legacy, \json_encode([
            'peer:old-peer' => [0.0, $this->now],
            'user:' . $userKey => [0.0, $this->now],
            'peer:../../escaped' => [0.0, $this->now],
            'bogus:nope' => [0.0, $this->now],
        ]));

        $budget = new AuthAttemptBudget($this->ledgerDir(), 2, 60, fn (): float => $this->now, $legacy);
        self::assertSame(30, $budget->charge('old-peer', 'old-user'), 'a drained legacy bucket must carry over (one token = refill/capacity = 30 s)');

        self::assertFileDoesNotExist($legacy, 'migration consumes the legacy file');
        self::assertFileExists($this->ledgerDir() . '/peer/' . $peerKey . '.json');
        self::assertFileExists($this->ledgerDir() . '/user/' . $userKey . '.json');
        // The traversal-shaped peer is digested like every other identity,
        // and the unknown family is dropped — nothing escapes peer/ + user/.
        self::assertFileExists($this->ledgerDir() . '/peer/' . \hash('sha256', '../../escaped') . '.json');
        self::assertFalse((bool) \glob($this->dir . '/*escaped*') ?: false, 'a hostile legacy key must never reach the filesystem raw');
        self::assertSame(['peer', 'user'], \array_values(\array_diff(\scandir($this->ledgerDir()) ?: [], ['.', '..'])), 'misshapen legacy families migrate as nothing');

        // A second budget must not re-migrate (there is nothing left to ride).
        $again = new AuthAttemptBudget($this->ledgerDir(), 2, 60, fn (): float => $this->now, $legacy);
        self::assertSame(30, $again->charge('old-peer', 'old-user'));
    }

    public function testLegacyRefilledBucketsAreNotCarried(): void
    {
        $legacy = $this->dir . '/' . AuthAttemptBudget::LEGACY_FILE_NAME;
        \file_put_contents($legacy, \json_encode([
            'peer:stale-peer' => [2.0, $this->now - 1000.0],
        ]));

        $budget = new AuthAttemptBudget($this->ledgerDir(), 2, 60, fn (): float => $this->now, $legacy);
        self::assertNull($budget->charge('fresh-peer', 'fresh-user')); // fires migration

        self::assertFileDoesNotExist($this->bucketPath('peer', 'stale-peer'), 'a full-by-refill bucket is absence, not state');
    }

    public function testCorruptLegacyFileFailsOpenAsFreshLedger(): void
    {
        $legacy = $this->dir . '/' . AuthAttemptBudget::LEGACY_FILE_NAME;
        \file_put_contents($legacy, '{torn json');

        $budget = new AuthAttemptBudget($this->ledgerDir(), 3, 60, fn (): float => $this->now, $legacy);
        self::assertNull($budget->charge('p', 'u'), 'an unreadable legacy ledger must allow, never lock out');
    }

    public function testLegacyAdoptionPublishesUnderThePerBucketLock(): void
    {
        // audit-1213 G9-F1: a functional test cannot interleave a live
        // charge between migration's pre-check and its publish, so the lock
        // discipline is pinned STRUCTURALLY — slice the method body and
        // require the house writer under LOCK_EX, in order, with the bare
        // publish gone. This also stays red if the unlocked shape is ever
        // re-spread back into migrateLegacy.
        $reflection = new \ReflectionMethod(AuthAttemptBudget::class, 'migrateLegacy');
        $lines = \file((string) $reflection->getFileName());
        $body = \implode('', \array_slice(
            (array) $lines,
            (int) $reflection->getStartLine() - 1,
            (int) $reflection->getEndLine() - (int) $reflection->getStartLine() + 1
        ));

        self::assertStringNotContainsString('file_put_contents', $body, 'adoption must never publish through a bare unlocked write');

        $lockAt = \strpos($body, 'flock($bucket, \LOCK_EX)');
        $checkAt = \strpos($body, '$this->readBucket($bucket)');
        $writeAt = \strpos($body, '$this->writeBucket($bucket, $path, $entry)');
        self::assertSame(1, \substr_count($body, 'flock($bucket, \LOCK_EX)'));
        self::assertSame(1, \substr_count($body, '$this->writeBucket($bucket, $path, $entry)'));
        self::assertIsInt($lockAt);
        self::assertIsInt($checkAt);
        self::assertIsInt($writeAt);
        self::assertLessThan($checkAt, $lockAt, 'the live-state re-check must happen under the lock');
        self::assertLessThan($writeAt, $checkAt, 'only a bucket still empty under the lock may be adopted into');
    }

    public function testAdoptionKeepsLiveBucketState(): void
    {
        // audit-1213 G9-F1 companion: when the legacy file names a bucket
        // whose per-bucket ledger already carries charges, adoption must
        // preserve the live state (skip, never re-publish) and still retire
        // the legacy file.
        $legacy = $this->dir . '/' . AuthAttemptBudget::LEGACY_FILE_NAME;
        \file_put_contents($legacy, \json_encode([
            'peer:old-peer' => [0.0, $this->now],
        ]));
        $path = $this->bucketPath('peer', 'old-peer');
        \mkdir(\dirname($path), 0700, true);
        \file_put_contents($path, \json_encode([1.0, $this->now]));

        $budget = new AuthAttemptBudget($this->ledgerDir(), 2, 60, fn (): float => $this->now, $legacy);

        self::assertNull($budget->charge('old-peer', 'old-user'), 'a live 1-token bucket must survive adoption');
        self::assertSame(30, $budget->charge('old-peer', 'old-user'));
        self::assertFileDoesNotExist($legacy, 'adoption still consumes the legacy file');
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (\scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (\is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }
            @\unlink($path);
        }
        @\rmdir($dir);
    }
}
