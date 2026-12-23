<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Host\ApprovalRight;
use SugarCraft\Plugins\Host\AskExpiry;
use SugarCraft\Plugins\Host\ChatReply;
use SugarCraft\Plugins\Host\HostRefusal;
use SugarCraft\Plugins\Support\PromptFence;

/**
 * The platform-neutral middle of a chat bridge: channel inbounds become
 * session prompts, serve events become channel output, and an approval ask is
 * presented on whichever platform its conversation belongs to (docs/SPEC.md §9.3's
 * one rule: "an incoming message is a prompt, an outgoing event is a reply").
 *
 * Delivery choice (docs/SPEC.md §9.2's queue/debounce mapping): idle → `queue` (the
 * server admits it as a fresh turn); busy + mention → `steer` (hand it to
 * the running turn, the protocol's own vocabulary); busy without a
 * mention → `queue` (park it after the turn).
 *
 * DURABLE CURSOR LAW: a durable event whose seq is at-or-below the stored
 * cursor has already been APPLIED (channel message sent, approval shown),
 * so a replay advances nothing and outputs nothing. Approvals ride
 * differently: a still-OPEN ask is re-presented from the subscribe result's
 * `pendingAsks` after every (re)follow, because the human may not have
 * answered yet. Re-presenting an ask that was answered elsewhere is harmless
 * by `permission.respond`'s first-valid-answer-wins law.
 *
 * APPROVAL POSTURE (docs/SPEC.md §7.9): `policy['approvals']` shapes presentation.
 * `enabled: false` falls back to the same-chat `/approve` text, `target`
 * restricts buttons to dm/channel conversations, `sessionFilter`/`agentFilter`
 * are regex doors, and `approvers` is the answer roster enforced by
 * {@see answerApproval()}. An answer from outside the roster is ignored: the
 * host never hears of it and the ask stays open. Behind the roster rides the
 * C-1 answer gate: every answer must prove conversation binding, and unbound
 * answers are refused fail-closed before they reach the permission response.
 *
 * EXTENSION. A bundle extends this class and supplies its platform code
 * through the protected hooks: {@see failureReason()} for error text,
 * {@see sessionName()} for the session grammar, {@see deliverChunks()} for
 * the reply path, {@see sendPrompt()} for the prompt
 * door, and the event and command hooks. The hooks default to the shared
 * behavior, so a bundle overrides only where its platform differs.
 * {@see channelFaces()} and {@see asLiteral()} have no shared default: no
 * platform goes without its own way to show text as typed.
 *
 * MUTABLE ON PURPOSE: it mirrors live session state.
 */
abstract class ConversationRouterCore
{
    /** Verdict words a text `/approve` or a button answer may name, mapped to the permission reply. */
    public const VERDICTS = [
        'once' => 'once',
        'always' => 'always',
        'deny' => 'reject',
    ];

    /** The host's tool that puts a question of the agent's to the user. */
    private const QUESTION_TOOL = 'AskUser';

    /** How many (ask, person) pairs {@see ignoresNonApprover()} remembers, against made-up ask ids. */
    private const TOLD_NOT_YOURS_MAX = 256;

    /** @var array<string, PlatformFace> "<platform>:<account>" (plus a bare "<platform>" fallback alias) → face */
    protected array $channels = [];

    /** @var array<string, PromiseInterface<string>> in-flight session.create continuations, keyed by binding key */
    protected array $creating = [];

    /** @var array<string, string> sessionId → serve status word */
    protected array $busy = [];

    /** @var array<string, true> askId → presented (dedupe double deliveries) */
    protected array $presentedAsks = [];

    /** @var array<string, string> askId → sessionId (an answer names only the ask) */
    protected array $askSession = [];

    /** @var array<string,bool> askId → whether it is a question the agent put to the user, which an approval does not answer */
    private array $askIsQuestion = [];

    /**
     * What arrived of an ask, and so may be allowed, by where it arrived: people who write to the
     * bot in different places may share one session.
     *
     * @var array<string, array<string, ApprovalPrompt>> askId → place → prompt
     */
    private array $askShown = [];

    /** @var array<string, array<string, true>> askId → place → a message waits there for the end of a rate limit */
    private array $askWaits = [];

    /** @var array<string, string> askId → per-ask answer nonce minted at presentation (C-1) */
    protected array $askNonce = [];

    /** @var array<string, string> askId → platform user id of the person whose turn asked, where the host says */
    private array $askPrincipal = [];

    /** @var array<string, string> askId → conversation key the ask was presented on (C-1 binding) */
    protected array $askConversation = [];

    /** @var array<string, array<string,mixed>> askId → presentation ref (where refusal lines are delivered) */
    protected array $askRef = [];

    /** @var array<string, string> "<askId>\0<userId>" → askId, for everybody told that the ask is not theirs, oldest first */
    private array $toldNotYours = [];

    protected ?QueueGate $queueGate = null;

    /** @var array<string, list<ApprovalRight>> conversation key → the right of each text waiting in the collect gate, oldest first */
    private array $collected = [];

    /** @var \Closure(string, array<string,mixed>, list<string>): void|null */
    protected ?\Closure $pairHandler = null;

    /**
     * @param \Closure(string, array<string,mixed>): string $translate resolves a key relative to the bundle's catalog, e.g. "session.could_not_open"
     */
    public function __construct(
        protected readonly ServeClient $serve,
        protected readonly SessionStore $map,
        protected readonly BridgeLog $log,
        protected readonly TextGuard $safety,
        protected readonly ChunkSplitter $chunker,
        protected readonly LoopInterface $loop,
        protected readonly \Closure $translate,
        protected readonly array $policy = [],
    ) {
        $serve->onEvent(fn (array $envelope) => $this->handleEvent($envelope));
        $serve->onFollowResult(function (string $sessionId, array $result): void {
            $this->consumeFollowResult($sessionId, $result);
        });
    }

    /**
     * Register a platform face. Multi-account bundles register one face per
     * account under the same platform (docs/SPEC.md §7.11): conversation keys carry the
     * account segment, so routing is by "<platform>:<account>" with the
     * FIRST face registered for a platform kept as the fallback for keys
     * whose account no longer has a face (history stays readable).
     */
    public function addChannel(PlatformFace $channel, string $account = ''): void
    {
        $platform = $channel->name();
        $this->channels[$platform . ':' . $account] = $channel;
        $this->channels[$platform] ??= $channel;
    }

    public function channel(string $name): ?PlatformFace
    {
        return $this->channels[$name] ?? null;
    }

    /** The face that owns a docs/SPEC.md §9.1 conversation key. */
    public function channelFor(string $conversationKey): ?PlatformFace
    {
        $parts = ConversationKey::parse($conversationKey);

        return $this->channels[$parts['platform'] . ':' . $parts['account']] ?? $this->channels[$parts['platform']] ?? null;
    }

    /** @return list<PlatformFace> */
    public function allChannels(): array
    {
        return \array_values($this->channels);
    }

    /**
     * First-delivery claim for a platform message id. Faces call this before
     * dispatching anything that is not idempotent (commands), since inbound()
     * only claims prompts.
     */
    public function claimInbound(string $platform, string $account, string $inboundId): bool
    {
        return $this->map->claimInbound($platform, self::claimId($account, $inboundId));
    }

    /** Release the crash window: the claimed inbound reached its dispatch stage (043). */
    public function confirmInbound(string $platform, string $account, string $inboundId): void
    {
        $this->map->confirmInbound($platform, self::claimId($account, $inboundId));
    }

    /** Two accounts in one room each get the message, under the same id, and each answers for itself. */
    private static function claimId(string $account, string $inboundId): string
    {
        return $account . ':' . $inboundId;
    }

    /** (042) an archived thread releases its binding so the sidecar stops growing monotonically. */
    public function releaseBinding(string $key): void
    {
        $this->map->forget($key);
    }

    /**
     * One inbound human message.
     *
     * @param array<string,mixed> $ref the adapter's reply address
     * @param list<array{name?:string,mime:string,data:string}> $images
     * @param list<array{name?:string,mime:string,data:string}> $documents
     * @param array<string,mixed> $actor who sent it (`userId`, `name`); without one the sender counts as unknown
     * @param list<string> $quotedAuthors user ids of other people whose words the face put into $text, '' for one it can't name
     */
    public function inbound(string $platform, string $key, array $ref, string $text, bool $isMention, ?string $inboundId = null, array $images = [], array $documents = [], array $actor = [], array $quotedAuthors = []): void
    {
        $account = ConversationKey::parse($key)['account'];
        if ($inboundId !== null && !$this->claimInbound($platform, $account, $inboundId)) {
            $this->log->debug('inbound_duplicate', ['platform' => $platform]);

            return;
        }
        $channel = $this->channelFor($key);
        if ($channel === null) {
            $this->log->warn('inbound_without_channel', ['platform' => $platform]);

            return;
        }

        $approval = ApprovalRight::lowest(
            $this->approvalRight((string) ($actor['userId'] ?? '')),
            ...\array_map(fn (string $author): ApprovalRight => $this->approvalRight($author), $quotedAuthors),
        );

        $this->sessionFor($key, $ref, $this->serveFor($actor))->then(function (string $sessionId) use ($platform, $account, $key, $ref, $text, $isMention, $channel, $images, $documents, $inboundId, $approval, $actor): void {
            $confirmFirst = $this->confirmsInboundFirst();
            if ($confirmFirst && $inboundId !== null) {
                $this->confirmInbound($platform, $account, $inboundId);
            }
            $this->map->rememberConversation($sessionId, $key, self::address($ref));
            $this->dispatch($channel, $ref, $sessionId, $key, $text, $isMention, $images, $documents, $approval, $actor);
            // (043) post-enqueue is the honest "we have it now" moment: the
            // dispatch synchronously reached the queue/prompt stage, so a
            // later redelivery must suppress even across restarts.
            if (!$confirmFirst && $inboundId !== null) {
                $this->confirmInbound($platform, $account, $inboundId);
            }
        }, function (\Throwable $e) use ($channel, $ref): void {
            if (!$this->endedMeanwhile($channel, $ref, $e)) {
                $this->failWith($channel, $ref, $this->t('session.could_not_open', ['error' => $this->failureReason($e)]));
            }
        });
    }

    // ── access control ──────────────────────────────────────────────────

    /** Whether everything is done for a {@see Speaker}, and the roster of approvers has no say. */
    protected function hasAccessControl(): bool
    {
        return $this->serve instanceof ServesPeople;
    }

    /**
     * The connection to do something on for the sender of a message. With access control on,
     * the one of a sender nobody let in refuses all of it.
     *
     * @param array<string,mixed> $actor
     */
    protected function serveFor(array $actor): ServeClient
    {
        $speaker = Speaker::in($actor);

        return $this->serve instanceof ServesPeople && $speaker !== null ? $this->serve->actingFor($speaker) : $this->serve;
    }

    /**
     * Whether the sender may use a command that is answered here and not by the host, by their
     * policy; tells them if not. What the host judges itself is always passed on: `/stop`, since
     * everybody may stop their own turn, and `/approve`. Every policy lists `/help`, `/whoami`
     * and `/status`.
     *
     * @param array<string,mixed> $ref
     */
    protected function mayRunCommand(string $key, array $ref, string $name): bool
    {
        if (!$this->hasAccessControl()) {
            return true;
        }
        $speaker = Speaker::in((array) ($ref['__actor'] ?? []));
        $channel = $this->channelFor($key);
        if ($speaker === null || $channel === null) {
            $this->log->warn('command_without_speaker', ['name' => $name]);

            return false;
        }
        $may = match (true) {
            \in_array($name, ['stop', 'approve'], true) => true,
            // Who lets others in decides for everybody, like an answer that lasts.
            $name === 'pair' => $speaker->mayUse($name) && $speaker->approvesAll(),
            default => $speaker->mayUse($name),
        };
        if (!$may) {
            $this->log->info('command_not_allowed', ['name' => $name]);
            $this->sayAccess($channel, $ref, AccessLine::Command, ['name' => $name]);
        }

        return $may;
    }

    /**
     * Say something only a bot with access control says. The shared default says nothing: a
     * bundle that turns access control on brings the texts.
     *
     * @param array<string,mixed>  $ref
     * @param array<string,string> $params
     * @param ?ProgressLine        $progress the open progress line it takes over; null posts it beside any
     */
    protected function sayAccess(PlatformFace $channel, array $ref, AccessLine $line, array $params = [], ?ProgressLine $progress = null): void
    {
        $this->log->debug('access_line_without_text', ['line' => $line->value]);
    }

    /**
     * Whether something was not done because its sender lost their access after they were let
     * in; they are told so then.
     *
     * @param array<string,mixed> $ref
     */
    protected function endedMeanwhile(PlatformFace $channel, array $ref, \Throwable $error, ?ProgressLine $progress = null): bool
    {
        if (!$error instanceof AccessRefused) {
            return false;
        }
        $this->log->info('access_ended_meanwhile', ['error' => $error->getMessage()]);
        $this->sayAccess($channel, $ref, AccessLine::Ended, progress: $progress);

        return true;
    }

    /**
     * A reply address as it may be stored: where it leads, and not who wrote last.
     *
     * @param array<string,mixed> $ref
     *
     * @return array<string,mixed>
     */
    final protected static function address(array $ref): array
    {
        unset($ref['__actor'][Speaker::KEY]);

        return $ref;
    }

    /**
     * Route one admitted inbound: the docs/SPEC.md §9.2 queue vocabulary decides arrival.
     *
     * steer  — a mention while the turn runs piggybacks on it;
     * interrupt — a mention while busy cancels the turn, then sends;
     * collect — plain queued text coalesces through the QueueGate, a command goes alone;
     * queue  — the default: it waits its turn (bridge legacy shape).
     *
     * @param list<array{name?:string,mime:string,data:string}> $images
     * @param list<array{name?:string,mime:string,data:string}> $documents
     * @param array<string,mixed> $actor who sent it
     */
    private function dispatch(PlatformFace $channel, array $ref, string $sessionId, string $key, string $text, bool $isMention, array $images, array $documents, ApprovalRight $approval, array $actor = []): void
    {
        $serve = $this->serveFor($actor);
        $busy = ($this->busy[$sessionId] ?? 'idle') !== 'idle';
        $mode = (string) (($this->policy['queue']['mode'] ?? 'steer'));
        // A shell reads every character, so the escapes for the model would run another command.
        // It goes without the characters the fence deletes, but with those the host deletes itself.
        $line = $this->safety->outbound(PromptFence::stripUnicodeTags($text));
        $fenced = CommandLine::isShell($line) ? $line : $this->safety->fence($text);

        if ($busy && $isMention && $mode === 'interrupt') {
            if ($this->hasAccessControl()) {
                // The host knows whose turn runs: it ends the sender's own, and queues behind anybody else's.
                $this->sendPrompt($channel, $ref, $sessionId, $fenced, 'interrupt', $images, $documents, $approval, $serve);
                $channel->typing($ref);

                return;
            }
            $this->serve->cancel($sessionId)
                ->then(
                    fn () => $this->sendPrompt($channel, $ref, $sessionId, $fenced, 'queue', $images, $documents, $approval),
                    fn (\Throwable $e) => $this->failWith($channel, $ref, $this->t('turn.cancel_failed', ['error' => $this->failureReason($e)])),
                );
            $channel->typing($ref);

            return;
        }

        $delivery = $busy && $isMention ? 'steer' : 'queue';

        if ($delivery === 'queue' && $mode === 'collect' && $this->queueGate !== null && $images === [] && $documents === [] && $text !== '') {
            //  collect coalesces plain queued text; media always rides its own
            //  prompt — the serve media caps (docs/SPEC.md §9.4) forbid surprise merges.
            //  With access control each person's texts are merged with their own only.
            $speaker = Speaker::in($actor);
            $gate = $speaker === null ? $key : $key . "\0" . $speaker->person->key();
            $this->collected[$gate][] = $approval;
            $dropped = $this->queueGate->push($gate, $fenced, function (array $items) use ($channel, $ref, $sessionId, $gate, $serve): void {
                foreach ($this->collectedPrompts($gate, $items) as [$prompt, $right]) {
                    $this->sendPrompt($channel, $ref, $sessionId, $prompt, 'queue', approval: $right, serve: $serve);
                }
                $channel->typing($ref);
            });

            if ($dropped > 0) {
                $this->deliver($channel, $ref, $this->t('router.dropped_queued', ['count' => (string) $dropped]));
            }

            return;
        }

        $this->sendPrompt($channel, $ref, $sessionId, $fenced, $delivery, $images, $documents, $approval, $serve);
        $channel->typing($ref);
    }

    /**
     * What $userId may do about approvals, by the roster {@see answerApproval()} enforces. A
     * bundle with a stricter answer posture overrides this to match it.
     */
    protected function approvalRight(string $userId): ApprovalRight
    {
        if ($userId === '') {
            return ApprovalRight::None;
        }
        $approvers = $this->approvers();
        if ($approvers === []) {
            return ApprovalRight::Open;
        }

        return \in_array($userId, $approvers, true) ? ApprovalRight::Named : ApprovalRight::None;
    }

    /** @return list<string> the configured approver roster; empty when nobody is named */
    private function approvers(): array
    {
        return \array_values(\array_map('strval', (array) ($this->policy['approvals']['approvers'] ?? $this->policy['approvers'] ?? [])));
    }

    /**
     * One flushed collect batch as the prompts to send, in order: what could be a command goes
     * alone, with the right of its sender ({@see CommandLine::standsAlone()}), and the texts between
     * two of those go together, with the lowest right among them. The gate drops the oldest texts first,
     * so the batch is the newest of what was pushed. A batch this router knows too few senders of
     * has no right.
     *
     * @param list<string> $items
     * @return list<array{string, ApprovalRight}>
     */
    private function collectedPrompts(string $key, array $items): array
    {
        $known = $this->collected[$key] ?? [];
        unset($this->collected[$key]);
        $known = \count($known) < \count($items)
            ? \array_fill(0, \count($items), ApprovalRight::None)
            : \array_slice($known, \count($known) - \count($items));

        $groups = [];
        $open = false;
        foreach ($items as $i => $item) {
            $alone = CommandLine::standsAlone($item);
            if (!$open || $alone) {
                $groups[] = [];
            }
            $groups[\array_key_last($groups)][] = [$item, $known[$i]];
            $open = !$alone;
        }

        return \array_map(static fn (array $group): array => [
            CommandLine::together(\array_column($group, 0)),
            ApprovalRight::lowest(...\array_column($group, 1)),
        ], $groups);
    }

    /**
     * One command from the chat. Its sender rides in `$ref['__actor']` (`userId`, `name`).
     *
     * @param array{name:string, args:list<string>} $command
     */
    public function runCommand(string $platform, string $key, array $ref, array $command): void
    {
        $channel = $this->channelFor($key);
        if ($channel === null) {
            return;
        }
        [$name, $args] = [$command['name'], $command['args']];
        if (!$this->mayRunCommand($key, $ref, $name)) {
            return;
        }
        $serve = $this->serveFor((array) ($ref['__actor'] ?? []));

        switch ($name) {
            case 'new':
                // M-4: the replacement session carries the SAME channel-policy
                // grammar as the auto-bound one — a free-text argument here
                // used to land as the session name, silently dropping the
                // conversation out of its D6 policy binding (and, worse, a
                // title typed 'agent:...' would have tripped the core's
                // fail-closed refusingAll). Positional args are advisory.
                $serve->createSession($this->sessionName($key))
                    ->then(function (array $created) use ($key, $ref, $channel): void {
                        $sessionId = (string) ($created['id'] ?? '');
                        if ($sessionId === '') {
                            $this->failWith($channel, $ref, $this->t('session.no_id'));

                            return;
                        }
                        $this->map->bind($key, $sessionId);
                        $this->map->rememberConversation($sessionId, $key, self::address($ref));
                        $this->followNow($sessionId, $key);
                        $this->deliver($channel, $ref, $this->t('session.new', ['sessionId' => $sessionId]));
                    }, function (\Throwable $e) use ($channel, $ref): void {
                        if (!$this->endedMeanwhile($channel, $ref, $e)) {
                            $this->failWith($channel, $ref, $this->t('session.could_not_create', ['error' => $this->failureReason($e)]));
                        }
                    });
                break;
            case 'stop':
                $sessionId = $this->map->sessionIdFor($key);
                if ($sessionId === null) {
                    $this->deliver($channel, $ref, $this->t('turn.nothing_running'));

                    return;
                }
                $serve->cancel($sessionId)
                    ->then(
                        fn () => $this->deliver($channel, $ref, $this->t('turn.cancelled')),
                        function (\Throwable $e) use ($channel, $ref): void {
                            if (!$this->hasAccessControl() || !$this->saysWhatTheHostSaid($channel, $ref, $e)) {
                                $this->failWith($channel, $ref, $this->t('turn.cancel_failed', ['error' => $this->failureReason($e)]));
                            }
                        },
                    );
                break;
            case 'approve':
                $askId = (string) ($args[0] ?? '');
                $verdict = self::VERDICTS[\strtolower((string) ($args[1] ?? 'once'))] ?? null;
                $sessionId = $this->askSession[$askId] ?? $this->map->sessionIdFor($key);
                if ($askId === '' || $verdict === null || $sessionId === null) {
                    $this->deliver($channel, $ref, $this->t('approve.usage'));

                    return;
                }
                $this->answerApproval($sessionId, $askId, $verdict, (array) ($ref['__actor'] ?? []), '', $key, 'text', $ref);
                break;
            case 'model':
                $sessionId = $this->map->sessionIdFor($key);
                if ($sessionId === null) {
                    $this->deliver($channel, $ref, $this->t('attach.none'));

                    return;
                }
                // An argument-less command carries no args key at all: the candy-code
                // wire refuses an empty args string with invalid_params. Same shape as
                // candy-code's Chat.php command.exec (the trimmed-empty check there).
                $argText = \trim(\implode(' ', $args));
                $params = [
                    'sessionId' => $sessionId,
                    'name' => 'model',
                    'approval' => $this->approvalRight((string) ($ref['__actor']['userId'] ?? ''))->value,
                ];
                if ($argText !== '') {
                    $params['args'] = $argText;
                }
                $serve->call('command.exec', $params)->then(
                    fn (array $result) => $this->sayAnswer($channel, $ref, ChatReply::CommandOutput, $this->commandAnswer($result)),
                    function (\Throwable $e) use ($channel, $ref): void {
                        if (!$this->saysWhatTheHostSaid($channel, $ref, $e)) {
                            $this->failWith($channel, $ref, $this->t('model.failed', ['error' => $this->failureReason($e)]));
                        }
                    },
                );
                break;
            case 'pair':
                $handler = $this->pairHandler;
                if ($handler === null) {
                    $this->deliver($channel, $ref, $this->t('pair.not_wired'));

                    return;
                }
                $handler($key, $ref, $args);
                break;
            case 'queue':
                $text = \implode(' ', $args);
                if ($text === '') {
                    $this->deliver($channel, $ref, $this->t('queue.usage'));

                    return;
                }
                $this->inbound($platform, $key, $ref, $text, false, actor: (array) ($ref['__actor'] ?? []));
                break;
            default:
                $this->log->debug('command_unhandled', ['name' => $name]);
        }
    }

    // ── serve → channel ─────────────────────────────────────────────────

    /** @param array<string,mixed> $envelope */
    private function handleEvent(array $envelope): void
    {
        $sessionId = (string) ($envelope['sessionId'] ?? '');
        $type = (string) ($envelope['type'] ?? '');
        $durable = (bool) ($envelope['durable'] ?? false);
        $seq = isset($envelope['seq']) ? (int) $envelope['seq'] : null;
        $data = \is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        if ($sessionId === '' || $type === '') {
            return;
        }

        // Server-scope liveness: the tick proves the socket breathes.
        if ($seq === null && !$durable) {
            return; // ephemeral noise: deltas, steps — assistant.completed is the contract
        }

        $conversation = $this->map->lastConversation($sessionId);
        if ($conversation === null) {
            return; // nobody's conversation owns this session
        }
        $key = $conversation['key'];
        $channel = $this->channelFor($key);

        if ($durable && $seq !== null) {
            if ($seq <= $this->map->cursorForSession($sessionId)) {
                return; // already applied — replay is for the cursor, not the channel
            }
            $this->map->noteSeqForSession($sessionId, $seq);
        }
        if ($channel === null) {
            $this->eventWithoutChannel($sessionId, $key);

            return;
        }

        switch ($type) {
            case 'assistant.completed':
                $content = (string) ($data['content'] ?? '');
                if ($content !== '') {
                    $this->deliverReply($channel, $conversation['ref'], $content);
                }
                break;
            case 'message.created':
                $this->showChatReply($channel, $conversation['ref'], $data);
                break;
            case 'permission.requested':
                $this->presentApproval($sessionId, $data);
                break;
            case 'permission.resolved':
                $askId = (string) ($data['askId'] ?? '');
                if ($askId !== '') {
                    unset($this->presentedAsks[$askId], $this->askSession[$askId], $this->askPrincipal[$askId], $this->askIsQuestion[$askId], $this->askShown[$askId], $this->askNonce[$askId], $this->askConversation[$askId], $this->askRef[$askId]);
                    $this->toldNotYours = \array_filter($this->toldNotYours, static fn (string $told): bool => $told !== $askId);
                    $verdict = (string) ($data['reply'] ?? 'resolved');
                    foreach ($this->channelFaces() as $candidate) {
                        $candidate->retireApproval($askId, $this->resolvedLine($verdict, $data));
                    }
                }
                break;
            case 'session.status':
                $this->busy[$sessionId] = (string) ($data['status'] ?? 'idle');
                break;
            case 'turn.started':
                $this->turnStarted($channel, $conversation['ref']);
                break;
            case 'turn.completed':
                $stop = (string) ($data['stopReason'] ?? '');
                if ($stop === 'cancelled' && $this->serve instanceof ServesPeople && $this->serve->endedByAccess($sessionId)) {
                    $this->sayAccess($channel, $conversation['ref'], AccessLine::Stopped);
                }
                if ($stop === 'error') {
                    $this->sayLiterally($channel, $conversation['ref'], $this->t('turn.error', ['error' => (string) ($data['error'] ?? $this->t('turn.error_unknown'))]));
                }
                $this->turnCompleted($channel, $conversation['ref']);
                break;
            case 'spend_cap.breached':
                $this->deliver($channel, $conversation['ref'], $this->t('turn.spend_cap'));
                break;
            default:
                break;
        }
    }

    /**
     * A transcript row that answers the chat, shown to everyone in the room. Any other row is
     * either on its way as an event of its own or was typed somewhere else.
     *
     * @param array<string,mixed> $ref
     * @param array<string,mixed> $row
     */
    private function showChatReply(PlatformFace $channel, array $ref, array $row): void
    {
        $kind = ChatReply::on($row);
        if ($kind === null || !\is_string($row['content'] ?? null)) {
            return;
        }
        // No turn follows that would close the progress line of its message.
        if ($kind === ChatReply::Refused) {
            $this->sayLiterally($channel, $ref, $row['content'], ProgressLine::WithoutATurn);

            return;
        }
        $this->sayAnswer($channel, $ref, $kind, $row['content'], ProgressLine::OfACommand);
    }

    /**
     * What the host answered, now or late. The output of a command is a code block; the answer of
     * a host command is literal, since it repeats what was typed (the title of a `/rename`).
     *
     * @param array<string,mixed> $ref
     * @param ?ProgressLine $line the open progress line it takes over; null posts it beside any
     */
    private function sayAnswer(PlatformFace $channel, array $ref, ChatReply $kind, string $content, ?ProgressLine $line = null): void
    {
        $text = ChatReplyText::of($kind, $content, $this->safety, fn (int $shown, int $total): string => $this->t('reply.cut', ['shown' => (string) $shown, 'total' => (string) $total]));
        if ($text === '') {
            return;
        }
        $limit = $channel->textChunkLimit();
        if ($kind === ChatReply::ShellOutput) {
            $this->deliverChunks($channel, $this->codeBlockAddress($ref), $this->chunker->chunk($text, $limit, $channel->maxLinesPerMessage()), $line);

            return;
        }
        [$to, $literal] = $this->asLiteral($ref, $text);
        $chunks = $this->chunker->chunk($literal, $limit, $channel->maxLinesPerMessage());
        if (\count($chunks) > 1) {
            // Cut before the escape, so that none is cut from its character; one at most doubles the text.
            $chunks = \array_map(
                fn (string $chunk): string => $this->asLiteral($ref, $chunk)[1],
                $this->chunker->chunk($text, \max(1, \intdiv($limit, 2) - 16), $channel->maxLinesPerMessage()),
            );
        }
        $this->deliverChunks($channel, $to, $chunks, $line);
    }

    /**
     * The answer in a `command.exec` result, `{rows: [{role, content, uiOnly}], effects: []}`. The
     * row of the user only repeats the command. `uiOnly` says that the model is not shown a row,
     * and nearly every answer has it.
     *
     * @param array<string,mixed> $result
     */
    private function commandAnswer(array $result): string
    {
        $parts = [];
        foreach ((array) ($result['rows'] ?? []) as $row) {
            if (\is_array($row) && ($row['role'] ?? '') !== 'user' && \trim((string) ($row['content'] ?? '')) !== '') {
                $parts[] = \trim((string) $row['content']);
            }
        }
        if ($parts !== []) {
            return \implode("\n\n", $parts);
        }

        return ($result['admitted'] ?? '') === 'queued' ? $this->t('command.queued') : $this->t('turn.done');
    }

    private function resolvedLine(string $verdict, array $data): string
    {
        // The note is a name its owner chose.
        $who = isset($data['note']) && \is_string($data['note']) && $data['note'] !== '' ? ' (' . $this->asLiteral([], \str_replace("\n", ' ', HostRefusal::plain($data['note'])))[1] . ')' : '';

        return match ($verdict) {
            'once' => $this->t('approve.resolved_once', ['who' => $who]),
            'always' => $this->t('approve.resolved_always', ['who' => $who]),
            'reject' => $this->t('approve.resolved_denied', ['who' => $who]),
            default => $this->t('approve.resolved_default'),
        };
    }

    /**
     * exec-approval posture (docs/SPEC.md §7.9): target/session/agent doors first, then
     * either the button payload or the same-chat text fallback. Approver
     * identity is enforced at answer time in answerApproval() — the
     * configured roster is one wall; the per-ask nonce minted below and
     * the conversation binding recorded beside it are the C-1 answer gate
     * behind it.
     *
     * agentFilter matches against the ask's tool + arguments haystack: the
     * v1 serve event carries no agent identity, so this is tool-scoped
     * best-effort (disclosed, not silently narrower than the name claims).
     *
     * @param array<string,mixed> $ask
     */
    private function presentApproval(string $sessionId, array $ask): void
    {
        $askId = (string) ($ask['askId'] ?? '');
        if ($askId === '' || isset($this->presentedAsks[$askId])) {
            return;
        }
        $conversation = $this->map->lastConversation($sessionId);
        if ($conversation === null) {
            return;
        }
        $channel = $this->channelFor($conversation['key']);
        if ($channel === null) {
            return;
        }
        $conversationKey = (string) $conversation['key'];
        $approvals = (array) ($this->policy['approvals'] ?? []);
        $target = (string) ($approvals['target'] ?? 'both');
        $isDm = \str_contains($conversationKey, ':dm:');
        if (($target === 'dm' && !$isDm) || ($target === 'channel' && $isDm)) {
            return; // stays pending — answerable where the target allows, or via /approve
        }
        $sessionFilter = (string) ($approvals['sessionFilter'] ?? '');
        if ($sessionFilter !== '' && !$this->regexPasses($sessionFilter, $sessionId . ' ' . $conversationKey)) {
            return;
        }
        $agentFilter = (string) ($approvals['agentFilter'] ?? '');
        if ($agentFilter !== '') {
            $haystack = (string) ($ask['tool'] ?? '') . ' ' . \json_encode($ask['arguments'] ?? [], \JSON_UNESCAPED_SLASHES);
            if (!$this->regexPasses($agentFilter, $haystack)) {
                return;
            }
        }
        $nonce = \bin2hex(\random_bytes(8));
        $this->presentedAsks[$askId] = true;
        $this->askSession[$askId] = $sessionId;
        $this->askIsQuestion[$askId] = self::isQuestion($ask);
        $this->rememberWhoseAsk($askId, $ask);
        $this->askNonce[$askId] = $nonce;
        $this->askConversation[$askId] = $conversationKey;
        $this->askRef[$askId] = (array) $conversation['ref'];
        if (!(bool) ($approvals['enabled'] ?? true)) {
            $this->sayApproval($channel, $this->askRef[$askId], $askId, $ask);

            return;
        }
        $ref = $this->askRef[$askId];
        $prompt = $this->approvalPrompt($ask)->fitting($channel->approvalFits(...));
        $channel->promptApproval($ref, $sessionId, $ask, $nonce, $prompt)->then(
            fn () => $this->arrived($askId, $ref, $prompt),
            function (\Throwable $e) use ($channel, $ref, $askId, $ask): void {
                $this->log->warn('approval_prompt_failed', ['error' => $e->getMessage()]);
                if (!$this->waitedFor($e, $askId, $ref, fn () => $this->sayApproval($channel, $ref, $askId, $ask, false))) {
                    $this->sayApproval($channel, $ref, $askId, $ask);
                }
            },
        );
    }

    /**
     * Only what arrived counts as shown, and only while the ask is open.
     *
     * @param array<string,mixed> $ref
     */
    private function arrived(string $askId, array $ref, ApprovalPrompt $prompt): void
    {
        if (isset($this->askSession[$askId])) {
            $this->askShown[$askId][self::placeOf($ref)] = $prompt;
        }
    }

    /**
     * Whether $error ends by itself while the ask can still be answered; $again runs then, unless
     * the ask has arrived at $ref meanwhile. A place has one wait per ask at a time.
     *
     * @param array<string,mixed> $ref
     * @param \Closure(): void $again
     */
    private function waitedFor(\Throwable $error, string $askId, array $ref, \Closure $again): bool
    {
        $seconds = $error instanceof RetryLater ? $error->retryAfter() : 0.0;
        if ($seconds <= 0.0 || $seconds > AskExpiry::ASK_EXPIRY_SECONDS) {
            return false;
        }
        $place = self::placeOf($ref);
        if (isset($this->askWaits[$askId][$place])) {
            return true;
        }
        $this->askWaits[$askId][$place] = true;
        $this->loop->addTimer($seconds, function () use ($askId, $place, $again): void {
            unset($this->askWaits[$askId][$place]);
            if (($this->askWaits[$askId] ?? []) === []) {
                unset($this->askWaits[$askId]);
            }
            if (isset($this->askSession[$askId]) && !isset($this->askShown[$askId][$place])) {
                $again();
            }
        });

        return true;
    }

    /** @param array<string,mixed> $ref */
    private static function placeOf(array $ref): string
    {
        return (string) ($ref['conversationId'] ?? $ref['channelId'] ?? '');
    }

    /**
     * What $ask looks like here, without the answers {@see answerApproval()} would refuse.
     *
     * @param array<string,mixed> $ask
     */
    private function approvalPrompt(array $ask): ApprovalPrompt
    {
        $prompt = ApprovalPrompt::of($ask, $this->safety->outbound(...), $this->t(...));
        $closed = $this->approvalsClosed();
        if ($closed !== null) {
            return $prompt->unanswerable($closed);
        }
        if (self::isQuestion($ask)) {
            return $prompt->denyOnly($this->t('approval.is_question'));
        }

        return $this->approvers() === [] && !$this->hasAccessControl() ? $prompt->withoutAlways() : $prompt;
    }

    /** Why this bundle refuses every answer to an approval, null when it takes answers. */
    protected function approvalsClosed(): ?string
    {
        return null;
    }

    /**
     * Show the ask at $ref as one literal message, with the line that answers it. The text a chat
     * takes is not what a card takes, so what may be allowed is found out again.
     *
     * If the message does not arrive, the next `/approve` or follow shows the ask again.
     *
     * @param array<string,mixed> $ref
     * @param array<string,mixed> $ask
     * @param bool $mayWait whether a rate limit is worth one more try
     */
    private function sayApproval(PlatformFace $channel, array $ref, string $askId, array $ask, bool $mayWait = true): void
    {
        $literal = fn (ApprovalPrompt $prompt): array => $this->asLiteral($ref, $prompt->text() . ($prompt->words() === [] ? '' : "\n" . $this->t('approve.hint', ['askId' => $askId, 'words' => \implode('|', $prompt->words())])));
        $chunks = fn (ApprovalPrompt $prompt): array => $this->chunker->chunk($literal($prompt)[1], $channel->textChunkLimit(), $channel->maxLinesPerMessage());
        $prompt = $this->approvalPrompt($ask)->fitting(static fn (ApprovalPrompt $prompt): bool => \count($chunks($prompt)) <= 1);
        $this->deliverChunks($channel, $literal($prompt)[0], $chunks($prompt))->then(function (?\Throwable $failure) use ($channel, $ref, $askId, $ask, $prompt, $mayWait): void {
            if ($failure === null) {
                $this->arrived($askId, $ref, $prompt);
            } elseif (!$mayWait || !$this->waitedFor($failure, $askId, $ref, fn () => $this->sayApproval($channel, $ref, $askId, $ask, false))) {
                $this->log->warn('approval_not_shown', ['ask' => $askId]);
                unset($this->presentedAsks[$askId]);
            }
        });
    }

    /**
     * A human answered (button press, card submit, or the text fallback).
     *
     * Two walls, in order (C-1), both BEFORE anything reaches
     * respondPermission: an answer from outside the configured approver
     * roster is ignored ({@see ignoresNonApprover()}); then the BINDING wall
     * refuses fail-closed any answer that cannot prove it belongs to this
     * ask: the button/card face must carry the nonce minted at presentation
     * and answer inside the ask's conversation; the text face must answer
     * inside the ask's conversation. Either way the ask stays pending for a
     * legitimate approver, and the chat gets a line that says so.
     *
     * A question the agent put to the user (`AskUser`) takes words for an
     * answer, and an approval carries none: passed on, it reached the agent
     * as the approver's name in the user's mouth, or as a yes nobody said. It
     * is refused with a line that says so, and the question stays open.
     * Denying one declines it.
     *
     * Nobody allows what they were not shown: an ask that did not arrive where
     * the answer comes from is shown there and waits for the next answer, and
     * what did not fit, or was not on offer, is refused with a line that says so.
     *
     * @param array<string,mixed> $actor
     * @param string              $nonce           custom_id / card-data nonce ('' = text face)
     * @param string|null         $conversationKey the conversation the ANSWER arrived on
     * @param string              $face            'button' | 'card' | 'text'
     * @param array<string,mixed> $answerRef       where the answer arrived, to tell its author something; [] = where the ask was presented
     */
    public function answerApproval(string $sessionId, string $askId, string $verdict, array $actor, string $nonce = '', ?string $conversationKey = null, string $face = 'text', array $answerRef = []): void
    {
        if ($this->ignoresNonApprover($askId, $actor, $conversationKey, $answerRef)) {
            return;
        }
        $userId = (string) ($actor['userId'] ?? '');
        if ($this->hasAccessControl()) {
            if ($verdict === 'always' && Speaker::in($actor)?->approvesAll() !== true) {
                $this->log->warn('approval_always_not_allowed', ['ask' => $askId]);
                $there = $answerRef !== [] ? $answerRef : ($this->askRef[$askId] ?? []);
                if ($there !== []) {
                    $this->sayAt((string) $conversationKey, $there, 'approval.no_always');
                }

                return;
            }
        } elseif ($this->approvers() === [] && $verdict === 'always') {
            // A persistent grant needs a named approver; an open roster may
            // still answer once or deny, and the ask stays open otherwise.
            $this->log->warn('approval_always_without_approver', ['ask' => $askId, 'actor' => $userId]);
            $this->refuseAlways($askId);

            return;
        }
        if (!$this->answerIsBound($sessionId, $askId, $nonce, $conversationKey, $face)) {
            $this->refuseUnbound($askId, $userId, $face);

            return;
        }
        // A button is on the card that was presented; a text says where it comes from.
        $there = $face === 'text' && $answerRef !== [] ? $answerRef : $this->askRef[$askId];
        $shown = $this->askShown[$askId][self::placeOf($there)] ?? null;
        if ($verdict !== 'reject' && $shown === null) {
            // Not presented here (`/approve` after a restart, an ask a filter
            // keeps out of this chat, or one that went to somebody else), or
            // the message failed.
            $this->pendingAsk($askId)->then(function (?array $ask) use ($sessionId, $askId, $userId, $conversationKey, $there): void {
                if ($ask === null || (string) ($ask['sessionId'] ?? $sessionId) !== $sessionId) {
                    // An ask of another conversation is none of this one's, nor is what it would run.
                    $this->log->warn('answer_for_unknown_ask', ['ask' => $askId]);
                    $this->sayAt((string) $conversationKey, $there, 'approval.refused');
                    unset($this->askConversation[$askId], $this->askRef[$askId]);

                    return;
                }
                if ($this->askIsQuestion[$askId]) {
                    $this->refuseQuestion($askId, $userId, (string) $conversationKey, $there);

                    return;
                }
                $this->askSession[$askId] = $sessionId;
                $channel = $this->channelFor((string) $conversationKey);
                if ($channel !== null) {
                    $this->log->info('approval_shown_before_answer', ['ask' => $askId]);
                    $this->sayApproval($channel, $there, $askId, $ask);
                }
            });

            return;
        }
        if ($verdict !== 'reject' && $this->askIsQuestion[$askId]) {
            $this->refuseQuestion($askId, $userId, (string) $conversationKey, $there);

            return;
        }
        if ($verdict !== 'reject' && !$shown->allows($verdict)) {
            $this->log->warn('approval_not_on_offer', ['ask' => $askId, 'actor' => $userId, 'verdict' => $verdict]);
            $this->sayAt((string) $conversationKey, $there, match (true) {
                $shown->allows('once') => 'approval.no_always',
                $shown->isWhole => 'approval.not_on_offer',
                default => 'approval.not_shown_whole',
            });

            return;
        }
        // The agent reads the note of a refusal as its reason, so it is a
        // sentence that names the person. It does not speak for the session's
        // own user, whose words a tool may take as an answer.
        $name = (string) ($actor['name'] ?? $userId);
        $note = $verdict === 'reject' ? 'refused by ' . ($name === '' ? 'an approver in the channel' : $this->safety->fence($name)) : $name;
        $this->serveFor($actor)->respondPermission($sessionId, $askId, $verdict, $note)
            ->then(
                function (array $r) use ($askId): void {
                    $this->log->info('approval_answered', ['ask' => $askId, 'answered' => (bool) ($r['answered'] ?? false)]);
                },
                function (\Throwable $e) use ($askId, $conversationKey, $there): void {
                    $channel = $this->hasAccessControl() ? $this->channelFor((string) $conversationKey) : null;
                    if ($channel !== null && !$this->endedMeanwhile($channel, $there, $e)) {
                        $this->saysWhatTheHostSaid($channel, $there, $e);
                    }
                    $already = \str_contains($e->getMessage(), 'already_resolved');
                    $this->log->warn('approval_answer_failed', ['ask' => $askId, 'error' => $e->getMessage(), 'already' => $already ? 1 : 0]);
                },
            );
    }

    /**
     * The ask-first spelling an adapter reaches with an askId and the
     * answer's own context: the session is whatever the ask was presented
     * on. Unknown asks (answered after a restart, before the re-follow
     * landed) resolve through `permission.pending` so the TEXT `/approve`
     * recovery keeps working — but C-1 binds every answer here too: the
     * nonce/conversation gate in answerApproval() refuses a stale button
     * from a dead process fail-closed (the re-follow re-presents the ask
     * with a fresh card), and a text answer must arrive on the session's
     * own conversation.
     *
     * @param array<string,mixed> $actor
     * @param string              $nonce           button/card face: the per-ask secret from the payload
     * @param string|null         $conversationKey the conversation the answer arrived on
     * @param string              $face            'button' | 'card' | 'text'
     * @param array<string,mixed> $answerRef       as in {@see answerApproval()}
     */
    public function answerByAskId(string $askId, string $verdict, array $actor, string $nonce = '', ?string $conversationKey = null, string $face = 'text', array $answerRef = []): void
    {
        if ($this->ignoresNonApprover($askId, $actor, $conversationKey, $answerRef)) {
            return;
        }
        $sessionId = $this->askSession[$askId] ?? null;
        if ($sessionId !== null) {
            $this->answerApproval($sessionId, $askId, $verdict, $actor, $nonce, $conversationKey, $face, $answerRef);

            return;
        }
        $this->pendingAsk($askId)->then(function (?array $ask) use ($askId, $verdict, $actor, $nonce, $conversationKey, $face, $answerRef): void {
            $sid = (string) ($ask['sessionId'] ?? '');
            if ($sid === '') {
                $this->log->warn('answer_for_unknown_ask', ['ask' => $askId]);

                return;
            }
            $this->askSession[$askId] = $sid;
            $this->answerApproval($sid, $askId, $verdict, $actor, $nonce, $conversationKey, $face, $answerRef);
        });
    }

    /** @param array<string,mixed> $ref */
    private function refuseQuestion(string $askId, string $userId, string $conversationKey, array $ref): void
    {
        $this->log->warn('approval_of_a_question', ['ask' => $askId, 'actor' => $userId]);
        $this->sayAt($conversationKey, $ref, 'approval.is_question');
    }

    /**
     * Whether this answer comes from outside the configured approver roster, or from a person
     * without an id, and is dropped.
     *
     * It must not reach the host as a refusal: that would let anybody in the chat end the turn an
     * approver is about to allow. The person is told once per ask, where they answered.
     *
     * @param array<string,mixed> $actor
     * @param array<string,mixed> $answerRef
     */
    private function ignoresNonApprover(string $askId, array $actor, ?string $conversationKey, array $answerRef): bool
    {
        $approvers = $this->approvers();
        $userId = (string) ($actor['userId'] ?? '');
        if ($this->hasAccessControl() && $this->maySettle($askId, Speaker::in($actor))) {
            return false;
        }
        // Somebody the platform did not name is nobody's approver, on an open roster either.
        if (!$this->hasAccessControl() && $userId !== '' && ($approvers === [] || \in_array($userId, $approvers, true))) {
            return false;
        }
        $this->log->warn('approval_by_non_approver', ['ask' => $askId]);
        $told = $askId . "\0" . $userId;
        if (isset($this->toldNotYours[$told])) {
            return true;
        }
        $this->toldNotYours[$told] = $askId;
        if (\count($this->toldNotYours) > self::TOLD_NOT_YOURS_MAX) {
            unset($this->toldNotYours[\array_key_first($this->toldNotYours)]);
        }
        $channel = $answerRef === [] || $conversationKey === null ? null : $this->channelFor($conversationKey);
        if ($channel === null) {
            $this->sayWhereAsked($askId, 'approval.not_yours');
        } else {
            $this->deliver($channel, $answerRef, $this->t('approval.not_yours'));
        }

        return true;
    }

    /**
     * Whether $speaker's policy lets them answer the ask. Whose turn asked is not always known
     * here, and then the host decides, as it does in the end anyway.
     */
    private function maySettle(string $askId, ?Speaker $speaker): bool
    {
        return match ($speaker?->policy->approve) {
            ApproveLevel::Any => true,
            ApproveLevel::Own => \in_array($this->askPrincipal[$askId] ?? null, [null, $speaker->principal->id], true),
            default => false,
        };
    }

    /** @param array<string,mixed> $ask */
    private function rememberWhoseAsk(string $askId, array $ask): void
    {
        if (\is_string($ask['principalId'] ?? null)) {
            $this->askPrincipal[$askId] = $ask['principalId'];
        }
    }

    /**
     * The open ask $askId as the host lists it, null when it lists none; what
     * kind of ask it is is kept for {@see answerApproval()}.
     *
     * @return PromiseInterface<?array<string,mixed>>
     */
    private function pendingAsk(string $askId): PromiseInterface
    {
        return $this->serve->call('permission.pending', [])->then(
            function (array $r) use ($askId): ?array {
                foreach ((array) ($r['items'] ?? $r['pending'] ?? $r['asks'] ?? []) as $entry) {
                    if (\is_array($entry) && (string) ($entry['askId'] ?? '') === $askId) {
                        $this->askIsQuestion[$askId] = self::isQuestion($entry);
                        $this->rememberWhoseAsk($askId, $entry);

                        return $entry;
                    }
                }

                return null;
            },
            function (\Throwable $e): null {
                $this->log->warn('permission_pending_failed', ['error' => $e->getMessage()]);

                return null;
            },
        );
    }

    /**
     * Whether $ask is the agent's own question to the user. A hook that asks
     * about the call puts an ordinary approval, and says so in `source`.
     *
     * @param array<string,mixed> $ask
     */
    private static function isQuestion(array $ask): bool
    {
        return ($ask['tool'] ?? null) === self::QUESTION_TOOL && \str_starts_with((string) ($ask['source'] ?? 'tool:'), 'tool:');
    }

    /**
     * The C-1 binding wall. Asks presented in THIS process carry their
     * minted nonce and presentation key; an answer arriving with neither
     * match is not an answer to this ask. For asks this process never
     * presented (post-restart text `/approve` — the documented recovery
     * line), the binding is derived lazily from the session's own last
     * conversation; the button/card face can never pass that way, because
     * the nonce died with the presenting process and old payloads parse
     * without one.
     */
    private function answerIsBound(string $sessionId, string $askId, string $nonce, ?string $conversationKey, string $face): bool
    {
        if ($conversationKey === null || $conversationKey === '') {
            return false; // an answer with no origin never reaches someone else's ask
        }
        $bound = $this->askConversation[$askId] ?? null;
        if ($bound === null) {
            $conversation = $this->map->lastConversation($sessionId);
            if ($conversation === null) {
                return false;
            }
            $bound = (string) $conversation['key'];
            $this->askConversation[$askId] = $bound;
            $this->askRef[$askId] = (array) $conversation['ref'];
        }
        if ($conversationKey !== $bound) {
            return false;
        }
        if ($face !== 'text') {
            $expected = (string) ($this->askNonce[$askId] ?? '');

            return $expected !== '' && \hash_equals($expected, $nonce);
        }

        return true;
    }

    /**
     * `always` without an approver roster: the ask is NOT answered on the
     * permission wire (it stays open for a once/deny answer or a roster); the
     * refusal is said in the ask's own presentation conversation.
     */
    private function refuseAlways(string $askId): void
    {
        $this->sayWhereAsked($askId, 'approval.always_needs_approver');
    }

    /**
     * Refused fail-closed: logged LOUD, denied visibly in the ask's own
     * presentation conversation (the legitimate approvers' eyes), and the
     * permission wire is NOT touched — another user's pending ask stays
     * pending for its real approver.
     */
    private function refuseUnbound(string $askId, string $userId, string $face): void
    {
        $this->log->warn('approval_answer_unbound', ['ask' => $askId, 'actor' => $userId, 'face' => $face]);
        $this->sayWhereAsked($askId, 'approval.refused');
    }

    /** Say $line in the conversation the ask was presented in. */
    private function sayWhereAsked(string $askId, string $line): void
    {
        $key = $this->askConversation[$askId] ?? null;
        $ref = $this->askRef[$askId] ?? null;
        if ($key !== null && \is_array($ref)) {
            $this->sayAt($key, $ref, $line);
        }
    }

    /** @param array<string,mixed> $ref */
    private function sayAt(string $conversationKey, array $ref, string $line): void
    {
        $channel = $this->channelFor($conversationKey);
        if ($channel !== null) {
            $this->deliver($channel, $ref, $this->t($line));
        }
    }

    // ── plumbing ────────────────────────────────────────────────────────

    /**
     * Resolve the session a binding key rides, minting it on first contact.
     * Single-flight: concurrent first-contacts share one in-flight create
     * per key, and both arms clear the memo, so a rejection never sticks.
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
        if (isset($this->creating[$key])) {
            return $this->orForOneself($this->creating[$key], $key, $ref, $serve);
        }

        // The memo is set BEFORE the create's settlement can run: an in-process host
        // settles at once, and a settle that ran first would unset a memo not yet set.
        $deferred = new Deferred();
        $this->creating[$key] = $deferred->promise();
        try {
            $serve->createSession($this->sessionName($key))->then(
                function (array $created) use ($key, $ref, $deferred): void {
                    unset($this->creating[$key]);
                    try {
                        $deferred->resolve($this->adoptCreated($key, $ref, $created));
                    } catch (\Throwable $error) {
                        $deferred->reject($error);
                    }
                },
                function (\Throwable $error) use ($key, $deferred): void {
                    unset($this->creating[$key]);
                    $deferred->reject($error);
                },
            );
        } catch (\Throwable $error) {
            // A ServeClient that throws instead of returning a rejected promise must not strand
            // the memo: every later first-contact would ride a promise nothing will settle.
            unset($this->creating[$key]);
            $deferred->reject($error);
        }

        return $deferred->promise();
    }

    /**
     * The session $pending makes, which may be for somebody else. If they were removed
     * meanwhile that says nothing about whoever waits here, who then has it made for themselves.
     *
     * @param PromiseInterface<string> $pending
     *
     * @return PromiseInterface<string>
     */
    protected function orForOneself(PromiseInterface $pending, string $key, array $ref, ServeClient $serve): PromiseInterface
    {
        return $pending->then(null, fn (\Throwable $error): PromiseInterface => $error instanceof AccessRefused
            ? $this->sessionFor($key, $ref, $serve)
            : throw $error);
    }

    /**
     * Binds a created session to its conversation, or adopts the binding a racer made while
     * the create rode the serve (/new, or a parallel adopter).
     *
     * @param array<string, mixed> $created the session.create answer
     */
    private function adoptCreated(string $key, array $ref, array $created): string
    {
        $sessionId = (string) ($created['id'] ?? '');
        if ($sessionId === '') {
            throw new \RuntimeException('session.create returned no id');
        }
        // Re-check at the bind: if the key got bound while this create rode the wire,
        // the racer ADOPTS the live binding and never overwrites it.
        $bound = $this->map->sessionIdFor($key);
        if ($bound !== null) {
            return $bound;
        }
        $this->map->bind($key, $sessionId);
        $this->map->rememberConversation($sessionId, $key, self::address($ref));
        $this->followNow($sessionId, $key);

        return $sessionId;
    }

    /**
     * The docs/SPEC.md §2.3 session grammar, stamped onto the `session.create` name
     * field (zero protocol change) so the core's ChannelToolPolicyService can
     * resolve this conversation's tool policy AT ADMISSION. A guild or thread
     * conversation is a GROUP session; a per-peer DM ladder entry is a DM
     * session whose tail IS the sender; the `dm:main` aggregate, which folds
     * many humans into one session, is honestly a CHANNEL session. The agentId
     * segment is a placeholder: policy is keyed on channel + kind + id.
     *
     * A bundle whose conversation ids carry their own separators overrides this.
     */
    protected function sessionName(string $key): string
    {
        $parts = ConversationKey::parse($key);
        $platform = $parts['platform'];
        $rest = $parts['rest'];
        if (\str_starts_with($rest, 'dm:')) {
            if ($rest === 'dm:main') {
                return "agent:main:{$platform}:channel:main";
            }
            // Every per-peer DM shape ends with the peer id.
            $segments = \explode(':', $rest);

            return "agent:main:{$platform}:dm:" . $segments[\count($segments) - 1];
        }

        return "agent:main:{$platform}:group:{$rest}";
    }

    protected function followNow(string $sessionId, string $key): void
    {
        $cursor = $this->map->cursorForSession($sessionId);
        $this->serve->follow($sessionId, $cursor > 0 ? $cursor : null, fn (): int => $this->map->cursorForSession($sessionId))
            ->then(function (array $result) use ($sessionId): void {
                $this->consumeFollowResult($sessionId, $result);
            }, fn (\Throwable $e) => $this->log->warn('follow_failed', ['session' => $sessionId, 'error' => $e->getMessage()]));
    }

    /**
     * Consume a follow result: the pendingAsks ride, and a RESET answer is
     * ACCOUNTED for before it is absorbed. The core stream never re-feeds the
     * snapshot window, and snapshot message rows carry no seq, so the honest
     * shape of "never cursor-skip on RESET" is: measure the replayed-in gap,
     * disclose it loudly (error log + one notice into the bound conversation),
     * and only THEN advance the session cursor to throughSeq. A first open
     * (cursor 0) has claimed nothing, so nothing is skipped and no alarm is raised.
     *
     * @param array<string,mixed> $result
     */
    private function consumeFollowResult(string $sessionId, array $result): void
    {
        foreach ((array) ($result['pendingAsks'] ?? []) as $ask) {
            if (\is_array($ask)) {
                $this->presentApproval($sessionId, $ask);
            }
        }

        if (($result['reset'] ?? false) !== true) {
            return;
        }

        $through = (int) ($result['throughSeq'] ?? 0);
        $seen = $this->map->cursorForSession($sessionId);
        $snapshot = $result['snapshot'] ?? null;
        $dropped = \is_array($snapshot) && \is_array($snapshot['messages'] ?? null)
            ? \count($snapshot['messages'])
            : 0;

        if ($seen <= 0 || $through <= $seen) {
            $this->log->debug('serve_reset_open', [
                'session' => $sessionId,
                'cursor' => $seen,
                'throughSeq' => $through,
                'snapshotRows' => $dropped,
            ]);

            return;
        }

        $this->log->error('reset_snapshot_discarded', [
            'session' => $sessionId,
            'cursor' => $seen,
            'throughSeq' => $through,
            'snapshotDropped' => $dropped,
        ]);

        $conversation = $this->map->lastConversation($sessionId);
        $channel = $conversation === null ? null : $this->channelFor($conversation['key']);

        if ($conversation !== null && $channel !== null) {
            $this->deliver($channel, $conversation['ref'], $this->t('replay.gap', ['from' => (string) ($seen + 1), 'to' => (string) $through, 'count' => (string) $dropped]));
        }

        $this->map->noteSeqForSession($sessionId, $through);
    }

    /**
     * Ordered chunk chain (candy-discord-011): a reply's chunks must land in the
     * order they were written, so each chunk rides the previous chunk's
     * settlement. The FIRST failure stops the walk with one deliver_failed row
     * naming the truncation (chunk k of N), and nothing is sent after it.
     *
     * A bundle whose platform needs a different chain (per-conversation tails,
     * for example) or has a progress line a reply takes over overrides this method.
     *
     * @param array<string,mixed> $ref
     * @param list<string> $chunks already redacted
     * @param ?ProgressLine $line the open progress line they take over; null posts them beside any
     *
     * @return PromiseInterface<?\Throwable> why a chunk did not arrive, null when all did; never rejected
     */
    protected function deliverChunks(PlatformFace $channel, array $ref, array $chunks, ?ProgressLine $line = null): PromiseInterface
    {
        $sequence = \React\Promise\resolve(null);
        $failed = null;
        foreach ($chunks as $index => $chunk) {
            $sequence = $sequence->then(function () use ($channel, $ref, $chunk, $index, $chunks, &$failed): PromiseInterface {
                if ($failed !== null) {
                    return \React\Promise\resolve(null);
                }

                return $channel->deliver($ref, $chunk)->then(null, function (\Throwable $error) use ($index, $chunks, &$failed): void {
                    $failed = $error;
                    $this->log->warn('deliver_failed', [
                        'error' => $error->getMessage(),
                        'chunk' => $index + 1,
                        'of' => \count($chunks),
                        'stopped' => true,
                    ]);
                });
            });
        }

        return $sequence->then(
            static function () use (&$failed): ?\Throwable {
                return $failed;
            },
            function (\Throwable $error): \Throwable {
                $this->log->warn('deliver_failed', ['error' => $error->getMessage()]);

                return $error;
            },
        );
    }

    /**
     * Say $text, in as many messages as it takes.
     *
     * @param ?ProgressLine $line the open progress line it takes over; null posts it beside any
     */
    protected function deliver(PlatformFace $channel, array $ref, string $text, ?ProgressLine $line = null): void
    {
        $this->deliverChunks($channel, $ref, $this->chunker->chunk($this->safety->outbound($text), $channel->textChunkLimit(), $channel->maxLinesPerMessage()), $line);
    }

    /** {@see deliver()} for the final reply of a turn. */
    protected function deliverReply(PlatformFace $channel, array $ref, string $text): void
    {
        $this->deliver($channel, $ref, $text, ProgressLine::Any);
    }

    /** Hook when a turn begins: from here on its reply is what an open progress line waits for. */
    protected function turnStarted(PlatformFace $channel, array $ref): void
    {
    }

    /**
     * Hook after a turn settles (a turn.completed event, error or not). A
     * bundle with a progressive reply placeholder closes it here.
     */
    protected function turnCompleted(PlatformFace $channel, array $ref): void
    {
    }

    /**
     * Hook for a durable event the cursor has already counted but no face
     * owns. It is a silent no-op on an at-least-once ledger; a bundle may say so.
     */
    protected function eventWithoutChannel(string $sessionId, string $key): void
    {
    }

    /**
     * Whether an admitted inbound is confirmed before it is dispatched, not
     * after. Confirming after dispatch (the default) means a crash mid-dispatch
     * re-admits the redelivery; confirming first keeps a crashed dispatch from
     * ever being retried.
     */
    protected function confirmsInboundFirst(): bool
    {
        return false;
    }

    /**
     * Chat-safe reason for a failure. The shared default is the exception's
     * message; a bundle whose errors carry a user-facing rendering overrides it.
     */
    protected function failureReason(\Throwable $e): string
    {
        return $e->getMessage();
    }

    /**
     * Translate a key relative to the bundle's catalog. The bundle's translator
     * prefixes its own namespace, so the core never names a catalog.
     *
     * @param array<string,mixed> $params
     */
    protected function t(string $key, array $params = []): string
    {
        return ($this->translate)($key, $params);
    }

    /**
     * Pass on the sentence the host wrote for the person it refused, if $error carries one. It
     * may quote what they typed, so the log gets the kind only.
     *
     * @param ?ProgressLine $line the open progress line it takes over; null posts it beside any
     * @return bool whether there was one; if not, the caller says something general
     */
    protected function saysWhatTheHostSaid(PlatformFace $channel, array $ref, \Throwable $error, ?ProgressLine $line = null): bool
    {
        if ($this->endedMeanwhile($channel, $ref, $error, $line)) {
            return true;
        }
        $refusal = HostRefusal::in($error);
        if ($refusal === null) {
            return false;
        }
        $this->log->info('host_refused', ['channel' => $channel->name(), 'kind' => $refusal->kind]);
        $this->sayLiterally($channel, $ref, $refusal->sentence, $line);

        return true;
    }

    /**
     * Say $text with nothing in it live: no link, mention, heading or formatting. A refusal or an
     * error quotes what somebody typed, and in the bot's voice their link would be the bot's.
     *
     * It is always one message. Split, the escape of a character could end up in the message
     * before the character.
     *
     * @param array<string,mixed> $ref
     * @param ?ProgressLine $line the open progress line it takes over; null posts it beside any
     */
    protected function sayLiterally(PlatformFace $channel, array $ref, string $text, ?ProgressLine $line = null): void
    {
        $text = HostRefusal::plain($this->safety->outbound(HostRefusal::plain($text, \PHP_INT_MAX)));
        if ($text === '') {
            return;
        }
        $keep = \mb_strlen($text);
        do {
            [$to, $literal] = $this->asLiteral($ref, HostRefusal::plain($text, $keep));
            $keep = \intdiv($keep * 3, 4);
        } while ($keep > 0 && \count($this->chunker->chunk($literal, $channel->textChunkLimit(), $channel->maxLinesPerMessage())) > 1);

        $this->deliver($channel, $to, $literal, $line);
    }

    /**
     * $text so that the platform shows every character of it as typed, and the address to send it
     * to, on which a bundle may note how it is to be sent.
     *
     * @param array<string,mixed> $ref
     *
     * @return array{array<string,mixed>, string}
     */
    abstract protected function asLiteral(array $ref, string $text): array;

    /**
     * The address of a message that is a code block, for a platform that shows one only when told to.
     *
     * @param array<string,mixed> $ref
     *
     * @return array<string,mixed>
     */
    protected function codeBlockAddress(array $ref): array
    {
        return $ref;
    }

    protected function failWith(PlatformFace $channel, array $ref, string $message): void
    {
        $this->log->error('bridge_failure', ['channel' => $channel->name(), 'error' => $message]);
        $this->sayLiterally($channel, $ref, $message);
    }

    /**
     * The collect-mode coalescing gate (docs/SPEC.md §9.2). Swapped in by the channel
     * owner whenever the serve connection (and so the router) is rebuilt.
     */
    public function setQueueGate(QueueGate $gate): void
    {
        $this->queueGate = $gate;
        $this->collected = [];
    }

    /**
     * `/pair` lands here: the account face owns the pairing store, so the
     * router only hands over (conversation key, reply-ref, args).
     *
     * @param \Closure(string, array<string,mixed>, list<string>): void $handler
     */
    public function setPairHandler(\Closure $handler): void
    {
        $this->pairHandler = $handler;
    }

    /**
     * After a serve rebuild: re-subscribe every bound conversation, so the
     * cursor-carrying follows resume where the SQLite map left them.
     */
    public function adoptBindings(): void
    {
        foreach ($this->map->allBindings() as $row) {
            $this->followNow((string) $row['sessionId'], (string) $row['key']);
        }
    }

    /**
     * Distinct faces (the '<platform>:<account>' map also carries bare
     * platform fallback aliases — retiring an approval must touch each
     * face once, not once per alias).
     *
     * @return list<PlatformFace>
     */
    abstract protected function channelFaces(): array;

    /**
     * One prompt out the serve door, media included. A media refusal (the
     * serve re-sniffs bytes and caps totals well below the platform's file
     * size) gets exactly one retry without attachments plus a disclosed
     * notice: the text was never the problem, and silent drops are not an option.
     *
     * Never rejects: a failed prompt answers the user once through the
     * delivery boundary and leaves one content-free prompt_refused row behind.
     *
     * @param list<array{name?:string,mime:string,data:string}> $images
     * @param list<array{name?:string,mime:string,data:string}> $documents
     * @param ?ServeClient $serve the connection of the person it is sent for; null for the router's own
     * @return PromiseInterface<mixed>
     */
    protected function sendPrompt(PlatformFace $channel, array $ref, string $sessionId, string $fenced, string $delivery, array $images = [], array $documents = [], ApprovalRight $approval = ApprovalRight::None, ?ServeClient $serve = null): PromiseInterface
    {
        $serve ??= $this->serve;
        if ($images === [] && $documents === []) {
            return $serve->send($sessionId, $fenced, $delivery, approval: $approval)->then(
                fn () => $this->log->info('prompt_admitted', ['session' => $sessionId, 'delivery' => $delivery]),
                function (\Throwable $error) use ($channel, $ref, $sessionId): void {
                    $this->refusePrompt($channel, $ref, $sessionId, $error);
                },
            );
        }

        return $serve->send($sessionId, $fenced, $delivery, null, $images, $documents, $approval)->then(
            fn () => $this->log->info('prompt_admitted', ['session' => $sessionId, 'delivery' => $delivery, 'media' => 1]),
            function (\Throwable $error) use ($channel, $ref, $sessionId, $fenced, $delivery, $approval, $serve): PromiseInterface {
                if (!$this->isMediaRefusal($error)) {
                    $this->refusePrompt($channel, $ref, $sessionId, $error);

                    return \React\Promise\resolve(null);
                }
                $this->log->warn('media_refused', ['session' => $sessionId, 'kind' => $this->refusalKind($error)]);
                $this->deliver($channel, $ref, $this->t('media.refused'));

                return $serve->send($sessionId, $fenced, $delivery, approval: $approval)->then(null, function (\Throwable $retryError) use ($channel, $ref, $sessionId): void {
                    $this->refusePrompt($channel, $ref, $sessionId, $retryError);
                });
            },
        );
    }

    /**
     * Whether a refused prompt was refused for its media alone, so one text-only
     * retry is worth making. The shared default knows no media family, so it
     * never retries; a bundle that knows its serve's error kinds overrides it.
     */
    protected function isMediaRefusal(\Throwable $error): bool
    {
        return false;
    }

    /** The refusal kind named in a log row. The shared default names none. */
    protected function refusalKind(\Throwable $error): string
    {
        return 'unknown';
    }

    /**
     * Terminal arm of sendPrompt: disclose to the user, log kind-only.
     */
    private function refusePrompt(PlatformFace $channel, array $ref, string $sessionId, \Throwable $error): void
    {
        if ($this->saysWhatTheHostSaid($channel, $ref, $error)) {
            return;
        }
        $this->log->warn('prompt_refused', ['session' => $sessionId, 'kind' => $this->refusalKind($error)]);
        $this->failWith($channel, $ref, $this->t('prompt.failed', ['error' => $this->failureReason($error)]));
    }

    /**
     * Operator-written regex doors. A pattern that fails to compile is a
     * misconfiguration, and misconfigurations fail CLOSED here: an ask
     * silently escaping its filter is the worse accident.
     */
    private function regexPasses(string $pattern, string $haystack): bool
    {
        $result = @\preg_match('#' . \str_replace('#', '\#', $pattern) . '#i', $haystack);
        if ($result === false) {
            $this->log->warn('approval_filter_bad_pattern', ['pattern' => $pattern]);

            return false;
        }

        return $result === 1;
    }
}
