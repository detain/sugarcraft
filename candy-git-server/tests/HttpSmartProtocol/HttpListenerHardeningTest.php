<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\HttpSmartProtocol;

use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\GitServer\AccessControl;
use SugarCraft\GitServer\Config;
use SugarCraft\GitServer\HttpSmartProtocol\HttpListener;
use SugarCraft\GitServer\HttpSmartProtocol\Server;
use SugarCraft\GitServer\LFS\LocalStorageBackend;
use SugarCraft\GitServer\Repo;

/**
 * Socket-level hardening pins for the listener: silent and dribbling
 * connections are reaped by the idle and absolute deadlines, seats are
 * bounded, the request-body cap has ONE source (http.max_pack_bytes
 * governs the listener exactly as it governs the router), the incremental
 * chunk scanner agrees with the whole-buffer decoder on every framing
 * edge, an oversize LFS object is refused before its bytes are
 * materialised in memory, duplicate Content-Length claims that DISAGREE
 * and any Transfer-Encoding shape the listener cannot frame alone —
 * unknown codings, chunked coexisting with Content-Length (028) — are
 * refused at the socket, the access log forges no lines from claimed
 * request bytes (027), and IPv6 peers are handed downstream
 * bare (never '[::1]').
 *
 * @covers \SugarCraft\GitServer\HttpSmartProtocol\HttpListener
 */
final class HttpListenerHardeningTest extends TestCase
{
    private string $tmpDir = '';

    /** @var list<resource> */
    private array $sockets = [];

    private ?LoopInterface $loop = null;

    private ?Config $lastConfig = null;

    protected function setUp(): void
    {
        $this->tmpDir = \sys_get_temp_dir() . '/cgs-listener-hardening-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (\is_resource($socket)) {
                @\fclose($socket);
            }
        }
        $this->sockets = [];
        $this->loop = null;
        AccessControl::instance()->setAllowAnonymousRead(false);
        $this->removeDirectory($this->tmpDir);
    }

    public function testMaxRequestBodyBytesFollowsTheConfiguredCap(): void
    {
        $default = $this->makeServer(null);
        self::assertSame(268435456, $default->maxRequestBodyBytes(), 'unset max_pack_bytes means the 256 MiB default');

        $tight = $this->makeServer(4096);
        self::assertSame(4096, $tight->maxRequestBodyBytes(), 'the knob must be the same number the socket layer reads');
    }

    public function testIdleDeadlineSweepsASilentSeat(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 0.2,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            // Silence: the seat is held but nothing is ever sent.
            $loop->addTimer(1.5, static fn () => $loop->stop());
            $loop->run();

            self::assertSame(0, $listener->activeConnectionCount(), 'the sweep must have reaped the silent seat');
            self::assertTrue($this->peerClosed($client), 'a reaped client sees EOF on its side');
        } finally {
            $listener->stop();
        }
    }

    public function testAbsoluteDeadlineReapsADribblingClient(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 0.4
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \stream_set_blocking($client, false);
            $closed = false;
            // Every tick dribbles one byte: idle activity keeps resetting,
            // so ONLY the absolute connection-age deadline can end this.
            $dribble = $loop->addPeriodicTimer(0.1, static function () use ($loop, $client, &$closed): void {
                @\fwrite($client, 'G');
                if (\feof($client)) {
                    $closed = true;
                    $loop->stop();
                }
            });
            $safety = $loop->addTimer(4.0, static fn () => $loop->stop());
            $loop->run();
            $loop->cancelTimer($dribble);
            $loop->cancelTimer($safety);

            self::assertTrue($closed, 'the absolute deadline must close a trickle that never completes');
            self::assertSame(0, $listener->activeConnectionCount());
        } finally {
            $listener->stop();
        }
    }

    public function testCapacityRefusesTheNewcomerAndKeepsEstablishedSeats(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0,
            maxClients: 1
        );
        $listener->start();
        try {
            $held = $this->connect($listener);
            $loop->addTimer(0.3, static fn () => $loop->stop());
            $loop->run();
            self::assertSame(1, $listener->activeConnectionCount(), 'the established seat occupies the single slot');

            $newcomer = $this->connect($listener);
            $loop->addTimer(0.3, static fn () => $loop->stop());
            $loop->run();

            self::assertTrue($this->peerClosed($newcomer), 'the newcomer is refused, never queued');
            self::assertSame(1, $listener->activeConnectionCount(), 'refusal frees no established seat and adds none');
            @\fclose($held);
        } finally {
            $listener->stop();
        }
    }

    public function testContentLengthOverTheRouterCapIsRefusedAtTheSocket(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        // cap 16: pre-M-18 the listener policed its own 32 MiB constant and
        // would have waited (then 404'd) instead of refusing this header.
        $listener = new HttpListener(
            $this->makeServer(16),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nContent-Length: 64\r\n\r\n");
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 413', $response, 'over-cap declarations are refused before a byte of body is awaited');
            self::assertSame(0, $listener->activeConnectionCount());
        } finally {
            $listener->stop();
        }
    }

    public function testTinyChunkPaddingIsRefusedByTheDecodedCap(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(16),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $body = '';
            for ($i = 0; $i < 20; ++$i) {
                $body .= "1\r\na\r\n"; // 20 decoded bytes against a 16-byte cap
            }
            $body .= "0\r\n\r\n";
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nTransfer-Encoding: chunked\r\n\r\n" . $body);
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 413', $response);
        } finally {
            $listener->stop();
        }
    }

    /**
     * GS-001 acceptance pin: an over-cap CHUNKED body is refused at the RAW
     * slack ceiling, not buffered toward it forever. The decoded-cap arm
     * (tiny-chunk padding past a 16-byte cap) is already pinned above,
     * end to end through a live socket; the raw-slack arm at
     * cap + CHUNKED_RAW_SLACK_BYTES had no coverage — deleting it kept the
     * suite green. It is pinned here at the framing layer, where the arm
     * lives: the raw check answers with BODY_TOO_LARGE before the chunk
     * scan ever decodes a byte, so the refusal is a strlen verdict on the
     * buffered body. The sentinel's socket fate (413 + seat freed) is the
     * same BODY_TOO_LARGE arm of pumpClient the decoded-cap test drives
     * end to end. A byte at the line still frames as padding-in-progress.
     */
    public function testChunkedRawPaddingPastCapPlusSlackIsRefusedNotBuffered(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(1048576, 'rawslack'),
            '127.0.0.1',
            0,
            $loop
        );

        $method = (new \ReflectionClass($listener))->getMethod('expectedBodyBytes');
        $method->setAccessible(true);
        $tooLarge = (new \ReflectionClass($listener))->getConstant('BODY_TOO_LARGE');
        $scan = ['pos' => 0, 'mode' => 'size', 'want' => 0, 'decoded' => 0, 'done' => false];

        // cap + slack exactly: still padding-in-progress, never refused.
        $edge = \str_repeat('x', 1048576 + 1048576);
        $args = [['mode' => 'chunked'], $edge, &$scan];
        self::assertSame(1, $method->invokeArgs($listener, $args), 'a raw body AT cap + slack is padding the scan is still waiting on');

        // One byte past: the raw arm answers before a single chunk decodes.
        $args = [['mode' => 'chunked'], $edge . 'x', &$scan];
        self::assertSame($tooLarge, $method->invokeArgs($listener, $args), 'hostile framing padding past cap + slack must be refused, not buffered');
    }

    /**
     * GS-001: the accept path arms a per-OPERATION socket timeout on the
     * client handle (SO_RCVTIMEO rides the connection into any worker
     * forked for it), so a blocking call the handle gets pulled into wakes
     * at the idle bound instead of hanging to the 60 s stream default. The
     * pin flips the seat blocking and reads an empty socket: with the arm
     * in place the read returns within ~1 s (idle 1.0 → ceil → 1) with
     * timed_out set; with the stream_set_timeout call deleted it stalls to
     * the default_socket_timeout and the elapsed bound goes red.
     */
    public function testAcceptedSeatCarriesTheArmedPerOperationReadTimeout(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 1.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            // Let the accept register the seat; 0.15 s is under the sweep
            // period, so the seat is still alive for the probe below.
            $loop->addTimer(0.15, static fn () => $loop->stop());
            $loop->run();

            $seats = $this->readSeats($listener);
            self::assertCount(1, $seats, 'the accepted connection registered exactly one seat');
            $seatStream = \array_values($seats)[0]['stream'];

            \stream_set_blocking($seatStream, true);
            $start = \microtime(true);
            $data = \fread($seatStream, 16);
            $elapsed = \microtime(true) - $start;
            $meta = \stream_get_meta_data($seatStream);

            // Measured: a timed-out blocking fread answers false (not '')
            // with timed_out set, at the armed second.
            self::assertFalse($data, 'a silent seat hands the blocking read nothing');
            self::assertTrue($meta['timed_out'], 'the accept path must arm a per-operation read timeout');
            self::assertLessThan(2.0, $elapsed, 'the armed idle bound, not the 60 s stream default, ended the read');
            @\fclose($client);
        } finally {
            $listener->stop();
        }
    }

    public function testChunkScannerServesACompleteRequestExactlyOnce(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $body = '';
            for ($i = 0; $i < 20; ++$i) {
                $body .= "1\r\na\r\n";
            }
            $body .= "0\r\n\r\n";
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nTransfer-Encoding: chunked\r\n\r\n" . $body);
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 404', $response, 'an under-cap chunked body reaches the router once');
            self::assertStringContainsString('Repository not found', $response);
            self::assertSame(1, \substr_count($response, 'HTTP/1.1'), 'no duplicate dispatch on one completed buffer');
        } finally {
            $listener->stop();
        }
    }

    public function testConflictingContentLengthClaimsAreRefusedAtTheSocket(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nContent-Length: 5\r\nContent-Length: 6\r\n\r\nhello!");
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 400', $response, 'two disagreeing body-length claims cannot be framed');
            self::assertStringNotContainsString('Repository not found', $response, 'the request never reaches the router');
        } finally {
            $listener->stop();
        }
    }

    public function testAgreeingContentLengthDuplicatesStillFrameTheRequest(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nContent-Length: 5\r\nContent-Length: 5\r\n\r\nhello");
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 404', $response, 'identical duplicates are benign: the request frames and dispatches');
            self::assertStringContainsString('Repository not found', $response);
        } finally {
            $listener->stop();
        }
    }

    public function testUnknownTransferEncodingCodingIsRefusedAtTheSocket(): void
    {
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            // 028 flipped the old posture: a substring-matched 'chunkedx'
            // no longer silently frames through the co-located
            // Content-Length — an unknown coding is a framing differential
            // (chained proxies would disagree with the origin about where
            // the body ends), so the socket answers 400 before awaiting
            // any body, exactly as RFC 9112 §6.3 demands.
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nTransfer-Encoding: chunkedx\r\nContent-Length: 5\r\n\r\nhello");
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 400', $response, 'a coding the listener cannot frame is refused, not ignored');
            self::assertStringNotContainsString('Repository not found', $response, 'the request never reaches the router');
        } finally {
            $listener->stop();
        }
    }

    public function testChunkedCoexistingWithContentLengthIsRefusedAtTheSocket(): void
    {
        // 028 core: the old shape preferred chunked and dropped the CL
        // claim in silence. A fronting proxy that honors CL while the
        // origin honors chunked reads a different request from one
        // socket — the coexistence itself is the attack, so both
        // claims must be refused rather than ranked.
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nContent-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n");
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 400', $response, 'TE and CL together cannot be framed honestly');
            self::assertStringNotContainsString('Repository not found', $response, 'the request never reaches the router');
        } finally {
            $listener->stop();
        }
    }

    public function testAccessLogLineNeutralizesForgedRequestBytes(): void
    {
        // 027: method and path are client-claimed request-line bytes; an
        // embedded LF in the target used to print a second COMPLETE
        // access entry. One line in, one line out — the forged text
        // survives only as inert spaces inside the sanitized path.
        $formatter = \Closure::bind(
            static fn (?string $peer, string $method, string $path): string => HttpListener::accessLogLine($peer, $method, $path, 404, 20, 0.5),
            null,
            HttpListener::class
        );

        $line = $formatter('127.0.0.1', 'GET', "/a\naccess 1.2.3.4 GET /forged 200 0 0.0ms");
        self::assertStringNotContainsString("\n", $line, 'a claimed path cannot terminate its own log line');
        self::assertMatchesRegularExpression('/^access [^' . "\x00" . '-' . "\x1F\x7F" . ']*\z/', $line, 'one physical entry to the very byte, control-free body — the forged text survives only as inert data inside the sanitized path');
        self::assertStringContainsString('/a access 1.2.3.4', $line, 'sanitizing collapses the LF but keeps what the peer actually sent visible');

        $long = $formatter(null, 'GET', '/' . \str_repeat('x', 200));
        self::assertLessThanOrEqual(256, \strlen($long), 'an unbounded request line cannot bloat the log');
        $empty = $formatter('-', 'GET', "\x00\x1F");
        self::assertStringContainsString('<empty>', $empty, 'a fully-control path still prints as a bounded placeholder, not as blank');
    }

    public function testAccessLogEntryHonorsTheLogFormatKnob(): void
    {
        // GS-018: `log_format` stopped being decoration — the access log
        // is its shipped consumer, so the listener's rendered entry must
        // actually change shape with the field. A regression that drops
        // the logFormat argument at the bin wiring, or ignores it in the
        // listener, fails here rather than only in an operator's tail.
        $json = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            logFormat: 'json',
        );
        $text = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
        );

        $render = static function (HttpListener $listener): string {
            // Scope-bound so the private render door is reachable; `self`
            // inside a rebound closure follows the new scope, so nothing
            // here may name it.
            $bound = \Closure::bind(
                static fn (): string => $listener->accessLogEntry('127.0.0.1', 'GET', "/r\nforged", 404, 20, 0.5),
                null,
                HttpListener::class,
            );

            return (string) $bound();
        };

        $line = $render($text);
        self::assertStringStartsWith('access ', $line, 'the default shape stays the daemon-style human line');
        self::assertStringNotContainsString("\n", $line, 'the text shape keeps the 027 one-line law');

        $entry = $render($json);
        self::assertStringStartsWith('{', $entry, 'json_format emits a JSON object per line');
        $decoded = \json_decode($entry, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('access', $decoded['event']);
        self::assertSame(404, $decoded['status']);
        self::assertStringNotContainsString("\n", (string) $decoded['path'], 'the json shape carries the SAME neutralized tokens — the format maps the line shape, never the content hygiene');
    }

    public function testFramingDecisionIsParsedOnceAndRidesTheSeat(): void
    {
        // 047: the head parse lands exactly once per connection. The
        // decision is persisted on the client row in the same
        // cursor-on-the-seat shape the chunk scan already used; pre-cure
        // the head was re-split and re-regexed on every read tick and no
        // 'framing' key ever existed.
        $peer = null;
        $seat = $this->livePair($peer);
        $listener = new HttpListener($this->makeServer(null), '127.0.0.1', 0);
        $this->injectSeats($listener, [(int) $seat => $this->seat($seat)]);

        \fwrite($peer, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nContent-Length: 8\r\n\r\nhello");
        $this->assertTrue(
            $this->pump($listener, $seat),
            'three bytes short of the declared body: the seat keeps waiting'
        );

        $seats = $this->readSeats($listener);
        $this->assertArrayHasKey('framing', $seats[(int) $seat], 'the framing decision must ride the seat row, not be re-derived per tick');
        $this->assertSame(['mode' => 'length', 'length' => 8], $seats[(int) $seat]['framing']);

        \fwrite($peer, '!!!');
        $this->assertFalse($this->pump($listener, $seat), 'the completed body dispatches once and closes the seat');
        @\fclose($peer);
    }

    public function testDribbledContentLengthBodyFramesAcrossTicksViaThePersistedDecision(): void
    {
        // Behavior arm of 047: head and body fragments land in different
        // ticks, so every later tick must frame the request through the
        // persisted decision — a plumbing break here hangs the seat until
        // the deadlines reap it instead of answering with the 404.
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \fwrite($client, "POST /ghost.git/git-upload-pack HTTP/1.1\r\nHost: t\r\nContent-Length: 12\r\n\r\nhello");
            $drip = null;
            $slices = [' wor', 'ld!'];
            $sent = 0;
            $drip = $loop->addPeriodicTimer(0.05, function () use ($loop, &$drip, $client, $slices, &$sent): void {
                \fwrite($client, $slices[$sent]);
                if (++$sent === \count($slices)) {
                    $loop->cancelTimer($drip);
                }
            });
            $response = $this->readResponse($loop, $client, 1.5);

            self::assertStringStartsWith('HTTP/1.1 404', $response, 'a body arriving across ticks still dispatches exactly once');
            self::assertStringContainsString('Repository not found', $response);
            self::assertSame(1, \substr_count($response, 'HTTP/1.1'), 'one request, one response — no double dispatch on the persisted rows');
        } finally {
            $listener->stop();
        }
    }

    public function testSeatPumpReadsWithTheLibraryQuantumNotAnEightKiBSlice(): void
    {
        // Structural pin for 047's read-quantum leg: the lib law is
        // HttpWire::CHUNK_BYTES (64 KiB), and an 8 KiB slice inside
        // pumpClient is behaviorally invisible at suite scale — only a
        // source-region assertion keeps the quantum from silently
        // regressing to the old tick count.
        $method = new \ReflectionMethod(HttpListener::class, 'pumpClient');
        $lines = \file((string) $method->getFileName());
        $body = \implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertStringContainsString('HttpWire::CHUNK_BYTES', $body, 'the seat pump must read through the shared 64 KiB quantum');
        self::assertStringNotContainsString('8192', $body, 'the 8 KiB slice multiplied tick count on cap-sized pushes');
    }

    public function testResponseHeadAndBodyTravelAsSeparateWritesNotAConcatenation(): void
    {
        // Structural pin for 049's response leg: concat behaviorally
        // equals two writes on the wire, so only the source shape keeps
        // a future refactor from re-materializing a max-size body into
        // one extra combined string.
        $method = new \ReflectionMethod(HttpListener::class, 'dispatch');
        $lines = \file((string) $method->getFileName());
        $body = \implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertStringContainsString("HttpWire::writeAll(\$client, (string) \$result['body'])", $body, 'the body goes to the socket through its own bounded drain');
        self::assertStringNotContainsString(".\"\\r\\n\" . \$result[", $body, 'no head+body concatenation may return');
    }

    public function testPeerAddressHandsOutIpv6PeersWithoutBrackets(): void
    {
        $peer = \Closure::bind(static fn ($sock): ?string => HttpListener::peerAddress($sock), null, HttpListener::class);

        $v6Server = @\stream_socket_server('tcp://[::1]:0', $errno, $errstr);
        if ($v6Server === false) {
            self::markTestSkipped('no IPv6 loopback on this host: ' . $errstr);
        }
        $this->sockets[] = $v6Server;
        $bound = (string) \stream_socket_get_name($v6Server, false);
        $v6Client = @\stream_socket_client('tcp://' . $bound, $errno, $errstr, 2.0);
        self::assertIsResource($v6Client, 'v6 client connect: ' . $errstr);
        $this->sockets[] = $v6Client;
        $v6Peer = @\stream_socket_accept($v6Server, 2.0);
        self::assertIsResource($v6Peer, 'no v6 connection arrived at the server');
        $this->sockets[] = $v6Peer;
        // A bracketed '[::1]' never survives inet_pton() downstream, so
        // the accessor must publish the bare literal.
        self::assertSame('::1', $peer($v6Peer), 'the v6 peer is handed out bare, port stripped');

        $v4Server = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($v4Server, 'v4 server: ' . $errstr);
        $this->sockets[] = $v4Server;
        $bound = (string) \stream_socket_get_name($v4Server, false);
        $v4Client = @\stream_socket_client('tcp://' . $bound, $errno, $errstr, 2.0);
        self::assertIsResource($v4Client, 'v4 client connect: ' . $errstr);
        $this->sockets[] = $v4Client;
        $v4Peer = @\stream_socket_accept($v4Server, 2.0);
        self::assertIsResource($v4Peer, 'no v4 connection arrived at the server');
        $this->sockets[] = $v4Peer;
        self::assertSame('127.0.0.1', $peer($v4Peer), 'the v4 shape keeps its port-stripping behavior');
    }

    public function testIncrementalScannerAgreesWithTheWholeBufferDecoder(): void
    {
        // Closure bound to the class scope keeps the by-reference $scan
        // cursor alive across the call (ReflectionMethod::invoke drops it).
        $advance = \Closure::bind(static function (string $raw, array &$scan): void {
            HttpListener::advanceChunkScan($raw, $scan);
        }, null, HttpListener::class);
        $decode = \Closure::bind(static function (string $raw): ?string {
            return HttpListener::decodeChunked($raw);
        }, null, HttpListener::class);

        // [raw, expectedDone, expectedDecoded, expectedPayload]
        $fixtures = [
            ["5\r\nhello\r\n0\r\n\r\n", true, 5, 'hello'],
            ["5\r\nhello\r\n5\r\nworld\r\n0\r\n\r\n", true, 10, 'helloworld'],
            // The scan cursor books a chunk's bytes as promised the moment
            // its size line completes, so a truncated body still counts 5.
            ["5\r\nhel", false, 5, null],
            ["5", false, 0, null],
            ["5\r\nhello\r\n0\r\n", false, 5, null],
            // Parity on tolerance: a garbage size line hexdec()s to 0 — the
            // terminator — in BOTH implementations.
            ["xyz\r\n0\r\n\r\n", true, 0, ''],
        ];

        foreach ($fixtures as [$raw, $expectedDone, $expectedDecoded, $expectedPayload]) {
            $scan = ['pos' => 0, 'mode' => 'size', 'want' => 0, 'decoded' => 0, 'done' => false];
            $advance($raw, $scan);
            $decoded = $decode($raw);

            self::assertSame($expectedDone, $scan['done'], "scanner done-state wrong for {$raw}");
            self::assertSame($expectedDecoded, $scan['decoded'], "scanner decoded count wrong for {$raw}");
            self::assertSame(
                $expectedDone,
                $decoded !== null,
                "scanner and whole-buffer decoder disagree on completeness for {$raw}"
            );
            if ($expectedDone) {
                self::assertSame($expectedPayload, $decoded, "decoded payload wrong for {$raw}");
            }
        }
    }

    public function testLfsDownloadRefusesAnOversizeObjectBeforeReadingIt(): void
    {
        $payload = \str_repeat('X', 64);
        $oid = \hash('sha256', $payload);
        $server = $this->makeServer(16);
        (new LocalStorageBackend($this->lastConfig->lfsPath()))->write(
            $oid,
            $this->memoryStream($payload)
        );

        $server->registerRepo(Repo::new('dlrepo', $this->tmpDir . '/dlrepo.git')->withPublic(true));
        AccessControl::instance()->setAllowAnonymousRead(true);

        $response = $server->handleRequest('GET', '/dlrepo/info/lfs/objects/' . $oid, '', [], '');
        self::assertSame(413, $response['status'], 'a stored object past the cap must never be materialised');
        self::assertStringContainsString('Object too large', $response['body']);

        // Positive arm: the same object under a generous cap streams fine —
        // the guard must not break legitimate sizes.
        $roomy = $this->makeServer(1024, dirSuffix: 'roomy');
        (new LocalStorageBackend($this->lastConfig->lfsPath()))->write($oid, $this->memoryStream($payload));
        $roomy->registerRepo(Repo::new('dlrepo', $this->tmpDir . '/roomy.git')->withPublic(true));
        $ok = $roomy->handleRequest('GET', '/dlrepo/info/lfs/objects/' . $oid, '', [], '');
        self::assertSame(200, $ok['status']);
        self::assertSame($payload, $ok['body']);
    }

    /** @return resource */
    private function memoryStream(string $bytes)
    {
        $handle = \fopen('php://temp', 'r+b');
        self::assertIsResource($handle);
        \fwrite($handle, $bytes);
        \rewind($handle);

        return $handle;
    }

    public function testAnOversizedIncompleteHeadIsRefusedWith431AtTheSocket(): void
    {
        // (068) Mirror of the StatsServer 431 pin — StatsServerTest policed
        // only StatsServer's own copy of the header cap, so deleting
        // HttpListener's 431 branch kept the suite green. ~70 KB of header
        // lines with no terminating blank line: the seat buffer must hit
        // the cap and answer 431 rather than grow unbounded.
        $head = "GET /any HTTP/1.1\r\nHost: x\r\n"
            . \str_repeat("X-Pad: " . \str_repeat('a', 1024) . "\r\n", 70);
        self::assertGreaterThan(65536, \strlen($head));
        self::assertStringNotContainsString("\r\n\r\n", $head);

        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener(
            $this->makeServer(null),
            '127.0.0.1',
            0,
            $loop,
            idleTimeoutSeconds: 60.0,
            absoluteDeadlineSeconds: 60.0
        );
        $listener->start();
        try {
            $client = $this->connect($listener);
            \fwrite($client, $head);
            $response = $this->readResponse($loop, $client, 2.0);

            self::assertStringStartsWith('HTTP/1.1 431 Request Header Fields Too Large', $response);
            self::assertSame(0, $listener->activeConnectionCount(), 'the refused seat is freed');
        } finally {
            $listener->stop();
        }
    }

    public function testStartingTwiceFailsLoudlyInsteadOfStackingWatchers(): void
    {
        // (068) The double-start guard: a second start() would bind a
        // second listen socket and stack read/sweep watchers on a loop the
        // object believes it owns once — deleting the throw was green.
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener($this->makeServer(null), '127.0.0.1', 0, $loop);
        $listener->start();
        try {
            self::expectException(\RuntimeException::class);
            self::expectExceptionMessage('HttpListener is already running');
            $listener->start();
        } finally {
            $listener->stop();
        }
    }

    public function testABusyPortFailsFastWithABindError(): void
    {
        // (068) The bind-failure throw: a half-listening server is the
        // scaffold sin this listener exists to keep out, so a collision
        // must throw with the socket error attached. A raw listener jams a
        // real kernel-assigned port, then an HttpListener is pointed at it
        // (so_reuseaddr does not license two simultaneous listeners).
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $jam = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($jam, "jam socket failed: {$errstr}");
        $addr = (string) \stream_socket_get_name($jam, false);
        $port = (int) \substr($addr, (int) \strrpos($addr, ':') + 1);

        $listener = new HttpListener($this->makeServer(null), '127.0.0.1', $port, $loop);
        try {
            self::expectException(\RuntimeException::class);
            self::expectExceptionMessage('failed to bind');
            $listener->start();
        } finally {
            @\fclose($jam);
        }
    }

    /**
     * Seat-pump plumbing for the 047 pins (same idioms as
     * SeatIdentityTest): a non-blocking socket pair whose far end is the
     * registered seat, seats injected straight into the clients map, and
     * pumpClient invoked through reflection.
     *
     * @param resource|null $peer out-parameter: the writer end
     * @return resource the seat-stream end registered in the clients map
     */
    private function livePair(&$peer)
    {
        [$a, $b] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsResource($a);
        self::assertIsResource($b);
        \stream_set_blocking($a, false);
        \stream_set_blocking($b, false);
        $peer = $a;
        $this->sockets[] = $a;

        return $b;
    }

    /** @param resource $stream @return array<string, mixed> */
    private function seat($stream): array
    {
        $now = \microtime(true);

        return [
            'stream'        => $stream,
            'buffer'        => '',
            'connected_at'  => $now,
            'last_activity' => $now,
            'scan'          => ['pos' => 0, 'mode' => 'size', 'want' => 0, 'decoded' => 0, 'done' => false],
            'framing'       => null,
        ];
    }

    /** @param array<int, array<string, mixed>> $seats */
    private function injectSeats(HttpListener $listener, array $seats): void
    {
        $property = (new \ReflectionClass($listener))->getProperty('clients');
        $property->setAccessible(true);
        $property->setValue($listener, $seats);
    }

    /** @return array<int, array<string, mixed>> */
    private function readSeats(HttpListener $listener): array
    {
        $property = (new \ReflectionClass($listener))->getProperty('clients');
        $property->setAccessible(true);

        return $property->getValue($listener);
    }

    /** @param resource $client */
    private function pump(HttpListener $listener, $client): bool
    {
        $method = new \ReflectionMethod(HttpListener::class, 'pumpClient');
        $method->setAccessible(true);

        return (bool) $method->invoke($listener, $client);
    }

    private function makeServer(?int $cap, string $dirSuffix = 'shared'): Server
    {
        $dir = $dirSuffix === 'shared' ? $this->tmpDir : $this->tmpDir . '/' . $dirSuffix;
        if (!\is_dir($dir)) {
            \mkdir($dir, 0755, true);
        }
        $yaml = "name: Hardening\n";
        if ($cap !== null) {
            $yaml .= "http:\n    max_pack_bytes: {$cap}\n";
        }
        \file_put_contents($dir . '/config.yaml', $yaml);

        $this->lastConfig = Config::load($dir . '/config.yaml');

        return new Server($this->lastConfig, \SugarCraft\GitServer\AccessControl::instance());
    }

    /** @return resource */
    private function connect(HttpListener $listener)
    {
        $address = $listener->listenAddress();
        self::assertNotNull($address, 'listener never bound');
        $socket = \stream_socket_client('tcp://' . $address, $errno, $errstr, 2.0);
        self::assertIsResource($socket, "client connect failed: {$errstr}");
        $this->sockets[] = $socket;

        return $socket;
    }

    /** @param resource $client */
    private function readResponse(StreamSelectLoop $loop, $client, float $budget): string
    {
        \stream_set_blocking($client, false);
        $response = '';
        $watch = $loop->addPeriodicTimer(0.02, static function () use (&$response, $client): void {
            $chunk = @\fread($client, 65536);
            if ($chunk !== false && $chunk !== '') {
                $response .= $chunk;
            }
        });
        $loop->addTimer($budget, static fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($watch);

        return $response;
    }

    /** @param resource $client */
    private function peerClosed($client): bool
    {
        \stream_set_blocking($client, false);
        @\fread($client, 1);

        return \feof($client);
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @\rmdir($item->getPathname());
            } else {
                @\unlink($item->getPathname());
            }
        }
        @\rmdir($dir);
    }
}
