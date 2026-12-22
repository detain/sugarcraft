<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\ProcessTree;

/**
 * The one-driver lease of a run that can be resumed: `<runId>.lease` beside
 * the run record, naming the process that is executing the run right now. Every
 * Workflow-tool plan run has one. A saved workflow's run has the one of its
 * record, unless that is named for the run ({@see WorkflowEngine::run()}), and
 * one of its own from its feed ({@see WorkflowFeedAttachment}).
 *
 * WHY A LEASE AND NOT THE RECORD. The run record is first written when a
 * stage settles, so for the whole of the first stage — which can run for
 * half an hour — a running run had no liveness evidence at all, and a second
 * {@see WorkflowEngine::resumePlan()} of the same id was accepted: two
 * drivers then rewrote one record and one stored plan. The lease is taken
 * BEFORE anything is dispatched (at the claim of a fresh run, and ahead of
 * the stored-plan rewrite of a resume), so a second driver is refused from
 * the first instant, by the same pid-and-start-time proof the record uses.
 *
 * Taken and judged under `flock(LOCK_EX)` on the lease file itself, so two
 * processes racing for one id cannot both win. A holder that died — a
 * SIGKILL, a signal pause that left through `exit()` — leaves a lease whose
 * pid is gone or recycled (a different start time), which the next taker
 * simply overwrites. The holder's own process may always re-take it.
 *
 * Best effort on the write side: a lease that cannot be written never stops
 * a run (the record-based refusal still stands behind it); a lease that is
 * held by a live process always refuses.
 */
final class WorkflowRunLease
{
    public const SUFFIX = '.lease';

    private function __construct()
    {
    }

    public static function pathFor(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . $runId . self::SUFFIX;
    }

    /**
     * The pid of the live process OTHER than this one that holds $runId's
     * lease, or null when nobody else does. With $countSelf, a lease this
     * process holds answers its own pid: it is driving the run right now.
     */
    public static function liveHolder(string $recordDirectory, string $runId, bool $countSelf = false): ?int
    {
        $data = self::read(self::pathFor($recordDirectory, $runId));
        if ($data === null) {
            return null;
        }
        if ($countSelf && ($data['pid'] ?? null) === (int) getmypid()) {
            return (int) getmypid();
        }

        return self::liveOther($data);
    }

    /**
     * The id of the message key the live process that holds $runId's lease
     * verifies the user with ({@see AgentInbox::keyId()}), or null when nobody
     * holds it, or its holder did not say.
     */
    public static function holderKeyId(string $recordDirectory, string $runId): ?string
    {
        $data = self::read(self::pathFor($recordDirectory, $runId));
        if ($data === null || !\is_string($data['inboxKeyId'] ?? null)) {
            return null;
        }

        return ($data['pid'] ?? null) === (int) getmypid() || self::liveOther($data) !== null ? $data['inboxKeyId'] : null;
    }

    /**
     * Whether this process holds $runId's lease; {@see acquire()} does not say
     * when it could not be written.
     *
     * @phpstan-impure
     */
    public static function isHeldHere(string $recordDirectory, string $runId): bool
    {
        return self::liveHolder($recordDirectory, $runId, true) === (int) getmypid();
    }

    /**
     * Take $runId's lease for this process.
     *
     * @throws WorkflowNotRunningException when another live process holds it
     */
    public static function acquire(string $recordDirectory, string $runId): void
    {
        $path = self::pathFor($recordDirectory, $runId);
        if (is_link($path)) {
            return;
        }
        $previous = umask(0o077);
        try {
            $handle = @fopen($path, 'c+');
        } finally {
            umask($previous);
        }
        if ($handle === false) {
            return;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }
            $holder = self::liveOther(self::decode((string) stream_get_contents($handle)) ?? []);
            if ($holder !== null) {
                flock($handle, LOCK_UN);

                throw new WorkflowNotRunningException(
                    "Workflow '{$runId}' is running in another process (pid {$holder}), so it cannot be driven here too; nothing was dispatched"
                );
            }

            $pid = (int) getmypid();
            $stamp = json_encode([
                'runId' => $runId,
                'pid' => $pid,
                'pidStartedAt' => BackgroundSupervisor::procStartTime($pid),
                'acquiredAt' => time(),
                'inboxKeyId' => AgentInbox::keyId(AgentInbox::launchKey()),
            ], JSON_UNESCAPED_SLASHES);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $stamp);
            fflush($handle);
            @chmod($path, 0600);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /** Give $runId's lease back, when this process is the one holding it. */
    public static function release(string $recordDirectory, string $runId): void
    {
        $path = self::pathFor($recordDirectory, $runId);
        $data = self::read($path);
        if ($data !== null && ($data['pid'] ?? null) === (int) getmypid()) {
            @unlink($path);
        }
    }

    /**
     * The holder's pid when it is a live process other than this one.
     *
     * @param array<string, mixed> $data
     */
    private static function liveOther(array $data): ?int
    {
        $pid = is_int($data['pid'] ?? null) ? $data['pid'] : 0;
        if ($pid <= 0 || $pid === (int) getmypid()) {
            return null;
        }

        $recorded = is_int($data['pidStartedAt'] ?? null) ? $data['pidStartedAt'] : null;
        // A killed process nobody has reaped still has its start time.
        if (\in_array(ProcessTree::stat($pid)['state'] ?? '', ['Z', 'X'], true)) {
            return null;
        }
        $observed = BackgroundSupervisor::procStartTime($pid);
        if ($recorded !== null && $observed !== null) {
            return $observed === $recorded ? $pid : null;
        }

        $alive = \function_exists('posix_kill')
            ? (@\posix_kill($pid, 0) || \posix_get_last_error() === 1)
            : false;

        return $alive ? $pid : null;
    }

    /** @return ?array<string, mixed> */
    private static function read(string $path): ?array
    {
        return self::decode((string) @file_get_contents($path));
    }

    /** @return ?array<string, mixed> */
    private static function decode(string $bytes): ?array
    {
        if (trim($bytes) === '') {
            return null;
        }
        $data = json_decode($bytes, true);

        return is_array($data) ? $data : null;
    }
}
