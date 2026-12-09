<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

/**
 * One leg of a batch: the method and params that would ride a normal request
 * frame, held until {@see \SugarCraft\WsRpc\Client\RpcClient::batch()} assigns
 * real wire ids.
 *
 * Immutable value object: {@see withParams()} returns a new instance.
 */
final class BatchCall
{
    /**
     * @param  array<string, mixed>|list<mixed>|\stdClass  $params
     */
    public function __construct(
        public readonly string $method,
        public readonly array|\stdClass $params = [],
    ) {
    }

    /**
     * @param  array<string, mixed>|list<mixed>|\stdClass  $params
     */
    public static function of(string $method, array|\stdClass $params = []): self
    {
        return new self($method, $params);
    }

    /**
     * @param  array<string, mixed>|list<mixed>|\stdClass  $params
     */
    public function withParams(array|\stdClass $params): self
    {
        return $this->mutate(params: $params);
    }

    /**
     * @param  array<string, mixed>|list<mixed>|\stdClass|null  $params
     */
    private function mutate(
        ?string $method = null,
        array|\stdClass|null $params = null,
    ): self {
        return new self(
            $method ?? $this->method,
            $params ?? $this->params,
        );
    }
}
