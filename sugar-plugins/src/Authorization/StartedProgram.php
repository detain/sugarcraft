<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * One program this process has started, and the means to end it with everything it
 * started itself, also when this process stops first.
 *
 * Process ids are given out again, so before a signal it is made sure that the id
 * still means the same program. As long as a group has a member, its id is taken,
 * so a group whose leader is gone can only be the old one.
 *
 * MUTABLE ON PURPOSE: the static list is what the shutdown function ends.
 *
 * @internal
 */
final class StartedProgram
{
    /** @var array<int, self> */
    private static array $running = [];

    private static bool $registered = false;

    /** Its id may mean anything from then on. */
    private bool $finished = false;

    private readonly int $owner;

    /** When the program started, in the kernel's own count; null where there is no /proc. */
    private readonly ?string $started;

    private function __construct(private readonly int $pid, private readonly bool $leadsGroup)
    {
        $this->owner = (int) \getmypid();
        $this->started = self::startOf($pid);
    }

    /** @param bool $leadsGroup the program leads a process group, or is about to */
    public static function track(int $pid, bool $leadsGroup): self
    {
        if (!self::$registered) {
            self::$registered = true;
            \register_shutdown_function(static function (): void {
                foreach (self::$running as $program) {
                    $program->kill();
                }
            });
        }

        return self::$running[$pid] = new self($pid, $leadsGroup);
    }

    /** Ends the program at once. Harmless when it is gone already. */
    public function kill(): void
    {
        // A fork of this process has a copy of the list, but none of the programs.
        if ($this->finished || $this->pid <= 1 || $this->owner !== \getmypid() || !\function_exists('posix_kill')) {
            return;
        }
        if (self::isGone($this->pid)) {
            $this->killGroup();
        } elseif ($this->started === self::startOf($this->pid)) {
            // The program first: it may be about to make itself a leader, and nothing it
            // starts after this can escape the second signal.
            @\posix_kill($this->pid, 9);
            $this->killGroup();
        }
    }

    /** The program has ended and was collected: ends what it left running, and forgets it. */
    public function finished(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        if ((self::$running[$this->pid] ?? null) === $this) {
            unset(self::$running[$this->pid]);
        }
        if ($this->pid > 1 && $this->owner === \getmypid() && \function_exists('posix_kill') && self::isGone($this->pid)) {
            $this->killGroup();
        }
    }

    private function killGroup(): void
    {
        if ($this->leadsGroup) {
            @\posix_kill(-$this->pid, 9);
        }
    }

    private static function isGone(int $pid): bool
    {
        // 3 is ESRCH. Any other failure means that somebody has this id.
        return !@\posix_kill($pid, 0) && \posix_get_last_error() === 3;
    }

    private static function startOf(int $pid): ?string
    {
        $stat = @\file_get_contents("/proc/{$pid}/stat");
        if ($stat === false) {
            return null;
        }

        // The name in parentheses may hold spaces and parentheses itself. The start is
        // field 22 of the line, and field 3 comes right after the name.
        return \explode(' ', \substr($stat, (int) \strrpos($stat, ')') + 2))[19] ?? null;
    }
}
