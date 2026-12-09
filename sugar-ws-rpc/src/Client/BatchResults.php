<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

use LogicException;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\Protocol\RpcResponse;

/**
 * The settled outcome of one batch. The client assigns each leg a wire id
 * from its never-reused sequence, and the caller cannot see that sequence —
 * so this object carries the assigned ids in batch order. Positional
 * accessors ({@see resultAt()} / {@see errorForAt()}) let a caller map
 * answer → submitted call one-to-one; id-keyed accessors stay available for
 * log correlation.
 */
final class BatchResults
{
    /**
     * @param  array<string, RpcResponse>  $entries
     * @param  list<int|string>  $ids  the ids this batch assigned, in the
     *                                 order the calls were submitted
     */
    private function __construct(
        public readonly array $entries,
        public readonly array $ids = [],
    ) {
    }

    /**
     * @param  list<RpcResponse>  $responses
     * @param  list<int|string>  $assignedIds  the ids the batch sent, in
     *                                         submission order; when empty
     *                                         the response ids themselves
     *                                         (in the given order) are used
     */
    public static function from(array $responses, array $assignedIds = []): self
    {
        $entries = [];
        $deriveIds = $assignedIds === [];
        $ids = $deriveIds ? [] : array_values($assignedIds);

        foreach ($responses as $response) {
            $entries[$response->key()] = $response;

            if ($deriveIds) {
                $ids[] = $response->id();
            }
        }

        return new self($entries, $ids);
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    /**
     * The ids this batch assigned, in the order the calls were submitted.
     *
     * @return list<int|string>
     */
    public function ids(): array
    {
        return array_values($this->ids);
    }

    public function has(int|string $id): bool
    {
        return isset($this->entries[(string) $id]);
    }

    /**
     * The result for one id.
     *
     * @throws RpcError          when the entry for this id is an error response
     * @throws LogicException    when the id is not in this batch's results
     */
    public function result(int|string $id): mixed
    {
        $response = $this->entry($id);

        if ($response->isError()) {
            throw $response->error();
        }

        return $response->result();
    }

    /**
     * The error for one id, or null when it answered successfully.
     *
     * @throws LogicException  when the id is not in this batch's results
     */
    public function errorFor(int|string $id): ?RpcError
    {
        $response = $this->entry($id);

        return $response->isError() ? $response->error() : null;
    }

    /**
     * The result for the call submitted at the given position (0-based, in
     * the order the calls were passed to batch()).
     *
     * @throws RpcError         when the entry for this position is an error
     *                          response
     * @throws LogicException   when the position has no id assigned to it
     */
    public function resultAt(int $position): mixed
    {
        $response = $this->entry($this->idAt($position));

        if ($response->isError()) {
            throw $response->error();
        }

        return $response->result();
    }

    /**
     * The error for the call submitted at the given position, or null when
     * it answered successfully.
     *
     * @throws LogicException  when the position has no id assigned to it
     */
    public function errorForAt(int $position): ?RpcError
    {
        $response = $this->entry($this->idAt($position));

        return $response->isError() ? $response->error() : null;
    }

    /**
     * The id assigned to the call submitted at the given position.
     *
     * @throws LogicException  when the position has no id assigned to it
     */
    public function idAt(int $position): int|string
    {
        if (!array_key_exists($position, $this->ids)) {
            throw new LogicException('Batch results carry no id at position ' . $position . '.');
        }

        return $this->ids[$position];
    }

    /**
     * Ids that received no answer (a truncated or reordered batch response).
     * With no argument this checks the ids this batch assigned; a caller
     * holding its own expected-id list can ask about those instead.
     *
     * @param  list<int|string>  $expected
     * @return list<int|string>
     */
    public function missing(array $expected = []): array
    {
        $holes = [];

        foreach (($expected === [] ? $this->ids : $expected) as $id) {
            if (!isset($this->entries[(string) $id])) {
                $holes[] = $id;
            }
        }

        return $holes;
    }

    /**
     * Every errored entry, keyed by id.
     *
     * @return array<string, RpcError>
     */
    public function errors(): array
    {
        $errors = [];

        foreach ($this->entries as $key => $response) {
            if ($response->isError()) {
                $errors[$key] = $response->error();
            }
        }

        return $errors;
    }

    public function allOk(): bool
    {
        foreach ($this->entries as $response) {
            if ($response->isError()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The raw response entry for one id.
     *
     * @throws LogicException  when the id is not in this batch's results
     */
    public function entry(int|string $id): RpcResponse
    {
        $key = (string) $id;

        if (!isset($this->entries[$key])) {
            throw new LogicException('Batch results carry no entry for id ' . $key . '.');
        }

        return $this->entries[$key];
    }
}
