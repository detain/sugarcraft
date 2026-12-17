<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Hooks\HookClock;

/**
 * Where a delegated run's wall time went, phase by phase: waiting for a
 * request's first byte, streaming the reply, running tools, running the tool
 * hooks, and blocked writing a frame to the parent. The totals ride every
 * activity frame's stats ({@see SubAgentActivity::STAT_PHASE_KEYS}).
 *
 * Without them a run that sits at `[working]` could be queued at the
 * provider, inside a slow test command, behind a slow PostToolUse hook, or
 * stalled because its parent is not reading its socket, and only the first of
 * those is the provider's problem.
 *
 * HOW TIME IS CHARGED. One phase is current; every change charges the time
 * since the last change to it. The tool hooks run inside the tool span, so at
 * each charge the growth of {@see HookClock::spent()} moves from the current
 * phase to `hook` (never more than the span itself). A frame write is a
 * nested interruption ({@see during()}): its time is the parent's, and the
 * phase it interrupted resumes after it.
 *
 * Deliberately mutable: like {@see SubAgentActivityBuffer} it is the run's
 * own stack-local state, never shared and never rendered.
 */
final class AgentPhaseClock
{
    /** @var array<string, float> seconds per {@see SubAgentActivity::STAT_PHASE_KEYS} key */
    private array $seconds;

    private string $phase = SubAgentActivity::STAT_WAIT_SECONDS;

    private float $since;

    private float $hookAt;

    /** Tool calls started and not yet finished; tools of one step can overlap. */
    private int $openTools = 0;

    /**
     * @param \Closure(): float $clock    seconds, monotonic enough for intervals
     * @param \Closure(): float $hookSpent the running total of hook seconds
     */
    private function __construct(private \Closure $clock, private \Closure $hookSpent)
    {
        $this->seconds = array_fill_keys(SubAgentActivity::STAT_PHASE_KEYS, 0.0);
        $this->since = ($this->clock)();
        $this->hookAt = ($this->hookSpent)();
    }

    /**
     * A clock in the waiting phase: a run's first act is its first request.
     *
     * @param (\Closure(): float)|null $clock null uses microtime(true)
     * @param (\Closure(): float)|null $hookSpent null reads {@see HookClock::spent()}
     */
    public static function new(?\Closure $clock = null, ?\Closure $hookSpent = null): self
    {
        return new self(
            $clock ?? static fn (): float => microtime(true),
            $hookSpent ?? static fn (): float => HookClock::spent(),
        );
    }

    /** A request went out: waiting for its first byte. */
    public function requestSent(): void
    {
        $this->enter(SubAgentActivity::STAT_WAIT_SECONDS);
    }

    /**
     * A reply byte arrived. Only a waiting run starts streaming: a delta
     * during a tool (a nested run's relay) does not end the tool.
     */
    public function streamed(): void
    {
        if ($this->phase === SubAgentActivity::STAT_WAIT_SECONDS) {
            $this->enter(SubAgentActivity::STAT_STREAM_SECONDS);
        }
    }

    public function toolStarted(): void
    {
        $this->openTools++;
        $this->enter(SubAgentActivity::STAT_TOOL_SECONDS);
    }

    /**
     * A tool call ended. Once none is open the run is back to waiting: what
     * follows a step's tools is the next step's request.
     */
    public function toolFinished(): void
    {
        $this->openTools = max(0, $this->openTools - 1);
        if ($this->openTools === 0) {
            $this->enter(SubAgentActivity::STAT_WAIT_SECONDS);
        }
    }

    /**
     * Run $work charged to $phase, then resume the interrupted phase.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function during(string $phase, \Closure $work): mixed
    {
        $resume = $this->phase;
        $this->enter($phase);
        try {
            return $work();
        } finally {
            $this->enter($resume);
        }
    }

    /**
     * The totals as of now, rounded to the millisecond, keyed by
     * {@see SubAgentActivity::STAT_PHASE_KEYS}.
     *
     * @return array<string, float>
     */
    public function seconds(): array
    {
        $this->charge();

        return array_map(static fn (float $seconds): float => round($seconds, 3), $this->seconds);
    }

    /** The phase being charged now, a {@see SubAgentActivity::STAT_PHASE_KEYS} key. */
    public function phase(): string
    {
        return $this->phase;
    }

    private function enter(string $phase): void
    {
        $this->charge();
        $this->phase = $phase;
    }

    private function charge(): void
    {
        $now = ($this->clock)();
        $hook = ($this->hookSpent)();
        $elapsed = max(0.0, $now - $this->since);
        $hooked = min($elapsed, max(0.0, $hook - $this->hookAt));
        $this->seconds[SubAgentActivity::STAT_HOOK_SECONDS] += $hooked;
        $this->seconds[$this->phase] += $elapsed - $hooked;
        $this->since = $now;
        $this->hookAt = $hook;
    }
}
