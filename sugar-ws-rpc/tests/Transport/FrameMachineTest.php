<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use Evenement\EventEmitterTrait;
use PHPUnit\Framework\TestCase;
use React\Stream\DuplexStreamInterface;
use React\Stream\WritableStreamInterface;
use SugarCraft\WsRpc\Transport\FrameMachine;

/**
 * Locks the frame machine over a handed stream: permissive close codes, epoch
 * guards, and the ping→pong / close-echo replies the dialer's own rules forbid.
 */
final class FrameMachineTest extends TestCase
{
    /** A completed text message arrives at the payload sink, once. */
    public function testTextFrameIsDelivered(): void
    {
        $seen = [];
        [$machine, $stream] = $this->machine(onPayload: function (string $payload) use (&$seen): void {
            $seen[] = $payload;
        });

        $stream->emit('data', [self::serverFrame(0x1, 'hello')]);

        self::assertSame(['hello'], $seen);
        self::assertSame([], $stream->writes, 'a plain message earns no reply frame');
    }

    /** A server PING is answered with a masked PONG carrying the same payload. */
    public function testPingIsAnsweredWithPong(): void
    {
        [$machine, $stream] = $this->machine();

        $stream->emit('data', [self::serverFrame(0x9, 'beat')]);

        self::assertCount(1, $stream->writes);
        $reply = $stream->writes[0];
        self::assertSame(0x0A, \ord($reply[0]) & 0x0F, 'the reply must be a PONG');
        self::assertSame(0x80, \ord($reply[0]) & 0x80, 'FIN');
        self::assertSame(0x80, \ord($reply[1]) & 0x80, 'client replies are masked');
        self::assertSame('beat', self::decodeMasked($reply));
    }

    /** While replies are forbidden the PING goes unanswered — and unthrown. */
    public function testPingIsIgnoredWhenWritingDisallowed(): void
    {
        [$machine, $stream] = $this->machine(allowed: false);

        $stream->emit('data', [self::serverFrame(0x9, 'beat')]);

        self::assertSame([], $stream->writes);
    }

    /** A 1012 close is echoed with its own code, ends the socket, and is reported. */
    public function testServerCloseIsEchoedEndedAndReported(): void
    {
        $report = null;
        [$machine, $stream] = $this->machine(onServerClose: function (int $code, string $reason) use (&$report): void {
            $report = [$code, $reason];
        });

        $stream->emit('data', [self::serverFrame(0x8, \pack('n', 1012) . 'try later')]);

        self::assertSame([1012, 'try later'], $report);
        self::assertCount(1, $stream->writes);
        self::assertSame(0x08, \ord($stream->writes[0][0]) & 0x0F, 'the reply must be a CLOSE');
        // The echo carries the code alone — the host never echoed the reason back.
        self::assertSame(\pack('n', 1012), self::decodeMasked($stream->writes[0]));
        self::assertSame(1, $stream->endCount);
    }

    /** A close with no payload is reported as 1000 with an empty reason. */
    public function testBareCloseReadsAsNormal(): void
    {
        $report = null;
        [$machine, $stream] = $this->machine(onServerClose: function (int $code, string $reason) use (&$report): void {
            $report = [$code, $reason];
        });

        $stream->emit('data', [self::serverFrame(0x8, '')]);

        self::assertSame([1000, ''], $report);
    }

    /**
     * Even when the echo is suppressed the consumer still learns the server
     * closed — a frame that rode the initial bytes was parsed before any gate.
     */
    public function testServerCloseReportsWithoutWriting(): void
    {
        $report = null;
        [$machine, $stream] = $this->machine(
            allowed: false,
            initialBytes: self::serverFrame(0x8, \pack('n', 1013)),
            onServerClose: function (int $code, string $reason) use (&$report): void {
                $report = [$code, $reason];
            },
        );

        self::assertSame([1013, ''], $report);
        self::assertSame([], $stream->writes);
        self::assertSame(0, $stream->endCount, 'an echo we may not send also may not end the socket');
    }

    /**
     * Host-parity: while replies are forbidden the parser never runs at all, so
     * a CLOSE arriving over the wire is ignored entirely — no report, no echo.
     */
    public function testCloseFromTheWireIsIgnoredWhileWritingDisallowed(): void
    {
        $report = null;
        [$machine, $stream] = $this->machine(
            allowed: false,
            onServerClose: function (int $code, string $reason) use (&$report): void {
                $report = [$code, $reason];
            },
        );

        $stream->emit('data', [self::serverFrame(0x8, \pack('n', 1013))]);

        self::assertNull($report, 'the gate sits before the parser, exactly as the host wired it');
        self::assertSame([], $stream->writes);
        self::assertSame(0, $stream->endCount);
    }

    /** A stale wiring cannot wake the consumer with data, close, or error. */
    public function testStaleWiringIsSilent(): void
    {
        $wakes = [];
        [$machine, $stream] = $this->machine(
            current: false,
            onPayload: function (string $payload) use (&$wakes): void {
                $wakes[] = 'payload';
            },
            onStreamClosed: function () use (&$wakes): void {
                $wakes[] = 'closed';
            },
            onStreamFailed: function (\Throwable $e) use (&$wakes): void {
                $wakes[] = 'failed';
            },
        );

        $stream->emit('data', [self::serverFrame(0x1, 'late')]);
        $stream->emit('close');
        $stream->emit('error', [new \RuntimeException('boom')]);

        self::assertSame([], $wakes);
        self::assertSame([], $stream->writes, 'stale wiring owes no replies');
    }

    /** While the wiring is current, close and error reach the consumer once. */
    public function testStreamEventsReachTheConsumer(): void
    {
        $wakes = [];
        [$machine, $stream] = $this->machine(
            onStreamClosed: function () use (&$wakes): void {
                $wakes[] = 'closed';
            },
            onStreamFailed: function (\Throwable $e) use (&$wakes): void {
                $wakes[] = 'failed';
            },
        );

        $stream->emit('close');
        $stream->emit('error', [new \RuntimeException('boom')]);

        self::assertSame(['closed', 'failed'], $wakes);
    }

    /** Initial bytes the connect path already read are pumped at construction. */
    public function testInitialBytesAreFedImmediately(): void
    {
        $seen = [];
        [$machine, $stream] = $this->machine(
            initialBytes: self::serverFrame(0x1, 'early'),
            onPayload: function (string $payload) use (&$seen): void {
                $seen[] = $payload;
            },
        );

        self::assertSame(['early'], $seen, 'the opening frame must arrive before any data event');
    }

    /** Outbound text rides the socket framed, masked, and alone. */
    public function testSendTextWritesOneMaskedFrame(): void
    {
        [$machine, $stream] = $this->machine();

        $machine->sendText('ping-payload-as-text');

        self::assertCount(1, $stream->writes);
        self::assertSame(0x01, \ord($stream->writes[0][0]) & 0x0F);
        self::assertSame(0x80, \ord($stream->writes[0][0]) & 0x80, 'FIN');
        self::assertSame('ping-payload-as-text', self::decodeMasked($stream->writes[0]));
    }

    /** The outbound goodbye writes the close frame and ends the socket. */
    public function testSendCloseWritesAndEnds(): void
    {
        [$machine, $stream] = $this->machine();

        $machine->sendClose(1000, 'bye');

        self::assertCount(1, $stream->writes);
        self::assertSame(0x08, \ord($stream->writes[0][0]) & 0x0F);
        self::assertStringContainsString('bye', self::decodeMasked($stream->writes[0]));
        self::assertSame(1, $stream->endCount);
    }

    /** A frame over the budget is refused as 1009, never delivered. */
    public function testOversizedFrameClosesAsTooBig(): void
    {
        $delivered = 0;
        $report = null;
        [$machine, $stream] = $this->machine(
            maxBytes: 8,
            onPayload: function (string $payload) use (&$delivered): void {
                ++$delivered;
            },
            onServerClose: function (int $code, string $reason) use (&$report): void {
                $report = [$code, $reason];
            },
        );

        $stream->emit('data', [self::serverFrame(0x1, 'far too many bytes')]);

        self::assertSame(0, $delivered);
        self::assertSame([1009, 'Maximum frame size exceeded'], $report);
    }

    /** The checker admits 1012-1014 the upstream table predates, and the spec trio stays out. */
    public function testCloseCodeTruthTable(): void
    {
        $checker = FrameMachine::permissiveCloseChecker();

        foreach ([1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 1012, 1013, 1014, 3000, 4000] as $admitted) {
            self::assertTrue($checker($admitted), (string) $admitted);
        }

        foreach ([1004, 1005, 1006, 1015, 1999, 999, 5000] as $refused) {
            self::assertFalse($checker($refused), (string) $refused);
        }
    }

    /**
     * @return array{FrameMachine, RecordingDuplex}
     */
    private function machine(
        bool $current = true,
        bool $allowed = true,
        int $maxBytes = FrameMachine::DEFAULT_MAX_FRAME_BYTES,
        string $initialBytes = '',
        ?\Closure $onPayload = null,
        ?\Closure $onServerClose = null,
        ?\Closure $onStreamClosed = null,
        ?\Closure $onStreamFailed = null,
    ): array {
        $stream = new RecordingDuplex();
        $machine = new FrameMachine(
            stream: $stream,
            isCurrent: static fn(): bool => $current,
            isWritingAllowed: static fn(): bool => $allowed,
            onPayload: $onPayload ?? static function (string $payload): void {
            },
            onBadFrame: static function (\Throwable $e): void {
                throw $e;
            },
            onStreamClosed: $onStreamClosed ?? static function (): void {
            },
            onStreamFailed: $onStreamFailed ?? static function (\Throwable $e): void {
            },
            onServerClose: $onServerClose ?? static function (int $code, string $reason): void {
            },
            maxFrameBytes: $maxBytes,
            initialBytes: $initialBytes,
        );

        return [$machine, $stream];
    }

    /** An unmasked server frame (FIN set, short payload) for feeding the machine. */
    private static function serverFrame(int $opcode, string $payload): string
    {
        return \chr(0x80 | $opcode) . \chr(\strlen($payload)) . $payload;
    }

    /** Undo ratchet's client reply mask to recover the payload bytes. */
    private static function decodeMasked(string $frame): string
    {
        $length = \ord($frame[1]) & 0x7F;
        self::assertSame(0x80, \ord($frame[1]) & 0x80, 'replies must be masked');
        $key = \substr($frame, 2, 4);
        $payload = \substr($frame, 6, $length);
        $out = '';
        for ($i = 0; $i < $length; ++$i) {
            $out .= \chr(\ord($payload[$i]) ^ \ord($key[$i % 4]));
        }

        return $out;
    }
}

/** Records every byte the machine writes; nothing flows through it on its own. */
final class RecordingDuplex implements DuplexStreamInterface
{
    use EventEmitterTrait;

    /** @var list<string> */
    public array $writes = [];
    public int $endCount = 0;
    public int $closeCount = 0;

    public function isReadable(): bool
    {
        return true;
    }

    public function isWritable(): bool
    {
        return true;
    }

    public function pause(): void
    {
    }

    public function resume(): void
    {
    }

    public function pipe(WritableStreamInterface $dest, array $options = []): WritableStreamInterface
    {
        return $dest;
    }

    public function write($data): bool
    {
        $this->writes[] = (string) $data;

        return true;
    }

    public function end($data = null): void
    {
        if ($data !== null) {
            $this->writes[] = (string) $data;
        }
        ++$this->endCount;
    }

    public function close(): void
    {
        ++$this->closeCount;
    }
}
