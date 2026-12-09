<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Support;

use Closure;
use React\Promise\PromiseInterface;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\Transport\TransportInterface;
use SugarCraft\WsRpc\TransportException;

use function React\Promise\reject;

/**
 * A transport whose connect() always fails — scripted reconnect exhaustion.
 */
final class FailingTransport implements TransportInterface
{
    /** @var list<Closure> */
    private array $ignored = [];

    public function connect(): PromiseInterface
    {
        return reject(new TransportException('synthetic dial failure'));
    }

    public function send(string $text): bool
    {
        throw new ConnectionClosedException('The failing transport accepts nothing.');
    }

    public function close(int $code = 1000, string $reason = ''): void
    {
    }

    public function isOpen(): bool
    {
        return false;
    }

    public function localSubprotocol(): ?string
    {
        return null;
    }

    public function onOpen(callable $listener): void
    {
        $this->ignored[] = Closure::fromCallable($listener);
    }

    public function onData(callable $listener): void
    {
        $this->ignored[] = Closure::fromCallable($listener);
    }

    public function onClose(callable $listener): void
    {
        $this->ignored[] = Closure::fromCallable($listener);
    }

    public function onDrain(callable $listener): void
    {
        $this->ignored[] = Closure::fromCallable($listener);
    }
}
