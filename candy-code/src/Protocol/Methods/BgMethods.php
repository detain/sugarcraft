<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Host\BackgroundEvents;
use SugarCraft\Code\Host\Commands\BackgroundCommand;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\SessionProject;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundStopOutcome;

/**
 * `bg.*` (Appendix O §6.3): the workspace's background (`/bg`) sessions —
 * list them, start one, read one's output from an offset, stop one, and send
 * a settled one's answer into a session.
 *
 * Every method reads the server's {@see BackgroundEvents}, so `bg.list`
 * includes the sessions the server re-adopted at boot and the ones that have
 * already settled (the supervisor itself only enumerates active ones), and a
 * session `bg.spawn` starts is announced (`bg.started`) before the answer.
 *
 * One that `bg.spawn` starts with a `sessionId` belongs to that conversation as
 * one `/bg` typed in it does: it is in its runs, and its result goes there.
 *
 * They belong to a project: a `sessionId` names the one meant, that of the
 * session a client is looking at, and none is the server's own.
 *
 * `bg.spawn` is code execution, so it needs scope `write` like `session.send`
 * (§8.5). It answers once the daemon has authenticated its handshake: the
 * handler returns a promise the supervisor's loop settles, so the event loop
 * never waits on a daemon. `bg.stop` answers the same way once its signal
 * rungs have run.
 *
 * `bg.inject` closes the gap Appendix A names ("`/bg` results never land back
 * in chat") for a client: the settled session's report — the one the TUI
 * queues for its agent ({@see BackgroundSession::announcement()}) — is sent to
 * a session like any prompt, through `session.send`'s admission, with its
 * `@path` tokens left as text: they are the background model's, not a request
 * to attach a file. A result that already reached that session — on its own
 * ({@see BackgroundEvents}) or by an earlier `bg.inject` — is refused
 * `bg_already_delivered`, so its agent never reads it twice.
 *
 * `bg.autoDeliver` turns that automatic delivery off (or back on) for one
 * session, or reads whether it is on.
 */
final class BgMethods
{
    private const MAX_OUTPUT_BYTES = 262_144;

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('bg.list', Scope::Read, 'The background sessions this server supervises, running and settled.', self::list(...)));
        $registry->add(MethodSpec::new('bg.spawn', Scope::Write, 'Start a background session on a task, as /bg does; with a sessionId, as typed in that session, which gets the result.', self::spawn(...), true));
        $registry->add(MethodSpec::new('bg.output', Scope::Read, 'A background session\'s output from an offset.', self::output(...)));
        $registry->add(MethodSpec::new('bg.stop', Scope::Write, 'Stop a background session.', self::stop(...), true));
        $registry->add(MethodSpec::new('bg.inject', Scope::Write, 'Send a settled background session\'s result into a session as a prompt.', self::inject(...), true));
        $registry->add(MethodSpec::new('bg.autoDeliver', Scope::Write, 'Whether the results of the background work a session started reach its agent on their own; enabled sets it.', self::autoDeliver(...)));
    }

    /** @return array<string, mixed> */
    private static function list(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $events = $call->server->background();
        if ($events === null) {
            return ['items' => []];
        }

        $sight = ClientSight::of($call->client);
        $shown = \array_filter($events->sessions(), static fn (BackgroundSession $session): bool => $sight->covers($session->parentSessionId()));

        return ['items' => \array_values(\array_map($events->summary(...), $shown))];
    }

    /** @return PromiseInterface<array<string, mixed>> */
    private static function spawn(CallContext $call, Params $params): PromiseInterface
    {
        if ($call->server->isDraining()) {
            throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
        }
        // The conversation it is started from, which gets its result: it is
        // opened here, so a spawn names no conversation that cannot be told.
        $parent = $params->has('sessionId') ? $call->host(SessionMethods::sessionId($params))->sessionId() : null;
        ClientSight::of($call->client)->assertCovers($parent);
        if ($parent !== null && $call->host($parent)->permissionGate()?->channelScope() !== null) {
            throw RpcError::of(ErrorCode::Forbidden, 'this session has the tool limits of a chat channel, which a background session would not keep', 'channel_limited');
        }
        $events = self::events($call);
        $task = \trim($params->string('task', ServerConfig::MAX_CLIENT_MESSAGE_BYTES));
        if ($task === '') {
            throw RpcError::invalidParams('invalid params: task is empty');
        }
        $agent = self::agent($call, $params->optionalString('agent', 128));
        $name = BackgroundCommand::sessionName($params->optionalString('name', 256) ?? $task);
        $root = $call->server->hub()->workspace()->root;

        // ISS-004: the daemon runs in the server session's mode, and its
        // permission questions are relayed to this server's clients — asked
        // as `permission.asked`, answerable with `permission.respond`, waiting
        // exactly as long as this server lets an open question wait
        // (`server.askTimeoutSeconds`, 0 forever). A client names no mode on
        // this call — the server's own admitted mode is the one and only
        // source, so no request can escalate past what the operator launched.
        $permissionMode = self::spawnPermissionMode($call->server->config());

        // The cause can name a private path; it stays out of the answer. It does
        // NOT stay silent (ISS-057): the refusal leaves through the dispatcher's
        // `RpcError` arm, which answers and never logs, so the caller that hid the
        // cause is the one that owes it to the server's sink — the same line the
        // `-32099` arm writes.
        $refuse = static function (\Throwable $e) use ($call): never {
            $call->server->logError($e, 'bg.spawn failed');

            throw RpcError::of(ErrorCode::Internal, 'the background session could not be started', 'bg_spawn_failed');
        };
        try {
            $launch = $events->supervisor()->spawnSessionAsync(
                name: $name,
                agent: $agent,
                task: $task,
                workingDirectory: $root !== null && $root !== '' ? $root : '.',
                // Optional: no bound unless the caller names one.
                timeoutSeconds: $params->optionalInt('timeoutSeconds', 1),
                tags: $parent === null ? null : [BackgroundSession::PARENT_TAG_PREFIX . $parent],
                permissionMode: $permissionMode,
                permissionAskTimeout: $call->server->config()->askTimeoutSeconds,
            );
        } catch (\Throwable $e) {
            $refuse($e);
        }

        return $launch->then(
            static function (BackgroundSession $session) use ($events): array {
                $events->track($session);

                return $events->summary($session);
            },
            static function (mixed $e) use ($refuse): never {
                $refuse($e instanceof \Throwable ? $e : new \RuntimeException('the launch was refused'));
            },
        );
    }

    /**
     * The mode to name in a spawn config for this server (ISS-004).
     *
     * The launch's admission door ({@see ServerConfig::admitsPermissionMode()})
     * already refused to boot a bypass-class server without `--allow-bypass`,
     * so through any real boot the config's mode is its own; checked again at
     * the application point, and an unadmitted one downgrades to `default` —
     * whose asks the daemon's no-terminal approver refuses — rather than
     * handing the daemon the very bypass the operator withheld.
     */
    private static function spawnPermissionMode(ServerConfig $config): string
    {
        return $config->admitsPermissionMode($config->permissionMode)
            ? $config->permissionMode->value
            : \SugarCraft\Code\Permissions\PermissionMode::Default->value;
    }

    /** @return array<string, mixed> */
    private static function output(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $session = self::session($call, $params->string('bgId', 128));
        $offset = $params->int('offset', 0, 0);
        $limit = $params->int('limit', self::MAX_OUTPUT_BYTES, 1, self::MAX_OUTPUT_BYTES);
        $text = \substr($session->output, $offset, $limit);

        return [
            'bgId' => $session->id,
            'offset' => $offset,
            'text' => \mb_strcut($text, 0, \strlen($text), 'UTF-8'),
            'total' => \strlen($session->output),
            'status' => $session->status->value,
        ];
    }

    /** @return PromiseInterface<array<string, mixed>> */
    private static function stop(CallContext $call, Params $params): PromiseInterface
    {
        SessionProject::check($call, $params);
        $bgId = $params->string('bgId', 128);
        self::assertShown($call, $bgId, self::events($call)->supervisor()->session($bgId));

        return self::events($call)->supervisor()->stopSessionAsync($bgId)->then(
            static function (BackgroundStopOutcome $outcome) use ($bgId): array {
                if ($outcome === BackgroundStopOutcome::UnknownSession) {
                    throw self::unknown($bgId);
                }

                return ['bgId' => $bgId, 'outcome' => $outcome->value];
            },
        );
    }

    /** @return array<string, mixed> */
    private static function inject(CallContext $call, Params $params): array
    {
        if ($call->server->isDraining()) {
            throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
        }
        SessionProject::check($call, $params);
        $session = self::session($call, $params->string('bgId', 128));
        if (!$session->isSettled()) {
            throw RpcError::of(ErrorCode::Conflict, \sprintf('background session %s is still %s', $session->id, $session->status->value), 'bg_not_settled');
        }
        $host = $call->host(SessionMethods::sessionId($params));
        $delivery = TurnMethods::DELIVERY[$params->enum('delivery', \array_keys(TurnMethods::DELIVERY), 'queue')];
        $key = $params->optionalString('idempotencyKey', 64);
        $events = self::events($call);
        if ($events->wasDelivered($session->id, $host->sessionId())) {
            throw RpcError::of(ErrorCode::Conflict, \sprintf('background session %s\'s result already reached session %s', $session->id, $host->sessionId()), 'bg_already_delivered');
        }

        $admitted = TurnMethods::admit(
            $call,
            $host,
            $session->announcement(stillRunning: $events->supervisor()->runningCountFor($host->sessionId())),
            $delivery,
            $key,
            false,
            notice: true,
        );
        $events->recordDelivery($session->id, $host->sessionId());

        return ['bgId' => $session->id, 'sessionId' => $host->sessionId()] + $admitted;
    }

    /** @return array{sessionId: string, enabled: bool} */
    private static function autoDeliver(CallContext $call, Params $params): array
    {
        $sessionId = $call->host(SessionMethods::sessionId($params))->sessionId();
        $events = self::events($call);
        if ($params->has('enabled')) {
            $events->setAutoDelivery($sessionId, $params->bool('enabled'));
        }

        return ['sessionId' => $sessionId, 'enabled' => $events->autoDelivers($sessionId)];
    }

    /**
     * The agent a spawned session runs as: the one named, else what `/bg`
     * picks — a registered "default", then whatever is registered, then a
     * stand-in.
     */
    private static function agent(CallContext $call, ?string $name): Agent
    {
        $manager = $call->server->hub()->workspace()->agentManager;
        if ($name !== null) {
            return $manager?->get($name) ?? throw RpcError::notFound(\sprintf('no agent %s', $name), 'agent_not_found');
        }

        return $manager?->get('default')
            ?? ($manager?->all()[0] ?? null)
            ?? BackgroundCommand::defaultAgent();
    }

    private static function session(CallContext $call, string $bgId): BackgroundSession
    {
        $session = self::events($call)->supervisor()->session($bgId);
        self::assertShown($call, $bgId, $session);

        return $session ?? throw self::unknown($bgId);
    }

    /** To a client pinned to other sessions a run is one that does not exist. */
    private static function assertShown(CallContext $call, string $bgId, ?BackgroundSession $session): void
    {
        if (!ClientSight::of($call->client)->covers($session?->parentSessionId())) {
            throw self::unknown($bgId);
        }
    }

    private static function unknown(string $bgId): RpcError
    {
        return RpcError::notFound(\sprintf('no background session %s', $bgId), 'bg_not_found');
    }

    private static function events(CallContext $call): BackgroundEvents
    {
        return $call->server->background()
            ?? throw RpcError::of(ErrorCode::UnsupportedInServer, 'this workspace supervises no background sessions', 'bg_unavailable');
    }
}
