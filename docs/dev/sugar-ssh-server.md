# sugar-ssh-server — Developer Guide

`sugar-ssh-server` provides extension points for custom middleware, custom
transports, and custom session factories.

See also the operational counterpart: [Hub Admin Guide](../admin/sugar-ssh-server.md).

---

## Extension points

### Middleware interface

All middleware implement `SugarCraft\SshServer\Middleware`:

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Session;

// The real SugarCraft\SshServer\Middleware interface, spelled out
// (handle() declares no return type: sync middleware returns void,
// async middleware returns a \React\Promise\PromiseInterface):
interface Middleware
{
    /**
     * @param Context  $ctx     Root or derived context for this request
     * @param Session  $session SSH session metadata
     * @param callable $next   Continuation — call with (Context, Session)
     *                           to pass control down the chain; omit to
     *                           short-circuit as a terminal middleware
     */
    public function handle(Context $ctx, Session $session, callable $next);
}
```

**Terminal vs passthrough:** Middleware that never calls `$next($ctx, $session)`
is terminal — it ends the chain. `Spawn` and `BubbleTea` are terminal
middleware. `Logger`, `Auth`, `RateLimit`, and `Keepalive` are passthrough.

**Context propagation:** Every call to `$next` passes the same `Context`
instance (contexts are immutable — use `->withValue()` / `->withDeadline()` /
`->withCancelable()` to derive a new context and pass that to `$next`).

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Session;

final class RequestIdMiddleware implements Middleware
{
    private string $requestId;

    public function __construct(string $requestId)
    {
        $this->requestId = $requestId;
    }

    public function handle(Context $ctx, Session $session, callable $next): void
    {
        // Derive a new context with requestId attached, pass to $next
        $next($ctx->withValue('requestId', $this->requestId), $session);
    }
}
```

### Async middleware extension point

`Middleware::handle()` may return `void` (synchronous) or a
`\React\Promise\PromiseInterface`. The transport awaits the promise
before continuing the chain, enabling async back-ends (LDAP, OAuth,
database auth) without blocking the event loop.

Extend `SugarCraft\SshServer\Middleware\AsyncMiddleware` for async middleware:

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Lang;
use SugarCraft\SshServer\Middleware\AsyncMiddleware;
use SugarCraft\SshServer\Session;
use React\Promise\PromiseInterface;

abstract class MyAsyncAuth extends AsyncMiddleware
{
    protected function handleAsync(
        Context $ctx,
        Session $session,
        callable $next,
    ): PromiseInterface {
        // Return a promise — resolve to continue the chain,
        // reject to short-circuit.
        return $this->ldap->verify($session->user)->then(
            fn () => $next($ctx, $session),
            fn (\Throwable $e) => throw new \RuntimeException(Lang::t('middleware.async_auth_failed', ['why' => 'ldap']), 0, $e),
        );
    }
}
```

`handleAsync()` returning a promise that resolves allows the chain to
continue to `$next`; rejecting the promise short-circuits the chain.
`handle()` is a pure adapter — the promise is settled at the single
settle point in the transport stack walk (`DispatchesMiddlewareStack`
via `PromiseAwait::settle()`), which enforces a 30-second timeout to
prevent async middleware from hanging indefinitely.

### Transport interface

The `Transport` interface plugs into `Server::withTransport()` to change
how the middleware chain is executed:

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Session;

interface Transport
{
    /**
     * Run the middleware stack against the session.
     *
     * Server::serve() builds a root Context via Context::background()
     * and passes it here. The transport is responsible for walking
     * the stack and calling each middleware's handle() method.
     */
    public function run(Context $ctx, Session $session, array $stack): void;
}
```

**Built-in transports:**

| Transport | When to use |
|-----------|-------------|
| `InProcessTransport` (default) | Spawning shells, editors, or any PTY-backed subprocess |
| `HostSshdTransport` | Mounting a SugarCraft Program inline without subprocess overhead |

**InProcessTransport** also implements `ChildSpawner`, a duck-typed seam
injected into `Spawn` and `Keepalive` middleware at stack-walk time so
those middleware don't need to be transport-aware:

```php
use SugarCraft\SshServer\Session;

// The real SugarCraft\SshServer\Transport\ChildSpawner interface, spelled out:
interface ChildSpawner
{
    /**
     * Spawn $cmd inside a fresh PTY and pump bytes until the child exits.
     *
     * @param list<string>              $cmd
     * @param array<string,string>|null $env  null inherits parent env
     */
    public function runChild(Session $session, array $cmd, ?array $env = null): int;

    /** Forward a signal to the live child (no-op if no child is running). */
    public function signalChild(int $signal): void;
}
```

### ChannelHandler interface

`InProcessTransport` dispatches SSH channel-level messages (RFC 4254:
pty-req, window-change, shell, exec, signal, env, break) to a
`ChannelHandler` rather than handling them inline. Implement the interface
to customize channel-level behavior — replacing PTY allocation, signal
delivery, shell spawning, etc.

Only one of those messages is produced by anything in this library today:
`WindowChangeMsg`, from the `SIGWINCH` the kernel raises when sshd's PTY is
resized. The rest need a wire decoder this library does not have (it speaks
no SSH), so a custom handler's `handleExec()` is reached only by code you
write yourself - typically by decoding `SSH_ORIGINAL_COMMAND` and handing the
result to the public `DefaultChannelHandler::decodeCommandString()`. The
default handler is default-closed for exec either way: nothing spawns unless
the program is in its `$allowedExec` list and the optional `$execGate` returns
exactly `true`.

```php
use SugarCraft\SshServer\Channel\Msg\PtyReqMsg;
use SugarCraft\SshServer\Channel\Msg\WindowChangeMsg;
use SugarCraft\SshServer\Channel\Msg\ShellMsg;
use SugarCraft\SshServer\Channel\Msg\ExecMsg;
use SugarCraft\SshServer\Channel\Msg\SignalMsg;
use SugarCraft\SshServer\Channel\Msg\EnvMsg;
use SugarCraft\SshServer\Channel\Msg\BreakMsg;
use SugarCraft\SshServer\Session;

// The real SugarCraft\SshServer\Channel\ChannelHandler interface, spelled out:
interface ChannelHandler
{
    public function handlePtyReq(PtyReqMsg $msg, Session $session): void;
    public function handleWindowChange(WindowChangeMsg $msg, Session $session): void;
    public function handleShell(ShellMsg $msg, Session $session): void;
    public function handleExec(ExecMsg $msg, Session $session): void;
    public function handleSignal(SignalMsg $msg, Session $session): void;
    public function handleEnv(EnvMsg $msg, Session $session): void;
    public function handleBreak(BreakMsg $msg, Session $session): void;
}
```

**Built-in handler:** `DefaultChannelHandler` is the default implementation.
It tracks per-session PTY state (dims, env vars, pending command) and drives
a `ChildSpawner` when a shell or exec request arrives.

Pass a custom handler to `InProcessTransport`:

```php
use SugarCraft\SshServer\Transport\InProcessTransport;

$transport = new InProcessTransport();
$transport->setChannelHandler(new MyCustomChannelHandler());
Server::new()->withTransport($transport)->serve();
```

The `ChannelMsg` hierarchy:

| Message | Fields | When sent |
|---------|--------|-----------|
| `PtyReqMsg` | `wantPty`, `term`, `cols`, `rows`, `widthPx`, `heightPx` | SSH client requests/releases PTY |
| `WindowChangeMsg` | `cols`, `rows`, `widthPx`, `heightPx` | SSH client resizes terminal |
| `ShellMsg` | `wantShell`, `subsystem` | SSH client requests login shell |
| `ExecMsg` | `command` (raw string) | SSH client runs a command |
| `SignalMsg` | `signalName` | SSH client sends signal to process |
| `EnvMsg` | `name`, `value` | SSH client sets env var |
| `BreakMsg` | — | SSH client sends break |

---

## Backend conventions

### InProcessTransport (default)

- Allocates a `sugar-pty` master/slave pair via `PtySystem`
- Spawns the user's command as a subprocess with `controllingTerminal: true`
- Pumps bytes between the supervisor's STDIN/STDOUT and the PTY master
- Forwards SIGWINCH to resize the PTY
- The terminal middleware (`Spawn`) calls `runChild()` on the injected
  `ChildSpawner` to drive the subprocess lifecycle

### HostSshdTransport (legacy)

- Runs all middleware inline in the supervisor process
- Mounts a SugarCraft `Program` directly on the supervisor's STDIN/STDOUT
- No subprocess, no PTY pump
- `BubbleTea` is the terminal middleware; it calls `$program->run()`

### Choosing a transport

| Requirement | Transport |
|-------------|-----------|
| Spawn shells / editors / PTY binaries | `InProcessTransport` (default) |
| Zero subprocess overhead | `HostSshdTransport` |
| Custom PTY backend (e.g., for testing) | `new InProcessTransport($customPtySystem)` |

---

## Context propagation

The root `Context` is created by `Server::serve()` via `Context::background()`
and passed to `Transport::run()`. Each middleware may:

1. **Inspect** — call `$ctx->done()` or `$ctx->err()` to check if the
   request has been canceled or deadline-exceeded
2. **Derive** — call `$ctx->withValue()`, `$ctx->withDeadline()`, or
   `$ctx->withCancelable()` to create a child context
3. **Short-circuit** — return without calling `$next` to stop the chain

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Session;

final class MyMiddleware implements Middleware
{
    public function handle(Context $ctx, Session $session, callable $next): void
    {
        if ($ctx->done()) {
            // Context was cancelled or deadline passed — abort
            return;
        }

        // Derive a context with a request ID and 5-second deadline
        $derived = $ctx
            ->withValue('requestId', $this->generateId())
            ->withDeadline(new \DateTimeImmutable('+5 seconds'));

        $next($derived, $session);
    }

    private function generateId(): string
    {
        return uniqid('', true);
    }
}
```

---

## Session metadata

`Session` carries two logical groups of fields:

**Environment fields** — populated by `Session::fromEnvironment()` from sshd
environment variables (`USER`, `SSH_CONNECTION`, `TERM`, `SSH_TTY`, etc.):
`user`, `clientHost`, `clientPort`, `serverHost`, `serverPort`, `term`,
`cols`, `rows`, `tty`, `command`, `lang`.

**Protocol fields** — populated by `withProtocolMetadata()`, which the
transports call on the way *into* the stack with values they derived
locally. There is no handshake behind them: this library speaks no SSH
(audit MAJORS 3 and 21).

| Field | Type | Description |
|-------|------|-------------|
| `sessionId` | `?string` | Hex id **minted per process** (`bin2hex(random_bytes(16))`) — correlates this run's own lines, never another host's log |
| `authMethod` | `?string` | Sniffed from `SSH_USER_AUTH` where a wrapper exported it: a hint about what sshd used, not proof of anything |
| `keyFingerprint` | `?string` | No producer in this library today; pairing a key to a name is `Auth`'s job, so expect `null` |
| `clientVersion` | `?string` | Read from `SSH_CLIENT_VERSION`, which stock OpenSSH does not export — usually `null` |
| `serverVersion` | `?string` | Read from `SSH_SERVER_VERSION`, same story — usually `null` |

Middleware that needs protocol-level information (e.g. audit logging,
anomaly detection) reads these fields after `withProtocolMetadata()` has
been called, and should treat an empty one as the normal case rather than
a bug: the column says what sshd did not deliver. A plain `Logger` writes
all of them, because `Session::toLogContext()` carries the nine fields the
audit trail is made of.

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Session;

final class ProtocolAuditMiddleware implements Middleware
{
    public function handle(Context $ctx, Session $session, callable $next): void
    {
        // sessionId / authMethod are null before withProtocolMetadata() is called
        if ($session->sessionId !== null) {
            $ctx = $ctx->withValue('session.id', $session->sessionId);
            $ctx = $ctx->withValue('session.auth_method', $session->authMethod);
        }
        $next($ctx, $session);
    }
}
```

---

## Testing your extension

**Unit-test a custom middleware** directly by instantiating it and calling
`handle()` with a synthetic `Context` + `Session` + a `$next` spy:

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Session;

$called = false;
$next = function (Context $ctx, Session $s) use (&$called) {
    $called = true;
};

$middleware = new RequestIdMiddleware('req-123');
$middleware->handle(Context::background(), Session::fromEnvironment(), $next);

$this->assertTrue($called);
```

**Integration-test a custom Transport** by passing it to `Server::withTransport()`
and calling `serve()` with a synthetic `Session`:

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware\Logger;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\Transport;

// Your in-memory test double implements the shipped Transport interface.
// The production transports are InProcessTransport and HostSshdTransport.
final class InMemoryTransport implements Transport
{
    public function run(Context $ctx, Session $session, array $stack): int
    {
        return 0; // replay canned exchanges instead of spawning a child
    }
}

$server = Server::new()
    ->withTransport(new InMemoryTransport())
    ->use(new Logger())
    ->use(new MyCustomMiddleware());

$server->serve($mySyntheticSession);
```

---

## Versioning policy

| Surface | Stability |
|---------|-----------|
| `Server`, `Session`, `Context`, `Middleware` | Stable |
| `Transport` interface, `ChildSpawner` interface | Stable |
| `ChannelHandler` interface, `ChannelMsg` base | Stable |
| `CancellationException`, `DeadlineExceededException` | Stable |
| `InProcessTransport`, `HostSshdTransport` internals | `@internal` |
| `Transport::run()` default implementation details | `@internal` |
### Auth middleware extension points

The `Middleware\Auth\*` classes provide pluggable SSH authentication:

| Class | What it does | Seams for custom logic |
|-------|--------------|-----------------------|
| `PasswordAuth` | Validates `(user, password)` against a callback; reads `SSH_PASSWORD` env var — wrapper-supplied, and peer-asserted if `AcceptEnv` lets a client send it, so the name must never appear in an `AcceptEnv` line (trust boundary: [admin guide, Authentication methods](../admin/sugar-ssh-server.md#authentication-methods)) | Inject any `callable(string, string): bool` |
| `CertificateAuth` | Validates X.509 PEM cert from `SSL_CLIENT_CERT` / `SSH_CLIENT_CERT` / `CERTIFICATE` env vars — stock OpenSSH exports none of them, so whatever arrives is wrapper work or peer supply (same trust boundary: [admin guide, Authentication methods](../admin/sugar-ssh-server.md#authentication-methods)) | Inject any `callable(string, Session): bool`; `$required` flag controls behavior when no cert is present |
| `AuthMethods` | Stores the method list in Context under `auth.methods`; the `SSH_AUTH_METHODS <list>` STDOUT line is opt-in (`announce: true`) because that text lands in the user's terminal, not in a protocol field | `AuthMethods::fromContext($ctx)` reports what the operator declared -- never what authenticated |
| `KeyboardInteractive` | Sends challenge prompts to STDOUT, reads newline-delimited responses from STDIN (RFC 4256 format) | Inject `callable(list<string>): bool|null` to validate responses |

**AuthMethods usage pattern:**

```php
use SugarCraft\SshServer\Middleware\Auth\AuthMethods;
use SugarCraft\SshServer\Middleware\Auth\PasswordAuth;
use SugarCraft\SshServer\Middleware\Auth\KeyboardInteractive;
use SugarCraft\SshServer\Middleware\Spawn;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Session;

$server = Server::new()
    // Declare what the server accepts — runs early, before any credential checks
    ->use(new AuthMethods(['publickey', 'password', 'keyboard-interactive']))
    // AuthMethods stores the list in Context so downstream middleware can read it
    ->use(new PasswordAuth(fn ($user, $pw) => verify($user, $pw)))
    // KeyboardInteractive takes its prompt definitions and a response validator
    ->use(new KeyboardInteractive([
        ['prompt' => 'OTP Code: ', 'echo' => false],
    ], fn ($responses) => verifyTotp($responses[0])))
    // Spawn is terminal: the factory maps the Session to the command + env
    ->use(new Spawn(fn (Session $s) => [
        'cmd' => ['/bin/bash', '-l'],
        'env' => ['TERM' => $s->term, 'USER' => $s->user],
    ]));
```

**Note:** `AuthMethods` writes to STDOUT and `KeyboardInteractive` reads from STDIN — these are the only middleware that perform I/O before the terminal middleware. Both are safe under either transport, but be aware that in `InProcessTransport` STDIN is the sshd PTY slave (not the caller's terminal) so this I/O is connection-scoped.

### Subsystem extension point

The `Subsystem` middleware + `SubsystemHandler` interface let you implement
named SSH subsystems (RFC 4254 §6.5 — e.g. `subsystem sftp`):

```php
use SugarCraft\SshServer\Middleware\Subsystem;
use SugarCraft\SshServer\Middleware\Subsystem\SubsystemHandler;
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Session;

final class SftpSubsystem implements SubsystemHandler
{
    public function handle(Context $ctx, Session $session): void
    {
        // Speak SFTP over $session->tty stdin/stdout
    }
}

$subsystem = new Subsystem();
$subsystem->register('sftp', new SftpSubsystem());

Server::new()
    ->use($subsystem)  // terminal — stops the chain when subsystem request matches
    ->use(new Spawn(fn (Session $s) => ['cmd' => ['/bin/bash', '-l']]))
    ->serve();
```

`Subsystem` is terminal: it calls the registered handler and does **not**
invoke `$next`. A command with no `subsystem ` prefix passes through to
`$next` unchanged, so the middleware can sit before `Spawn` in the stack. An
**unregistered** subsystem name is refused instead — since
`sugar-ssh-server-STEP-10` it no longer falls through: one sanitized line on
the notice stream plus `markRefused()`, so the session exits
`Server::EXIT_DENIED` (`129`) rather than landing in a shell. Embedders who
want the fall back opt in with `passThrough: true` (or
`withPassThrough()`).

| Class | Role |
|-------|------|
| `Subsystem` | Middleware — parses `$session->command`, dispatches to registered handler |
| `SubsystemHandler` | Interface — implement `handle(Context, Session): void` |

| Cassette / state file format (RateLimit buckets) | Additive only — new optional fields are backwards-compatible |
