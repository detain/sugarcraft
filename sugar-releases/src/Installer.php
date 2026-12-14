<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

use SugarCraft\Core\Util\Sanitize;

/**
 * The swap half of the update pipeline: keep the undo point, carry the mode,
 * exchange the verified bytes, and run the same dance in reverse on rollback.
 *
 * P3-8 pipeline skeleton. The half that lives HERE is the filesystem bargain;
 * the half that stays in {@see SelfUpdate::run()} is the network bargain —
 * sidecar first, digest and signature gates, only then hand the temp over.
 * The law that orders the two — VERIFY BEFORE RENAME — means nothing in this
 * class may be reached by unverified bytes, which is why the engine's own
 * fail-closed order is unchanged and the suite's pins ride it verbatim.
 *
 * The laws ported word-for-word out of the engine:
 *  - PRESERVE BEFORE SWAP: the running phar is copied to `<phar>.old` before
 *    anything is renamed; a verb that takes away its own undo is not one.
 *  - DST-3-P2 MODE CARRY: the live mode (captured by the caller BEFORE any
 *    write) is set on the temp before the rename publishes it and on the
 *    preserved copy after it; chmod is best-effort (@), a refusing
 *    filesystem must not fail a validated update.
 *  - C-TUI-6.e WINDOWS DANCE: the swap never renames over the image this
 *    process executes from; bytes stage at `<phar>.new`, the detached
 *    {@see WindowsSwap} helper lands them at exit, and an abandoned stage is
 *    announced rather than silently overwritten. swap_spawn_failed does NOT
 *    forget the stage — it is the payload the helper was launched to land.
 *  - POSIX FAIL LOUD: a refused rename reports rename_failed, sweeps the
 *    temp, and leaves the running phar and `.old` untouched.
 *  - ROLLBACK ONE-SHOT consumes `.old` (the rename takes it), re-asserting
 *    the captured mode so a legacy anchor cannot restore a looser one.
 *
 * Report lines go to the error stream unsanitized never: every byte is run
 * through {@see Sanitize::untrustedForDisplay()} at the choke (audit M6/m33 —
 * part of this text can originate server-side), and clean text passes
 * byte-identically.
 *
 * Every message is rendered through the translator seam (default
 * {@see Lang}), the same `selfupdate.*` keys the engine worded before the
 * split — a host's {@see SelfUpdate::withTranslator()} reaches these lines
 * unchanged.
 */
final class Installer
{
    private function __construct(
        private readonly string $pharPath,
        private readonly string $app,
        private readonly ?bool $windows,
        /** @var resource|null */
        private readonly mixed $errorStream,
        /** @var (\Closure(int, string, string): bool)|null */
        private readonly ?\Closure $swapLauncher,
        /** @var \Closure(string, array<string, string>): string */
        private readonly \Closure $render,
    ) {
    }

    /**
     * A swap engine for one phar path. `$app` fills only the `{app}` message
     * param; os detection, stream, launcher and wording all keep the lib's
     * defaults until a wither replaces them (the same shapes
     * {@see SelfUpdate::withWindows()} et al. pin).
     */
    public static function forPhar(string $pharPath, string $app = ''): self
    {
        return new self($pharPath, $app, null, null, null, static function (string $key, array $params): string {
            return Lang::t($key, $params);
        });
    }

    /** Force the Windows relaunch-dance leg on or off; null reads PHP_OS_FAMILY. */
    public function withWindows(?bool $windows): self
    {
        return new self($this->pharPath, $this->app, $windows, $this->errorStream, $this->swapLauncher, $this->render);
    }

    /** @param resource|null $stream where report lines go; null is STDERR */
    public function withErrorStream(mixed $stream): self
    {
        return new self($this->pharPath, $this->app, $this->windows, $stream, $this->swapLauncher, $this->render);
    }

    /**
     * Replace the detached Windows swap helper launch (default {@see WindowsSwap::launch()}).
     *
     * @param (\Closure(int, string, string): bool)|null $swapLauncher
     */
    public function withSwapLauncher(?\Closure $swapLauncher): self
    {
        return new self($this->pharPath, $this->app, $this->windows, $this->errorStream, $swapLauncher, $this->render);
    }

    /**
     * Route wording through the host's catalog: `fn (string $key, array $params): string`
     * receiving the swap keys of lang/en.php.
     *
     * @param (\Closure(string, array<string, string>): string)|null $translator
     */
    public function withTranslator(?\Closure $translator): self
    {
        return new self(
            $this->pharPath,
            $this->app,
            $this->windows,
            $this->errorStream,
            $this->swapLauncher,
            $translator ?? static function (string $key, array $params): string {
                return Lang::t($key, $params);
            },
        );
    }

    /** The path the pre-swap copy lives at — one-shot, consumed by rollback. */
    public function anchorPath(): string
    {
        return $this->pharPath . '.old';
    }

    /** Whether an earlier swap left an undo anchor behind. */
    public function anchorExists(): bool
    {
        return \is_file($this->anchorPath());
    }

    /**
     * C-TUI-6.e: a `.new` stage still on disk means an earlier detached swap
     * gave up (an antivirus hold outlasting the budget, or a helper that
     * never landed). Announce the leftover rather than silently overwriting
     * it; a following verified download replaces it.
     */
    public function announceWindowsLeftover(): void
    {
        if (!$this->isWindows()) {
            return;
        }
        $staged = $this->pharPath . '.new';
        if (\is_file($staged)) {
            $this->emit($this->t('selfupdate.swap_leftover', ['new' => $staged]));
        }
    }

    /**
     * The verified bytes at `$temp` become the live phar: preserve the
     * running copy, carry `$pharMode` (captured before any write) onto both
     * halves, and exchange — the dance on Windows, the plain rename on
     * POSIX. Returns the verb's exit code ({@see SelfUpdate::EXIT_OK} /
     * {@see SelfUpdate::EXIT_FAILURE}); every refusal names itself.
     */
    public function swap(string $temp, string $current, string $latest, ?int $pharMode): int
    {
        $phar = $this->pharPath;
        $old = $this->anchorPath();

        // Keep the running phar BEFORE exchanging it: without a preserved
        // copy there is nothing --rollback could restore. The engine's own
        // gates prove the live file exists before it delegates here; as a
        // reusable swap (P3-8) the class meets its callers' bytes directly,
        // so a missing source is refused through the same loud channel rather
        // than surfacing as a raw copy() warning underneath the refusal.
        if (!\is_file($phar) || !\copy($phar, $old)) {
            self::forget($temp);
            $this->emit($this->t('selfupdate.preserve_failed', ['old' => $old]));

            return SelfUpdate::EXIT_FAILURE;
        }

        // DST-3-P2: the temp BEFORE the rename (rename is what publishes its
        // mode onto the target) and the preserved `.old` after the copy
        // (copy() takes the umask, not the source mode). Best-effort with @:
        // a filesystem that refuses chmod must not fail a validated update.
        if ($pharMode !== null) {
            @\chmod($old, $pharMode);
            @\chmod($temp, $pharMode);
        }

        // C-TUI-6.e (WINDOWS): the swap leg cannot run against the image this
        // process is executing from, so the verified bytes (mode already
        // carried by the chmod above) are staged at `<phar>.new` and the
        // detached helper lands them once this process exits. A leftover
        // stage from an abandoned swap is cleared first; refusing the fresh
        // update over it would strand the install behind a file nobody asked
        // for.
        if ($this->isWindows()) {
            $new = $phar . '.new';
            if (\is_file($new) && !@\unlink($new)) {
                self::forget($temp);
                $this->emit($this->t('selfupdate.rename_failed', ['old' => $old, 'path' => $phar]));

                return SelfUpdate::EXIT_FAILURE;
            }
            if (!\rename($temp, $new)) {
                self::forget($temp);
                $this->emit($this->t('selfupdate.rename_failed', ['old' => $old, 'path' => $phar]));

                return SelfUpdate::EXIT_FAILURE;
            }
            if (!$this->launchSwap(\getmypid(), $new, $phar)) {
                $this->emit($this->t('selfupdate.swap_spawn_failed', ['new' => $new, 'path' => $phar]));

                return SelfUpdate::EXIT_FAILURE;
            }
            $this->emit($this->t('selfupdate.staged_windows', ['new' => $new, 'old' => $old, 'path' => $phar]));

            return SelfUpdate::EXIT_OK;
        }

        if (!\rename($temp, $phar)) {
            self::forget($temp);
            $this->emit($this->t('selfupdate.rename_failed', ['old' => $old, 'path' => $phar]));

            return SelfUpdate::EXIT_FAILURE;
        }

        $this->emit($this->t('selfupdate.installed', [
            'path' => $phar,
            'from' => $current,
            'to' => $latest,
            'old' => $old,
        ]));

        return SelfUpdate::EXIT_OK;
    }

    /**
     * The one-shot rollback: rename `<phar>.old` back over the live phar
     * (consuming it) and re-assert the mode the live file carried when this
     * command started. Touches no network; returns the verb's exit code.
     */
    public function rollback(?int $pharMode = null): int
    {
        $phar = $this->pharPath;
        $old = $this->anchorPath();
        if (!\is_file($old)) {
            $this->emit($this->t('selfupdate.rollback_missing', ['old' => $old]));

            return SelfUpdate::EXIT_FAILURE;
        }

        // C-TUI-6.e (WINDOWS): the same dance in reverse — `.old` cannot be
        // renamed over the running image either, so it is staged as
        // `<phar>.new` and the detached helper lands it when this process
        // exits. The rename still CONSUMES `.old` (one-shot by construction,
        // the same law the POSIX leg pins), and the mode re-assert rides the
        // stage before it is handed over, so the helper's final rename
        // publishes it onto the target just as the POSIX rename would.
        if ($this->isWindows()) {
            $new = $phar . '.new';
            if (\is_file($new) && !@\unlink($new)) {
                $this->emit($this->t('selfupdate.rollback_failed', ['old' => $old, 'path' => $phar]));

                return SelfUpdate::EXIT_FAILURE;
            }
            if (!\rename($old, $new)) {
                $this->emit($this->t('selfupdate.rollback_failed', ['old' => $old, 'path' => $phar]));

                return SelfUpdate::EXIT_FAILURE;
            }
            if ($pharMode !== null) {
                @\chmod($new, $pharMode);
            }
            if (!$this->launchSwap(\getmypid(), $new, $phar)) {
                $this->emit($this->t('selfupdate.swap_spawn_failed', ['new' => $new, 'path' => $phar]));

                return SelfUpdate::EXIT_FAILURE;
            }
            $this->emit($this->t('selfupdate.staged_windows', ['new' => $new, 'old' => $old, 'path' => $phar]));

            return SelfUpdate::EXIT_OK;
        }

        if (!\rename($old, $phar)) {
            $this->emit($this->t('selfupdate.rollback_failed', ['old' => $old, 'path' => $phar]));

            return SelfUpdate::EXIT_FAILURE;
        }
        // DST-3-P2: the rename carries `.old`'s mode onto the target. A copy
        // preserved by the current code already matches; a LEGACY `.old`
        // (made before the mode was pinned) does not, so re-assert the mode
        // the live phar had when this command started.
        if ($pharMode !== null) {
            @\chmod($phar, $pharMode);
        }
        $this->emit($this->t('selfupdate.rollback_restored', ['old' => $old, 'path' => $phar]));

        return SelfUpdate::EXIT_OK;
    }

    private function isWindows(): bool
    {
        return $this->windows ?? (\PHP_OS_FAMILY === 'Windows');
    }

    private function launchSwap(int $parentPid, string $new, string $phar): bool
    {
        return $this->swapLauncher !== null
            ? ($this->swapLauncher)($parentPid, $new, $phar)
            : WindowsSwap::launch($parentPid, $new, $phar);
    }

    /** @param array<string, string> $params */
    private function t(string $key, array $params = []): string
    {
        if ($this->app !== '') {
            $params += ['app' => $this->app];
        }

        return ($this->render)($key, $params);
    }

    /**
     * audit M6/m33: report text can carry server-influenced bytes (an asset
     * name is server-published; the engine's download reasons arrive from
     * Guzzle's transport message). Escapes would outlive the process on a
     * plain terminal — a forged OSC window-title or 52-clipboard sequence in
     * the swap wording must not survive the write. Clean bytes pass
     * identical.
     */
    private function emit(string $text): void
    {
        if ($text !== '') {
            \fwrite($this->errorStream ?? \STDERR, Sanitize::untrustedForDisplay($text) . "\n");
        }
    }

    private static function forget(string $path): void
    {
        if (\is_file($path)) {
            @\unlink($path);
        }
    }
}
