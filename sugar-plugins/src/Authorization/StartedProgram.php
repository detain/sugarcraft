<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * One program this process has started, and the means to end it with everything it
 * started itself, also when this process stops first.
 *
 * Process ids are given out again, so before a signal it is made sure that the id
 * still means the same program, and without that certainty nothing is signalled. The
 * start time tells, or where there is no /proc, that the id is a child of this
 * process: nobody else gets the id of a child that was not collected. As long as a group has a member, its id is taken,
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

    private function __construct(
        private readonly int $pid,
        private readonly bool $leadsGroup,
        private readonly string $proc,
    ) {
        $this->owner = (int) \getmypid();
        $this->started = $this->readStart();
    }

    /**
     * @param bool   $leadsGroup the program leads a process group, or is about to
     * @param string $proc       where the kernel lists the processes, for a test
     */
    public static function track(int $pid, bool $leadsGroup, string $proc = '/proc'): self
    {
        if (!self::$registered) {
            self::$registered = true;
            \register_shutdown_function(static function (): void {
                foreach (self::$running as $program) {
                    $program->kill();
                }
            });
        }

        return self::$running[$pid] = new self($pid, $leadsGroup, $proc);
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
        } elseif ($this->isSameProgram()) {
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

    private function isSameProgram(): bool
    {
        return $this->started !== null ? $this->started === $this->readStart() : self::isChild($this->pid);
    }

    /**
     * Asks the kernel in the only way PHP has: a process may set the group of its own
     * children only, and any other id is "no such process". For a child that has
     * started its program already it is refused too, but as "not permitted" (EPERM or
     * EACCES). Where it works it does no harm, as the child is killed next.
     *
     * This cannot tell the program from another child of this process that was given
     * its id, which takes a full round of all ids within the moment between the
     * collection of the program and finished().
     */
    private static function isChild(int $pid): bool
    {
        return \function_exists('posix_setpgid')
            && (@\posix_setpgid($pid, $pid) || \in_array(\posix_get_last_error(), [1, 13], true));
    }

    private function readStart(): ?string
    {
        $stat = @\file_get_contents("{$this->proc}/{$this->pid}/stat");
        if ($stat === false) {
            return null;
        }

        // The name in parentheses may hold spaces and parentheses itself. The start is
        // field 22 of the line, and field 3 comes right after the name.
        return \explode(' ', \substr($stat, (int) \strrpos($stat, ')') + 2))[19] ?? null;
    }
}
