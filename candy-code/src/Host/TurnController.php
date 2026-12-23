<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Attachments\ContextMentions;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Backend\SocketSteerInbox;
use SugarCraft\Code\CommandParser;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Commands\CommandShellPosture;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Commands\ShellProvenance;
use SugarCraft\Code\Commands\UnknownCommand;
use SugarCraft\Code\Context\Compaction\StateSummaryTemplate;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\ToolIpcFiles;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tui\LoopBlame;

/**
 * Submission, queueing and turn dispatch as logic a host runs without a screen
 * (roadmap O-2g, Appendix O §4.2 "Submit pipeline", "Dispatch", "Prompt
 * queueing mid-turn").
 *
 * WHY IT LEFT {@see Chat}. What a submitted line becomes is the same whether a
 * keyboard or a socket sent it: whether a running turn takes it as a steer or
 * queues it (roadmap 1.C-3) and what it says when it does; which mid-turn
 * drafts are refused; a `!cmd` (roadmap 5.14g) and what its refusal reads;
 * a command file's expansion — the `/name:arg` spelling, the project-tier
 * shell refusal, the gate check, and the fork that takes a shell form off the
 * thread (audit 15b-20); the two turn-lifecycle hooks — their context, their
 * gate-first order, the notes they add and the refusal an `ASK` becomes, and
 * the fork that takes a script hook off the thread (audit 15b-04); the
 * `@file` / `@diff` / `@session:` / `@url` mentions on the user's row (audit
 * 15b-15, roadmap 5.8); the inline 85% / 95% tier's synchronous heuristic;
 * and the dispatch's bookkeeping — the `/rewind` checkpoint taken BEFORE the
 * prompt (audit SES-1), the picker's turn count, and the durable
 * `message.created` the prompt's row is announced with. All of it lives here
 * once. `Chat` keeps the Msg plumbing — which `mutate()` a route commits,
 * which Cmd it returns, when a parked submission re-enters `submit()` — and
 * its methods keep their names as thin delegates where tests and docs cite
 * them. {@see SessionHost} is the headless caller of the same methods, so a
 * TUI and a server cannot admit a submission differently.
 *
 * STATELESS BY DESIGN, like {@see CompactionService}: one service per
 * workspace ({@see WorkspaceContext::service()}) serves every session in it,
 * so a session's history, queue, hooks, gate and store are handed in, and
 * every answer is a value, a sentence or a promise for the caller to commit.
 * The two exceptions are the side effects a dispatch owes the store
 * ({@see saveCheckpoint()}, {@see recordTurn()}, {@see recordMessagesCreated()})
 * — each a write the caller asked for, none of them session state.
 */
final class TurnController
{
    /**
     * The durable event a dispatched prompt's row is announced with (Appendix O
     * §6.5 `message.created`), written ahead of the turn's own `turn.started`
     * so that event's `messageId` names a row a replay has already seen.
     */
    public const MESSAGE_CREATED = SessionEvent::MESSAGE_CREATED;

    /**
     * Longest excerpt of the user's own text a notice quotes back.
     *
     * Bounded because these notices are transcript rows and the transcript is
     * a fixed-width pane: {@see \SugarCraft\Code\Renderer::fitToPane()} wraps
     * rather than cuts, so an unbounded quote costs ROWS rather than
     * correctness, and a pasted 4KB draft would push the turn it is about to
     * follow off the frame. Short enough to identify the message, which is the
     * whole job — the full text is what eventually goes out.
     */
    public const IN_FLIGHT_QUOTE_MAX_CHARS = 60;

    /**
     * The key {@see checkpointState()} marks a pre-prompt checkpoint with
     * (audit SES-1): a checkpoint WITHOUT it predates the fix and still ends
     * on the prompt its draft re-seeds, which `/rewind` drops instead.
     */
    public const CHECKPOINT_PRE_TURN_KEY = 'messagesPrecedePrompt';

    /**
     * Poll interval for a child {@see forkPayload()} started — the same 50 ms
     * the tool fan-out polls its children at.
     */
    public const FORK_POLL_SECONDS = 0.05;

    /** How long a cancelled child's reap may take, seconds (the tool fan-out's budget). */
    public const REAP_BUDGET_SECONDS = 0.1;

    /** How often that reap looks, seconds. */
    public const REAP_POLL_SECONDS = 0.005;

    /**
     * {@see midTurnRoute()}'s answers: what a line submitted while a turn runs
     * does.
     */
    public const ROUTE_QUIT = 'quit';
    public const ROUTE_WORKFLOW_CONTROL = 'workflow-control';
    public const ROUTE_REFUSE_COMMAND = 'refuse-command';
    public const ROUTE_RUN_COMMAND = 'run-command';
    public const ROUTE_QUEUE_COMMAND = 'queue-command';
    public const ROUTE_QUEUE = 'queue';
    public const ROUTE_STEER = 'steer';
    public const ROUTE_INTERRUPT = 'interrupt';
    public const ROUTE_SIDE_QUESTION = 'side-question';

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    // ── the sentences ──────────────────────────────────────────────────

    /**
     * One bounded, control-byte-free excerpt of untrusted draft text, for a
     * notice that is about to be painted.
     *
     * {@see CompactionService::sanitizeSummaryLine()} does the flattening and
     * the ESC-stripping — the same treatment model-authored text gets, and for
     * the same reason: this is keystroke data, so a bracketed-paste dump can
     * carry ESC/C0/DEL, and it is bound for a frame.
     */
    public static function quoteDraft(string $text): string
    {
        $clean = CompactionService::sanitizeSummaryLine($text);
        if (mb_strlen($clean, 'UTF-8') > self::IN_FLIGHT_QUOTE_MAX_CHARS) {
            $clean = mb_substr($clean, 0, self::IN_FLIGHT_QUOTE_MAX_CHARS - 1, 'UTF-8') . '…';
        }

        return $clean;
    }

    /** The notice a queued follow-up gets: $waiting is the queue's length with it. */
    public function queuedNotice(int $waiting, string $text): string
    {
        return Lang::t('host.turn.queued', ['waiting' => $waiting, 'draft' => self::quoteDraft($text)]);
    }

    /** The notice a command queued behind the running turn gets ({@see MidTurnPolicy::Queue}). */
    public function commandQueuedNotice(int $waiting, string $text): string
    {
        return Lang::t('host.turn.command_queued', ['waiting' => $waiting, 'draft' => self::quoteDraft($text)]);
    }

    /**
     * The notice a prompt steered into the running turn gets (roadmap 1.C-3);
     * $interrupt says it also skips the step's unstarted calls.
     */
    public function steeringNotice(string $text, bool $interrupt = false): string
    {
        return Lang::t($interrupt ? 'host.turn.steering_interrupt' : 'host.turn.steering', ['draft' => self::quoteDraft($text)]);
    }

    /**
     * The line the attachments of an interrupt go out under once the running
     * turn has read its text: the model already has the words, so this names
     * them and the images or documents land beside it as one follow-up.
     */
    public function steerAttachmentsCaption(string $text): string
    {
        return Lang::t('host.turn.steer_attachments', ['draft' => self::quoteDraft($text)]);
    }

    /**
     * Why a command file whose template expanded to nothing was not sent.
     *
     * Refused visibly rather than swallowed: pressing Enter and watching
     * nothing happen reads as a wedged app, and the author of the file is the
     * only one who can fix it.
     */
    public function emptyCustomCommandNotice(string $text): string
    {
        return Lang::t('host.turn.empty_custom_command', ['draft' => self::quoteDraft($text)]);
    }

    /**
     * Why a slash command TYPED while a turn runs was not run — the draft is
     * kept, so the notice says Enter will run it.
     */
    public function inFlightCommandNotice(string $text): string
    {
        return Lang::t('host.turn.in_flight_command', ['draft' => self::quoteDraft($text)]);
    }

    /**
     * Why a command run on the user's behalf (a menu row, Ctrl+N) while a turn
     * runs was not run — the draft was never touched, so the notice says so.
     */
    public function runCommandInFlightNotice(string $text): string
    {
        return Lang::t('host.turn.run_command_in_flight', ['draft' => self::quoteDraft($text)]);
    }

    /** Why an overlay action chosen while a turn runs was not run; $what is its label. */
    public function inFlightActionNotice(string $what): string
    {
        return Lang::t('host.turn.in_flight_action', ['action' => self::quoteDraft($what)]);
    }

    /** Why a read-only session did not send $text; $session is its name or id. */
    public function readOnlyNotice(string $text, string $session): string
    {
        return Lang::t('host.turn.read_only', ['draft' => self::quoteDraft($text), 'session' => $session]);
    }

    /** Why `!$command` did not run: $reason from {@see BangShell::refusal()}. */
    public function bangRefusedNotice(string $command, string $reason): string
    {
        return Lang::t('host.turn.bang_refused', ['command' => self::quoteDraft($command), 'reason' => $reason]);
    }

    /** The row a `!$command` that is about to run adds. */
    public function bangRunningRow(string $command): Message
    {
        return Message::notice(Lang::t('host.turn.bang_running', ['command' => self::quoteDraft($command)]))
            ->withOrigin(\SugarCraft\Code\Context\RowOrigin::Underway);
    }

    /**
     * The row a prompt a turn hook blocked gets: $blocked is
     * {@see turnHookRefusalReason()}'s sentence. $boxOccupied says the user
     * typed a NEW draft while a forked chain ran, in which case the box keeps
     * theirs (losing typed text is the worse error) and the notice quotes the
     * prompt instead of claiming it is still in the box.
     */
    public function turnHookBlockedNotice(string $blocked, string $text, bool $boxOccupied): string
    {
        return $blocked . ($boxOccupied
            ? Lang::t('host.turn.hook_blocked.box_occupied', ['draft' => self::quoteDraft($text)])
            : Lang::t('host.turn.hook_blocked.in_box'));
    }

    /** The row a forked command-file expansion that reported nothing gets. */
    public function expansionFailedNotice(string $text, bool $boxOccupied): string
    {
        return Lang::t('host.turn.expansion_failed', [
            'draft' => self::quoteDraft($text),
            'box' => Lang::t($boxOccupied ? 'host.turn.expansion_failed.box_occupied' : 'host.turn.expansion_failed.in_box'),
        ]);
    }

    /**
     * Why a headless host did not run the command $text: a turn holds the
     * session, and a command would rewrite the history that turn is about to
     * append to. A command file is a PROMPT and is not refused by this.
     */
    public function hostCommandNotice(string $text): string
    {
        return Lang::t('host.turn.host_command_in_flight', ['draft' => self::quoteDraft($text)]);
    }

    /** Why a host with no backend sent nothing. */
    public function noBackendNotice(): string
    {
        return Lang::t('host.turn.no_backend');
    }

    /** Why an empty submission sent nothing. */
    public function emptyPromptNotice(): string
    {
        return Lang::t('host.turn.empty_prompt');
    }

    // ── admission ──────────────────────────────────────────────────────

    /**
     * Whether $text is the leading-slash-less `mcp auth …` command spelling.
     *
     * `mcp` and `auth` must each be WHOLE words: a raw prefix test used to
     * claim prose like "mcp authentication keeps failing on my server, why?"
     * (audit 15b-11) — idle it ran the handler instead of asking the model,
     * and mid-turn it refused the draft instead of queueing it.
     */
    public static function isBareMcpAuthCommand(string $text): bool
    {
        return preg_match('/^mcp\s+auth(?:\s|$)/', $text) === 1;
    }

    /**
     * What a line submitted while a turn is running does — one of the
     * `ROUTE_*` constants.
     *
     * - Bare `/exit` and `/quit` quit: they end the process, so there is no
     *   state left for them to corrupt.
     * - `/workflow pause|status|view` during a workflow run controls it
     *   ($workflowControl, the caller's judgement, audit WF-4).
     * - `/btw <question>` (roadmap 5.14b) runs: a side question writes only
     *   UI-only rows and leaves the turn running, so there is nothing for it
     *   to corrupt — and asking about the work while it happens is the point.
     * - A command file or MCP prompt ($customCommand, the caller's lookup) is a
     *   PROMPT, so it is queued behind the turn like one.
     * - Slash text that an idle session sends to the model ({@see isSlashProse()}:
     *   `/etc/hosts is broken`, `//text`, `/exit now`) is a message here too.
     * - Every other `/`-prefixed draft, and the bare `mcp auth …` spelling,
     *   follows its built-in's {@see MidTurnPolicy} for the form typed
     *   ({@see commandPolicy()}): show forms run now, `/compact`, `/model` and
     *   change forms queue for the next idle boundary, and the rest — the destructive and
     *   session-switching ones, and anything unclassified or unknown — are
     *   refused, because a queued `/clear` would fire minutes later on a
     *   transcript the user is reading.
     * - A `!cmd` (roadmap 5.14g) is the user's own shell command, not a
     *   message for the running turn: steering it in would hand the agent the
     *   text `!git status` to interpret. It waits its turn.
     * - Anything else is delivered as $options asks: steered into the running
     *   turn (roadmap 1.C-3, decision D6 — Enter's default), queued for after
     *   it, or steered with `interrupt`, which also skips the running step's
     *   calls that have not started.
     */
    public function midTurnRoute(string $text, bool $workflowControl, SubmitOptions $options, bool $customCommand = false): string
    {
        if ($text === '/exit' || $text === '/quit') {
            return self::ROUTE_QUIT;
        }

        if ($workflowControl) {
            return self::ROUTE_WORKFLOW_CONTROL;
        }

        if ($customCommand) {
            return self::ROUTE_QUEUE_COMMAND;
        }

        if (Commands\CommandText::tokens($text)[0] === '/btw') {
            return self::ROUTE_SIDE_QUESTION;
        }

        if (self::isBareMcpAuthCommand($text) || (str_starts_with($text, '/') && !self::isSlashProse($text))) {
            return match (self::commandPolicy($text)) {
                MidTurnPolicy::Run => self::ROUTE_RUN_COMMAND,
                MidTurnPolicy::Queue => self::ROUTE_QUEUE_COMMAND,
                MidTurnPolicy::Refuse => self::ROUTE_REFUSE_COMMAND,
            };
        }

        if (BangShell::commandOf($text) !== null) {
            return self::ROUTE_QUEUE;
        }

        return match ($options->effectiveDelivery()) {
            QueueMode::Steer => self::ROUTE_STEER,
            QueueMode::Interrupt => self::ROUTE_INTERRUPT,
            QueueMode::Followup => self::ROUTE_QUEUE,
        };
    }

    /**
     * The mid-turn policy of the draft $text, read off the spec of the
     * built-in it names the way {@see \SugarCraft\Code\Chat::dispatchCommand()}
     * finds the handler, and judged on the whole draft
     * ({@see \SugarCraft\Code\Commands\Specs\BuiltInCommand::midTurnFor()}): a
     * command may run its show forms and queue the forms that change things.
     * The bare `mcp auth …` form is judged as the `/mcp` it dispatches to.
     * {@see MidTurnPolicy::Refuse} for a spelling no built-in accepts.
     */
    public static function commandPolicy(string $text): MidTurnPolicy
    {
        if (self::isBareMcpAuthCommand($text)) {
            return BuiltInCommands::forSpelling('mcp')?->midTurnFor($text) ?? MidTurnPolicy::Refuse;
        }

        return self::builtInNamedBy($text)?->midTurnFor($text) ?? MidTurnPolicy::Refuse;
    }

    /**
     * Whether the slash text $text is a message and not a command: no built-in
     * takes it, and it is no slip for one either. The rule of the idle door
     * ({@see UnknownCommand::in()}), so a running turn does not change what a
     * line means. Command files and skills are not asked for here: their names
     * have the shape of a command, which is no message.
     */
    public static function isSlashProse(string $text): bool
    {
        return str_starts_with($text, '/') && self::builtInNamedBy($text) === null && UnknownCommand::in($text, []) === null;
    }

    /** The built-in that would run the slash draft $text, or null. */
    private static function builtInNamedBy(string $text): ?BuiltInCommand
    {
        $parsed = (new CommandParser())->parse($text);
        if ($parsed === null || !str_starts_with($text, '/' . $parsed->name)) {
            return null;
        }
        $command = BuiltInCommands::forSpelling($parsed->name);

        return $command !== null && $command->accepts($text, $parsed->name) ? $command : null;
    }

    /**
     * $queue without the entries the turn that just settled delivered as
     * steers (roadmap 1.C-3).
     *
     * A delivered steer is a hidden user row of exactly
     * {@see SocketSteerInbox::content()}'s bytes, folded into the history from
     * the turn's transcript. Only the rows AFTER the turn's own prompt — the
     * last user row the transcript shows — are counted, so a steer an earlier
     * turn delivered cannot swallow the same words queued now; each delivered
     * row cancels one queued entry.
     *
     * An entry may be a TUI {@see \SugarCraft\Code\Chat\QueuedPrompt}; its text is
     * what is matched, and it is kept in the shape it came in.
     *
     * @template T of string|\SugarCraft\Code\Chat\QueuedPrompt
     * @param list<T>       $queue
     * @param list<Message> $history
     * @return list<T>
     */
    public static function withoutDeliveredSteers(array $queue, array $history): array
    {
        $delivered = [];
        for ($i = \count($history) - 1; $i >= 0; $i--) {
            $row = $history[$i];
            if ($row->role !== Role::User) {
                continue;
            }
            if ($row->userVisible && !$row->uiOnly) {
                break;
            }
            if (!$row->userVisible) {
                $delivered[$row->content] = ($delivered[$row->content] ?? 0) + 1;
            }
        }

        if ($delivered === []) {
            return $queue;
        }

        $kept = [];
        foreach ($queue as $entry) {
            $row = SocketSteerInbox::content(\SugarCraft\Code\Chat\QueuedPrompt::textOf($entry));
            if (($delivered[$row] ?? 0) > 0) {
                $delivered[$row]--;

                continue;
            }
            $kept[] = $entry;
        }

        return $kept;
    }

    // ── command files ──────────────────────────────────────────────────

    /**
     * The file-based command a typed `/name …` names, with its argument string,
     * or null when it names none.
     *
     * THE NAME IS "EVERYTHING UP TO THE FIRST WHITESPACE", not
     * {@see CommandParser::parse()}'s normalised name: that strips every
     * character outside `[A-Za-z0-9_-]` and lower-cases the rest, so it reports
     * `/deploy/staging` as `deploystaging` — and `deploy/staging.md` is exactly
     * the namespaced file the loader most deliberately supports. It is also
     * what the "/" popup completes, so the string picked is the string looked
     * up.
     *
     * THE COLON INVOCATION FORM, `/name:arg`, is tried only after the whole
     * name misses. A colon is legal in a command name ONLY as one leading
     * bundle-namespace segment (`<bundle>:<file>`, C-EXT-4.c) — and the
     * whole-name try above is what makes such a row reachable as typed; this
     * arm still serves its original purpose for every other name. Its tail is
     * PREPENDED to the arguments, matching `parse()`'s reading of
     * `/compact:x y` — without it every built-in stayed reachable,
     * un-overridden, through its colon spelling.
     *
     * @param array<string, CommandSpec> $customCommands
     * @return ?array{0: CommandSpec, 1: string}
     */
    public function resolveCustomCommand(string $text, array $customCommands): ?array
    {
        if ($customCommands === []) {
            return null;
        }

        // `/s` so a bare "/name" with a trailing newline still parses, and `\S+`
        // so the name stops at the first whitespace of any kind.
        if (preg_match('/^\/(\S+)(?:\s+(.*))?$/s', $text, $matches) !== 1) {
            return null;
        }

        $name = $matches[1];
        $arguments = trim($matches[2] ?? '');

        $spec = $customCommands[$name] ?? null;

        if ($spec === null) {
            $colon = strpos($name, ':');
            if ($colon !== false) {
                $candidate = $customCommands[substr($name, 0, $colon)] ?? null;
                if ($candidate !== null) {
                    $spec = $candidate;
                    $arguments = trim(substr($name, $colon + 1) . ' ' . $arguments);
                }
            }
        }

        if ($spec === null) {
            return null;
        }

        return [$spec, $arguments];
    }

    /**
     * $spec's template expanded for $arguments, with $directive answering its
     * `` !`cmd` `` and `@path` forms ({@see commandDirective()}).
     *
     * THE POSITIONAL TOKENS ARE THE PARSER'S, fed the argument string
     * {@see resolveCustomCommand()} isolated rather than the raw draft — so `$1`
     * and `$ARGUMENTS` are two views of ONE string instead of two parses that
     * could disagree about where the arguments began.
     */
    public function expandCustomCommand(CommandSpec $spec, string $arguments, \Closure $directive): ?string
    {
        return $spec->expandTemplate(
            $arguments,
            (new CommandParser())->parse('/c ' . $arguments)?->args ?? [],
            $directive,
        );
    }

    /**
     * The agent a delegating command falls back to when its frontmatter names
     * none — the same default {@see \SugarCraft\Code\Skills\SkillMentions}
     * gives a fork skill with no `agent:`, so one roster word answers both.
     */
    public const DEFAULT_DELEGATION_AGENT = 'coder';

    /**
     * C-EXT-2.e: the fenced delegation directive a `subtask: true` or
     * `agent:`-declaring command's expansion rides.
     *
     * THE ONE IMPLEMENTATION FOR ALL THREE SURFACES: TUI and -p enter through
     * `Chat::submit()`'s custom-command branch and serve through
     * {@see \SugarCraft\Code\Host\SessionHost::admitExpanded()}, and both call
     * THIS method on the already-non-empty expansion — one prose, one fence,
     * one pinned shape ({@see \SugarCraft\Code\Tests\Host\TurnControllerCommandRoutingTest}).
     * Wrapping AFTER the empty-expansion refusal is deliberate: a directive
     * glued around an empty body would resurrect exactly the prompt
     * {@see emptyCustomCommandNotice()} exists to refuse.
     *
     * The directive ASKS; the model holds the Task tool and may decline.
     * Compliance is not enforced (plan §6 R-EXT-2's accepted risk), which is
     * why the shape is pinned rather than paraphrased: a drift here changes
     * what the model is told to do. A `model:` beside a delegation key rides
     * the directive as the asked-for model — it is NOT also pinned inline, so
     * the delegation's own {@see TaskTool::runOnEngine()} rule stays the only
     * model decision inside the run.
     */
    public function wrapCommandDelegation(string $expanded, CommandSpec $spec): string
    {
        if (!$spec->subtask && $spec->agent === null) {
            return $expanded;
        }

        $decl = match (true) {
            $spec->subtask && $spec->agent !== null => '`subtask: true` and `agent: ' . $spec->agent . '`',
            $spec->subtask => '`subtask: true`',
            default => '`agent: ' . $spec->agent . '`',
        };

        return Lang::t('host.turn.command_delegation', [
            'name' => $spec->name,
            'decl' => $decl,
            'agent' => $spec->agent ?? self::DEFAULT_DELEGATION_AGENT,
            'model' => $spec->model === null
                ? ''
                : Lang::t('host.turn.command_delegation.model', ['model' => $spec->model]),
            'prompt' => $expanded,
        ]);
    }

    /**
     * C-EXT-2.e: the inline `model:` of a command with NO delegation key pins
     * exactly the ONE turn its expansion is sent as — never the session, so
     * the next turn runs on the session's model without any restore step.
     *
     * THE TASK RULE, ONE COPY (plan §6 R13: one rule, one spelling): the
     * {@see \SugarCraft\Code\Agents\ModelChoice} ladder `Task` and workflow
     * stages consult — `modelAliases` first, then the asked-for model unless
     * it plainly cannot be served (an id with whitespace or control bytes, an
     * unmapped Claude Code tier name no model of this session's tier answers
     * to, a server reporting it serves another model, or a single-model
     * server) — and each "cannot" falls back to the session's model WITH a
     * notice instead of refusing. Decided from what the provider already
     * knows; never a probe request (E646's neighbour: no network per
     * keystroke).
     *
     * Returns null when nothing applies: no `model:`, or a delegation key set
     * (then the model rides {@see wrapCommandDelegation()} and Task decides it),
     * or an engine that already runs that model. A non-{@see EngineBackend}
     * session answers null by the same route: the engine is the only backend
     * with a `withModel()`, so an inert pin there is the truth, not a loss —
     * the caller passes null and the row goes unsaid.
     *
     * @return ?array{0: ?string, 1: ?string} [model to pin for one turn, the
     *         fallback notice (null when the pin holds)]
     */
    public function commandTurnModel(CommandSpec $spec, ?EngineBackend $engine): ?array
    {
        if ($spec->model === null || $spec->subtask || $spec->agent !== null || $engine === null) {
            return null;
        }

        $model = trim($spec->model);
        if ($model === '') {
            return null;
        }

        $decision = \SugarCraft\Code\Agents\ModelChoice::resolveAsk(
            $engine,
            $model,
            sprintf('command "/%s"', $spec->name),
            \SugarCraft\Code\Agents\ModelAliases::current(),
        );
        if ($decision->fellBack()) {
            return [null, Lang::t('host.turn.command_model_fallback', [
                'name' => $spec->name,
                'model' => $model,
                'reason' => (string) $decision->why(),
            ])];
        }

        return $decision->pin === null ? null : [$decision->pin, null];
    }

    /**
     * The resolver {@see CommandSpec::expandTemplate()} calls for the two
     * template forms that leave the string: `` !`cmd` `` and `@path`.
     *
     * THIS IS THE POLICY AND {@see CommandSpec} IS THE MECHANISM: the spec is a
     * value read off disk, and a spec that could gate itself would be a
     * repository-supplied file deciding its own permissions.
     *
     * THE ROOT IS RESOLVED ONCE by the caller, so every substitution in one
     * expansion is judged against the same directory — a command whose own
     * `` !`cd /tmp && …` `` moved the process must not move the boundary its
     * later `@path` forms are checked against.
     *
     * With $judge the command came from a chat: its sender stands behind what
     * the file does, so a shell form runs only where {@see ChatTextJudge} lets
     * the sender run that line, in the jail of $shellAs, and an include only
     * where it lets them read the file. $gate is then not asked, because the
     * judge already answers for it and moves none of its counters.
     *
     * @param (\Closure(string): void)|null $onGateEvaluated see {@see refuseCommandShell()}
     * @param list<string> $trustedBundleCommands user-tier opt-in, forwarded
     * @param list<string> $mcpPromptShell user-tier opt-in, forwarded
     */
    public function commandDirective(
        CommandSpec $spec,
        string $root,
        bool $projectCommandsTrusted,
        ?PermissionGate $gate,
        ?\Closure $onGateEvaluated = null,
        array $trustedBundleCommands = [],
        array $mcpPromptShell = [],
        ?ChatTextJudge $judge = null,
        ?\SugarCraft\Code\Tools\BuiltIn\Bash $shellAs = null,
    ): \Closure {
        $controller = $this;

        return static function (string $kind, string $payload, float $secondsRemaining) use ($controller, $spec, $root, $projectCommandsTrusted, $gate, $onGateEvaluated, $trustedBundleCommands, $mcpPromptShell, $judge, $shellAs): string {
            if ($kind === 'include') {
                $refused = $judge?->file($payload);
                if ($refused !== null) {
                    return '[' . Lang::t('host.chat.mention_refused', ['mention' => '@' . CommandSpec::abbreviateForm($payload), 'reason' => $refused]) . ']';
                }

                return $spec->includeFile($payload, $root);
            }

            $refusal = $controller->refuseCommandShell($spec, $payload, $projectCommandsTrusted, $judge === null ? $gate : null, $onGateEvaluated, $trustedBundleCommands, $mcpPromptShell);
            if ($refusal !== null) {
                return $refusal;
            }
            $refused = $judge?->shell($payload);
            if ($refused !== null) {
                return '[' . $controller->bangRefusedNotice($payload, $refused) . ']';
            }
            if ($shellAs?->sandbox() !== null) {
                if ($secondsRemaining <= 0.0) {
                    return $spec->runShellSubstitution($payload, $root, 0.0);
                }

                return rtrim(\SugarCraft\Code\Commands\BangShell::run($payload, $root, null, $shellAs, $secondsRemaining)['output'], "\n");
            }

            return $spec->runShellSubstitution($payload, $root, $secondsRemaining);
        };
    }

    /**
     * Why this `` !`cmd` `` may not run, or null if it may.
     *
     * TWO CHECKS, IN THIS ORDER, and the order is the substantive decision:
     *
     * 1. THE POSTURE. {@see CommandShellPosture::of()} reads the row's
     *    (tier, source) and answers WHOSE shell this is. A `Repo` row came out
     *    of a `git clone`, and running a shell out of it needs
     *    $projectCommandsTrusted — the operator having named this root under
     *    `trustedProjectCommands`. The two third-party postures — an `Mcp`
     *    body fetched over a wire, and a `Bundle` row whatever tier it
     *    installed under — are REFUSED before trust is even asked: the
     *    project-trust list vouches for this checkout's own files, and a
     * stranger's text is not one of them (plan_comparison §6).
     * The per-origin opt-in is the ONE unlock for these rows:
     *    {@see CommandShellPosture::optedIn()} matches the row's stamped
     *    origin name against $trustedBundleCommands / $mcpPromptShell — both
     *    user-tier-only, both empty by default, so the refusal is still the
     *    shipped posture until the operator names an origin. The bundle arm
     *    checks the user tier TWICE over: a manifest name is self-declared,
     *    so a `Bundle` row counts only when its own tier is exactly `user`
     *    (rev-r4 C-1) — a project checkout cannot grant itself shell, not
     *    even by squatting a listed bundle's name. An opted-in row
     *    skips the posture refusal and falls through to the gate like any
     *    other; nothing about it vouches for the text, which is why the gate
     *    still judges every command.
     *    `Operator` is the user's own file or a spec an in-process caller
     *    built; foreign rows keep the settled tier answer, which the table
     *    routes to these same two cases.
     * 2. THE GATE, and only then, because {@see PermissionGate::evaluate()}
     *    MUTATES Auto mode's circuit-breaker counters, and a command refused
     *    by posture never really ran.
     *
     * ONLY `Deny` REFUSES; an `Ask` proceeds: expansion has no prompt to show,
     * and {@see PermissionGate::refuses()} forbids turning "would have asked"
     * into "no". No gate is not a refusal either — a session with no permission
     * configuration must not be stricter than the shipped default mode.
     *
     * RECORDED when asked to be (audit 15b-20): an expansion forked off the
     * thread evaluates against the CHILD's copy of the gate, whose counters die
     * with it, so the child reports every command it put to the gate through
     * $onGateEvaluated and the parent replays them against its own.
     * @param list<string> $trustedBundleCommands bundle names whose rows may reach the gate (user tier only)
     * @param list<string> $mcpPromptShell MCP server keys whose prompt bodies may reach the gate (user tier only)
     */
    public function refuseCommandShell(
        CommandSpec $spec,
        string $command,
        bool $projectCommandsTrusted,
        ?PermissionGate $gate,
        ?\Closure $onGateEvaluated = null,
        array $trustedBundleCommands = [],
        array $mcpPromptShell = [],
    ): ?string {
        $posture = CommandShellPosture::of($spec);
        $optedIn = CommandShellPosture::optedIn($spec, $trustedBundleCommands, $mcpPromptShell);

        // (plan_comparison §6): the two third-party postures are
        // refused before trust and before the gate — unless 's
        // per-origin opt-in names this exact bundle or server. Each keeps its
        // own sentence so the author who can fix it — the server's, or the
        // bundle's — can see which posture closed, and neither sentence names
        // `trustedProjectCommands` as the unlock, because for these rows it is
        // the origin allow-list or nothing.
        if ($posture === ShellProvenance::Mcp && !$optedIn) {
            return Lang::t('host.command_shell.mcp_refused', [
                'command' => CommandSpec::abbreviateForm($command),
                'name' => $spec->name,
            ]);
        }

        if ($posture === ShellProvenance::Bundle && !$optedIn) {
            return Lang::t('host.command_shell.bundle_refused', [
                'command' => CommandSpec::abbreviateForm($command),
                'name' => $spec->name,
            ]);
        }

        if ($posture === ShellProvenance::Repo && !$projectCommandsTrusted) {
            return sprintf(
                '[!`%s` was not run: /%s came from this project\'s .candy-code/commands, which arrives '
                . 'with the repository, and a command file from a checkout may only run a shell if you have '
                . 'listed this project under "trustedProjectCommands" in ~/.candy-code/config.json — the '
                . 'rest of the command file was sent.]',
                CommandSpec::abbreviateForm($command),
                $spec->name,
            );
        }

        if ($gate === null) {
            return null;
        }

        if ($onGateEvaluated !== null) {
            $onGateEvaluated($command);
        }

        // `\SugarCraft\Code\ToolCall`, the TUI-side pair PermissionGate takes.
        // No project root: a Bash verdict never reads one (audit F-J3-rem(b),
        // pinned by ChatBashGateRootTest).
        if ($gate->evaluate(new ToolCall('Bash', ['command' => $command])) === PermissionDecision::Deny) {
            return sprintf(
                '[!`%s` was not run: this session\'s permission mode (%s) denies it]',
                CommandSpec::abbreviateForm($command),
                $gate->mode()->value,
            );
        }

        return null;
    }

    /**
     * Whether expanding the command file $text names would run a shell, and so
     * has to leave the host's thread.
     *
     * True for an MCP prompt placeholder whatever its (not yet fetched) body
     * holds — `prompts/get` is network IO and belongs off the update path for
     * the same reason a shell form does (MCP-2). False for a refused posture
     * that has nothing but shell forms to offer — a `Bundle` row forks for no
     * shell its expansion may not run; a bundle the operator opted
     * in under `trustedBundleCommands` does fork, because its
     * shell forms reach the gate like anyone's. Otherwise true only when
     * every one of these holds, so every other expansion stays
     * synchronous and byte-identical: $text names a file whose body has a
     * `` !`…` `` form; that form could actually reach a shell (an untrusted
     * project-tier body has every one refused by {@see refuseCommandShell()}'s
     * posture check, so forking it would buy nothing); no expansion for this
     * exact line is already in hand ($resolvedText, the re-entry); and this
     * build can fork.
     *
     * @param array<string, CommandSpec> $customCommands
     * @param list<string> $trustedBundleCommands user-tier opt-in, forwarded
     * @param list<string> $mcpPromptShell user-tier opt-in, forwarded
     */
    public function customCommandMustFork(
        string $text,
        array $customCommands,
        ?string $resolvedText,
        bool $projectCommandsTrusted,
        array $trustedBundleCommands = [],
        array $mcpPromptShell = [],
    ): bool {
        if ($resolvedText === $text || !self::canFork()) {
            return false;
        }

        $command = $this->resolveCustomCommand($text, $customCommands);
        if ($command === null) {
            return false;
        }
        [$spec] = $command;

        $posture = CommandShellPosture::of($spec);

        // An MCP prompt always forks: its `prompts/get` exchange is network IO
        // that rides the server's existing per-call bound, and IO that can
        // block belongs off the update path exactly as a shell form does
        // (audit 15b-20's argument, new instance — no `hasShellSubstitution()`
        // can see a body that has not been fetched yet). The fetched body
        // then has every shell form refused by posture — the fork is for the
        // fetch, never for the stranger's shell.
        if ($posture === ShellProvenance::Mcp) {
            return true;
        }

        // A row whose shell forms are all refused never forks on their
        // account: the child would only run the same refusal off-thread. An
        // origin the operator opted in is not refused, so it
        // forks exactly like an untrusted-but-gated native row.
        if ($posture->refusesShell() && !CommandShellPosture::optedIn($spec, $trustedBundleCommands, $mcpPromptShell)) {
            return false;
        }

        return $spec->hasShellSubstitution()
            && !($posture === ShellProvenance::Repo && !$projectCommandsTrusted);
    }

    /**
     * What a forked expansion child writes. THE EXPANSION CROSSES THE BOUNDARY
     * BASE64-ENCODED: it carries raw command output, which need not be UTF-8,
     * and JSON's substitution would hand the model different bytes from the
     * ones the synchronous path sent.
     *
     * @param list<string> $gated
     */
    public static function customCommandPayload(?string $expanded, array $gated): string
    {
        $json = json_encode([
            'expanded' => $expanded === null ? null : base64_encode($expanded),
            'gated' => $gated,
        ], JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '' : $json;
    }

    /**
     * Read back what an expansion child wrote ($data, already taken from its
     * payload file). Anything unreadable is a null expansion, which a caller
     * refuses rather than sends.
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public static function customCommandExpansionFromPayload(string|false $data): array
    {
        $decoded = ($data !== false && $data !== '') ? json_decode($data, true) : null;
        if (!\is_array($decoded) || !\is_string($decoded['expanded'] ?? null)) {
            return [null, []];
        }

        $expanded = base64_decode($decoded['expanded'], true);
        $gated = array_values(array_filter(
            \is_array($decoded['gated'] ?? null) ? $decoded['gated'] : [],
            'is_string',
        ));

        return [$expanded === false ? null : $expanded, $gated];
    }

    // ── turn-lifecycle hooks ───────────────────────────────────────────

    /**
     * The tool-shaped context a turn-lifecycle hook is dispatched with (P7.S2).
     *
     * Smuggles a session/prompt event through {@see HookContext} instead of
     * extending it — the full WHY is on {@see HookManager::sessionStart()}.
     */
    public function turnHookContext(string $event, string $prompt, bool $atStartup, ?string $sessionId, string $root): HookContext
    {
        return new HookContext(
            // Null on a fresh session until autosave assigns one, so a
            // SessionStart hook legitimately sees '' — it is the first thing in
            // the session.
            sessionId: $sessionId ?? '',
            // Not a mislabel: this slot is the only thing a hook's matcher is
            // tested against (HookRegistry::findMatches()), and for a
            // turn-lifecycle event the thing being matched IS the event name.
            toolName: $event,
            toolArgs: [],
            // JSON_INVALID_UTF8_SUBSTITUTE: the draft is untrusted bytes, and
            // ONE invalid sequence would make json_encode() fail and hand the
            // hook a context with no prompt in it. Slashes and non-ASCII
            // unescaped (the F-H3 encoding HOOKS.md documents), so a hook
            // grepping the prompt matches what was typed.
            toolInput: json_encode(
                $atStartup
                    ? ['prompt' => $prompt, 'source' => 'startup']
                    : ['prompt' => $prompt],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            ) ?: '{}',
            toolOutput: '',
            // No model/provider identity reaches the submit path: Backend's
            // whole contract is complete(history). Empty rather than guessed.
            model: '',
            provider: '',
            projectRoot: $root,
        );
    }

    /**
     * Why a turn-lifecycle verdict does not permit the turn, or null when it
     * does.
     *
     * An unanswered ASK FAILS CLOSED: the submit path has no UI that can put
     * the question and no queue that could hold the turn until it was
     * answered, so honouring an ASK as permission would run a prompt a hook
     * explicitly asked to pause. A silent deny still owes the user a sentence.
     */
    public function turnHookRefusalReason(HookResult $result): ?string
    {
        if ($result->permitsExecution()) {
            return null;
        }

        if ($result->isAsk()) {
            return DenialKind::Unanswered->reason('a turn hook asked for a decision this path cannot present');
        }

        return DenialKind::Hook->reason($result->message !== ''
            ? $result->message
            : 'the hook blocked this prompt without giving a reason');
    }

    /**
     * Whether this submission's turn-hook chain has to leave the host's thread:
     * a hook on one of $events runs out of process AND this
     * build can fork. Without pcntl the chain runs synchronously as it always
     * did.
     *
     * @param list<HookEvent> $events
     */
    public function turnHooksMustFork(?HookManager $hooks, array $events): bool
    {
        if ($hooks === null || !self::canFork()) {
            return false;
        }

        foreach ($events as $event) {
            // The matcher subject for a turn-lifecycle event is the event name
            // — see turnHookContext()'s `toolName` slot.
            if ($hooks->runsOutOfProcess($event, $event->value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run one submission's chain, GATE-FIRST: `UserPromptSubmit`, then — only
     * when it permitted the prompt and $sessionContext says the event fires —
     * `SessionStart`, so a SessionStart script never spawns just to learn its
     * prompt was blocked. The one body behind the in-process path and the
     * forked child alike.
     *
     * @return array{0: HookResult, 1: ?HookResult}
     */
    public static function runTurnHooks(HookManager $hooks, HookContext $promptContext, ?HookContext $sessionContext): array
    {
        $prompt = $hooks->userPromptSubmit($promptContext);
        $session = ($sessionContext !== null && $prompt->permitsExecution())
            ? $hooks->sessionStart($sessionContext)
            : null;

        return [$prompt, $session];
    }

    /**
     * The `role: system` notes a permitted submission carries, in the order
     * Anthropic's insertion-point table implies: SessionStart's note ahead of
     * the UserPromptSubmit note, both ahead of the user's line. A blocked
     * SessionStart stops nothing — its note is discarded and only the reason
     * is said. An empty `additionalContext` adds no row, so a wired chain that
     * produced no stdout leaves the request byte-identical.
     *
     * @return list<Message>
     */
    public function turnHookNotes(HookResult $prompt, ?HookResult $session): array
    {
        $notes = [];

        if ($session !== null) {
            $sessionBlocked = $this->turnHookRefusalReason($session);

            if ($sessionBlocked !== null) {
                $notes[] = Message::notice($sessionBlocked . Lang::t('host.turn.session_hook_note_discarded'));
            } elseif ($session->additionalContext !== '') {
                $notes[] = Message::system($session->additionalContext);
            }
        }

        if ($prompt->additionalContext !== '') {
            $notes[] = Message::system($prompt->additionalContext);
        }

        return $notes;
    }

    /**
     * @return array{action: string, message: string, modifiedInput: ?string, additionalContext: string}
     */
    public static function turnHookResultToArray(HookResult $result): array
    {
        return [
            'action' => $result->action,
            'message' => $result->message,
            'modifiedInput' => $result->modifiedInput,
            'additionalContext' => $result->additionalContext,
        ];
    }

    public static function turnHookResultFromArray(mixed $row): ?HookResult
    {
        if (!\is_array($row) || !\is_string($row['action'] ?? null)) {
            return null;
        }

        return new HookResult(
            $row['action'],
            \is_string($row['message'] ?? null) ? $row['message'] : '',
            \is_string($row['modifiedInput'] ?? null) ? $row['modifiedInput'] : null,
            \is_string($row['additionalContext'] ?? null) ? $row['additionalContext'] : '',
        );
    }

    /** What a forked turn-hook child writes: both verdicts. */
    public static function turnHookPayload(HookResult $prompt, ?HookResult $session): string
    {
        $json = json_encode([
            'prompt' => self::turnHookResultToArray($prompt),
            'session' => $session === null ? null : self::turnHookResultToArray($session),
        ], JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '' : $json;
    }

    /**
     * Read back what a turn-hook child wrote ($data, already taken from its
     * payload file). A CHILD THAT REPORTS NOTHING FAILS CLOSED: a crashed or
     * truncated payload is a DENY, because "the prompt gate could not answer"
     * letting the prompt through is the widening
     * {@see HookResult::permitsExecution()}'s allow-list exists to prevent.
     *
     * @return array{0: HookResult, 1: ?HookResult}
     */
    public static function turnHookResultsFromPayload(string|false $data): array
    {
        $decoded = ($data !== false && $data !== '') ? json_decode($data, true) : null;
        $prompt = \is_array($decoded) ? self::turnHookResultFromArray($decoded['prompt'] ?? null) : null;
        if ($prompt === null) {
            return [HookResult::deny('the prompt hooks ended without reporting a verdict'), null];
        }

        return [$prompt, self::turnHookResultFromArray($decoded['session'] ?? null)];
    }

    // ── leaving the thread ─────────────────────────────────────────────

    /**
     * What a child {@see forkPayload()} started wrote to $file — the name
     * {@see ToolIpcFiles::reserve()} chose in this process before the fork —
     * read once and discarded either way, including on a failed read, so a
     * half-written payload is never left behind.
     */
    public static function takePayload(string $file): string|false
    {
        $data = is_file($file) ? file_get_contents($file) : false;
        ToolIpcFiles::discard($file);

        return $data;
    }

    /** Whether this build can fork a child and poll it without blocking. */
    public static function canFork(): bool
    {
        return \function_exists('pcntl_fork') && \function_exists('pcntl_waitpid');
    }

    /**
     * Run $childWork in a forked child and resolve with what its payload
     * decodes to — the one fork + WNOHANG-poll shape behind every piece of a
     * submission that leaves the thread: a turn's script hooks
     * and a command file's shell forms.
     *
     * - The child closes the server descriptors it inherited first
     *   ({@see ForkedChild::enter()}, a no-op in a TUI),
     *   runs $childWork, writes the string it returns through
     *   {@see ToolIpcFiles} (0600, atomic rename) and exits through
     *   {@see ForkedChild::exitNow()}, never back into the loop.
     * - The parent polls from a loop timer every {@see FORK_POLL_SECONDS}, so
     *   the frame keeps painting and the keyboard stays live, and hands the
     *   payload file to $collect once the child has been reaped.
     * - CANCEL KILLS THE TREE: once $cancellation fires, the next poll takes the
     *   child and everything under it through
     *   {@see ProcessContainment::killTreeAsync()}, reaps it on a bounded
     *   window (both on the loop, audit R3), discards the payload and resolves
     *   null, so nothing is dispatched.
     * - A failed fork (-1) runs $inline here, blocking but never wrong.
     *
     * @template T
     *
     * @param \Closure(): string $childWork runs in the child; returns the payload
     * @param \Closure(string): T $collect decodes the payload file (and discards it)
     * @param \Closure(): T $inline the synchronous fallback
     *
     * @return PromiseInterface<T|null>
     */
    public static function forkPayload(
        \Closure $childWork,
        \Closure $collect,
        \Closure $inline,
        CancellationSource $cancellation,
        float $reapBudgetSeconds = self::REAP_BUDGET_SECONDS,
        float $reapPollSeconds = self::REAP_POLL_SECONDS,
    ): PromiseInterface {
        $deferred = new Deferred();

        if ($cancellation->isCancelled()) {
            $deferred->resolve(null);

            return $deferred->promise();
        }

        $file = ToolIpcFiles::reserve(ToolIpcFiles::CHAT_PREFIX, 'json');
        $pid = ForkedChild::forkProcess();

        if ($pid === -1) {
            ToolIpcFiles::discard($file);
            $deferred->resolve($inline());

            return $deferred->promise();
        }

        if ($pid === 0) {
            ToolIpcFiles::write($file, $childWork());
            ForkedChild::exitNow(0);
        }

        $loop = Loop::get();
        $settled = false;
        $timer = null;
        $timer = $loop->addPeriodicTimer(
            self::FORK_POLL_SECONDS,
            static function () use ($pid, $file, $collect, $cancellation, $loop, &$settled, &$timer, $deferred, $reapBudgetSeconds, $reapPollSeconds): void {
                if ($settled) {
                    return;
                }

                if ($cancellation->isCancelled()) {
                    $settled = true;
                    $loop->cancelTimer($timer);
                    // Audit R3: the tree kill and the bounded reap run on the
                    // loop (each pass its own tick), so Escape does not freeze
                    // the frame for the walk. The promise still resolves only
                    // after both.
                    ProcessContainment::killTreeAsync($pid, $loop)
                        ->then(static fn (): PromiseInterface => ProcessContainment::reapAsync(
                            [$pid],
                            $reapBudgetSeconds,
                            $reapPollSeconds,
                            $loop,
                        ))
                        ->then(static function () use ($file, $deferred): void {
                            ToolIpcFiles::discard($file);
                            $deferred->resolve(null);
                        });

                    return;
                }

                $status = 0;
                if (pcntl_waitpid($pid, $status, WNOHANG) !== $pid) {
                    return;
                }

                $settled = true;
                $loop->cancelTimer($timer);
                $deferred->resolve($collect($file));
            },
        );

        return $deferred->promise();
    }

    // ── the user's row ─────────────────────────────────────────────────

    /**
     * The user row a submitted prompt becomes, with its mentions attached, plus
     * one notice per mention that could not be.
     *
     * The ONE constructor of a dispatched user turn, used by every route that
     * commits one, so a prompt that happens to cross the 85% tier does not lose
     * its attachments. The files are read HERE, once, and the snapshot rides on
     * the message; {@see FileMentions} bounds that read. The notices are
     * UI-only: they report on the user's own input, and the model already sees
     * the mention text itself.
     *
     * The keyword mentions (`@diff`, `@session:<id>`, `@https://…`, roadmap
     * 5.8; `@mcp:<server>:<uri>`, MCP-1; `@agent:<name>`, GAP-AGT-20) are
     * resolved beside the files by {@see ContextMentions}: $store answers
     * `@session:`, a URL a permission rule denies `WebFetch` is refused
     * rather than fetched, and $mcpProvider (a lazy read of this process's
     * session MCP client, null where the route has none) answers `@mcp:` —
     * refused with a notice when absent, and refused through the client's
     * own gates when the server is denied.
     *
     * The `$name` skill mentions (roadmap 5.14l) are resolved first, against
     * $skills: each user-invocable skill named attaches its SKILL.md body for
     * this turn only ({@see \SugarCraft\Code\Skills\SkillMentions}). No
     * registry, no skill mentions — a `$` is then just text.
     *
     * $resolveMentions is false for text the user did not type — a command
     * file's expansion (repository-authored, with its own `@` include form
     * that a trust tier may just have REFUSED) and a background session's
     * announcement (the model's answer, quoted). Neither kind of mention is
     * resolved in it.
     *
     * $extraAttachments (WEB-5b) are already-typed attachments the sender
     * pasted alongside the text (`session.send`'s images). They are not
     * parsed from the text, so they ride even a text with no `@` in it; they
     * are sniffed, trusted Input, and join the same attach loop below.
     *
     * $agentRoster (GAP-AGT-20) answers whether one name is in the calling
     * session's agent roster and arms the `@agent:<name>` leg: TUI and serve
     * hand their live AgentManager, the headless route builds the launch's.
     * Null — or no roster open at all — lands an `@agent:` mention as a
     * notice, never a guess.
     *
     * $notice says the harness wrote the text, so no reader takes the row for
     * something the user asked.
     *
     * $judge is there when the text came from a chat: a mention or skill it
     * refuses attaches nothing, and a notice says why. Those notices are also
     * the third element of the answer, for a host that has to tell the sender.
     *
     * @param list<\SugarCraft\Code\Attachment> $extraAttachments
     *
     * @return array{0: Message, 1: list<Message>, 2: list<Message>}
     */
    public function userTurnMessage(
        string $text,
        bool $resolveMentions,
        string $root,
        SessionStore|EnhancedSessionStore|null $store,
        ?PermissionGate $gate,
        ?\SugarCraft\Code\Skills\SkillRegistry $skills = null,
        ?\Closure $mcpProvider = null,
        array $extraAttachments = [],
        ?\Closure $agentRoster = null,
        bool $notice = false,
        ?ChatTextJudge $judge = null,
    ): array {
        // Recorded here, at the one door every submission takes, so no later
        // reader has to guess from the text who wrote the row. Text whose
        // mentions stay text is a command's expansion or a harness notice.
        $message = Message::user($text)->withOrigin(
            $notice || (!$resolveMentions && \SugarCraft\Code\Context\HarnessRow::opensAsNotice($text))
                ? \SugarCraft\Code\Context\RowOrigin::Notice
                : \SugarCraft\Code\Context\RowOrigin::Person,
        );
        foreach ($extraAttachments as $attachment) {
            $message = match ($attachment->type) {
                AttachmentType::Image => $message->attachImage($attachment->path, $attachment->data, $attachment->mimeType),
                AttachmentType::Document => $message->attachDocument($attachment->path, $attachment->data, $attachment->mimeType),
                AttachmentType::File => $message->attachFile($attachment->path, $attachment->data, $attachment->skill),
            };
        }
        if (!$resolveMentions) {
            return [$message, [], []];
        }

        /** @var \ArrayObject<int, string> $refused */
        $refused = new \ArrayObject();
        $refuses = $judge === null ? null : static function (string $mention, ?string $reason) use ($refused): ?string {
            if ($reason === null) {
                return null;
            }

            return $refused[] = Lang::t('host.chat.mention_refused', ['mention' => $mention, 'reason' => $reason]);
        };
        $skilled = $skills !== null && str_contains($text, '$')
            ? \SugarCraft\Code\Skills\SkillMentions::new($skills)->resolve($text, $refuses === null ? null : static fn (string $name): ?string => $refuses('$' . $name, $judge?->skill($name)))
            : ['attachments' => [], 'notices' => []];
        $resolved = ['attachments' => [], 'notices' => []];
        $context = ['attachments' => [], 'notices' => []];
        if (str_contains($text, '@')) {
            $resolved = FileMentions::resolve($text, $root, $refuses === null ? null : static fn (string $path, string $mention): ?string => $refuses($mention, $judge?->file($path)));
            $context = ContextMentions::new($root)
                ->withSessionStore(static fn () => $store)
                ->withUrlPolicy(static fn (string $url): ?string => $gate?->ruleDecision(
                    new ToolCall('WebFetch', ['url' => $url]),
                ) === PermissionDecision::Deny
                    ? 'a permission rule denies WebFetch for it.'
                    : null)
                ->withMcpReader($mcpProvider === null ? null : static function (string $server, string $uri) use ($mcpProvider): array {
                    $client = $mcpProvider();
                    if ($client === null) {
                        throw new \RuntimeException('no MCP client is open for this project');
                    }

                    return $client->readResource($server, $uri);
                })
                ->withAgentRoster($agentRoster)
                ->withJudge($refuses === null ? null : static fn (string $keyword): ?string => $refuses('@' . CommandSpec::abbreviateForm($keyword), $judge?->keyword($keyword)))
                ->resolve($text);
        }
        foreach ([...$skilled['attachments'], ...$resolved['attachments'], ...$context['attachments']] as $attachment) {
            $message = match ($attachment->type) {
                AttachmentType::Image => $message->attachImage($attachment->path, $attachment->data, $attachment->mimeType),
                AttachmentType::Document => $message->attachDocument($attachment->path, $attachment->data, $attachment->mimeType),
                AttachmentType::File => $message->attachFile($attachment->path, $attachment->data, $attachment->skill),
            };
        }

        $notices = array_map(
            static fn (string $notice): Message => Message::notice($notice),
            [...$skilled['notices'], ...$resolved['notices'], ...$context['notices']],
        );

        return [$message, $notices, array_values(array_filter(
            $notices,
            static fn (Message $notice): bool => \in_array($notice->content, $refused->getArrayCopy(), true),
        ))];
    }

    // ── the inline 85% / 95% tier ──────────────────────────────────────

    /**
     * The automatic tier's synchronous heuristic route for one submission,
     * once the caller has found the tier fired and neither the thrash breaker
     * nor a model-written summary ({@see CompactionService}'s parked route)
     * took it.
     *
     * - The rewrite is ADOPTED only when it bought something: a history of at
     *   most the preserved exchanges is returned untouched however large, and
     *   announcing "saved 0%" every turn would be noise. The decision is made
     *   before the blocking tier is consulted, so both outcomes report it.
     * - The state block (roadmap 2.5) is built from the WHOLE history, as the
     *   `/compact` and parked routes build it — the compactor's own fallback
     *   sees only the tool-stripped exchanges and wrote "Files read/modified:
     *   none".
     * - The blocking tier is tested against the COMPACTED wire even when the
     *   rewrite was not adopted: "blocked until space is freed" means
     *   something only once the automatic way of freeing it was tried.
     * - Before refusing, the INTRA-exchange rescue (backlog §12.2 E18)
     *   truncates one exchange that is itself larger than the window, against
     *   the Message list index-aligned with the compacted wire.
     *
     * `outcome` is `sent` (the rewrite, if any, goes out with the turn — under
     * the tier that breaks the thrash run), `rescued` (the truncation exemption
     * — the run is neither extended nor broken, ruling P8.S5-R6) or `blocked`
     * (refuse: nothing could free enough). `refilled` is the thrash breaker's
     * measurement, taken off the compacted wire whether or not it was adopted.
     *
     * @param list<Message> $history
     * @param list<array<string, mixed>> $wireHistory {@see CompactionService::compactionWire()} of $history
     * $summaries are model-written records to condense with (roadmap 2.10: an
     * ahead-of-need summary the caller has checked still describes $history,
     * passed through {@see CompactionService::splicedSummaries()}); empty is
     * the heuristic route. Any exchange they do not cover gets the heuristic
     * line, and with no state block in them the heuristic block is used.
     *
     * @param \Closure(list<Message>): int $estimate the session's calibrated estimate
     * @param array<string, string> $summaries
     * @return array{outcome: string, history: list<Message>, tokenCount: int, compactionNotice: ?Message, truncationNotice: ?Message, refilled: bool}
     */
    public function inlineTier(
        CompactionService $compaction,
        ContextCompactor $compactor,
        array $history,
        array $wireHistory,
        int $tokenLimit,
        int $tokenCount,
        \Closure $estimate,
        array $summaries = [],
    ): array {
        $baseHistory = $history;
        $compactionNotice = null;
        $truncationNotice = null;

        // One instance for both calls: savingsPercentage() reads the state
        // compact() just left on it.
        $attemptCompactor = $compaction->attemptCompactor($compactor, $history)->withExchangeSummaries($summaries + [
            StateSummaryTemplate::SUMMARY_KEY => CompactionService::heuristicState($history)->render(),
        ]);
        $condensed = $attemptCompactor->compact($wireHistory);
        $compactedWire = CompactionService::withUserPrompts($condensed, $history, $tokenLimit, $attemptCompactor);
        $savedPercentage = CompactionService::savings($attemptCompactor, $wireHistory, $condensed, $compactedWire);

        if ($savedPercentage > 0) {
            $compactedHistory = CompactionService::messagesFromWire($compactedWire, $history);
            $baseHistory = $compactedHistory;
            $tokenCount = $estimate($compactedHistory);
            // Agent-visible counts: the rewrite hides rows, it does not remove
            // them (roadmap 1.B-3).
            $compactionNotice = CompactionService::contextCompactedMessage(
                \count(Message::agentVisible($history)),
                \count(Message::agentVisible($compactedHistory)),
                $savedPercentage,
                $tokenCount,
                $tokenLimit,
            );
        }

        $refilled = $compactor->shouldCompact($compactedWire, $tokenLimit);

        if (!$compactor->shouldCompactForeground($compactedWire, $tokenLimit)) {
            return [
                'outcome' => 'sent',
                'history' => $baseHistory,
                'tokenCount' => $tokenCount,
                'compactionNotice' => $compactionNotice,
                'truncationNotice' => null,
                'refilled' => $refilled,
            ];
        }

        // When compaction freed NOTHING, $baseHistory is still $history, which
        // produced $wireHistory and NOT $compactedWire — compact()'s no-op path
        // can drop wire entries and shift every index after them. Re-derive
        // the aligned list the way the adoption above derives its own (review
        // cycle 4, finding 2b).
        $rescueBase = $savedPercentage > 0
            ? $baseHistory
            : CompactionService::messagesFromWire($compactedWire, $history);

        $rescued = $compaction->intraExchangeTruncation($compactor, $compactedWire, $rescueBase, $tokenLimit, $estimate);
        if ($rescued === null) {
            return [
                'outcome' => 'blocked',
                'history' => $baseHistory,
                'tokenCount' => $tokenCount,
                'compactionNotice' => $compactionNotice,
                'truncationNotice' => null,
                'refilled' => $refilled,
            ];
        }

        $truncationNotice = $rescued['notice'];

        return [
            'outcome' => 'rescued',
            'history' => $rescued['history'],
            'tokenCount' => $estimate($rescued['history']),
            'compactionNotice' => $compactionNotice,
            'truncationNotice' => $truncationNotice,
            'refilled' => $refilled,
        ];
    }

    // ── the dispatch's bookkeeping ─────────────────────────────────────

    /**
     * The prompt $newTurnMessages carries: the content of its last user row,
     * or null when it has none.
     *
     * @param list<Message> $newTurnMessages
     */
    public function turnPrompt(array $newTurnMessages): ?string
    {
        $prompt = null;
        foreach ($newTurnMessages as $message) {
            if ($message instanceof Message && $message->role === Role::User) {
                $prompt = $message->content;
            }
        }

        return $prompt;
    }

    /**
     * The checkpoint state a dispatch saves: THE STATE BEFORE THE PROMPT, NOT
     * AFTER IT. Every row the submission itself added — the
     * user's line, the hook notes, the 70% reminder — is out, because a resend
     * through the restored draft regenerates all three; the compaction the
     * submission triggered stays in with its reports, because a rewrite is a
     * fact about the transcript, not about the prompt. The draft and caret are
     * the caller's: on the ordinary route the pre-clear buffer, on the parked
     * route whatever the box held when it was parked.
     *
     * @param list<Message> $preTurnHistory
     * @param array<string, string> $pasteChips ISS-051 (review fix): the chip
     *        payloads the draft may reference ride WITH the draft, so a
     *        rewound or restored box still expands to its paste on the next
     *        Enter. Absent (chip-less dispatches, the host route) the state is
     *        byte-identical to before.
     * @return array<string, mixed>
     */
    public function checkpointState(
        array $preTurnHistory,
        string $draft,
        ?int $cursor,
        ?string $sessionId,
        array $pasteChips = [],
        int $pasteCounter = 0,
    ): array {
        $state = [
            'messages' => CompactionService::withoutContextReminders($preTurnHistory),
            self::CHECKPOINT_PRE_TURN_KEY => true,
            // THE DRAFT IS THE CALLER'S, not the dispatched state's, whose box
            // is already blank (E681).
            'inputBuf' => $draft,
            // The cursor travels WITH the draft (E4); null is the restore's
            // end-of-text fallback.
            'inputCursor' => $cursor,
            'inFlight' => false,
            'agentContext' => [
                'currentSessionId' => $sessionId,
            ],
        ];
        if ($pasteChips !== []) {
            $state['pasteChips'] = $pasteChips;
            $state['pasteCounter'] = $pasteCounter;
        }

        return $state;
    }

    /**
     * Save $state as $sessionId's next checkpoint and answer the workspace
     * capture that belongs beside it, or null when there is none to take.
     *
     * THE FILES, TOO (item 3.A-1): the same checkpoint gets a git snapshot of
     * the workspace — but NOT here: `git stash create` on a large repository
     * would stall the caller's thread. The capture is handed back for
     * {@see afterSnapshot()} to run at the head of the turn's own work, in a
     * child process, and to finish before the turn can fork and write a file.
     * Only for a session given an explicit
     * project root ($root), never a `getcwd()` fallback, so an embedder's
     * process directory is not snapshotted behind its back. Neither the save
     * nor the snapshot ever costs the prompt.
     *
     * @param array<string, mixed> $state
     * @param list<Message> $newTurnMessages the rows this dispatch commits, whose
     *        prompt the checkpoint is named after ({@see CheckpointPrompts})
     * @return (\Closure(CancellationSource): PromiseInterface<mixed>)|null
     */
    public function saveCheckpoint(
        SessionStore|EnhancedSessionStore|null $store,
        ?string $sessionId,
        ?string $root,
        array $state,
        array $newTurnMessages = [],
    ): ?\Closure {
        if ($store === null || $sessionId === null || !method_exists($store, 'saveCheckpoint')) {
            return null;
        }

        try {
            $state = CheckpointPrompts::stamp($store, $sessionId, $state, CheckpointPrompts::promptOf(...$newTurnMessages));
            $checkpointIndex = LoopBlame::during(LoopBlame::CHECKPOINT_SAVE, static fn (): int => $store->saveCheckpoint($sessionId, $state));
        } catch (\Throwable) {
            // Ignore checkpoint save errors - don't block the prompt.
            return null;
        }

        if (!$store instanceof EnhancedSessionStore || $root === null || $root === '') {
            return null;
        }

        return static fn (CancellationSource $turn): PromiseInterface => $store->captureWorkspaceAsync($sessionId, $checkpointIndex, $root, $turn);
    }

    /**
     * $run held back until the snapshot of the files before it is complete,
     * so a turn can never write a file its own checkpoint has yet to record.
     * The wait is on the loop; a cancel ends it, and the turn then settles as
     * cancelled without having started ({@see TurnRunner::start()}).
     *
     * @template T
     *
     * @param (\Closure(CancellationSource): PromiseInterface<mixed>)|null $capture from {@see saveCheckpoint()}
     * @param \Closure(): PromiseInterface<T> $run
     *
     * @return \Closure(): PromiseInterface<T>
     */
    public static function afterSnapshot(?\Closure $capture, CancellationSource $turn, \Closure $run): \Closure
    {
        if ($capture === null) {
            return $run;
        }

        return static function () use ($capture, $turn, $run): PromiseInterface {
            try {
                $captured = $capture($turn);
            } catch (\Throwable) {
                // A snapshot never costs the turn; the row simply has none.
                return $run();
            }

            return $captured->then(null, static fn (\Throwable $e): mixed => null)->then(static fn (): PromiseInterface => $run());
        };
    }

    /**
     * The row's turn count and last-prompt preview, which the session picker
     * shows instead of the system prompt every session shares (Appendix P
     * §3.1). Picker bookkeeping only; never blocks the prompt.
     *
     * @param list<Message> $newTurnMessages
     */
    public function recordTurn(SessionStore|EnhancedSessionStore|null $store, ?string $sessionId, array $newTurnMessages): void
    {
        if ($store === null || $sessionId === null) {
            return;
        }

        $prompt = $this->turnPrompt($newTurnMessages);
        if ($prompt === null) {
            return;
        }

        try {
            $store->recordTurn($sessionId, $prompt);
        } catch (\Throwable) {
            // Picker bookkeeping only; never blocks the prompt.
        }
    }

    /**
     * Announce the prompt row(s) a dispatch commits as durable
     * `message.created` events in the session's {@see EventLog} (Appendix O
     * §6.5), each named by the identity its save will keep
     * ({@see TranscriptStore::identify()}) — the same id the turn's own
     * `turn.started` then cites as its `messageId`.
     *
     * Only the rows the USER sent: a visible user row that is not a UI-only
     * notice. Hook notes, reminders and compaction reports are the session's
     * own words, and their events belong to the producers that write them.
     *
     * NEVER FATAL TO THE TURN, the {@see EventLog} contract: a store that
     * persists nothing, a session with no id, or a write that fails records
     * nothing and the prompt goes out regardless.
     *
     * Written through $runner's {@see TurnRunner::announce()} — log first,
     * then broadcast — so a host's listeners hear the row the replay reads;
     * a caller with no runner of its own gets a listenerless one (log only).
     *
     * @param list<Message> $newTurnMessages
     * @return list<array{messageId: string, seq: int}> what was written
     */
    public function recordMessagesCreated(?TranscriptStore $transcripts, ?string $sessionId, array $newTurnMessages, ?TurnRunner $runner = null): array
    {
        $log = $transcripts?->events();
        if ($log === null || $sessionId === null || $transcripts?->persists() !== true) {
            return [];
        }

        $written = [];
        foreach ($newTurnMessages as $row) {
            if (!$row instanceof Message || $row->role !== Role::User || $row->uiOnly || !$row->userVisible) {
                continue;
            }

            try {
                $identity = $transcripts->identify($sessionId, $row);
                if ($identity === null) {
                    continue;
                }
                $heard = ($runner ??= TurnRunner::new())->announce(SessionEvent::new(self::MESSAGE_CREATED, [
                    'messageId' => $identity[0],
                    'ref' => $identity[1],
                    'role' => $row->role->value,
                    'kind' => 'user',
                    'content' => $row->content,
                    'createdAt' => (int) floor(microtime(true) * 1000),
                    // Said, not left to be counted: a client offers a rewind
                    // only on the rows one can go back to.
                    ...(CheckpointPrompts::isNewest($transcripts->store(), $sessionId, $identity[0]) ? ['checkpoint' => true] : []),
                ], $sessionId), $transcripts, $sessionId);
                if ($heard?->seq !== null) {
                    $written[] = ['messageId' => $identity[0], 'seq' => $heard->seq];
                }
            } catch (\Throwable) {
                // Not written; the turn does not wait on its audience.
            }
        }

        return $written;
    }
}
