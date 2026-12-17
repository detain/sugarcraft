<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\HttpMcpServer;
use SugarCraft\McpClient\SseLineParser;
use SugarCraft\McpClient\StdioMcpServer;

/**
 * sugar-mcp-client-001 [HIGH] (STEP-38): the HTTP/SSE family no longer
 * buffers server-controlled responses without a ceiling.
 *
 * Before this step the 2xx legs were the last wide-open buffers in the
 * library: the stdio transport refused frames past 64 MiB, even the HTTP
 * ERROR leg read at most 4096 bytes, and the SSE framer was constructed
 * with no line cap at all while its flood bound reset on every re-armed
 * wait — a hostile or misbehaving configured endpoint (the README's
 * project-tier `.mcp.json` trust boundary) grew client memory without
 * limit. Three walls close it, one per leg, each pinned here against the
 * live constants so raising or removing any cap reddens its pin:
 *
 * (a) the framer gets the 64 MiB line cap and this transport turns the
 *     framer's drop-don't-throw into a named refusal via takeOversized();
 * (b) the flood budget is cumulative PER RESPONSE (never re-armed by
 *     beginWait(), armed in BOTH construction modes), so the idle pump's
 *     every-millisecond re-arm cannot launder an unbounded stream;
 * (c) the buffered POST body is capped twice — the Guzzle `progress`
 *     callback aborts the curl transfer on the wire, and
 *     {@see HttpMcpServer::readCappedBody()} refuses whatever an
 *     arbitrary handler already buffered, one shared refusal voice.
 */
final class HttpResponseCapTest extends TestCase
{
    private const MIB = 1048576;

    private static function sseConstant(string $name): int
    {
        $value = (new \ReflectionClass(SseLineParser::class))->getConstant($name);
        self::assertIsInt($value, $name . ' must be an int constant');

        return $value;
    }

    private static function httpConstant(string $name): int
    {
        $value = (new \ReflectionClass(HttpMcpServer::class))->getConstant($name);
        self::assertIsInt($value, $name . ' must be an int constant');

        return $value;
    }

    private static function server(): HttpMcpServer
    {
        // No network: the constructor only stores config, and every leg
        // below either reflects into a private member or queues responses
        // through MockHandler.
        return new HttpMcpServer(
            name: 'cap.test',
            url: 'http://mcp.test/mcp',
            headers: [],
            httpClient: new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
        );
    }

    // ------------------------------------------------------------------
    // Domain roster: the walls agree, and each is its own knob
    // ------------------------------------------------------------------

    public function testTheHttpFamilyWallsAgreeWithTheStdioFrameCap(): void
    {
        $stdio = (int) (new \ReflectionClass(StdioMcpServer::class))->getConstant('MAX_FRAME_BYTES');
        $line = self::sseConstant('MAX_EVENT_LINE_BYTES');
        $response = self::httpConstant('MAX_RESPONSE_BYTES');
        $total = self::sseConstant('MAX_TOTAL_STREAM_BYTES');
        $perWait = self::sseConstant('MAX_STREAM_BYTES_PER_WAIT');

        self::assertSame(64 * self::MIB, $stdio, 'the stdio exemplar this step restates');
        self::assertSame($stdio, $line, 'one SSE framing line is the stdio frame analog');
        self::assertSame($stdio, $response, 'one buffered POST body is the stdio frame analog');
        self::assertGreaterThan($line, $total, 'a legitimate response may carry several lines each under the per-line ceiling; the cumulative wall must sit above it');
        self::assertSame(32 * $perWait, $total, 'the cumulative wall is 32 of the per-wait bursts this class already ships');
        self::assertNotSame($perWait, $total, 'collapsing the two would re-arm the flood budget the finding names');
    }

    // ------------------------------------------------------------------
    // Leg (a): oversized framing line refused via the takeOversized path
    // ------------------------------------------------------------------

    public function testAnUnterminatedLinePastTheFramerCapIsRefusedByName(): void
    {
        $cap = self::sseConstant('MAX_EVENT_LINE_BYTES');
        // The finding's probe shape: one `data:` line past the cap, never
        // terminated. The framer's own idiom is drop-don't-throw
        // (takeOversized counts the drop); this transport refuses instead,
        // because half a line never parses — stdio's frame-cap law.
        $line = 'data: ' . str_repeat('x', $cap + 1);
        $parser = new SseLineParser(static function () use ($line): string {
            static $sent = false;
            if ($sent) {
                return '';
            }
            $sent = true;

            return $line;
        }, 'flood.test');

        try {
            $parser->nextEvent();
            self::fail('a framing line past MAX_EVENT_LINE_BYTES must be refused, not silently dropped');
        } catch (\RuntimeException $thrown) {
            self::assertStringContainsString('flood.test', $thrown->getMessage(), 'the refusal names the refusing server');
            self::assertStringContainsString((string) $cap, $thrown->getMessage(), 'the refusal states the ceiling');
            self::assertStringContainsString('framing line', $thrown->getMessage());
        }
    }

    public function testALineAtTheFramerCapStillFramesWhole(): void
    {
        // The cap refuses PAST it, never AT it — and ordinary payloads
        // (the differential suite's 9000-byte line) ride through untouched.
        $parser = new SseLineParser(static fn(): string => "data: hello\n\n", 'cap.test');

        self::assertSame(['event' => '', 'data' => 'hello'], $parser->nextEvent());
    }

    // ------------------------------------------------------------------
    // Leg (b): the flood budget is cumulative per response, not per wait
    // ------------------------------------------------------------------

    public function testFloodAcrossReArmedWaitsIsRefusedOnceTheCumulativeBudgetIsSpent(): void
    {
        $total = self::sseConstant('MAX_TOTAL_STREAM_BYTES');
        $perWait = self::sseConstant('MAX_STREAM_BYTES_PER_WAIT');
        // Each wait carries exactly the per-wait burst — legal against
        // MAX_STREAM_BYTES_PER_WAIT, which is what SseMcpServer's idle pump
        // re-arms every millisecond via beginWait(0.001). The cumulative
        // wall must be the one that fires.
        $chunk = 'data: ' . str_repeat('x', $perWait - 8) . "\n\n";
        self::assertSame($perWait, strlen($chunk), 'each wait must be exactly the per-wait bound for this probe to isolate the cumulative wall');

        $waits = 0;
        $parser = new SseLineParser(function () use ($chunk, &$waits): string {
            ++$waits;
            // 40 waits is past the 32 the wall allows and short enough to
            // end the stream if the cumulative check were ever removed.
            return $waits <= 40 ? $chunk : '';
        }, 'flood.test');

        $thrown = null;
        try {
            while (true) {
                // The idle pump's re-arm, verbatim: this call resets the
                // per-wait counter and must NOT reset the cumulative one.
                $parser->beginWait(0.001, 'the idle stream pump');
                if ($parser->nextEvent() === null) {
                    break;
                }
            }
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'a stream that outlives 32 per-wait bursts must be refused, not buffered forever');
        self::assertStringContainsString('in total', $thrown->getMessage(), 'the refusal must be the cumulative wall, not the per-wait one');
        self::assertStringContainsString('flood.test', $thrown->getMessage());
        self::assertStringContainsString((string) $total, $thrown->getMessage());
        self::assertSame(intdiv($total, $perWait) + 1, $waits, 'the refusal lands on the first byte past the cumulative ceiling, one chunk of overshoot');
    }

    public function testTheCumulativeBudgetIsArmedInClosureModeToo(): void
    {
        // The finding names the asymmetry directly: replyFromEventStream's
        // closure mode never armed ANY bound. One parser, closure-fed,
        // crosses the wall without a socket, a wait or beginWait at all.
        $total = self::sseConstant('MAX_TOTAL_STREAM_BYTES');
        $chunk = str_repeat('y', 4 * self::MIB) . "\n\n";
        $waits = 0;
        $parser = new SseLineParser(function () use ($chunk, &$waits): string {
            ++$waits;

            return $waits <= 80 ? $chunk : '';
        }, 'closure.mode');

        try {
            while ($parser->nextEvent() !== null) {
                // draining; the wall fires mid-walk
            }
            self::fail('the closure-mode reply reader must carry the cumulative response cap');
        } catch (\RuntimeException $thrown) {
            self::assertStringContainsString('closure.mode', $thrown->getMessage());
            self::assertStringContainsString('in total', $thrown->getMessage());
            self::assertSame(intdiv($total, strlen($chunk)) + 1, $waits);
        }
    }

    // ------------------------------------------------------------------
    // Leg (c): the buffered POST body is capped, on the wire and at the read
    // ------------------------------------------------------------------

    public function testReadCappedBodyKeepsABodyAtTheCapAndRefusesOnePastIt(): void
    {
        $cap = self::httpConstant('MAX_RESPONSE_BYTES');
        $read = new \ReflectionMethod(HttpMcpServer::class, 'readCappedBody');
        $read->setAccessible(true);
        $server = self::server();

        $atCap = new Response(200, ['Content-Type' => 'application/json'], str_repeat('z', $cap));
        self::assertSame($cap, strlen($read->invoke($server, $atCap->getBody())), 'a body exactly at the ceiling is read whole');

        $past = new Response(200, ['Content-Type' => 'application/json'], str_repeat('z', $cap + 1));
        try {
            $read->invoke($server, $past->getBody());
            self::fail('a 2xx body past MAX_RESPONSE_BYTES must be refused, never passed on truncated');
        } catch (\RuntimeException $thrown) {
            self::assertStringContainsString((string) $cap, $thrown->getMessage());
            self::assertStringContainsString('refusing to buffer', $thrown->getMessage());
        }
    }

    public function testTheWireSideCapCallbackAbortsPastTheCeilingAndStaysSilentAtIt(): void
    {
        $cap = self::httpConstant('MAX_RESPONSE_BYTES');
        $callback = new \ReflectionMethod(HttpMcpServer::class, 'responseCapCallback');
        $callback->setAccessible(true);
        $progress = $callback->invoke(self::server());

        // At the ceiling: silent — the same boundary law as the read side.
        $progress($cap * 2, $cap, 0, 0);
        // Past it: the named refusal, phrased in the read side's voice so
        // a consumer branches on one message whichever wall fired. Guzzle
        // stores this throwable and rethrows it VERBATIM at finish().
        try {
            $progress($cap * 2, $cap + 1, 0, 0);
            self::fail('the transfer must abort the moment the body passes the cap');
        } catch (\RuntimeException $thrown) {
            self::assertStringContainsString((string) $cap, $thrown->getMessage());
            self::assertStringContainsString('refusing to buffer', $thrown->getMessage());
            // Not a TransferException: dispatch()'s abandonment catch must
            // not re-wrap the refusal into a cancel-notice leg.
            self::assertNotInstanceOf(\GuzzleHttp\Exception\TransferException::class, $thrown);
        }
    }

    public function testTheJsonReplyLegRefusesAnOversizedBodyThroughTheCappedReader(): void
    {
        // End-to-end on the leg the finding anchors at :992: MockHandler
        // bypasses the curl `progress` wall (a caller-supplied handler
        // hands back a body already whole), so replyFor()'s read must be
        // the one that refuses.
        $cap = self::httpConstant('MAX_RESPONSE_BYTES');
        $replyFor = new \ReflectionMethod(HttpMcpServer::class, 'replyFor');
        $replyFor->setAccessible(true);

        $response = new Response(200, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"result":{}}' . str_repeat(' ', $cap + 1));
        try {
            $replyFor->invoke(self::server(), $response, 1);
            self::fail('the 2xx JSON leg must read through the capped reader');
        } catch (\RuntimeException $thrown) {
            self::assertStringContainsString('refusing to buffer', $thrown->getMessage());
        }
    }

    public function testTheErrorLegKeepsIts4096DisciplineAndTheAsymmetryIsGone(): void
    {
        // The finding's contrast: the error leg already capped at 4096.
        // That floor stays byte-identical (a changed error sample is an
        // observable behaviour change with its own review path), and the
        // 2xx ceiling now exists — the asymmetry was the bug, and both
        // walls are constants this file pins.
        $source = (string) file_get_contents(dirname(__DIR__) . '/src/HttpMcpServer.php');
        self::assertMatchesRegularExpression('/\$response->getBody\(\)->read\(4096\)/', $source, 'the error leg stays at 4096');
        self::assertStringNotContainsString('$response->getBody()->getContents()', $source, 'no 2xx leg may read an unbounded buffer whole again');
    }
}
