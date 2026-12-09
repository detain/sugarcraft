<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\HandshakeException;
use SugarCraft\WsRpc\Tests\Support\FakeEventLoop;
use SugarCraft\WsRpc\Transport\Frame;
use SugarCraft\WsRpc\Transport\Handshake;
use SugarCraft\WsRpc\Transport\TransportConfig;
use SugarCraft\WsRpc\Transport\WebSocketTransport;
use SugarCraft\WsRpc\WsUrl;

/**
 * End-to-end transport tests over socketpair pipes with the injected fake loop:
 * no TCP, no real time, fully hermetic. The peer end plays a scripted WebSocket server.
 */
final class WebSocketTransportTest extends TestCase
{
    /** RFC 6455 §1.3 canonical key so the handshake vector is pinned end to end. */
    private const KEY = 'dGhlIHNhbXBsZSBub25jZQ==';

    private FakeEventLoop $loop;

    /** @var \Socket|resource */
    private $client;

    /** @var \Socket|resource */
    private $peer;

    protected function setUp(): void
    {
        $this->loop = new FakeEventLoop();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$this->client, $this->peer] = $pair;
        stream_set_blocking($this->peer, false);
    }

    protected function tearDown(): void
    {
        foreach ([$this->client, $this->peer] as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function testHandshakeNegotiatesAndReportsTheEchoedSubprotocol(): void
    {
        $transport = $this->transport(TransportConfig::new()->withSubprotocols(['chat.v2', 'fallback.v1']));

        $request = $this->readFromPeer();
        $this->assertStringStartsWith("GET /rpc HTTP/1.1\r\n", $request);
        $this->assertStringContainsString('Sec-WebSocket-Key: ' . self::KEY . "\r\n", $request);
        $this->assertStringContainsString("Sec-WebSocket-Protocol: chat.v2, fallback.v1\r\n", $request);

        $resolved = false;
        $transport->connect()->then(static function () use (&$resolved): void {
            $resolved = true;
        });
        $this->assertFalse($resolved, 'connect must wait for the 101');

        $this->completeHandshake($transport, 'chat.v2');

        $this->assertTrue($resolved);
        $this->assertTrue($transport->isOpen());
        $this->assertSame('chat.v2', $transport->localSubprotocol());
    }

    public function testBadAcceptRejectsConnectAndNeverOpens(): void
    {
        $transport = $this->transport();

        $error = null;
        $transport->connect()->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        $this->writeToPeer(
            "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: aW52YWxpZGNoYWxsZW5nZQ==\r\n\r\n",
        );
        $this->loop->fireReadable();

        $this->assertInstanceOf(HandshakeException::class, $error);
        $this->assertStringContainsString('Sec-WebSocket-Accept mismatch', $error->getMessage());
        $this->assertFalse($transport->isOpen());
    }

    public function testTextFramesRoundTripBothWays(): void
    {
        $transport = $this->transport();
        $this->openTransport($transport);

        $seen = [];
        $transport->onData(static function (string $text) use (&$seen): void {
            $seen[] = $text;
        });

        $this->pushToClient($this->serverFrame(Frame::OP_TEXT, '{"jsonrpc":"2.0","id":1,"result":"ok"}'));
        $this->loop->fireReadable();

        $this->assertSame(['{"jsonrpc":"2.0","id":1,"result":"ok"}'], $seen);

        $this->assertTrue($transport->send('go'));
        $outbound = $this->unmask($this->readFromPeer());
        $this->assertSame("\x81" . chr(2) . 'go', $outbound);
    }

    public function testServerPingIsAnsweredWithAnAutomaticMaskedPong(): void
    {
        $transport = $this->transport();
        $this->openTransport($transport);

        $this->pushToClient($this->serverFrame(Frame::OP_PING, 'are-you-there'));
        $this->loop->fireReadable();

        $pong = $this->unmask($this->readFromPeer());
        $this->assertSame(\ord("\x8a"), \ord($pong[0]), 'FIN|PONG');
        $this->assertSame("\x8a" . chr(strlen('are-you-there')) . 'are-you-there', $pong);
    }

    public function testKeepalivePingsAndPongMissAbortsTheConnection(): void
    {
        $transport = $this->transport(TransportConfig::new()->withPingInterval(2.0)->withPongTimeout(3.0));
        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });
        $this->openTransport($transport);

        $this->loop->runPeriodics();
        $this->assertStringContainsString('keepalive', $this->unmask($this->readFromPeer()));
        $this->assertSame([3.0], $this->loop->pendingTimerIntervals());

        $this->loop->runDue(3.0);
        $this->assertSame([[1006, 'Peer missed its keepalive pong', false]], $closes);
        $this->assertFalse($transport->isOpen());
    }

    public function testPongBeforeTheDeadlineCancelsTheGraceTimer(): void
    {
        $transport = $this->transport(TransportConfig::new()->withPingInterval(2.0)->withPongTimeout(3.0));
        $this->openTransport($transport);

        $this->loop->runPeriodics();
        $this->assertSame([3.0], $this->loop->pendingTimerIntervals());

        $this->pushToClient($this->serverFrame(Frame::OP_PONG, 'keepalive'));
        $this->loop->fireReadable();

        $this->assertSame([], $this->loop->pendingTimerIntervals());
        $this->assertTrue($transport->isOpen());
    }

    public function testLocalCloseExchangesCloseFramesAndReportsOnce(): void
    {
        $transport = $this->transport();
        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });
        $this->openTransport($transport);

        $transport->close(Frame::CLOSE_NORMAL, 'done');

        $outbound = $this->unmask($this->readFromPeer());
        $this->assertSame("\x88" . chr(6) . pack('n', 1000) . 'done', $outbound);

        $this->pushToClient($this->serverFrame(Frame::OP_CLOSE, pack('n', 1000) . 'done'));
        $this->loop->fireReadable();

        $this->assertSame([[1000, 'done', true]], $closes);
        $this->assertTrue($transport instanceof WebSocketTransport);
    }

    public function testPeerCloseIsEchoedAndReportedWithThePeerCode(): void
    {
        $transport = $this->transport();
        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });
        $this->openTransport($transport);

        $this->pushToClient($this->serverFrame(Frame::OP_CLOSE, pack('n', Frame::CLOSE_GOING_AWAY)));
        $this->loop->fireReadable();

        $this->assertSame([[1001, '', true]], $closes);
        $echo = $this->unmask($this->readFromPeer());
        $this->assertSame("\x88" . chr(2) . pack('n', 1001), $echo);
    }

    public function testAbruptEofReportsAbnormalClose(): void
    {
        $transport = $this->transport();
        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });
        $this->openTransport($transport);

        fclose($this->peer);
        $this->peer = null;
        $this->loop->fireReadable();

        $this->assertSame([[1006, '', false]], $closes);
        $this->assertFalse($transport->isOpen());
    }

    public function testProtocolViolationClosesAtTheAdvisedCode(): void
    {
        $transport = $this->transport();
        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });
        $this->openTransport($transport);

        $this->pushToClient($this->serverFrame(Frame::OP_BINARY, 'not-acceptable'));
        $this->loop->fireReadable();

        $this->assertSame([[1003, 'BINARY frames are not supported by this text-only client', false]], $closes);
        $echo = $this->unmask($this->readFromPeer());
        self::assertSame(0x88, \ord($echo[0]), 'FIN|CLOSE header');
        self::assertSame(pack('n', 1003), substr($echo, 2, 2), 'the advised close code leads the payload');
    }

    public function testConnectDeadlineFiresTheHandshakeTimeout(): void
    {
        $transport = $this->transport(TransportConfig::new()->withConnectTimeout(5.0));

        $error = null;
        $transport->connect()->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        $this->assertSame([5.0], $this->loop->pendingTimerIntervals());

        $this->loop->runDue(5.0);

        $this->assertInstanceOf(HandshakeException::class, $error);
        $this->assertStringContainsString('timed out after 5', $error->getMessage());
        $this->assertFalse($transport->isOpen());
    }

    public function testCloseBeforeHandshakeCompletesAbortsQuietly(): void
    {
        $transport = $this->transport();

        $error = null;
        $transport->connect()->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });

        $transport->close(Frame::CLOSE_GOING_AWAY, 'nope');

        $this->assertInstanceOf(ConnectionClosedException::class, $error);
        $this->assertStringContainsString('before the handshake completed', $error->getMessage());
        $this->assertSame([[1001, 'nope', true]], $closes);
    }

    public function testSendAndConnectRefuseStatesOutsideTheirContract(): void
    {
        $transport = $this->transport();

        $this->expectException(ConnectionClosedException::class);
        $this->expectExceptionMessage('Cannot send on a');

        $transport->send('too-early');
    }

    public function testConnectOnDeadTransportIsRefused(): void
    {
        $transport = $this->transport();
        $this->openTransport($transport);
        $transport->close();
        $this->pushToClient($this->serverFrame(Frame::OP_CLOSE, pack('n', 1000)));
        $this->loop->fireReadable();

        $failure = null;
        $transport->connect()->then(null, static function (\Throwable $error) use (&$failure): void {
            $failure = $error;
        });

        self::assertInstanceOf(ConnectionClosedException::class, $failure);
        self::assertMatchesRegularExpression('/connect\(\) on a/', (string) $failure->getMessage());
    }

    public function testCongestedWriterRefusesAndDrainsInOrder(): void
    {
        $transport = $this->transport(TransportConfig::new()->withMaxMessageBytes(4194304));
        $this->openTransport($transport);

        $drained = 0;
        $transport->onDrain(function () use (&$drained): void {
            $drained++;
        });

        // Kernel buffer auto-tuning makes any single-size assumption fragile, so
        // hammer with 64 KiB frames until a partial write forces congestion;
        // from that moment the transport must REFUSE, not double-queue.
        $chunk = str_repeat('a', 65536);
        $refused = false;
        for ($i = 0; $i < 2048 && !$refused; $i++) {
            $refused = !$transport->send($chunk);
        }

        self::assertTrue($refused, 'a saturated writer must eventually refuse');

        // Tick-driven: fireWritable() calls flushWrites() synchronously, so
        // bounded ticks alone drain the queue — no kernel sleeps needed.
        $received = '';
        $attempts = 0;
        while ($drained === 0 && $attempts++ < 2048) {
            $this->loop->fireWritable();
            $received .= $this->drainPeer(400000);
        }

        $this->assertGreaterThan(0, $drained, 'an emptied queue must fire onDrain');
        // Payload bytes ride masked, so the honest FIFO oracle is the first
        // frame's UNMASKED header: 65536 bytes of payload demand the 64-bit
        // extended form (\x81\xff), and it must be the stream's opening bytes.
        self::assertSame("\x81\xff", substr($received, 0, 2), 'the accepted head frame goes out first');

        // The hammer phase left unread bytes in the socket buffer; flush them
        // until the wire goes quiet so the probe frame below is unambiguous.
        $attempts = 0;
        $quiet = 0;
        while ($quiet < 2 && $attempts++ < 8192) {
            $this->loop->fireWritable();
            $backlog = $this->drainPeer(400000);
            $received .= $backlog;
            $quiet = $backlog === '' ? $quiet + 1 : 0;
        }

        self::assertSame(2, $quiet, 'the backlog must fully drain before the probe');

        // Client-to-server frames wear the MASK bit (0x80 in the length
        // octet) and a masked payload, so the probe oracle is structural:
        // header 0x81|0x88 for a masked single-frame 8-byte TEXT, then the
        // 4-byte key, then the XOR-masked payload. The socket is quiet, so
        // the next bytes on the wire ARE exactly this frame.
        $this->assertTrue($transport->send('now-free'), 'after drain the writer accepts again');

        $probe = '';
        $attempts = 0;
        while (strlen($probe) < 14 && $attempts++ < 512) {
            $this->loop->fireWritable();
            $probe .= $this->drainPeer(400000);
        }

        self::assertSame("\x81\x88", substr($probe, 0, 2), 'masked TEXT header with an 8-byte payload');
        $key = substr($probe, 2, 4);
        $payload = '';
        for ($i = 0; $i < 8; $i++) {
            $payload .= chr(ord($probe[6 + $i]) ^ ord($key[$i % 4]));
        }
        self::assertSame('now-free', $payload, 'the post-drain send reaches the wire intact');
    }

    private function transport(?TransportConfig $config = null): WebSocketTransport
    {
        return WebSocketTransport::forStream(
            $this->client,
            WsUrl::parse('ws://127.0.0.1:9/rpc'),
            $config,
            $this->loop,
            self::KEY,
        );
    }

    private function openTransport(WebSocketTransport $transport): void
    {
        $this->readFromPeer();
        $this->completeHandshake($transport);
    }

    private function completeHandshake(WebSocketTransport $transport, ?string $chosen = null): void
    {
        $headers = [
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Accept: ' . Handshake::acceptValue(self::KEY),
        ];
        if ($chosen !== null) {
            $headers[] = 'Sec-WebSocket-Protocol: ' . $chosen;
        }
        $this->writeToPeer("HTTP/1.1 101 Switching Protocols\r\n" . implode("\r\n", $headers) . "\r\n\r\n");
        $this->loop->fireReadable();
    }

    /** @param mixed $bytes */
    private function pushToClient($bytes): void
    {
        $this->writeToPeer((string) $bytes);
    }

    private function writeToPeer(string $bytes): void
    {
        $this->assertIsResource($this->peer);
        $written = 0;
        $total = strlen($bytes);
        while ($written < $total) {
            $chunk = fwrite($this->peer, substr($bytes, $written));
            if ($chunk === false || $chunk === 0) {
                $this->fail('Could not deliver bytes to the transport through the pair.');
            }
            $written += $chunk;
        }
    }

    /** Read everything the client side has produced so far (non-blocking). */
    private function readFromPeer(): string
    {
        $this->assertIsResource($this->peer);
        stream_set_blocking($this->peer, false);

        $out = '';
        $attempts = 0;
        while (true) {
            $chunk = fread($this->peer, 8192);
            if ($chunk !== false && $chunk !== '') {
                $out .= $chunk;
                if (strlen($chunk) < 8192 && $attempts++ > 2) {
                    break;
                }
                continue;
            }
            break;
        }

        return $out;
    }

    private function drainPeer(int $limit): string
    {
        $this->assertIsResource($this->peer);
        $chunk = fread($this->peer, $limit);

        return $chunk === false ? '' : $chunk;
    }

    /** Decode one masked client frame from raw bytes into its unmasked wire form. */
    private function unmask(string $bytes): string
    {
        $this->assertGreaterThanOrEqual(6, strlen($bytes), 'a masked frame carries at least header+key');
        $first = \ord($bytes[0]);
        $second = \ord($bytes[1]);
        $this->assertSame(0x80, $second & 0x80, 'client frames must be masked');
        $length = $second & 0x7F;
        $this->assertLessThan(126, $length, 'test frames stay inside the 7-bit length form');
        $key = substr($bytes, 2, 4);
        $payload = substr($bytes, 6, $length);
        $unmasked = '';
        for ($i = 0, $n = strlen($payload); $i < $n; $i++) {
            $unmasked .= $payload[$i] ^ $key[$i % 4];
        }

        return \chr($first) . \chr($length) . $unmasked;
    }

    /** Build an UNMASKED server-to-client frame as RFC 6455 requires on the wire. */
    private function serverFrame(int $opcode, string $payload): string
    {
        $length = strlen($payload);
        $this->assertLessThanOrEqual(125, $length, 'test server frames stay short');

        return \chr(0x80 | $opcode) . \chr($length) . $payload;
    }
}
