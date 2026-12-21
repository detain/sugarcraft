<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Support;

/**
 * The non-root leg for permission gates that go dark under root
 * (si-S24 / sugar-image-014: a root CI container makes every
 * `posix_getuid()===0` skip ship green).
 *
 * Forks a child, irreversibly drops it to an unprivileged uid, runs the
 * gate probe inside it, and collects the verdict over a socketpair. The
 * child SIGKILLs itself after reporting: a normal exit() would run the
 * parent's PHPUnit shutdown machinery a second time inside the child
 * (result printers, coverage writers), corrupting the run.
 *
 * posix_setuid, not posix_seteuid: the ChafaRenderer sinkDir() gate
 * compares against posix_getuid() — the REAL uid — so an euid-only drop
 * would leave that comparison untouched. setuid() moves real, effective
 * and saved in one step and cannot be undone by the child, which is also
 * the stricter drop shape.
 *
 * The caller pre-warms the class graph in the parent before forking:
 * after the drop the child must not reach the composer autoloader,
 * because a checkout that is not world-readable turns a lazy include
 * into a class-not-found inside the probe, and the gate would be
 * adjudicated against a half-loaded process.
 */
final class RootDropLeg
{
    /**
     * nobody on the Debian/Ubuntu CI images; the child only needs to
     * stat and be refused, never to own anything.
     */
    public const DROP_UID = 65534;

    /**
     * @param callable():string $probe runs ONLY in the child, under the
     *                                 dropped uid; it returns a verdict
     *                                 string and must not assert
     *
     * @return array{0: bool, 1: string} [feasible, verdict] — feasible is
     *         false when this host cannot run the leg at all (no
     *         ext-pcntl/ext-posix, refused fork, refused setuid), and the
     *         verdict names why
     */
    public static function run(callable $probe): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            return [false, 'ext-pcntl unavailable'];
        }
        if (!function_exists('posix_setuid')) {
            return [false, 'ext-posix setuid unavailable'];
        }

        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            return [false, 'socketpair failed'];
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($pair[0]);
            fclose($pair[1]);

            return [false, 'fork refused'];
        }

        if ($pid === 0) {
            fclose($pair[0]);
            $answer = self::drop()
                ? "1\n" . self::guard($probe)
                : "0\nposix_setuid(" . self::DROP_UID . ') refused';
            fwrite($pair[1], $answer);
            fclose($pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
            exit(0); // unreachable: the SIGKILL above lands first
        }

        fclose($pair[1]);
        $answer = (string) stream_get_contents($pair[0]);
        fclose($pair[0]);
        pcntl_waitpid($pid, $status);

        $split = explode("\n", $answer, 2);
        if (count($split) !== 2) {
            // The drop reported no refusal and no verdict: the child died
            // mid-probe. That is a defect, not an infeasible host — it
            // rides on as a verdict that will never match.
            return [true, 'CHILD-DIED (no verdict): ' . $answer];
        }

        return [$split[0] === '1', $split[1]];
    }

    /** The irreversible drop: real, effective and saved all move, none comes back. */
    private static function drop(): bool
    {
        return posix_setuid(self::DROP_UID)
            && posix_getuid() === self::DROP_UID
            && posix_geteuid() === self::DROP_UID;
    }

    /** A throwing probe is still a verdict — the child must never die silently. */
    private static function guard(callable $probe): string
    {
        try {
            return $probe();
        } catch (\Throwable $e) {
            return 'CHILD-THREW ' . $e::class . ': ' . $e->getMessage();
        }
    }
}
