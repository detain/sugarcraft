<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\HttpExposition;
use SugarCraft\Metrics\Tests\Support\ShortWriteStream;

/**
 * P3-6 HttpExposition: the response wire shape over the backend's pure
 * exposition surface — one builder for file and scrape, honest HEAD
 * framing, 405 before any render, total-or-refused serve.
 */
final class HttpExpositionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p6-http-' . getmypid() . '-' . uniqid('t', true);
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($this->dir);
    }

    private function backend(): PrometheusFileBackend
    {
        // path never flushed in most pins — exposition() is pure.
        return new PrometheusFileBackend($this->dir . '/never.prom');
    }

    /**
     * The backend's per-render emission ledger (private state): render()
     * empties it at the top of every pass and headerFor() refills it per
     * family, so a cleared ledger is a render counter — read the way
     * PrometheusIncrementalRenderTest already reads renderCache.
     *
     * @return array<string,bool>
     */
    private function renderLedger(PrometheusFileBackend $b): array
    {
        return (new \ReflectionProperty(PrometheusFileBackend::class, 'typeEmittedForFlush'))->getValue($b);
    }

    private function clearRenderLedger(PrometheusFileBackend $b): void
    {
        (new \ReflectionProperty(PrometheusFileBackend::class, 'typeEmittedForFlush'))->setValue($b, []);
    }

    public function testContentTypeIsTheTextFormatDeclaration(): void
    {
        $this->assertSame('text/plain; version=0.0.4; charset=utf-8', HttpExposition::CONTENT_TYPE);
    }

    public function testGetResponseCarriesStatusHeadersAndTheBodyByteIdentical(): void
    {
        $b = $this->backend();
        $b->counter('requests', 2.0, ['code' => '200']);
        $b->gauge('temp', 21.5);
        $http = HttpExposition::new($b);

        $response = $http->response('GET');
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $response);
        $this->assertStringContainsString('Content-Type: ' . HttpExposition::CONTENT_TYPE . "\r\n", $response);

        [$head, $body] = explode("\r\n\r\n", $response, 2);
        $this->assertSame($b->exposition(), $body, 'the scrape body is the same builder output the file would carry');
        $this->assertMatchesRegularExpression('/^Content-Length: ' . preg_quote((string) strlen($body), '/') . '\r$/m', $head);
        $this->assertStringContainsString('Connection: close', $head);
    }

    public function testHeadCarriesTheGetLengthWithoutABody(): void
    {
        $b = $this->backend();
        $b->counter('hits', 1.0);
        $http = HttpExposition::new($b);

        $get = $http->response('GET');
        $head = $http->response('HEAD');
        $this->assertStringEndsWith("\r\n\r\n", $head);
        $this->assertMatchesRegularExpression('/^Content-Length: \d+\r$/m', $head);
        $getLen = 0;
        if (preg_match('/^Content-Length: (\d+)\r$/m', $get, $m) === 1) {
            $getLen = (int) $m[1];
        }
        $this->assertGreaterThan(0, $getLen);
        $this->assertMatchesRegularExpression('/^Content-Length: ' . $getLen . '\r$/m', $head, 'HEAD promises what GET would send');
    }

    public function testUnknownMethodsAreRefusedBeforeAnyRender(): void
    {
        $http = HttpExposition::new($this->backend());
        foreach (['POST', 'put', 'delete', 'OPTIONS'] as $method) {
            $response = $http->response($method);
            $this->assertStringStartsWith("HTTP/1.1 405 Method Not Allowed\r\n", $response, $method);
            $this->assertStringContainsString("Allow: GET, HEAD\r\n", $response);
            $this->assertStringEndsWith("\r\n\r\n", $response);
        }
        // The method grammar is case-insensitive for the two allowed verbs.
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $http->response('get'));
    }

    public function testScrapesAreLiveNotSnapshots(): void
    {
        $b = $this->backend();
        $b->counter('x', 1.0);
        $http = HttpExposition::new($b);
        $this->assertStringContainsString('x 1', $http->content());
        $b->counter('x', 1.0);
        $this->assertStringContainsString('x 2', $http->content(), 'content() renders current state, never a cached response');
    }

    public function testEmptyBackendStillServesAValidZeroSampleScrape(): void
    {
        $response = HttpExposition::new($this->backend())->response();
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $response);
        $this->assertStringContainsString("Content-Length: 0\r\n", $response);
        [, $body] = explode("\r\n\r\n", $response, 2);
        $this->assertSame('', $body);
    }

    public function testHeadersDescribeTheCurrentContent(): void
    {
        $b = $this->backend();
        $b->counter('h', 1.0);
        $http = HttpExposition::new($b);
        $headers = $http->headers();
        $this->assertSame(['Content-Type', 'Content-Length', 'Connection'], array_keys($headers));
        $this->assertSame((string) strlen($http->content()), $headers['Content-Length']);
    }

    public function testHeadersPairedWithThePassedRenderDerivesLengthFromThoseBytesWithoutReRendering(): void
    {
        // sugar-metrics-033(c): the pairing path renders the exposition
        // exactly once per scrape; the no-arg leg keeps paying the historic
        // second render.
        $b = $this->backend();
        $b->counter('pair', 1.0, ['route' => '/scrape']);
        $http = HttpExposition::new($b);

        $body = $http->content();
        $this->assertArrayHasKey('pair', $this->renderLedger($b), 'a render pass leaves its ledger footprint');
        $this->clearRenderLedger($b);

        $headers = $http->headers($body);
        $this->assertSame([], $this->renderLedger($b), 'headers($body) must not re-render the backend');
        $this->assertSame((string) strlen($body), $headers['Content-Length'], 'the length describes the passed render');

        $http->headers();
        $this->assertArrayHasKey('pair', $this->renderLedger($b), 'the no-arg leg still renders — the pairing is what removes the second pass');
    }

    public function testHeadersPairedWithThePassedRenderSurviveALiveEmitBetweenCalls(): void
    {
        // sugar-metrics-033: an emit landing between content() and the
        // framing must not misframe the pair — the paired length describes
        // the bytes handed in, and the no-arg shape is the drift this
        // additive arg exists to close.
        $b = $this->backend();
        $b->counter('early', 1.0);
        $http = HttpExposition::new($b);

        $body = $http->content();
        $b->counter('late', 1.0); // the backend moved on
        $paired = $http->headers($body);
        $this->assertSame(
            (string) strlen($body),
            $paired['Content-Length'],
            'the pairing describes the bytes handed in, not a fresher render'
        );

        $drifted = $http->headers();
        $this->assertNotSame(
            $paired['Content-Length'],
            $drifted['Content-Length'],
            'the no-arg shape answers a fresh length for a held body — the stale framing the passed render prevents'
        );
        $this->assertSame((string) strlen($http->content()), $drifted['Content-Length'], 'the no-arg leg describes its own fresh render');
    }

    public function testHeadersWithNoArgumentStayByteCompatibleWithThePairedShape(): void
    {
        $b = $this->backend();
        $b->counter('compat', 7.0);
        $http = HttpExposition::new($b);

        $this->assertSame($http->headers($http->content()), $http->headers(), 'idle backend: the no-arg render and the passed render agree');
        $this->assertSame(
            ['Content-Type', 'Content-Length', 'Connection'],
            array_keys($http->headers()),
            'the key roster and order are unchanged by the additive arg'
        );
    }

    public function testServeWritesTheWholeResponseAndReturnsItsLength(): void
    {
        $b = $this->backend();
        $b->gauge('g', 1.0);
        $http = HttpExposition::new($b);

        $client = fopen('php://memory', 'w+');
        $sent = $http->serve($client);
        rewind($client);
        $this->assertSame($http->response('GET'), (string) stream_get_contents($client));
        $this->assertSame(strlen($http->response('GET')), $sent);
        fclose($client);
    }

    public function testServeRefusesANonResourceDoorClosed(): void
    {
        $http = HttpExposition::new($this->backend());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a resource');
        $http->serve('not-a-stream');
    }

    public function testServeRefusesAWriteToAReadonlyStream(): void
    {
        $b = $this->backend();
        $b->counter('c', 1.0);
        $http = HttpExposition::new($b);
        $client = fopen('php://memory', 'r');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('write failed');
            $http->serve($client);
        } finally {
            fclose($client);
        }
    }

    public function testServeRefusesATwiceBlockedStreamAfterAPartialWithoutDuplicatingBytes(): void
    {
        // sugar-metrics-015(a): the two-strike guard's real trigger — a
        // partial write that advances the offset, then a pipe that answers
        // zero twice in a row. The capture must be exactly the faulted
        // prefix: one byte riding the wire twice poisons the scrape.
        ShortWriteStream::register();
        $b = $this->backend();
        $fault = 120;
        foreach (['a', 'b', 'c'] as $i) {
            $b->counter('torn_' . $i, 1.0, ['route' => '/a/very/long/path/making/the/response/comfortably/exceed/the/fault-' . $i]);
        }
        $http = HttpExposition::new($b);
        $payload = $http->response('GET');
        $this->assertGreaterThan(2 * $fault, strlen($payload), 'the response must comfortably exceed the armed fault');

        // Three armed zeros, not two: PHP's stream layer retries a short
        // fwrite once inside the call, so the retry that exhausts the
        // fault swallows the first zero before serve() ever sees it. Two
        // zeros remain — the consecutive pair the two-strike guard names.
        ShortWriteStream::arm($fault, 3);
        $stream = fopen('metrics-shortwrite://x', 'w');
        try {
            $thrown = null;
            try {
                $http->serve($stream);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'two consecutive zero-progress writes must refuse the scrape');
            $this->assertStringContainsString('write failed', $thrown->getMessage());
            $this->assertSame(
                substr($payload, 0, $fault),
                ShortWriteStream::$buf,
                'the capture is the faulted prefix exactly — no duplicated bytes past the block'
            );
        } finally {
            fclose($stream);
        }
    }

    public function testServeResumesAfterAPartialAndWritesTheResponseByteExact(): void
    {
        // sugar-metrics-015(b): partial → capacity returns → the loop
        // continues from the ADVANCED offset. The resume-write budget of 1
        // is the mutation bound: a loop that drops `$offset += $written`
        // re-sends from byte 0, burns the budget, and meets the two-strike
        // refusal — a bounded red, not an endless append.
        ShortWriteStream::register();
        $b = $this->backend();
        $fault = 120;
        foreach (['x', 'y'] as $i) {
            $b->counter('resumed_' . $i, 1.0, ['route' => '/a/very/long/path/making/the/response/comfortably/exceed/the/fault-' . $i]);
        }
        $http = HttpExposition::new($b);
        $expected = $http->response('GET');
        $this->assertGreaterThan(2 * $fault, strlen($expected));

        ShortWriteStream::arm($fault, 1, 1);
        $stream = fopen('metrics-shortwrite://x', 'w');
        try {
            $sent = $http->serve($stream);
            $this->assertSame(strlen($expected), $sent, 'the resumed write returns the whole response length');
            $this->assertSame($expected, ShortWriteStream::$buf, 'prefix + remainder, byte-exact, nothing duplicated');
        } finally {
            fclose($stream);
        }
    }

    public function testResponseAndBackendNeverDriftAcrossWrites(): void
    {
        // The keystone of P3-6's single-builder design: after a real
        // publish, the file bytes and the scrape bytes are identical.
        $path = $this->dir . '/shared.prom';
        $b = new PrometheusFileBackend($path);
        $b->counter('shared', 1.0, ['who' => 'both']);
        $b->histogram('lat', 0.5);
        $b->flush();
        $http = HttpExposition::new($b);
        $this->assertSame((string) file_get_contents($path), $http->content());
    }

    public function testServeRejectsANegativeTimeout(): void
    {
        $client = fopen('php://memory', 'w+');
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('must not be negative');
            HttpExposition::new($this->backend())->serve($client, 'GET', -0.5);
        } finally {
            fclose($client);
        }
    }

    public function testServeWithTimeoutRefusesASocketPairThatReadsNothingNamingThePartial(): void
    {
        if (!extension_loaded('sockets')) {
            $this->markTestSkipped('the socket-pair double needs ext-sockets to bound the pair queue');
        }

        // The sugar-metrics-012 arm: a Slowloris-class reader that drains
        // nothing parks a blocking fwrite in the kernel, where the
        // two-strike guard can never observe it. A payload far past the
        // pair's buffered capacity makes the stall kernel truth, not
        // timing luck — and the capacity is pinned small (SO_SNDBUF on
        // the writer, which is what bounds an AF_UNIX stream queue on
        // modern kernels; the default runs to the host's wmem_default,
        // megabytes) so the 9,000-series body cannot drain into it whole.
        $b = $this->backend();
        for ($i = 0; $i < 9000; $i++) {
            $b->counter('pair_stall', 1.0, ['feed' => 'value-' . str_pad((string) $i, 24, 'p')]);
        }
        $http = HttpExposition::new($b);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$client, $reader] = $pair;
        $clientSock = socket_import_stream($client);
        $this->assertNotFalse($clientSock);
        $this->assertTrue(socket_set_option($clientSock, SOL_SOCKET, SO_SNDBUF, 1024));

        try {
            $thrown  = null;
            $started = hrtime(true);
            try {
                $http->serve($client, 'GET', 0.2);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $elapsedS = (hrtime(true) - $started) / 1e9;

            $this->assertNotNull($thrown, 'a socket pair whose far end reads nothing must refuse at the deadline');
            $this->assertSame(
                1,
                preg_match('/(\d+) of (\d+) bytes sent before the \d+(?:\.\d+)?s deadline/', $thrown->getMessage(), $m),
                'the refusal names the partial already on the wire'
            );
            $written = (int) $m[1];
            $total   = (int) $m[2];
            $this->assertGreaterThan(0, $written, 'the buffer accepted a partial before the stall');
            $this->assertLessThan($total, $written, 'total-or-refused: a refused write is never a whole one');
            $this->assertLessThan(5.0, $elapsedS, 'the refusal is bounded by the wall clock, not by the kernel');
        } finally {
            fclose($client);
            fclose($reader);
        }
    }

    public function testServeWithTimeoutCompletesWhenTheWholeResponseFitsTheSocketBuffer(): void
    {
        // The bounded arm's happy path: nobody ever reads during serve(),
        // yet a response small enough for the kernel buffer rides whole,
        // byte-identical, and the mode flip leaves no damage behind.
        $b = $this->backend();
        $b->counter('pair_fits', 3.0);
        $http = HttpExposition::new($b);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$client, $reader] = $pair;

        try {
            $expected = $http->response('GET');
            $sent     = $http->serve($client, 'GET', 5.0);
            $this->assertSame(strlen($expected), $sent);

            $received = '';
            while (strlen($received) < strlen($expected)) {
                $chunk = fread($reader, 8192);
                $this->assertNotFalse($chunk, 'the pair stays readable end to end');
                $received .= $chunk;
            }
            $this->assertSame($expected, $received, 'the bounded loop writes the same bytes the unbounded one does');
        } finally {
            fclose($client);
            fclose($reader);
        }
    }
}
