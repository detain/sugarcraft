<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Support;

use React\Promise\PromiseInterface;
use SugarCraft\WsRpc\Transport\Frame;
use SugarCraft\WsRpc\Transport\InMemoryTransport;
use SugarCraft\WsRpc\Transport\TransportInterface;
use SugarCraft\WsRpc\TransportException;

/**
 * An InMemoryTransport wrapper whose write side fails on demand: any frame
 * whose JSON-RPC "method" equals a poisoned name throws TransportException —
 * as if the socket refused exactly THAT frame's bytes — while the session
 * stays open and every other frame flows through untouched. This is the
 * hermetic shape the per-call write-isolation law (MAJOR-1) pins against.
 * Poison names are matched as the literal `"method":"<name>"` fragment, so
 * identifier-shaped names only (which is all JsonRpc encodes in tests).
 */
final class SelectiveWriteFailureTransport implements TransportInterface
{
    private readonly InMemoryTransport $inner;

    /** @var list<string> */
    private array $poisoned = [];

    public function __construct(?string $subprotocol = null)
    {
        $this->inner = new InMemoryTransport($subprotocol);
    }

    public function poisonMethod(string $name): void
    {
        $this->poisoned[] = $name;
    }

    public function connect(): PromiseInterface
    {
        return $this->inner->connect();
    }

    public function send(string $text): bool
    {
        foreach ($this->poisoned as $name) {
            if (str_contains($text, '"method":"' . $name . '"')) {
                throw new TransportException('Synthetic write failure for a frame carrying method ' . $name . '.');
            }
        }

        return $this->inner->send($text);
    }

    public function close(int $code = Frame::CLOSE_NORMAL, string $reason = ''): void
    {
        $this->inner->close($code, $reason);
    }

    public function isOpen(): bool
    {
        return $this->inner->isOpen();
    }

    public function localSubprotocol(): ?string
    {
        return $this->inner->localSubprotocol();
    }

    public function onOpen(callable $listener): void
    {
        $this->inner->onOpen($listener);
    }

    public function onData(callable $listener): void
    {
        $this->inner->onData($listener);
    }

    public function onClose(callable $listener): void
    {
        $this->inner->onClose($listener);
    }

    public function onDrain(callable $listener): void
    {
        $this->inner->onDrain($listener);
    }

    // Scripting surface, forwarded so pins read exactly like the InMemory ones.

    public function openConnection(): void
    {
        $this->inner->openConnection();
    }

    public function pushText(string $text): void
    {
        $this->inner->pushText($text);
    }

    public function setCongested(bool $congested): void
    {
        $this->inner->setCongested($congested);
    }

    public function releaseCongestion(): void
    {
        $this->inner->releaseCongestion();
    }

    /**
     * @return list<string>
     */
    public function sentTexts(): array
    {
        return $this->inner->sentTexts();
    }
}
