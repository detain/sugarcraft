<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Bridge;

use CandyCode\Bundles\MsTeams\Access\WhoAmI;
use CandyCode\Bundles\MsTeams\Candy\ServeError;
use CandyCode\Bundles\MsTeams\MsTeams\Commands;
use CandyCode\Bundles\MsTeams\Support\Keys;
use CandyCode\Bundles\MsTeams\Support\LiteralText;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\OutboundChunker;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use CandyCode\Bundles\MsTeams\Lang;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Bridge\AccessLine;
use SugarCraft\Plugins\Bridge\CommandLine;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;
use SugarCraft\Plugins\Bridge\ProgressLine;
use SugarCraft\Plugins\Bridge\ServeClient;
use SugarCraft\Plugins\Bridge\Speaker;
use SugarCraft\Plugins\Host\ApprovalRight;

/**
 * The Teams router: the shared {@see ConversationRouterCore} routing with the
 * Teams platform behavior layered on top through its hooks.
 *
 * What is Teams-specific here: per-conversation delivery chains (a reply's
 * chunks stay ordered within one conversation, and a failed chunk does not
 * stop the rest), the StreamingFace placeholder path for the final reply,
 * the `/help`, `/status`, `/cost` and `/whoami` commands, the proactive conversation
 * memory the notify door reads, and the Teams session grammar with its
 * colon-encoded conversation ids. Approvals keep the core's roster and
 * binding walls.
 *
 * MUTABLE ON PURPOSE: it mirrors live session state.
 */
final class ConversationRouter extends ConversationRouterCore
{
    /** @var array<string, PromiseInterface<void>> platform → tail of that face's chunk chain (per conversation below) */
    private array $deliveryTails = [];

    /** The concrete session map, for the Teams-only conversation memory the core does not carry. */
    private readonly SessionMap $teamsMap;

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
        $this->teamsMap = $map;
    }

    /** msteams-25: confirm at enqueue, so the claim only becomes permanent once dispatch is underway. */
    protected function confirmsInboundFirst(): bool
    {
        return true;
    }

    protected function turnStarted(\SugarCraft\Plugins\Bridge\PlatformFace $channel, array $ref): void
    {
        if ($channel instanceof StreamingFace) {
            $channel->awaitReply($ref, AwaitedReply::Turn);
        }
    }

    /**
     * A progressive placeholder whose reply never came must not keep ticking;
     * a reply that already settled it makes this a no-op.
     */
    protected function turnCompleted(\SugarCraft\Plugins\Bridge\PlatformFace $channel, array $ref): void
    {
        if ($channel instanceof StreamingFace) {
            $channel->abandonReply($ref);
        }
    }

    /**
     * msteams-19 (021): the cursor has ALREADY advanced past this seq, so the
     * event is counted but seen by no face. That is a silent no-op on an
     * at-least-once ledger, so it says its name.
     */
    protected function eventWithoutChannel(string $sessionId, string $key): void
    {
        $this->log->debug('durable_event_dropped_no_channel', ['session' => $sessionId, 'key' => $key]);
    }

    /**
     * `/help`, `/status`, `/cost` and `/whoami` are Teams commands; everything else is the core's.
     *
     * @param array{name:string, args:list<string>} $command
     */
    public function runCommand(string $platform, string $key, array $ref, array $command): void
    {
        $name = $command['name'];
        if (!$this->mayRunCommand($key, $ref, $name)) {
            return;
        }
        if (!\in_array($name, ['help', 'status', 'cost', 'whoami'], true)) {
            parent::runCommand($platform, $key, $ref, $command);

            return;
        }
        $channel = $this->channelFor($key);
        if ($channel === null) {
            return;
        }
        if ($name === 'help') {
            $this->deliver($channel, $ref, Commands::helpText($this->hasAccessControl()));

            return;
        }
        if ($name === 'whoami') {
            $speaker = Speaker::in((array) ($ref['__actor'] ?? []));
            if ($speaker !== null) {
                $this->sayLiterally($channel, $ref, WhoAmI::text($speaker));
            }

            return;
        }
        $this->sessionReport($channel, $key, $ref, $name);
    }

    /** @param array<string,string> $params */
    protected function sayAccess(\SugarCraft\Plugins\Bridge\PlatformFace $channel, array $ref, AccessLine $line, array $params = [], ?ProgressLine $progress = null): void
    {
        $this->deliver($channel, $ref, match ($line) {
            AccessLine::Command => Lang::t('channels.msteams.access.command', $params),
            AccessLine::Ended => Lang::t('channels.msteams.access.ended'),
            AccessLine::Stopped => Lang::t('channels.msteams.access.stopped'),
        }, $progress);
    }

    /**
     * Resolve the session a binding key rides, minting it on first contact.
     *
     * SINGLE-FLIGHT (msteams-15): concurrent first-contacts share ONE
     * in-flight promise per key — the TokenBroker::token() memo is the
     * house pattern. The cleaner arms are attached at creation time, so
     * they run on EVERY settle path: a success leaves the memo empty with
     * the binding in place (the `existing` door catches followers from
     * then on), and a failure leaves no trace — the next inbound mints a
     * fresh attempt instead of riding a poisoned promise forever.
     *
     * @param ?ServeClient $serve the connection of the person it is made for; null for the router's own
     *
     * @return PromiseInterface<string>
     */
    protected function sessionFor(string $key, array $ref, ?ServeClient $serve = null): PromiseInterface
    {
        $serve ??= $this->serve;
        $existing = $this->map->sessionIdFor($key);
        if ($existing !== null) {
            return \React\Promise\resolve($existing);
        }

        $pending = $this->creating[$key] ?? null;
        if ($pending !== null) {
            return $this->orForOneself($pending, $key, $ref, $serve);
        }

        // The memo is set before the create can settle: an in-process host settles at once, and
        // a settle that ran first would unset a memo not yet set (PL-5d).
        $deferred = new \React\Promise\Deferred();
        $this->creating[$key] = $deferred->promise();
        try {
            $serve->createSession($this->sessionName($key))->then(
                function (array $created) use ($key, $ref, $deferred): void {
                    unset($this->creating[$key]);
                    try {
                        $sessionId = (string) ($created['id'] ?? '');
                        if ($sessionId === '') {
                            throw new NoSessionIdException('session.create returned no id');
                        }
                        $this->map->bind($key, $sessionId);
                        $this->map->rememberConversation($sessionId, $key, self::address($ref));
                        $this->followNow($sessionId, $key);
                        $deferred->resolve($sessionId);
                    } catch (\Throwable $e) {
                        $deferred->reject($e);
                    }
                },
                function (\Throwable $e) use ($key, $deferred): void {
                    unset($this->creating[$key]);
                    $deferred->reject($e);
                },
            );
        } catch (\Throwable $e) {
            // A ServeClient that throws instead of returning a rejected promise must not strand
            // the memo: every later first-contact would ride a promise nothing will settle.
            unset($this->creating[$key]);
            $deferred->reject($e);
        }

        return $deferred->promise();
    }

    /**
     * Stamp the docs/SPEC.md §2.3 session grammar onto the existing `session.create` name
     * field (zero protocol change) so the core's ChannelToolPolicyService can
     * resolve this conversation's tool policy AT ADMISSION — the Discord
     * bundle's M5 twin, mirrored exactly. Teams keys by conversation id: the
     * DM ladder shapes (`dm:main`, `dm:<peer>`, `dm:<chan>:<peer>`,
     * `dm:acc:<chan>:<peer>`) match Discord's, so the same kind logic speaks
     * here — the aggregate is honestly a CHANNEL session (no per-sender
     * identity to bind), a per-peer shape is a DM session whose tail IS the
     * sender, and every other conversation id is a GROUP session. The
     * agentId segment is a placeholder: policy keys on channel + kind + id,
     * never on who runs the session. Without this stamp D6 per-channel
     * policy was dead config on Teams (agent: appeared nowhere in the
     * bundle).
     *
     * STEP-21 (candy-msteams-008): both legs now run the ONE encoding pass,
     * `encodeSegment()` — a policy spelling is no longer form-dependent. The
     * DM leg still collapses every ladder rung to the peer tail ON PURPOSE:
     * a DM session identifies the human it addresses, and existing store
     * rows are bound under that raw tail, so keeping the tail is store-key
     * stability, not asymmetry. The choice is safe by construction — an
     * explode() tail can never carry a colon, so `encodeSegment()` returns
     * the DM tail byte-for-byte and every name minted before this change
     * still resolves unchanged (no migration). ConversationRouterTest pins
     * both forms. One frozen quirk of the '%3A' scheme, documented rather
     * than fixed because group outputs are frozen: a raw id containing the
     * LITERAL text '%3A' would alias an encoded colon — Teams ids are
     * GUID-shaped or `<digits>:<name>@thread.v2` and carry no '%', so no
     * reachable collision exists today.
     */
    protected function sessionName(string $key): string
    {
        $rest = Keys::parse($key)['rest'];
        if (\str_starts_with($rest, 'dm:')) {
            if ($rest === 'dm:main') {
                return 'agent:main:msteams:channel:main';
            }
            // Every per-peer DM shape ends with the peer id; the tail rides
            // the same encodeSegment() pass as the group leg (a colon-free
            // tail — explode() guarantees it — comes back byte-identical).
            $segments = \explode(':', $rest);

            return 'agent:main:msteams:dm:' . $this->encodeSegment($segments[\count($segments) - 1]);
        }

        // Teams conversation ids carry their own colons ('19:<topic>@thread.v2').
        // The policy grammar reads exactly five segments (a colon inside the id
        // would push the name past ChannelToolPolicyService::parse()'s ceiling
        // and land the session in its fail-closed refusingAll bucket), so the
        // id rides colon-encoded: '%3A' for ':'. Per-group and per-sender
        // overrides in channels.json spell the id in this same encoded form;
        // the channel-level entry that makes D6 live on Teams reads the
        // 'msteams' segment regardless.
        return 'agent:main:msteams:group:' . $this->encodeSegment($rest);
    }

    /**
     * The single colon-encoding pass every session-name id segment rides
     * (STEP-21): ':' becomes '%3A' so the stamped name stays inside the
     * five-segment policy grammar. Group ids carry colons and get encoded;
     * DM peer tails never do, so the pass is a byte-identity for them —
     * one scheme, zero output change on either leg.
     */
    private function encodeSegment(string $segment): string
    {
        return \str_replace(':', '%3A', $segment);
    }

    /**
     * Chunks of one reply go out strictly in order: each waits for the one
     * before it to settle (a 429 retry included), so an out-of-order platform
     * completion can never reorder the answer. Chains are per conversation,
     * so unrelated conversations never queue behind each other.
     *
     * A face with an open progressive placeholder that waits for this text
     * takes it through finishReply(), whose first chunk replaces the placeholder.
     */
    protected function deliverChunks(\SugarCraft\Plugins\Bridge\PlatformFace $channel, array $ref, array $chunks, ?ProgressLine $line = null): PromiseInterface
    {
        $failed = null;
        $chain = $channel->name() . '|' . (string) ($ref['conversationId'] ?? '');
        $tail = $this->deliveryTails[$chain] ?? \React\Promise\resolve(null);
        $sends = $line !== null && $channel instanceof StreamingFace && $channel->openReply($ref)?->yieldsTo($line)
            ? [static fn () => $channel->finishReply($ref, $chunks)]
            : \array_map(static fn (string $chunk): \Closure => static fn () => $channel->deliver($ref, $chunk), $chunks);
        foreach ($sends as $send) {
            $tail = $tail
                ->then($send)
                ->then(null, function (\Throwable $e) use (&$failed): void {
                    $failed ??= $e;
                    $this->log->warn('deliver_failed', ['error' => $e->getMessage()]);
                });
        }
        $this->deliveryTails[$chain] = $tail;

        return $tail->then(static function () use (&$failed): ?\Throwable {
            return $failed;
        });
    }

    /**
     * One prompt out the serve door, media included. A media refusal (the
     * serve re-sniffs bytes and caps totals below the platform ceilings)
     * gets exactly one retry without attachments plus a disclosed notice —
     * the text was never the problem, and silent drops are not an option.
     *
     * @param ?ServeClient $serve the connection of the person it is sent for; null for the router's own
     *
     * @return PromiseInterface<mixed>
     */
    protected function sendPrompt(\SugarCraft\Plugins\Bridge\PlatformFace $channel, array $ref, string $sessionId, string $fenced, string $delivery, array $images = [], array $documents = [], ApprovalRight $approval = ApprovalRight::None, ?ServeClient $serve = null): PromiseInterface
    {
        // The placeholder of an earlier message stays open: its turn still runs.
        $awaits = CommandLine::is($fenced) ? AwaitedReply::Answer : AwaitedReply::Turn;
        $isItsOwn = $channel instanceof StreamingFace && $channel->beginReply($ref, $awaits);

        // A prompt the serve never admitted must NOT end as silence: the
        // placeholder closes (refresh tick stops) and the chat gets one
        // visible line: the host's own sentence when it wrote one for the
        // user, else a generic one. Any other wire error text stays log-only.
        // Callers do not chain on this promise, so the rejection ends here.
        return $this->sendPromptOnWire($serve ?? $this->serve, $channel, $ref, $sessionId, $fenced, $delivery, $images, $documents, $approval)->then(
            static function (mixed $result) use ($channel, $ref, $awaits, $isItsOwn): void {
                if ($isItsOwn && \is_string($result['admitted'] ?? null)) {
                    $channel->awaitReply($ref, $awaits->admittedAs($result['admitted']));
                }
            },
            function (\Throwable $error) use ($channel, $ref, $sessionId, $isItsOwn): void {
                if ($this->saysWhatTheHostSaid($channel, $ref, $error, $isItsOwn ? ProgressLine::Any : null)) {
                    return;
                }
                if ($isItsOwn) {
                    $channel->abandonReply($ref);
                }
                $this->log->warn('prompt_refused', ['session' => $sessionId, 'error' => $error->getMessage()]);
                $this->deliver($channel, $ref, Lang::t('channels.msteams.prompt.refused'));
            },
        );
    }

    /** @return PromiseInterface<mixed> */
    private function sendPromptOnWire(ServeClient $serve, \SugarCraft\Plugins\Bridge\PlatformFace $channel, array $ref, string $sessionId, string $fenced, string $delivery, array $images, array $documents, ApprovalRight $approval): PromiseInterface
    {
        if ($images === [] && $documents === []) {
            return $serve->send($sessionId, $fenced, $delivery, approval: $approval)->then(function (mixed $result) use ($sessionId, $delivery): mixed {
                $this->log->info('prompt_admitted', ['session' => $sessionId, 'delivery' => $delivery]);

                return $result;
            });
        }

        return $serve->send($sessionId, $fenced, $delivery, null, $images, $documents, $approval)->then(
            function (mixed $result) use ($sessionId, $delivery): mixed {
                $this->log->info('prompt_admitted', ['session' => $sessionId, 'delivery' => $delivery, 'media' => 1]);

                return $result;
            },
            function (\Throwable $error) use ($serve, $channel, $ref, $sessionId, $fenced, $delivery, $approval): PromiseInterface {
                if (!$this->isMediaRefusal($error)) {
                    throw $error;
                }
                $this->log->warn('media_refused', ['session' => $sessionId, 'kind' => $error instanceof ServeError ? $error->kind : 'unknown']);
                $this->deliver($channel, $ref, Lang::t('channels.msteams.media.refused'));

                return $serve->send($sessionId, $fenced, $delivery, approval: $approval);
            },
        );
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

    /**
     * `/status` and `/cost`: one read of the session's own snapshot. The
     * host reports status, queue and spend there; nothing here is estimated.
     */
    private function sessionReport(\SugarCraft\Plugins\Bridge\PlatformFace $channel, string $key, array $ref, string $name): void
    {
        $sessionId = $this->map->sessionIdFor($key);
        if ($sessionId === null) {
            $this->deliver($channel, $ref, Lang::t('channels.msteams.session.none_attached'));

            return;
        }
        $this->serve->call('session.get', ['sessionId' => $sessionId, 'limit' => 1])->then(
            function (array $snapshot) use ($channel, $ref, $sessionId, $name): void {
                $this->deliver($channel, $ref, $name === 'cost'
                    ? self::costText($snapshot)
                    : $this->statusText($sessionId, $snapshot));
            },
            fn (\Throwable $e) => $this->failWith($channel, $ref, Lang::t('channels.msteams.session.could_not_read', ['error' => $e->getMessage()])),
        );
    }

    /** @param array<string,mixed> $snapshot */
    private function statusText(string $sessionId, array $snapshot): string
    {
        $state = (string) ($snapshot['status'] ?? ($this->busy[$sessionId] ?? 'idle'));
        $queued = \is_array($snapshot['queued'] ?? null) ? \count($snapshot['queued']) : 0;
        $mode = (string) ($this->policy['queue']['mode'] ?? 'steer');
        $pending = 0;
        foreach ($this->askSession as $askId => $owner) {
            if ($owner === $sessionId && isset($this->presentedAsks[$askId])) {
                $pending++;
            }
        }
        $lines = [
            Lang::t('channels.msteams.status.heading'),
            Lang::t('channels.msteams.status.session', ['sessionId' => $sessionId]),
            Lang::t('channels.msteams.status.state', ['state' => $state]),
        ];
        if (\is_string($snapshot['model'] ?? null) && $snapshot['model'] !== '') {
            $lines[] = Lang::t('channels.msteams.status.model', ['model' => (string) $snapshot['model']]);
        }
        $lines[] = Lang::t('channels.msteams.status.queue_mode', ['mode' => $mode]);
        $lines[] = Lang::t('channels.msteams.status.queued', ['queued' => (string) $queued]);
        $lines[] = Lang::t('channels.msteams.status.approvals', ['pending' => (string) $pending])
            . ($pending > 0 ? Lang::t('channels.msteams.status.approvals_hint') : '');

        return \implode("\n", $lines);
    }

    /** @param array<string,mixed> $snapshot */
    private static function costText(array $snapshot): string
    {
        $spent = $snapshot['spentUsd'] ?? null;
        if (!\is_int($spent) && !\is_float($spent)) {
            return Lang::t('channels.msteams.cost.not_reported');
        }
        $unpriced = (bool) ($snapshot['spendUnpriced'] ?? false);

        return Lang::t('channels.msteams.cost.spend', ['amount' => \sprintf('%.4f', (float) $spent)])
            . ($unpriced ? Lang::t('channels.msteams.cost.lower_bound') : '');
    }

    /**
     * The conversation reply-address store the proactive-notify door reads.
     * Keyed by account + Teams conversation id, never by session.
     *
     * @param array<string,mixed> $ref
     */
    public function rememberTeamsConversation(string $account, string $conversationId, array $ref): void
    {
        $this->teamsMap->rememberTeamsConversation($account, $conversationId, $ref);
    }

    /** @return array<string,mixed>|null */
    public function teamsConversation(string $account, string $conversationId): ?array
    {
        return $this->teamsMap->teamsConversation($account, $conversationId);
    }

    /**
     * The core shows this text in the chat, so a missing-id failure answers from the
     * catalog; its English exception message stays in the log. Other failures keep the
     * core's default until their own copy is routed.
     */
    protected function failureReason(\Throwable $e): string
    {
        return $e instanceof NoSessionIdException
            ? Lang::t('channels.msteams.session.no_id')
            : parent::failureReason($e);
    }

    protected function asLiteral(array $ref, string $text): array
    {
        return [LiteralText::address($ref), LiteralText::of($text)];
    }

    /** Teams documents code blocks for this format alone, and that it takes no HTML. In `markdown` a link or a picture in the output would be live. */
    protected function codeBlockAddress(array $ref): array
    {
        return [LiteralText::FORMAT => 'extendedmarkdown'] + $ref;
    }

    /**
     * The catalog key a core-relative key names. Each key is spelled out here, so the
     * catalog guard sees every key the router asks for; an unlisted key falls back to
     * the channels.msteams namespace.
     */
    private static function catalogKey(string $key): string
    {
        return match ($key) {
            'session.could_not_open' => 'channels.msteams.session.could_not_open',
            'turn.cancel_failed' => 'channels.msteams.turn.cancel_failed',
            'router.dropped_queued' => 'channels.msteams.router.dropped_queued',
            'session.no_id' => 'channels.msteams.session.no_id',
            'session.new' => 'channels.msteams.session.new',
            'session.could_not_create' => 'channels.msteams.session.could_not_create',
            'turn.nothing_running' => 'channels.msteams.turn.nothing_running',
            'turn.cancelled' => 'channels.msteams.turn.cancelled',
            'approve.usage' => 'channels.msteams.approve.usage',
            'attach.none' => 'channels.msteams.attach.none',
            'model.failed' => 'channels.msteams.model.failed',
            'pair.not_wired' => 'channels.msteams.pair.not_wired',
            'queue.usage' => 'channels.msteams.queue.usage',
            'turn.error' => 'channels.msteams.turn.error',
            'turn.error_unknown' => 'channels.msteams.turn.error_unknown',
            'turn.done' => 'channels.msteams.turn.done',
            'command.queued' => 'channels.msteams.command.queued',
            'turn.spend_cap' => 'channels.msteams.turn.spend_cap',
            'approve.resolved_once' => 'channels.msteams.approve.resolved_once',
            'approve.resolved_always' => 'channels.msteams.approve.resolved_always',
            'approve.resolved_denied' => 'channels.msteams.approve.resolved_denied',
            'approve.resolved_default' => 'channels.msteams.approve.resolved_default',
            'approve.hint' => 'channels.msteams.approve.hint',
            'approval.always_needs_approver' => 'channels.msteams.approval.always_needs_approver',
            'approval.is_question' => 'channels.msteams.approval.is_question',
            'approval.refused' => 'channels.msteams.approval.refused',
            'approval.not_yours' => 'channels.msteams.approval.not_yours',
            'approval.asks' => 'channels.msteams.approval.asks',
            'approval.cut' => 'channels.msteams.approval.cut',
            'approval.inexact' => 'channels.msteams.approval.inexact',
            'approval.no_always' => 'channels.msteams.approval.no_always',
            'approval.not_shown_whole' => 'channels.msteams.approval.not_shown_whole',
            'approval.not_on_offer' => 'channels.msteams.approval.not_on_offer',
            'approval.own_words' => 'channels.msteams.approval.own_words',
            'approval.reason' => 'channels.msteams.approval.reason',
            'approval.scope' => 'channels.msteams.approval.scope',
            'replay.gap' => 'channels.msteams.replay.gap',
            'reply.cut' => 'channels.msteams.reply.cut',
            'media.refused' => 'channels.msteams.media.refused',
            'prompt.failed' => 'channels.msteams.prompt.failed',
            default => 'channels.msteams.' . $key,
        };
    }
}
