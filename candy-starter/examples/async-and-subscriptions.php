<?php

declare(strict_types=1);

/**
 * Driver for the two live-source doors `headless.php` cannot show.
 *
 * The starter's own demo Model (App\Counter) deliberately takes neither:
 * `subscriptions()` returns null and it arms no promises. This script is
 * the copyable other half — a Model that owns a tick subscription and
 * uses `Cmd::promise()` both ways: a promise that resolves with a Msg
 * (dispatched into `update()` like any other), and one that rejects
 * (surfacing as ExceptionMsg — the async failure channel). It is the
 * worked example behind the README's "Getting Msgs in" section and the
 * arms Counter's docblocks sketch but never run.
 *
 * The tick rides `Subscriptions::withTick()` — a stable source collected
 * once at boot (the same instance comes back every reconcile, so the
 * harness never re-arms it). The two fetches ride `Cmd::promise()`: a
 * timer-backed Deferred stands in for a network round-trip (real HTTP
 * hangs forever on a dead host; an in-loop timer always answers), and a
 * synchronously rejected promise stands in for a failed one. Both settle
 * by their own dispatch, and the run stops itself at a hard tick bound,
 * so a piped invocation (`</dev/null`, e.g. CI) terminates cleanly while
 * an interactive one still quits early on q / Esc / Ctrl+C. A run stopped
 * by an external signal exits 128+N through the same stopSignal() tail
 * bin/start carries.
 *
 * Usage:
 *   php examples/async-and-subscriptions.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Subscriptions;

/** Produced by the tick subscription every TICK_SECONDS — the clock's Msg. */
final class ClockTickMsg implements Msg
{
}

/** The resolved fetch: what the promise carried into update(). */
final class FetchDoneMsg implements Msg
{
    public function __construct(public readonly string $label)
    {
    }
}

/**
 * A demo Model wired through BOTH live-source doors. Not exported from
 * src/ on purpose: the package contract App\Counter teaches stays the
 * minimal shape, and this is the "extending it" walkthrough. Its state
 * rides the same immutable legs Counter demonstrates — every transition
 * hands back a NEW instance; no handler writes to the old one.
 */
final class AsyncDemo implements Model
{
    /** Seconds between ClockTickMsg dispatches. */
    public const TICK_SECONDS = 0.2;

    /**
     * Hard bound: the demo quits at this tick even if nothing settled
     * (teaching surface — a subscription ALWAYS fires, but always bound
     * any scripted run you automate).
     */
    public const QUIT_TICK = 10;

    /** Tick at which the rejecting fetch is armed (the failure door). */
    public const REJECT_ARM_TICK = 2;

    /** Tick at which the resolving fetch is armed (the success door). */
    public const RESOLVE_ARM_TICK = 4;

    /** Seconds before the timer-backed fetch answers (stands in for I/O). */
    public const FETCH_DELAY_SECONDS = 0.5;

    private readonly Subscriptions $subscriptions;

    /**
     * @param list<string> $log status lines the final view() reports
     */
    public function __construct(
        private readonly array $log = [],
        private readonly int $tickCount = 0,
        private readonly string $outcome = 'armed: nothing settled yet',
        private readonly bool $quitArmed = false,
        ?Subscriptions $subscriptions = null,
    ) {
        // The stable source, built ONCE and then CARRIED: one clock id,
        // one producer, held for the Program's life. Building a fresh
        // collection per update() would churn the signature and re-arm
        // every reconcile, so withState() threads the held instance
        // through every copy instead of rebuilding it.
        $this->subscriptions = $subscriptions ?? (new Subscriptions())
            ->withTick('clock', self::TICK_SECONDS, static fn (): Msg => new ClockTickMsg());
    }

    /** No boot Cmd here — the async doors are armed by the clock, below. */
    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg) {
            $isQuit = ($msg->type === KeyType::Char && $msg->rune === 'q' && $msg->ctrl === false)
                || $msg->type === KeyType::Escape
                || ($msg->type === KeyType::Char && $msg->rune === 'c' && $msg->ctrl === true);
            if ($isQuit) {
                return [$this->carried(), Cmd::quit()];
            }
            return [$this->carried(), null];
        }

        if ($msg instanceof ClockTickMsg) {
            return $this->onTick();
        }

        if ($msg instanceof FetchDoneMsg) {
            // A promise that resolved WITH a Msg lands here, dispatched
            // exactly like a key or a tick — the resolved value IS a Msg.
            $outcome = 'resolved: ' . $msg->label;
            return [$this->withState([...$this->log, $outcome], $this->tickCount, $outcome, $this->quitArmed), Cmd::quit()];
        }

        if ($msg instanceof ExceptionMsg) {
            // The failure door: anything armed via Cmd::promise() that
            // rejects reports HERE and nowhere else. A real app surfaces
            // or logs the error; the demo prints it and keeps running.
            $outcome = 'rejected: ' . $msg->exception->getMessage();
            return [$this->withState([...$this->log, $outcome], $this->tickCount, $outcome, $this->quitArmed), null];
        }

        return [$this->carried(), null];
    }

    public function view(): string
    {
        $lines = [
            'async-and-subscriptions — tick ' . $this->tickCount . ' of ' . self::QUIT_TICK,
            $this->outcome,
        ];
        foreach ($this->log as $entry) {
            $lines[] = '  · ' . $entry;
        }
        $lines[] = 'q quits · piped runs stop themselves when the script finishes';

        return implode("\n", $lines);
    }

    /** The stable source collected at boot — the same held instance. */
    public function subscriptions(): ?Subscriptions
    {
        return $this->subscriptions;
    }

    /**
     * The scripted part of the demo: arm the failure door a few ticks in,
     * the success door a few ticks later, and stop at the hard bound if
     * the loop is somehow still turning when the script has been told.
     * The tick counter rides the copy: the fresh instance carries the
     * incremented count, the previous one stays exactly as it was.
     */
    private function onTick(): array
    {
        $tick = $this->tickCount + 1;

        if ($tick === self::REJECT_ARM_TICK) {
            // The synchronously rejected promise: the rejection reaches
            // update() as ExceptionMsg on the next loop turn.
            return [
                $this->withState([...$this->log, 'tick ' . $tick . ': arming the rejecting fetch'], $tick, $this->outcome, $this->quitArmed),
                Cmd::promise(static function (): PromiseInterface {
                    $deferred = new Deferred();
                    $deferred->reject(new RuntimeException('the demo fetch failed on purpose'));
                    return $deferred->promise();
                }),
            ];
        }

        if ($tick === self::RESOLVE_ARM_TICK) {
            // The timer-backed resolve: a loop timer is the honest toy
            // stand-in for network I/O — it settles without hanging the
            // loop, and the promise carries a Msg, not raw data.
            return [
                $this->withState([...$this->log, 'tick ' . $tick . ': arming the resolving fetch'], $tick, $this->outcome, $this->quitArmed),
                Cmd::promise(static function (): PromiseInterface {
                    $deferred = new Deferred();
                    Loop::addTimer(
                        AsyncDemo::FETCH_DELAY_SECONDS,
                        function () use ($deferred): void {
                            $deferred->resolve(new FetchDoneMsg('the timer answered with a Msg'));
                        },
                    );
                    return $deferred->promise();
                }),
            ];
        }

        if ($tick >= self::QUIT_TICK && !$this->quitArmed) {
            return [
                $this->withState([...$this->log, 'tick ' . $tick . ': hard bound reached — quitting'], $tick, $this->outcome, true),
                Cmd::quit(),
            ];
        }

        return [$this->withState($this->log, $tick, $this->outcome, $this->quitArmed), null];
    }

    /**
     * A fresh copy carrying the current values: the immutable stand-in
     * for a transition that changes nothing observable. Handing back the
     * old instance would alias the previous snapshot into the feed; the
     * law this example teaches is that every hand-back is a new one.
     */
    private function carried(): self
    {
        return $this->withState($this->log, $this->tickCount, $this->outcome, $this->quitArmed);
    }

    /**
     * The sole instantiation seam for transitions: state lives in values,
     * and the held Subscriptions source rides along untouched.
     */
    private function withState(array $log, int $tickCount, string $outcome, bool $quitArmed): self
    {
        return new self($log, $tickCount, $outcome, $quitArmed, $this->subscriptions);
    }
}

// Piped runs must still self-terminate (the bound above), so stdin EOF
// does NOT exit here — the scripted quit does. Interactive runs quit on
// q / Esc / Ctrl+C exactly like Counter's matrix.
$program = new Program(new AsyncDemo(), new ProgramOptions(exitOnStdinEof: false));
$program->run();

// Exit-code tail, same shape as bin/start: a cooperative scripted quit
// keeps the conventional 0, while a SIGINT / SIGTERM / SIGHUP-stopped run
// exits 128+N — 130 / 143 / 129 — so supervisors read this example the
// same way they read any signal-terminated child. A top-level `return`
// here would be discarded by the CLI SAPI and mask the signal.
$stoppedBySignal = $program->stopSignal();
if ($stoppedBySignal !== null) {
    exit(128 + $stoppedBySignal);
}
