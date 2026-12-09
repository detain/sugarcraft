<?php

declare(strict_types=1);

namespace SugarCraft\Async;

/**
 * Contract for a file-change watcher: register paths, run the schedule, stop.
 *
 * A watcher is a LIVE object, not a value: schedule configuration is
 * complete at ::new(), callbacks arrive through on(), and the runtime moves
 * are watch()/stop() (plus, for the polling family, a manual tick()).
 * There is deliberately no with* surface — nothing here pretends to be
 * immutable after it has started watching.
 *
 * Original work: there is no charmbracelet upstream this mirrors; the
 * vocabulary follows this library's own Debounced/Poll/Backoff idiom.
 *
 * Extension seam (ASYNC-FW): sugar-async carries no FFI — sugar-core owns
 * the FFI layer — and no inotify binding exists anywhere in this repo
 * today, so the shipped implementation is {@see PollingWatcher} (stat with
 * bounded backoff). When a sugar-core inotify binding lands, an
 * InotifyWatcher implements THIS interface push-driven, and the observable
 * semantics both legs must preserve are exactly the three PollingWatcher
 * laws: a burst coalesces to one callback per changed path per generation;
 * the state at baseline time is the baseline and never an event (watching
 * an absent file is watching for its creation, not reporting absence);
 * creation and deletion are both changes, signalled with the post-change
 * state.
 */
interface Watcher
{
    /**
     * Register a path and its change callback, before the watcher starts.
     *
     * $onChange is invoked once per changed path per detected generation,
     * with the path and the post-change fingerprint — [device, inode,
     * mtime, size] for a present file, null for an absent one. A burst of writes between
     * two generations collapses to a single call carrying the NEWEST state;
     * coalescing never invents an intermediate signature. Re-registering a
     * path replaces its callback (one live mind per path). Registering a
     * path that does not exist yet is safe: absence is the baseline, and
     * the file's creation is then a change.
     *
     * @param callable(string, array{0:int,1:int,2:int,3:int}|null): void $onChange
     */
    public function on(string $path, callable $onChange): void;

    /**
     * Take the first baseline and start the watcher's schedule.
     *
     * watch() is idempotent: a second call is a no-op. After stop() it
     * throws — a stopped watcher is disposed, not paused.
     */
    public function watch(): void;

    /**
     * Idle the watcher and kill its callbacks. Idempotent.
     */
    public function stop(): void;
}
