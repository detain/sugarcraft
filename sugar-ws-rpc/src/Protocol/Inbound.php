<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Protocol;

/**
 * The classified result of decoding one inbound WebSocket text message.
 *
 * Exactly one of the three kinds is present: a list of responses (batch or
 * single — the batch flag records which), a list of requests/notifications,
 * or an unrecoverable protocol error the codec could not shape into a frame.
 * The error case carries the id to echo back (null when it could not be read)
 * so the client can answer the offending frame instead of ignoring it.
 */
final class Inbound
{
    /** @param list<RpcResponse> $responses @param list<Request> $requests */
    private function __construct(
        public readonly string $kind,
        public readonly array $responses = [],
        public readonly array $requests = [],
        public readonly bool $batch = false,
        public readonly ?RpcError $error = null,
        public readonly int|string|null $echoId = null,
    ) {
    }

    public const KIND_RESPONSES = 'responses';
    public const KIND_REQUESTS = 'requests';
    public const KIND_ERROR = 'error';

    /** @param list<RpcResponse> $responses */
    public static function responses(array $responses, bool $batch): self
    {
        return new self(self::KIND_RESPONSES, responses: $responses, batch: $batch);
    }

    /** @param list<Request> $requests */
    public static function requests(array $requests, bool $batch): self
    {
        return new self(self::KIND_REQUESTS, requests: $requests, batch: $batch);
    }

    public static function error(RpcError $error, int|string|null $echoId = null): self
    {
        return new self(self::KIND_ERROR, error: $error, echoId: $echoId);
    }

    public function isResponses(): bool
    {
        return $this->kind === self::KIND_RESPONSES;
    }

    public function isRequests(): bool
    {
        return $this->kind === self::KIND_REQUESTS;
    }

    public function isError(): bool
    {
        return $this->kind === self::KIND_ERROR;
    }

    /** @return list<RpcResponse> @throws \LogicException on a kind mismatch */
    public function responseList(): array
    {
        if ($this->kind !== self::KIND_RESPONSES) {
            throw new \LogicException('inbound message holds no responses');
        }

        return $this->responses;
    }

    /** @return list<Request> @throws \LogicException on a kind mismatch */
    public function requestList(): array
    {
        if ($this->kind !== self::KIND_REQUESTS) {
            throw new \LogicException('inbound message holds no requests');
        }

        return $this->requests;
    }

    /** @throws \LogicException when the message decoded cleanly */
    public function protocolError(): RpcError
    {
        if ($this->error === null) {
            throw new \LogicException('inbound message carries no protocol error');
        }

        return $this->error;
    }
}
