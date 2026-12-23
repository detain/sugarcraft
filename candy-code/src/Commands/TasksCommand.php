<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\AnimatedCells;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\HostCommand;
use SugarCraft\Code\Lang;

/**
 * `/tasks`: the work this session has running in the background, in one list.
 *
 * Four kinds are listed: background shells (the registry's rows this session
 * can see), background sessions (the supervisor's live ones), workflow runs
 * the daemon executes for this session (with the stage in flight and its
 * agent counts, from the progress the live projection folded) and sub-agent
 * runs (the live agent registry, scoped to this session). Each row carries
 * its state and elapsed time, so a forgotten job is never a mystery. A
 * session or workflow run that has ended — timed out above all — but is not
 * yet folded away is listed as ended with its final status, never as
 * running.
 *
 *   /tasks                  the list
 *   /tasks tail <shell-id>  the last lines a shell has written
 *   /tasks stop <shell-id>  stop a shell, through the same door as /shells stop
 *
 * Shells are the only kind with a tail and a stop here: a session is stopped
 * with its own command, a workflow run with `/workflow pause <runId>`, and a
 * sub-agent run is cancelled from its own view.
 */
final class TasksCommand implements HostCommand
{
    /** @param ?AgentLiveRegistry $agents the session's live sub-agent registry, if wired */
    public function __construct(private readonly ?AgentLiveRegistry $agents = null)
    {
    }

    /** Verbs that only read; `stop` touches a live child and so is a write. */
    public const READ_VERBS = ['list', 'tail'];

    /** The groups, in the order `/tasks` and its pane print them. */
    public const KINDS = ['shells', 'sessions', 'workflows', 'agents'];

    /** Lines of shell output `tail` shows. */
    private const TAIL_LINES = 20;

    /** Whether `/tasks <verb>` only reads, for the read-only session gate. */
    public static function isReadOnlyVerb(string $verb): bool
    {
        return \in_array(\strtolower($verb), self::READ_VERBS, true);
    }

    public function run(CommandContext $context, string $text): CommandResult
    {
        $words = CommandText::tokens($text);
        $verb = \strtolower($words[1] ?? 'list');
        $owner = $context->sessionId;
        $registry = $context->workspace?->service(BackgroundShellRegistry::class);

        return match ($verb) {
            'list' => CommandResult::reply($text, $this->listing($context, $registry instanceof BackgroundShellRegistry ? $registry : null, $owner)),
            'tail' => $this->tail($text, $registry, $words, $owner),
            'stop' => $this->stop($text, $registry, $words, $owner),
            default => CommandResult::errorReply($text, Lang::t('host.shells.usage')),
        };
    }

    private function listing(CommandContext $context, ?BackgroundShellRegistry $registry, ?string $owner): string
    {
        $groups = self::groups($registry, $context->backgroundSupervisor, $this->agents, $owner, \microtime(true), $context->onlyOwn());

        $sections = [];
        foreach (self::KINDS as $kind) {
            if ($groups[$kind] === []) {
                continue;
            }
            $sections[] = self::heading($kind);
            $sections = [...$sections, ...$groups[$kind]];
        }

        return $sections === [] ? Lang::t('host.tasks.none') : implode("\n", $sections);
    }

    /**
     * The three kinds of background work, as formatted rows, grouped by kind.
     *
     * This is the one assembly both surfaces read: `/tasks` prints the groups
     * under their headings, and the `/tasks` sidebar pane
     * ({@see \SugarCraft\Code\Tui\Components\TasksPane}) paints the same rows,
     * so the two cannot disagree about what is running. Pure read: nothing is
     * started, stopped or written.
     *
     * @param ?BackgroundShellRegistry $registry the shell registry, if the session has one
     * @param ?BackgroundSupervisor $supervisor the background supervisor, if wired
     * @param ?AgentLiveRegistry $agents the session's live sub-agent registry, if wired
     * @param ?string $owner the session whose shells and agent runs are listed
     * @param float $now the time session and agent ages are measured against
     * @param bool $onlyOwn leave out the sessions and workflow runs $owner did not start
     * @return array{shells: list<string>, sessions: list<string>, workflows: list<string>, agents: list<string>}
     */
    public static function groups(
        ?BackgroundShellRegistry $registry,
        ?BackgroundSupervisor $supervisor,
        ?AgentLiveRegistry $agents,
        ?string $owner,
        float $now,
        bool $onlyOwn = false,
    ): array {
        $shells = [];
        if ($registry !== null) {
            foreach ($registry->ownedBy($owner) as $id) {
                $row = $registry->status($id, $owner);
                if ($row === null || (string) $row['state'] !== 'running') {
                    continue;
                }
                $shells[] = Lang::t('host.tasks.shell_row', [
                    'id' => (string) $row['id'],
                    'label' => Chat::reportField((string) $row['label']),
                    'age' => AnimatedCells::age((float) ($row['ageSeconds'] ?? 0), self::age(...)),
                ]);
            }
        }

        $sessions = [];
        $workflows = [];
        $workflowSessions = [];
        if ($supervisor !== null) {
            $progress = $agents === null ? [] : WorkflowRunProjection::of($agents)->progress();
            foreach ($supervisor->activeSessions() as $id => $session) {
                if ($onlyOwn && $session->parentSessionId() !== $owner) {
                    continue;
                }
                $ended = $session->isSettled() ? Lang::t('host.tasks.ended_state', ['status' => $session->status->value]) : null;
                $runId = WorkflowRunProjection::workflowRunId($session);
                if ($runId !== null) {
                    $workflowSessions[(string) $id] = true;
                    $summary = isset($progress[$id]) ? \SugarCraft\Code\Tui\WorkflowChip::progressText($progress[$id]['progress']) : '';
                    $workflows[] = Lang::t('host.tasks.workflow_row', [
                        'id' => $runId,
                        'name' => Chat::reportField(preg_replace('/^workflow:\s*/', '', $session->name) ?? $session->name),
                        'progress' => $ended ?? ($summary === '' ? Lang::t('host.tasks.workflow_starting') : Chat::reportField($summary)),
                        'session' => (string) $id,
                        'age' => self::sessionAge($session, $now),
                    ]);
                    continue;
                }
                $sessions[] = Lang::t('host.tasks.session_row', [
                    'id' => (string) $id,
                    'name' => Chat::reportField($session->name),
                    'state' => $ended ?? $session->status->value,
                    'age' => self::sessionAge($session, $now),
                ]);
            }
        }

        $runs = [];
        if ($agents !== null) {
            foreach ($agents->forSession($owner) as $state) {
                if ($state->status !== AgentLiveState::STATUS_RUNNING && $state->status !== AgentLiveState::STATUS_QUEUED) {
                    continue;
                }
                // A workflow run's own live row is listed under its group.
                if (isset($workflowSessions[$state->id])) {
                    continue;
                }
                $runs[] = Lang::t('host.tasks.agent_row', [
                    'id' => $state->id,
                    'name' => Chat::reportField($state->name),
                    'state' => $state->status,
                    'age' => match (true) {
                        $state->startedAt === null => self::age(0),
                        $state->isGoing() => AnimatedCells::age(max(0.0, $now - $state->startedAt), self::age(...)),
                        default => self::age(max(0.0, $now - $state->startedAt)),
                    },
                ]);
            }
        }

        return ['shells' => $shells, 'sessions' => $sessions, 'workflows' => $workflows, 'agents' => $runs];
    }

    /** @param list<string> $words */
    private function tail(string $text, ?BackgroundShellRegistry $registry, array $words, ?string $owner): CommandResult
    {
        $id = $words[2] ?? '';
        if ($id === '' || $registry === null) {
            return CommandResult::errorReply($text, Lang::t('host.shells.usage'));
        }
        $read = $registry->read($id, 0, null, $owner);
        if (($read['ok'] ?? false) !== true) {
            return CommandResult::errorReply($text, Lang::t('host.shells.unknown', ['id' => $id]));
        }
        $output = \rtrim((string) ($read['stdout'] ?? '') . (string) ($read['stderr'] ?? ''));
        if ($output === '') {
            return CommandResult::reply($text, Lang::t('host.tasks.tail_empty', ['id' => $id]));
        }
        $lines = \explode("\n", $output);

        return CommandResult::reply($text, Chat::reportField(\implode("\n", \array_slice($lines, -self::TAIL_LINES))));
    }

    /** @param list<string> $words */
    private function stop(string $text, ?BackgroundShellRegistry $registry, array $words, ?string $owner): CommandResult
    {
        $id = $words[2] ?? '';
        if ($id === '' || $registry === null) {
            return CommandResult::errorReply($text, Lang::t('host.shells.usage'));
        }
        $result = $registry->stop($id, $owner);
        if (($result['found'] ?? false) !== true) {
            return CommandResult::errorReply($text, Lang::t('host.shells.unknown', ['id' => $id]));
        }
        $exit = $result['exitCode'] === null ? '?' : (string) (int) $result['exitCode'];
        if (($result['wasRunning'] ?? false) !== true) {
            return CommandResult::reply($text, Lang::t('host.shells.already_finished', ['id' => $id, 'exit' => $exit]));
        }
        if (($result['confirmed'] ?? false) !== true) {
            return CommandResult::errorReply($text, Lang::t('host.shells.stop_unconfirmed', ['id' => $id, 'exit' => $exit]));
        }

        return CommandResult::reply($text, Lang::t('host.shells.stopped', ['id' => $id, 'exit' => $exit]));
    }

    /** How long $session has run: counting on in the pane while it works, fixed once it settled or stalled. */
    private static function sessionAge(BackgroundSession $session, float $now): string
    {
        return $session->isSettled() || $session->status === BackgroundSessionStatus::Stalled
            ? BackgroundSession::elapsedText($session->elapsedSeconds($now))
            : AnimatedCells::age($session->elapsedSeconds($now), static fn (float $seconds): string => BackgroundSession::elapsedText((int) $seconds));
    }

    /**
     * Literal keys rather than a built key: the lang parity scan only sees
     * literal `Lang::t()` arguments, so a concatenated prefix looks missing.
     */
    public static function heading(string $kind): string
    {
        return match ($kind) {
            'shells' => Lang::t('host.tasks.shells_heading'),
            'sessions' => Lang::t('host.tasks.sessions_heading'),
            'workflows' => Lang::t('host.tasks.workflows_heading'),
            default => Lang::t('host.tasks.agents_heading'),
        };
    }

    private static function age(float $seconds): string
    {
        $seconds = (int) $seconds;
        if ($seconds < 60) {
            return $seconds . 's';
        }

        return \intdiv($seconds, 60) . 'm' . ($seconds % 60) . 's';
    }
}
