<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\SessionHost;

use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatReply;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Host\QueuedSubmission;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionTurnRules;
use SugarCraft\Code\Host\SpendLedger;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Host\TurnTicket;

use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\Live\SessionMailbox;
use SugarCraft\Code\Agents\PrimaryAgent;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Backend\CacheHealthWatch;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\InteractiveTurn;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Backend\PendingClientCall;
use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Backend\SummarisesWithCache;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\App\BackendToolEventsMsg;
use SugarCraft\Code\App\BangShellResultMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\CommandParser;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\McpPromptCommands;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Context\Compaction\HistoryFingerprint;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Context\IdleCompactionPolicy;
use SugarCraft\Code\Context\KeepWarmPolicy;
use SugarCraft\Code\Diagnostics\NoticeSink;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Goal\GoalJudge;
use SugarCraft\Code\Goal\GoalLoop;
use SugarCraft\Code\Goal\GoalState;
use SugarCraft\Code\App\GoalJudgedMsg;
use SugarCraft\Code\App\MemoryConsolidatedMsg;
use SugarCraft\Code\App\DreamPassCompletedMsg;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Observability\EventSink;
use SugarCraft\Code\Observability\EventSinkFactory;
use SugarCraft\Code\Observability\NullEventSink;
use SugarCraft\Code\App\HistoryCompactedMsg;
use SugarCraft\Code\App\PromptSuggestionMsg;
use SugarCraft\Code\Host\SessionHost\SessionLandings;
use SugarCraft\Code\Host\SessionHost\SessionClientTools;
use SugarCraft\Code\Host\SessionHost\SessionIdleCompaction;
use SugarCraft\Code\Host\SessionHost\SessionCommands;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandEffect;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\ClientTools\ClientToolRegistry;
use SugarCraft\Code\Host\ClientTools\ClientToolSpec;
use SugarCraft\Code\Host\ContextSources;
use SugarCraft\Code\Lang;
use SugarCraft\Code\MCP\McpClient;
use SugarCraft\Code\Memory\AutoMemoryConsolidator;
use SugarCraft\Code\Memory\DreamPass;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionLock;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Util\TokenTracker;
use SugarCraft\Code\Workspace\AutoCommittedMsg;
use SugarCraft\Core\Util\Sanitize;

/**
 * Part of the CWPD-14 split of SessionHost.php (lane G4-H, OD-30 guard-first).
 *
 * The methods below were MOVED byte-verbatim into a composition trait: Serve/
 * SessionHost compile them in, so every self:: call, private-const read and
 * property touch resolves exactly where it did before the split. Behavior is
 * byte-identical; the structural census in tests/Host/SessionHostSurfaceCensusTest
 * pins that. The docblocks carried below are prose history notes, kept verbatim.
 */
trait SessionAdmission
{

    // ── admission ──────────────────────────────────────────────────────

    /**
     * Hold $entry behind the running turn and say so on the wire, in one step:
     * the queue id is minted HERE, with the `turn.queued` frame that carries it.
     *
     * WHY THE HOST MINTS IT, AND NOT THE FEED. `turn.queued` was a protocol
     * feed's own bookkeeping, so only the doors that went through it —
     * `session.send`, `command.exec` — ever announced, and a prompt the
     * terminal queued behind its own turn reached no client at all: every
     * QueueStrip stayed empty while the host held rows, and a mid-turn
     * joiner's snapshot reported `queue: []` (ccweb-parity-002). The admission
     * that knows a prompt was queued is the thing that must say so; every door
     * — keyboard, RPC, background relay — comes through here, so each announces
     * exactly once and a feed's map is derived from the frames it hears.
     *
     * @return string the queue id a client names it by (`session.dequeue`)
     */
    private function admitToQueue(QueuedSubmission $entry): string
    {
        $entry = $entry->withQueueId('q' . ++$this->nextQueueId);
        $this->queue[] = $entry;
        $this->announce(SessionEvent::new(
            SessionEvent::TURN_QUEUED,
            [
                'queueId' => (string) $entry->queueId,
                'text' => $entry->text,
                'position' => \count($this->queue),
            ],
            $this->sessionId,
            $this->turnId(),
        ));

        return (string) $entry->queueId;
    }

    /**
     * Say that $steerId was handed to the running turn. The frame rides ahead
     * of the follow-up hold, which is the order the protocol feed emitted them
     * in while it owned this pair.
     */
    private function announceSteer(string $steerId): void
    {
        $this->announce(SessionEvent::new(
            SessionEvent::TURN_STEERED,
            \array_filter(
                ['turnId' => $this->turnId(), 'steerId' => $steerId],
                static fn (mixed $value): bool => $value !== null,
            ),
            $this->sessionId,
            $this->turnId(),
        ));
    }

    private function admitWhileBusy(string $text, SubmitOptions $options): TurnTicket
    {
        $turns = $this->turns();

        $route = $turns->midTurnRoute(
            $text,
            $this->isWorkflowControl($text),
            $options,
            str_starts_with($text, '/') && $turns->resolveCustomCommand($text, $this->customCommands) !== null,
        );
        switch ($route) {
            case TurnController::ROUTE_WORKFLOW_CONTROL:
                // `/workflow pause|status|view` inside the run they control (audit
                // WF-4): run, and leave the run holding the session.
                return $this->command($text, $options->approval, $options->authorizationId) ?? TurnTicket::refused($turns->hostCommandNotice($text));

            case TurnController::ROUTE_SIDE_QUESTION:
                // `/btw` (roadmap 5.14b): answered beside the running turn,
                // never queued behind it and never in the model's history.
            case TurnController::ROUTE_RUN_COMMAND:
                // A view-only built-in (MidTurnPolicy::Run) the same way.
                return $this->command($text, $options->approval, $options->authorizationId) ?? TurnTicket::refused($turns->hostCommandNotice($text));

            case TurnController::ROUTE_QUEUE_COMMAND:
                // `/compact`, `/model`, a command file (a prompt): held like a
                // follow-up and run by the settle's release, at idle.
                $queueId = $this->admitToQueue(QueuedSubmission::of($text, $options));

                return TurnTicket::queued(\count($this->queue), $queueId);

            case TurnController::ROUTE_QUIT:
            case TurnController::ROUTE_REFUSE_COMMAND:
                return TurnTicket::refused($this->unknownCommand($text)?->notSentNotice() ?? $turns->hostCommandNotice($text));

            case TurnController::ROUTE_INTERRUPT:
                // The TUI's interrupt, soft: a steer that skips the running
                // step's unstarted calls. Nothing running is cancelled and no
                // row is rewritten. Images and documents cannot ride the steer
                // lane (it is text), so they wait on the queued entry below and
                // go out at the settle — never dropped, never a reason to
                // cancel the work in flight.
                // no break
            case TurnController::ROUTE_STEER:
                $entry = QueuedSubmission::of($text, $options);
                $turn = $this->turn;
                // A workflow run that holds the session reads none: it is a follow-up.
                // Nor does a turn that runs under another person's permissions.
                $steerId = $this->workspace->backend instanceof InteractiveTurn && !$this->workflowTurn
                    && $this->access->mayJoin($turn, $options->authorizationId)
                    ? $turn?->steer($this->said($text, $options->authorizationId), $route === TurnController::ROUTE_INTERRUPT, $options->notice)
                    : null;
                // NEVER LOST, as in the TUI: a steer is also held as a
                // follow-up, and the settle drops it if the turn read it (by
                // its receipt) — or, when attachments came with it, sends
                // only those.
                if ($steerId === null || $turn === null) {
                    $queueId = $this->admitToQueue($entry);

                    return TurnTicket::queued(\count($this->queue), $queueId);
                }
                $this->announceSteer($steerId);
                $queueId = $this->admitToQueue($entry->withSteer($turn, $steerId));

                return TurnTicket::steered($this->turnId(), $steerId, \count($this->queue), $queueId);

            default:
                $queueId = $this->admitToQueue(QueuedSubmission::of($text, $options));

                return TurnTicket::queued(\count($this->queue), $queueId);
        }
    }

    private function admit(string $text, SubmitOptions $options): TurnTicket
    {
        // Again here: the text may have waited in the queue.
        $unnamed = $this->unnamed($options->authorizationId, $options->approval);
        if ($unnamed !== null) {
            return TurnTicket::refused($unnamed);
        }
        $turns = $this->turns();
        $this->sends->arrive($options->idempotencyKey);

        // `!cmd` (roadmap 5.14g): the user's own shell command, run here as the
        // TUI runs it. It calls no model, so it needs no backend.
        $bang = BangShell::commandOf($text);
        if ($bang !== null) {
            return $this->runBang($bang, $options);
        }

        // FILE-BASED COMMANDS FIRST, ahead of the built-ins: a project
        // `compact.md` replaces `/compact`, and a command file IS a prompt, so
        // everything below applies to its expansion.
        $command = $turns->resolveCustomCommand($text, $this->customCommands);
        if ($command !== null) {
            $unlisted = $this->access->commandRefusal($options->authorizationId, $command[0]->name);
            if ($unlisted !== null) {
                return TurnTicket::refused($turns->bangRefusedNotice($text, $unlisted));
            }
            if ($this->workspace->backend === null) {
                return TurnTicket::refused($turns->noBackendNotice());
            }
            // Fetching the body of an MCP prompt calls its server, here or in
            // the fork below.
            $fetch = McpPromptCommands::call(...$command);
            $refused = $fetch === null ? null : $this->chatJudge($options->approval, $options->modeCeiling, $options->authorizationId)?->refusal($fetch);
            if ($refused !== null) {
                return TurnTicket::refused($turns->bangRefusedNotice($text, $refused));
            }
            // The serve path carries the same user-tier opt-in
            // lists the TUI forwards — an empty pair here would deny-all a
            // bundle the owner explicitly trusted in their own config.
            if ($turns->customCommandMustFork(
                $text,
                $this->customCommands,
                null,
                $this->workspace->projectCommandsTrusted,
                $this->workspace->trustedBundleCommands,
                $this->workspace->mcpPromptShell,
            )) {
                return $this->parkExpansion($text, $command, $options);
            }

            // C-MCP-2.a: the fetched-body leg Chat's expandCustomCommand runs,
            // for the no-fork shape of serve this branch takes. An MCP prompt
            // whose fetch fails expands to nothing and rides the existing
            // empty-expansion refusal below — it is never sent half-guessed.
            [$spec, $arguments] = $command;
            if (McpPromptCommands::isMcpPrompt($spec)) {
                $materialized = McpPromptCommands::materialize($spec, $arguments, $this->mcpProvider);
                if ($materialized === null) {
                    return $this->admitExpanded($text, '', $options);
                }
                $spec = $materialized;
            }

            return $this->admitExpanded(
                $text,
                $turns->expandCustomCommand($spec, $arguments, $this->directive($spec, $this->chatJudge($options->approval, $options->modeCeiling, $options->authorizationId))),
                $options,
                $spec,
            );
        }

        // A built-in runs through its `Host\Commands` body, as in the TUI.
        $ran = $this->command($text, $options->approval, $options->authorizationId);
        if ($ran !== null) {
            return $ran;
        }

        // A `/word` that names nothing is refused, as it is there. Text the
        // program wrote itself is no typing slip.
        $unknown = $options->notice ? null : $this->unknownCommand($text);
        if ($unknown !== null) {
            return TurnTicket::refused($unknown->notSentNotice());
        }

        if ($this->workspace->backend === null) {
            return TurnTicket::refused($turns->noBackendNotice());
        }

        // C-WEB-2.b: the VIS-5 rewrite on the served route too. A typed
        // `/name args` whose name a user-invocable skill claims is the same
        // request as the `$name args` mention spelling, and the shared gate
        // that answers it in the TUI is
        // {@see \SugarCraft\Code\Skills\SkillSlashInvocation::draft()}. The
        // precedence matches `Chat::submit()`: the file-command and built-in
        // branches above passed on the name, so a command-claimed name is
        // never rewritten here. The rewrite rides only user-typed text — a
        // send that declines mention resolution is by definition not that,
        // and the rewritten `$name` attaches through exactly that channel —
        // and the typed draft survives as the rewind draft, as in the TUI.
        $draft = $text;
        $skilled = $options->resolveMentions
            ? \SugarCraft\Code\Skills\SkillSlashInvocation::draft($text, $this->workspace->skills)
            : null;
        if ($skilled !== null) {
            $text = $skilled;
        }

        return $this->admitPrompt($text, $options->resolveMentions, $draft, attachments: $options->attachments, modeCeiling: $options->modeCeiling, notice: $options->notice, approval: $options->approval, authorizationId: $options->authorizationId);
    }

    /**
     * A command file's expansion, judged as the TUI judges it: an expansion
     * that produced nothing is refused, not sent, and its mentions are never
     * read (audit 15b-15) — the body is repository-authored, with its own `@`
     * form a trust tier may just have refused. The `/rewind` draft is the line
     * as typed.
     *
     * C-EXT-2.e: $spec is the command file's own spec (null for an expansion
     * no spec stands behind, like the MCP fetch-refusal leg). Beside it this
     * route applies the same two judgements Chat::submit() applies to a
     * command it expands: a `subtask:`/`agent:` command rides out wrapped in
     * {@see TurnController::wrapCommandDelegation()}'s delegation directive,
     * and a `model:` command pins exactly this one turn through
     * {@see TurnController::commandTurnModel()} — the pin is threaded to
     * {@see dispatch()}'s backend, never stored on the session, so the next
     * turn answers on the session's model by construction. $options are the
     * submission's own: the turn keeps its mode ceiling and whose text it is.
     */
    private function admitExpanded(string $typed, ?string $expanded, SubmitOptions $options, ?CommandSpec $spec = null): TurnTicket
    {
        $expanded = trim((string) $expanded);
        if ($expanded === '') {
            return TurnTicket::refused($this->turns()->emptyCustomCommandNotice($typed));
        }

        $oneTurnModel = null;
        $commandModelNotice = null;
        if ($spec !== null) {
            $expanded = $this->turns()->wrapCommandDelegation($expanded, $spec);
            $engine = $this->backend();
            $decided = $this->turns()->commandTurnModel($spec, $engine instanceof EngineBackend ? $engine : null);
            if ($decided !== null) {
                [$oneTurnModel, $commandModelNotice] = $decided;
            }
        }

        return $this->admitPrompt(
            $expanded,
            false,
            $typed,
            modeCeiling: $options->modeCeiling,
            oneTurnModel: $oneTurnModel,
            commandModelNotice: $commandModelNotice,
            approval: $options->approval,
            authorizationId: $options->authorizationId,
        );
    }

    /**
     * Expand $text's command file in a forked child (audit 15b-20) and go on
     * once it answers. The session is held — mid-turn rules apply — until
     * then.
     *
     * @param array{0: CommandSpec, 1: string} $command
     */
    private function parkExpansion(string $text, array $command, SubmitOptions $options): TurnTicket
    {
        [$spec, $arguments] = $command;
        $turns = $this->turns();
        $root = $this->root();
        $trusted = $this->workspace->projectCommandsTrusted;
        $gate = $this->workspace->permissionGate;
        $judge = $this->chatJudge($options->approval, $options->modeCeiling, $options->authorizationId);
        $shellAs = $judge === null ? null : $this->shellTool();
        $provider = $this->mcpProvider;
        // The forked child expands with the SAME user-tier opt-in
        // lists the parent's fork decision consulted; thread them through the
        // closure's capture, not the (empty) defaults.
        $bundles = $this->workspace->trustedBundleCommands;
        $mcpShell = $this->workspace->mcpPromptShell;
        $run = static function () use ($turns, $spec, $arguments, $root, $trusted, $gate, $provider, $bundles, $mcpShell, $judge, $shellAs): array {
            $gated = [];
            // C-MCP-2.a: for an MCP prompt row the network fetch IS the
            // reason this turn is parked (the posture always forks one), so
            // it belongs in this child — the parent's keystroke and event
            // threads never block on a server. A refused fetch reports the
            // empty string, which rides the parent's existing empty-
            // expansion refusal; a fetched body replaces the marker before
            // the directive scan, so judges shell forms on what the
            // model will actually see.
            if (McpPromptCommands::isMcpPrompt($spec)) {
                $materialized = McpPromptCommands::materialize($spec, $arguments, $provider);
                if ($materialized === null) {
                    return ['', $gated];
                }
                $spec = $materialized;
            }
            $expanded = $turns->expandCustomCommand(
                $spec,
                $arguments,
                $turns->commandDirective($spec, $root, $trusted, $gate, static function (string $command) use (&$gated): void {
                    $gated[] = $command;
                }, $bundles, $mcpShell, $judge, $shellAs),
            );

            return [$expanded, $gated];
        };

        $this->park(
            static function () use ($run): string {
                [$expanded, $gated] = $run();

                return TurnController::customCommandPayload($expanded, $gated);
            },
            static fn (string $file): array => TurnController::customCommandExpansionFromPayload(TurnController::takePayload($file)),
            $run,
            function (array $result) use ($text, $command, $options): void {
                [$expanded, $gated] = $result;
                // The child's gate evaluations, replayed against this session's
                // own gate, so Auto mode's circuit breaker counts what a
                // synchronous expansion would have counted. Root-less: a Bash
                // verdict never reads the root.
                foreach ($gated as $command) {
                    $this->workspace->permissionGate?->evaluate(new ToolCall('Bash', ['command' => $command]));
                }
                if ($expanded === null) {
                    return;
                }
                // C-MCP-2.a: a refused MCP fetch is the first expansion that
                // can only ever arrive through the forking posture, so its
                // refusal must land as the visible transcript notice Chat's
                // refuseEmptyCustomCommand records — dropping the returned
                // ticket silently would leave a web client watching a turn
                // that vanished. A null expansion (the child's own judge
                // refusal) keeps its existing silence; this leg is only the
                // empty-string one admitExpanded refuses.
                if (trim($expanded) === '') {
                    $this->appendMessageRow(
                        Message::notice($this->turns()->emptyCustomCommandNotice($text)),
                        ChatReply::Refused->facts($options->approval),
                    );

                    return;
                }
                $this->noteLateRefusal($this->admitExpanded($text, $expanded, $options, $command[0]), $options->approval);
            },
            $options->authorizationId,
        );

        return TurnTicket::pending();
    }

    /**
     * A prompt (typed, or a command file's expansion) from the spend cap on.
     * $verdicts are a forked turn-hook chain's, on the re-entry that consumes
     * them; null fires the chain now.
     *
     * @param array{0: HookResult, 1: ?HookResult}|null $verdicts
     * @param list<\SugarCraft\Code\Attachment> $attachments pasted images riding this
     *     prompt (WEB-5b); threaded unchanged through a forked hook's resume
     * @param ?PermissionMode $modeCeiling the C-AGT-2.b gate ceiling of the
     *     submission that starts this turn; threaded unchanged through a
     *     forked hook's resume, null for an expansion that names none
     * @param ?string $oneTurnModel C-EXT-2.e: the model a command file's
     *     `model:` pinned for exactly this turn (see
     *     {@see TurnController::commandTurnModel()}); threaded unchanged
     *     through a forked hook's resume so the pin cannot be forked away
     * @param ?string $commandModelNotice C-EXT-2.e: the fall-back sentence when
     *     the requested model could not be served and the turn rides the
     *     session's model instead; a notice row, never an override
     * @param bool $notice the harness wrote $text ({@see SubmitOptions})
     * @param ?ChatApproval $approval set for a chat's text ({@see SubmitOptions});
     *     threaded like $modeCeiling
     * @param ?string $authorizationId the person the turn is for ({@see SubmitOptions});
     *     threaded like $modeCeiling
     */
    private function admitPrompt(
        string $text,
        bool $resolveMentions,
        string $draft,
        ?array $verdicts = null,
        array $attachments = [],
        ?PermissionMode $modeCeiling = null,
        ?string $oneTurnModel = null,
        ?string $commandModelNotice = null,
        bool $notice = false,
        ?ChatApproval $approval = null,
        ?string $authorizationId = null,
    ): TurnTicket {
        $turns = $this->turns();
        $ledger = $this->ledger();

        // Asked again on every way here: the text may have waited in the queue or behind a fork.
        $unnamed = $this->unnamed($authorizationId, $approval) ?? $this->unheldBackend();
        if ($unnamed !== null) {
            return TurnTicket::refused($unnamed);
        }

        // Ahead of the hooks and the compaction, which act for a turn.
        $lost = $this->lostPrimaryAgent();
        if ($lost !== null) {
            return TurnTicket::refused($lost);
        }

        // Spend cap, where the TUI checks it: after command dispatch.
        if ($ledger->capReached($this->spend, $this->workspace->maxCostUsd)) {
            return TurnTicket::refused($ledger->refusalNotice(
                $this->spend,
                (float) $this->workspace->maxCostUsd,
                SpendLedger::crossedByPreviousTurn(),
            ));
        }

        // The automatic tier: the synchronous heuristic route.
        $tokenLimit = $this->meter()->limit($this->backend());
        $tokenCount = $this->estimate($this->history);
        $wireHistory = CompactionService::compactionWire($this->history);
        $baseHistory = $this->history;
        $reports = [];
        $refilled = null;
        // Which route the dispatch takes is the shared judgement
        // SessionTurnRules::compactionRoute() (TUIARCH-04, mirroring
        // Chat::submit()'s tiers): `off` skips the automatic tier yet still
        // refuses an over-window prompt with the blocking refusal. What the
        // COMPACT route then spends stays this driver's own.
        $config = $this->compactor->config();
        // ISS-015: the tiers read the anchored request size, tool arguments
        // included (the status bar's figure), not the content-only wire tally.
        $route = SessionTurnRules::compactionRoute(
            $config->autoCompacts(),
            fn(): bool => $this->compactor->shouldCompactForeground($wireHistory, $tokenLimit, $tokenCount),
            fn(): bool => $this->compactor->shouldCompact($wireHistory, $tokenLimit, $tokenCount),
        );
        if ($route === SessionTurnRules::ROUTE_FOREGROUND_BLOCKED) {
            $rows = $this->compaction()->foregroundBlockedRows('', $this->history, $tokenCount, $tokenLimit);

            return TurnTicket::refused(array_pop($rows)->content);
        }
        if ($route === SessionTurnRules::ROUTE_COMPACT) {
            $compaction = $this->compaction();
            if (IdleCompactionPolicy::thrashTripped($this->consecutiveRefills, $config->refillLimit)) {
                return TurnTicket::refused($compaction->thrashBreakerNotice($config->refillLimit));
            }

            // ISS-064: a landed ahead-of-need summary whose fingerprint still
            // matches this history is spliced in — the tier gets the model's
            // records for the exchanges it is about to condense. Empty or
            // stale passes nothing extra: the heuristic lines as before.
            $spliced = null;
            $held = $this->aheadOfNeed;
            if ($held !== null && ($held['summaries'] ?? []) !== []
                && $held['fingerprint']->matches($now = $compaction->historyFingerprint($this->compactor, $this->history))
            ) {
                // A served turn has no parked route to ask again on, so a
                // summary the history moved past still gives its records.
                $spliced = CompactionService::splicedSummaries($held['summaries'], $this->history, $held['fingerprint'], $now);
                // Used up either way: the history it described is rewritten
                // below, and the next 70% dispatch asks afresh.
                $this->aheadOfNeed = null;
            }
            // CTX-4 on the served route: the slot holds a HOLD verdict's
            // detail instead of splices. Nothing is refused — a served turn
            // parks nothing and holding it would 400 a request already
            // accepted — the fold the tier writes is the heuristic one, so the
            // fold's own report carries the advisory naming the audit.
            $safeguardFold = null;
            if ($spliced === null && $held !== null && ($held['safeguardHold'] ?? null) !== null
                && $held['fingerprint']->matches($compaction->historyFingerprint($this->compactor, $this->history))
            ) {
                $safeguardFold = $held['safeguardHold'];
                $this->aheadOfNeed = null;
            }

            $tier = $turns->inlineTier(
                $compaction,
                $this->compactor,
                $this->history,
                $wireHistory,
                $tokenLimit,
                $tokenCount,
                $this->estimate(...),
                CompactionService::withStepSummary($spliced ?? [], $this->runner()->ledger($this->transcripts, $this->sessionId), $this->history),
            );
            if ($tier['outcome'] === 'blocked') {
                // As the TUI's refusal does, the rewrite is kept: each further
                // attempt drops the oldest exchange, so a resend gets through.
                $this->consecutiveRefills = $compaction->refillCount($this->consecutiveRefills, $tier['refilled'], false);
                $rows = $compaction->foregroundBlockedRows('', $tier['history'], $tier['tokenCount'], $tokenLimit, $tier['compactionNotice']);
                $refusal = array_pop($rows);
                $this->history = $rows;
                $this->save();

                return TurnTicket::refused($refusal->content);
            }
            $baseHistory = $tier['history'];
            $this->announceCompaction($tier, $tokenCount);
            if ($safeguardFold !== null) {
                // Cause before effect: the advisory names the audit, the
                // tier's own report then measures the fold it describes.
                $reports[] = Message::notice($compaction->safeguardFoldAdvisory($safeguardFold));
            }
            foreach ([$tier['compactionNotice'], $tier['truncationNotice']] as $report) {
                if ($report instanceof Message) {
                    $reports[] = $report;
                }
            }
            // The rescue exemption (ruling P8.S5-R6): a rescued dispatch
            // neither extends nor breaks the breaker's run.
            $refilled = $tier['outcome'] === 'sent' ? $tier['refilled'] : null;
        }

        // The turn hooks, gate-first, off this thread when one leaves the process.
        $hooks = $this->workspace->hooks;
        $notes = [];
        if ($hooks !== null) {
            if ($verdicts === null) {
                $verdicts = $this->fireTurnHooks($text, $resolveMentions, $draft, $attachments, $modeCeiling, $oneTurnModel, $commandModelNotice, $notice, $approval, $authorizationId);
                if ($verdicts === null) {
                    return TurnTicket::pending();
                }
            }

            [$prompt, $session] = $verdicts;
            $blocked = $turns->turnHookRefusalReason($prompt);
            if ($blocked !== null) {
                return TurnTicket::refused($blocked);
            }
            $notes = $turns->turnHookNotes($prompt, $session);
        }

        return $this->dispatch($text, $resolveMentions, $draft, $baseHistory, $reports, $notes, $refilled, $attachments, $modeCeiling, $oneTurnModel, $commandModelNotice, $notice, $approval, $authorizationId);
    }

    /**
     * Fire `UserPromptSubmit` and, into an empty history, `SessionStart` for
     * one submission — this host's dispatch site for both, as
     * `Chat::dispatchTurnHooks()` is the TUI's. In process, the verdicts come
     * back now; when a hook leaves the process the chain is forked
     * (audit 15b-04), the session is held, null is returned, and
     * {@see admitPrompt()} is re-entered with the verdicts when they land.
     * The two C-EXT-2.e tail parameters ride the fork so a command's one-turn
     * model pin and its fall-back notice survive the chain.
     *
     * @return array{0: HookResult, 1: ?HookResult}|null
     */
    private function fireTurnHooks(string $text, bool $resolveMentions, string $draft, array $attachments = [], ?PermissionMode $modeCeiling = null, ?string $oneTurnModel = null, ?string $commandModelNotice = null, bool $notice = false, ?ChatApproval $approval = null, ?string $authorizationId = null): ?array
    {
        $hooks = $this->workspace->hooks ?? throw new \LogicException('fireTurnHooks() needs a hook manager');
        $turns = $this->turns();
        $firesSessionStart = \count($this->history) === 0;
        $promptEvent = HookEvent::UserPromptSubmit;
        $sessionEvent = HookEvent::SessionStart;
        $promptContext = $turns->turnHookContext($promptEvent->value, $text, false, $this->sessionId, $this->root());
        $sessionContext = $firesSessionStart
            ? $turns->turnHookContext($sessionEvent->value, $text, true, $this->sessionId, $this->root())
            : null;
        $run = static fn (): array => TurnController::runTurnHooks($hooks, $promptContext, $sessionContext);

        if (!$turns->turnHooksMustFork($hooks, $firesSessionStart ? [$promptEvent, $sessionEvent] : [$promptEvent])) {
            return $run();
        }

        $this->park(
            static function () use ($run): string {
                [$prompt, $session] = $run();

                return TurnController::turnHookPayload($prompt, $session);
            },
            static fn (string $file): array => TurnController::turnHookResultsFromPayload(TurnController::takePayload($file)),
            $run,
            function (array $verdicts) use ($text, $resolveMentions, $draft, $attachments, $modeCeiling, $oneTurnModel, $commandModelNotice, $notice, $approval, $authorizationId): void {
                $ticket = $this->admitPrompt($text, $resolveMentions, $draft, $verdicts, $attachments, $modeCeiling, $oneTurnModel, $commandModelNotice, $notice, $approval, $authorizationId);
                $this->noteLateRefusal($ticket, $approval);
            },
            $authorizationId,
        );

        return null;
    }

    /**
     * Hold the session behind $childWork in a forked child
     * ({@see TurnController::forkPayload()}) and run $resume with what it
     * reported — unless the hold was cancelled meanwhile. Whatever the resume
     * leaves idle releases the queue, as every turn end does.
     *
     * @param \Closure(): string $childWork
     * @param \Closure(string): array<int, mixed> $collect
     * @param \Closure(): array<int, mixed> $inline
     * @param \Closure(array<int, mixed>): void $resume
     */
    private function park(\Closure $childWork, \Closure $collect, \Closure $inline, \Closure $resume, ?string $authorizationId): void
    {
        $cancellation = CancellationSource::new();
        $this->hold($cancellation, $authorizationId);
        $generation = ++$this->generation;

        TurnController::forkPayload($childWork, $collect, $inline, $cancellation)->then(
            function (?array $result) use ($generation, $resume): void {
                if ($result === null || $generation !== $this->generation) {
                    return;
                }
                $this->turn = null;
                $resume($result);
                if ($this->turn === null) {
                    $this->releaseQueue();
                }
                if ($this->turn === null) {
                    // Whoever was told that the submission waits hears of no turn that ends.
                    $this->announceSessionStatus('idle');
                }
            },
        );
    }
}
