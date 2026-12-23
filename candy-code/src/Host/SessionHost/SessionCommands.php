<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\SessionHost;

use SugarCraft\Code\Config\Settings\SettingsWriter;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatCommandPolicy;
use SugarCraft\Code\Host\ChatReply;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\ChatTextRefused;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Host\SenderLine;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Host\TurnTicket;

use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Code\Agents\Live\SessionMailbox;
use SugarCraft\Code\Agents\PrimaryAgent;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\ShellSendSettledMsg;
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
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\UnknownCommand;
use SugarCraft\Code\Commands\McpPromptCommands;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Context\Compaction\HistoryFingerprint;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Context\ContextWindow;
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
use SugarCraft\Code\Host\Commands\BranchGoal;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandEffect;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\QueuedSubmission;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\HandoffSeededMsg;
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
use SugarCraft\Code\Permissions\PolicyPathGrants;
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
trait SessionCommands
{

    // ── commands (roadmap O-2h) ────────────────────────────────────────

    /**
     * Run the built-in command `/$name $args` (roadmap O-2h, Appendix O §6.3
     * `command.exec`) and say what it produced. Its rows are already in the
     * transcript and its effects applied when this returns; off-turn work it
     * started lands later as a row.
     *
     * Refused while a turn holds the session — a command would rewrite the
     * history that turn is about to append to — except the built-ins the
     * keyboard itself admits mid-turn: `/workflow pause|status|view` inside the
     * workflow run they control, `/btw` answered beside the run (C-WEB-2.a)
     * and the view-only built-ins ({@see \SugarCraft\Code\Commands\Specs\MidTurnPolicy::Run}).
     * A queue-policy command (`/compact`, `/model`) is held in the session's
     * queue, exactly as `session.send` and the keyboard hold it, and answers
     * {@see CommandResult::queued()}: it runs when the turn settles, as if sent
     * then. One decision table, two doors: this consults the same
     * {@see TurnController::midTurnRoute()} {@see admitWhileBusy()} applies.
     * A name that is no built-in is refused too: unlike {@see submit()},
     * this never sends text to the model.
     *
     * $approval is set for a command from a chat, whose sender then has to be
     * allowed it ({@see ChatCommandPolicy}).
     */
    public function runCommand(string $name, string $args = '', ?ChatApproval $approval = null, ?string $authorizationId = null): CommandResult
    {
        $unnamed = $this->unnamed($authorizationId, $approval);
        if ($unnamed !== null) {
            return CommandResult::refused($unnamed);
        }
        $name = ltrim(trim($name), '/');
        $text = trim('/' . $name . ' ' . trim($args));

        if ($this->isBusy()) {
            // The default `$options` cannot change the verdict: they choose
            // only how a message is delivered, and this door sends none.
            $route = $this->turns()->midTurnRoute($text, $this->isWorkflowControl($text), SubmitOptions::new());
            if ($route === TurnController::ROUTE_QUEUE_COMMAND) {
                // The same admission the keyboard and `session.send` go
                // through, so this door reports the id the host minted and the
                // `turn.queued` frame it issued — never a second pair.
                $queueId = $this->admitToQueue(QueuedSubmission::of($text, SubmitOptions::new()->withApproval($approval)->withAuthorization($authorizationId)));

                return CommandResult::queued(\count($this->queue), $queueId);
            }
            if ($route !== TurnController::ROUTE_WORKFLOW_CONTROL
                && $route !== TurnController::ROUTE_SIDE_QUESTION
                && $route !== TurnController::ROUTE_RUN_COMMAND
            ) {
                return CommandResult::refused($this->unknownCommand($text)?->notSentNotice() ?? $this->turns()->hostCommandNotice($text));
            }
        }

        $result = $this->dispatchCommand($text, $approval, $authorizationId)
            ?? CommandResult::refused($this->unknownCommand($text)?->notSentNotice() ?? Lang::t('host.command.unknown', ['name' => $name]));
        if (!$result->isRefused()) {
            return $this->applyCommandResult($result, trim($name), $approval, told: true, authorizationId: $authorizationId);
        }

        return $result;
    }

    /** The command $text names and this session does not have, or null when it is no such line. */
    private function unknownCommand(string $text): ?UnknownCommand
    {
        return UnknownCommand::in($text, [...CommandRegistry::slashCommands(), ...array_values($this->customCommands)], $this->workspace->skills);
    }

    /**
     * Run $text when it is a built-in command and say how it was taken, or
     * null when it is not one (prose, or a `/word` no built-in answers to).
     */
    private function command(string $text, ?ChatApproval $approval = null, ?string $authorizationId = null): ?TurnTicket
    {
        $result = $this->dispatchCommand($text, $approval, $authorizationId);
        if ($result === null) {
            return null;
        }
        if ($result->isRefused()) {
            return TurnTicket::refused((string) $result->error);
        }
        if (!$this->isBusy()) {
            // One that runs beside a turn did not come through admit().
            $this->sends->arrived();
        }

        // C-CTX-2.d: the dispatched name rides into the result application
        // so the context-changing roster can be keyed on it (see
        // {@see self::CONTEXT_CHANGING_COMMANDS}); the parser's own name is
        // what dispatchCommand matched, including the bare-MCP-auth shape.
        $parsed = (new CommandParser())->parse($text);
        $this->applyCommandResult($result, $parsed?->name ?? ltrim(CommandText::tokens($text)[0] ?? '', '/'), $approval, authorizationId: $authorizationId);

        return TurnTicket::handled();
    }

    /**
     * The built-in $text dispatches to, run through its host command — the
     * TUI's table (`builtin-commands/`), so the two cannot route one draft
     * differently. Null when $text names no built-in. A built-in with no host
     * body, or one whose answer is a screen ({@see CommandEffectKind::OpenTitleEditor}),
     * is {@see CommandResult::clientOnly()}.
     *
     * Every way to a built-in comes through here, so this is where a chat's
     * sender is held to {@see ChatCommandPolicy}, and the command to what it
     * finds only on its way ({@see CommandContext::$chat}).
     */
    private function dispatchCommand(string $text, ?ChatApproval $approval = null, ?string $authorizationId = null): ?CommandResult
    {
        if (TurnController::isBareMcpAuthCommand($text)) {
            $spec = BuiltInCommands::forSpelling('mcp');
        } else {
            $parsed = (new CommandParser())->parse($text);
            if ($parsed === null || !str_starts_with($text, '/' . $parsed->name)) {
                return null;
            }
            $spec = BuiltInCommands::forSpelling($parsed->name);
            if ($spec !== null && !$spec->accepts($text, $parsed->name)) {
                return null;
            }
        }
        if (!$spec instanceof BuiltInCommand) {
            return null;
        }

        $unlisted = $this->access->commandRefusal($authorizationId, ...$spec->spellings());
        if ($unlisted !== null) {
            return CommandResult::refused($this->turns()->bangRefusedNotice($text, $unlisted));
        }

        $command = $spec->instantiateHostCommand();
        if ($command === null) {
            return CommandResult::clientOnly($spec->name());
        }

        $judge = $this->chatJudge($approval, authorizationId: $authorizationId);
        $refused = $judge === null ? null : ChatCommandPolicy::refusal($spec->name(), $text, $judge, listed: $this->access->isGuarded());
        if ($refused !== null) {
            return CommandResult::refused($this->turns()->bangRefusedNotice($text, $refused));
        }

        $loops = $this->loops();
        try {
            // What becomes part of a prompt the host words is made harmless before it is anything else.
            $harmless = $this->access->isGuarded() && \in_array($spec->name(), self::REPEATED_COMMANDS, true);
            $result = $command->run($this->commandContext($judge, $authorizationId), $harmless ? SenderLine::harmless($text) : $text);
        } catch (ChatTextRefused $late) {
            return CommandResult::refused($this->turns()->bangRefusedNotice($text, $late->reason));
        }
        foreach (array_diff($this->loops(), $loops) as $loop) {
            $this->access->repeatFor($loop, $authorizationId);
        }
        $mode = $result->effect(CommandEffectKind::SetPermissionMode)?->permissionMode();
        $refusal = $this->permissionModeRefusal($mode);
        if ($mode !== null && $refusal !== null) {
            return CommandResult::modeRefused($mode, $refusal);
        }

        // The screen-only follow-ups (the inline title editor, the media
        // form modal, the video player) are unservable here, so the headless
        // driver says so.
        return $result->effect(CommandEffectKind::OpenTitleEditor) !== null
            || $result->effect(CommandEffectKind::OpenMediaForm) !== null
            || $result->effect(CommandEffectKind::OpenVideoPlayer) !== null
            ? CommandResult::clientOnly($spec->name())
            : $result;
    }

    /**
     * Whether $text is `/workflow pause|status|view`, typed while the workflow run
     * it controls holds the session — the one command a busy session runs
     * (audit WF-4). A command file of that name is a prompt, so it queues.
     */
    private function isWorkflowControl(string $text): bool
    {
        if (!$this->workflowTurn || $this->workspace->workflowEngine === null) {
            return false;
        }

        $tokens = CommandText::tokens($text);

        return $tokens[0] === '/workflow'
            && \in_array($tokens[1] ?? '', ['pause', 'status', 'view'], true)
            && $this->turns()->resolveCustomCommand($text, $this->customCommands) === null;
    }

    /**
     * Apply what a command decided to this session — `Chat::applyCommandResult()`'s
     * headless twin. Effects first, then the rows, then a save.
     *
     * - The session id is this host's for life, so a `/branch` does not move
     *   it: the branch exists in the store (its reply names it) and a client
     *   opens it through the hub.
     * - A rename is already in the store; a host keeps no title in memory.
     * - Off-turn work runs on the loop; its answer lands as a UI-only row.
     * - An occupying run (a workflow) holds the session as a turn does, until
     *   its report lands; a cancelled run's report still lands, and releases
     *   nothing.
     *
     * $commandName is the dispatched name ('' when the caller has none); it
     * is what lets {@see self::CONTEXT_CHANGING_COMMANDS} mark a result that
     * rewrote the prompt's sources (C-CTX-2.d).
     *
     * $approval is set for a command from a chat: a prompt it submits is still
     * that chat's text, and a row that answers it says so, unless the caller
     * hands the rows back itself ($told).
     *
     * Answers $result with what became of the prompt it submitted, if any.
     */
    private function applyCommandResult(CommandResult $result, string $commandName = '', ?ChatApproval $approval = null, bool $told = false, ?string $authorizationId = null): CommandResult
    {
        $facts = $told ? [] : ChatReply::CommandOutput->facts($approval);
        // WEB-2: a prompt an init-style command queued is submitted only AFTER
        // this command's own rows have landed — the transcript reads echo,
        // marker, turn, exactly the order the TUI's `withInputBuf(...)->submit()`
        // route produces.
        $queuedPrompt = '';
        // C-WEB-1.a: a served `/model` or `/rename` changes what the session
        // summary says without changing its status, so the feed's status lane
        // never announces it; this flag carries the one announcement the
        // bound hook owes.
        $summaryChanged = false;
        $rewrite = null;
        $switchedTo = null;
        foreach ($result->effects as $effect) {
            switch ($effect->kind) {
                case CommandEffectKind::ClearTranscript:
                    $this->history = [];
                    // The breaker counted rewrites of the transcript just cleared.
                    $this->consecutiveRefills = 0;
                    // A shell-send answer still waiting on its relay belongs to
                    // the transcript this clear emptied (P4-12 CC-1).
                    $this->transcriptEpoch++;
                    $rewrite = SessionEvent::REWRITE_CLEAR;
                    break;

                case CommandEffectKind::RestoreCheckpoint:
                    $this->history = !$this->access->isGuarded() && ($approval === null || $approval->isNamed()) ? $effect->messages() : BranchGoal::ended($effect->messages());
                    $rewrite = SessionEvent::REWRITE_REWIND;
                    break;

                case CommandEffectKind::Async:
                    $this->runAsync($effect, ChatReply::CommandOutput->facts($approval), $authorizationId);
                    break;

                case CommandEffectKind::OccupyTurn:
                    $this->occupy($effect, ChatReply::CommandOutput->facts($approval), $authorizationId);
                    break;

                case CommandEffectKind::SetPermissionGrants:
                    if ($this->access->isGuarded()) {
                        $this->keepFor($authorizationId, $effect->grants() ?? SessionPermissionMemo::new(), $this->policyGrantsOf($authorizationId));
                        break;
                    }
                    $this->grants = $effect->grants() ?? SessionPermissionMemo::new();
                    if (!$this->ephemeral) {
                        $this->transcripts->savePermissionGrants($this->sessionId, $this->grants->grants());
                    }
                    break;

                case CommandEffectKind::SetPolicyGrants:
                    // Session grants over paths: never the store — there is
                    // nothing to save, and a revoke must not look like one.
                    if ($this->access->isGuarded()) {
                        $this->keepFor($authorizationId, $this->grantsOf($authorizationId), $effect->policyGrants() ?? PolicyPathGrants::new());
                        break;
                    }
                    $this->policyGrants = $effect->policyGrants() ?? PolicyPathGrants::new();
                    break;

                case CommandEffectKind::SetPermissionMode:
                    $this->setPermissionMode($effect->permissionMode());
                    $summaryChanged = true;
                    break;

                case CommandEffectKind::SetModel:
                    $built = $effect->modelBackend();
                    if ($built !== null) {
                        $this->sessionBackend = $built;
                        // C-WEB-1.a: the names ride beside the backend. A
                        // provider-only switch names no model on the wire;
                        // the model the built engine resolved IS the one the
                        // session now runs, so the override carries that
                        // truth instead of blanking what the web reads.
                        $named = $effect->modelName();
                        if ($named === '' && $built instanceof EngineBackend) {
                            $named = $built->model();
                        }
                        $this->modelOverride = ['provider' => $effect->modelProvider(), 'model' => $named];
                        $switchedTo = $built;
                        $summaryChanged = true;
                    }
                    break;

                case CommandEffectKind::SetPrimaryAgent:
                    // C-AGT-4.b: the host records the session's choice the
                    // way the SetModel arm records the pair — name only, no
                    // config write, host-lifetime. `default` (and a plain
                    // `/agent use default`) stores null, which is the same
                    // state a fresh host starts in. MAJOR-2: the name is not
                    // merely stored — every turn dispatch reads it through
                    // backend() and runs narrowed while it stands.
                    $this->primaryAgentOverride = $effect->primaryAgentName();
                    // C-AGT-4.c: the choice is summary state (the wire carries
                    // it), so a switch announces session.updated exactly like
                    // the SetModel arm above — no client re-poll needed.
                    $summaryChanged = true;
                    break;

                case CommandEffectKind::CompactTranscript:
                    $this->typedCompact($effect->compactText(), ChatReply::CommandOutput->facts($approval));
                    break;

                case CommandEffectKind::SubmitPrompt:
                    $queuedPrompt = $effect->promptText();
                    break;

                case CommandEffectKind::RenameSession:
                    // C-WEB-1.a: the rename is already in the store (the host
                    // keeps no title in memory), but a served rename changed
                    // nothing the web's sidebar could hear — the summary only
                    // re-announced on a status transition. Flag it here.
                    $summaryChanged = true;
                    break;

                case CommandEffectKind::SwitchSession:
                case CommandEffectKind::OpenTitleEditor:
                    break;
            }
        }

        $rows = array_map(fn (Message $row): Message => $this->keptRow($row, $approval, $authorizationId), $result->rows);
        $this->history = [...$this->history, ...$rows];
        if (GoalState::activeIn($result->rows) !== null) {
            $this->access->pursueFor($authorizationId);
        }
        $this->save();
        // As they were worded: the chat shows them to everybody.
        foreach ($result->rows as $row) {
            $this->announceTranscriptRow($row, $row->role === Role::User ? [] : $facts);
        }
        if ($rewrite !== null) {
            $this->announceRewrite($rewrite);
        }

        // C-WEB-1.a: announced AFTER the command's own transcript rows — the
        // stream a client reads stays in the order the transcript settled —
        // and only once, however many summary-changing effects one command
        // carried.
        if ($summaryChanged && $this->onSummaryChanged !== null) {
            ($this->onSummaryChanged)();
        }
        if ($switchedTo !== null) {
            // The occupancy a client shows is a share of the model's window,
            // which the summary does not carry.
            $window = ContextWindow::describeBackend($switchedTo);
            $this->announce(SessionEvent::new(SessionEvent::CONTEXT_CHANGED, [
                'reason' => 'model',
                'contextWindow' => $window->tokens,
                'contextWindowAssumed' => $window->assumed,
            ], $this->sessionId));
        }

        // C-CTX-2.d: the handful of built-ins whose answer rewrites what the
        // prompt is built from — `/rules` toggles a rule pack, `/memory`
        // writes a note, `/init` sets an instruction file in motion — all
        // return plain reply rows no effect marks, so the roster is keyed on
        // the name the caller dispatched. A client hears `context.changed`
        // and re-reads `context.sources`; commands outside the roster cannot
        // move it, so they stay quiet.
        if ($commandName !== '' && \in_array($commandName, self::CONTEXT_CHANGING_COMMANDS, true)) {
            $this->announce(SessionEvent::new(SessionEvent::CONTEXT_CHANGED, ['reason' => $commandName], $this->sessionId));
        }

        if ($queuedPrompt !== '') {
            $ticket = $this->submit($queuedPrompt, SubmitOptions::new()->withApproval($approval)->withAuthorization($authorizationId));
            if (!$ticket->isAdmitted()) {
                // The turn never went out (cap, blocking tier, a refusing
                // hook): the reason lands where the user just watched the
                // command settle, the way the TUI's stopped-goal row does.
                $this->appendCommandRow((string) $ticket->reason, true, $told ? [] : ChatReply::Refused->facts($approval));

                return $result->withRows(Message::assistant((string) $ticket->reason)->withUiOnly()->withError());
            }

            return $result->withTurn($ticket);
        }

        return $result;
    }

    /**
     * WEB-2: the typed `/compact` fold on a served session — the shared
     * {@see CompactionService::compactedHistory()} engine, run now, on this
     * host's own compactor, window and estimate. A landed ahead-of-need
     * summary whose fingerprint still matches rides the fold; a landed HOLD
     * REFUSES it outright (CTX-4's typed-route verdict, the exact branch
     * `Chat::landModelCompaction()` lands), and anything else folds on the heuristic
     * the engine builds from the history itself. The echo and report rows come
     * back INSIDE the folded history — announce what the fold appended, and
     * the transcript matches the terminal row for row.
     *
     * @param array<string, mixed> $facts what a client needs to know of the answer's rows
     */
    private function typedCompact(string $text, array $facts = []): void
    {
        $compaction = $this->compaction();
        $held = $this->aheadOfNeed;
        $now = $held === null ? null : $compaction->historyFingerprint($this->compactor, $this->history);
        $matches = $held !== null && $held['fingerprint']->matches($now);

        if ($matches) {
            $this->aheadOfNeed = null;
            if ($held['safeguardHold'] !== null && $held['fingerprint']->describes($now)) {
                // The fold's own echo never lands on this branch, so the
                // refusal carries it: the draft must stay visible in the
                // transcript even though nothing was condensed.
                $this->appendMessageRow(Message::user($text)->withUiOnly());
                $this->appendMessageRow(Message::notice($compaction->safeguardHoldRefusal($held['safeguardHold'])), $facts);

                return;
            }
        }

        $summaries = $matches && ($held['summaries'] ?? []) !== []
            ? CompactionService::splicedSummaries($held['summaries'], $this->history, $held['fingerprint'], $now)
            : [];

        $before = count($this->history);
        $this->history = $compaction->compactedHistory(
            $this->compactor,
            $text,
            $this->history,
            CompactionService::withStepSummary($summaries, $this->runner()->ledger($this->transcripts, $this->sessionId), $this->history),
            fn (): int => $this->meter()->limit($this->backend()),
            $this->estimate(...),
        );
        $this->save();
        foreach (array_slice($this->history, $before) as $row) {
            $this->announceTranscriptRow($row, $row->role === Role::User ? [] : $facts);
        }
        $this->announceRewrite(SessionEvent::REWRITE_COMPACT);

        // C-CTX-2.d: the fold rewrote the history the token breakdown and the
        // spliced sources ride on — but only past the safeguard-hold door,
        // which returns above without folding anything.
        $this->announce(SessionEvent::new(SessionEvent::CONTEXT_CHANGED, ['reason' => 'compaction'], $this->sessionId));
    }

    /**
     * Start an Async effect's thunk on the next loop tick, as the TUI's
     * `Cmd::promise` does, so a thunk with synchronous work up front (a git
     * commit, a spawn) never runs inside the dispatch that applied the
     * command (P1-6, AUD §7 row 2). A thunk that throws becomes the deferred
     * promise's rejection and lands the same flagged row a rejection does;
     * only an effect that carries no thunk at all is refused synchronously.
     *
     * @param array<string, mixed> $facts what a client needs to know of the answer's row
     */
    private function runAsync(CommandEffect $effect, array $facts = [], ?string $authorizationId = null): void
    {
        $describe = $effect->describe();
        try {
            $run = $effect->run();
        } catch (\Throwable $e) {
            $this->appendCommandRow(Lang::t('host.command.error', ['error' => $e->getMessage()]), true, $facts);

            return;
        }

        AsyncOps::deferred(static fn (): mixed => $run())->then(
            function (mixed $value) use ($describe, $facts, $authorizationId): void {
                // The TUI's settled arm drops a shell-send answer after a /clear;
                // the headless driver checks the same generation (P4-12 CC-1).
                // The session id never moves for a host, so the epoch is the
                // whole check.
                if ($value instanceof ShellSendSettledMsg && $value->transcriptEpoch !== $this->transcriptEpoch) {
                    return;
                }
                $row = $describe === null ? null : $describe($value);
                if ($row instanceof Message) {
                    // This host stays on its own session, so the client that asked for a
                    // handoff moves instead, or learns that there is nowhere to go.
                    $this->appendMessageRow($this->saidRow($row, $authorizationId), [...($value instanceof HandoffSeededMsg ? ['createdSessionId' => $value->sessionId] : []), ...$facts]);
                }
            },
            function (\Throwable $e) use ($facts): void {
                $this->appendCommandRow(Lang::t('host.command.error', ['error' => $e->getMessage()]), true, $facts);
            },
        );
    }

    /** @param array<string, mixed> $facts what a client needs to know of the report's row */
    private function occupy(CommandEffect $effect, array $facts = [], ?string $authorizationId = null): void
    {
        $cancellation = $effect->cancellation() ?? CancellationSource::new();
        $this->hold($cancellation, $authorizationId);
        $this->workflowTurn = $effect->isWorkflow();
        $generation = ++$this->generation;
        $this->announceSessionStatus('busy');

        $land = function (string|Message $report, bool $error = false) use ($generation, $cancellation, $facts, $authorizationId): void {
            // A Message report carries its own verdict (ISS-097); a bare
            // string is an ordinary local answer.
            $report instanceof Message
                ? $this->appendMessageRow($this->saidRow($report, $authorizationId), $facts)
                : $this->appendCommandRow($report, $error, $facts);
            if ($generation !== $this->generation) {
                // Cancelled: the report is the record of what ran, and the
                // session it held was released by the cancel.
                return;
            }
            // What was asked to stop has, also for a client that hears next of
            // another run out of the queue.
            $stopped = $this->workflowTurn && $cancellation->isSoftCancelled();
            $this->turn = null;
            $this->workflowTurn = false;
            if ($stopped) {
                $this->announceSessionStatus('idle');
            }
            $this->releaseQueue();
            if (!$stopped && !$this->isBusy()) {
                $this->announceSessionStatus('idle');
            }
        };

        try {
            $promise = ($effect->run())();
        } catch (\Throwable $e) {
            $land(Lang::t('host.command.error', ['error' => $e->getMessage()]), true);

            return;
        }

        $promise->then($land, static fn (\Throwable $e) => $land(Lang::t('host.command.error', ['error' => $e->getMessage()]), true));
    }

    /**
     * A permission question of the workflow run that holds the session, or how
     * one was settled. It is put and answered as a turn's is; only its events
     * are announced from here, because a run is no turn of the runner's.
     */
    private function hearRunQuestion(PermissionAsked|PermissionResolved $event): void
    {
        if ($event instanceof PermissionResolved) {
            // A cancel of the run takes the open questions first and announces them itself.
            if (!$event->cancelled || isset($this->pendingAsks[$event->askId])) {
                unset($this->pendingAsks[$event->askId]);
                $this->announceResolution($event);
            }

            return;
        }
        if (!$this->workflowTurn) {
            $event->ask->cancel('the run this question belonged to was stopped');

            return;
        }
        $this->access->raise($event->ask, $this->turn);
        $granted = $this->isGranted($event->ask);
        if (!$granted) {
            $this->putQuestion($event->ask);
        }
        $this->announceBackendEvent($event);
        if ($granted) {
            $event->ask->reply(PermissionReply::Once);
        }
    }

    /**
     * One UI-only reply row a command's later answer lands as, saved.
     *
     * $error is the row's own verdict (ISS-097): the command's failure arms
     * pass true so the transcript paints the sentence in the error colour,
     * while a successful answer keeps the plain `local` label. The renderer
     * never sniffs the text, so the flag has to arrive with the producer.
     *
     * @param array<string, mixed> $facts what a client needs to know of it beside the row
     */
    private function appendCommandRow(string $text, bool $error = false, array $facts = []): void
    {
        $this->appendMessageRow(Message::assistant($text)->withUiOnly()->withError($error), $facts);
    }

    /**
     * Announced after the command's own rows, so that the snapshot a client
     * takes on hearing it has them.
     */
    private function announceRewrite(string $reason): void
    {
        $this->announce(SessionEvent::new(SessionEvent::TRANSCRIPT_REWRITTEN, ['reason' => $reason], $this->sessionId));
    }

    /**
     * The workspace's gate in the mode this session runs in, with the tool
     * limits of its chat channel and of the person the command is for, if it
     * has any. A command that
     * read the workspace's own would report that mode as current, and call
     * the way back to it "unchanged". {@see PermissionGate::withMode()} keeps
     * the launch mode, which decides whether `dont-ask` may be picked.
     */
    private function commandGate(?string $authorizationId = null): ?PermissionGate
    {
        $gate = $this->workspace->permissionGate;
        $access = $this->access->scope($authorizationId);
        if ($gate === null && $access !== null) {
            return $this->sessionGate(null, null, $authorizationId);
        }

        return $this->limited($gate === null || $this->permissionMode === null || $gate->mode() === $this->permissionMode
            ? $gate
            : $gate->withMode($this->permissionMode, 'session'), $access);
    }

    /** The session as a host command reads it ({@see CommandContext}). */
    private function commandContext(?ChatTextJudge $chat = null, ?string $authorizationId = null): CommandContext
    {
        // The session's own view of its backend: an override this host's
        // `/model` stored must be what the bodies measure and switch from
        // (WEB-2); with no override this is exactly what was read before.
        $backend = $this->sessionBackend ?? $this->workspace->backend;

        return CommandContext::new(
            history: $this->history,
            sessionId: $this->sessionId,
            transcriptEpoch: $this->transcriptEpoch,
            root: $this->workspace->root,
            permissionGate: $this->commandGate($authorizationId),
            backend: $backend,
            titleBackend: $this->workspace->titleBackend,
            agentManager: $this->workspace->agentManager,
            sessionStore: $this->workspace->sessionStore,
            transcripts: $this->transcripts,
            turnRunner: $this->runner(),
            rulesState: $this->workspace->rulesState,
            workflowEngine: $this->workspace->workflowEngine,
            backgroundSupervisor: $this->workspace->backgroundSupervisor,
            memoryStore: $this->workspace->memoryStore,
            contextTokenLimit: $backend === null ? null : $this->meter()->limit($backend),
            contextTokens: ($occupancy = $this->occupancy($this->history))->tokens,
            contextMeasured: $occupancy->measured,
            // What is saved outlives the conversation, which nobody who only speaks in it decides.
            workspace: $this->access->isGuarded() && $chat?->isNamed() !== true ? $this->workspace->withoutService(SettingsWriter::class) : $this->workspace,
            grants: $this->grantsOf($authorizationId),
            policyGrants: $this->policyGrantsOf($authorizationId),
            scheduleRegistry: $this->workspace->service(\SugarCraft\Code\Background\ScheduleRegistry::class),
            spendTracker: $this->spend,
            spendCap: $this->workspace->maxCostUsd,
            // An agent that is gone leaves nothing to run on, not a session without it.
            runBackend: match (true) {
                $backend === null => null,
                $this->primaryAgentProblem() === null => $this->backend(authorizationId: $authorizationId),
                default => new \SugarCraft\Code\Backend\EchoBackend(),
            },
            onQuestion: $this->hearRunQuestion(...),
            chat: $chat,
        );
    }
}
