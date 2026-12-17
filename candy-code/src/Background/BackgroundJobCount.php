<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

/**
 * The status bar's "N bg" figure (#16), observed at most once per background
 * poll rather than once per paint.
 *
 * The supervisor half is an in-memory table walk and is read live. The shell
 * half is not: every running shell's {@see BackgroundShellRegistry::status()}
 * reads its exit file and asks the kernel about its process group, and a busy
 * TUI paints many times a second (report A-concurrency §3.4, P1-8). So the
 * shell count is kept per registry and owner, and observed again only when
 * {@see REFRESH_SECONDS} have passed or the owner's shell ids changed — a
 * shell that starts shows on the next frame, and one that finishes drops off
 * within one poll period.
 */
final class BackgroundJobCount
{
    /**
     * How long an observed shell count stands. The background poll's own
     * period (`Chat::BACKGROUND_POLL_SECONDS`), so the figure is as fresh as
     * the poll that reaps the sessions it sits beside.
     */
    public const REFRESH_SECONDS = 2.0;

    /**
     * Keyed by registry, so a registry that is dropped takes its counts with
     * it, then by owner (`"\0"` for null, which no session id can be).
     *
     * @var \WeakMap<BackgroundShellRegistry, array<string, array{ids: list<string>, at: float, running: int}>>|null
     */
    private static ?\WeakMap $observed = null;

    private function __construct()
    {
    }

    /**
     * Background work a session can still see: the sessions $supervisor
     * reports active that are not yet settled, plus the running shells $owner
     * owns (or the untagged ones). A timed-out session still counts as active
     * to the supervisor, but nothing will ever run in it again, so it is not
     * work in the background.
     *
     * @param float|null $now clock seam; null reads `microtime(true)`
     */
    public static function of(
        ?BackgroundSupervisor $supervisor,
        ?BackgroundShellRegistry $registry,
        ?string $owner,
        ?float $now = null,
    ): int {
        $count = $supervisor === null ? 0 : \count(array_filter(
            $supervisor->activeSessions(),
            static fn (BackgroundSession $session): bool => !$session->isSettled(),
        ));

        return $registry === null ? $count : $count + self::runningShells($registry, $owner, $now ?? \microtime(true));
    }

    private static function runningShells(BackgroundShellRegistry $registry, ?string $owner, float $now): int
    {
        self::$observed ??= new \WeakMap();
        $ids = $registry->ownedBy($owner);
        $key = $owner ?? "\0";
        $memo = self::$observed[$registry][$key] ?? null;
        if ($memo !== null && $memo['ids'] === $ids && $now - $memo['at'] < self::REFRESH_SECONDS && $now >= $memo['at']) {
            return $memo['running'];
        }

        $running = 0;
        foreach ($ids as $id) {
            if (($registry->status($id, $owner)['state'] ?? null) === 'running') {
                $running++;
            }
        }

        $byOwner = self::$observed[$registry] ?? [];
        $byOwner[$key] = ['ids' => $ids, 'at' => $now, 'running' => $running];
        self::$observed[$registry] = $byOwner;

        return $running;
    }
}
