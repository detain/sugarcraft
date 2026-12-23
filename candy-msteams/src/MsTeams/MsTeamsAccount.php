<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\MsTeams;

use CandyCode\Bundles\MsTeams\Access\AccessDoor;
use CandyCode\Bundles\MsTeams\Access\Sender;
use CandyCode\Bundles\MsTeams\Bridge\AwaitedReply;
use CandyCode\Bundles\MsTeams\Bridge\ConversationRouter;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;
use SugarCraft\Plugins\Bridge\CommandLine;
use SugarCraft\Plugins\Bridge\Speaker;
use SugarCraft\Plugins\Host\AskExpiry;
use SugarCraft\Plugins\Host\HostRefusal;
use CandyCode\Bundles\MsTeams\Bridge\PlatformFace;
use CandyCode\Bundles\MsTeams\Bridge\StreamingFace;
use CandyCode\Bundles\MsTeams\Support\AmbientWindow;
use CandyCode\Bundles\MsTeams\Support\Keys;
use CandyCode\Bundles\MsTeams\Support\LiteralText;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\MediaSniff;
use CandyCode\Bundles\MsTeams\Support\OutboundChunker;
use CandyCode\Bundles\MsTeams\Support\PairingCodes;
use CandyCode\Bundles\MsTeams\Support\QuotedLine;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use CandyCode\Bundles\MsTeams\Lang;

/**
 * One Teams account's face: webhook activities in, serviceUrl REST out
 * (docs/SPEC.md §8). The inverse transport — no dial to Microsoft, no keepalive: the
 * daemon's mounted route delivers verified POSTs and everything the bot
 * says is a reply to a stored conversation reference (docs/SPEC.md §8.6).
 *
 * Inbound discipline, in order (mirroring the shared bridge law): ignore
 * our own author id and foreign bots per `allowBots`; personal chats
 * follow the `dmPolicy` ladder (pairing is the docs/SPEC.md §7.3 SHARED law — same
 * code, same alphabet, same caps); groupChat / channel / teamChannel
 * follow the `groupPolicy` allowlist with GROUPS BLOCKED BY DEFAULT (docs/SPEC.md §8.3:
 * a conversation is served only when named by `groups` or `groupPolicy`
 * says open), `requireMention` default true per row, and the declared
 * degraded posture (no ChannelMessage.Read.Group RSC → mention-only,
 * docs/SPEC.md §8.3); `ignoreOtherMentions` drops posts addressed to somebody else.
 * The docs/SPEC.md §9.1 key resolves next — personal chats ride the `dmScope` ladder,
 * every group conversation keys by its Teams conversation id. Commands
 * are the text roster (Teams slash deploy is messaging-extension
 * territory, P3.5 — docs/SPEC.md §8.7); everything else is a prompt, with attachment
 * down-select kept SMALL in v1: platform-hosted media only, Graph-hosted
 * content refused with a disclosed note (file consent is P3.5's first
 * citizen, docs/SPEC.md §8.7).
 *
 * Outbound: markdown-subset messages via the activity conversation
 * reference, `replyToId` threading replies, retirement of answered cards
 * by activity REPLACE — Teams updates the original message in place, the
 * closest analogue to Discord's components-v2 edit, and the same second-
 * click impossibility law: a retired card carries no actions at all.
 */
final class MsTeamsAccount implements PlatformFace, StreamingFace
{
    /** The `dmPolicy` with which access control alone decides who may write to the bot. */
    public const DM_DIRECTORY = 'directory';

    private const BOT_ID_PREFIXES = ['28:', 'app:'];

    /** The refresh tick: cheap, because the throttle below decides what actually reaches Teams. */
    private const PROGRESS_TICK_SECONDS = 1.0;

    /** At most one placeholder edit per this many seconds (the throttle law). */
    private const PROGRESS_GAP_SECONDS = 2.0;

    /**
     * conversationId → open progressive reply. At most one per conversation:
     * a second prompt while a turn runs rides the same placeholder.
     *
     * @var array<string, array{token: int, for: AwaitedReply, ref: array<string,mixed>, open: PromiseInterface, activityId: ?string, startedAt: float, lastAt: float, shown: string, timer: TimerInterface}>
     */
    private array $replies = [];

    private int $replySeq = 0;

    /** @var array<string, array{serviceUrl: string, conversationId: string, activityId: string}> askId → the card to retire */
    private array $approvalMessages = [];

    /** @var array<string, TimerInterface> askId → the expiry timer (docs/SPEC.md §9.6 30-min posture) */
    private array $approvalTimers = [];

    /**
     * Conversation ids whose blocked-group reveal already went out this
     * process. Bounded FIFO: the reveal answers the "I added the bot and it
     * is silent" discovery problem once per conversation, and a wall of
     * blocked mentions in one channel must not become a flood (the door
     * msteams-17 keeps shut upstream must stay shut behind us too).
     *
     * @var array<string, true>
     */
    private array $revealedGroups = [];

    private const REVEAL_MEMO_CAP = 64;

    /** Built on first use, and only when the operator has enabled the ambient window. */
    private ?AmbientWindow $ambient = null;

    public function __construct(
        private readonly string $account,
        private readonly string $appId,
        private readonly Rest $rest,
        private ConversationRouter $router,
        private readonly array $cfg,
        private readonly Log $log,
        private readonly PairingCodes $pairing,
        private readonly TextSafety $safety,
        private readonly LoopInterface $loop,
        private readonly string $tenantId = '',
        /** Test seam for the throttle: returns seconds (float). Null = the wall clock. */
        private readonly ?\Closure $clock = null,
        /** The way in when access control is on; null when it is off. */
        private readonly ?AccessDoor $door = null,
    ) {
    }

    // ── config helpers (bridge discipline: wrong type = default, never a crash) ──

    private function boolCfg(string $key, bool $default): bool
    {
        $value = $this->cfg[$key] ?? null;

        return \is_bool($value) ? $value : $default;
    }

    private function strCfg(string $key, string $default): string
    {
        $value = $this->cfg[$key] ?? null;

        return \is_string($value) ? $value : $default;
    }

    /** @param list<string> $default */
    private function listCfg(string $key, array $default = []): array
    {
        $value = $this->cfg[$key] ?? null;
        if (!\is_array($value)) {
            return $default;
        }

        return \array_values(\array_filter($value, static fn (mixed $v): bool => \is_string($v) || \is_int($v)));
    }

    /** @return array<string,mixed> */
    private function mapCfg(string $key): array
    {
        $value = $this->cfg[$key] ?? null;

        return \is_array($value) ? $value : [];
    }

    /** @return array<string,mixed> */
    private function nested(string $section, string $key, mixed $default): mixed
    {
        $map = $this->mapCfg($section);

        return $map[$key] ?? $default;
    }

    // ── PlatformFace ──

    public function name(): string
    {
        return 'msteams';
    }

    public function textChunkLimit(): int
    {
        $limit = $this->nested('outbound', 'textChunkLimit', 3800);

        return \is_int($limit) && $limit >= 100 ? $limit : 3800;
    }

    public function maxLinesPerMessage(): int
    {
        $lines = $this->nested('outbound', 'maxLinesPerMessage', 40);

        return \is_int($lines) && $lines >= 1 ? $lines : 40;
    }

    /** No platform dial to start — the webhook IS the connection (docs/SPEC.md §8.1). */
    public function start(): void
    {
        $this->log->info('msteams_face_ready', ['account' => $this->account]);
    }

    public function stop(): void
    {
        // Nothing to disconnect; timers go through cancelAllTimers().
    }

    public function deliver(array $ref, string $chunk): PromiseInterface
    {
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $serviceUrl = (string) ($ref['serviceUrl'] ?? '');
        if ($conversationId === '' || $serviceUrl === '') {
            return \React\Promise\reject(new \RuntimeException('msteams deliver without a conversationReference ref'));
        }
        $activity = $this->textActivity($chunk, $ref);
        $replyTo = (string) ($ref['activityId'] ?? '');
        if ($replyTo !== '') {
            $activity['replyToId'] = $replyTo;
        }

        return $this->rest->sendActivity($serviceUrl, $conversationId, $activity);
    }

    public function approvalFits(ApprovalPrompt $prompt): bool
    {
        return Cards::approvalFits($prompt);
    }

    /**
     * docs/SPEC.md §9.6: the adaptive card carries the ask, the summary, (display only)
     * the approver roster, and the C-1 per-ask nonce in every action data —
     * the WALL is the router's answerApproval (roster + nonce + conversation
     * binding), re-checked on the invoke path below behind the account's
     * access floor. The configured ttl posture arms an expiry timer that
     * RETIRES the card clock-triggered, self-clamped to the core expiry
     * ceiling (see approvalTtlSeconds(), co-TTL docs/SPEC.md §11.6) so the
     * card never advertises a window the core will not honor, and the same
     * retirement runs when an answer lands: card replace with no actions
     * at all. The universal same-chat `/approve` fallback needs no card —
     * it is parsed by the pipeline before the model, always.
     */
    public function promptApproval(array $ref, string $sessionId, array $ask, string $nonce, ApprovalPrompt $prompt): PromiseInterface
    {
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $serviceUrl = (string) ($ref['serviceUrl'] ?? '');
        if ($conversationId === '' || $serviceUrl === '') {
            return \React\Promise\reject(new \RuntimeException('msteams approval without a conversationReference ref'));
        }
        $roster = \array_map('strval', $this->listCfg('approvalRoster'));
        $activity = Cards::cardActivity($this->appId, Cards::approvalCard((string) ($ask['askId'] ?? ''), $prompt, $roster, $nonce));

        return $this->rest->sendActivity($serviceUrl, $conversationId, $activity)->then(
            function (array $sent) use ($ask, $serviceUrl, $conversationId): void {
                $askId = (string) ($ask['askId'] ?? '');
                if ($askId === '') {
                    return;
                }
                $this->approvalMessages[$askId] = [
                    'serviceUrl' => $serviceUrl,
                    'conversationId' => $conversationId,
                    'activityId' => (string) ($sent['id'] ?? ''),
                ];
                $this->approvalTimers[$askId] = $this->loop->addTimer(
                    $this->approvalTtlSeconds(),
                    function () use ($askId): void {
                        unset($this->approvalTimers[$askId]);
                        $this->retireApproval($askId, Lang::t('channels.msteams.approval.expired'));
                    },
                );
            },
        );
    }

    /**
     * The card-side window of the co-TTL pair (docs/SPEC.md §11.6): the core
     * refuses the ask at AskExpiry::ASK_EXPIRY_SECONDS no matter what this
     * card promises, so the advertised window self-clamps to that ceiling
     * and says so LOUDLY — a longer configured ttlMinutes must never leave
     * a live card sitting over a dead ask. Short windows keep the
     * 60-second floor. Reading the constant (rather than repeating its
     * value) is what makes the docblock's "must move with it" law
     * structural: the card follows the core, silently in the safe
     * direction, noisily in the lying direction.
     */
    private function approvalTtlSeconds(): int
    {
        $minutes = (int) $this->nested('approvals', 'ttlMinutes', 30);
        $seconds = \max(60, $minutes * 60);
        $ceiling = AskExpiry::ASK_EXPIRY_SECONDS;
        if ($seconds > $ceiling) {
            $this->log->warn('approval_ttl_clamped', [
                'configuredMinutes' => $minutes,
                'requestedSeconds' => $seconds,
                'armedSeconds' => $ceiling,
            ]);

            return $ceiling;
        }

        return $seconds;
    }

    public function retireApproval(string $askId, string $line): void
    {
        $timer = $this->approvalTimers[$askId] ?? null;
        if ($timer !== null) {
            $this->loop->cancelTimer($timer);
            unset($this->approvalTimers[$askId]);
        }
        $where = $this->approvalMessages[$askId] ?? null;
        if ($where === null || $where['activityId'] === '') {
            return;
        }
        unset($this->approvalMessages[$askId]);
        $this->rest->updateActivity(
            $where['serviceUrl'],
            $where['conversationId'],
            $where['activityId'],
            Cards::cardActivity($this->appId, Cards::retiredCard($line)),
        )->then(null, fn (\Throwable $e) => $this->log->warn('approval_retire_failed', ['error' => $e->getMessage()]));
    }

    /** Teams typing indicators expire on the platform side (~3 s); one POST is the whole leg. */
    public function typing(array $ref): void
    {
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $serviceUrl = (string) ($ref['serviceUrl'] ?? '');
        if ($conversationId !== '' && $serviceUrl !== '' && $this->boolCfg('typing', true)) {
            $this->rest->sendActivity($serviceUrl, $conversationId, [
                'type' => 'typing',
                'from' => ['id' => $this->appId],
            ])->then(null, static function (): void {
            });
        }
    }

    /** Cancel every armed timer (dispose law — the loop must come back empty). */
    public function cancelAllTimers(): void
    {
        foreach ($this->approvalTimers as $timer) {
            $this->loop->cancelTimer($timer);
        }
        $this->approvalTimers = [];
        foreach ($this->replies as $state) {
            $this->loop->cancelTimer($state['timer']);
        }
        $this->replies = [];
    }

    /** The declared RSC posture (docs/SPEC.md §8.3): degraded = the app package lacks ChannelMessage.Read.Group. */
    public function degraded(): bool
    {
        return $this->boolCfg('degraded', false);
    }

    // ── inbound ──

    /**
     * The verified-activity door (the caller JWT-validated the bearer —
     * nothing reaches here unsigned, docs/SPEC.md §8.1).
     *
     * @param array<string,mixed> $activity
     */
    public function handleActivity(array $activity): void
    {
        $type = (string) ($activity['type'] ?? '');
        if ($type !== 'message' && $type !== 'invoke' && $type !== 'conversationUpdate') {
            return; // typing from humans, messageReaction… — not input
        }
        if (!$this->tenantAccepted($activity) || !$this->isWhatTeamsSends($activity)) {
            return;
        }
        // Teams retries a slow POST: every activity id (commands and card
        // answers included) is claimed once, before any dispatch. An activity
        // that carries NO id cannot enter the ledger at all, and routing it
        // un-checked would reprocess every redelivery (finding
        // candy-msteams-009) — so it is refused here, loudly, naming the
        // conversation so the trace is actionable.
        $inboundId = (string) ($activity['id'] ?? '');
        if ($inboundId === '') {
            $this->log->warn('msteams_activity_missing_id', [
                'type' => $type,
                'conversationId' => (string) ($activity['conversation']['id'] ?? ''),
            ]);

            return;
        }
        if (!$this->router->claimInbound('msteams', $this->account, $inboundId)) {
            $this->log->debug('msteams_activity_duplicate', ['type' => $type]);

            return;
        }
        if ($type === 'invoke') {
            $this->handleInvoke($activity);

            return;
        }
        if ($type === 'conversationUpdate') {
            $this->handleConversationUpdate($activity);

            return;
        }

        $from = \is_array($activity['from'] ?? null) ? $activity['from'] : [];
        $authorId = (string) ($from['aadObjectId'] ?? $from['id'] ?? '');
        $isOwn = $this->isOurAuthor((string) ($from['id'] ?? ''));
        $isBot = (string) ($from['role'] ?? '') === 'bot' || $this->hasBotPrefix((string) ($from['id'] ?? ''));

        $content = (string) ($activity['text'] ?? '');
        $conversation = \is_array($activity['conversation'] ?? null) ? $activity['conversation'] : [];
        $conversationId = (string) ($conversation['id'] ?? '');
        $serviceUrl = trim((string) ($activity['serviceUrl'] ?? ''));
        if ($conversationId === '' || $serviceUrl === '') {
            return;
        }
        $conversationType = (string) ($conversation['conversationType'] ?? (string) ($activity['conversationType'] ?? 'personal'));
        $isDm = $conversationType === 'personal';
        // Remember every mention entity id for the ignoreOtherMentions door.
        $peers = [];
        foreach ((\is_array($activity['entities'] ?? null) ? $activity['entities'] : []) as $entity) {
            if (\is_array($entity) && (string) ($entity['type'] ?? '') === 'mention') {
                $peers[] = (string) ($entity['mentioned']['user']['id'] ?? '');
            }
        }
        $this->pendingEntityPeers = $peers;
        $isMention = $this->mentionsUs($activity);

        // Bot-loop floor (docs/SPEC.md §7.4): own posts ALWAYS ignored; 'true' admits
        // bots; 'false' refuses; 'mentions' admits a bot only when it
        // addressed us.
        $botsMode = $this->strCfg('allowBots', 'mentions');
        $allowBots = $botsMode === 'true' || ($botsMode === 'mentions' && $isMention);
        if (Keys::ignoreAuthor($isOwn, $isBot, $allowBots)) {
            return;
        }
        if ($isBot && $this->door !== null) {
            return; // Nobody in the directory stands behind a bot.
        }
        if ($this->door !== null && Cards::parseSubmitValue(\is_array($activity['value'] ?? null) ? $activity['value'] : []) !== null) {
            // The answer of a card can come as a message too, and is checked like any other.
            $this->handleInvoke($activity);

            return;
        }

        // docs/SPEC.md §8.3 degraded posture: the operator declares the RSC was declined
        // (or never granted); mention-only is then forced, no override.
        $degraded = $this->degraded();

        if ($isDm) {
            if (!$this->handleDmPolicy($authorId, $serviceUrl, $conversationId, $content, $activity)) {
                return;
            }
        } elseif (!$this->allowedGroup($conversationId, $authorId, $isMention, $degraded, $serviceUrl)) {
            // Chat the bot was not called into is still the context its next
            // answer needs, so it is kept, but only for a conversation it serves.
            if (!$isMention && !$degraded && $this->chatIsServed($conversationId, $authorId)) {
                $this->recordAmbient($conversationId, (string) ($from['name'] ?? $authorId), \strip_tags($content), $authorId);
            }

            return;
        }
        $actor = ['userId' => $authorId, 'name' => (string) ($from['name'] ?? $authorId)];
        if ($this->door === null) {
            $this->takeMessage($activity, $isMention, $actor);
        } elseif (Commands::parseText($content, $this->door !== null) !== null || $this->withoutMentions($content) !== '' || self::attachmentsOf($activity) !== []) {
            // What is written in the room while the sender is looked up belongs to the next message.
            $seen = $this->ambientWindow()?->lastId() ?? 0;
            $this->door->enterInOrder(
                $conversationId,
                $activity,
                $isDm ? Place::Dm : Place::Room,
                fn (Speaker $speaker) => $this->takeMessage($activity, $isMention, self::actorOf($speaker), $seen),
                fn (string $line) => $this->sendRaw($serviceUrl, $conversationId, $line, 'access_line_failed'),
            );
        }
    }

    /** @return array{userId: string, name: string, speaker: Speaker} */
    private static function actorOf(Speaker $speaker): array
    {
        return ['userId' => $speaker->person->userId, 'name' => $speaker->principal->label, Speaker::KEY => $speaker];
    }

    /**
     * A message whose sender may write here. With access control on, its $actor carries the
     * {@see Speaker} it is for.
     *
     * @param array<string,mixed>                                         $activity
     * @param array{userId: string, name: string, speaker?: Speaker} $actor
     * @param ?int $ambientUpTo the last of the skipped chat that came before it, null for all there is
     */
    private function takeMessage(array $activity, bool $isMention, array $actor, ?int $ambientUpTo = null): void
    {
        $from = \is_array($activity['from'] ?? null) ? $activity['from'] : [];
        $authorId = (string) ($from['aadObjectId'] ?? $from['id'] ?? '');
        $content = (string) ($activity['text'] ?? '');
        $conversationId = (string) ($activity['conversation']['id'] ?? '');
        $serviceUrl = trim((string) ($activity['serviceUrl'] ?? ''));
        $conversationType = (string) ($activity['conversation']['conversationType'] ?? (string) ($activity['conversationType'] ?? 'personal'));
        $isDm = $conversationType === 'personal';
        // The access floor passed: this conversation is one the bot serves,
        // so its reply address becomes eligible for proactive notify.
        $this->rememberConversation($activity, $conversationType);

        // The own-mention markup is stripped; other <at> tokens are dropped
        // so the transcript carries no addressing noise (docs/SPEC.md §7.4 analogue).
        $text = $this->withoutMentions($content);

        $key = $isDm
            ? Keys::dmKey('msteams', $this->account, $authorId, $conversationId, $this->strCfg('dmScope', Keys::DM_PER_PEER))
            : Keys::channelKey('msteams', $this->account, $conversationId);
        $ref = [
            'serviceUrl' => $serviceUrl,
            'conversationId' => $conversationId,
            'activityId' => (string) ($activity['id'] ?? ''),
            'tenantId' => (string) ($activity['conversation']['tenantId'] ?? ''),
        ];

        $command = Commands::parseText($content, $this->door !== null);
        if ($command !== null) {
            if ($command['name'] === 'pair' && $this->door === null) {
                $this->handlePairCommand($ref, (array) $command['args'], $authorId, $isDm);

                return;
            }
            $this->router->runCommand('msteams', $key, $ref + ['__actor' => $actor], $command);

            return;
        }

        $rawAttachments = self::attachmentsOf($activity);
        if ($text === '' && $rawAttachments === []) {
            return;
        }

        // The door said this conversation is served; the floor says whether
        // THIS message is a prompt for us at all.
        if (!($isDm || $isMention || $this->boolCfg('respondWithoutMention', false) || $this->groupTakesPlainPrompts($conversationId, $this->degraded()))) {
            return;
        }

        $root = CommandLine::is($text) ? null : $this->threadRoot($activity, $conversationId, $isDm);
        if ($root === null) {
            $this->dispatchPrompt($key, $ref, $conversationId, $isDm, $text, $isMention, $rawAttachments, $actor, ambientUpTo: $ambientUpTo);

            return;
        }
        // A reply in a channel thread: the earlier replies join the prompt. A read
        // that fails (no Graph permission, a throttle, a bad id) still answers, on
        // the message alone, and says so in the log.
        $messageId = (string) ($activity['id'] ?? '');
        $this->rest->graphGet(GraphThread::repliesUrl($root['teamId'], $root['channelId'], $root['rootId']))->then(
            function (array $graph) use ($key, $ref, $conversationId, $isDm, $text, $isMention, $rawAttachments, $messageId, $actor, $ambientUpTo): void {
                $replies = GraphThread::replies($graph, $messageId);
                $this->dispatchPrompt($key, $ref, $conversationId, $isDm, $this->withThread($replies, $text), $isMention, $rawAttachments, $actor, \array_column($replies, 'authorId'), $ambientUpTo);
            },
            function (\Throwable $e) use ($key, $ref, $conversationId, $isDm, $text, $isMention, $rawAttachments, $actor, $ambientUpTo): void {
                $this->log->warn('msteams_thread_context_unavailable', ['error' => $e->getMessage()]);
                $this->dispatchPrompt($key, $ref, $conversationId, $isDm, $text, $isMention, $rawAttachments, $actor, ambientUpTo: $ambientUpTo);
            },
        );
    }

    /** What was written, without the names it is addressed to. */
    private function withoutMentions(string $content): string
    {
        $text = (string) \preg_replace('/<at>\s*' . \preg_quote($this->botName(), '/') . '\s*<\/at>\s*/iu', '', $content);

        return \trim((string) \preg_replace('/<at>.*?<\/at>/is', '', $text));
    }

    /**
     * @param array<string,mixed> $activity
     *
     * @return list<mixed>
     */
    private static function attachmentsOf(array $activity): array
    {
        return \array_values(\array_filter(
            \is_array($activity['attachments'] ?? null) ? $activity['attachments'] : [],
            static fn (mixed $attachment): bool => !\is_array($attachment) || !self::isRichTextCopyOrBlank($attachment),
        ));
    }

    /**
     * The prompt goes out once its channel-level and thread-level context are in
     * place: the ambient window first, then the media path or a plain inbound. The
     * people quoted in that context are passed on beside the sender, because their
     * words must not run with the sender's right to approve. A command goes out as it
     * was typed, and what the others said waits for the next message to the model.
     *
     * @param array{serviceUrl?: string, conversationId?: string, activityId?: string, tenantId?: string} $ref
     * @param list<array<mixed>> $rawAttachments
     * @param array{userId: string, name: string} $actor who sent the message
     * @param list<string> $quotedAuthors user ids of the people the thread context quotes
     */
    private function dispatchPrompt(string $key, array $ref, string $conversationId, bool $isDm, string $text, bool $isMention, array $rawAttachments, array $actor, array $quotedAuthors = [], ?int $ambientUpTo = null): void
    {
        [$text, $ambientAuthors] = CommandLine::is($text) ? [$text, []] : $this->withAmbientContext($conversationId, $isDm, $text, $ambientUpTo);
        $quotedAuthors = [...$quotedAuthors, ...$ambientAuthors];

        if ($rawAttachments === []) {
            $this->router->inbound('msteams', $key, $ref, $text, $isMention, actor: $actor, quotedAuthors: $quotedAuthors);

            return;
        }
        // docs/SPEC.md §8.7 v1 stance: platform-hosted media rides the settled batch;
        // Graph-hosted content is refused LOUD (a disclosed skip note),
        // never a silent drop, and never a dial with our token.
        $this->collectMediaAndDispatch($rawAttachments, $key, $ref, $text, $isMention, $actor, $quotedAuthors);
    }

    /**
     * The team, channel and thread root of a channel reply, or null when thread
     * context is off, the message is not a reply, or Teams did not name them all.
     *
     * @return array{teamId: string, channelId: string, rootId: string}|null
     */
    private function threadRoot(array $activity, string $conversationId, bool $isDm): ?array
    {
        if ($isDm || $this->nested('threadContext', 'enabled', false) !== true) {
            return null;
        }
        if ((string) ($activity['replyToId'] ?? '') === '') {
            return null;
        }
        $channelData = \is_array($activity['channelData'] ?? null) ? $activity['channelData'] : [];
        $team = \is_array($channelData['team'] ?? null) ? $channelData['team'] : [];
        $channel = \is_array($channelData['channel'] ?? null) ? $channelData['channel'] : [];
        $teamId = (string) ($team['id'] ?? '');
        $channelId = (string) ($channel['id'] ?? '');
        $rootId = GraphThread::rootId($conversationId);
        if ($teamId === '' || $channelId === '' || $rootId === '') {
            return null;
        }

        return ['teamId' => $teamId, 'channelId' => $channelId, 'rootId' => $rootId];
    }

    /** @param list<array{author: string, authorId: string, text: string}> $replies */
    private function withThread(array $replies, string $text): string
    {
        $replies = $this->quotable($replies);
        if ($replies === []) {
            return $text;
        }
        $lines = \array_map(static fn (array $row): string => QuotedLine::of($row['author'], $row['text']), $replies);

        return Lang::t('channels.msteams.thread.block', ['lines' => \implode("\n", $lines), 'text' => $text]);
    }

    /**
     * Card answers arrive as invoke activities (Action.Submit posts the
     * action data as `value`). C-1: the submitter first passes the
     * account's access floor (the same dmPolicy/group ladder the message
     * path applies, minus the pairing-code and mention arms — a submit is
     * a targeted interaction, not a DM asking to be served), and the
     * router then re-checks the actor against the roster AND the per-ask
     * nonce + conversation binding this card was minted with. A crafted
     * `value` naming anyone, or clicking a card from another conversation,
     * is refused fail-closed before the permission wire.
     */
    private function handleInvoke(array $activity): void
    {
        $value = \is_array($activity['value'] ?? null) ? $activity['value'] : [];
        $answer = Cards::parseSubmitValue($value);
        if ($answer === null) {
            $this->log->debug('msteams_invoke_unhandled', ['name' => (string) ($activity['name'] ?? '')]);

            return;
        }
        $from = \is_array($activity['from'] ?? null) ? $activity['from'] : [];
        $authorId = (string) ($from['aadObjectId'] ?? $from['id'] ?? '');
        $conversation = \is_array($activity['conversation'] ?? null) ? $activity['conversation'] : [];
        $conversationId = (string) ($conversation['id'] ?? '');
        $serviceUrl = \trim((string) ($activity['serviceUrl'] ?? ''));
        $conversationType = (string) ($conversation['conversationType'] ?? (string) ($activity['conversationType'] ?? 'personal'));
        $isDm = $conversationType === 'personal';
        $key = $isDm
            ? Keys::dmKey('msteams', $this->account, $authorId, $conversationId, $this->strCfg('dmScope', Keys::DM_PER_PEER))
            : Keys::channelKey('msteams', $this->account, $conversationId);

        if (!$this->invokeActorAllowed($isDm, $authorId, $conversationId)) {
            $this->log->warn('msteams_invoke_refused', ['ask' => $answer['askId'], 'user' => $authorId]);
            if ($this->door !== null) {
                $this->door->tell(
                    $conversationId,
                    $activity,
                    Lang::t('channels.msteams.invoke.not_permitted'),
                    fn (string $line) => $this->sendRaw($serviceUrl, $conversationId, $line, 'msteams_invoke_refuse_failed'),
                );

                return;
            }
            if ($conversationId !== '' && $serviceUrl !== '') {
                $this->rest->sendActivity($serviceUrl, $conversationId, [
                    'type' => 'message',
                    'from' => ['id' => $this->appId],
                    'textFormat' => 'markdown',
                    'text' => Lang::t('channels.msteams.invoke.not_permitted'),
                ])->then(null, fn (\Throwable $e) => $this->log->debug('msteams_invoke_refuse_failed', ['error' => $e->getMessage()]));
            }

            return;
        }
        $take = function (array $actor) use ($activity, $conversationType, $answer, $key, $serviceUrl, $conversationId): void {
            $this->rememberConversation($activity, $conversationType);
            $this->router->answerByAskId($answer['askId'], $answer['verdict'], $actor, $answer['nonce'], $key, 'card', ['serviceUrl' => $serviceUrl, 'conversationId' => $conversationId]);
        };
        if ($this->door === null) {
            $take(['userId' => $authorId, 'name' => (string) ($from['name'] ?? '')]);

            return;
        }
        $this->door->enterNow(
            $conversationId,
            $activity,
            $isDm ? Place::Dm : Place::Room,
            static fn (Speaker $speaker) => $take(self::actorOf($speaker)),
            fn (string $line) => $this->sendRaw($serviceUrl, $conversationId, $line, 'access_line_failed'),
        );
    }

    /**
     * C-1 access floor for answer-carrying invokes: targeted submissions
     * have no mention semantics, so the message path's mention/degraded
     * arms do not apply — what applies is the whole dmPolicy ladder
     * (pairing WITHOUT the code notice) and the group row with its
     * disabled policy. Fail closed: unknown actor, unlisted group,
     * disabled policy all refuse.
     */
    private function invokeActorAllowed(bool $isDm, string $authorId, string $conversationId): bool
    {
        if ($authorId === '') {
            return false;
        }
        if ($isDm) {
            $dmPolicy = $this->strCfg('dmPolicy', 'pairing');
            if ($dmPolicy === 'open') {
                return true;
            }
            if ($dmPolicy === 'disabled') {
                return false;
            }
            if ($dmPolicy === self::DM_DIRECTORY) {
                return $this->door !== null;
            }
            if ($dmPolicy !== 'pairing') {
                $allow = \array_map('strval', \array_merge($this->pairing->allowUsers($this->account), $this->listCfg('allowFrom')));

                return $allow !== [] && \in_array($authorId, $allow, true);
            }

            return $this->pairing->isPaired($this->account, $authorId);
        }
        $row = $this->groupRow($conversationId);
        if ($row === null && $this->strCfg('groupPolicy', 'allowlist') !== 'open') {
            return false;
        }
        if ($row !== null && !self::groupRowAllows($row, $authorId)) {
            return false;
        }

        return $row === null || (string) ($row['policy'] ?? 'allowlist') !== 'disabled';
    }

    /**
     * The docs/SPEC.md §7.3 DM ladder, the SHARED code — every constant byte-identical
     * to the discord bundle's pairing (alphabet, length 8, hour TTL, three
     * pending, one reminder per hour). Returns true when the message may
     * proceed. Pairing is a GATE, not a prompt: an unpaired peer gets its
     * code notice (one per reminder window) and never reaches the model. With
     * access control on, a code is only for somebody who is let in otherwise.
     *
     * @param array<string,mixed> $activity
     */
    private function handleDmPolicy(string $authorId, string $serviceUrl, string $conversationId, string $content, array $activity): bool
    {
        $dmPolicy = $this->strCfg('dmPolicy', 'pairing');
        if ($dmPolicy === 'open') {
            return true;
        }
        if ($dmPolicy === 'disabled') {
            return false;
        }
        if ($dmPolicy === self::DM_DIRECTORY) {
            // The check that follows decides alone. Without one, nobody may.
            return $this->door !== null;
        }
        if ($dmPolicy !== 'pairing') {
            // 'allowlist': the pairing store's approved roster ∪ settings names.
            $allow = \array_map('strval', \array_merge($this->pairing->allowUsers($this->account), $this->listCfg('allowFrom')));

            return $allow !== [] && \in_array($authorId, $allow, true);
        }
        if ($this->pairing->isPaired($this->account, $authorId)) {
            return true;
        }
        if ($this->isApprover($authorId)) {
            // An approver must reach /pair before anyone is paired, or no pairing could ever be approved.
            return true;
        }
        if ($this->door !== null && (Commands::parseText($content, $this->door !== null)['name'] ?? '') === 'pair') {
            return true; // The same with access control on, where the sender's policy says who approves.
        }
        if (\trim($content) === '') {
            return false; // an empty unpaired DM gets nothing to answer with
        }
        if ($this->door === null) {
            $this->offerPairing($authorId, $serviceUrl, $conversationId);
        } else {
            $this->door->enterInOrder(
                $conversationId,
                $activity,
                Place::Dm,
                fn () => $this->offerPairing($authorId, $serviceUrl, $conversationId),
                fn (string $line) => $this->sendRaw($serviceUrl, $conversationId, $line, 'access_line_failed'),
            );
        }

        return false;
    }

    /** Gives somebody unpaired their code, or says why there is none. */
    private function offerPairing(string $authorId, string $serviceUrl, string $conversationId): void
    {
        $outcome = $this->pairing->request($this->account, $authorId);
        $notice = match ($outcome['kind']) {
            'new', 'pending' => Lang::t('channels.msteams.pairing.heading') . "\n"
                . Lang::t('channels.msteams.pairing.code_line', ['code' => (string) ($outcome['code'] ?? '')]) . "\n"
                . Lang::t('channels.msteams.pairing.approve_hint', ['code' => (string) ($outcome['code'] ?? '')]),
            'full' => Lang::t('channels.msteams.pairing.full'),
            default => '', // 'silent' / 'paired': inside the reminder window, or raced onto the roster
        };
        if ($notice !== '') {
            // The notice IS the code's one legitimate surface (docs/SPEC.md §7.3): it
            // rides raw REST, NOT safety->outbound — everywhere else
            // (transcripts, logs, channel chatter) the code is redacted,
            // because PairingCodes registered it as a secret.
            $this->rest->sendActivity($serviceUrl, $conversationId, [
                'type' => 'message',
                'from' => ['id' => $this->appId],
                'textFormat' => 'markdown',
                'text' => $notice,
            ])->then(null, fn (\Throwable $e) => $this->log->warn('pairing_notice_failed', ['error' => $e->getMessage()]));
            $this->log->info('pairing_requested', ['account' => $this->account, 'kind' => $outcome['kind']]);
        }
    }

    /**
     * docs/SPEC.md §8.1 tenant floor: with a tenant configured, an activity whose tenant
     * differs (or names none) is refused before anything reads it. Fail closed.
     *
     * @param array<string,mixed> $activity
     */
    private function tenantAccepted(array $activity): bool
    {
        if ($this->tenantId === '') {
            return true;
        }
        $conversation = \is_array($activity['conversation'] ?? null) ? $activity['conversation'] : [];
        $channelData = \is_array($activity['channelData'] ?? null) ? $activity['channelData'] : [];
        $tenant = \is_array($channelData['tenant'] ?? null) ? $channelData['tenant'] : [];
        $tid = \is_string($conversation['tenantId'] ?? null)
            ? $conversation['tenantId']
            : (\is_string($tenant['id'] ?? null) ? $tenant['id'] : '');
        if ($tid !== '' && \strcasecmp($tid, $this->tenantId) === 0) {
            return true;
        }
        $this->log->warn('msteams_tenant_refused', ['tenantPresent' => $tid !== '']);

        return false;
    }

    /**
     * With access control on, only Teams itself says who somebody is. The same bot can be
     * reached through other channels of its registration, such as a web chat, where the
     * client may name anybody. And a conversation without a type is not taken for a direct
     * message, in which people may do more. Without access control everything passes.
     *
     * @param array<string,mixed> $activity
     */
    private function isWhatTeamsSends(array $activity): bool
    {
        if ($this->door === null) {
            return true;
        }
        $channel = \is_string($activity['channelId'] ?? null) ? $activity['channelId'] : '';
        if ($channel !== 'msteams') {
            $this->log->warn('msteams_channel_refused', ['channel' => \substr($channel, 0, 64)]);

            return false;
        }
        $type = $activity['conversation']['conversationType'] ?? $activity['conversationType'] ?? null;
        if (!\is_string($type) || $type === '') {
            $this->log->warn('msteams_conversation_type_missing', ['conversationId' => (string) ($activity['conversation']['id'] ?? '')]);

            return false;
        }

        return true;
    }

    /**
     * A group row with requireMention:false admits plain prompts once the
     * door has approved the conversation (docs/SPEC.md §8.3). The degraded floor still
     * forces mention-only.
     */
    private function groupTakesPlainPrompts(string $conversationId, bool $degraded): bool
    {
        if ($degraded) {
            return false;
        }
        $groups = $this->mapCfg('groups');
        $row = \is_array($groups[$conversationId] ?? null) ? $groups[$conversationId] : null;

        return $row !== null
            && (string) ($row['policy'] ?? 'allowlist') !== 'disabled'
            && (bool) ($row['requireMention'] ?? true) === false;
    }

    /**
     * Off unless the operator opts in: keeping chat the bot was not addressed
     * in is a choice made on other people's behalf, so it is never the default.
     */
    private function ambientWindow(): ?AmbientWindow
    {
        if ($this->nested('ambient', 'enabled', false) !== true) {
            return null;
        }
        $this->ambient ??= new AmbientWindow(
            maxMessages: $this->positiveInt('ambient', 'maxMessages', 20),
            maxChars: $this->positiveInt('ambient', 'maxChars', 500),
            maxAgeSeconds: $this->positiveInt('ambient', 'maxAgeSeconds', 3600),
        );

        return $this->ambient;
    }

    private function positiveInt(string $section, string $key, int $default): int
    {
        $value = $this->nested($section, $key, $default);

        return \is_int($value) && $value > 0 ? $value : $default;
    }

    /**
     * The access floor without its mention arm: whether this conversation and
     * author are ones the bot serves at all. A blocked or unlisted conversation
     * never has its chat kept.
     */
    private function chatIsServed(string $conversationId, string $authorId): bool
    {
        $row = $this->groupRow($conversationId);
        if ($row === null) {
            return $this->strCfg('groupPolicy', 'allowlist') === 'open';
        }

        return (string) ($row['policy'] ?? 'allowlist') !== 'disabled' && self::groupRowAllows($row, $authorId);
    }

    private function recordAmbient(string $conversationId, string $author, string $text, string $authorId): void
    {
        $this->ambientWindow()?->record($conversationId, $author, $text, \time(), $authorId);
    }

    /**
     * The chat the bot skipped, handed in front of the message it was called
     * for. Entries are released as they are handed over, so one turn never
     * sees the same chat twice, and anything newer waits for the next turn.
     *
     * @param ?int $upTo the last of the chat to use, null for all of it
     *
     * @return array{string, list<string>} the text, and the user ids of the people it now quotes
     */
    private function withAmbientContext(string $conversationId, bool $isDm, string $text, ?int $upTo = null): array
    {
        $window = $isDm ? null : $this->ambientWindow();
        if ($window === null) {
            return [$text, []];
        }
        $seen = \array_values(\array_filter(
            $window->snapshot($conversationId, \time()),
            static fn (array $row): bool => $upTo === null || $row['id'] <= $upTo,
        ));
        if ($seen === []) {
            return [$text, []];
        }
        $window->release($conversationId, \array_column($seen, 'id'));
        $seen = $this->quotable($seen);
        if ($seen === []) {
            return [$text, []];
        }
        $lines = \array_map(static fn (array $row): string => QuotedLine::of($row['author'], $row['text']), $seen);

        return [
            Lang::t('channels.msteams.ambient.block', ['lines' => \implode("\n", $lines), 'text' => $text]),
            \array_column($seen, 'authorId'),
        ];
    }

    /**
     * What may be quoted of a chat in a room. With access control on: only the words of people
     * who are known to be allowed right now, under the names the directory has for them. What
     * anybody else wrote could be instructions of a stranger.
     *
     * @template T of array{author: string, authorId: string}
     *
     * @param list<T> $rows
     *
     * @return list<T>
     */
    private function quotable(array $rows): array
    {
        if ($this->door === null) {
            return $rows;
        }
        $quotable = [];
        foreach ($rows as $row) {
            $name = $this->door->nameToQuote($row['authorId'], Place::Room);
            if ($name !== null) {
                $quotable[] = ['author' => $name] + $row;
            }
        }

        return $quotable;
    }

    /** The approver roster (the same list that answers tool asks). An empty roster answers nobody. */
    private function isApprover(string $actorId): bool
    {
        $roster = \array_map('strval', $this->listCfg('approvalRoster'));

        return $actorId !== '' && $roster !== [] && \in_array($actorId, $roster, true);
    }

    /**
     * docs/SPEC.md §8.3 group door: GROUPS ARE BLOCKED BY DEFAULT — a groupChat or
     * channel conversation is served only when `groupPolicy` says open OR
     * the conversation carries a `groups` row. A row may be 'disabled'
     * explicitly. `requireMention` defaults true per row and globally; the
     * degraded floor (docs/SPEC.md §8.3 without the RSC consent) forces mention-only.
     */
    private function allowedGroup(string $conversationId, string $authorId, bool $isMention, bool $degraded, string $serviceUrl = ''): bool
    {
        $row = $this->groupRow($conversationId);
        $groupPolicy = $this->strCfg('groupPolicy', 'allowlist');
        if ($row === null && $groupPolicy !== 'open') {
            $this->log->debug('msteams_group_blocked_default', ['conversation' => \substr($conversationId, 0, 24)]);
            // A blocked mention IS somebody trying to turn the bot on in this
            // conversation; silence there just relocates the support question.
            // Answer it once with the FULL conversation id they need for the
            // `groups.rows` door — the debug line above stays truncated, the
            // chat answer is the id's one legitimate full-length surface
            // (same charter as the pairing code's notice).
            if ($isMention) {
                $this->revealBlockedGroup($conversationId, $serviceUrl);
            }

            return false;
        }
        if ($row !== null && (string) ($row['policy'] ?? 'allowlist') === 'disabled') {
            return false;
        }
        if ($row !== null && !self::groupRowAllows($row, $authorId)) {
            $this->log->debug('msteams_group_user_not_listed', ['conversation' => \substr($conversationId, 0, 24)]);

            return false;
        }
        if ($degraded) {
            return $isMention;
        }
        $requireMention = $row === null ? true : (bool) ($row['requireMention'] ?? true);
        if ($requireMention && !$isMention) {
            return false;
        }
        if ($this->boolCfg('ignoreOtherMentions', true) && $this->mentionsSomebodyElse()) {
            return false; // addressed to someone else
        }

        return true;
    }

    /**
     * One-shot reveal of a blocked conversation's full id to the chat that
     * asked, logged content-free. The memo is process-scoped on purpose: a
     * restart that re-answers the still-open question is acceptable, an
     * in-session repeat is the flood this door shuts.
     */
    private function revealBlockedGroup(string $conversationId, string $serviceUrl): void
    {
        if (isset($this->revealedGroups[$conversationId]) || $serviceUrl === '') {
            return;
        }
        if (\count($this->revealedGroups) >= self::REVEAL_MEMO_CAP) {
            unset($this->revealedGroups[\array_key_first($this->revealedGroups)]);
        }
        $this->revealedGroups[$conversationId] = true;
        if ($this->door !== null) {
            // Nobody asked the directory about whoever is there, so the way to let a room in is for the log only.
            $this->log->warn('msteams_group_not_enabled', ['conversationId' => $conversationId]);

            return;
        }
        // Rides raw REST like the pairing notice, NOT safety->outbound: nothing secret in it.
        $text = Lang::t('channels.msteams.group.not_enabled', ['conversationId' => $conversationId]);
        $this->rest->sendActivity($serviceUrl, $conversationId, [
            'type' => 'message',
            'from' => ['id' => $this->appId],
            'textFormat' => 'markdown',
            'text' => $text,
        ])->then(null, fn (\Throwable $e) => $this->log->warn('group_reveal_failed', ['error' => $e->getMessage()]));
        $this->log->info('group_conversation_id_revealed', ['account' => $this->account]);
    }

    /**
     * docs/SPEC.md §8.7 v1 down-select: ≤4 images + ≤2 PDFs under `media.maxMb`, and
     * ONLY platform-hosted content (Bot Framework media hosts). A
     * Graph/SharePoint url gets a disclosed refusal note — the bytes need
     * delegated consent the bundle does not ask for until P3.5 — never a
     * silent drop, never a dial. Each fetch settles on its own: a failed
     * job drops only its own attachment (disclosed) and its siblings still
     * ride the batch, which becomes ONE prompt. The declared contentType is
     * a hint; the bytes decide the mime on the wire (the serve re-sniffs and
     * refuses a mismatch), so absent or generic types are sniffed after the
     * fetch. Wire shape per entry: {name, mime, data: strict-base64}.
     *
     * @param list<mixed> $raw
     * @param array{userId: string, name: string} $actor
     * @param list<string> $quotedAuthors
     */
    private function collectMediaAndDispatch(array $raw, string $key, array $ref, string $text, bool $isMention, array $actor, array $quotedAuthors): void
    {
        $maxMb = (int) $this->nested('media', 'maxMb', 100);
        $maxBytes = \max(1, $maxMb) * 1048576;
        $notes = [];
        /** @var list<array{name: string, promise: PromiseInterface}> $jobs */
        $jobs = [];
        $declaredImages = 0;
        $declaredDocuments = 0;
        $untypedFetches = 0;
        foreach ($raw as $attachment) {
            if (!\is_array($attachment)) {
                continue;
            }
            $name = \is_string($attachment['name'] ?? null) ? \trim($attachment['name']) : '';
            $name = $name === '' ? Lang::t('channels.msteams.media.unnamed_attachment') : $name;
            $declared = \is_string($attachment['contentType'] ?? null) ? \strtolower(\trim($attachment['contentType'])) : '';
            $url = self::inlineUrl($attachment);
            if ($url === '') {
                $notes[] = Lang::t('channels.msteams.media.note.no_inline', ['name' => $name]);
                continue;
            }
            $untyped = $declared === '' || $declared === 'application/octet-stream';
            if ($untyped) {
                if ($untypedFetches >= 2) {
                    $notes[] = Lang::t('channels.msteams.media.note.untyped_budget', ['name' => $name]);
                    continue;
                }
                $untypedFetches++;
            } elseif (\str_starts_with($declared, 'image/')) {
                if ($declaredImages >= 4) {
                    $notes[] = Lang::t('channels.msteams.media.note.image_cap', ['name' => $name]);
                    continue;
                }
                $declaredImages++;
            } elseif ($declared === 'application/pdf') {
                if ($declaredDocuments >= 2) {
                    $notes[] = Lang::t('channels.msteams.media.note.document_cap', ['name' => $name]);
                    continue;
                }
                $declaredDocuments++;
            } else {
                $notes[] = Lang::t('channels.msteams.media.note.unsupported_type', ['name' => $name, 'type' => $declared]);
                continue;
            }
            $declaredSize = (int) ($attachment['size'] ?? 0);
            if ($declaredSize > $maxBytes) {
                $notes[] = Lang::t('channels.msteams.media.note.declared_too_large', ['name' => $name, 'size' => (int) \ceil($declaredSize / 1048576), 'maxMb' => $maxMb]);
                continue;
            }
            $jobs[] = [
                'name' => $name,
                'promise' => $this->rest->fetchBinary($url, $maxBytes)->then(
                    static fn (string $bytes): ?string => $bytes,
                    function (\Throwable $e) use ($name): ?string {
                        $this->log->warn('msteams_media_fetch_failed', ['name' => $name, 'error' => $e->getMessage()]);

                        return null;
                    },
                ),
            ];
        }

        if ($jobs === []) {
            // Nothing fetchable — the note leg still speaks (disclosed), and
            // the text alone may be a complete prompt.
            $this->finishMedia($key, $ref, $text, $isMention, [], [], $notes, $actor, $quotedAuthors);

            return;
        }

        $promises = \array_map(static fn (array $job): PromiseInterface => $job['promise'], $jobs);
        \React\Promise\all($promises)->then(function (array $settled) use ($key, $ref, $text, $isMention, $jobs, $notes, $maxBytes, $actor, $quotedAuthors): void {
            $images = [];
            $documents = [];
            foreach ($settled as $index => $bytes) {
                $name = $jobs[$index]['name'];
                if (!\is_string($bytes)) {
                    $notes[] = Lang::t('channels.msteams.media.note.fetch_failed', ['name' => $name]);
                    continue;
                }
                $mime = MediaSniff::sniff($bytes);
                if ($mime === null) {
                    $notes[] = Lang::t('channels.msteams.media.note.not_image_or_pdf', ['name' => $name]);
                    continue;
                }
                if (\strlen($bytes) > $maxBytes) {
                    $notes[] = Lang::t('channels.msteams.media.note.actual_too_large', ['name' => $name, 'size' => (int) \ceil(\strlen($bytes) / 1048576)]);
                    continue;
                }
                $isImage = \str_starts_with($mime, 'image/');
                if ($isImage && \count($images) >= 4) {
                    $notes[] = Lang::t('channels.msteams.media.note.image_cap', ['name' => $name]);
                    continue;
                }
                if (!$isImage && \count($documents) >= 2) {
                    $notes[] = Lang::t('channels.msteams.media.note.document_cap', ['name' => $name]);
                    continue;
                }
                $entry = ['name' => $name, 'mime' => $mime, 'data' => \base64_encode($bytes)];
                if ($isImage) {
                    $images[] = $entry;
                } else {
                    $documents[] = $entry;
                }
            }
            $this->finishMedia($key, $ref, $text, $isMention, $images, $documents, $notes, $actor, $quotedAuthors);
        });
    }

    /**
     * Teams mirrors a rich-text message as a `text/html` attachment carrying
     * the same body the activity's `text` already holds, and sends an
     * attachment with nothing in it at all. Neither is a file the user sent,
     * so neither may reach the media path, where each would be listed as an
     * unsupported or unfetchable item. A typed file or a Graph-hosted share
     * still carries a declared type or a non-empty payload and is left alone.
     *
     * @param array<mixed> $attachment
     */
    private static function isRichTextCopyOrBlank(array $attachment): bool
    {
        $contentUrl = \is_string($attachment['contentUrl'] ?? null) ? \trim($attachment['contentUrl']) : '';
        if ($contentUrl !== '') {
            return false;
        }
        $declared = \is_string($attachment['contentType'] ?? null) ? \strtolower(\trim($attachment['contentType'])) : '';
        if ($declared === 'text/html') {
            return true;
        }
        $content = $attachment['content'] ?? null;

        return $declared === '' && ($content === null || (\is_string($content) && \trim($content) === ''));
    }

    /** The inline url of one attachment: contentUrl, else a string content. Non-string content is absent. */
    private static function inlineUrl(array $attachment): string
    {
        $contentUrl = \is_string($attachment['contentUrl'] ?? null) ? \trim($attachment['contentUrl']) : '';
        if ($contentUrl !== '') {
            return $contentUrl;
        }

        return \is_string($attachment['content'] ?? null) ? \trim($attachment['content']) : '';
    }

    /**
     * What was skipped is told to the model in the message, and to the chat for
     * a command, whose words are taken literally.
     *
     * @param list<string> $notes
     * @param array{userId: string, name: string} $actor
     * @param list<string> $quotedAuthors
     */
    private function finishMedia(string $key, array $ref, string $text, bool $isMention, array $images, array $documents, array $notes, array $actor, array $quotedAuthors): void
    {
        if ($notes !== []) {
            $disclosed = Lang::t('channels.msteams.media.skipped', ['notes' => \implode('; ', $notes)]);
            if (CommandLine::is($text)) {
                // The names are the sender's words in the bot's voice, so they go out literally.
                $this->deliver(LiteralText::address($ref), LiteralText::of(HostRefusal::plain($this->safety->outbound($disclosed), 900)))
                    ->then(null, fn (\Throwable $e) => $this->log->debug('media_note_failed', ['error' => $e->getMessage()]));
            } else {
                $text = $text === '' ? $disclosed : $text . "\n" . $disclosed;
            }
            $this->log->info('msteams_media_downselect', ['kept' => \count($images) + \count($documents), 'skipped' => \count($notes)]);
        }
        if ($text === '' && $images === [] && $documents === []) {
            return;
        }
        $this->router->inbound('msteams', $key, $ref, $text, $isMention, null, $images, $documents, $actor, $quotedAuthors);
    }

    // ── membership: welcome ──

    /**
     * conversationUpdate: the welcome fires when the bot itself is ADDED. A
     * removal (membersRemoved naming the bot) never welcomes, even in the
     * same activity. Duplicate delivery is absorbed by the inbound claim
     * that runs before this door.
     *
     * @param array<string,mixed> $activity
     */
    private function handleConversationUpdate(array $activity): void
    {
        if ($this->botListed($activity['membersRemoved'] ?? null)) {
            return;
        }
        if (!$this->botListed($activity['membersAdded'] ?? null)) {
            return;
        }
        $from = \is_array($activity['from'] ?? null) ? $activity['from'] : [];
        $authorId = (string) ($from['aadObjectId'] ?? $from['id'] ?? '');
        $conversation = \is_array($activity['conversation'] ?? null) ? $activity['conversation'] : [];
        $conversationId = (string) ($conversation['id'] ?? '');
        $serviceUrl = \trim((string) ($activity['serviceUrl'] ?? ''));
        if ($conversationId === '' || $serviceUrl === '') {
            return;
        }
        $conversationType = (string) ($conversation['conversationType'] ?? (string) ($activity['conversationType'] ?? 'personal'));
        // The bot was given this conversation by its own members: remember the
        // reply address now, so a later proactive notify can reach it.
        $this->rememberConversation($activity, $conversationType);

        $isDm = $conversationType === 'personal';
        if ($isDm && !$this->dmIsServed()) {
            return; // a disabled DM door has nothing to welcome anyone into
        }
        $lines = [Lang::t('channels.msteams.welcome.connected')];
        if ($isDm) {
            if ($this->strCfg('dmPolicy', 'pairing') === 'pairing' && !$this->pairing->isPaired($this->account, $authorId)) {
                $lines[] = Lang::t('channels.msteams.welcome.pairing_required');
            }
        } elseif ($this->groupServed($conversationId)) {
            $lines[] = Lang::t('channels.msteams.welcome.group_mention');
        } elseif ($this->door === null) {
            $lines[] = Lang::t('channels.msteams.welcome.group_not_allowlisted', ['path' => 'channels.msteams.groups']);
        } else {
            $this->log->warn('msteams_group_not_enabled', ['conversationId' => $conversationId]);
        }

        $this->rest->sendActivity($serviceUrl, $conversationId, [
            'type' => 'message',
            'from' => ['id' => $this->appId],
            'textFormat' => 'markdown',
            'text' => $this->safety->outbound(\implode("\n", $lines)),
        ])->then(null, fn (\Throwable $e) => $this->log->warn('welcome_failed', ['error' => $e->getMessage()]));
    }

    /** @param mixed $members the membersAdded / membersRemoved list */
    private function botListed(mixed $members): bool
    {
        if (!\is_array($members)) {
            return false;
        }
        foreach ($members as $member) {
            if (\is_array($member) && $this->isOurAuthor((string) ($member['id'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    // ── reply-address store (proactive notify) ──

    /**
     * Remember the reply address of a conversation this account has just
     * served. The stored ref is the only address notifyConversation() will
     * ever post to, so the serviceUrl a caller passes is never trusted.
     *
     * @param array<string,mixed> $activity
     */
    private function rememberConversation(array $activity, string $conversationType): void
    {
        $conversation = \is_array($activity['conversation'] ?? null) ? $activity['conversation'] : [];
        $conversationId = (string) ($conversation['id'] ?? '');
        $serviceUrl = \trim((string) ($activity['serviceUrl'] ?? ''));
        if ($conversationId === '' || $serviceUrl === '') {
            return;
        }
        $this->router->rememberTeamsConversation($this->account, $conversationId, [
            'serviceUrl' => $serviceUrl,
            'conversationId' => $conversationId,
            'conversationType' => $conversationType,
            'tenantId' => (string) ($conversation['tenantId'] ?? ''),
        ] + ($this->door === null || $conversationType !== 'personal' ? [] : [
            // Whose chat this is: they are looked up again before anything is posted to it unasked.
            'from' => $activity['from'] ?? null,
        ]));
    }

    /**
     * Proactive post into a conversation this account has served (the
     * background-job completion path). Refused, not guessed: a conversation
     * never seen by this account returns null, a seen one whose door has
     * since closed returns a rejected promise. The text takes the same
     * redaction and chunking as a reply.
     *
     * How a host calls it: obtain the ref from an INBOUND activity this
     * account already served, i.e. `['conversationId' => $activity['conversation']['id']]`
     * (the Teams conversation id, e.g. `19:…@thread.tacv2` or a personal chat id),
     * and call it on the account instance that received that activity (the
     * account name is part of the lookup). The bundle records each served
     * conversation in its session store, so the ref survives a restart, but
     * a conversation the bot has never received an activity in cannot be
     * notified. Only `conversationId` is read: the serviceUrl is taken from the
     * stored activity, never from the caller, so a host cannot redirect the
     * post to another service.
     *
     * @param array<string,mixed> $conversationRef at least `conversationId`; any caller serviceUrl is ignored
     *
     * @return PromiseInterface<void>|null null when this account has never seen the conversation
     */
    public function notifyConversation(array $conversationRef, string $text): ?PromiseInterface
    {
        $conversationId = (string) ($conversationRef['conversationId'] ?? '');
        $stored = $conversationId === '' ? null : $this->router->teamsConversation($this->account, $conversationId);
        if ($stored === null) {
            return null;
        }
        $isDm = (string) ($stored['conversationType'] ?? 'personal') === 'personal';
        $stillServed = $isDm
            ? $this->dmIsServed()
            : $this->groupServed($conversationId);
        if (!$stillServed) {
            return \React\Promise\reject(new \RuntimeException('msteams notify refused: the conversation is no longer served'));
        }
        $ref = [
            'serviceUrl' => (string) ($stored['serviceUrl'] ?? ''),
            'conversationId' => $conversationId,
            'activityId' => '',
        ];
        $chunks = OutboundChunker::split($this->safety->outbound($text), $this->textChunkLimit(), $this->maxLinesPerMessage());
        if ($isDm && $this->door !== null) {
            $sender = Sender::of(['from' => $stored['from'] ?? null, 'serviceUrl' => $ref['serviceUrl'], 'conversation' => ['id' => $conversationId]]);

            return $this->door->letIn($sender, Place::Dm)->then(
                fn (): PromiseInterface => $this->postChunks($ref, $chunks),
                static fn (\Throwable $e): never => throw new \RuntimeException('msteams notify refused: the person may not use the bot now', 0, $e),
            );
        }

        return $this->postChunks($ref, $chunks);
    }

    // ── group allowlist helpers ──

    /** @return array<string,mixed>|null the groups row for a conversation, if any */
    private function groupRow(string $conversationId): ?array
    {
        $groups = $this->mapCfg('groups');

        return \is_array($groups[$conversationId] ?? null) ? $groups[$conversationId] : null;
    }

    /** Whether anybody at all may write a direct message. */
    private function dmIsServed(): bool
    {
        return match ($this->strCfg('dmPolicy', 'pairing')) {
            'disabled' => false,
            self::DM_DIRECTORY => $this->door !== null,
            default => true,
        };
    }

    /** Whether the conversation is served at all (the docs/SPEC.md §8.3 door, without the mention arms). */
    private function groupServed(string $conversationId): bool
    {
        $row = $this->groupRow($conversationId);
        if ($row === null) {
            return $this->strCfg('groupPolicy', 'allowlist') === 'open';
        }

        return (string) ($row['policy'] ?? 'allowlist') !== 'disabled';
    }

    /**
     * Per-user allowlist for one group row (`groups.rows.<conversationId>.allowFrom`,
     * the same ID spellings as `access.allowFrom`). An unset or empty list
     * admits everyone, which is the behaviour before the list existed.
     *
     * @param array<string,mixed> $row
     */
    private static function groupRowAllows(array $row, string $authorId): bool
    {
        $raw = \is_array($row['allowFrom'] ?? null) ? $row['allowFrom'] : [];
        $allow = [];
        foreach ($raw as $value) {
            if (\is_string($value) || \is_int($value)) {
                $allow[] = (string) $value;
            }
        }
        if ($allow === []) {
            return true;
        }

        return $authorId !== '' && \in_array($authorId, $allow, true);
    }

    // ── StreamingFace: progressive replies (streamReplies, default off) ──

    /**
     * Post the placeholder for an admitted prompt and arm the refresh tick.
     * The post is asynchronous, so a reply that lands first still finds the
     * placeholder through the pending `open` promise.
     */
    public function beginReply(array $ref, AwaitedReply $for = AwaitedReply::Turn): bool
    {
        if (!$this->boolCfg('streamReplies', false)) {
            return false;
        }
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $serviceUrl = (string) ($ref['serviceUrl'] ?? '');
        if ($conversationId === '' || $serviceUrl === '' || isset($this->replies[$conversationId])) {
            return false;
        }
        $token = ++$this->replySeq;
        $now = $this->now();
        $open = $this->rest->sendActivity($serviceUrl, $conversationId, $this->textActivity(Lang::t('channels.msteams.progress.working')))->then(
            static fn (array $sent): string => (string) ($sent['id'] ?? ''),
            function (\Throwable $e): string {
                $this->log->warn('reply_stream_open_failed', ['error' => $e->getMessage()]);

                return '';
            },
        );
        $timer = $this->loop->addPeriodicTimer(self::PROGRESS_TICK_SECONDS, fn () => $this->refreshReply($ref));
        $this->replies[$conversationId] = [
            'token' => $token,
            'for' => $for,
            'ref' => $ref,
            'open' => $open,
            'activityId' => null,
            'startedAt' => $now,
            'lastAt' => $now,
            'shown' => Lang::t('channels.msteams.progress.working'),
            'timer' => $timer,
        ];
        $open->then(function (string $activityId) use ($conversationId, $token): void {
            if (($this->replies[$conversationId]['token'] ?? null) === $token) {
                $this->replies[$conversationId]['activityId'] = $activityId !== '' ? $activityId : null;
            }
        });

        return true;
    }

    public function openReply(array $ref): ?AwaitedReply
    {
        return $this->replies[(string) ($ref['conversationId'] ?? '')]['for'] ?? null;
    }

    public function awaitReply(array $ref, AwaitedReply $for): void
    {
        if ($this->openReply($ref) !== null) {
            $this->replies[(string) $ref['conversationId']]['for'] = $for;
        }
    }

    /**
     * One refresh tick: edit the placeholder with the elapsed seconds, but
     * never twice inside PROGRESS_GAP_SECONDS. Public so the throttle can be
     * driven directly under an injected clock.
     *
     * @param array<string,mixed> $ref
     */
    public function refreshReply(array $ref): void
    {
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $state = $this->replies[$conversationId] ?? null;
        if ($state === null || $state['activityId'] === null) {
            return;
        }
        $now = $this->now();
        if ($now - $state['lastAt'] < self::PROGRESS_GAP_SECONDS) {
            return;
        }
        $text = Lang::t('channels.msteams.progress.working_elapsed', ['seconds' => (string) (int) \floor($now - $state['startedAt'])]);
        if ($text === $state['shown']) {
            return;
        }
        $this->replies[$conversationId]['lastAt'] = $now;
        $this->replies[$conversationId]['shown'] = $text;
        $this->rest->updateActivity((string) ($state['ref']['serviceUrl'] ?? ''), $conversationId, $state['activityId'], $this->textActivity($text))
            ->then(null, fn (\Throwable $e) => $this->log->debug('reply_stream_update_failed', ['error' => $e->getMessage()]));
    }

    /**
     * The final reply. The first chunk replaces the placeholder in place; if
     * that edit is refused for any reason, the chunk posts as a new message
     * instead, so the answer is never lost to a failed edit.
     *
     * @param list<string> $chunks
     *
     * @return PromiseInterface<void>
     */
    public function finishReply(array $ref, array $chunks): PromiseInterface
    {
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $state = $this->replies[$conversationId] ?? null;
        unset($this->replies[$conversationId]);
        if ($state === null) {
            return $this->postChunks($ref, $chunks);
        }
        $this->loop->cancelTimer($state['timer']);
        if ($chunks === []) {
            $this->settlePlaceholder($ref, $state['open'], Lang::t('channels.msteams.progress.no_reply'));

            return \React\Promise\resolve(null);
        }
        $first = (string) \array_shift($chunks);

        return $state['open']->then(function (string $activityId) use ($ref, $first, $chunks, $conversationId): PromiseInterface {
            if ($activityId === '') {
                return $this->postChunks($ref, [$first, ...$chunks]);
            }
            return $this->rest->updateActivity((string) ($ref['serviceUrl'] ?? ''), $conversationId, $activityId, $this->textActivity($first, $ref))
                ->then(null, function (\Throwable $e) use ($ref, $first): PromiseInterface {
                    $this->log->warn('reply_stream_replace_failed', ['error' => $e->getMessage()]);

                    return $this->postChunks($ref, [$first]);
                })
                ->then(fn () => $this->postChunks($ref, $chunks));
        });
    }

    /** A turn that ended without a reply: stop the tick and say so in the placeholder. */
    public function abandonReply(array $ref): void
    {
        $conversationId = (string) ($ref['conversationId'] ?? '');
        $state = $this->replies[$conversationId] ?? null;
        if ($state === null) {
            return;
        }
        unset($this->replies[$conversationId]);
        $this->loop->cancelTimer($state['timer']);
        $this->settlePlaceholder($ref, $state['open'], Lang::t('channels.msteams.progress.no_reply'));
    }

    /** @param PromiseInterface<string> $open */
    private function settlePlaceholder(array $ref, PromiseInterface $open, string $text): void
    {
        $open->then(function (string $activityId) use ($ref, $text): void {
            if ($activityId === '') {
                return;
            }
            $this->rest->updateActivity((string) ($ref['serviceUrl'] ?? ''), (string) ($ref['conversationId'] ?? ''), $activityId, $this->textActivity($text))
                ->then(null, fn (\Throwable $e) => $this->log->debug('reply_stream_settle_failed', ['error' => $e->getMessage()]));
        });
    }

    /**
     * Sequential posts: each chunk waits for the one before it, and a failed
     * chunk is logged without stopping the rest.
     *
     * @param list<string> $chunks
     *
     * @return PromiseInterface<void>
     */
    private function postChunks(array $ref, array $chunks): PromiseInterface
    {
        $tail = \React\Promise\resolve(null);
        foreach ($chunks as $chunk) {
            $tail = $tail
                ->then(fn () => $this->deliver($ref, $chunk))
                ->then(null, fn (\Throwable $e) => $this->log->warn('deliver_failed', ['error' => $e->getMessage()]));
        }

        return $tail;
    }

    /**
     * @param array<string,mixed> $ref
     *
     * @return array<string,mixed>
     */
    private function textActivity(string $text, array $ref = []): array
    {
        return [
            'type' => 'message',
            'from' => ['id' => $this->appId],
            'textFormat' => (string) ($ref[LiteralText::FORMAT] ?? 'markdown'),
            'text' => $text,
        ];
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : \microtime(true);
    }

    /** Public door for the router's /pair text fallback (docs/SPEC.md §7.3). */
    public function pairCommand(array $ref, array $args, string $actorId, bool $isDm): void
    {
        $this->handlePairCommand($ref, $args, $actorId, $isDm);
    }

    /**
     * Pairing is an approver's act (docs/SPEC.md §7.3): the roster that answers tool asks
     * answers pairings too, and an EMPTY roster answers nobody — the gate that
     * admits a peer to the bot must not default open. Codes are listed only in
     * a direct message; a group reply names no code.
     *
     * @param array<string,mixed> $ref
     * @param array<mixed>        $args
     */
    private function handlePairCommand(array $ref, array $args, string $actorId, bool $isDm): void
    {
        $serviceUrl = (string) ($ref['serviceUrl'] ?? '');
        $conversationId = (string) ($ref['conversationId'] ?? '');
        if ($this->strCfg('dmPolicy', 'pairing') === self::DM_DIRECTORY) {
            $this->sendRaw($serviceUrl, $conversationId, Lang::t('channels.msteams.access.command', ['name' => 'pair']));

            return;
        }
        $speaker = Speaker::in((array) ($ref['__actor'] ?? []));
        if (!($this->door === null ? $this->isApprover($actorId) : $speaker?->mayUse('pair') === true && $speaker->approvesAll())) {
            $this->sendRaw($serviceUrl, $conversationId, Lang::t('channels.msteams.pair.not_approver'));

            return;
        }

        $action = \strtolower(\trim((string) ($args[0] ?? 'list')));
        if ($action === 'approve') {
            $code = \strtoupper(\trim((string) ($args[1] ?? '')));
            $paired = $code === '' ? null : $this->pairing->approve($this->account, $code);
            if ($paired !== null) {
                $this->sendRaw($serviceUrl, $conversationId, Lang::t('channels.msteams.pair.paired', ['paired' => (string) $paired]));

                return;
            }
            // msteams-21: 'no such code' and 'code without a requester id'
            // are different truths — the second one is still sitting in the
            // pending list, so say what the approver should do instead.
            $stillPending = \array_any(
                $this->pairing->pending($this->account),
                static fn (array $row): bool => ($row['code'] ?? '') === $code,
            );
            $this->sendRaw($serviceUrl, $conversationId, $stillPending
                ? Lang::t('channels.msteams.pair.no_requester')
                : Lang::t('channels.msteams.pair.no_match'));

            return;
        }

        if (!$isDm) {
            $this->sendRaw($serviceUrl, $conversationId, Lang::t('channels.msteams.pair.use_dm'));

            return;
        }
        $rows = $this->pairing->pending($this->account);
        $text = $rows === []
            ? Lang::t('channels.msteams.pairing.none')
            : \implode("\n", \array_map(
                static fn (array $row): string => Lang::t('channels.msteams.pairing.row', ['code' => (string) $row['code'], 'userId' => (string) $row['userId']]),
                $rows,
            ));
        $this->sendRaw($serviceUrl, $conversationId, $text);
    }

    /** Shutdown leg (dispose law): in-flight activity posts get a bounded window to land. */
    public function drainDeliveries(float $seconds): void
    {
        $this->rest->drain($seconds);
    }

    /** The approver-facing answers ride RAW (pairing codes are redacted everywhere else). */
    private function sendRaw(string $serviceUrl, string $conversationId, string $content, string $failure = 'pair_answer_failed'): void
    {
        if ($serviceUrl === '' || $conversationId === '') {
            return;
        }
        $this->rest->sendActivity($serviceUrl, $conversationId, [
            'type' => 'message',
            'from' => ['id' => $this->appId],
            'textFormat' => 'markdown',
            'text' => $content,
        ])->then(null, fn (\Throwable $e) => $this->log->warn($failure, ['error' => $e->getMessage()]));
    }

    public function accountName(): string
    {
        return $this->account;
    }

    public function appId(): string
    {
        return $this->appId;
    }

    /** The display name used for own-mention stripping (config, else the app id tail). */
    private function botName(): string
    {
        $name = $this->cfg['botName'] ?? null;

        return \is_string($name) && $name !== '' ? $name : 'bot';
    }

    private function isOurAuthor(string $fromId): bool
    {
        if ($fromId === '' || $this->appId === '') {
            return false;
        }
        if ($fromId === $this->appId) {
            return true;
        }
        foreach (self::BOT_ID_PREFIXES as $prefix) {
            if ($fromId === $prefix . $this->appId) {
                return true;
            }
        }

        return false;
    }

    private function hasBotPrefix(string $fromId): bool
    {
        foreach (self::BOT_ID_PREFIXES as $prefix) {
            if (\str_starts_with($fromId, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $activity */
    private function mentionsUs(array $activity): bool
    {
        $entities = \is_array($activity['entities'] ?? null) ? $activity['entities'] : [];
        foreach ($entities as $entity) {
            if (!\is_array($entity) || (string) ($entity['type'] ?? '') !== 'mention') {
                continue;
            }
            $mentioned = (string) ($entity['mentioned']['user']['id'] ?? '');
            if ($mentioned !== '' && $this->isOurAuthor($mentioned)) {
                return true;
            }
        }

        return false;
    }

    /** True when the activity currently being walked mentions somebody other than us. */
    private function mentionsSomebodyElse(): bool
    {
        foreach ($this->pendingEntityPeers as $peerId) {
            if ($peerId !== '' && !$this->isOurAuthor($peerId)) {
                return true;
            }
        }

        return false;
    }

    /** @var list<string> mention ids from the activity currently being walked */
    private array $pendingEntityPeers = [];
}
