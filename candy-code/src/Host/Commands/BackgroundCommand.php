<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\Host\TitleService;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Skills\SkillSource;

/**
 * `/bg <task>` (alias `/background`) — dispatch a task onto the
 * {@see BackgroundSupervisor} and hand the prompt straight back (
 * §5 E3); `/bg stop <id>` stops one. Moved out of `Chat` in
 * roadmap O-2h; `/fork` ({@see ForkCommand}) shares its spawn.
 *
 * Claude Code's `/background` with no argument backgrounds the LIVE
 * conversation; that has no counterpart here, because `spawnSession()` hands
 * the child a task string, not a transcript, so an argument-less `/bg` is
 * answered with usage rather than silently backgrounding something else.
 *
 * `/bg stop` shares its first word with ordinary prose, so the parsing rule is
 * deliberately narrow: exactly `stop` followed by ONE token that is a session
 * id this supervisor knows or one shaped like the ids it mints. Anything else —
 * "/bg stop the dev server and rebuild" — is a task, as it always was. A bare
 * `/bg stop` answers usage plus the active ids.
 *
 * Both the spawn and the stop run OFF-TURN ({@see CommandEffect::async()}):
 * `spawnSessionAsync()` returns at once and the supervisor's loop accepts the
 * daemon's handshake; `stopSessionAsync()` runs its signal rungs from that same
 * loop. Neither call waits on a daemon, so neither may freeze the TUI. The
 * answer — a session id, or why there is none — lands later as its own row.
 */
final class BackgroundCommand implements HostCommand
{
    public function run(CommandContext $context, string $text): CommandResult
    {
        $supervisor = $context->backgroundSupervisor;
        if ($supervisor === null) {
            return CommandResult::errorReply($text, self::notConfigured());
        }

        $task = CommandText::argument($text);
        if ($task === '') {
            return CommandResult::reply($text, Lang::t('host.bg.usage'));
        }

        $startedBy = $context->onlyOwn() ? (string) $context->sessionId : null;
        if (strcasecmp($task, 'stop') === 0) {
            return CommandResult::reply($text, self::stopUsage($supervisor, $startedBy));
        }

        $stopTarget = self::stopTarget($supervisor, $task, $startedBy);
        if ($stopTarget !== null && $startedBy !== null && $supervisor->session($stopTarget)?->parentSessionId() !== $startedBy) {
            // One answer for another conversation's session and for none.
            return CommandResult::echo($text)->withRows(self::stopRow(new BackgroundSessionStoppedMsg($stopTarget, BackgroundStopOutcome::UnknownSession, null)));
        }
        if ($stopTarget !== null) {
            // A stop is driven by the loop like a spawn, so it queues the same wake-up:
            // without it an idle TUI waits for the next poll tick to advance the stop.
            return CommandResult::echo($text)->withEffect(CommandEffect::async(
                self::stopThunk($supervisor, $stopTarget),
                self::stopRow(...),
                armsBackgroundPoll: true,
            ));
        }

        if ($context->permissionGate?->channelScope() !== null) {
            return CommandResult::errorReply($text, Lang::t('host.bg.limited'));
        }

        return CommandResult::echo($text)->withEffect(
            self::spawnEffect($context, '/bg', self::sessionName($task), $task, null),
        );
    }

    /** The sentence `/bg` and `/fork` answer with when no supervisor is wired. */
    public static function notConfigured(): string
    {
        return Lang::t('host.bg.not_configured');
    }

    /**
     * The off-turn spawn of a background session, with the row it lands as.
     * No reply row is written up front on purpose: the only honest thing to
     * say then is "asked to spawn", and the real answer arrives with the spawn.
     *
     * @param string      $command         '/bg' or '/fork', echoed back in the answer
     * @param string|null $forkedSessionId the transcript clone the session continues (the daemon
     *                                     loads it as history and saves the reply into it); null for `/bg`
     */
    public static function spawnEffect(CommandContext $context, string $command, string $name, string $task, ?string $forkedSessionId): CommandEffect
    {
        $supervisor = $context->backgroundSupervisor ?? throw new \LogicException('A background spawn needs a supervisor.');

        return CommandEffect::async(
            self::spawnThunk($supervisor, $context->agentManager, $context->projectRoot(), $command, $name, $task, $forkedSessionId, $context->sessionId),
            self::spawnRow(...),
            armsBackgroundPoll: true,
        );
    }

    /**
     * The thunk that actually spawns the session and resolves with its
     * {@see BackgroundSessionSpawnedMsg}.
     *
     * The agent is a registered "default", then the first NATIVE roster
     * entry, then a synthesised stand-in. The middle arm is what a real
     * launch takes: `spawnSession()` feeds the agent's provider and model
     * straight into the daemon's command line, so before the launch
     * registered its roster every daemon ran as the literal
     * "unknown"/"unknown". Pinned by
     * `ChatTest::testBackgroundSpawnRunsTheDaemonAsARosterAgentNotTheUnknownStandIn()`.
     * The middle arm reads natives only since ISS-087: foreign imports are
     * inserted FIRST in the roster, so a positional [0] handed the default
     * background session to a stray `~/.claude/agents` helper — someone
     * else's agent, model, and isolation, deciding every `/bg` and `/fork`.
     * The stand-in stays for embedders with no manager.
     *
     * The session is spawned into the SAME tree this run is rooted at: a
     * `--root <lib>` run that backgrounded work into the enclosing monorepo
     * would have the child acting outside the parent's jail — unless the
     * agent's preset says `isolation: worktree` (roadmap 4.9): then it works
     * in a git worktree of that tree, created here, off-turn, on a branch of
     * its own and marked named (a session the person started is never swept
     * by the stale-worktree cleanup). A tree that cannot be created fails the
     * spawn rather than running the session in the shared checkout.
     *
     * A failed spawn RESOLVES rather than rejects: a rejection would surface
     * as sugar-core's generic `ExceptionMsg` and lose the command context the
     * answer needs.
     *
     * $parentSessionId is the conversation the command was typed in: the
     * session carries it as a tag ({@see BackgroundSession::parentSessionId()})
     * so a server hosting many conversations hands the result to that one.
     *
     * @return \Closure(): PromiseInterface<BackgroundSessionSpawnedMsg>
     */
    public static function spawnThunk(
        BackgroundSupervisor $supervisor,
        ?AgentManager $agentManager,
        string $root,
        string $command,
        string $name,
        string $task,
        ?string $forkedSessionId,
        ?string $parentSessionId = null,
    ): \Closure {
        $agent = self::rosterAgent($agentManager);
        $workingDirectory = $root !== '' ? $root : '.';
        $tags = [
            ...($forkedSessionId === null ? [] : ['fork', 'session:' . $forkedSessionId]),
            ...($parentSessionId === null || $parentSessionId === '' ? [] : [BackgroundSession::PARENT_TAG_PREFIX . $parentSessionId]),
            ...($agent->isolation === \SugarCraft\Code\Agents\Isolation::Worktree ? [BackgroundSession::WORKTREE_TAG] : []),
        ];
        $tags = $tags === [] ? null : $tags;

        return static function () use ($supervisor, $command, $name, $task, $agent, $workingDirectory, $tags, $forkedSessionId): PromiseInterface {
            $worktrees = null;
            $worktreeId = null;
            $worktree = null;
            try {
                if ($agent->isolation === \SugarCraft\Code\Agents\Isolation::Worktree) {
                    $worktrees = \SugarCraft\Code\Agents\WorktreeManager::new($workingDirectory);
                    $worktreeId = 'bg-' . bin2hex(random_bytes(6));
                    $worktree = $worktrees->createWorktree($worktreeId);
                }
                // The launch returns at once; the handshake is awaited by the supervisor's
                // loop (tick), so the TUI thread never blocks on the daemon's accept.
                $spawned = $supervisor->spawnSessionAsync(
                    name: $name,
                    agent: $agent,
                    task: $task,
                    workingDirectory: $worktree ?? $workingDirectory,
                    tags: $tags,
                    forkedSessionId: $forkedSessionId,
                    // Arm the daemon's ask relay with the same horizon the
                    // foreground modal gives a question: an unanswered ask
                    // becomes a decided refusal inside the window, so the
                    // run never hangs on a relay nobody consumed.
                    permissionAskTimeout: (float) \SugarCraft\Code\Backend\PendingAsk::EXPIRY_SECONDS,
                );
            } catch (\Throwable $e) {
                self::releaseWorktree($worktrees, $worktreeId);

                return \React\Promise\resolve(new BackgroundSessionSpawnedMsg($command, $name, null, $e->getMessage()));
            }

            return $spawned->then(
                static function (BackgroundSession $session) use ($worktrees, $worktreeId, $worktree, $command, $name): BackgroundSessionSpawnedMsg {
                    // Named only once the session exists: a spawn that failed
                    // leaves an unnamed, unused tree, released below.
                    if ($worktree !== null) {
                        try {
                            $worktrees?->markWorktreeNamed((string) $worktreeId);
                        } catch (\Throwable $e) {
                            return new BackgroundSessionSpawnedMsg($command, $name, $session->id, $e->getMessage(), worktree: $worktree);
                        }
                    }

                    return new BackgroundSessionSpawnedMsg($command, $name, $session->id, worktree: $worktree);
                },
                static function (\Throwable $e) use ($worktrees, $worktreeId, $command, $name): BackgroundSessionSpawnedMsg {
                    self::releaseWorktree($worktrees, $worktreeId);

                    return new BackgroundSessionSpawnedMsg($command, $name, null, $e->getMessage());
                },
            );
        };
    }

    /**
     * Release a worktree a failed spawn created, if nothing uses it. Reported on the
     * manager's notice seam, so a release failure is not raised here.
     */
    private static function releaseWorktree(?\SugarCraft\Code\Agents\WorktreeManager $worktrees, ?string $worktreeId): void
    {
        if ($worktrees === null || $worktreeId === null) {
            return;
        }
        try {
            $worktrees->releaseIfUnused($worktreeId);
        } catch (\Throwable) {
            // Already reported on the notice seam by the manager.
        }
    }

    /**
     * The thunk that stops $sessionId and resolves with its
     * {@see BackgroundSessionStoppedMsg} — never rejects, for the reason
     * {@see spawnThunk()} gives. The stop is driven by the supervisor's loop.
     *
     * @return \Closure(): PromiseInterface<BackgroundSessionStoppedMsg>
     */
    public static function stopThunk(?BackgroundSupervisor $supervisor, string $sessionId): \Closure
    {
        return static function () use ($supervisor, $sessionId): PromiseInterface {
            $name = $supervisor?->session($sessionId)?->name;
            if ($supervisor === null) {
                return \React\Promise\resolve(new BackgroundSessionStoppedMsg($sessionId, BackgroundStopOutcome::CouldNotStop, $name));
            }

            try {
                // An already-finished daemon is settled here, synchronously, and its
                // listener callbacks run inside this call: a throw from them is the
                // same refusal as a throw from the stop itself, so it is answered too.
                $pending = $supervisor->stopSessionAsync($sessionId);
            } catch (\Throwable $e) {
                return \React\Promise\resolve(new BackgroundSessionStoppedMsg($sessionId, BackgroundStopOutcome::CouldNotStop, $name, $e->getMessage()));
            }

            return $pending->then(
                static fn (BackgroundStopOutcome $outcome): BackgroundSessionStoppedMsg => new BackgroundSessionStoppedMsg($sessionId, $outcome, $name),
                static fn (\Throwable $e): BackgroundSessionStoppedMsg => new BackgroundSessionStoppedMsg(
                    $sessionId,
                    BackgroundStopOutcome::CouldNotStop,
                    $name,
                    $e->getMessage(),
                ),
            );
        };
    }

    /**
     * The session id `/bg stop <id>` names, or null when $argument is a task.
     *
     * @param string|null $startedBy know only what this conversation started
     */
    public static function stopTarget(BackgroundSupervisor $supervisor, string $argument, ?string $startedBy = null): ?string
    {
        if (preg_match('/^stop\s+(\S+)$/i', $argument, $m) !== 1) {
            return null;
        }

        $id = $m[1];
        $session = $supervisor->session($id);
        if (($session !== null && ($startedBy === null || $session->parentSessionId() === $startedBy)) || preg_match(BackgroundSupervisor::SESSION_ID_PATTERN, $id) === 1) {
            return $id;
        }

        return null;
    }

    /**
     * Usage for a bare `/bg stop`, listing what there is to stop.
     *
     * @param string|null $startedBy list only what this conversation started
     */
    public static function stopUsage(BackgroundSupervisor $supervisor, ?string $startedBy = null): string
    {
        $active = [];
        foreach ($supervisor->liveSessions() as $id => $session) {
            if ($startedBy !== null && $session->parentSessionId() !== $startedBy) {
                continue;
            }
            $active[] = "{$id} ('{$session->name}')";
        }

        return Lang::t('host.bg.stop_usage') . "\n"
            . ($active === []
                ? Lang::t('host.bg.none_active')
                : Lang::t('host.bg.active', ['sessions' => implode(', ', $active)]));
    }

    /**
     * The answer to a settled spawn. Not session-scoped: the user asked for it
     * out loud, so it belongs in whatever transcript is in front of them now.
     */
    public static function spawnedNotice(BackgroundSessionSpawnedMsg $msg): string
    {
        if ($msg->error !== null) {
            return Lang::t('host.bg.start_failed', ['name' => $msg->name, 'error' => $msg->error]);
        }

        $where = $msg->worktree === null ? '' : Lang::t('host.bg.worktree', ['path' => $msg->worktree]);

        return Lang::t($msg->command === '/fork' ? 'host.bg.forked' : 'host.bg.backgrounded', [
            'id' => $msg->sessionId,
            'name' => $msg->name,
        ]) . $where;
    }

    /** The answer to a settled `/bg stop`. */
    public static function stopNotice(BackgroundSessionStoppedMsg $msg): string
    {
        $label = $msg->name === null ? $msg->sessionId : "{$msg->sessionId} ('{$msg->name}')";

        return match ($msg->outcome) {
            BackgroundStopOutcome::UnknownSession
                => Lang::t('host.bg.stop.unknown', ['id' => $msg->sessionId]),
            BackgroundStopOutcome::AlreadyFinished
                => Lang::t('host.bg.stop.already_finished', ['session' => $label]),
            BackgroundStopOutcome::StoppedViaIpc
                => Lang::t('host.bg.stop.stopped', ['session' => $label]),
            BackgroundStopOutcome::StoppedViaSignal
                => Lang::t('host.bg.stop.signalled', ['session' => $label]),
            BackgroundStopOutcome::CouldNotStop
                => $msg->error !== null
                    ? Lang::t('host.bg.stop.failed', ['session' => $label, 'error' => $msg->error])
                    : Lang::t('host.bg.stop.unreachable', ['session' => $label]),
        };
    }

    /**
     * A one-line, control-character-free session name derived from the task:
     * the task is typed by the user and can carry pasted escape sequences or
     * newlines, and the name lands in a status list one row per session.
     */
    public static function sessionName(string $task): string
    {
        $name = TitleService::sanitizeTitle($task);

        return $name === '' ? Lang::t('host.bg.default_name') : $name;
    }

    /**
     * Whether a settled spawn FAILED (ISS-097). The verdict, not the text:
     * `start_failed` and the two success wordings all come out of
     * {@see self::spawnedNotice()}, and the renderer paints rows by the flag
     * they carry, never by what they say.
     */
    public static function isSpawnFailure(BackgroundSessionSpawnedMsg $msg): bool
    {
        return $msg->error !== null;
    }

    /**
     * Whether a settled stop did NOT achieve its aim (ISS-097). A session
     * that had already finished is not a failure — nothing needed stopping —
     * and the two Stopped arms succeeded by definition.
     */
    public static function isStopFailure(BackgroundSessionStoppedMsg $msg): bool
    {
        return match ($msg->outcome) {
            BackgroundStopOutcome::UnknownSession, BackgroundStopOutcome::CouldNotStop => true,
            BackgroundStopOutcome::AlreadyFinished,
            BackgroundStopOutcome::StoppedViaIpc,
            BackgroundStopOutcome::StoppedViaSignal => false,
        };
    }

    /**
     * The row a settled spawn lands as on a headless driver, verdict carried
     * (ISS-097); null when the value is not this command's answer.
     */
    public static function spawnRow(mixed $msg): ?Message
    {
        if (!$msg instanceof BackgroundSessionSpawnedMsg) {
            return null;
        }

        return Message::assistant(self::spawnedNotice($msg))->withUiOnly()->withError(self::isSpawnFailure($msg));
    }

    /** The row a settled `/bg stop` lands as on a headless driver (ISS-097). */
    public static function stopRow(mixed $msg): ?Message
    {
        if (!$msg instanceof BackgroundSessionStoppedMsg) {
            return null;
        }

        return Message::assistant(self::stopNotice($msg))->withUiOnly()->withError(self::isStopFailure($msg));
    }

    /**
     * The agent a background session runs as: a registered "default", then
     * the first NATIVE roster entry, then a synthesised stand-in — the chain
     * {@see spawnThunk()} documented, lifted out of it (AUT-1) so
     * {@see \SugarCraft\Code\Background\ScheduleSpawner::closure()} shares ONE
     * copy rather than a second drift family.
     */
    public static function rosterAgent(?AgentManager $agentManager): Agent
    {
        return $agentManager?->get('default')
            ?? self::firstNativeAgent($agentManager)
            ?? self::defaultAgent();
    }

    /**
     * The first NATIVE roster entry (ISS-087).
     *
     * Bootstrap's agentRoster inserts foreign imports BEFORE the built-ins,
     * and PHP keeps the first-inserted position when a name overwrites, so a
     * positional read of {@see AgentManager::all()} could hand the default
     * background session to any file in the user's `~/.claude/agents/`. A
     * fallback agent must be OURS: the built-in tier the launch registered,
     * never an import whose model and isolation nobody chose for this role.
     */
    private static function firstNativeAgent(?AgentManager $agentManager): ?Agent
    {
        if ($agentManager === null) {
            return null;
        }

        foreach ($agentManager->all() as $agent) {
            if ($agent->source === SkillSource::Native) {
                return $agent;
            }
        }

        return null;
    }

    /**
     * The stand-in agent a background session runs as when no agent manager is
     * wired. Named "default" so a later, real registration replaces it.
     */
    public static function defaultAgent(): Agent
    {
        return new Agent(
            name: 'default',
            description: 'Background session agent',
            prompt: '',
            model: 'unknown',
            provider: 'unknown',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
        );
    }
}
