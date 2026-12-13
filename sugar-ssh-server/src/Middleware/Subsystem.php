<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Middleware\Subsystem\SubsystemHandler;
use SugarCraft\SshServer\Session;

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
 * UNREGISTERED subsystem name passes through too — deliberately, so
 * `subsystem sftp` can fall on through to `Spawn` and land in a
 * shell when no handler was registered; register the name (or a
 * rejecting handler) if that fallback is not what you want.
 *
 * Example:
 * ```php
 * use SugarCraft\SshServer\Middleware\Subsystem;
 * use SugarCraft\SshServer\Middleware\Subsystem\Sftp;
 *
 * $subsystem = new Subsystem();
 * $subsystem->register('sftp', new Sftp());
 *
 * Server::new()
 *     ->use(new Logger())
 *     ->use(new Auth(['alice', 'bob']))
 *     ->use($subsystem)
 *     ->use(new Spawn(fn (Session $s) => ['cmd' => ['/bin/bash', '-l']]))
 *     ->serve();
 * ```
 */
final class Subsystem implements Middleware
{
    /**
     * @var array<string, SubsystemHandler>
     */
    private array $handlers = [];

    /**
     * Register a handler for a named subsystem.
     *
     * @param string          $name    Subsystem name (e.g. "sftp")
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

    public function handle(Context $ctx, Session $session, callable $next): void
    {
        $command = $session->command ?? '';

        if (!str_starts_with($command, 'subsystem ')) {
            $next($ctx, $session);
            return;
        }

        $name = strtok(trim(substr($command, 10)), " \t") ?: '';

        if ($name === '' || !isset($this->handlers[$name])) {
            $next($ctx, $session);
            return;
        }

        $this->handlers[$name]->handle($ctx, $session);
    }
}
