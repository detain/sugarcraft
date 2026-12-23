<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\WorkflowDaemonRuns;

/**
 * Hands a claimed plan run to the session daemon — the one spawn both the
 * `Workflow` tool's background path and `/workflow resume <runId>` use, so the
 * delegation the daemon reads ({@see \SugarCraft\Code\Background\BackgroundSessionRunner})
 * has a single writer.
 *
 * What travels: the run id (the plan and context are already stored beside
 * the record, or staged as a {@see WorkflowResumeRequest}; plan bytes never
 * ride the world-readable argv), the budget, the delegating session's
 * permission mode (the daemon clamps to it,
 * {@see \SugarCraft\Code\Background\DelegatedPermissionGate}) and tool lists
 * ({@see \SugarCraft\Code\Agents\DelegatedGrant}), the scope, and
 * the user workflows directory the record lives under, so the daemon resumes
 * the very record the caller claimed. The tags name the run
 * (`workflow-run:<id>`), its progress journal (`workflow-journal:<path>`) and
 * the conversation it reports to.
 *
 * NO WALL-CLOCK BOUND ON THE SESSION. Each stage agent is already held to its
 * stage's `config.timeout`; a whole-run bound of "timeout × stages" killed
 * legitimate runs whose loops, fan-out waves or `uses:` ran more agents than
 * stages, and a resume restarted it from zero. The run is bounded per agent,
 * never per run — consistent with agents carrying no default timeout.
 *
 * The spawn itself is a seam (`$spawner`, the supervisor's `spawnSession()`
 * by default), so a test can assert the delegation without forking a daemon.
 */
final class WorkflowBackgroundLaunch
{
    /**
     * @param (\Closure(array<string, mixed>): BackgroundSession)|null $spawner receives spawnSession()'s named arguments
     */
    public function __construct(
        private readonly BackgroundSupervisor $supervisor,
        private readonly string $workingDirectory = '',
        private readonly ?\Closure $spawner = null,
    ) {
    }

    /**
     * Why plan run $runId cannot be handed to the daemon for a resume now,
     * or null when it can: an id that is not a plan run's, a run with no
     * stored plan under $recordDirectory, or one some process — a daemon
     * session or a foreground driver — is executing already.
     */
    public function resumeRefusal(string $recordDirectory, string $runId): ?string
    {
        if (!WorkflowRunId::isValid($runId)) {
            return sprintf("'%s' is not a Workflow-tool run ID (they read plan-<8 hex>-<n>); nothing was dispatched", WorkflowRunId::printable($runId));
        }
        if (WorkflowRunNumbers::in($recordDirectory)->wasPruned($runId)) {
            return WorkflowRunRetention::prunedMessage($runId);
        }
        if (!is_file(rtrim($recordDirectory, '/') . '/' . $runId . '.plan')) {
            return sprintf("no Workflow-tool run found with ID '%s' (no stored plan under %s); nothing was dispatched", $runId, $recordDirectory);
        }
        $daemon = (new WorkflowDaemonRuns($this->supervisor))->liveFor($runId);
        if ($daemon !== null) {
            return sprintf(
                "Workflow '%s' is already running in the background as session %s; stop it first (Subagents cancel, or /workflow pause %s), then resume",
                $runId,
                $daemon->sessionId,
                $runId,
            );
        }
        // One asked for a moment ago has neither a session nor the lease yet.
        $tag = WorkflowRunProjection::RUN_TAG_PREFIX . $runId;
        $starting = $this->supervisor->startingWithTag($tag);
        if ($starting !== null) {
            return sprintf("Workflow '%s' is being resumed in the background already, as session %s", $runId, $starting);
        }
        if ($this->supervisor->expectsTag($tag)) {
            return sprintf("Workflow '%s' is being resumed in the background already", $runId);
        }
        // This process counts too: a run it drives in the foreground has
        // the lease, and a daemon handed the same run would only be refused.
        $holder = WorkflowRunLease::liveHolder($recordDirectory, $runId, true);
        if ($holder !== null) {
            return $holder === (int) getmypid()
                ? sprintf("Workflow '%s' is already running in this session; let it finish, or pause it, then resume", $runId)
                : sprintf("Workflow '%s' is running in another process (pid %d); nothing was dispatched", $runId, $holder);
        }

        return null;
    }

    /**
     * Accept a background resume of $runId: refused as {@see resumeRefusal()}
     * says, else the run is marked as used just now. Nothing else says so
     * until the daemon has started and taken the run's lease, and a prune in
     * that time would delete an old run from under it.
     *
     * @return ?string why it is refused, or null when it is accepted
     */
    public function acceptResume(string $recordDirectory, string $runId): ?string
    {
        $refusal = $this->resumeRefusal($recordDirectory, $runId);
        if ($refusal !== null) {
            return $refusal;
        }
        try {
            // Held for the moment, so that a prune is over or has not begun.
            WorkflowRunLease::acquire($recordDirectory, $runId);
        } catch (WorkflowNotRunningException $e) {
            return $e->getMessage();
        }
        try {
            $plan = rtrim($recordDirectory, '/') . '/' . $runId . '.plan';
            clearstatcache(true, $plan);
            if (!is_file($plan)) {
                return WorkflowRunRetention::prunedMessage($runId);
            }
            @touch($plan);

            return null;
        } finally {
            WorkflowRunLease::release($recordDirectory, $runId);
        }
    }

    /**
     * Spawn the daemon session that executes (or resumes) claimed run $runId.
     *
     * @throws \Throwable when the daemon cannot be started
     */
    public function launch(
        string $runId,
        string $label,
        EngineBackend $engine,
        string $workflowsPath,
        string $recordDirectory,
        ?int $budget = null,
        ?string $resumeToken = null,
    ): BackgroundSession {
        $arguments = $this->arguments($runId, $label, $engine, $workflowsPath, $recordDirectory, $budget, $resumeToken);
        $spawner = $this->spawner ?? fn (array $named): BackgroundSession => $this->supervisor->spawnSession(...$named);

        return $spawner($arguments);
    }

    /**
     * The named arguments of the spawn {@see launch()} makes — for a caller
     * on the event loop that starts it with `spawnSessionAsync()` instead.
     * $resumeToken names the {@see WorkflowResumeRequest} this daemon, and
     * only this daemon, takes.
     *
     * @return array<string, mixed>
     */
    public function arguments(
        string $runId,
        string $label,
        EngineBackend $engine,
        string $workflowsPath,
        string $recordDirectory,
        ?int $budget = null,
        ?string $resumeToken = null,
    ): array {
        $task = 'Run the stored workflow plan identified by resume id ' . $runId . ' to completion and report its result.';
        $sessionId = $engine->sessionId();

        return [
            'name' => 'workflow: ' . $label,
            'agent' => new Agent(
                name: 'workflow',
                description: 'Background workflow run ' . $runId,
                prompt: $task,
                model: $engine->model(),
                // The configured name, not the type: the daemon resolves its
                // backend from this, and a type names a different entry.
                provider: $engine->providerName(),
                tools: [],
                skillNames: [],
                hooks: [],
                isActive: true,
            ),
            'task' => $task,
            'workingDirectory' => $this->workingDirectory !== '' ? $this->workingDirectory : (getcwd() ?: '.'),
            'timeoutSeconds' => null,
            'tags' => array_values(array_filter([
                WorkflowRunProjection::WORKFLOW_TAG,
                WorkflowRunProjection::RUN_TAG_PREFIX . $runId,
                WorkflowRunProjection::JOURNAL_TAG_PREFIX . WorkflowProgressJournal::pathFor($recordDirectory, $runId),
                $sessionId === null ? null : BackgroundSession::PARENT_TAG_PREFIX . $sessionId,
            ], static fn (?string $tag): bool => $tag !== null)),
            'delegation' => array_filter([
                'kind' => 'workflow',
                'workflowRun' => $runId,
                'resumeToken' => $resumeToken ?? '',
                'workflowsPath' => $workflowsPath,
                'budget' => $budget === null ? '' : (string) $budget,
                'permissionMode' => $engine->permissionGate()?->mode()->value ?? '',
                'grant' => \SugarCraft\Code\Agents\DelegatedGrant::pack($engine),
                'scope' => $sessionId ?? '',
            ], static fn (string $value): bool => $value !== ''),
            // Arm the daemon's ask relay with the same horizon the
            // foreground modal gives a question: a stage that asks is put
            // to the human instead of being refused by the headless
            // approver, and a question nobody answers is a decided refusal
            // within the promised window — never a daemon hanging on a
            // relay nobody consumes.
            'permissionAskTimeout' => (float) \SugarCraft\Code\Backend\PendingAsk::EXPIRY_SECONDS,
        ];
    }
}
