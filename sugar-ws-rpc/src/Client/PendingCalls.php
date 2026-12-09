<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

use LogicException;
use Throwable;

/**
 * Registry of in-flight JSON-RPC calls awaiting a response.
 *
 * Keys are the wire ids cast to strings, so an id sent as the integer 7 and
 * one echoed as the string "7" settle the same entry — JSON-RPC ids are only
 * compared for equality, and servers are free to echo them in either form.
 *
 * The settle/fail laws mirror the house precedent (sugar-mcp-client): entries
 * are REMOVED before their callback runs, so a callback that throws can never
 * leave a half-settled entry to be delivered twice, and failAll() empties the
 * table first, then delivers, for the same reason.
 *
 * Design delta (2026-12-09): there is intentionally NO entry count cap here.
 * Boundedness lives in the caller — the RpcClient outbox (a byte cap that
 * drops the NEWEST frame and logs loudly) and {@see ClientOptions}
 * requestTimeout() opted in per call; unbounded pending growth is caller
 * discipline. Recorded against the r2 review's 'bounded FIFO evicting
 * oldest' spelling, which was measured and deliberately left unimplemented.
 */
final class PendingCalls
{
    /** @var array<string, callable(?Throwable, mixed): void> */
    private array $entries = [];

    /**
     * @param  callable(?Throwable, mixed): void  $settle  receives (null, result) on success, (Throwable, null) on failure
     *
     * @throws LogicException  when the id already has a pending entry
     */
    public function register(int|string $id, callable $settle): void
    {
        $key = (string) $id;

        if (isset($this->entries[$key])) {
            throw new LogicException('Call id ' . $key . ' is already pending.');
        }

        $this->entries[$key] = $settle;
    }

    /**
     * Deliver a result; false when the id is unknown (a late reply after a
     * cancellation, or a server that invented an id).
     */
    public function settle(int|string $id, mixed $result): bool
    {
        return $this->take($id, null, $result);
    }

    /**
     * Deliver a failure; false when the id is unknown.
     */
    public function fail(int|string $id, Throwable $error): bool
    {
        return $this->take($id, $error, null);
    }

    /**
     * Fail every pending entry — the table is emptied before any callback
     * runs so re-entrant settle/fail calls from inside a callback cannot
     * double-deliver.
     */
    public function failAll(Throwable $error): void
    {
        $victims = $this->entries;
        $this->entries = [];

        foreach ($victims as $settle) {
            $settle($error, null);
        }
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    /**
     * @return  list<string>  pending ids in registration order
     */
    public function ids(): array
    {
        return array_keys($this->entries);
    }

    private function take(int|string $id, ?Throwable $error, mixed $result): bool
    {
        $key = (string) $id;

        if (!isset($this->entries[$key])) {
            return false;
        }

        $settle = $this->entries[$key];
        unset($this->entries[$key]);
        $settle($error, $result);

        return true;
    }
}
