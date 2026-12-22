<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use React\Promise\PromiseInterface;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\TitleSource;
use SugarCraft\Core\Cmd;

/**
 * One session change a slash command asks for, beside the rows it appends
 * (roadmap O-2h, `CommandResult{rows[], effects[]}`).
 *
 * WHY EFFECTS AND NOT A MUTATED SESSION. A command runs for two drivers that
 * hold a session differently — `Chat` as an immutable model with a draft, a
 * scroll position and a Cmd channel; `SessionHost` as live mutable state on a
 * loop. A command that returned a new `Chat` could never run headless, and one
 * that mutated a host could never run in the TUI. So a command decides WHAT
 * changes and each driver applies it in its own terms
 * (`Chat::applyCommandResult()`, `SessionHost::applyCommandResult()`).
 *
 * The off-turn kinds carry a thunk rather than a promise: nothing starts until
 * the driver says so — `Chat` hands it to `Cmd::promise()`, a host calls it on
 * its loop — so building a result never runs the work.
 */
final class CommandEffect
{
    /** @param array<string, mixed> $data */
    private function __construct(
        public readonly CommandEffectKind $kind,
        private readonly array $data,
    ) {
    }

    public static function clearTranscript(): self
    {
        return new self(CommandEffectKind::ClearTranscript, []);
    }

    /**
     * @param list<Message> $messages the checkpoint's transcript
     * @param string $draft the draft the checkpoint captured
     * @param int|null $cursor its caret offset, when one was captured
     * @param array<string, string>|null $pasteChips the chip payloads stored
     *        beside the draft (ISS-051 review fix); null when the checkpoint
     *        carried none
     */
    public static function restoreCheckpoint(
        array $messages,
        string $draft,
        ?int $cursor,
        ?array $pasteChips = null,
        int $pasteCounter = 0,
    ): self {
        $data = [
            'messages' => array_values($messages),
            'draft' => $draft,
            'cursor' => $cursor,
        ];
        if ($pasteChips !== null) {
            $data['pasteChips'] = $pasteChips;
            $data['pasteCounter'] = $pasteCounter;
        }

        return new self(CommandEffectKind::RestoreCheckpoint, $data);
    }

    public static function switchSession(string $sessionId): self
    {
        return new self(CommandEffectKind::SwitchSession, ['sessionId' => $sessionId]);
    }

    /**
     * What a client that follows this effect needs beside its name: the
     * session to open, the prompt a rewind hands back for editing, or the one
     * a turn was started with. The
     * driver holds the rest (a restored transcript reaches a client as a
     * fresh snapshot).
     *
     * @return array{sessionId?: string, draft?: string, prompt?: string}
     */
    public function clientData(): array
    {
        return match ($this->kind) {
            CommandEffectKind::SwitchSession => ['sessionId' => (string) ($this->data['sessionId'] ?? '')],
            CommandEffectKind::RestoreCheckpoint => ['draft' => $this->draft()],
            CommandEffectKind::SubmitPrompt => ['prompt' => $this->promptText()],
            default => [],
        };
    }

    public static function renameSession(?string $title, ?TitleSource $source): self
    {
        return new self(CommandEffectKind::RenameSession, ['title' => $title, 'source' => $source]);
    }

    public static function openTitleEditor(): self
    {
        return new self(CommandEffectKind::OpenTitleEditor, []);
    }

    /**
     * Open the media form modal (crush-media W3.1), optionally seeded with a
     * draft request; the TUI turns this into an OpenMediaFormMsg.
     */
    public static function openMediaForm(?\SugarCraft\Code\Media\MediaRequest $request = null): self
    {
        return new self(CommandEffectKind::OpenMediaForm, ['request' => $request]);
    }

    /** The draft seed carried by {@see self::openMediaForm()}, if any. */
    public function mediaRequest(): ?\SugarCraft\Code\Media\MediaRequest
    {
        $request = $this->data['request'] ?? null;

        return $request instanceof \SugarCraft\Code\Media\MediaRequest ? $request : null;
    }

    /**
     * Open the full-screen video player on a resolved
     * local path; the TUI turns this into an OpenVideoPlayerMsg.
     */
    public static function openVideoPlayer(string $path): self
    {
        return new self(CommandEffectKind::OpenVideoPlayer, ['path' => $path]);
    }

    /** The clip path carried by {@see self::openVideoPlayer()}. */
    public function videoPath(): string
    {
        $path = $this->data['path'] ?? null;

        return \is_string($path) ? $path : '';
    }

    /**
     * Off-turn work. $run starts it and resolves with whatever the TUI routes
     * (a `Msg`, or null for nothing to show); $describe turns that value into
     * the row a headless driver appends, or null for none. The row is a
     * `Message`, not a string, because its verdict travels with it (ISS-097):
     * a settled command that FAILED lands a flagged row, and the renderer
     * never sniffs text to find that out.
     *
     * $armsBackgroundPoll marks a run that registers a background spawn or stop when
     * it starts: the supervisor advances that work only from its poll, and nothing
     * reconciles the poll's subscription after the run, so the host must queue a
     * tick straight after it ({@see armsBackgroundPoll()}).
     *
     * @param \Closure(): PromiseInterface<mixed> $run
     * @param (\Closure(mixed): ?Message)|null $describe
     */
    public static function async(\Closure $run, ?\Closure $describe = null, bool $armsBackgroundPoll = false): self
    {
        return new self(CommandEffectKind::Async, [
            'run' => $run,
            'describe' => $describe,
            'armsBackgroundPoll' => $armsBackgroundPoll,
        ]);
    }

    /** Whether the run registers a background spawn that only the poll advances ({@see async()}). */
    public function armsBackgroundPoll(): bool
    {
        return ($this->data['armsBackgroundPoll'] ?? false) === true;
    }

    /**
     * The Cmds an Async effect queues, in order. A run that registers a background
     * spawn is followed by a tick: the run registers the spawn only when it starts,
     * and the Msg carrying its promise does not reconcile subscriptions, so nothing
     * else arms the poll until the next key. The Program runs a batch's members in
     * order, so the tick lands after the spawn is registered and arms the poll.
     * The tick is a rewake tick: a stop it registers waits on rungs the poll
     * advances, and the tick keeps re-queuing itself while one is still due.
     *
     * @return list<\Closure>
     */
    public function asyncCmds(): array
    {
        $launch = Cmd::promise($this->run());

        return $this->armsBackgroundPoll() ? [$launch, Cmd::send(new BackgroundTickMsg(rewake: true))] : [$launch];
    }

    /**
     * Work that occupies the session until $run resolves with its report —
     * the text of the UI-only row that settles it, or the row itself when it
     * carries a verdict (ISS-097: `/workflow` failures resolve, never reject,
     * so the error flag has to ride in the row). $cancellation is the
     * turn's own (Esc Esc, `session.cancel`), and $workflow marks the run
     * whose `/workflow pause|status|view` may still be typed while it holds the
     * session.
     *
     * @param \Closure(): PromiseInterface<string|Message> $run
     */
    public static function occupyTurn(\Closure $run, CancellationSource $cancellation, bool $workflow = true): self
    {
        return new self(CommandEffectKind::OccupyTurn, [
            'run' => $run,
            'cancellation' => $cancellation,
            'workflow' => $workflow,
        ]);
    }

    /** The session's "always" grants become $grants ({@see grants()}). */
    public static function setPermissionGrants(\SugarCraft\Code\Permissions\SessionPermissionMemo $grants): self
    {
        return new self(CommandEffectKind::SetPermissionGrants, ['grants' => $grants]);
    }

    /**
     * Replace the session's policy-path grants wholesale — the `revoke-path`
     * sibling of {@see setPermissionGrants()}, for the path answers a
     * protect-files question leaves behind. Session-scoped: nothing consuming
     * this effect may persist it.
     */
    public static function setPolicyGrants(\SugarCraft\Code\Permissions\PolicyPathGrants $grants): self
    {
        return new self(CommandEffectKind::SetPolicyGrants, ['grants' => $grants]);
    }

    /** The session's next turns run in $mode ({@see permissionMode()}). */
    public static function setPermissionMode(\SugarCraft\Code\Permissions\PermissionMode $mode): self
    {
        return new self(CommandEffectKind::SetPermissionMode, ['mode' => $mode]);
    }

    /**
     * Switch the session's backend to $backend ({@see CommandEffectKind::SetModel}).
     * The body BUILDS it — via the workspace's own provider factory, the same
     * construction `/model`'s palette route uses — so the driver only stores it.
     * $provider/$model are the names to report and to remember the choice by.
     */
    public static function setModel(string $provider, string $model, \SugarCraft\Code\Backend $backend): self
    {
        return new self(CommandEffectKind::SetModel, [
            'provider' => $provider,
            'model' => $model,
            'backend' => $backend,
        ]);
    }

    public function modelProvider(): string
    {
        return (string) ($this->data['provider'] ?? '');
    }

    public function modelName(): string
    {
        return (string) ($this->data['model'] ?? '');
    }

    public function modelBackend(): ?\SugarCraft\Code\Backend
    {
        $backend = $this->data['backend'] ?? null;

        return $backend instanceof \SugarCraft\Code\Backend ? $backend : null;
    }

    /**
     * Make the roster preset named $name the session's primary agent, or —
     * with null — hand it back to the launch default
     * ({@see CommandEffectKind::SetPrimaryAgent}). The NAME travels, never an
     * Agent object: each driver resolves it against its own roster, so a
     * preset the launch never trusted cannot ride the effect into a session
     * . Session-scoped, like the mode switch; never persisted.
     */
    public static function setPrimaryAgent(?string $name): self
    {
        return new self(CommandEffectKind::SetPrimaryAgent, ['name' => $name]);
    }

    /**
     * The preset to make primary, or null for "back to the launch default".
     * Only meaningful on a `SetPrimaryAgent` effect; the kind's presence is
     * the switch, the name only says which way.
     */
    public function primaryAgentName(): ?string
    {
        $name = $this->data['name'] ?? null;

        return is_string($name) ? $name : null;
    }

    /**
     * Fold the transcript now ({@see CommandEffectKind::CompactTranscript}).
     * $text is the typed draft; the driver hands it to the shared
     * compaction engine, which writes the command's echo and report rows
     * inside the folded history, exactly as the TUI's synchronous route does.
     */
    public static function compactTranscript(string $text): self
    {
        return new self(CommandEffectKind::CompactTranscript, ['text' => $text]);
    }

    /** The draft text carried by {@see self::compactTranscript()}. */
    public function compactText(): string
    {
        return (string) ($this->data['text'] ?? '');
    }

    /**
     * Submit $text as the session's next prompt once the command's rows have
     * landed ({@see CommandEffectKind::SubmitPrompt}).
     */
    public static function submitPrompt(string $text): self
    {
        return new self(CommandEffectKind::SubmitPrompt, ['prompt' => $text]);
    }

    /** The prompt carried by {@see self::submitPrompt()}. */
    public function promptText(): string
    {
        return (string) ($this->data['prompt'] ?? '');
    }

    public function grants(): ?\SugarCraft\Code\Permissions\SessionPermissionMemo
    {
        $grants = $this->data['grants'] ?? null;

        return $grants instanceof \SugarCraft\Code\Permissions\SessionPermissionMemo ? $grants : null;
    }

    /**
     * The replacement policy-path grants carried by a `SetPolicyGrants`
     * effect, or null for any other kind. Consumers read it ONLY under that
     * kind — the payload key is shared with {@see grants()} on purpose.
     */
    public function policyGrants(): ?\SugarCraft\Code\Permissions\PolicyPathGrants
    {
        $grants = $this->data['grants'] ?? null;

        return $grants instanceof \SugarCraft\Code\Permissions\PolicyPathGrants ? $grants : null;
    }

    public function permissionMode(): ?\SugarCraft\Code\Permissions\PermissionMode
    {
        $mode = $this->data['mode'] ?? null;

        return $mode instanceof \SugarCraft\Code\Permissions\PermissionMode ? $mode : null;
    }

    /** @return list<Message> {@see self::restoreCheckpoint()}'s rows */
    public function messages(): array
    {
        return $this->data['messages'] ?? [];
    }

    public function draft(): string
    {
        return (string) ($this->data['draft'] ?? '');
    }

    public function cursor(): ?int
    {
        $cursor = $this->data['cursor'] ?? null;

        return \is_int($cursor) ? $cursor : null;
    }

    /** @return array<string, string> {@see self::restoreCheckpoint()}'s chip payloads (ISS-051) */
    public function pasteChips(): array
    {
        $chips = $this->data['pasteChips'] ?? [];

        return \is_array($chips) ? $chips : [];
    }

    public function pasteCounter(): int
    {
        $counter = $this->data['pasteCounter'] ?? 0;

        return \is_int($counter) ? $counter : 0;
    }

    public function sessionId(): string
    {
        return (string) ($this->data['sessionId'] ?? '');
    }

    public function title(): ?string
    {
        $title = $this->data['title'] ?? null;

        return \is_string($title) ? $title : null;
    }

    public function titleSource(): ?TitleSource
    {
        $source = $this->data['source'] ?? null;

        return $source instanceof TitleSource ? $source : null;
    }

    /** The thunk of an {@see self::async()} or {@see self::occupyTurn()} effect. */
    public function run(): \Closure
    {
        $run = $this->data['run'] ?? null;
        if (!$run instanceof \Closure) {
            throw new \LogicException("A {$this->kind->value} effect runs nothing.");
        }

        return $run;
    }

    /** @return (\Closure(mixed): ?string)|null */
    public function describe(): ?\Closure
    {
        $describe = $this->data['describe'] ?? null;

        return $describe instanceof \Closure ? $describe : null;
    }

    public function cancellation(): ?CancellationSource
    {
        $cancellation = $this->data['cancellation'] ?? null;

        return $cancellation instanceof CancellationSource ? $cancellation : null;
    }

    public function isWorkflow(): bool
    {
        return ($this->data['workflow'] ?? false) === true;
    }
}
