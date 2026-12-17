<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionSnapshot;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * ccweb-parity-001, host side of ISS-058: `server.hello` pages every resumed
 * session's reset snapshot to {@see SessionSnapshot::MAX_PAGE_ROWS} even when
 * the client never asks. The web client now sends the cap itself
 * (`snapshotLimit: 500`), but a naive client that does not must not be able
 * to re-materialize the brick: unpaged, one fat transcript makes the whole
 * hello answer outgrow the server frame, `Dispatcher::answer()` replaces it
 * with `too_large`, the handshake never lands, and the tab retries the doomed
 * snapshot until the reconnect ladder runs out.
 *
 * `session.subscribe` keeps its null-means-whole semantics on purpose
 * (pinned by SnapshotPagingTest): a refused subscribe frame is one dead call,
 * not a refused handshake.
 */
final class HelloSnapshotCapTest extends TestCase
{
    private ProtocolFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    public function testAResumedHelloSnapshotPagesToTheCapWithoutTheClientAsking(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $rows = $this->seedPastOnePage($sessionId);

        // The brick route: a client that sends no snapshotLimit resumes from
        // a cursor the log cannot replay, so the resume answer is a reset
        // snapshot — and a reset snapshot is exactly the frame the hello
        // carries. Before the cap, this is where the whole transcript came
        // back and the answer was replaced by too_large.
        $naive = WireClient::open($this->fixture->dispatcher, 'naive');
        $hello = $naive->hello(['resume' => [$sessionId => 999_999]]);
        $this->fixture->run();

        $resumed = $hello['resumed'][$sessionId];
        self::assertTrue($resumed['reset'], 'a cursor the log cannot serve resets from a snapshot');
        self::assertGreaterThan(0, $resumed['throughSeq'], 'the resume cursor rides the trimmed answer');

        $snapshot = $resumed['snapshot'];
        self::assertCount(SessionSnapshot::MAX_PAGE_ROWS, $snapshot['messages'], 'the hello snapshot is capped to one page, not the whole transcript');
        self::assertSame($rows, $snapshot['totalMessages'], 'the trimmed page still says how big the transcript is');
        self::assertSame($rows - SessionSnapshot::MAX_PAGE_ROWS, $snapshot['oldestIndex'], 'the page holds the newest rows');
        self::assertTrue($snapshot['hasMoreOlder'], 'the client is told older rows exist and can walk back with session.get');
    }

    public function testAHelloAskingForASmallerPageGetsTheSmallerPage(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $rows = $this->seedPastOnePage($sessionId);

        // The cap is a ceiling, not a floor: a client that names its own
        // smaller page (the web client's 500 is the same value today, but the
        // route must hold for any ask within it) is answered with that page.
        $asked = WireClient::open($this->fixture->dispatcher, 'asked');
        $hello = $asked->hello(['resume' => [$sessionId => 999_999], 'snapshotLimit' => 5]);
        $this->fixture->run();

        $snapshot = $hello['resumed'][$sessionId]['snapshot'];
        self::assertCount(5, $snapshot['messages']);
        self::assertSame($rows, $snapshot['totalMessages']);
        self::assertSame($rows - 5, $snapshot['oldestIndex']);
    }

    /**
     * Seed MAX_PAGE_ROWS + 3 transcript rows on the open host without running
     * turns: `appendNotice` is the one row entry that is not a turn, and the
     * snapshot counts rows, not their origin. Returns the seeded row count.
     */
    private function seedPastOnePage(string $sessionId): int
    {
        $host = $this->fixture->hub->open($sessionId);
        $rows = SessionSnapshot::MAX_PAGE_ROWS + 3;
        for ($i = 0; $i < $rows; $i++) {
            $host->appendNotice('notice ' . $i);
        }

        return $rows;
    }
}
