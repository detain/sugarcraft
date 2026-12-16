<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Lang;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\Transport\ChildSpawner;
use SugarCraft\SshServer\Transport\InProcessTransport;
use SugarCraft\SshServer\TransportAware;

/**
 * Terminal middleware that spawns a child process inside the
 * active transport's PTY supervisor.
 *
 * Pass a factory callable that returns the spawn config from a
 * {@see Session}: `['cmd' => list<string>, 'env' => array<string,string>]`.
 * The factory runs at session-time so the cmd / env can be tailored
 * per user (`HOME`/`USER` / login shell selection / env scrubbing).
 *
 * Only works under {@see \SugarCraft\SshServer\Transport\InProcessTransport}.
 * The transport injects itself via the typed {@see TransportAware}
 * contract at stack-walk time. If the active transport has no PTY supervisor
 * (HostSshd legacy mode), `handle()` throws at session-time —
 * migrate to {@see BubbleTea} (which works under HostSshd) or
 * switch the Server to `withTransport(new InProcessTransport())`.
 *
 * The PTY backend itself is injectable on the transport (see plan
 * P4.2): `new InProcessTransport($stubPtySystem)` swaps out the
 * libc surface for tests without any change to this middleware.
 *
 * Like {@see BubbleTea}, this middleware does NOT call `$next` —
 * it's the end of the chain by design.
 *
 * Example:
 * ```php
 * Server::new()
 *     ->use(new Logger())
 *     ->use(new Auth(['alice', 'bob']))
 *     ->use(new Spawn(fn (Session $s) => [
 *         'cmd' => ['/bin/bash', '-l'],
 *         'env' => [
 *             'TERM' => $s->term,
 *             'USER' => $s->user,
 *             'HOME' => "/home/{$s->user}",
 *             'PATH' => '/usr/local/bin:/usr/bin:/bin',
 *         ],
 *     ]))
 *     ->serve();
 * ```
 */
final class Spawn implements Middleware, TransportAware
{
    /** @var \Closure(Session): array */
    private \Closure $factory;

    private ?ChildSpawner $transport = null;

    /**
     * @param callable(Session): array{cmd: list<string>, env?: array<string,string>} $factory
     */
    public function __construct(callable $factory)
    {
        // Normalised here, so the field can be a native type (PHP has
        // no `callable` property type) - and an unusable factory (a
        // name that resolves to nothing) fails at construction, before
        // any session reaches the spawner, instead of at session-time.
        $this->factory = \Closure::fromCallable($factory);
    }

    /**
     * Duck-typed seam invoked by InProcessTransport at stack-walk
     * time so this middleware doesn't have to be aware of which
     * transport drives the Server. Production code never calls
     * this directly.
     */
    public function setTransport(ChildSpawner $transport): void
    {
        $this->transport = $transport;
    }

    public function handle(Context $ctx, Session $session, callable $next): void
    {
        if ($this->transport === null) {
            throw new \RuntimeException(Lang::t('spawn.no_transport'));
        }

        $cfg = ($this->factory)($session);
        if (!\is_array($cfg)) {
            throw new \InvalidArgumentException(Lang::t('spawn.bad_factory_return', [
                'got' => \gettype($cfg),
            ]));
        }
        if (!isset($cfg['cmd']) || !\is_array($cfg['cmd']) || $cfg['cmd'] === []) {
            throw new \InvalidArgumentException(Lang::t('spawn.bad_cmd'));
        }
        // Audit 043: the list shape is trusted no further than the engine
        // types it. A non-string argv element would ride the docblock claim
        // (`list<string>`) straight into proc_open, where a nested array
        // surface-coerces or dies depending on SAPI luck. Refuse it here,
        // under the same key whose wording already promises argv strings.
        foreach ($cfg['cmd'] as $arg) {
            if (!\is_string($arg)) {
                throw new \InvalidArgumentException(Lang::t('spawn.bad_cmd'));
            }
        }

        /** @var list<string> $cmd */
        $cmd = $cfg['cmd'];
        // Audit 030/031: the env arm mirrors the cmd-shape law above. The
        // factory contract promises array<string,string>, so a present-but-
        // broken env dies here under its own named message. The old ternary
        // folded every non-array (a 'TERM=x' string, a null) into `null`,
        // which runChild reads as "no scrub" — full parent-env inheritance,
        // the exact opposite of what a malformed config should earn.
        if (\array_key_exists('env', $cfg)) {
            if (!\is_array($cfg['env'])) {
                throw new \InvalidArgumentException(Lang::t('spawn.bad_env'));
            }
            foreach ($cfg['env'] as $value) {
                if (!\is_string($value)) {
                    throw new \InvalidArgumentException(Lang::t('spawn.bad_env'));
                }
            }
            $env = $cfg['env'];
        } else {
            $env = null;
        }

        // Bind the pump to this context when the spawner can take it.
        // ChildSpawner is narrower than the class behind it (its file
        // says so, in writing); the documented way to reach the wider
        // form is a concrete instanceof, not a widened contract. A
        // fake or third-party spawner keeps the plain three-argument
        // call and the absence of pump bounds is its own contract.
        if ($this->transport instanceof InProcessTransport) {
            $this->transport->runChild($session, $cmd, $env, ctx: $ctx);
        } else {
            $this->transport->runChild($session, $cmd, $env);
        }

        // Spawn is terminal — do not invoke $next.
    }
}
