<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\WsRpc\ConnectionClosedException;

use function React\Promise\resolve;

/**
 * A scripted, hermetic transport for tests and in-process peers: no sockets,
 * no timers. A fake server drives it by pushing messages and recording the
 * frames the client sent.
 *
 * Text-only policy: {@see pushBinary()} simulates the one violation a server
 * can commit that the client must act on — it reports an unsupported-data
 * close exactly as {@see WebSocketTransport} would.
 */
final class InMemoryTransport implements TransportInterface
{
    /** @var list<callable(): void> */
    private array $openListeners = [];

    /** @var list<callable(string): void> */
    private array $dataListeners = [];

    /** @var list<callable(int, string, bool): void> */
    private array $closeListeners = [];

    /** @var list<callable(): void> */
    private array $drainListeners = [];

    /** @var list<string> */
    private array $sent = [];

    private ?Deferred $connectDeferred = null;

    private bool $open = false;

    private bool $closed = false;

    private bool $congested = false;

    /**
     * @param  ?string  $subprotocol  the value {@see localSubprotocol()} reports
     */
    public function __construct(private readonly ?string $subprotocol = null)
    {
    }

    public function connect(): PromiseInterface
    {
        if ($this->closed) {
            throw new \LogicException('connect() called on a closed InMemoryTransport');
        }

        if ($this->open) {
            return resolve(null);
        }

        $this->connectDeferred ??= new Deferred();

        return $this->connectDeferred->promise();
    }

    /**
     * Script the successful completion of the (simulated) handshake.
     */
    public function openConnection(): void
    {
        if ($this->open || $this->closed) {
            return;
        }

        $this->open = true;

        if ($this->connectDeferred !== null) {
            $deferred = $this->connectDeferred;
            $this->connectDeferred = null;
            $deferred->resolve(null);
        }

        foreach ($this->openListeners as $listener) {
            $listener();
        }
    }

    /**
     * Deliver a TEXT message from the fake server to the client.
     */
    public function pushText(string $text): void
    {
        if (!$this->open) {
            throw new \LogicException('pushText() before the connection was opened');
        }

        foreach ($this->dataListeners as $listener) {
            $listener($text);
        }
    }

    /**
     * Deliver a server-side BINARY frame: the text-only policy responds by
     * closing with 1003, exactly as the live transport does.
     */
    public function pushBinary(): void
    {
        if (!$this->open) {
            throw new \LogicException('pushBinary() before the connection was opened');
        }

        $this->emitClose(Frame::CLOSE_UNSUPPORTED_DATA, 'BINARY frames are not supported by this text-only client', false);
    }

    /**
     * Deliver a CLOSE frame the server initiated (code, reason) — after this
     * the fake peer is gone; the client's onClose listeners fire once.
     */
    public function injectClose(int $code, string $reason = '', bool $wasClean = true): void
    {
        $this->emitClose($code, $reason, $wasClean);
    }

    /**
     * Simulate the write side stalling: the next send() returns false until
     * {@see releaseCongestion()} flushes the queue and fires onDrain.
     */
    public function setCongested(bool $congested): void
    {
        $this->congested = $congested;
    }

    /**
     * End the stall: deliver queued sends and fire drain listeners.
     */
    public function releaseCongestion(): void
    {
        if (!$this->congested) {
            return;
        }

        $this->congested = false;

        foreach ($this->drainListeners as $listener) {
            $listener();
        }
    }

    /**
     * Congestion contract (see WebSocketTransport::send): TRUE when the
     * bytes are accepted, FALSE when refused — refused bytes are NOT
     * recorded, the caller keeps ownership and retries on drain.
     */
    public function send(string $text): bool
    {
        if (!$this->open) {
            throw new ConnectionClosedException();
        }

        if ($this->congested) {
            return false;
        }

        $this->sent[] = $text;

        return true;
    }

    public function close(int $code = Frame::CLOSE_NORMAL, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->emitClose($code, $reason, true);
    }

    public function isOpen(): bool
    {
        return $this->open && !$this->closed;
    }

    public function localSubprotocol(): ?string
    {
        return $this->subprotocol;
    }

    public function onOpen(callable $listener): void
    {
        $this->openListeners[] = \Closure::fromCallable($listener);
    }

    public function onData(callable $listener): void
    {
        $this->dataListeners[] = \Closure::fromCallable($listener);
    }

    public function onClose(callable $listener): void
    {
        $this->closeListeners[] = \Closure::fromCallable($listener);
    }

    public function onDrain(callable $listener): void
    {
        $this->drainListeners[] = \Closure::fromCallable($listener);
    }

    /**
     * Everything the client asked us to send, in order.
     *
     * @return  list<string>
     */
    public function sentTexts(): array
    {
        return $this->sent;
    }

    /**
     * How many frames were sent — convenience for count-style assertions.
     */
    public function sentCount(): int
    {
        return count($this->sent);
    }

    private function emitClose(int $code, string $reason, bool $wasClean): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->open = false;

        foreach ($this->closeListeners as $listener) {
            $listener($code, $reason, $wasClean);
        }
    }
}
