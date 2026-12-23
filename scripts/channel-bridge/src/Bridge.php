<?php

declare(strict_types=1);

namespace ChannelBridge;

use ChannelBridge\Candy\ServeBridge;
use ChannelBridge\Discord\Buttons;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;
use SugarCraft\Plugins\Bridge\RetryLater;
use SugarCraft\Plugins\Host\AskExpiry;

/**
 * The bridge's middle: channel inbounds become session prompts, serve
 * events become channel output, and an approval ask is presented on
 * whichever platform its conversation belongs to (§9.3's one rule:
 * "an incoming message is a prompt, an outgoing event is a reply").
 *
 * Delivery choice (§9.3's queue/debounce mapping): idle → `queue` (the
 * server admits it as a fresh turn); busy + mention → `steer` (hand it to
 * the running turn, the protocol's own vocabulary); busy without a
 * mention → `queue` (park it after the turn).
 *
 * DURABLE CURSOR LAW: a durable event whose seq is at-or-below the stored
 * cursor has already been APPLIED (channel message sent, approval shown),
 * so a replay advances nothing and outputs nothing — the channel never
 * sees the same answer twice because a socket hiccup replayed the log.
 * Approvals ride differently: a still-OPEN ask is re-presented from the
 * subscribe result's `pendingAsks` after every (re)follow, because the
 * human may not have answered yet — and re-presenting an ask that was
 * answered elsewhere is harmless by `permission.respond`'s first-valid-
 * answer-wins law.
 *
 * MUTABLE ON PURPOSE: it mirrors live session state.
 */
final class Bridge
{
    /** @var array<string, ChannelInterface> */
    private array $channels = [];

    /** @var array<string, string> sessionId → serve status word */
    private array $busy = [];

    /** @var array<string, true> askId → presented (dedupe double deliveries) */
    private array $presentedAsks = [];

    /** @var array<string, string> askId → sessionId (an answer names only the ask). INVARIANT: holds only live asks — the close seam prunes a gone session's rows. */
    private array $askSession = [];

    /** @var array<string, bool> askId → whether it is a question of the agent's, which an approval does not answer */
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

    /**
     * The conversation an ask was presented in. The place is kept too, because a slash command in
     * a Discord DM comes with another key than what is written there.
     *
     * @var array<string, array{key: string, place: string}>
     */
    private array $askConversation = [];

    private const QUESTION = '⛔ This is a question from the agent, so approving it answers nothing. It is still open: answer it in candy-code, or deny it to decline.';

    private const NONE_HERE = '⛔ No approval with that id is open in this conversation.';

    /** @var array<string, string> askId and person → askId, for who has been told the ask is not theirs */
    private array $toldNotYours = [];

    /** Anyone in a channel can name any ask id, so what is remembered about them has an end. */
    private const TOLD_NOT_YOURS_MAX = 256;

    public function __construct(
        private readonly ServeBridge $serve,
        private readonly SessionMap $map,
        private readonly Log $log,
        private readonly TextSafety $safety,
        private readonly LoopInterface $loop,
        private readonly array $policy = [],
    ) {
        $serve->onEvent(fn (array $envelope) => $this->handleEvent($envelope));
        $serve->onFollowResult(function (string $sessionId, array $result): void {
            foreach ((array) ($result['pendingAsks'] ?? []) as $ask) {
                if (\is_array($ask)) {
                    $this->presentApproval($sessionId, $ask);
                }
            }
        });
    }

    public function addChannel(ChannelInterface $channel): void
    {
        $this->channels[$channel->name()] = $channel;
    }

    public function channel(string $name): ?ChannelInterface
    {
        return $this->channels[$name] ?? null;
    }

    /** @return list<ChannelInterface> */
    public function allChannels(): array
    {
        return \array_values($this->channels);
    }

    /**
     * One inbound human message.
     *
     * @param array<string,mixed> $ref the adapter's reply address
     */
    public function inbound(string $platform, string $key, array $ref, string $text, bool $isMention, ?string $inboundId = null): void
    {
        if ($inboundId !== null && !$this->map->claimInbound($platform, $inboundId)) {
            $this->log->debug('inbound_duplicate', ['platform' => $platform]);

            return;
        }
        $channel = $this->channel($platform);
        if ($channel === null) {
            $this->log->warn('inbound_without_channel', ['platform' => $platform]);

            return;
        }

        $this->sessionFor($key, $ref)->then(function (string $sessionId) use ($key, $ref, $text, $isMention, $channel): void {
            $this->map->rememberConversation($sessionId, $key, $ref);
            $delivery = ($this->busy[$sessionId] ?? 'idle') !== 'idle' && $isMention ? 'steer' : 'queue';
            $this->serve->send($sessionId, $this->safety->prompt($text), $delivery)
                ->then(
                    function (array $admitted) use ($sessionId): void {
                        $this->log->info('prompt_admitted', [
                            'session' => $sessionId,
                            'admitted' => (string) ($admitted['admitted'] ?? '?'),
                        ]);
                    },
                    fn (\Throwable $e) => $this->failWith($channel, $ref, 'Could not deliver that prompt: ' . $e->getMessage()),
                );
            $channel->typing($ref);
        }, fn (\Throwable $e) => $this->failWith($channel, $ref, 'Could not open a session: ' . $e->getMessage()));
    }

    /** @param array{name:string, args:list<string>} $command */
    public function runCommand(string $platform, string $key, array $ref, array $command): void
    {
        $channel = $this->channel($platform);
        if ($channel === null) {
            return;
        }
        [$name, $args] = [$command['name'], $command['args']];

        switch ($name) {
            case 'new':
                $this->serve->createSession($args[0] ?? null)
                    ->then(function (array $created) use ($key, $ref, $channel): void {
                        $sessionId = (string) ($created['id'] ?? '');
                        if ($sessionId === '') {
                            $this->failWith($channel, $ref, 'session.create came back without an id.');

                            return;
                        }
                        $this->map->bind($key, $sessionId);
                        $this->map->rememberConversation($sessionId, $key, $ref);
                        $this->followNow($sessionId, $key);
                        $this->deliver($channel, $ref, "New session `{$sessionId}`. Anything you say here goes to it.");
                    }, fn (\Throwable $e) => $this->failWith($channel, $ref, 'Could not create a session: ' . $e->getMessage()));
                break;
            case 'stop':
                $sessionId = $this->map->sessionIdFor($key);
                if ($sessionId === null) {
                    $this->deliver($channel, $ref, 'Nothing is running here.');

                    return;
                }
                $this->serve->cancel($sessionId)
                    ->then(
                        fn () => $this->deliver($channel, $ref, 'Turn cancelled.'),
                        fn (\Throwable $e) => $this->failWith($channel, $ref, 'Cancel failed: ' . $e->getMessage()),
                    );
                break;
            case 'approve':
                $askId = (string) ($args[0] ?? '');
                // Owner ruling D-3(b) (candy-discord-STEP-31): a verdict word is
                // required. A missing one resolves to no verdict at all, so the
                // usage arm below answers — a bare `/approve <askId>` never
                // silently grants `once`.
                $verdict = Buttons::VERDICTS[\strtolower((string) ($args[1] ?? ''))] ?? null;
                $sessionId = $this->askSession[$askId] ?? $this->map->sessionIdFor($key);
                if ($askId === '' || $verdict === null || $sessionId === null) {
                    $this->deliver($channel, $ref, 'Usage: `/approve <askId> <once|always|deny>` (the ask id is in the approval message).');

                    return;
                }
                $this->answerApproval($sessionId, $askId, $verdict, (array) ($ref['__actor'] ?? []), $platform, $ref, $key);
                break;
            case 'queue':
                $text = \implode(' ', $args);
                if ($text === '') {
                    $this->deliver($channel, $ref, 'Usage: `/queue <text>`');

                    return;
                }
                $this->inbound($platform, $key, $ref, $text, false);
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
        if ($type === 'session.deleted') {
            // Server-scope lifecycle: the gone session rides `data.id`, never
            // `sessionId`, so it is heard ahead of the session guards below —
            // which correctly drop every other server-scope envelope.
            $this->forgetSession((string) ($data['id'] ?? ''));

            return;
        }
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
        $channel = $this->channel(Keys::parse($key)['platform']);

        if ($durable && $seq !== null) {
            if ($seq <= $this->map->cursorForSession($sessionId)) {
                return; // already applied — replay is for the cursor, not the channel
            }
            $this->map->noteSeqForSession($sessionId, $seq);
        }
        if ($channel === null) {
            return;
        }

        switch ($type) {
            case 'assistant.completed':
                $content = (string) ($data['content'] ?? '');
                if ($content !== '') {
                    $this->deliver($channel, $conversation['ref'], $content);
                }
                break;
            case 'permission.requested':
                $this->presentApproval($sessionId, $data);
                break;
            case 'permission.resolved':
                $askId = (string) ($data['askId'] ?? '');
                if ($askId !== '') {
                    unset($this->presentedAsks[$askId], $this->askSession[$askId], $this->askIsQuestion[$askId], $this->askShown[$askId], $this->askConversation[$askId]);
                    $this->forgetToldNotYours($askId);
                    $verdict = (string) ($data['reply'] ?? 'resolved');
                    foreach ($this->channels as $candidate) {
                        $candidate->retireApproval($askId, self::resolvedLine($candidate, $verdict, $data));
                    }
                }
                break;
            case 'session.status':
                $this->busy[$sessionId] = (string) ($data['status'] ?? 'idle');
                break;
            case 'turn.completed':
                $stop = (string) ($data['stopReason'] ?? '');
                if ($stop === 'error') {
                    $this->sayLiterally($channel, $conversation['ref'], '⚠ The turn ended in an error: ' . (string) ($data['error'] ?? 'unknown'));
                }
                break;
            case 'spend_cap.breached':
                $this->deliver($channel, $conversation['ref'], '⚠ The spend cap stopped this turn.');
                break;
            default:
                break;
        }
    }

    /**
     * The close seam, mirroring the resolve seam in `permission.resolved`: a
     * session the wire says is gone owns no live state. Drop it from `busy`,
     * drop its rows from both ask maps, and let every channel retire its
     * still-open approval prompts exactly as a resolution would — the Discord
     * adapter's `approvalMessages` is cleared through that door. Without this
     * seam the maps grow monotonically over the daemon's weeks-long life, and
     * a stale askId→session row answers a recycled ask against the dead
     * session instead of falling through to `permission.pending`.
     */
    private function forgetSession(string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }
        unset($this->busy[$sessionId]);
        $orphaned = [];
        foreach ($this->askSession as $askId => $owner) {
            if ($owner === $sessionId) {
                $orphaned[] = (string) $askId;
            }
        }
        foreach ($orphaned as $askId) {
            unset($this->askSession[$askId], $this->presentedAsks[$askId], $this->askIsQuestion[$askId], $this->askShown[$askId], $this->askConversation[$askId]);
            $this->forgetToldNotYours($askId);
        }
        foreach ($this->channels as $channel) {
            foreach ($orphaned as $askId) {
                $channel->retireApproval($askId, '⌛ Question expired');
            }
        }
        // A deleted session has nothing left to replay: stop following it, or
        // every reconnect re-subscribes to a feed the server already dropped.
        $this->serve->unfollow($sessionId);
    }

    private static function resolvedLine(ChannelInterface $channel, string $verdict, array $data): string
    {
        // The note is a name its owner chose.
        $who = isset($data['note']) && \is_string($data['note']) && $data['note'] !== '' ? ' (' . $channel->literal([], self::oneLine($data['note']))[1] . ')' : '';

        return match ($verdict) {
            'once' => '✅ Approved once' . $who,
            'always' => '✅ Always allowed' . $who,
            'reject' => '⛔ Denied' . $who,
            default => 'Question resolved',
        };
    }

    /** @param array<string,mixed> $ask */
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
        $channel = $this->channel(Keys::parse($conversation['key'])['platform']);
        if ($channel === null) {
            return;
        }
        $this->presentedAsks[$askId] = true;
        $this->askSession[$askId] = $sessionId;
        $this->askIsQuestion[$askId] = self::isQuestion($ask);
        $ref = $conversation['ref'];
        $this->askConversation[$askId] = ['key' => $conversation['key'], 'place' => self::placeOf($ref)];
        $prompt = $this->approvalPrompt($ask)->fitting($channel->approvalFits(...));
        $channel->promptApproval($ref, $sessionId, $ask, $prompt)->then(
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
        return (string) ($ref['channelId'] ?? $ref['conversation']['id'] ?? '');
    }

    /**
     * What $ask looks like here, without the answers {@see answerApproval()} would refuse.
     *
     * @param array<string,mixed> $ask
     */
    private function approvalPrompt(array $ask): ApprovalPrompt
    {
        $prompt = ApprovalPrompt::of($ask, $this->safety->outbound(...), self::approvalText(...));

        return self::isQuestion($ask) ? $prompt->denyOnly(self::QUESTION) : $prompt;
    }

    /**
     * Show the ask as one literal message, with the line that answers it. The text a channel takes
     * is not what a card takes, so what may be allowed is found out again.
     *
     * If the message does not arrive, the next `/approve` or follow shows the ask again.
     *
     * @param array<string,mixed> $ref
     * @param array<string,mixed> $ask
     * @param bool $mayWait whether a rate limit is worth one more try
     */
    private function sayApproval(ChannelInterface $channel, array $ref, string $askId, array $ask, bool $mayWait = true): void
    {
        $literal = static fn (ApprovalPrompt $prompt): array => $channel->literal($ref, $prompt->text() . "\n/approve {$askId} <" . \implode('|', $prompt->words()) . '>');
        $prompt = $this->approvalPrompt($ask)->fitting(static fn (ApprovalPrompt $prompt): bool => \count(OutboundChunker::split($literal($prompt)[1], $channel->textChunkLimit(), $channel->maxLinesPerMessage())) <= 1);
        $this->deliver($channel, ...$literal($prompt))->then(function (?\Throwable $failure) use ($channel, $ref, $askId, $ask, $prompt, $mayWait): void {
            if ($failure === null) {
                $this->arrived($askId, $ref, $prompt);
            } elseif (!$mayWait || !$this->waitedFor($failure, $askId, $ref, fn () => $this->sayApproval($channel, $ref, $askId, $ask, false))) {
                $this->log->warn('approval_not_shown', ['ask' => $askId]);
                unset($this->presentedAsks[$askId]);
            }
        });
    }

    /** @param array<string,string> $params */
    private static function approvalText(string $key, array $params = []): string
    {
        $text = match ($key) {
            'approval.asks' => 'candy-code is asking to run {tool}.',
            'approval.reason' => 'Reason: {reason}',
            'approval.own_words' => "the agent's own words",
            'approval.scope' => '"always" covers: {pattern}',
            'approval.cut' => 'Only {shown} of {total} characters are shown here, so this can only be allowed in the session itself.',
            'approval.not_on_offer' => '⛔ This call can only be allowed in the session itself.',
            'approval.inexact' => "Part of this call can't be shown here as it is, so it can only be allowed in the session itself.",
        };

        return \strtr($text, \array_combine(\array_map(static fn (string $name): string => '{' . $name . '}', \array_keys($params)), $params));
    }

    /**
     * Where an answer came from: $answerRef, or the conversation the session last spoke in.
     *
     * @param array<string,mixed> $answerRef
     *
     * @return array{ChannelInterface, array<string,mixed>}|null
     */
    private function whereAnswered(string $sessionId, string $platform, array $answerRef): ?array
    {
        $channel = $answerRef === [] ? null : $this->channel($platform);
        if ($channel !== null) {
            return [$channel, $answerRef];
        }
        $conversation = $this->map->lastConversation($sessionId);
        $channel = $conversation === null ? null : $this->channel(Keys::parse($conversation['key'])['platform']);

        return $conversation === null || $channel === null ? null : [$channel, $conversation['ref']];
    }

    /** @param array{ChannelInterface, array<string,mixed>}|null $where */
    private function sayAt(?array $where, string $line): void
    {
        if ($where !== null) {
            $this->deliver($where[0], $where[1], $line);
        }
    }

    /**
     * A human answered (button press, card submit, or the text fallback).
     *
     * Nobody allows what they were not shown: an ask that did not arrive where
     * the answer comes from is shown there and waits for the next answer, and
     * what did not fit, or was not on offer, is refused with a line that says so.
     *
     * @param array<string,mixed> $actor
     * @param string $platform where they answered, with $answerRef as the address there
     * @param array<string,mixed> $answerRef
     * @param ?string $conversationKey the conversation a typed answer came from; a button is where the ask is
     */
    public function answerApproval(string $sessionId, string $askId, string $verdict, array $actor, string $platform = '', array $answerRef = [], ?string $conversationKey = null): void
    {
        if ($this->ignoresNonApprover($sessionId, $askId, $actor, $platform, $answerRef)) {
            return;
        }
        $userId = (string) ($actor['userId'] ?? '');
        $bound = $this->askConversation[$askId] ?? null;
        if ($conversationKey !== null && $bound !== null && $bound['key'] !== $conversationKey && $bound['place'] !== self::placeOf($answerRef)) {
            $this->log->warn('approval_from_another_conversation', ['ask' => $askId, 'actor' => $userId]);
            $this->sayAt($this->whereAnswered($sessionId, $platform, $answerRef), self::NONE_HERE);

            return;
        }
        $shown = $this->askShown[$askId][self::placeOf($answerRef)] ?? null;
        // A question the agent put to the user takes words for an answer, and
        // an approval carries none: passed on, it would reach the agent as the
        // approver's name in the user's mouth. It stays open.
        if ($verdict !== 'reject' && $shown === null) {
            $this->pendingAsk($askId)->then(function (?array $ask) use ($sessionId, $askId, $userId, $platform, $answerRef, $conversationKey): void {
                $where = $this->whereAnswered($sessionId, $platform, $answerRef);
                if ($ask === null || (string) ($ask['sessionId'] ?? $sessionId) !== $sessionId) {
                    // An ask of another conversation is none of this one's, nor is what it would run.
                    $this->log->warn('answer_for_unknown_ask', ['ask' => $askId]);
                    $this->sayAt($where, self::NONE_HERE);

                    return;
                }
                if ($this->askIsQuestion[$askId]) {
                    $this->refuseQuestion($askId, $userId, $where);

                    return;
                }
                $this->askSession[$askId] = $sessionId;
                if ($conversationKey !== null) {
                    $this->askConversation[$askId] = ['key' => $conversationKey, 'place' => self::placeOf($answerRef)];
                }
                if ($where !== null) {
                    $this->log->info('approval_shown_before_answer', ['ask' => $askId]);
                    $this->sayApproval($where[0], $where[1], $askId, $ask);
                }
            });

            return;
        }
        if ($verdict !== 'reject' && $this->askIsQuestion[$askId]) {
            $this->refuseQuestion($askId, $userId, $this->whereAnswered($sessionId, $platform, $answerRef));

            return;
        }
        if ($verdict !== 'reject' && !$shown->allows($verdict)) {
            $this->log->warn('approval_not_on_offer', ['ask' => $askId, 'actor' => $userId, 'verdict' => $verdict]);
            $this->sayAt($this->whereAnswered($sessionId, $platform, $answerRef), match (true) {
                $shown->allows('once') => '⛔ "always" is not on offer here. Answer once or deny.',
                $shown->isWhole => self::approvalText('approval.not_on_offer'),
                default => "⛔ The channel was not shown all of this call, so it can't be allowed from here. Allow it in the session itself, or deny it.",
            });

            return;
        }
        // The agent reads the note of a refusal as its reason, so it is a
        // sentence that names the person. It does not speak for the session's
        // own user, whose words a tool may take as an answer.
        $name = (string) ($actor['name'] ?? $userId);
        $note = $verdict === 'reject' ? 'refused by ' . ($name === '' ? 'an approver in the channel' : $this->safety->fence($name)) : $name;
        $this->serve->respondPermission($sessionId, $askId, $verdict, $note)
            ->then(
                function (array $r) use ($askId): void {
                    $this->log->info('approval_answered', ['ask' => $askId, 'answered' => (bool) ($r['answered'] ?? false)]);
                },
                function (\Throwable $e) use ($askId): void {
                    $already = \str_contains($e->getMessage(), 'already_resolved');
                    $this->log->warn('approval_answer_failed', ['ask' => $askId, 'error' => $e->getMessage(), 'already' => $already ? 1 : 0]);
                },
            );
    }

    /** @param array{ChannelInterface, array<string,mixed>}|null $where */
    private function refuseQuestion(string $askId, string $userId, ?array $where): void
    {
        $this->log->warn('approval_of_a_question', ['ask' => $askId, 'actor' => $userId]);
        $this->sayAt($where, self::QUESTION);
    }

    /**
     * The ask-first spelling an adapter reaches with only an askId: the
     * session is whatever the ask was presented on. Unknown asks (answered
     * after a restart, before the re-follow landed) resolve through
     * `permission.pending`, so a stale button still finds its ask.
     *
     * @param array<string,mixed> $actor
     * @param array<string,mixed> $answerRef
     */
    public function answerByAskId(string $askId, string $verdict, array $actor, string $platform = '', array $answerRef = []): void
    {
        $sessionId = $this->askSession[$askId] ?? null;
        if ($this->ignoresNonApprover($sessionId, $askId, $actor, $platform, $answerRef)) {
            return;
        }
        if ($sessionId !== null) {
            $this->answerApproval($sessionId, $askId, $verdict, $actor, $platform, $answerRef);

            return;
        }
        $this->pendingAsk($askId)->then(function (?array $ask) use ($askId, $verdict, $actor, $platform, $answerRef): void {
            $sid = (string) ($ask['sessionId'] ?? '');
            if ($sid === '') {
                $this->log->warn('answer_for_unknown_ask', ['ask' => $askId]);

                return;
            }
            $this->askSession[$askId] = $sid;
            $this->answerApproval($sid, $askId, $verdict, $actor, $platform, $answerRef);
        });
    }

    /**
     * Whether this answer comes from outside the configured approvers, or from a person without
     * an id, and is dropped.
     *
     * It must not reach the serve as a refusal: that would let anybody in the channel end the turn
     * an approver is about to allow. The person is told once per ask, where they answered.
     *
     * @param array<string,mixed> $actor
     * @param array<string,mixed> $answerRef
     */
    private function ignoresNonApprover(?string $sessionId, string $askId, array $actor, string $platform, array $answerRef): bool
    {
        $approvers = \array_map('strval', (array) ($this->policy['approvers'] ?? []));
        $userId = (string) ($actor['userId'] ?? '');
        // Somebody the platform did not name is nobody's approver, on an open roster either.
        if ($userId !== '' && ($approvers === [] || \in_array($userId, $approvers, true))) {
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
        $channel = $answerRef === [] ? null : $this->channel($platform);
        if ($channel === null) {
            $conversation = $sessionId === null ? null : $this->map->lastConversation($sessionId);
            $channel = $conversation === null ? null : $this->channel(Keys::parse($conversation['key'])['platform']);
            $answerRef = $conversation['ref'] ?? [];
        }
        if ($channel !== null) {
            $this->deliver($channel, $answerRef, '⛔ This approval is not yours to answer. It stays open for an approver.');
        }

        return true;
    }

    private function forgetToldNotYours(string $askId): void
    {
        $this->toldNotYours = \array_filter($this->toldNotYours, static fn (string $told): bool => $told !== $askId);
    }

    /**
     * The open ask $askId as the serve lists it, null when it lists none.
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
     * Whether $ask is the agent's own question to the user, not a hook's
     * question about the call (which says so in `source`).
     *
     * @param array<string,mixed> $ask
     */
    private static function isQuestion(array $ask): bool
    {
        return ($ask['tool'] ?? null) === 'AskUser' && \str_starts_with((string) ($ask['source'] ?? 'tool:'), 'tool:');
    }

    // ── plumbing ────────────────────────────────────────────────────────

    /** @return PromiseInterface<string> */
    private function sessionFor(string $key, array $ref): PromiseInterface
    {
        $existing = $this->map->sessionIdFor($key);
        if ($existing !== null) {
            return \React\Promise\resolve($existing);
        }

        return $this->serve->createSession()->then(function (array $created) use ($key, $ref): string {
            $sessionId = (string) ($created['id'] ?? '');
            if ($sessionId === '') {
                throw new \RuntimeException('session.create returned no id');
            }
            $this->map->bind($key, $sessionId);
            $this->map->rememberConversation($sessionId, $key, $ref);
            $this->followNow($sessionId, $key);

            return $sessionId;
        });
    }

    private function followNow(string $sessionId, string $key): void
    {
        $cursor = $this->map->cursorForSession($sessionId);
        $this->serve->follow($sessionId, $cursor > 0 ? $cursor : null, fn (): int => $this->map->cursorForSession($sessionId))
            ->then(function (array $result) use ($sessionId): void {
                foreach ((array) ($result['pendingAsks'] ?? []) as $ask) {
                    if (\is_array($ask)) {
                        $this->presentApproval($sessionId, $ask);
                    }
                }
            }, fn (\Throwable $e) => $this->log->warn('follow_failed', ['session' => $sessionId, 'error' => $e->getMessage()]));
    }

    /**
     * One answer → the platform's messages, in the order the model wrote them.
     *
     * CHAINED, NOT FIRED. Each chunk used to be handed to the adapter on the
     * same tick, so a two-part answer put two round-trips in flight at once
     * and the channel rendered whichever one the platform accepted first —
     * parts arriving 2 then 1 is a broken reply even when every piece landed.
     * Link N+1 onto the settle of link N and the platform sees the sequence.
     *
     * The fail-soft arm stays INSIDE each link: a chunk the platform refuses
     * warns and the next one still goes out. `$send` is wired to BOTH arms of
     * `then()` because the inner warn cannot swallow a throw from `$send`
     * itself (a channel that throws on the way in, an unwritable log file);
     * ignoring that link would strand every chunk behind it, which is the one
     * regression chaining could otherwise introduce.
     *
     * @return PromiseInterface<?\Throwable> why a piece did not arrive, null when all did; never rejected
     */
    private function deliver(ChannelInterface $channel, array $ref, string $text): PromiseInterface
    {
        $failed = null;
        $next = \React\Promise\resolve(null);
        foreach (OutboundChunker::split($this->safety->outbound($text), $channel->textChunkLimit(), $channel->maxLinesPerMessage()) as $chunk) {
            $send = function () use ($channel, $ref, $chunk, &$failed): PromiseInterface {
                return $channel->deliver($ref, $chunk)
                    ->then(null, function (\Throwable $e) use (&$failed): void {
                        $failed ??= $e;
                        $this->log->warn('deliver_failed', ['error' => $e->getMessage()]);
                    });
            };
            $next = $next->then($send, $send);
        }
        // The chain's tail is a promise like any other, and fire-and-forget
        // left no rejection unhandled: keep a handler on it too.
        return $next->then(
            static function () use (&$failed): ?\Throwable {
                return $failed;
            },
            function (\Throwable $e): \Throwable {
                $this->log->warn('deliver_failed', ['error' => $e->getMessage()]);

                return $e;
            },
        );
    }

    private function failWith(ChannelInterface $channel, array $ref, string $message): void
    {
        $this->log->error('bridge_failure', ['channel' => $channel->name(), 'error' => $message]);
        $this->sayLiterally($channel, $ref, $message);
    }

    /**
     * Say $message with nothing in it live. A refusal or an error quotes what somebody typed, and
     * in the bot's voice their link would be the bot's.
     *
     * It is always one message. Split, the escape of a character could end up in the message
     * before the character.
     *
     * @param array<string,mixed> $ref
     */
    private function sayLiterally(ChannelInterface $channel, array $ref, string $message): void
    {
        $text = $this->safety->outbound(self::oneLine($message));
        $keep = \min(1000, \mb_strlen($text));
        do {
            [$to, $literal] = $channel->literal($ref, \mb_strlen($text) > $keep ? \mb_substr($text, 0, $keep) . '…' : $text);
            $keep = \intdiv($keep * 3, 4);
        } while ($keep > 0 && \count(OutboundChunker::split($literal, $channel->textChunkLimit(), $channel->maxLinesPerMessage())) > 1);
        $this->deliver($channel, $to, $literal);
    }

    /** What somebody typed, without line breaks, control characters and direction marks. */
    private static function oneLine(string $text): string
    {
        return \trim((string) \preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', \mb_scrub($text, 'UTF-8')));
    }
}
