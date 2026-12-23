<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;

/**
 * ccweb-parity-STEP-05 (ccweb-parity-005) — the session summary carries the
 * store's pin flag.
 *
 * The `sessions` table has recorded `pinned` since the 0210-session-pin
 * command landed, but the flag had zero wire presence: no `session.pin`
 * RPC, no key on the `session.list` summary, no sidebar marker — a session
 * pinned in the TUI was invisible in the browser. The fill is a pure read
 * off the row, under SessionRow::fromRow()'s own law, because the ranked
 * and LIKE search paths hand a bool through SessionRow::toArray() while the
 * raw store paths hand the int column. Sorting is deliberately NOT part of
 * this step: the web paints a marker and the listing stays newest-first.
 *
 * @see \SugarCraft\Code\Protocol\ServerContext::summary()
 */
final class SessionSummaryPinnedTest extends TestCase
{
    use DrainsSharedLoopTrait;

    private ?ProtocolFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->tearDown();
        $this->fixture = null;
        parent::tearDown();
    }

    public function testTheSummaryCarriesThePinFlagTheRowRecorded(): void
    {
        $fixture = $this->fixture = ProtocolFixture::new();
        $fixture->store->createSession('kept', 'p', 'm');
        $fixture->store->createSession('loose', 'p', 'm');
        self::assertTrue($fixture->store->setPinned('kept', true));

        $kept = $fixture->context->summaryOf('kept');
        $loose = $fixture->context->summaryOf('loose');

        self::assertArrayHasKey('pinned', $kept, 'the key rides every summary, not only pinned ones');
        self::assertTrue($kept['pinned']);
        self::assertFalse($loose['pinned'], 'an unpinned row answers false, never absent');
    }

    public function testTheFlagReachesTheWireThroughSessionList(): void
    {
        $fixture = $this->fixture = ProtocolFixture::new();
        $fixture->store->createSession('kept', 'p', 'm');
        $fixture->store->createSession('loose', 'p', 'm');
        $fixture->store->setPinned('kept', true);

        $items = $fixture->client()->call('session.list', [])['items'];
        $byId = [];
        foreach ($items as $item) {
            $byId[(string) $item['id']] = $item;
        }

        self::assertTrue($byId['kept']['pinned'], 'the web reads this key straight off the wire');
        self::assertFalse($byId['loose']['pinned']);
    }

    public function testTheLikeSearchPathCarriesTheFlagToo(): void
    {
        // The `search` leg returns SessionRow OBJECTS converted through
        // toArray() — `pinned` arrives as a bool there, not the int column
        // the raw list path hands. The summary must read both shapes alike.
        $fixture = $this->fixture = ProtocolFixture::new();
        $fixture->store->createSession('keeper-1', 'p', 'm', name: 'Needle keeper');
        $fixture->store->setPinned('keeper-1', true);

        $items = $fixture->client()->call('session.list', ['search' => 'Needle'])['items'];

        self::assertCount(1, $items);
        self::assertSame('keeper-1', $items[0]['id']);
        self::assertTrue($items[0]['pinned'], 'the bool the row object carries survives the summary read');
    }

    public function testAnEphemeralSessionWithoutARowIsNeverPinned(): void
    {
        $fixture = $this->fixture = ProtocolFixture::new();
        $client = $fixture->client();

        $summary = $client->call('session.create', ['ephemeral' => true]);

        self::assertTrue($summary['ephemeral']);
        self::assertFalse($summary['pinned'], 'incognito leaves no row to pin — the flag answers false, never a missing key');
        // No listing names it, so whoever opens it by its address reads it in the snapshot.
        self::assertTrue($client->call('session.subscribe', ['sessionId' => $summary['id']])['snapshot']['ephemeral']);
        $kept = $client->call('session.create', [])['id'];
        self::assertArrayNotHasKey('ephemeral', $client->call('session.subscribe', ['sessionId' => $kept])['snapshot']);
    }

    public function testUnpinningFlipsTheFlagBackOnTheNextSummary(): void
    {
        $fixture = $this->fixture = ProtocolFixture::new();
        $fixture->store->createSession('toggled', 'p', 'm');
        $fixture->store->setPinned('toggled', true);
        self::assertTrue($fixture->context->summaryOf('toggled')['pinned']);

        $fixture->store->setPinned('toggled', false);

        self::assertFalse($fixture->context->summaryOf('toggled')['pinned'], 'the flag is the row state, not a sticky memory');
    }
}
