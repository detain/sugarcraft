<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests;

use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\TickHandle;
use SugarCraft\Core\TickRequest;

/**
 * Tick-arming fixture for the virtual-clock tests — deliberately distinct
 * from every other model so no DuplicatedTestHelperDrift sibling exists.
 *
 * Scripted behavior, keyed on the rune of a KeyMsg:
 *  - 'A' — arms two one-shot ticks via a batch: a 10s producer logging
 *          'ten' and a 1s producer logging 'one'. The LIST order (ten
 *          first) differs from the DUE order (one first) on purpose, so a
 *          test can tell immediate-fire from scheduled-fire by content.
 *  - 'C' — arms a 10s cancellable tick ('late') plus a 5s tick whose
 *          produced 'H' message cancels that handle mid-flight.
 *  - 'H' — cancels the stored handle and logs.
 *  - 'P' — arms a 1s tick through an ALREADY-cancelled handle.
 *  - 'R' — re-arms a zero-delay tick producing another 'R' (drain bound).
 *  - 'N' — arms a raw TickRequest with a nonsense delay (given as the
 *          model's $nonsenseDelay seconds; fires its producer 'late').
 *  - any other char — logs it verbatim.
 */
final class VirtualClockTickModel implements Model
{
    private function __construct(
        /** @var list<string> */
        public readonly array $log,
        private readonly float $nonsenseDelay,
        private readonly ?TickHandle $cancellable,
    ) {}

    /** @param list<string> $log */
    public static function start(array $log = [], float $nonsenseDelay = -1.0, ?TickHandle $cancellable = null): self
    {
        return new self($log, $nonsenseDelay, $cancellable);
    }

    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{0: Model, 1: ?\Closure}
     */
    public function update(Msg $msg): array
    {
        if (!$msg instanceof KeyMsg || $msg->type !== KeyType::Char) {
            return [$this, null];
        }

        return match ($msg->rune) {
            'A' => [
                $this->with($this->log, 'A'),
                static fn (): Msg => new BatchMsg([
                    Cmd::tick(10.0, static fn (): Msg => new KeyMsg(KeyType::Char, 'ten')),
                    Cmd::tick(1.0, static fn (): Msg => new KeyMsg(KeyType::Char, 'one')),
                ]),
            ],
            'C' => (function () use ($msg): array {
                $handle = Cmd::cancellableTick(10.0, static fn (): Msg => new KeyMsg(KeyType::Char, 'late'));

                return [
                    $this->with($this->log, 'C')->withCancellable($handle),
                    static fn (): Msg => new BatchMsg([
                        $handle->cmd(),
                        Cmd::tick(5.0, static fn (): Msg => new KeyMsg(KeyType::Char, 'H')),
                    ]),
                ];
            })(),
            'H' => $this->cancellable === null
                ? [$this->with([...$this->log, 'H?']), null]
                : (function () use ($msg): array {
                    $this->cancellable->cancel();

                    return [$this->with([...$this->log, 'H']), null];
                })(),
            'P' => [
                $this->with($this->log, 'P'),
                (function (): \Closure {
                    $dead = Cmd::cancellableTick(1.0, static fn (): Msg => new KeyMsg(KeyType::Char, 'late'));
                    $dead->cancel();

                    return $dead->cmd();
                })(),
            ],
            'R' => [
                // The re-arming leg must not mutate the model: the bound
                // trips after 10,000 fires, and a growing log would make
                // every view() O(n) against it for no pinning value.
                $this,
                Cmd::tick(0.0, static fn (): Msg => new KeyMsg(KeyType::Char, 'R')),
            ],
            'N' => [
                $this->with($this->log, 'N'),
                fn (): Msg => new TickRequest($this->nonsenseDelay, static fn (): Msg => new KeyMsg(KeyType::Char, 'late')),
            ],
            default => [$this->with([...$this->log, $msg->rune]), null],
        };
    }

    public function view(): string
    {
        return implode(',', $this->log);
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }

    /** @param list<string> $log */
    private function with(array $log, string ...$append): self
    {
        return new self([...$log, ...$append], $this->nonsenseDelay, $this->cancellable);
    }

    private function withCancellable(TickHandle $handle): self
    {
        return new self($this->log, $this->nonsenseDelay, $handle);
    }
}
