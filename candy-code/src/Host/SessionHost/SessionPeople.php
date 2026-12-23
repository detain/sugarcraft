<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\SessionHost;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Host\AccessRefusal;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatRow;
use SugarCraft\Code\Host\QueuedSubmission;
use SugarCraft\Code\Host\SenderLine;
use SugarCraft\Code\Host\SessionAccess;
use SugarCraft\Code\Host\SessionAuthorizations;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Role;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * For whom the work of a guarded session is done ({@see SessionAccess}, which
 * decides; this is what the session does about it). In a session that nobody
 * was ever authorized in, none of it changes anything.
 */
trait SessionPeople
{
    private readonly SessionAccess $access;

    /** Whether the session is guarded, and for whom work in it may be done. */
    public function access(): SessionAccess
    {
        return $this->access;
    }

    /**
     * Let $principal act in this session under $policy, and guard the session
     * from now on. Null when the guard cannot be stored.
     *
     * What runs or waits at that moment was started by nobody in particular
     * and under no policy, so it ends. So does a turn of $principal's own that
     * runs under what was true of them before: a turn keeps its gate to the end,
     * and that gate allows nothing more ({@see SessionAuthorizations}).
     */
    public function authorize(Principal $principal, AccessPolicy $policy): ?string
    {
        $first = $this->access->guard();
        if ($first === null) {
            return null;
        }
        [$now, $before] = $this->access->authorize($principal, $policy);
        if ($first && ($this->endTurn() || $this->queue !== [])) {
            $this->clearQueue();
            $this->appendNotice(Lang::t('host.access.taken_over'));
        } elseif ($before !== null && $now->differsFrom($before) && $this->access->runsFor($this->turn, $before)) {
            $this->endTurn();
            $this->appendNotice(Lang::t('host.access.changed', ['name' => SenderLine::plain($principal->label)]));
            $this->releaseQueue();
        }

        return $now->id;
    }

    /** {@see cancel()} for good: also the closing stages of a workflow, which one cancel leaves to run and a second one ends. */
    private function endTurn(): bool
    {
        $held = $this->cancel();
        $this->cancel();

        return $held;
    }

    /** Give the session to $turn, which does the work of $authorizationId. Nothing else may take it. */
    private function hold(CancellationSource $turn, ?string $authorizationId): void
    {
        $this->turn = $turn;
        $this->access->hold($turn, $authorizationId);
    }

    /** $text as it is put before the model: under the name of the person $authorizationId stands for, and harmless ({@see SenderLine}), where people have names. */
    private function said(string $text, ?string $authorizationId): string
    {
        $person = $this->access->person($authorizationId);

        return $person === null ? $text : SenderLine::over($person->principal, $text);
    }

    /**
     * A row the host makes of what somebody sent, as the history keeps it:
     * escaped where it came from a chat, as all does in a guarded session,
     * whatever $approval was given with it.
     */
    private function keptRow(Message $row, ?ChatApproval $approval, ?string $authorizationId): Message
    {
        return $this->saidRow(ChatRow::kept($row, $approval ?? ($this->access->isGuarded() ? ChatApproval::None : null)), $authorizationId);
    }

    /**
     * {@see said()} for a row, unless the model never reads it. In a guarded
     * session everything happens because a person asked for it, so a row the
     * host words itself, such as the next round of a goal, is that person's as
     * well: it repeats what they said.
     */
    private function saidRow(Message $row, ?string $authorizationId): Message
    {
        if ($row->uiOnly || !$this->access->isGuarded()) {
            return $row;
        }

        return $row
            ->withContent($row->role === Role::User ? $this->said($row->content, $authorizationId) : SenderLine::harmless($row->content))
            ->withAttachments(ChatRow::attachments($row->attachments, ChatApproval::None));
    }

    /** Why nothing may be done for $authorizationId, in words for whoever asked, or null. */
    private function unnamed(?string $authorizationId, ?ChatApproval $approval): ?string
    {
        return $this->access->refusal($authorizationId, $approval !== null)?->message;
    }

    /** Why $authorizationId may not stop what the session does now, or null. */
    public function stopRefusal(?string $authorizationId): ?AccessRefusal
    {
        return $this->access->stopRefusal($this->turn, $authorizationId);
    }

    /**
     * Stop what the session does, if $authorizationId may, and with
     * $clearQueue take out what waits for them; in a session nobody guards,
     * everything that waits.
     *
     * @return array{cancelled: bool, cleared: int}|AccessRefusal
     */
    public function stopFor(?string $authorizationId, ?string $turnId, bool $soft, bool $clearQueue): array|AccessRefusal
    {
        $refusal = $this->access->refusal($authorizationId, false) ?? $this->stopRefusal($authorizationId);
        if ($refusal !== null) {
            return $refusal;
        }

        $cleared = 0;
        if ($clearQueue && !$this->access->isGuarded()) {
            $cleared = $this->clearQueue();
        } elseif ($clearQueue) {
            $waiting = \count($this->queue);
            $this->queue = array_values(array_filter(
                $this->queue,
                static fn (QueuedSubmission $entry): bool => $entry->authorizationId !== $authorizationId,
            ));
            $cleared = $waiting - \count($this->queue);
        }
        $cancelled = match (true) {
            $turnId !== null && $turnId !== $this->turnId() => false,
            $soft => $this->cancelSoft(),
            default => $this->cancel($turnId),
        };

        return ['cancelled' => $cancelled, 'cleared' => $cleared];
    }

    /**
     * Whether the results of background work may be handed to the agent. They
     * come in for nobody in particular, so a guarded session leaves them out
     * and says so.
     */
    public function takesBackgroundResults(): bool
    {
        if (!$this->access->isGuarded()) {
            return true;
        }
        $this->appendNotice(Lang::t('host.access.background_refused'));

        return false;
    }

    /** @return list<string> the names of this session's `/loop` rows */
    private function loops(): array
    {
        $registry = $this->workspace->service(ScheduleRegistry::class);

        return !$registry instanceof ScheduleRegistry ? [] : array_values(array_map(
            static fn (Schedule $row): string => $row->name,
            array_filter($registry->all(), fn (Schedule $row): bool => !$row->persisted && $row->sessionId === $this->sessionId),
        ));
    }

    /** The remembered "always" answers that count for the work of $authorizationId. */
    private function grantsOf(?string $authorizationId): SessionPermissionMemo
    {
        return $this->access->isGuarded()
            ? $this->access->person($authorizationId)->grants ?? SessionPermissionMemo::new()
            : $this->grants;
    }

    private function policyGrantsOf(?string $authorizationId): PolicyPathGrants
    {
        return $this->access->isGuarded()
            ? $this->access->person($authorizationId)->policyGrants ?? PolicyPathGrants::new()
            : $this->policyGrants;
    }

    /** The "always" answers that count for a question like $ask: those given in the turns of the person it came up for. */
    public function grantsFor(PendingAsk $ask): SessionPermissionMemo
    {
        return $this->grantsOf($this->access->askedFor($ask));
    }

    /** Keep what a person's own "always" answers cover now; there is nothing to store it in, on purpose. */
    private function keepFor(?string $authorizationId, SessionPermissionMemo $grants, PolicyPathGrants $policyGrants): void
    {
        $person = $this->access->person($authorizationId);
        if ($person !== null) {
            $this->access->keep($person->withGrants($grants, $policyGrants));
        }
    }

    /**
     * Why a guarded session runs no turn on its backend, or null: a program
     * that runs tools of its own cannot be held to anybody's.
     */
    private function unheldBackend(): ?string
    {
        $backend = $this->sessionBackend ?? $this->workspace->backend;

        return $backend === null || $backend instanceof EngineBackend || $backend instanceof EchoBackend || !$this->access->isGuarded()
            ? null
            : Lang::t('host.access.backend');
    }
}
