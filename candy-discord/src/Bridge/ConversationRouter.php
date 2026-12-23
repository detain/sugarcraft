<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Bridge;

use CandyCode\Bundles\Discord\Candy\ServeError;
use CandyCode\Bundles\Discord\Lang;
use CandyCode\Bundles\Discord\Support\LiteralText;
use CandyCode\Bundles\Discord\Support\Log;
use CandyCode\Bundles\Discord\Support\OutboundChunker;
use CandyCode\Bundles\Discord\Support\SessionMap;
use CandyCode\Bundles\Discord\Support\TextSafety;
use React\EventLoop\LoopInterface;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;
use SugarCraft\Plugins\Bridge\ServeClient;
use SugarCraft\Plugins\Host\ApprovalRight;

/**
 * The Discord router: the shared {@see ConversationRouterCore} routing with the
 * Discord platform's error rendering, media classification and approval
 * roster boot notice layered on top.
 *
 * APPROVAL POSTURE (docs/SPEC.md §7.9, D-1(b) since candy-discord-004):
 * `policy['approvals']` shapes presentation AND admission. The configured
 * roster is ONE wall; behind it rides the C-1 answer gate, and a button's
 * per-user allowance stays a platform courtesy. The core enforces both
 * walls; see {@see ConversationRouterCore::answerApproval()}. With
 * `enabled` (the default) and an empty roster this bundle is FAIL-CLOSED
 * unless the operator opts into `approvals.open: true`: every verdict
 * answer is refused below, and the boot row names the posture
 * content-free (`approvals_closed_no_roster` / `approvals_open_roster`).
 *
 * MUTABLE ON PURPOSE: it mirrors live session state.
 */
final class ConversationRouter extends ConversationRouterCore
{
    /**
     * D-1(b) (candy-discord-004): `enabled` is honored only with a non-empty
     * roster or the explicit `approvals.open: true` opt-in. True here means
     * neither held: the boot posture is fail-closed and answerApproval()
     * refuses every verdict before anything reaches the wire.
     */
    private readonly bool $approvalsFailClosed;

    public function __construct(
        ServeClient $serve,
        SessionMap $map,
        Log $log,
        TextSafety $safety,
        LoopInterface $loop,
        array $policy = [],
    ) {
        parent::__construct(
            $serve,
            $map,
            $log,
            $safety,
            new OutboundChunker(),
            $loop,
            static fn (string $key, array $params = []): string => Lang::t(self::catalogKey($key), $params),
            $policy,
        );
        $approvals = (array) ($policy['approvals'] ?? []);
        $enabled = (bool) ($approvals['enabled'] ?? true);
        $roster = (array) ($approvals['approvers'] ?? $policy['approvers'] ?? []);
        $open = (bool) ($approvals['open'] ?? false);
        // Owner ruling D-1(b): enabled + empty roster is NO LONGER the open
        // posture by default — it is fail-closed unless `approvals.open: true`
        // says otherwise. Both postures announce themselves once at boot;
        // content-free by the bundle's log law (candy-discord-002 truth kept:
        // the operator must never guess which wall they are standing behind).
        $this->approvalsFailClosed = $enabled && $roster === [] && !$open;
        if ($enabled && $roster === []) {
            $this->log->warn($this->approvalsFailClosed ? 'approvals_closed_no_roster' : 'approvals_open_roster');
        }
    }

    /**
     * D-3(b) (candy-discord-031): an answer is a verdict, not a default. The
     * core resolves a missing verdict word to `once`, which silently answers
     * in the affirmative; the owner ruling requires the verdict instead. A
     * `/approve <askId>` carrying an id but NO verdict word is refused with
     * the usage line on both faces (text and slash flatten to the same args
     * list, so one guard covers both). A bare `/approve` with no id and an
     * unrecognised verdict word still fall through to the core's usage arm —
     * same refusal, different reason.
     *
     * @param array{name:string, args:list<string>} $command
     */
    public function runCommand(string $platform, string $key, array $ref, array $command): void
    {
        if ($command['name'] === 'approve'
            && (string) ($command['args'][0] ?? '') !== ''
            && (string) ($command['args'][1] ?? '') === ''
        ) {
            $channel = $this->channelFor($key);
            if ($channel !== null) {
                $this->deliver($channel, $ref, $this->t('approve.usage'));
            }

            return;
        }

        parent::runCommand($platform, $key, $ref, $command);
    }

    /**
     * D-1(b): in the fail-closed posture nobody answers. `once`, `always`
     * and `deny` alike are refused LOUD and visibly in the ask's own
     * presentation conversation, and the permission wire is NOT touched —
     * the ask resolves by the host's own default when its ttl lapses. With
     * a roster or the explicit open opt-in the core walls run unchanged.
     */
    public function answerApproval(string $sessionId, string $askId, string $verdict, array $actor, string $nonce = '', ?string $conversationKey = null, string $face = 'text', array $answerRef = []): void
    {
        if ($this->approvalsFailClosed) {
            $this->log->warn('approval_answer_closed', ['ask' => $askId, 'actor' => (string) ($actor['userId'] ?? ''), 'verdict' => $verdict]);
            $key = $this->askConversation[$askId] ?? null;
            $ref = $this->askRef[$askId] ?? null;
            if ($key !== null && \is_array($ref)) {
                $channel = $this->channelFor($key);
                if ($channel !== null) {
                    $this->deliver($channel, $ref, $this->t('approval.closed'));
                }
            }

            return;
        }

        parent::answerApproval($sessionId, $askId, $verdict, $actor, $nonce, $conversationKey, $face, $answerRef);
    }

    /** What is always refused is not offered either: a prompt has no buttons and no `/approve` line then. */
    public function approvalsClosed(): ?string
    {
        return $this->approvalsFailClosed ? $this->t('approval.closed') : null;
    }

    /** In the fail-closed posture nobody answers, so nobody's message carries a right to. */
    protected function approvalRight(string $userId): ApprovalRight
    {
        return $this->approvalsFailClosed ? ApprovalRight::None : parent::approvalRight($userId);
    }

    /** Chat-safe reason (015): a ServeError renders by kind, everything else keeps its message. */
    protected function failureReason(\Throwable $e): string
    {
        return $e instanceof ServeError ? $e->userReason() : $e->getMessage();
    }

    /**
     * Serve media refusals share one shape: a ServeError whose kind names
     * the rejected family (images_not_a_list, image_mime_mismatch,
     * documents_not_a_list, document_not_base64, document_not_decodable,
     * document_mime_mismatch — TurnMethods.php).
     */
    protected function isMediaRefusal(\Throwable $error): bool
    {
        return $error instanceof ServeError
            && (\str_starts_with($error->kind, 'image') || \str_starts_with($error->kind, 'document'));
    }

    protected function refusalKind(\Throwable $error): string
    {
        return $error instanceof ServeError ? $error->kind : 'unknown';
    }

    /**
     * Distinct faces (the '<platform>:<account>' map also carries bare
     * platform fallback aliases — retiring an approval must touch each
     * face once, not once per alias). The bundle owns this copy, so the
     * reply fallback below rides this bundle's catalog review.
     *
     * @return list<\SugarCraft\Plugins\Bridge\PlatformFace>
     */
    protected function channelFaces(): array
    {
        $seen = [];
        foreach ($this->channels as $face) {
            $seen[\spl_object_id($face)] = $face;
        }

        return \array_values($seen);
    }

    protected function asLiteral(array $ref, string $text): array
    {
        return [$ref, LiteralText::of($text)];
    }

    /**
     * The catalog key a core-relative key names. Each key is spelled out here, so the
     * catalog guard sees every key the router asks for; an unlisted key falls back to
     * the channels.discord namespace.
     */
    private static function catalogKey(string $key): string
    {
        return match ($key) {
            'session.could_not_open' => 'channels.discord.session.could_not_open',
            'turn.cancel_failed' => 'channels.discord.turn.cancel_failed',
            'router.dropped_queued' => 'channels.discord.router.dropped_queued',
            'session.no_id' => 'channels.discord.session.no_id',
            'session.new' => 'channels.discord.session.new',
            'session.could_not_create' => 'channels.discord.session.could_not_create',
            'turn.nothing_running' => 'channels.discord.turn.nothing_running',
            'turn.cancelled' => 'channels.discord.turn.cancelled',
            'approve.usage' => 'channels.discord.approve.usage',
            'attach.none' => 'channels.discord.attach.none',
            'model.failed' => 'channels.discord.model.failed',
            'pair.not_wired' => 'channels.discord.pair.not_wired',
            'queue.usage' => 'channels.discord.queue.usage',
            'turn.error' => 'channels.discord.turn.error',
            'turn.error_unknown' => 'channels.discord.turn.error_unknown',
            'turn.done' => 'channels.discord.turn.done',
            'command.queued' => 'channels.discord.command.queued',
            'turn.spend_cap' => 'channels.discord.turn.spend_cap',
            'approve.resolved_once' => 'channels.discord.approve.resolved_once',
            'approve.resolved_always' => 'channels.discord.approve.resolved_always',
            'approve.resolved_denied' => 'channels.discord.approve.resolved_denied',
            'approve.resolved_default' => 'channels.discord.approve.resolved_default',
            'approve.hint' => 'channels.discord.approve.hint',
            'approval.always_needs_approver' => 'channels.discord.approval.always_needs_approver',
            'approval.is_question' => 'channels.discord.approval.is_question',
            'approval.closed' => 'channels.discord.approval.closed',
            'approval.refused' => 'channels.discord.approval.refused',
            'approval.not_yours' => 'channels.discord.approval.not_yours',
            'approval.asks' => 'channels.discord.approval.asks',
            'approval.cut' => 'channels.discord.approval.cut',
            'approval.inexact' => 'channels.discord.approval.inexact',
            'approval.no_always' => 'channels.discord.approval.no_always',
            'approval.not_shown_whole' => 'channels.discord.approval.not_shown_whole',
            'approval.not_on_offer' => 'channels.discord.approval.not_on_offer',
            'approval.own_words' => 'channels.discord.approval.own_words',
            'approval.reason' => 'channels.discord.approval.reason',
            'approval.scope' => 'channels.discord.approval.scope',
            'replay.gap' => 'channels.discord.replay.gap',
            'reply.cut' => 'channels.discord.reply.cut',
            'media.refused' => 'channels.discord.media.refused',
            'prompt.failed' => 'channels.discord.prompt.failed',
            default => 'channels.discord.' . $key,
        };
    }
}
