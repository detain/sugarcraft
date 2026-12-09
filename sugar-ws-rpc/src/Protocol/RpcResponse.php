<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Protocol;

/**
 * An incoming JSON-RPC response frame: exactly one of result or error, plus
 * the id of the request it answers.
 *
 * The id is kept in its decoded form (int or string) and matched by its
 * string spelling, mirroring how JSON object keys collapse — two peers that
 * echo 7 and "7" are treated as addressing the same call on purpose.
 */
final class RpcResponse
{
    private function __construct(
        public readonly int|string|null $id,
        public readonly bool $hasResult,
        public readonly mixed $result,
        public readonly ?RpcError $error,
    ) {
    }

    public static function ok(int|string|null $id, mixed $result): self
    {
        return new self($id, true, $result, null);
    }

    public static function failure(int|string|null $id, RpcError $error): self
    {
        return new self($id, false, null, $error);
    }

    public function id(): int|string|null
    {
        return $this->id;
    }

    public function isError(): bool
    {
        return $this->error !== null;
    }

    public function hasResult(): bool
    {
        return $this->hasResult;
    }

    /** @throws \LogicException when the response is an error frame */
    public function result(): mixed
    {
        if ($this->error !== null) {
            throw new \LogicException('error responses carry no result; read error() instead');
        }

        return $this->result;
    }

    public function error(): ?RpcError
    {
        return $this->error;
    }

    /** String spelling used for pending-call matching. */
    public function key(): string
    {
        return (string) $this->id;
    }
}
