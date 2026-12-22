<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Workspace;

use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\McpClient\Protocol\JsonRpc;

/**
 * A wire client as a {@see RelayTarget}: the frames go through the connection's
 * {@see \SugarCraft\Code\Server\Ws\Outbox}, a durable event as an ordinary frame and a
 * live-only one through `pushEphemeral`, exactly as the gateway sent them before the
 * relay targets were an interface.
 */
final class ConnectionTarget implements RelayTarget
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Dispatcher $primary,
    ) {
    }

    public function id(): string
    {
        return $this->connection->id();
    }

    public function isOpen(): bool
    {
        return $this->connection->isOpen();
    }

    /** A connection takes every event; its viewer pin is checked by the gateway. */
    public function accepts(?string $sessionId): bool
    {
        return true;
    }

    public function viewerSessions(): ?array
    {
        return $this->connection->viewerSessions();
    }

    public function sight(): ClientSight
    {
        return ClientSight::ofConnection($this->connection);
    }

    public function deliver(?array $message, string $text, ?string $coalesceKey, bool $ephemeral, ?int $seq, ?string $sessionId): void
    {
        $outbox = $this->primary->outboxFor($this->connection);
        if (!$ephemeral || $message === null) {
            // Unregistered means closed: nothing queues for a gone peer.
            $outbox?->push($text);

            return;
        }
        // Decoded to arrays, an empty object is an empty list, and would be sent as one.
        $outbox?->pushEphemeral(\str_contains($text, '{}') ? self::withEmptyObjects($message, \json_decode($text, false, JsonRpc::MAX_DEPTH)) : $message, $coalesceKey);
    }

    /** $value, decoded to arrays, with the empty objects of $decoded (the same text, decoded to objects) kept as such. */
    private static function withEmptyObjects(mixed $value, mixed $decoded): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if ($value === []) {
            return $decoded instanceof \stdClass ? $decoded : [];
        }
        foreach ((array) $decoded as $key => $item) {
            $value[$key] = self::withEmptyObjects($value[$key] ?? null, $item);
        }

        return $value;
    }

    /** A wire client is told by the overflow notice it is sent, not by the gateway's bookkeeping. */
    public function unfollowed(string $sessionId): void
    {
    }
}
