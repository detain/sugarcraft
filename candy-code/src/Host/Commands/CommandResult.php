<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionMode;

/**
 * What one slash command produced (roadmap O-2h, Appendix O §4.2 and §6.3
 * `command.exec → CommandResult{rows[], effects[]}`): the transcript rows it
 * appends, in order, and the {@see CommandEffect}s its driver applies.
 *
 * The rows are already what the transcript keeps — the command's echo and its
 * reply are UI-only (the model never sees a `/permissions` report), a failure
 * is a `Role::System` notice, and the rare row the model MUST read (`/undo`'s
 * "the commit was reverted") is an ordinary one. A driver appends them as
 * they are.
 *
 * A command the headless host cannot run — the screen-only ones (`/theme`,
 * `/pane`, the pickers) and the ones whose logic has not left `Chat` yet — is
 * {@see self::clientOnly()}: no rows, and the JSON-RPC code
 * {@see self::CLIENT_ONLY} the wire answers with.
 */
final class CommandResult
{
    /** The `command.exec` error a screen-only command answers with over the wire. */
    public const CLIENT_ONLY = -32030;

    /** The error of a command that asked for a permission mode the server refuses, as `session.setMode` has it. */
    public const MODE_REFUSED = -32020;

    /**
     * @param list<Message> $rows
     * @param list<CommandEffect> $effects
     */
    private function __construct(
        public readonly array $rows,
        public readonly array $effects,
        public readonly bool $holdsTurn,
        public readonly ?int $errorCode,
        public readonly ?string $error,
        /** Where the command waits in the session's queue, 1-based; null when it ran (or was refused). */
        public readonly ?int $queuePosition = null,
        /** The queue id the host minted when it held the command and announced `turn.queued` with; null beside a null {@see $queuePosition}. */
        public readonly ?string $queueId = null,
        /** The permission mode a server refused ({@see self::modeRefused()}). */
        public readonly ?PermissionMode $refusedMode = null,
        /** What became of the prompt the command submitted ({@see CommandEffectKind::SubmitPrompt}); null when it submitted none. */
        public readonly ?TurnTicket $turn = null,
    ) {
    }

    /** A result that appends $rows and changes nothing else. */
    public static function new(Message ...$rows): self
    {
        return new self(array_values($rows), [], false, null, null);
    }

    /**
     * The ordinary answer: $text echoed and $reply under it, both UI-only —
     * a local report the model must not be shown on its next turn.
     */
    public static function reply(string $text, string $reply): self
    {
        return self::new(Message::user($text)->withUiOnly(), Message::assistant($reply)->withUiOnly());
    }

    /**
     * The answer to a command that could not do what was asked: $text echoed,
     * then $reply UI-only AND error-flagged (ISS-097). The flag is the row's
     * own verdict carried from the producer — the renderer paints flagged
     * rows in the error colour and never sniffs the text, so a refusal built
     * through plain {@see self::reply()} would paint as an ordinary local
     * report. The echo stays unflagged: it is what the user typed, not what
     * went wrong.
     */
    public static function errorReply(string $text, string $reply): self
    {
        return self::new(
            Message::user($text)->withUiOnly(),
            Message::assistant($reply)->withUiOnly()->withError(),
        );
    }

    /** $text echoed and nothing else yet: the answer arrives with an effect. */
    public static function echo(string $text): self
    {
        return self::new(Message::user($text)->withUiOnly());
    }

    /**
     * A command that exited non-zero: the echo, then its output as a
     * `Role::System` notice — an app-generated failure is not a model reply
     * and must not be replayed to the provider as one. `$exitCode` is named
     * only when the command said nothing, so the one case where something
     * happened never reads as "nothing happened".
     */
    public static function failure(string $text, string $output, int $exitCode): self
    {
        $trimmed = trim($output);

        return self::new(
            Message::user($text)->withUiOnly(),
            Message::notice($trimmed !== ''
                ? $trimmed
                : Lang::t('host.command.failed_silently', ['code' => $exitCode])),
        );
    }

    /** `/$name` runs only where there is a screen; nothing happened here. */
    public static function clientOnly(string $name): self
    {
        return new self([], [], false, self::CLIENT_ONLY, Lang::t('host.command.client_only', ['name' => $name]));
    }

    /**
     * The command was not run, for $reason — a turn holds the session, say.
     * No rows and no wire code: the reason is the answer.
     */
    public static function refused(string $reason): self
    {
        return new self([], [], false, null, $reason);
    }

    /** The command would have put the session in $mode, which its server refuses for $reason. */
    public static function modeRefused(PermissionMode $mode, string $reason): self
    {
        return new self([], [], false, self::MODE_REFUSED, $reason, refusedMode: $mode);
    }

    /**
     * The command did not run yet: a turn holds the session and its
     * {@see \SugarCraft\Code\Commands\Specs\MidTurnPolicy::Queue} holds it
     * at $position in the queue, to run when the turn settles as if sent then.
     * No rows yet; they land when it runs.
     */
    public static function queued(int $position, ?string $queueId = null): self
    {
        return new self([], [], false, null, null, $position, $queueId);
    }

    /** A copy with $rows appended after this result's own. */
    public function withRows(Message ...$rows): self
    {
        return $this->mutate(['rows' => [...$this->rows, ...array_values($rows)]]);
    }

    public function withEffect(CommandEffect $effect): self
    {
        return $this->mutate(['effects' => [...$this->effects, $effect]]);
    }

    /** A copy that says the prompt the command submitted was taken as $turn. */
    public function withTurn(TurnTicket $turn): self
    {
        return $this->mutate(['turn' => $turn]);
    }

    /**
     * A copy that leaves a running turn running: `/workflow pause|status|view`
     * typed while the run they control holds the session. Every
     * other command runs idle, where releasing the turn changes nothing.
     */
    public function holdingTurn(): self
    {
        return $this->mutate(['holdsTurn' => true]);
    }

    /** Whether the command did not run ({@see self::refused()} or {@see self::clientOnly()}). */
    public function isRefused(): bool
    {
        return $this->error !== null;
    }

    /** Whether the command waits in the queue for the running turn to settle ({@see self::queued()}). */
    public function isQueued(): bool
    {
        return $this->queuePosition !== null;
    }

    /** Whether the command did not run here at all ({@see self::clientOnly()}). */
    public function isClientOnly(): bool
    {
        return $this->errorCode === self::CLIENT_ONLY;
    }

    /** The first effect of $kind, or null. */
    public function effect(CommandEffectKind $kind): ?CommandEffect
    {
        foreach ($this->effects as $effect) {
            if ($effect->kind === $kind) {
                return $effect;
            }
        }

        return null;
    }

    /**
     * The wire shape: the rows as `{role, content, uiOnly}`, the effect kinds
     * and what a client needs to follow them ({@see CommandEffect::clientData()}),
     * the turn it started, or the error. A queued command answers as a queued admission
     * (`admitted: "queued"` with its `queuePosition` and the `queueId` the host
     * minted for it) beside empty rows and effects, the shape a queued command
     * file already answers with.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->error !== null) {
            return ['error' => array_filter(
                ['code' => $this->errorCode, 'message' => $this->error],
                static fn (mixed $value): bool => $value !== null,
            )];
        }

        if ($this->queuePosition !== null) {
            // Filtered by null, not by truthiness: the empty `rows` and
            // `effects` lists have to survive to keep the shape.
            return array_filter(
                ['rows' => [], 'effects' => [], 'admitted' => 'queued', 'queuePosition' => $this->queuePosition, 'queueId' => $this->queueId],
                static fn (mixed $value): bool => $value !== null,
            );
        }

        $data = array_merge(...array_map(static fn (CommandEffect $effect): array => $effect->clientData(), $this->effects));

        return [
            'rows' => array_map(static fn (Message $row): array => [
                'role' => $row->role->value,
                'content' => $row->content,
                'uiOnly' => $row->uiOnly,
            ], $this->rows),
            'effects' => array_map(static fn (CommandEffect $effect): string => $effect->kind->value, $this->effects),
            ...($data === [] ? [] : ['effectData' => $data]),
            ...($this->turn === null ? [] : ['turn' => array_filter([
                'admitted' => $this->turn->admitted,
                'turnId' => $this->turn->turnId,
                'messageId' => $this->turn->messageId,
                'queuePosition' => $this->turn->position,
                'queueId' => $this->turn->queueId,
            ], static fn (mixed $value): bool => $value !== null)]),
        ];
    }

    /** @param array<string, mixed> $changes */
    private function mutate(array $changes): self
    {
        return new self(...array_merge([
            'rows' => $this->rows,
            'effects' => $this->effects,
            'holdsTurn' => $this->holdsTurn,
            'errorCode' => $this->errorCode,
            'error' => $this->error,
            'queuePosition' => $this->queuePosition,
            'queueId' => $this->queueId,
            'refusedMode' => $this->refusedMode,
            'turn' => $this->turn,
        ], $changes));
    }
}
