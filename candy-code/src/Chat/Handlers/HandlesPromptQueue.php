<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat\Handlers;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Chat\QueuedPrompt;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Core\Cmd;

/**
 * The prompt queue: what a line sent while a turn runs becomes (steered in,
 * queued behind it, or refused), and how the queue is released once the turn
 * ends. Lives in a trait so the ratcheted src/Chat.php stays under its line
 * ceiling (tests/Support/SourceSizeRatchetTest.php); it reads and writes the
 * same Chat properties, so behavior is unchanged by the move.
 */
trait HandlesPromptQueue
{
    /**
     * Prompts typed and sent while a turn was in flight, oldest first — see the
     * constructor param's docblock.
     *
     * {@see \SugarCraft\Code\Renderer::renderStatusBar()} reads this so the count sits beside the
     * "thinking…" spinner: a queued message the user cannot see is a lost
     * message, and the transcript notice {@see enqueuePrompt()} writes scrolls
     * away while the status bar does not. A steer the running turn has
     * already read is no longer waiting, so it is not counted.
     *
     * @return list<string>
     */
    public function queuedPrompts(): array
    {
        return array_map(static fn (QueuedPrompt $e): string => $e->text, $this->queuedEntries());
    }

    /**
     * The entries still waiting to go out, oldest first — what the outbox
     * above the input draws ({@see \SugarCraft\Code\Tui\Outbox}).
     *
     * @return list<QueuedPrompt>
     */
    public function queuedEntries(): array
    {
        return array_values(array_filter(
            array_map(QueuedPrompt::of(...), $this->queuedPrompts),
            static fn (QueuedPrompt $e): bool => !$e->delivered(),
        ));
    }

    /**
     * A line submitted while a turn runs. The classification is
     * {@see \SugarCraft\Code\Host\TurnController::midTurnRoute()}'s, shared
     * with a headless host: bare `/exit`/`/quit` quit (Ctrl+C already quits
     * mid-turn), `/workflow pause|status|view` controls a running workflow, a
     * built-in command runs, is queued or is refused by its
     * {@see \SugarCraft\Code\Commands\Specs\MidTurnPolicy}, a command file is
     * a prompt and is queued, a `!cmd` (roadmap 5.14g) waits its turn —
     * steering it in would hand the agent the text `!git status` to
     * interpret — and anything else is delivered as Enter delivers it.
     * Roadmap 1.C-3 (decision D6): Enter mid-turn STEERS the running turn —
     * the agent reads the message at its next step boundary, after the
     * step's calls ran — and Tab queues it for after the turn
     * ({@see queueOwnsTab()}). The `queueMode` setting (roadmap N-P4g) can
     * make Enter queue, or steer with `interrupt`, which also skips the
     * step's unstarted calls ({@see \SugarCraft\Code\Backend\QueueMode::onEnter()}).
     *
     * The settings view (roadmap N-P1) also opens from its pane and the F10
     * menu row without reaching this method; a typed `/settings` runs here
     * because its policy is Run.
     *
     * @return array{0:self,1:?\Closure}
     */
    private function midTurnSubmit(string $text, bool $fromPaste): array
    {
        $exit = $text === '/exit' || $text === '/quit';

        // While a workflow run holds the turn, its command family answers at
        // the run's own door, not the generic policy: only `pause|status`
        // pass, and every other `/workflow` form — including the view-only
        // list and the plan-carrying verbs that would otherwise queue behind
        // their own run — keeps the pre-control shape and is refused.
        return match ($this->workflowRunRefusesForm($text)
            ? \SugarCraft\Code\Host\TurnController::ROUTE_REFUSE_COMMAND
            : $this->turnController()->midTurnRoute(
            $text,
            // Only consulted past the `/exit` arm, so it is read lazily.
            !$exit && $this->isWorkflowControlDuringWorkflowTurn($text),
            \SugarCraft\Code\Host\SubmitOptions::new(),
            !$exit && str_starts_with($text, '/') && $this->resolveCustomCommand($text) !== null,
        )) {
            \SugarCraft\Code\Host\TurnController::ROUTE_QUIT => [$this, Cmd::quit()],
            \SugarCraft\Code\Host\TurnController::ROUTE_WORKFLOW_CONTROL => $this->handleWorkflowCommand($text),
            \SugarCraft\Code\Host\TurnController::ROUTE_REFUSE_COMMAND => $this->refuseInFlightCommand($text),
            // A view-only command answers now with UI-only rows and leaves
            // the turn running; `/btw` (roadmap 5.14b) is the same shape.
            \SugarCraft\Code\Host\TurnController::ROUTE_RUN_COMMAND => $this->runBesideTurn($text),
            \SugarCraft\Code\Host\TurnController::ROUTE_SIDE_QUESTION => $this->handleBtwCommand($text),
            \SugarCraft\Code\Host\TurnController::ROUTE_QUEUE_COMMAND => $this->enqueuePrompt($text, $fromPaste, QueuedPrompt::COMMAND),
            \SugarCraft\Code\Host\TurnController::ROUTE_STEER => $this->steerPrompt($text, false, $fromPaste),
            \SugarCraft\Code\Host\TurnController::ROUTE_INTERRUPT => $this->steerPrompt($text, true, $fromPaste),
            default => $this->enqueuePrompt($text, $fromPaste),
        };
    }

    /**
     * Whether $text is a `/workflow` form that the live run refuses to answer
     * beside itself. The two control verbs are let through by
     * {@see isWorkflowControlDuringWorkflowTurn()} before this is consulted;
     * everything else in the family — reads included — is refused until the
     * run reports, so no listing can interleave with the run's own rows and
     * no queued `run`/`resume` can surprise its author the second the first
     * run ends. A custom `workflow.md` is a prompt and the prompt path
     * decides, same as the control arm's carve-out.
     */
    private function workflowRunRefusesForm(string $text): bool
    {
        if (!$this->workflowTurnInFlight) {
            return false;
        }

        $tokens = self::commandTokens($text);
        if ($tokens[0] !== '/workflow' || \in_array($tokens[1] ?? '', ['pause', 'status', 'view'], true)) {
            return false;
        }

        return $this->resolveCustomCommand($text) === null;
    }

    /**
     * Run the view-only command $text beside the running turn
     * ({@see \SugarCraft\Code\Commands\Specs\MidTurnPolicy::Run}). The turn
     * stays exactly as it was: {@see applyCommandResult()} releases the turn
     * for any result that does not hold it, which is right at idle and would
     * orphan the running turn here, so the flag is put back.
     *
     * @return array{0:self,1:?\Closure}
     */
    private function runBesideTurn(string $text): array
    {
        $ran = $this->dispatchCommand($text);
        if ($ran === null) {
            return $this->refuseInFlightCommand($text);
        }

        return [$ran[0]->inFlight ? $ran[0] : $ran[0]->mutate(['inFlight' => true]), $ran[1]];
    }

    /**
     * Hold a prompt the user sent while a turn was running, to be dispatched by
     * {@see releaseQueuedPrompts()} when that turn ends.
     *
     * The draft is CONSUMED (the box empties, exactly as a real send empties it)
     * because from the user's point of view the message has been sent — it is
     * simply waiting its turn. That is what the report asked for; a send that
     * left the text in the box would read as a send that failed.
     *
     * Role::System for the notice, and that is a measured constraint rather than
     * a style choice: {@see Backend\EngineBackend::toTypedMessages()} maps
     * Role::Assistant to an AssistantMessage and {@see Providers\VertexProvider}'s
     * Anthropic path renders it as an `assistant` turn, i.e. a PREFILL the
     * provider continues instead of an instruction it reads. This notice lands
     * AFTER the running turn's user message, so an assistant role here would
     * prefill the very reply that is in flight. Same rule
     * {@see scheduleParkedCompaction()} follows for the same reason.
     *
     * NOT echoed as a Message::user(): a second user turn appended before the
     * first one's reply would leave the reply attached to the wrong prompt in the
     * pair grouping {@see Context\ContextCompactor} builds. The quoted excerpt in
     * the notice is the in-order record, the outbox above the input
     * ({@see \SugarCraft\Code\Tui\Outbox}) shows the full line until it goes out,
     * and {@see Renderer::renderStatusBar()} carries the live count.
     *
     * $fromPaste rides the entry so its release still knows the text came
     * from a paste chip (C-paste): a released paste is never a `#` note.
     *
     * @return array{0:self,1:?\Closure}
     */
    private function enqueuePrompt(string $text, bool $fromPaste = false, string $kind = QueuedPrompt::FOLLOWUP): array
    {
        $entry = QueuedPrompt::new($text)->withKind($kind)->withFromPaste($fromPaste);
        $waiting = count($this->queuedPrompts()) + 1;

        return $this->withQueuedEntry($entry, $kind === QueuedPrompt::COMMAND
            ? $this->turnController()->commandQueuedNotice($waiting, $text)
            : $this->turnController()->queuedNotice($waiting, $text));
    }

    /**
     * Run the command line $text, chosen from a list rather than typed, or
     * hold it until the running turn settles, as typing a command of the Queue
     * policy does. The draft is the user's own and stays.
     *
     * @return array{0:self,1:?\Closure}
     */
    public function runOrQueueCommand(string $text): array
    {
        if (!$this->inFlight) {
            return $this->runCommand($text);
        }

        return [$this->enqueuePrompt($text, kind: QueuedPrompt::COMMAND)[0]->mutate(['input' => $this->input]), null];
    }

    /**
     * $entry appended to the queue, with $notice as its transcript record,
     * and the box consumed.
     *
     * @return array{0:self,1:?\Closure}
     */
    private function withQueuedEntry(QueuedPrompt $entry, string $notice): array
    {
        return [$this->mutate([
            'queuedPrompts' => [...$this->queuedPrompts, $entry],
            'inputBuf' => '',
            'history' => [...$this->history, Message::notice($notice)],
        ]), null];
    }

    /**
     * Steer a prompt sent mid-turn into the RUNNING turn (roadmap 1.C-3): the
     * turn's own handle ({@see CancellationSource::steer()}) carries it to the
     * forked turn's parent, which writes it down as a `steer` frame, and the
     * engine loop appends it at its next step boundary, after every call of
     * the current step has run — Task launches included, so nothing the
     * model already asked for is skipped. $interrupt (queueMode `interrupt`)
     * is the opt-in exception: the step's calls that have not started are
     * skipped so the message is read first; a running call still finishes.
     *
     * NEVER LOST. The text is ALSO held on {@see $queuedPrompts}, exactly as
     * {@see enqueuePrompt()} holds a follow-up: when the turn settles,
     * {@see releaseQueuedPrompts()} drops it if the turn delivered it (the
     * settled transcript carries its `[steering]` row) and otherwise sends it
     * as the next prompt — a steer that arrived after the turn's last step
     * boundary, or a turn that could not take one, ends up exactly where a
     * queued message would have.
     *
     * A turn whose handle refuses the steer (it is already stopping) or that
     * is not an engine turn is simply queued.
     *
     * @return array{0:self,1:?\Closure}
     */
    private function steerPrompt(string $text, bool $interrupt = false, bool $fromPaste = false): array
    {
        $steerId = $this->backend instanceof Backend\InteractiveTurn
            ? $this->inFlightCancellation?->steer($text, $interrupt)
            : null;
        if ($steerId === null) {
            return $this->enqueuePrompt($text, $fromPaste);
        }

        return $this->withQueuedEntry(
            QueuedPrompt::new($text)->withSteerId($steerId)->withFromPaste($fromPaste),
            $this->turnController()->steeringNotice($text, $interrupt),
        );
    }

    /**
     * Read the running turn's delivery receipts (`steer_ack`, recorded on its
     * {@see CancellationSource}) and mark each steer the turn has now read:
     * it leaves the outbox and the status-bar count at once instead of at
     * the turn's end, and the transcript gains a `↪ steered at step N` row
     * carrying the user's whole message where it landed. Called on each
     * step event — the child acknowledges at the top of a step, ahead of
     * that step's event on the same socket.
     *
     * The row is UI-only: the model already has the hidden `[steering]` row.
     * The entry stays on the queue, marked, so the settle can still account
     * for that hidden row ({@see releaseQueuedPrompts()}).
     *
     * $step is the step that just started. The turn child drains its inbox
     * at the top of a step, before that step's event, so a background result
     * the running turn has taken ({@see queuedAnnouncement()}) is marked as
     * delivered at $step the same way, with its own UI-only row.
     */
    private function withDeliveredSteersNoted(?int $step = null): static
    {
        $receipts = $this->inFlightCancellation?->acknowledgedSteers() ?? [];
        $inbox = $step === null ? null : $this->backgroundResultInbox();
        if (($receipts === [] && $inbox === null) || $this->queuedPrompts === []) {
            return $this;
        }

        $queue = [];
        $rows = [];
        foreach ($this->queuedPrompts as $raw) {
            $entry = QueuedPrompt::of($raw);
            $at = $entry->steerId === null ? null : ($receipts[$entry->steerId] ?? null);
            if ($at !== null && !$entry->delivered()) {
                $entry = $entry->withDeliveredAtStep($at);
                $rows[] = Message::user(Lang::t('host.turn.steered', ['step' => $at, 'text' => $entry->text]))->withUiOnly();
            } elseif ($step !== null && $inbox !== null && $entry->backgroundResultId !== null
                && !$entry->delivered() && !$inbox->holds($entry->backgroundResultId)
            ) {
                $entry = $entry->withDeliveredAtStep($step);
                $rows[] = Message::user(Lang::t('chat.background.delivered', ['step' => $step]))->withUiOnly();
            }
            $queue[] = $entry;
        }

        return $rows === [] ? $this : $this->mutate([
            'queuedPrompts' => $queue,
            'history' => [...$this->history, ...$rows],
        ]);
    }

    /**
     * Whether a bare Tab QUEUES the draft for after the running turn
     * (roadmap 1.C-3, `chat.queue`) — the follow-up half of "Enter steers,
     * Tab queues" (Codex, nanobot). Only mid-turn, with a draft that would be
     * sent or queued (not a slash command whose policy runs or refuses it
     * mid-turn), and only when
     * neither completion owns Tab and no modal is up — the same reachability
     * contract as {@see slashMenuOwnsTab()}: the shell yields Tab on exactly
     * this predicate, so a yielded Tab always lands on a live arm.
     */
    public function queueOwnsTab(): bool
    {
        $draft = trim($this->inputBuf);

        return $this->inFlight
            && $draft !== ''
            && (!str_starts_with($draft, '/') || $this->isSlashMessage($draft) || $this->queuesMidTurn($draft))
            && $this->keyHelp === null
            && $this->flow->pendingPermission === null
            && $this->palette === null
            && $this->sessionPicker === null
            && $this->dirPicker === null
            && $this->historySearch === null
            && !$this->slashMenuOwnsTab()
            && !$this->mentionOwnsTab();
    }

    /** Whether $draft starts with a slash and is a message all the same: a path, `//text`. */
    private function isSlashMessage(string $draft): bool
    {
        return \SugarCraft\Code\Host\TurnController::isSlashProse($draft) && $this->resolveCustomCommand($draft) === null;
    }

    /** Whether the `/` draft $draft is a command the queue holds mid-turn. */
    private function queuesMidTurn(string $draft): bool
    {
        return $this->turnController()->midTurnRoute(
            $draft,
            false,
            \SugarCraft\Code\Host\SubmitOptions::new(),
            $this->resolveCustomCommand($draft) !== null,
        ) === \SugarCraft\Code\Host\TurnController::ROUTE_QUEUE_COMMAND;
    }

    /**
     * Hold the draft as a follow-up for after the running turn (`chat.queue`).
     *
     * @return array{0:self,1:?\Closure}
     */
    private function queueDraft(): array
    {
        $expanded = $this->expandPasteChips($this->inputBuf);
        $text = trim($expanded);

        return $this->enqueuePrompt(
            $text,
            $expanded !== $this->inputBuf,
            str_starts_with($text, '/') && !$this->isSlashMessage($text) ? QueuedPrompt::COMMAND : QueuedPrompt::FOLLOWUP,
        );
    }

    /**
     * The prompt queue with the settled background results $announcements
     * added, and the notice to show, or the queue unchanged and no notice
     * when there are none.
     *
     * Idle, the entry is the bundled text, sent as a turn at once. While a
     * turn runs, the text is ALSO left in the session's
     * {@see Backend\BackgroundResultInbox}, which the running turn drains at
     * its next step boundary: a turn busy for many steps acts on a finished
     * background run without waiting to end first. The queue keeps the entry
     * either way, like a steer, so the settle can send what the turn never
     * read ({@see withoutDeliveredBackgroundResults()}). With no inbox (no
     * engine session, no owned home, a write that failed) the result simply
     * waits for the turn to end.
     *
     * ONE BATCH PER BOUNDARY. Results that settle on different polls before
     * the turn reaches its next boundary are joined: an earlier result the
     * turn has not taken yet is withdrawn and posted again together with the
     * new ones, so the boundary reads every one of them in one row, and the
     * fallback entry stays one entry. One the turn already took cannot be
     * withdrawn, so the new results are posted on their own.
     *
     * The sessions $sessionIds settled with these results keep them in their
     * index records until they are handed over
     * ({@see \SugarCraft\Code\Background\SettledRecord}): at once when the
     * running turn's inbox took them, which is on disk; otherwise the entry
     * carries the ids and {@see releaseQueuedPrompts()} releases the records
     * when a turn carrying it starts.
     *
     * @param list<string> $announcements
     * @param list<string> $sessionIds
     * @return array{0: list<string|QueuedPrompt>, 1: ?Message}
     */
    private function queuedAnnouncement(array $announcements, array $sessionIds = []): array
    {
        $queue = $this->queuedPrompts;
        if ($announcements === []) {
            // Settled with nothing to announce (a heartbeat that found nothing).
            $this->backgroundSupervisor?->markAnnounced(...$sessionIds);

            return [$queue, null];
        }
        $text = implode("\n\n", $announcements);
        $held = QueuedPrompt::announcement($text)->withAnnouncedSessionIds($sessionIds);
        if (!$this->inFlight) {
            return [[...$queue, $held], null];
        }

        $count = count($announcements);
        $inbox = $this->backgroundResultInbox();
        $id = null;
        if ($inbox !== null) {
            foreach ($queue as $i => $raw) {
                $waiting = QueuedPrompt::of($raw);
                if ($waiting->backgroundResultId !== null && !$waiting->delivered() && $inbox->withdraw($waiting->backgroundResultId)) {
                    // Not taken yet: it goes again, at the same boundary as the new ones.
                    $text = $waiting->text . "\n\n" . $text;
                    unset($queue[$i]);
                    $queue = array_values($queue);
                    break;
                }
            }
            try {
                $id = $inbox->post($text);
            } catch (\RuntimeException) {
                // The inbox could not be written: the queue alone still delivers it.
            }
        }
        $notice = Message::notice(match (true) {
            $id === null && $count === 1 => Lang::t('chat.background.after_turn.one'),
            $id === null => Lang::t('chat.background.after_turn.other', ['count' => $count]),
            $count === 1 => Lang::t('chat.background.into_turn.one'),
            default => Lang::t('chat.background.into_turn.other', ['count' => $count]),
        });

        if ($id !== null) {
            $this->backgroundSupervisor?->markAnnounced(...$sessionIds);

            return [[...$queue, QueuedPrompt::announcement($text)->withBackgroundResultId($id)], $notice];
        }

        return [[...$queue, QueuedPrompt::announcement($text)->withAnnouncedSessionIds($sessionIds)], $notice];
    }

    /**
     * The session's background result inbox, or null when the backend has no
     * engine session to name one by.
     *
     * Named by the id the TURN runs as, not by the backend Chat holds: the
     * launch builds that backend with no session, and each turn's backend is
     * given {@see $currentSessionId} only at dispatch
     * ({@see \SugarCraft\Code\Host\TurnRunner::backendForTurn()}). Asking the
     * held backend answered null in every live session, so no result was
     * ever posted and each one waited for the turn to end.
     */
    private function backgroundResultInbox(): ?Backend\BackgroundResultInbox
    {
        if (!$this->backend instanceof Backend\EngineBackend) {
            return null;
        }
        $sessionId = $this->currentSessionId ?? $this->backend->sessionId();

        return $sessionId === null ? null : Backend\BackgroundResultInbox::forSession($sessionId);
    }

    /**
     * $queue with each background result the running turn left untaken
     * withdrawn from its inbox, so no later turn reads it too, and turned
     * into a plain follow-up that goes out now; one the turn did read is
     * dropped.
     *
     * Read means the history carries its delivered row
     * ({@see Backend\BackgroundResultInbox::content()}), hidden, as the
     * settled transcript folds it in. A result the turn took but whose
     * transcript never came back (a hard cancel) has no such row, so it is
     * sent again: the conversation the next turn sends never had it. Each row
     * accounts for one entry, and the whole history is searched, not just
     * the last turn, because a result held across a cancel that does not
     * release the queue may be read by a later turn. A result's text names
     * its session and settle, so the same bytes do not recur.
     *
     * @param list<string|QueuedPrompt> $queue
     * @return list<string|QueuedPrompt>
     */
    private function withoutDeliveredBackgroundResults(array $queue): array
    {
        $inbox = null;
        $delivered = null;
        $kept = [];
        $changed = false;
        foreach ($queue as $entry) {
            if (!$entry instanceof QueuedPrompt || $entry->backgroundResultId === null) {
                $kept[] = $entry;
                continue;
            }
            $changed = true;
            $inbox ??= $this->backgroundResultInbox();
            if ($inbox === null || !$inbox->withdraw($entry->backgroundResultId)) {
                if ($delivered === null) {
                    $delivered = [];
                    foreach ($this->history as $row) {
                        if ($row->role === \SugarCraft\Code\Role::User && !$row->userVisible) {
                            $delivered[$row->content] = ($delivered[$row->content] ?? 0) + 1;
                        }
                    }
                }
                $row = Backend\BackgroundResultInbox::content($entry->text);
                if (($delivered[$row] ?? 0) > 0) {
                    $delivered[$row]--;
                    continue;
                }
            }
            $kept[] = QueuedPrompt::announcement($entry->text);
        }

        return $changed ? $kept : $queue;
    }

    /**
     * $queue without the entries the turn that just settled delivered as
     * steers (roadmap 1.C-3).
     *
     * A delivered steer is a hidden user row of exactly
     * {@see Backend\SocketSteerInbox::content()}'s bytes, folded into the
     * history from the turn's transcript. Only the rows AFTER the turn's own
     * prompt — the last user row the transcript shows — are counted, so a
     * steer an earlier turn delivered cannot swallow the same words queued
     * now; each delivered row cancels one queued entry.
     *
     * @param list<string|QueuedPrompt> $queue
     * @param list<Message>             $history
     * @return list<string|QueuedPrompt>
     */
    private static function withoutDeliveredSteers(array $queue, array $history): array
    {
        return \SugarCraft\Code\Host\TurnController::withoutDeliveredSteers($queue, $history);
    }

    /**
     * Refuse, VISIBLY, a slash command submitted while a turn is running whose
     * {@see \SugarCraft\Code\Commands\Specs\MidTurnPolicy} is Refuse — or a
     * Run command whose handler declined the spelling.
     *
     * WHY REFUSED AND NOT QUEUED for these: a queued `/clear` or `/rewind`
     * would run minutes later against a transcript the user is reading and
     * delete the reply they had just started on. "Not now" is the honest
     * answer; "later, silently" is not. The commands that are safe to run
     * later (`/compact`, `/model`) carry the Queue policy instead, and the
     * view-only ones run beside the turn.
     *
     * Refuse is the DEFAULT policy, so an unclassified built-in, an unknown
     * `/word` and the leading-slash-less `mcp auth …` spelling land here: a
     * new command is refused mid-turn until its spec decides otherwise.
     *
     * Bare `/exit` and `/quit` are the caller's, not here: they still quit
     * mid-turn ({@see midTurnSubmit()}), because they end the process and so
     * have no state left to corrupt — and Ctrl+C already quits mid-turn.
     *
     * THE DRAFT IS KEPT. Nothing is lost: the line is still in the box, so Enter
     * once the turn settles runs it, and the notice says so. A word no command
     * has would not run then either: that notice names the nearest one instead.
     *
     * @return array{0:self,1:?\Closure}
     */
    private function refuseInFlightCommand(string $text): array
    {
        return [$this->mutate([
            'history' => [...$this->history, Message::notice(
                $this->unknownSlashNotice($text) ?? $this->turnController()->inFlightCommandNotice($text),
            )],
        ]), null];
    }

    /**
     * Dispatch whatever {@see enqueuePrompt()} is holding, now that the turn it
     * was queued behind has ended.
     *
     * INERT unless there is a queue: with `$queuedPrompts` empty — which is every
     * pre-existing state — this returns its argument's two values unchanged.
     *
     * THROUGH {@see submit()}, NOT {@see dispatchTurn()}. dispatchTurn()'s
     * docblock warns that a third caller is where the generation stamp, the
     * {@see Backend\CancellationSource}, the checkpoint or the title Cmd goes
     * missing — and submit() adds four more things a typed prompt gets and a
     * queued one must not silently lose: the spend cap, the idle-compaction
     * nudge, and the 85%/95% context tiers. A queued prompt is a typed prompt
     * that waited, so it goes through the same door: the text is seeded into
     * `inputBuf` and submit() runs unchanged.
     *
     * WHY A LOOP. Draining exactly one entry per settle would strand the rest
     * whenever the first one does not start a turn — the spend cap refuses and
     * clears `inFlight`, and then nothing would ever settle again to release
     * entry two. The loop re-reads `$chat` each pass, so it stops the moment a
     * turn IS in flight (the ordinary case: entry one dispatches, the rest wait
     * for its settle) and is bounded by the queue's length either way, since
     * every pass either shortens the queue or breaks.
     *
     * THE USER'S DRAFT IS RESTORED at the end, widget and cursor column both.
     * Seeding submit() through `inputBuf` is what lets the drain reuse the real
     * turn-start path, but the box may well hold a NEW draft by the time a turn
     * settles, and {@see dispatchTurn()} blanks `inputBuf` on its way out. Losing
     * a half-typed line to a queue release would be the same class of bug this
     * whole change exists to fix.
     *
     * THE ONE REFUSAL THAT KEEPS THE DRAFT is why the loop checks `inputBuf`
     * after each pass: {@see spendCapTurnRefusal()} deliberately does not consume
     * the line and writes no `Message::user()` echo, so a capped session would
     * leave the drained prompt nowhere but the box — and the box is about to be
     * restored to the user's own draft. Such an entry goes back to the HEAD of
     * the queue and the loop stops, because whatever refused this one refuses the
     * next one too. It stays visible in the status bar rather than vanishing.
     *
     * @param array{0:self,1:?\Closure} $settled the turn-ending result to augment
     * @return array{0:self,1:?\Closure}
     */
    private static function releaseQueuedPrompts(array $settled): array
    {
        [$chat, $cmd] = $settled;
        // Roadmap 5.7-2: a plan the user approved through `PlanExit` ends plan
        // mode now that the turn is over — before a queued prompt starts the
        // next one, so that turn already runs in the mode the plan asked for.
        $chat = $chat->withApprovedPlanExitApplied();
        $settled = [$chat, $cmd];
        if ($chat->queuedPrompts === []) {
            return $settled;
        }

        // Roadmap 1.C-3: a steer the turn delivered mid-turn is done; only
        // the ones it never read (and the Tab-queued follow-ups) go out now.
        // One the outbox already marked delivered is consumed here by its
        // `[steering]` row like any other; if the settled transcript carries
        // no such row (the turn's transcript was lost), it goes out as the
        // next prompt, so it is never lost.
        // Every background result still waiting goes out in ONE turn.
        $queue = QueuedPrompt::coalesceAnnouncements(
            $chat->withoutDeliveredBackgroundResults(self::withoutDeliveredSteers($chat->queuedPrompts, $chat->history)),
        );
        if ($queue !== $chat->queuedPrompts) {
            $chat = $chat->mutate(['queuedPrompts' => $queue]);
            if ($queue === []) {
                return [$chat, $cmd];
            }
        }

        $cmds = $cmd === null ? [] : [$cmd];
        $draft = $chat->input;

        // A queued `/compact` on the model (or hook-gated) route returns idle
        // with its summary still out (`pendingCompactionId`): the next entry
        // waits for that landing, which releases the queue again, so entries
        // go out in the order they were queued.
        while (!$chat->inFlight && $chat->pendingCompactionId === null && $chat->queuedPrompts !== []) {
            $queue = $chat->queuedPrompts;
            $entry = QueuedPrompt::of(array_shift($queue));

            // The entry's paste flag goes back in with it (C-paste): the
            // text is expanded now, so submit() could not tell on its own.
            [$after, $next] = $chat->mutate([
                'queuedPrompts' => $queue,
                'inputBuf' => $entry->text,
            ])->submit($entry->fromPaste, $entry->announcement);

            if ($next !== null) {
                $cmds[] = $next;
            }

            if (trim($after->inputBuf) === $entry->text) {
                $chat = $after->mutate(['queuedPrompts' => [$entry, ...$queue]]);
                break;
            }

            // A turn carrying these background results has started: their
            // index records no longer need to keep them.
            $after->backgroundSupervisor?->markAnnounced(...$entry->announcedSessionIds);
            $chat = $after;
        }

        return [
            $chat->mutate(['input' => $draft]),
            match (count($cmds)) {
                0 => null,
                1 => $cmds[0],
                default => Cmd::batch(...$cmds),
            },
        ];
    }
}
