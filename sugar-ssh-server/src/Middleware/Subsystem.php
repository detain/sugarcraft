<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware;

use SugarCraft\Core\Util\Sanitize;
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Middleware\Subsystem\SubsystemHandler;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\StreamHelper;

/**
 * Middleware that dispatches SSH subsystem requests to a registered
 * {@see SubsystemHandler}.
 *
 * An SSH client requests a subsystem by sending `subsystem <name>`
 * as the original command. This middleware parses that prefix,
 * looks up the registered handler for `<name>`, invokes it, and
 * stops the middleware chain — subsystem handlers are terminal by
 * design.
 *
 * Non-subsystem requests pass through to `$next` unchanged. An
 * UNREGISTERED subsystem name is REFUSED: one line on the notice
 * stream, `markRefused()` on the session so the process exits
 * `Server::EXIT_DENIED` rather than `0`, and the chain stops. The
 * old shape let `subsystem sftp` fall on through to `Spawn` and land
 * in a shell when no handler was registered — a client that asked
 * for SFTP got a bash prompt, and a server that forgot to register
 * the name shipped an accidental open door. Embedders who want that
 * fall back opt in explicitly with `passThrough: true` on the
 * constructor or {@see Subsystem::withPassThrough()}.
 *
 * The refusal notice sanitizes the peer-asserted name the way
 * {@see Auth} sanitizes the fields it echoes: control characters
 * stripped, line breaks folded, length bounded. Under `ForceCommand`
 * the notice stream is the connecting peer's extended-data channel,
 * so nothing below a printable line may ride the name back out.
 *
 * Example:
 * ```php
 * use SugarCraft\SshServer\Middleware\Subsystem;
 * use SugarCraft\SshServer\Middleware\Subsystem\Sftp;
 *
 * $subsystem = new Subsystem();
 * $subsystem->register('sftp', new Sftp());
 * // Unregistered names refuse; build with passThrough: true (or
 * // withPassThrough()) if `subsystem <unknown>` should reach Spawn.
 *
 * Server::new()
 *     ->use(new Logger())
 *     ->use(new Auth(['alice', 'bob']))
 *     ->use($subsystem)
 *     ->use(new Spawn(fn (Session $s) => ['cmd' => ['/bin/bash', '-l']]))
 *     ->serve();
 * ```
 *
 * Hand-carried wither exemption (S-X06, 2026-12-16): two constructor
 * inputs — under the seven-input `mutate()` bar — and `handlers` is
 * registration state rather than a constructor input, so
 * {@see Subsystem::mutate()} copies it by hand.
 */
final class Subsystem implements Middleware
{
    /**
     * Longest peer-influenced name this middleware will echo back.
     *
     * The subsystem name is whatever the client asserted; the refusal
     * it ends up inside is read by a human and, under ForceCommand,
     * by the peer. Same bound and same truncation marker as
     * {@see Auth::MAX_ECHOED_BYTES}.
     */
    private const MAX_ECHOED_BYTES = 128;

    /**
     * @var array<string, SubsystemHandler>
     */
    private array $handlers = [];

    /** @var resource */
    private $stderr;

    private bool $passThrough;

    /**
     * @param resource|null $stderr      Stream for the refusal notice
     *                                   (by default `php://stderr`, which
     *                                   under ForceCommand is the connecting
     *                                   peer, not the operator)
     * @param bool          $passThrough Opt-in fall-through: an unregistered
     *                                   subsystem name continues to `$next`
     *                                   instead of being refused. The
     *                                   default (`false`) refuses.
     */
    public function __construct($stderr = null, bool $passThrough = false)
    {
        $this->stderr      = StreamHelper::openOrValidate($stderr);
        $this->passThrough = $passThrough;
    }

    /**
     * Register a handler for a named subsystem.
     *
     * @param string           $name    Subsystem name (e.g. "sftp")
     * @param SubsystemHandler $handler Handler to invoke
     */
    public function register(string $name, SubsystemHandler $handler): void
    {
        $this->handlers[$name] = $handler;
    }

    /**
     * Returns true when a handler is registered for the given name.
     */
    public function has(string $name): bool
    {
        return isset($this->handlers[$name]);
    }

    /**
     * True when unregistered subsystem names fall through to `$next`
     * instead of being refused.
     */
    public function passThrough(): bool
    {
        return $this->passThrough;
    }

    /**
     * A copy of this middleware that lets unregistered subsystem
     * names fall through to `$next` — the pre-2026-12 shape, kept as
     * the explicit opt-in door. Registered handlers carry over; the
     * original instance is untouched.
     */
    public function withPassThrough(): self
    {
        return $this->mutate(true);
    }

    private function mutate(bool $passThrough): self
    {
        $copy           = new self($this->stderr, $passThrough);
        $copy->handlers = $this->handlers;

        return $copy;
    }

    public function handle(Context $ctx, Session $session, callable $next): void
    {
        $command = $session->command ?? '';

        if (!str_starts_with($command, 'subsystem ')) {
            $next($ctx, $session);
            return;
        }

        $name = strtok(trim(substr($command, 10)), " \t") ?: '';

        if ($name !== '' && isset($this->handlers[$name])) {
            $this->handlers[$name]->handle($ctx, $session);
            return;
        }

        if ($this->passThrough) {
            $next($ctx, $session);
            return;
        }

        $session->markRefused();
        // Plain English rather than Lang::t, on the STEP-45 precedent:
        // this step's file lock excludes lang/*, and the sibling
        // lang-fanout step owns catalogue keys. Path-free by law: under
        // ForceCommand this stream is the peer's channel.
        fwrite($this->stderr, $this->announce($name) . "\n");
    }

    private function announce(string $name): string
    {
        return "Subsystem '" . $this->sanitize($name === '' ? '<missing>' : $name)
            . "' not registered; refusing the session. Register a handler, or build with passThrough: true to fall through.";
    }

    /**
     * Fold the peer-asserted name into one printable line, bounded —
     * the same strip-then-fold-then-truncate discipline
     * {@see Auth::sanitize()} applies to the fields it echoes.
     */
    private function sanitize(string $s): string
    {
        $s = Sanitize::untrusted($s);
        $s = \str_replace(["\r\n", "\n", "\r", "\t", "\x0b", "\x0c"], ' ', $s);

        if (\strlen($s) > self::MAX_ECHOED_BYTES) {
            // Cut on a character boundary, then mark that a cut happened.
            $cut = \preg_match('/^.{0,' . (self::MAX_ECHOED_BYTES - 1) . '}/us', $s, $m);
            $s = ($cut === 1 ? $m[0] : \substr($s, 0, self::MAX_ECHOED_BYTES - 1)) . "\u{2026}";
        }

        return $s;
    }
}
