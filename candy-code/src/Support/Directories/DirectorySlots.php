<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

use React\EventLoop\Loop;
use SugarCraft\Async\LoopDeadline;
use SugarCraft\Code\Lang;

/**
 * How many children {@see DirectoryReads} may have at once, and who is next.
 *
 * Any request that names a directory can ask for one, so the number must not
 * follow the number of requests. A child counts until it is GONE, not until it
 * was given up on: one that hangs in the kernel cannot be ended, and starting
 * another in its place would let them pile up.
 *
 *  - NEVER TWO AT ONE DIRECTORY. A question about one that is being asked
 *    about waits its turn, and is refused as slow when that one is late.
 *  - A FEW PER SERVER, FEWER PER CLIENT, so one client leaves room for others.
 *  - A SHORT QUEUE behind them, since a page that comes back asks for several
 *    projects at once. Past it, and past {@see DirectoryReads::LIMIT_SECONDS}
 *    in it, the answer is {@see DirectoryBrowserException::REASON_BUSY}.
 *
 * DELIBERATELY MUTABLE: the live record of one process's children.
 *
 * @internal
 */
final class DirectorySlots
{
    /** Children at once. */
    public const MAX_CHILDREN = 8;

    /** Children at once for one client. */
    public const MAX_PER_CLIENT = 4;

    /** Questions waiting for a child. */
    public const MAX_WAITING = 64;

    /** Questions of one client waiting for a child. */
    public const MAX_WAITING_PER_CLIENT = 16;

    /** @var array<int, DirectorySlot> */
    private array $taken = [];

    /** @var array<int, array{path: string, client: string, start: \Closure(DirectorySlot): void, refuse: \Closure(DirectoryBrowserException): void, limit: LoopDeadline|null}> in the order they came */
    private array $waiting = [];

    private int $next = 0;

    private bool $serving = false;

    private bool $again = false;

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * Call $start with a slot to ask about $path, now or when it is its turn,
     * or $refuse. Whoever gets a slot gives it back ({@see release()}) when
     * its child is gone.
     *
     * @param \Closure(DirectorySlot): void $start
     * @param \Closure(DirectoryBrowserException): void $refuse
     */
    public function take(string $path, string $client, \Closure $start, \Closure $refuse): void
    {
        $id = $this->next++;
        $this->waiting[$id] = ['path' => $path, 'client' => $client, 'start' => $start, 'refuse' => $refuse, 'limit' => null];
        $this->serve();
        if (!isset($this->waiting[$id])) {
            return;
        }
        if (\count($this->waiting) > self::MAX_WAITING || self::of($this->waiting, $client) > self::MAX_WAITING_PER_CLIENT) {
            unset($this->waiting[$id]);
            $refuse(self::busy($path));

            return;
        }
        $this->waiting[$id]['limit'] = LoopDeadline::arm(Loop::get(), DirectoryReads::LIMIT_SECONDS, function () use ($id, $path, $refuse): void {
            unset($this->waiting[$id]);
            $refuse($this->isAsked($path) ? self::slow($path) : self::busy($path));
        });
    }

    /**
     * The child in $slot will ask about each of $paths after its own. They
     * count as asked about from now on: nobody can stop it on its way when
     * another child gets stuck at one of them.
     *
     * @param list<string> $paths
     */
    public function claim(DirectorySlot $slot, array $paths): void
    {
        $slot->next = $paths;
    }

    /** The child in $slot has its answer and goes on with the next one it claimed. */
    public function advance(DirectorySlot $slot): void
    {
        $slot->path = \array_shift($slot->next) ?? '';
        $this->serve();
    }

    /** The child in $slot is past its time. It is being ended, and keeps the slot until it is gone. */
    public function late(DirectorySlot $slot): void
    {
        $slot->late = true;
        $slot->next = [];
        $this->serve();
    }

    /** The child in $slot is gone. */
    public function release(DirectorySlot $slot): void
    {
        unset($this->taken[\spl_object_id($slot)]);
        $this->serve();
    }

    /** Whether a child is asking about $path now, or will be. */
    public function isAsked(string $path): bool
    {
        return \array_filter($this->taken, static fn (DirectorySlot $slot): bool => $slot->path === $path || \in_array($path, $slot->next, true)) !== [];
    }

    /** Whether a child asked about $path, got no answer in time, and is still there. */
    public function isLate(string $path): bool
    {
        return \array_filter($this->taken, static fn (DirectorySlot $slot): bool => $slot->late && $slot->path === $path) !== [];
    }

    /** How many children there are. */
    public function taken(): int
    {
        return \count($this->taken);
    }

    /** How many of them are past their time. */
    public function lateOnes(): int
    {
        return \count(\array_filter($this->taken, static fn (DirectorySlot $slot): bool => $slot->late));
    }

    public static function slow(string $path): DirectoryBrowserException
    {
        return new DirectoryBrowserException(DirectoryBrowserException::REASON_SLOW, Lang::t('dirs.slow', ['path' => $path]));
    }

    public static function busy(string $path): DirectoryBrowserException
    {
        return new DirectoryBrowserException(DirectoryBrowserException::REASON_BUSY, Lang::t('dirs.busy', ['path' => $path]));
    }

    /** Start or refuse whatever waits and need not. */
    private function serve(): void
    {
        $this->again = true;
        if ($this->serving) {
            // Called from a $start or $refuse below, which goes on when that returns.
            return;
        }
        $this->serving = true;
        try {
            while ($this->again) {
                $this->again = false;
                foreach ($this->waiting as $id => ['path' => $path, 'client' => $client, 'start' => $start, 'refuse' => $refuse, 'limit' => $limit]) {
                    if ($this->isLate($path)) {
                        unset($this->waiting[$id]);
                        $limit?->disarm();
                        $refuse(self::slow($path));
                    } elseif (\count($this->taken) < self::MAX_CHILDREN && !$this->isAsked($path) && self::of($this->taken, $client) < self::MAX_PER_CLIENT) {
                        unset($this->waiting[$id]);
                        $limit?->disarm();
                        $slot = new DirectorySlot($path, $client);
                        $this->taken[\spl_object_id($slot)] = $slot;
                        $start($slot);
                    }
                }
            }
        } finally {
            $this->serving = false;
        }
    }

    /** @param array<int, DirectorySlot|array{client: string, ...}> $all */
    private static function of(array $all, string $client): int
    {
        return \count(\array_filter($all, static fn (DirectorySlot|array $one): bool => (\is_array($one) ? $one['client'] : $one->client) === $client));
    }
}
