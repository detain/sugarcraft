<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\View;

/**
 * Fold-order fixture for DispatchReducer tests — deliberately distinct from
 * every other model so no DuplicatedTestHelperDrift sibling exists.
 *
 * Immutable on purpose: every recognized rune returns a NEW instance, so a
 * fold that forgot to thread the returned model would leave the log empty
 * instead of silently growing a shared object (which a mutable fixture like
 * CounterModel could hide).
 *
 * Scripted behavior, keyed on the rune of a KeyMsg:
 *  - 'a'/'b'/'c' — appends the rune and emits one command whose produced
 *    message is the capital rune ('A'/'B'/'C'), so tests can pin command
 *    EMISSION ORDER by calling the captured closures.
 *  - 'e' — same, but the command also increments the class counter below,
 *    giving tests a NON-VACUOUS probe for "did the fold execute what it
 *    caught?" (a pure command's execution is unobservable).
 *  - any other char — appends the rune with NO command (null arm must not
 *    be captured).
 */
final class ReducerLogModel implements Model
{
    /** Execution tally for 'e'-commands — reset by tests before each use. */
    public static int $executions = 0;

    private function __construct(
        /** @var list<string> */
        public readonly array $log,
    ) {
    }

    /** @param list<string> $log */
    public static function start(array $log = []): self
    {
        return new self($log);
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
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Char) {
            $rune = $msg->rune;
            if ($rune === 'a' || $rune === 'b' || $rune === 'c') {
                $produced = \strtoupper($rune);

                return [
                    new self([...$this->log, $rune]),
                    static fn (): Msg => new KeyMsg(KeyType::Char, $produced),
                ];
            }

            if ($rune === 'e') {
                return [
                    new self([...$this->log, $rune]),
                    static function (): Msg {
                        self::$executions++;

                        return new KeyMsg(KeyType::Char, 'E');
                    },
                ];
            }

            return [new self([...$this->log, $rune]), null];
        }

        return [$this, null];
    }

    public function view(): string|View
    {
        return \implode(',', $this->log);
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
