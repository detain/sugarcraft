<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Events\PermissionResolved;

/**
 * What an attached turn has to ask the server about once a lost connection is
 * back: the answers that were on their way, or were given meanwhile. Each is
 * kept with the key it is sent under, so that asking again is not answering
 * again. The state of one running turn, and mutable for that reason.
 */
final class CutAnswers
{
    /** @var array<string, array{0: PermissionResolved, 1: string}> */
    private array $owed = [];

    /** @var array<string, array<string, mixed>> */
    private array $settlements = [];

    private bool $running = false;

    public static function new(): self
    {
        return new self();
    }

    private function __construct()
    {
    }

    /** The outcome of $given, sent (or to be sent) under $key, is not known here. */
    public function owe(PermissionResolved $given, string $key): void
    {
        $this->owed[$given->askId] = [$given, $key];
    }

    /** @return array<string, array{0: PermissionResolved, 1: string}> by question; asked for once */
    public function take(): array
    {
        $owed = $this->owed;
        $this->owed = [];

        return $owed;
    }

    /** @param array<string, mixed> $data what the server told every client when $askId was settled */
    public function heard(string $askId, array $data): void
    {
        $this->settlements[$askId] = $data;
    }

    /** @return array<string, mixed>|null */
    public function settlementOf(string $askId): ?array
    {
        return $this->settlements[$askId] ?? null;
    }

    /** The turn was heard running: what the session asks from now on, it asks. */
    public function turnRuns(): void
    {
        $this->running = true;
    }

    public function isTurnRunning(): bool
    {
        return $this->running;
    }
}
