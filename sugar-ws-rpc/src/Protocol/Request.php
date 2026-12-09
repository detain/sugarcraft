<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Protocol;

/**
 * An incoming JSON-RPC request or notification.
 *
 * A notification is a request without an id: it asks for no answer, so the
 * client fans it out to notification listeners and sends nothing back. A
 * request carries the id the handler's reply (result or error) must echo.
 * Construction is the codec's job — by the time this exists, every field is
 * already validated.
 */
final class Request
{
    /** @param array<array-key, mixed> $params */
    public function __construct(
        public readonly string $method,
        public readonly array $params = [],
        public readonly int|string|null $id = null,
        public readonly bool $hasId = false,
    ) {
    }

    public function method(): string
    {
        return $this->method;
    }

    /** @return array<array-key, mixed> */
    public function params(): array
    {
        return $this->params;
    }

    public function id(): int|string|null
    {
        return $this->id;
    }

    public function hasId(): bool
    {
        return $this->hasId;
    }

    public function isNotification(): bool
    {
        return !$this->hasId;
    }
}
