<?php

declare(strict_types=1);

namespace SugarCraft\Code\Events;

use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Core\Concerns\Mutable;

/**
 * "The question a {@see PermissionAsked} put has been settled" — by an
 * answer, or by nobody being left to give one.
 *
 * Emitted on the same ordered `$onEvent` channel as the ask itself (Appendix
 * O §5.1), so a consumer that drew a modal for the ask has a matching fact to
 * take it down on, whoever settled it: the user's own reply, another client's
 * reply (server mode, §6.7), or the turn ending underneath an open question.
 *
 * `cancelled` is the last case and is kept apart from a reject on purpose.
 * A reject is a decision someone made about THIS call; a cancellation is the
 * turn going away (Escape, the idle ceiling, the parent's end of the socket
 * closing) with the question still open. They are different refusals —
 * {@see \SugarCraft\Code\Permissions\DenialKind::Refused} versus
 * {@see \SugarCraft\Code\Permissions\DenialKind::Unanswered} — and a
 * consumer that folds them together re-reports a hang-up as a "no".
 */
final readonly class PermissionResolved
{
    use Mutable;

    /**
     * @param string           $askId     the {@see \SugarCraft\Code\Backend\PendingAsk::$askId} this settles
     * @param ?PermissionReply $reply     the answer; null exactly when $cancelled
     * @param string           $note      on a reject, the feedback the model is meant
     *                                    to read; on a cancellation, why nobody
     *                                    answered. Clipped to
     *                                    {@see \SugarCraft\Code\Backend\ChildChannel::MAX_NOTE_BYTES}.
     * @param bool             $cancelled true when nobody answered
     * @param string           $scope     on an `always` to a protect-files
     *                                    policy question, which answer it
     *                                    was — `file` or `dir`; empty on
     *                                    every other resolution. Session
     *                                    grants only: it records what the
     *                                    answer covered, nothing is saved.
     * @param bool             $byUser    a person refused. False on every
     *                                    refusal the program made itself (a
     *                                    timeout, nobody to ask) and on one
     *                                    whose sender did not say, so the
     *                                    model is never told that a user
     *                                    decided something no user saw.
     * @param string           $notice    what the person at this terminal is
     *                                    told, when the question was settled
     *                                    by a server: what it granted, that
     *                                    somebody else had answered, or that
     *                                    their answer did not count; empty
     *                                    otherwise. For the screen only: it
     *                                    is on no wire.
     * @param bool             $save      the person asked for the `always` to
     *                                    be saved too. Read by whoever hands
     *                                    the answer to a server, which does
     *                                    the saving; a turn that runs here
     *                                    has saved by itself.
     * @param string           $pattern   the scope written for an `always` in
     *                                    place of the one offered; empty when
     *                                    it is the offer
     */
    public function __construct(
        public string $askId,
        public ?PermissionReply $reply,
        public string $note = '',
        public bool $cancelled = false,
        public string $scope = '',
        public bool $byUser = false,
        public string $notice = '',
        public bool $save = false,
        public string $pattern = '',
    ) {
    }

    public function withNotice(string $notice): self
    {
        return $this->mutate(['notice' => $notice]);
    }

    public function withSave(bool $save = true): self
    {
        return $this->mutate(['save' => $save]);
    }

    public static function replied(string $askId, PermissionReply $reply, string $note = '', string $scope = '', bool $byUser = false): self
    {
        // Only a refusal says who made it: a permitting answer reads the same either way.
        return new self($askId, $reply, $note, false, $scope, $byUser && $reply === PermissionReply::Reject);
    }

    public static function cancelled(string $askId, string $note = ''): self
    {
        return new self($askId, null, $note, true);
    }

    public function withPattern(string $pattern): self
    {
        return $this->mutate(['pattern' => $pattern]);
    }

    /**
     * True only for an actual `once`/`always` answer. A cancellation never
     * permits, which is the fail-closed half of "nobody answered".
     */
    public function permits(): bool
    {
        return !$this->cancelled && $this->reply?->permits() === true;
    }
}
