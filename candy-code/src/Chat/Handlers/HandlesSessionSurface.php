<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat\Handlers;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\RawMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Forms\ItemList\LoadMoreMsg;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Config\StatusLineCommand;
use SugarCraft\Code\Skills\SkillMentions;
use SugarCraft\Code\Host\SessionTabState;
use SugarCraft\Code\Host\SessionSwitch;
use SugarCraft\Code\Tui\ComposerVim;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\SessionPicker;
use SugarCraft\Code\App\SessionPickerSearchMsg;
use SugarCraft\Code\Tui\SessionTabs;
use SugarCraft\Code\Tui\TextSelection;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Support\SystemClipboard;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Code\Support\ClipboardImage;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Events\MediaProgress;
use SugarCraft\Code\Events\ReasoningDelta;
use SugarCraft\Code\Events\SpendCapBreached;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Media\PreviewSlots;
use SugarCraft\Code\Media\Voice\AudioRecorder;
use SugarCraft\Code\Media\Voice\TranscribeCmd;
use SugarCraft\Code\Events\TokenDelta;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolProgress;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Permissions\PermissionFlow;
use SugarCraft\Code\Permissions\PermissionPrompt;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Tools\ToolCall as EngineToolCall;
use SugarCraft\Code\Commands\CommandLoader;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\McpAuthCommand;
use SugarCraft\Code\Commands\McpPromptCommands;
use SugarCraft\Code\Commands\ShareCommand;
use SugarCraft\Code\Commands\WebSearchCommand;
use SugarCraft\Code\Tools\BuiltIn\WebSearch;
use SugarCraft\Code\Observability\EventSink;
use SugarCraft\Code\Observability\NullEventSink;
use SugarCraft\Code\Observability\RetryingEventSink;
use SugarCraft\Code\Palette\PaletteAction;
use SugarCraft\Code\Palette\PaletteState;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Forms\Vim\VimState;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Mouse\MouseEvent;
use SugarCraft\Mouse\Sentinel;
use SugarCraft\Mouse\Zone;
use SugarCraft\Mouse\ZoneClickTracker;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\ContextWindow;
use SugarCraft\Code\Context\IdleCompactionPolicy;
use SugarCraft\Code\Context\RuleLoader;
use SugarCraft\Code\Context\RulesState;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Session\DebouncedTranscriptWriter;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\PromptHistory;
use SugarCraft\Code\Session\SessionLock;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Util\TokenTracker;
use SugarCraft\Code\Util\TokenEstimate;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\App\ShellSendSettledMsg;
use SugarCraft\Code\App\ScheduleFiredMsg;
use SugarCraft\Code\Chat\ScheduleVerdicts;
use SugarCraft\Code\App\CancelledWorkflowReportMsg;
use SugarCraft\Code\App\ContextMeasuredMsg;
use SugarCraft\Code\App\ModelCatalogReadyMsg;
use SugarCraft\Code\App\CustomCommandExpandedMsg;
use SugarCraft\Code\App\PermissionModeToggledMsg;
use SugarCraft\Code\App\ClipboardImagePastedMsg;
use SugarCraft\Code\App\SideQuestionAnsweredMsg;
use SugarCraft\Code\App\DreamPassCompletedMsg;
use SugarCraft\Code\App\MemoryConsolidatedMsg;
use SugarCraft\Code\App\VoiceFailedMsg;
use SugarCraft\Code\App\VoiceTakeStoppedMsg;
use SugarCraft\Code\App\VoiceTranscribedMsg;
use SugarCraft\Code\App\BackendToolEventsMsg;
use SugarCraft\Code\App\PermissionRequestMsg;
use SugarCraft\Code\App\RuntimeNoticePumpMsg;
use SugarCraft\Code\App\TurnHooksResolvedMsg;
use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\App\HistoryCompactedMsg;
use SugarCraft\Code\App\McpLoginProgressMsg;
use SugarCraft\Code\App\PromptSuggestionMsg;
use SugarCraft\Code\App\SessionLockRetryMsg;
use SugarCraft\Code\App\StatusLineResultMsg;
use SugarCraft\Code\App\BangShellResultMsg;
use SugarCraft\Code\App\IdleCompactTickMsg;
use SugarCraft\Code\App\PermissionReplyMsg;
use SugarCraft\Code\App\TranscriptFlushMsg;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\App\CancelAgentRunMsg;
use SugarCraft\Code\App\CloseAgentViewMsg;
use SugarCraft\Code\App\StatusLineTickMsg;
use SugarCraft\Code\App\InitialPromptMsg;
use SugarCraft\Code\App\OpenAgentViewMsg;
use SugarCraft\Code\App\SessionTitledMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\ToolResultsMsg;
use SugarCraft\Code\App\GoalJudgedMsg;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\TelemetryRetryTickMsg;
use SugarCraft\Code\App\RemoteFeedPumpMsg;
use SugarCraft\Code\Chat\Handlers\HandlesRunControl;
use SugarCraft\Code\Chat\Handlers\HandlesTurnCompletion;
use SugarCraft\Code\Message;
use SugarCraft\Code\Lang;

// Route() family: session-surface arms (background session notices and
// pump, window reflow, mouse, paste bracket, clipboard image, picker load-more). W7-S4.
trait HandlesSessionSurface
{
    /**
     * How often a rewake tick re-queues itself while a `/bg` stop waits on the
     * daemon (seconds). The stop's rungs advance only from a tick, and the poll
     * ({@see \SugarCraft\Code\Chat::BACKGROUND_POLL_SECONDS}) is two seconds apart,
     * so without this a stop from an idle TUI answers one rung per poll. A tenth of
     * a second keeps each rung's answer prompt and the repaint rate close to the
     * tool-event pump's; it runs only while a stop is in flight, so an idle chat
     * pays nothing.
     */
    private const BACKGROUND_STOP_REWAKE_SECONDS = 0.1;

    /**
     * Route family handler: owns the class-disjoint Msg arms listed below;
     * returns null when none match so route()'s chain can try the next
     * family (W7-S4 decomposition, behaviour-identical to the old inline
     * dispatch — arms kept verbatim, including their comments).
     */
    private function handleSessionSurfaceMessages(Msg $msg): ?array
    {

        if ($msg instanceof ContextMeasuredMsg) {
            // P-CTX.d's nudge: by the time this arrives the fresh snapshot is
            // already in the runner (the scheduled pass saves before it
            // dispatches), so the model itself does not move — returning
            // $this is the repaint that lets the dock pane pick up the new
            // stamp, and it arms nothing. A failed pass sends it too: the
            // pane then repaints against the previous honest stamp, never a
            // blank one.
            return [$this, null];
        }
        if ($msg instanceof SessionPickerSearchMsg) {
            // The debounced re-read behind the picker's `/` filter (C-SES-2).
            // Applying it only while the picker still shows the query the tick
            // was armed for IS the debounce: every abandoned keystroke's tick
            // arrives for text the user has typed past, and no-ops here. A
            // closed picker ignores it the same way — nobody is waiting.
            $picker = $this->sessionPicker;
            if ($picker === null || $picker->query() !== $msg->query) {
                return [$this, null];
            }
            [$rows, $more] = $this->sessionPickerRows(SessionPicker::SEARCH_LIMIT, $picker->showsArchived(), $msg->query);

            // The fetch query rides along: this page IS the narrowed match
            // set, and the picker's clear paths read that stamp to know a
            // widened re-read is owed (C-SES-2 review round 1, MAJOR).
            return [$this->mutate(['sessionPicker' => $picker->withFetchedRows($rows, SessionPicker::SEARCH_LIMIT, $more, $msg->query)]), null];
        }
        if ($msg instanceof ModelCatalogReadyMsg) {
            // C-PRV-5.c's palette wake: by the time this arrives the async
            // answer is ALREADY in the ModelCatalog memo (the wake's own
            // then performs that write before dispatching), and the picker's
            // rows are re-derived from the memo on every paint — so the
            // model does not move and this arms nothing. Returning $this IS
            // the merge: the repaint comes from Program re-rendering after
            // the update, and an open model list reads the widened tier on
            // that pass. A failed answer (ids null) took the same inert
            // path with nothing written, deriving the rows it always had.
            return [$this, null];
        }
        if ($msg instanceof BackgroundSessionSpawnedMsg) {
            // Unlike the title call above this is NOT session-scoped: the
            // user asked for it out loud with a slash command, so the answer
            // belongs in whatever transcript is in front of them now.
            $notice = \SugarCraft\Code\Host\Commands\BackgroundCommand::spawnedNotice($msg);

            // ISS-097: the same verdict the headless driver's row carries,
            // read through the same predicate — two drivers, one source.
            return [$this->mutate(['history' => [...$this->history, Message::assistant($notice)->withUiOnly()->withError(
                \SugarCraft\Code\Host\Commands\BackgroundCommand::isSpawnFailure($msg),
            )]]), null];
        }
        if ($msg instanceof ShellSendSettledMsg) {
            // The answer to a `/shells send` that waited for its relay: one UI-only row,
            // appended where the echo already sits (P4-12 CC-1). The wait can outlive
            // the session it was typed in, so a row for a session no longer on screen
            // is dropped, the same rule the side-question answer follows. A `/clear`
            // since the send empties the transcript the row was typed into, so the
            // transcript generation is checked as well as the session.
            if ($msg->sessionId !== $this->currentSessionId || $msg->transcriptEpoch !== $this->transcriptEpoch) {
                return [$this, null];
            }

            return [$this->mutate(['history' => [...$this->history, $msg->message]]), null];
        }
        if ($msg instanceof BackgroundSessionStoppedMsg) {
            // Record the settled status as already announced, so the next
            // background poll does not repeat it as "is now stopped".
            $statuses = $this->backgroundStatuses;
            $settled = $this->backgroundSupervisor?->session($msg->sessionId);
            if ($settled !== null) {
                $statuses[$msg->sessionId] = $settled->status->value;
                // Never announced, so no later launch should announce it either.
                $this->backgroundSupervisor?->markAnnounced($msg->sessionId);
            }

            return [$this->mutate([
                'history' => [...$this->history, Message::assistant(self::backgroundStopNotice($msg))->withUiOnly()->withError(
                    \SugarCraft\Code\Host\Commands\BackgroundCommand::isStopFailure($msg),
                )],
                'backgroundStatuses' => $statuses,
            ]), null];
        }
        if ($msg instanceof \SugarCraft\Code\App\SessionGrantMsg) {
            return $msg->sessionId !== $this->currentSessionId ? [$this, null] : [$this->mutate([
                ...$this->grantsWith($msg->ask, $msg->scope),
                ...($msg->notice === '' ? [] : ['history' => [...$this->history, Message::notice($msg->notice)]]),
            ]), null];
        }
        if ($msg instanceof ScheduleFiredMsg) {
            // The launches that answered after the tick that started them: the same
            // verdict lines that tick writes for the ones it could already decide.
            $notices = ScheduleVerdicts::announce($msg->results, $this->dispatchOutboundWebhook(...));

            return [$notices === [] ? $this : $this->mutate(['history' => [...$this->history, ...$notices]]), null];
        }
        if ($msg instanceof BackgroundTickMsg) {
            if ($msg->handed !== []) {
                return $this->pumpBackgroundSessions($msg);
            }
            [$next, $cmd] = $this->pumpBackgroundWithShellEnds($msg);
            [$next, $cmd] = $this->pumpRelayedPermissionAsks($next, $cmd, $msg->openElsewhere);
            [$next, $cmd] = $next->tellOfLostMessages($cmd);

            return [$next, $this->rewakeWhileStopWaits($msg, $cmd)];
        }
        if ($msg instanceof WindowSizeMsg) {
            // The one authoritative size - see the constructor docblock on
            // $rows/$cols for why Renderer must read these instead of
            // querying terminal size itself.
            // A reflow moves every cell, so a highlight measured on the old
            // frame would sit over text it never selected.
            self::$textSelection = null;

            return [$this->mutate(['rows' => $msg->rows, 'cols' => $msg->cols]), null];
        }
        if ($msg instanceof MouseMsg) {
            return $this->handleMouse($msg);
        }
        if ($msg instanceof PasteMsg) {
            // E704. The whole bracketed payload — `InputReader` collects the
            // bytes between `CSI 200~` and `CSI 201~` (only ever emitted once
            // {@see programOptions()} asks for mode 2004) into ONE message, so
            // a multi-line paste is one atomic edit rather than the byte-burst
            // that used to dispatch one submit per line. Inserted AT the caret
            // through TextArea's string seam; the cursor lands at the END of
            // the pasted text, which is the law every other single edit of
            // this box follows. It does not submit and it does not answer a
            // permission prompt: the Enter that follows a paste is the user's
            // own keystroke and submits the WHOLE draft once, through
            // {@see submit()}'s existing trim — content is inserted verbatim,
            // with no pre-trim, because the boundary sanitize upstream
            // (ProgramOptions::$sanitizePaste, default ON) is the one place
            // untrusted bytes get stripped. The companion PasteEndMsg carries
            // no payload and stays dropped below, with every other non-KeyMsg.
            //
            // E744 WS3 routes this through the widget's OWN paste arm so the
            // frame stops owning a private copy of the draft-edit law: the
            // widget replaces a live selection before inserting (E736 5.13),
            // and on an empty selection `deleteSelection()` returns the
            // editor unchanged — making the focused no-selection outcome
            // byte-identical to the insertString call this arm used to make.
            // A dropped/unfocused editor answers its paste with the SAME
            // instance, and the fallback below keeps this box's pre-E744
            // contract for that state verbatim: paste lands regardless.
            //
            // Audit 15b-15: a paste that is nothing but the path of an image
            // file - what dropping a screenshot onto most terminals types -
            // becomes an `@` mention of it instead, so the image is attached
            // when the prompt is sent rather than its path sent as prose.
            // The `/new` folder picker takes a pasted path into its path box.
            //
            // C-paste: terminals send a pasted line break as CR (tmux's
            // paste-buffer too), and the parser hands the bytes over raw, as
            // bubbletea does. Every reader below counts lines by LF — the
            // chip threshold and label, the quick-add's one-line test, the
            // text the model is sent — so a CR paste read as ONE line and a
            // 32 KB markdown prompt starting `# ` was taken for a `#` note
            // and never sent. Normalizing once here, before any route is
            // chosen, makes the chip route byte-identical to the verbatim
            // route, whose TextArea::insertString() already applies the same
            // CRLF/CR -> LF rule.
            $content = str_replace(["\r\n", "\r"], "\n", $msg->content);
            if ($this->dirPicker !== null) {
                return [$this->mutate(['dirPicker' => $this->dirPicker->withPaste($content)]), null];
            }
            // The history search takes a paste into its query for the same
            // reason (TUI-2): the overlay owns typing, and the draft behind
            // it must survive the search untouched.
            if ($this->historySearch !== null) {
                return [$this->mutate(['historySearch' => $this->historySearch->withPaste($content)]), null];
            }
            $imagePath = self::pastedImagePath($content);
            if ($imagePath !== null) {
                return [$this->withInput($this->input->insertString($this->mentionFor($imagePath) . ' ')), null];
            }

            // ISS-051: pastes that would bury the box go under a chip. The
            // check sits after the folder picker (a pasted PATH stays a path)
            // and after the image-mention arm (a screenshot path is one
            // short line anyway); everything else that is big gets collapsed.
            if (self::pasteNeedsCollapse($content)) {
                return [$this->withCollapsedPaste($content), null];
            }

            [$pasted] = $this->input->update($content === $msg->content ? $msg : new PasteMsg($content));
            \assert($pasted instanceof TextArea);
            if ($pasted === $this->input) {
                return [$this->withInput($this->input->insertString($content)), null];
            }

            return [$this->withInput($pasted), null];
        }
        if ($msg instanceof ClipboardImagePastedMsg) {
            // Ctrl+V's answer (audit 15b-15): the saved image goes into the
            // draft as an `@` mention at the caret, exactly as a typed or
            // dropped one would, so it is attached on send and visible - and
            // removable - until then.
            if ($msg->path === null) {
                return [$this->mutate(['history' => [...$this->history, Message::notice(Lang::t('chat.clipboard.no_image'))]]), null];
            }

            return [$this->withInput($this->input->insertString($this->mentionFor($msg->path) . ' ')), null];
        }

        // P4-12 CC-3: the recorder's stop Cmd answered — the child has let
        // go of the take, so it goes to the transcriber now. The one case the
        // engine cannot answer kindly is a stop while an EARLIER
        // transcription still holds the latch: `cmd()` returns null and the
        // take would strand its WAV in the cache. That file is audio the user
        // meant to throw away the moment they pressed the chord again, so it
        // is discarded through the recorder's own cancel and the press says
        // so loudly.
        if ($msg instanceof VoiceTakeStoppedMsg) {
            $transcribe = TranscribeCmd::cmd($msg->recording);

            if ($transcribe === null) {
                AudioRecorder::cancel($msg->recording);

                return $this->withSettingsToast(Lang::t('chat.voice.busy'), \SugarCraft\Toast\ToastType::Warning);
            }

            return [$this, $transcribe];
        }

        // C-TUI-6.m (`chat.voice`): the transcriber's answer lands at the
        // caret, exactly beside the clipboard image arm above — inserted,
        // never sent. The user stopped the take, not approved a turn; the
        // transcript is draft material they read, edit and delete before
        // Enter. The engine already bounded what this string can be (its
        // excerpt law), and nothing here logs it: the draft is its only
        // destination.
        if ($msg instanceof VoiceTranscribedMsg) {
            return [$this->withInput($this->input->insertString($msg->text)), null];
        }

        // And the failure is a notice row, the same shape as the no-image
        // refusal above — a take that died should say so in the transcript
        // rather than quietly eat the keystrokes the user just gave it.
        if ($msg instanceof VoiceFailedMsg) {
            return [$this->mutate(['history' => [...$this->history, Message::notice($msg->line)]]), null];
        }

        // E744 WS5: the session picker's load-more edge. The ONLY production
        // source of this Msg in crush is sugar-forms ItemList's
        // arrival-on-last-row rule (a keyboard step, wheel notch, or click
        // that moves the cursor onto the last row of the loaded page while
        // more may exist upstream), raised as Cmd::send and relayed back
        // through the frame by the E744 WS1 wrapper. Consumed while the
        // picker is up; with no picker the signal has no owner and joins
        // every other unhandled Msg below.
        if ($msg instanceof LoadMoreMsg) {
            return $this->handleSessionLoadMore();
        }

        if ($msg instanceof TelemetryRetryTickMsg) {
            // C-SES-4.b: the span-retry tick. subscriptions() armed this tick
            // only while the sink carried a refused batch, and the payload
            // is whatever the sink itself still holds — so the arm is three
            // lines: re-post, answer with no state change, and let the
            // reconcile after drop the timer when the carry queue emptied
            // (a still-refused body keeps it armed, one tick at a time).
            // The instanceof re-check is the same honesty the subscription's
            // gate gives: a sink that is not retryable (NullEventSink, a
            // bare OtelSink) was never supposed to arm this, and is never
            // touched here either.
            if ($this->eventSink instanceof RetryingEventSink) {
                $this->eventSink->tick();
            }

            return [$this, null];
        }

        if ($msg instanceof RemoteFeedPumpMsg) {
            return $this->drainRemoteFeed();
        }

        return null;
    }

    /**
     * Tell the user which messages to delegated runs nobody read: a row here,
     * and for the run's Agent View the message's own row turned into a failed one.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function tellOfLostMessages(?\Closure $cmd): array
    {
        $sent = \SugarCraft\Code\Host\Runs\SentMessages::of($this->agentLive());
        $lost = $sent->waiting() ? $sent->settle() : [];
        if ($lost === []) {
            return [$this, $cmd];
        }
        $cmds = array_map(static fn (\SugarCraft\Code\Host\Runs\LostMessage $message): \Closure => static fn (): AgentMessageSentMsg
            => new AgentMessageSentMsg($message->runId, $message->name, $message->text, AgentMessageSentMsg::FAILED, $message->msgId, $message->reason(), $message->notice()), $lost);

        return [
            $this->mutate(['history' => [...$this->history, ...array_map(static fn (\SugarCraft\Code\Host\Runs\LostMessage $message): Message => Message::notice($message->notice()), $lost)]]),
            Cmd::batch(...($cmd === null ? $cmds : [$cmd, ...$cmds])),
        ];
    }

    /**
     * Queue the next rewake tick while a stop this process started still waits on
     * the daemon. Only a rewake tick re-queues: the subscription's own ticks never
     * start a chain. One chain serves every in-flight stop, so a tick that arrives
     * while the chain runs is a duplicate and queues nothing
     * ({@see \SugarCraft\Code\Background\BackgroundSupervisor::advanceRewakeChain()}).
     */
    private function rewakeWhileStopWaits(BackgroundTickMsg $tick, ?\Closure $cmd): ?\Closure
    {
        if (!$tick->rewake || $this->backgroundSupervisor === null) {
            return $cmd;
        }

        $chain = $this->backgroundSupervisor->advanceRewakeChain($tick->chain);
        if ($chain === null) {
            return $cmd;
        }

        $again = Cmd::tick(
            self::BACKGROUND_STOP_REWAKE_SECONDS,
            static fn (): \SugarCraft\Core\Msg => new BackgroundTickMsg(rewake: true, chain: $chain),
        );

        return $cmd === null ? $again : Cmd::batch($cmd, $again);
    }

    /**
     * The palette's shell rows: Close tab, and its siblings "Close other
     * tabs", "Clear finished agents" and "Detach foreground runs",
     * each a plain Msg for the App, which owns the tabs, the busy-tab guard,
     * the window strip's chips and the status line a detach answers on. A tab
     * row outside a tab deck answers through {@see closeDeckTab()}'s no-deck
     * line; dismissing finished agents and "Set up a provider" need no deck.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function shellPaletteAction(?\SugarCraft\Code\Palette\PaletteAction $action): array
    {
        return match (true) {
            $action === \SugarCraft\Code\Palette\PaletteAction::DismissFinishedAgents => [$this, Cmd::send(new \SugarCraft\Code\App\DismissFinishedAgentsMsg())],
            $action === \SugarCraft\Code\Palette\PaletteAction::DetachForegroundAgents => [$this, Cmd::send(new \SugarCraft\Code\App\DetachForegroundAgentsMsg())],
            $action === \SugarCraft\Code\Palette\PaletteAction::SetUpProvider => [$this, Cmd::send(new \SugarCraft\Code\Tui\FirstRunWizard\OpenFirstRunWizardMsg())],
            $action === \SugarCraft\Code\Palette\PaletteAction::CloseOtherTabs && $this->tabHosted => [$this, Cmd::send(new \SugarCraft\Code\App\Tabs\CloseOtherTabsMsg())],
            default => $this->closeDeckTab(),
        };
    }

    /**
     * The bridge's bookkeeping. One Chat is in front at a time and only that
     * one polls ({@see leavingTheFront()} hands its question back), so a static
     * is the honest single seat, and it must not ride {@see flow}: the relay's
     * memos are display plumbing for another process's questions, not
     * foreground state, and the carry census would have to widen for them.
     * Tests clear the seat through reflection.
     */
    private static ?\SugarCraft\Code\Background\ForegroundAskRelayBridge $relayBridge = null;

    /** @var array<string, \SugarCraft\Code\Backend\PendingAsk> the shown relayed question, keyed "bgId:askId" */
    private static array $relayShown = [];

    /** @var array<string, array{run: string, item: int, keeper: ?string}> label of the shown relayed question, and the conversation that remembers an `always` to it */
    private static array $relayLabels = [];

    /**
     * The TUI permission relay: a background run's permission question
     * surfaces in the normal prompt, labelled with its run and item, and the
     * human's answer rides back to the waiting daemon through the very
     * answer file the serve host writes.
     *
     * It offers what the same question offers in the turn. An `always` is
     * remembered by the run itself, and by the conversation that started it
     * while that is open in one of the tabs ({@see keeperOf()}): what it has
     * allowed already answers the questions of its runs here, before they are
     * put to anybody.
     *
     * @param array<string, \SugarCraft\Code\Permissions\SessionGrants> $openElsewhere {@see BackgroundTickMsg::$openElsewhere}
     */
    private function pumpRelayedPermissionAsks(self $chat, ?\Closure $cmd, array $openElsewhere): array
    {
        $supervisor = $chat->backgroundSupervisor;
        if ($supervisor === null) {
            return [$chat, $cmd];
        }

        $bridge = self::$relayBridge ??= new \SugarCraft\Code\Background\ForegroundAskRelayBridge();

        $asks = [];
        $settled = [];
        $answered = [];
        $live = [];
        foreach ($supervisor->activeSessions() as $session) {
            $bgId = (string) $session->id;
            $live[$bgId] = true;
            // One read of the ask file per run per tick: the open rows and the
            // settled ids come from the same pass.
            [$asks[$bgId], $settled[$bgId]] = $supervisor->permissionRelaySnapshot($bgId);
            $answered[$bgId] = $supervisor->permissionAnswers($bgId);
            if ($asks[$bgId] !== [] && $chat->answersFromGrants($session, $asks[$bgId], $answered[$bgId], $openElsewhere)) {
                $answered[$bgId] = $supervisor->permissionAnswers($bgId);
            }
        }
        foreach ($bridge->knownSessions() as $bgId) {
            if (! isset($live[$bgId])) {
                // A daemon that left took its question with it: the files
                // are gone and nobody waits for an answer anymore.
                $bridge->forgetSession($bgId);
            }
        }

        $plan = $bridge->tick($asks, $settled, $answered, $chat->flow->pendingPermission === null);
        $notices = [];

        $dismissed = $plan['dismissed'];
        if ($dismissed !== null) {
            $key = $dismissed['bgId'] . ':' . $dismissed['askId'];
            // Take the seat down only while it still holds THIS question —
            // the busy-leash never clears somebody else's modal.
            if (($chat->flow->pendingPermission->pendingAsk ?? null) === (self::$relayShown[$key] ?? null)) {
                $chat = $chat->withoutPrompt();
                $label = self::$relayLabels[$key] ?? ['run' => $dismissed['bgId'], 'item' => 0];
                $notices[] = \SugarCraft\Code\Message::notice(\SugarCraft\Code\Lang::t(
                    'chat.permission.relay_withdrawn',
                    ['run' => $label['run'], 'item' => (string) $label['item']],
                ));
            }
            unset(self::$relayShown[$key], self::$relayLabels[$key]);
        }

        $arm = $plan['arm'];
        if ($arm !== null) {
            [$chat, $cmd] = $this->armRelayedPermissionAsk($chat, $arm, $cmd, $openElsewhere);
        }

        if ($notices !== []) {
            $chat = $chat->mutate(['history' => [...$chat->history, ...$notices]]);
        }

        return [$chat, $cmd];
    }

    /** What this conversation has allowed for its session. */
    public function sessionGrants(): \SugarCraft\Code\Permissions\SessionGrants
    {
        return new \SugarCraft\Code\Permissions\SessionGrants($this->currentSessionId, $this->permissionGrants, $this->policySessionGrants, $this->projectRoot());
    }

    /**
     * The conversation that started $run, when it is open in this tab or in
     * another and what is allowed for it holds for the run too; null when only
     * the run itself can remember an answer.
     *
     * @param array<string, \SugarCraft\Code\Permissions\SessionGrants> $openElsewhere
     */
    private function keeperOf(?\SugarCraft\Code\Background\BackgroundSession $run, array $openElsewhere): ?\SugarCraft\Code\Permissions\SessionGrants
    {
        $parent = $run?->parentSessionId();
        $keeper = $parent === null ? null : ($parent === $this->currentSessionId ? $this->sessionGrants() : $openElsewhere[$parent] ?? null);

        return $run !== null && $keeper?->holdFor($run) === true ? $keeper : null;
    }

    /** What this session allows once $ask was answered `always`, as {@see mutate()} takes it. */
    private function grantsWith(\SugarCraft\Code\Backend\PendingAsk $ask, ?string $scope): array
    {
        return $ask->isGateAlone()
            ? ['permissionGrants' => $this->permissionPrompt()->enginePathGrants($this->permissionGrants, $ask, $scope)]
            : ['policySessionGrants' => ($this->policySessionGrants ?? \SugarCraft\Code\Permissions\PolicyPathGrants::new())->withSubjects($ask->policyScope ?? [], $scope ?? '')];
    }

    /** Tell the conversation of another tab what was allowed for its run; null when the run alone remembers it. */
    private function grantElsewhere(\SugarCraft\Code\Backend\PendingAsk $ask, ?string $scope, string $notice): ?\Closure
    {
        $keeper = $this->permissionKeeper();

        return $keeper === null ? null : Cmd::send(new \SugarCraft\Code\App\SessionGrantMsg($keeper, $ask, $scope, $notice));
    }

    /**
     * Answer those of $asks that an `always` of the conversation that started
     * $session covers, as one of its running turn is answered.
     *
     * @param list<array<string, mixed>> $asks    the open questions of $session
     * @param list<array<string, mixed>> $answers what was answered of them already
     * @param array<string, \SugarCraft\Code\Permissions\SessionGrants> $openElsewhere
     */
    private function answersFromGrants(\SugarCraft\Code\Background\BackgroundSession $session, array $asks, array $answers, array $openElsewhere): bool
    {
        $keeper = $this->keeperOf($session, $openElsewhere);
        if ($keeper === null) {
            return false;
        }

        $given = false;
        foreach ($asks as $row) {
            $token = (string) ($row['askToken'] ?? '');
            foreach ($answers as $answer) {
                if ($answer['askId'] === $row['askId'] && ($answer['askToken'] ?? '') === $token) {
                    continue 2;
                }
            }
            $ask = \SugarCraft\Code\Background\BackgroundPermissionRelay::question($row, static function (): void {});
            if ($ask !== null && $keeper->answer($ask)) {
                $given = $this->backgroundSupervisor?->answerPermissionAsk($session->id, $ask->askId, \SugarCraft\Code\Permissions\PermissionReply::Once->value, '', $token) === true || $given;
            }
        }

        return $given;
    }

    /**
     * Turn one open ask row into the shown question. The row's own fields
     * drive everything; the label is display data only. The settle closure
     * mirrors the serve host: the answer goes back as it was given, a take-down
     * nobody answered writes no answer row, and the bridge seat is freed
     * either way so the next question in line can have it.
     *
     * @param array{bgId: string, askId: string, token: string, row: array<string, mixed>} $arm
     * @param array<string, \SugarCraft\Code\Permissions\SessionGrants> $openElsewhere
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function armRelayedPermissionAsk(self $chat, array $arm, ?\Closure $cmd, array $openElsewhere): array
    {
        $supervisor = $chat->backgroundSupervisor;
        $bridge = self::$relayBridge;
        \assert($supervisor !== null && $bridge !== null);
        $row = $supervisor->session($arm['bgId'])?->askShown($arm['row']) ?? $arm['row'];
        $askId = $arm['askId'];
        $key = $arm['bgId'] . ':' . $askId;

        $settle = function (\SugarCraft\Code\Events\PermissionResolved $resolved) use ($supervisor, $bridge, $arm, $key): void {
            unset(self::$relayShown[$key], self::$relayLabels[$key]);
            $bridge->confirmTakenDown($arm['bgId'], $arm['askId']);
            if ($resolved->cancelled || $resolved->reply === null) {
                // Never answer a question nobody decided: the daemon keeps
                // its own patience bound and settles its side meanwhile.
                return;
            }
            // Bound to the asking the human SAW: a re-issue (fresh token)
            // that landed after the modal went up is a new question, and the
            // supervisor refuses to stamp this answer onto it.
            $supervisor->answerPermissionAsk($arm['bgId'], $arm['askId'], $resolved->reply->value, $resolved->note, $arm['token'], $resolved->byUser, $resolved->scope, $resolved->pattern);
        };

        $ask = \SugarCraft\Code\Background\BackgroundPermissionRelay::question($row, $settle);
        if ($ask === null) {
            $bridge->confirmTakenDown($arm['bgId'], $askId);

            return [$chat, $cmd];
        }

        $label = \SugarCraft\Code\Lang::t(
            'chat.permission.relayed_label',
            ['run' => (string) ($row['run'] ?? $arm['bgId']), 'item' => (string) ((int) ($row['item'] ?? 1))],
        );
        $armed = $chat->permissionPrompt()->armAsk(
            new \SugarCraft\Code\App\PermissionRequestMsg(
                \SugarCraft\Code\Message::assistant(''),
                new \SugarCraft\Code\ToolCall(
                    (string) ($row['tool'] ?? ''),
                    \is_array($row['arguments'] ?? null) ? $row['arguments'] : [],
                    (string) ($row['toolCallId'] ?? ''),
                ),
                $label . "\n" . (string) ($row['reason'] ?? ''),
                $chat->generation,
                $ask,
            ),
            $chat->generation,
            $chat->history,
            $chat->agentLive(),
        );
        if ($armed === null) {
            $bridge->confirmTakenDown($arm['bgId'], $askId);

            return [$chat, $cmd];
        }

        // No parked promise rides this seat, and the turn is not in
        // flight: a daemon's question must never hold the foreground
        // hostage — the settle closure is the answer channel.
        $chat = $chat->mutate([
            'pendingPermission' => $armed->ask,
            'permissionStage' => \SugarCraft\Code\Permissions\PermissionPromptStage::Armed,
            'permissionScroll' => 0,
            'permissionPolicyDirArmed' => null,
            'permissionDeferred' => null,
            'keyHelp' => null,
        ]);
        self::$relayShown[$key] = $ask;
        self::$relayLabels[$key] = [
            'run' => (string) ($row['run'] ?? $arm['bgId']),
            'item' => (int) ($row['item'] ?? 1),
            'keeper' => $chat->keeperOf($supervisor->session($arm['bgId']), $openElsewhere)?->sessionId,
        ];
        $chat->dispatchOutboundWebhook(\SugarCraft\Code\Automation\WebhookEvent::permissionAsked(
            (string) ($chat->currentSessionId ?? ''),
            $ask->tool,
        ));

        return [$chat, $cmd ?? $chat->terminalNotification($armed->notifyTitle)];
    }

    /**
     * Whether the prompt up is a relayed background question — the modal
     * then names `x` as stopping THAT run, not the foreground turn.
     */
    public function permissionRelayed(): bool
    {
        return $this->relayedSeatKey() !== null;
    }

    /**
     * The conversation that remembers an `always` to the question that is up:
     * this one, or for a background run the one that started it ({@see keeperOf()}).
     */
    private function permissionKeeper(): ?string
    {
        $key = $this->relayedSeatKey();

        return $key === null ? $this->currentSessionId : (self::$relayLabels[$key]['keeper'] ?? null);
    }

    /** Whether an `always` to the question that is up holds for the background run that asked, and for nothing else. */
    public function permissionHoldsForRun(): bool
    {
        return $this->permissionRelayed() && $this->permissionKeeper() === null;
    }

    /**
     * `x`: refuse AND stop whatever asked. A foreground question soft-cancels
     * the turn in flight, so it ends at the next step boundary instead of
     * the model trying something else (a turn that cannot stop softly just
     * refuses). A relayed background question belongs to a run the
     * foreground turn knows nothing about: the refusal goes back to that
     * run's daemon and the stop goes to that run — the foreground turn is
     * never touched.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function rejectAndStop(): array
    {
        $key = $this->relayedSeatKey();
        if ($key === null) {
            if ($this->inFlightCancellation !== null) {
                \SugarCraft\Code\Permissions\StopAtRefusal::begin($this->inFlightCancellation);
                $this->inFlightCancellation->cancelSoft();
            }

            return $this->answerPermission(\SugarCraft\Code\Permissions\PermissionReply::Reject, 'The user refused this call and stopped the turn.');
        }

        [$bgId] = \explode(':', $key, 2);
        [$chat] = $this->answerPermission(\SugarCraft\Code\Permissions\PermissionReply::Reject, 'The user refused this call and stopped the background run.');

        return [$chat, Cmd::promise(\SugarCraft\Code\Host\Commands\BackgroundCommand::stopThunk($this->backgroundSupervisor, $bgId))];
    }

    /**
     * Chat's own tool path is about to put its question up. A relayed
     * background question on the seat is not answered, cancelled or lost:
     * it goes back to the head of the relay line, still open in its daemon's
     * ask file, and the next free tick puts it up again. Without this the
     * bridge would keep a seat nothing shows, and every later relayed
     * question would wait out the daemon's own patience bound.
     */
    private function parkRelayedSeat(): void
    {
        $key = $this->relayedSeatKey();
        if ($key === null || self::$relayBridge === null) {
            return;
        }

        [$bgId, $askId] = \explode(':', $key, 2);
        self::$relayBridge->requeueShown($bgId, $askId);
        unset(self::$relayShown[$key], self::$relayLabels[$key]);
    }

    /**
     * This Chat as its tab leaves the front. The tab in front reads the
     * runtime notices and polls the background runs, so a question of such a
     * run goes back in line for it: left here, no later question could be
     * shown, and one its run withdrew would stay up.
     */
    public function leavingTheFront(): self
    {
        $chat = $this->withNoticeDrain(false);
        if ($this->relayedSeatKey() === null) {
            return $chat;
        }
        $this->parkRelayedSeat();

        return $chat->withoutPrompt();
    }

    /** The prompt down and a draft its scope editor held back in the box; whoever calls settles the question. */
    private function withoutPrompt(): self
    {
        return $this->closingScopeEditor()->mutate([
            'pendingPermission' => null,
            'permissionStage' => \SugarCraft\Code\Permissions\PermissionPromptStage::Armed,
            'permissionDeferred' => null,
            'permissionPolicyDirArmed' => null,
            'pendingPermissionJobs' => [],
        ]);
    }

    /** The "bgId:askId" of the relayed question on the seat, or null. */
    private function relayedSeatKey(): ?string
    {
        $ask = $this->flow->pendingPermission?->pendingAsk;
        if ($ask === null) {
            return null;
        }

        $key = \array_search($ask, self::$relayShown, true);

        return \is_string($key) ? $key : null;
    }
}
