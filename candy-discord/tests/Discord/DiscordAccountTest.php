<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Discord;

use CandyCode\Bundles\Discord\Tests\Fixture\FakeServe;
use CandyCode\Bundles\Discord\Tests\Support\FileCredentialWriter;
use CandyCode\Bundles\Discord\Bridge\ConversationRouter;
use CandyCode\Bundles\Discord\Lang;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;
use SugarCraft\Plugins\Host\AskExpiry;
use CandyCode\Bundles\Discord\Discord\Buttons;
use CandyCode\Bundles\Discord\Discord\DiscordAccount;
use CandyCode\Bundles\Discord\Discord\Gateway;
use CandyCode\Bundles\Discord\Discord\Rest;
use CandyCode\Bundles\Discord\Support\CredentialStore;
use CandyCode\Bundles\Discord\Support\Keys;
use CandyCode\Bundles\Discord\Support\LiteralText;
use CandyCode\Bundles\Discord\Support\Log;
use CandyCode\Bundles\Discord\Support\PairingCodes;
use CandyCode\Bundles\Discord\Tests\Support\Settle;
use CandyCode\Bundles\Discord\Support\SessionMap;
use CandyCode\Bundles\Discord\Support\TextSafety;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeDiscordApi;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeMediaCdn;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/**
 * The account face driven through its private intake with fixture
 * messages (§7.1/§7.3/§7.4/§7.7/§7.8/§7.9/§7.10 surfaces): pairing
 * gates before anything reaches the router, silent drops for bots,
 * webhooks and unallowed guilds, outbound payload shape, approval
 * components, the thread probe, and the /pair text surface. The REST
 * leg rides a real Rest client pointed at a loopback fake; the serve
 * bridge is a placeholder that was never dialled — anything that
 * reaches it fails loudly through the face, which is itself the pin
 * that the gate opened.
 */
final class DiscordAccountTest extends TestCase
{
    private LoopInterface $loop;
    private FakeDiscordApi $api;
    private DiscordAccount $face;
    private ?Gateway $faceGateway = null;
    private ?Log $faceLog = null;
    private TextSafety $faceSafety;
    private CredentialStore $store;
    private PairingCodes $pairing;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->loop = Loop::get();
        $this->tempDir = \sys_get_temp_dir() . '/p2-account-' . \getmypid() . '-' . \uniqid('', true);
        \mkdir($this->tempDir, 0o700, true);
        $this->api = new FakeDiscordApi($this->loop);
        $this->api->listen();
        $this->store = new CredentialStore($this->tempDir . '/channels.json', new FileCredentialWriter($this->tempDir . '/channels.json'));
        $this->pairing = new PairingCodes($this->store, new TextSafety());
    }

    protected function tearDown(): void
    {
        $this->face?->cancelAllTimers();
        $this->faceGateway = null;
        $this->faceLog = null;
        $this->api->stop();
        @\unlink($this->tempDir . '/sessions.db');
        @\rmdir($this->tempDir);
    }

    public function testAnUnpairedDmGetsItsCodeAndNothingReachesTheRouter(): void
    {
        $this->buildFace(['dmPolicy' => 'pairing']);
        $this->intake(self::dmMessage('u1', 'hello there'));
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call);
        self::assertStringContainsString('Pairing required.', (string) $call['body']['content']);
        self::assertSame(1, \preg_match('#\b[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}\b#', (string) $call['body']['content']));
        self::assertCount(1, $this->pairing->pending('default'));
    }

    public function testAPairedPeerPassesTheGateAndHitsTheServeWall(): void
    {
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['dmPolicy' => 'pairing']);
        $this->intake(self::dmMessage('u1', 'hello there'));
        $this->settled(1500, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call);
        self::assertStringContainsString('Could not open a session', (string) $call['body']['content']);
    }

    public function testBotsWebhooksAndUnlistedGuildsAreDroppedSilently(): void
    {
        $this->store->writeDiscordPairing('default', [], ['u1', 'bot2']);
        $this->buildFace(['dmPolicy' => 'pairing']);
        $bot = self::dmMessage('bot2', 'beep');
        $bot['author']['bot'] = true;
        $this->intake($bot);
        $hook = self::dmMessage('u1', 'integration noise');
        $hook['webhook_id'] = 'wh-1';
        $this->intake($hook);
        $this->intake(self::dmMessage('u1', 'hello') + ['guild_id' => 'g9']);
        $this->settle();
        self::assertSame([], $this->api->calls);
    }

    /**
     * §7.4 + owner ruling D-2(a): a real JSON boolean true admits bots exactly
     * like the documented 'true' string — both spellings carry the bot past the
     * floor to the serve wall (dmPolicy 'open' isolates the floor from pairing).
     */
    public function testEveryTrueSpellingOfAllowBotsAdmitsBotsToTheWall(): void
    {
        foreach ([true, 'true'] as $spelling) {
            $this->buildFace(['allowBots' => $spelling, 'dmPolicy' => 'open']);
            $before = \count($this->api->calls);
            $bot = self::dmMessage('bot2', 'beep');
            $bot['author']['bot'] = true;
            $this->intake($bot);
            $this->settled(1500, fn(): bool => \count($this->api->calls) > $before);
            $call = $this->api->lastCallFor('/messages');
            self::assertNotNull($call, 'a bot must reach the wall under ' . \var_export($spelling, true));
            self::assertStringContainsString('Could not open a session', (string) $call['body']['content']);
        }
    }

    /**
     * 'false' — in either spelling — refuses bots even when addressed;
     * junk strings stay inert (they match no arm of the floor, fail-closed).
     */
    public function testRefusingAndJunkSpellingsKeepBotsSilentEvenWhenAddressed(): void
    {
        foreach ([false, 'false', 'junk'] as $spelling) {
            $this->buildFace(['allowBots' => $spelling, 'dmPolicy' => 'open']);
            $bot = self::dmMessage('bot2', 'beep');
            $bot['author']['bot'] = true;
            $bot['mentions'] = [['id' => 'bot-9']];
            $bot['content'] = '<@bot-9> beep';
            $this->intake($bot);
            $this->settle();
            self::assertSame([], $this->api->calls, 'no bot may pass under ' . \var_export($spelling, true));
        }
    }

    /**
     * 'mentions' (the default) admits only an addressed bot — an unaddressed
     * one is dropped silently, the same shape the default already kept.
     */
    public function testTheMentionsSpellingAdmitsOnlyAddressedBots(): void
    {
        $this->buildFace(['allowBots' => 'mentions', 'dmPolicy' => 'open']);
        $quiet = self::dmMessage('bot2', 'beep');
        $quiet['author']['bot'] = true;
        $this->intake($quiet);
        $this->settle();
        self::assertSame([], $this->api->calls, 'an unaddressed bot stays dropped under mentions');

        $addressed = self::dmMessage('bot2', 'hello');
        $addressed['author']['bot'] = true;
        $addressed['mentions'] = [['id' => 'bot-9']];
        $this->intake($addressed);
        $this->settled(1500, fn(): bool => \count($this->api->calls) >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call, 'an addressed bot must reach the wall under mentions');
        self::assertStringContainsString('Could not open a session', (string) $call['body']['content']);
    }

    public function testAGuildChannelNeedsItsOwnMention(): void
    {
        $this->buildFace([
            'groupPolicy' => 'allowlist',
            'guilds' => ['g1' => ['policy' => 'open', 'allowChannels' => ['c9']]],
        ]);
        $this->intake(['id' => 'm2', 'channel_id' => 'c9', 'guild_id' => 'g1',
            'author' => ['id' => 'u1'], 'content' => 'unmentioned', 'mentions' => []]);
        $this->settle();
        self::assertSame([], $this->api->calls);
        $this->intake(['id' => 'm3', 'channel_id' => 'c9', 'guild_id' => 'g1',
            'author' => ['id' => 'u1'], 'content' => '<@bot-9> hello', 'mentions' => [['id' => 'bot-9']]]);
        $this->settled(1500, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call);
        self::assertStringContainsString('Could not open a session', (string) $call['body']['content']);
    }

    public function testOutboundCarriesReplyReferenceMuteAndEmbedSuppression(): void
    {
        $this->buildFace(['suppressEmbeds' => true]);
        $this->face->deliver(['channelId' => 'c1', 'messageId' => 'm1'], 'hi');
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call);
        self::assertSame('hi', $call['body']['content']);
        self::assertSame([], $call['body']['allowed_mentions']['parse']);
        self::assertSame(4, (int) $call['body']['flags'] & 4);
        self::assertSame(['message_id' => 'm1', 'fail_if_not_exists' => false], $call['body']['message_reference']);
        $this->face->deliver(['channelId' => 'c1', 'messageId' => ''], 'again');
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 2);
        $second = $this->api->lastCallFor('/messages');
        self::assertArrayNotHasKey('message_reference', $second['body']);
    }

    public function testTheApprovalPayloadIsComponentsV2WithVerdictIds(): void
    {
        $this->buildFace(['approvalRoster' => ['boss'], 'approvals' => ['ttlMinutes' => 30]]);
        $this->presentApproval(['askId' => 'ask_1', 'tool' => 'Bash', 'arguments' => ['cmd' => 'ls'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'ls *']]);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call);
        self::assertSame(17, (int) $call['body']['components'][0]['type']);
        self::assertNotSame(0, (int) $call['body']['flags'] & Buttons::FLAG_COMPONENTS_V2);
        $ids = [];
        foreach ($call['body']['components'][0]['components'] as $inner) {
            foreach (($inner['components'] ?? []) as $button) {
                $ids[] = $button['custom_id'];
            }
        }
        self::assertSame(['ap:ask_1:once', 'ap:ask_1:always', 'ap:ask_1:deny'], $ids);
        $this->face->retireApproval('ask_1', 'Resolved.');
        $this->settled(1000, fn(): bool => $this->api->callsTo('/channels/c1/messages/msg_out') >= 1);
        $patch = $this->api->lastCallFor('/channels/c1/messages/msg_out');
        self::assertNotNull($patch);
        self::assertSame('PATCH', $patch['method']);
        self::assertSame([['type' => 10, 'content' => 'Resolved.']], $patch['body']['components']);
        self::assertArrayNotHasKey('content', $patch['body'], 'a message with the components flag has none');
    }

    public function testTheApprovalCardRidesTheRedactionChoke(): void
    {
        $this->buildFace(['approvalRoster' => ['boss']]);
        $this->faceSafety->addSecret('s3cr3t-token');
        $this->presentApproval([
            'askId' => 'ask_r',
            'tool' => 'Bash s3cr3t-token',
            'reason' => 'reading with s3cr3t-token',
            'arguments' => ['cmd' => 'ls -la /home/s3cr3t-token'],
        ]);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $call = $this->api->lastCallFor('/messages');
        self::assertNotNull($call);
        $wire = (string) \json_encode($call['body']);
        self::assertStringNotContainsString('s3cr3t-token', $wire, 'the card must leave the secret redacted');
        self::assertStringContainsString('[redacted]', $wire);
    }

    public function testATtlBeyondTheCoreCeilingArmsTheCeilingAndLogsLoudly(): void
    {
        $lines = [];
        $this->buildFace(['approvals' => ['ttlMinutes' => 120]], new Log(
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $this->presentApproval(['askId' => 'ask_clamp', 'tool' => 'Bash', 'arguments' => []]);
        $this->settled(1000, fn(): bool => $this->approvalArmed('ask_clamp'));
        self::assertSame((float) AskExpiry::ASK_EXPIRY_SECONDS, $this->armedApprovalInterval('ask_clamp'),
            'the card window must never outlive the core expiry that governs the answer');
        $clamps = \array_values(\array_filter($lines,
            static fn (string $line): bool => \str_contains($line, '"event":"approval_ttl_clamped"')));
        self::assertCount(1, $clamps, 'a clamped posture is announced exactly once');
        self::assertStringContainsString('"configuredMinutes":120', $clamps[0]);
        self::assertStringContainsString('"armedSeconds":' . AskExpiry::ASK_EXPIRY_SECONDS, $clamps[0]);
        self::assertNull($this->api->lastCallFor('/channels/c1/messages/msg_out'),
            'clamping arms a shorter clock, it does not retire the card early');
    }

    public function testTheDefaultTtlArmsTheCoreWindowQuietly(): void
    {
        $lines = [];
        $this->buildFace([], new Log(
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $this->presentApproval(['askId' => 'ask_default', 'tool' => 'Bash', 'arguments' => []]);
        $this->settled(1000, fn(): bool => $this->approvalArmed('ask_default'));
        self::assertSame((float) AskExpiry::ASK_EXPIRY_SECONDS, $this->armedApprovalInterval('ask_default'));
        self::assertSame([], \array_filter($lines,
            static fn (string $line): bool => \str_contains($line, 'approval_ttl_clamped')),
            'a co-TTL default needs no announcement');
    }

    public function testTheSixtySecondFloorStillBindsBelowTheCeiling(): void
    {
        $lines = [];
        $this->buildFace(['approvals' => ['ttlMinutes' => 1]], new Log(
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $this->presentApproval(['askId' => 'ask_floor', 'tool' => 'Bash', 'arguments' => []]);
        $this->settled(1000, fn(): bool => $this->approvalArmed('ask_floor'));
        self::assertSame(60.0, $this->armedApprovalInterval('ask_floor'));
        self::assertSame([], \array_filter($lines,
            static fn (string $line): bool => \str_contains($line, 'approval_ttl_clamped')));
    }

    /**
     * The interval the ask's retirement timer was armed with — the clock
     * law is pinned at arm time, no waiting on wall clock.
     */
    /** Is the expiry timer for this ask armed yet? (await predicate) */
    private function approvalArmed(string $askId): bool
    {
        $timers = new \ReflectionProperty(DiscordAccount::class, 'approvalTimers');
        $timers->setAccessible(true);

        return ($timers->getValue($this->face)[$askId] ?? null) !== null;
    }

    private function armedApprovalInterval(string $askId): float
    {
        $timers = new \ReflectionProperty(DiscordAccount::class, 'approvalTimers');
        $timers->setAccessible(true);
        $timer = $timers->getValue($this->face)[$askId] ?? null;
        self::assertInstanceOf(TimerInterface::class, $timer);

        return $timer->getInterval();
    }

    public function testAnArchivedThreadReleasesItsBinding(): void
    {
        // (042) archive is the terminal release arm: the sidecar must not
        // keep an archived thread's binding claimable forever.
        $this->buildFace([]);
        $map = new SessionMap($this->tempDir . '/sessions.db');
        $map->bind(Keys::channelKey('discord', 'default', 'th1'), 'sess-th');
        self::assertSame(['discord:default:th1'], $map->bindingsOfSession('sess-th'));
        $this->face->archiveThread('th1');
        $this->settled(1000, static fn (): bool => $map->bindingsOfSession('sess-th') === []);
        self::assertSame([], $map->bindingsOfSession('sess-th'), 'the archived thread released its binding');
    }

    public function testTheExpiryNoticeOnlyAdvertisesTheAnswerWhenTheAskMayStillLive(): void
    {
        // (014) at the core ceiling (default 30 min clamps to 1800 s) the
        // ask is dead the moment the card retires — no hint, no lie.
        $this->buildFace(['approvals' => ['ttlMinutes' => 30]]);
        $atCeiling = $this->face->approvalExpiryNotice();
        self::assertStringContainsString('expired', $atCeiling);
        self::assertStringNotContainsString('/approve', $atCeiling, 'the dead-ask arm carries no answer promise');

        // A short window retires the card while the core ask lives on:
        // the canonical explicit-verdict instruction is honest copy.
        $this->buildFace(['approvals' => ['ttlMinutes' => 5]], policy: ['approvals' => ['approvers' => ['boss']]]);
        $early = $this->face->approvalExpiryNotice();
        self::assertStringContainsString('/approve <askId> <once|always|deny>', $early, 'the early arm keeps the canonical hint');
    }

    public function testTheThreadProbeArchivesOnlyRealThreads(): void
    {
        $this->buildFace([]);
        $seen = new \ReflectionProperty(DiscordAccount::class, 'threadSeen');
        $seen->setAccessible(true);
        $seen->setValue($this->face, ['th1' => \time() - 99999, 'c9' => \time() - 99999]);
        self::assertSame(['th1', 'c9'], $this->face->idleThreads(\time()));
        $this->face->archiveThread('th1');
        $this->settled(1000, fn(): bool => $this->api->callsTo('/channels/th1') >= 2);
        $patch = $this->api->lastCallFor('/channels/th1');
        self::assertNotNull($patch);
        self::assertSame('PATCH', $patch['method']);
        self::assertTrue($patch['body']['archived']);
        $this->face->archiveThread('c9');
        $this->settle();
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'PATCH') {
                self::assertStringNotContainsString('/channels/c9', $call['path']);
            }
        }
        self::assertSame([], $this->face->idleThreads(\time()));
    }

    public function testPairGrantAndListSpeakThroughTheChannelSurface(): void
    {
        $this->buildFace(['dmPolicy' => 'pairing', 'approvalRoster' => ['boss']]);
        $mint = $this->pairing->request('default', 'u2');
        $code = (string) $mint['code'];
        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['grant', $code], 'boss', true);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $said = (string) $this->api->lastCallFor('/messages')['body']['content'];
        self::assertStringContainsString('Paired u2.', $said);
        self::assertStringNotContainsString('deprecated', $said, 'the canonical spelling carries no notice');
        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['list'], 'boss', true);
        $this->settle();
        self::assertStringContainsString('No pending pairings.', (string) $this->api->lastCallFor('/messages')['body']['content']);
    }

    public function testPairApproveIsAStillWorkingDeprecatedAliasOfGrant(): void
    {
        $this->buildFace(['dmPolicy' => 'pairing', 'approvalRoster' => ['boss']]);
        $code = (string) $this->pairing->request('default', 'u2')['code'];
        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['approve', $code], 'boss', true);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $said = (string) $this->api->lastCallFor('/messages')['body']['content'];
        self::assertStringContainsString('Paired u2.', $said);
        self::assertStringContainsString('/pair approve` is deprecated; use `/pair grant', $said);
        self::assertSame([], $this->pairing->pending('default'));
    }

    public function testPairGrantOfAMalformedCodeWarnsWithoutBurningIt(): void
    {
        // (044) an entry with no requester is answerable as 'incomplete' and
        // stays pending to expire — it is never consumed, never 'no match'.
        $this->buildFace(['dmPolicy' => 'pairing', 'approvalRoster' => ['boss']]);
        $now = \time();
        $this->store->writeDiscordPairing('default', [
            'NOREQ111' => ['userId' => '', 'createdAt' => $now, 'expiresAt' => $now + 3600, 'lastReminderAt' => $now],
        ], []);
        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['grant', 'NOREQ111'], 'boss', true);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $said = (string) $this->api->lastCallFor('/messages')['body']['content'];
        self::assertStringContainsString('incomplete', $said, 'the notice names the real state');
        self::assertStringNotContainsString('No pending pairing matches', $said, 'it is not the no-match lie');
        self::assertContains('NOREQ111', \array_column($this->pairing->pending('default'), 'code'), 'the row stays pending to expire');
    }

    public function testPairingIsAnApproversActAndCodesListOnlyInADirectMessage(): void
    {
        // Mirrors candy-msteams: an empty roster answers nobody, and a non-approver
        // (even one who passed the channel floor) can neither redeem nor list codes.
        $this->buildFace(['dmPolicy' => 'pairing', 'approvalRoster' => ['boss']]);
        $code = (string) $this->pairing->request('default', 'u2')['code'];
        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['grant', $code], 'u3', true);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        self::assertStringContainsString('Only an approver can manage pairings', (string) $this->api->lastCallFor('/messages')['body']['content']);
        self::assertCount(1, $this->pairing->pending('default'), 'a refused grant must leave the code pending');

        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['list'], 'boss', false);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 2);
        self::assertStringContainsString('Use a direct message to list pairing codes', (string) $this->api->lastCallFor('/messages')['body']['content']);
        self::assertStringNotContainsString($code, (string) $this->api->lastCallFor('/messages')['body']['content']);

        $this->buildFace(['dmPolicy' => 'pairing']);
        $this->face->pairCommand(['channelId' => 'c1', 'messageId' => ''], ['approve', $code], 'boss', true);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 3);
        self::assertStringContainsString('Only an approver can manage pairings', (string) $this->api->lastCallFor('/messages')['body']['content'], 'an empty roster answers nobody');
        self::assertCount(1, $this->pairing->pending('default'));
    }

    public function testARepliedCommandIsAppliedOnceEvenWhenDiscordReplaysIt(): void
    {
        // A RESUME replays MESSAGE_CREATE; a command must not run twice.
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['dmPolicy' => 'pairing']);
        $stop = self::dmMessage('u1', '/stop');
        $this->intake($stop);
        $this->intake($stop);
        $this->settled(1000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $answers = \array_filter($this->api->calls, static fn (array $c): bool => \str_contains((string) ($c['body']['content'] ?? ''), 'Nothing is running here.'));
        self::assertCount(1, $answers, 'the replayed /stop must not answer twice');
    }

    /** Two bots in one channel get the message under the same id, and each serves its own account. */
    public function testEachAccountOnTheRouterAnswersTheSameMessageOnce(): void
    {
        $this->buildFace(['dmPolicy' => 'open']);
        $read = fn (string $name): mixed => (new \ReflectionProperty(DiscordAccount::class, $name))->getValue($this->face);
        $router = $read('router');
        $first = $this->face;
        $second = new DiscordAccount('second', $read('rest'), $this->faceGateway, $router, ['dmPolicy' => 'open'], Log::silent(), $this->pairing, new TextSafety(), $this->loop);
        $router->addChannel($second, 'second');

        foreach (['/stop' => 'Nothing is running here.', 'hello' => 'Could not open a session'] as $text => $answer) {
            foreach ([$first, $second, $first, $second] as $this->face) {
                $this->intake(self::dmMessage('u1', $text));
            }
            $answers = fn (): int => \count(\array_filter($this->api->calls, static fn (array $c): bool => \str_contains((string) ($c['body']['content'] ?? ''), $answer)));
            $this->settled(1000, static fn (): bool => $answers() >= 2);
            $this->settle(100);
            self::assertSame(2, $answers(), $text);
        }
        $second->cancelAllTimers();
        $this->face = $first;
    }

    /** The names are what the sender typed, and Discord refuses a message over 2000 characters. */
    public function testTheNoticeAboutSkippedFilesIsLiteralAndFits(): void
    {
        $this->buildFace([]);
        $finish = new \ReflectionMethod(DiscordAccount::class, 'finishMedia');
        $finish->invoke($this->face, 'discord:default:dm:u1', ['channelId' => 'c1'], 'look', false, 'm1', [], [], ['[a](https://example.com)', \str_repeat('*', 3000)], ['userId' => 'u1', 'name' => 'U']);
        $this->settled(1500, fn(): bool => $this->api->callsTo('/messages') >= 1);

        $notices = \array_values(\array_filter(
            \array_map(static fn (array $call): string => (string) ($call['body']['content'] ?? ''), $this->api->calls),
            static fn (string $content): bool => \str_contains($content, 'Skipped 2'),
        ));
        self::assertCount(1, $notices);
        self::assertStringContainsString(LiteralText::of('[a](https://example.com)'), $notices[0]);
        self::assertLessThanOrEqual(2000, \mb_strlen($notices[0]));
    }

    public function testAnOversizedAttachmentIsDisclosedByNameNeverFetched(): void
    {
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['media' => ['maxMb' => 1, 'images' => 4, 'documents' => 2]]);
        $gather = new \ReflectionMethod(DiscordAccount::class, 'collectMediaAndDispatch');
        $gather->setAccessible(true);
        $gather->invoke($this->face,
            [['id' => 'a1', 'filename' => 'big.bin', 'content_type' => 'image/png', 'url' => 'https://media.discordapp.net/attachments/1/2/big.bin', 'size' => 999999999]],
            'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm1'], 'look', false, 'm1', ['userId' => 'u1', 'name' => 'U']);
        $this->settled(1500, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $notice = null;
        foreach ($this->api->calls as $call) {
            if (\str_contains((string) ($call['body']['content'] ?? ''), LiteralText::of('Skipped 1 attachment(s)'))) {
                $notice = $call;
            }
        }
        self::assertNotNull($notice, 'the disclosed-drop notice never landed');
        self::assertStringContainsString(LiteralText::of('big.bin'), (string) $notice['body']['content']);
    }

    public function testEachSkipReasonRendersItsCatalogTextWithTheLiveParameters(): void
    {
        // One batch that reaches every reason the down-select and settle paths
        // can produce without dialling a CDN: the caps, the size cap, an unnamed
        // unsupported row, and two accepted rows refused by the media gate (an
        // http:// url is rejected before any socket opens) so they land as
        // download_failed. Each reason must render its English text with the
        // real parameter values, never a literal {limit} or {mb}.
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['media' => ['maxMb' => 1, 'maxTotalMb' => 50, 'images' => 1, 'documents' => 1]]);
        $gather = new \ReflectionMethod(DiscordAccount::class, 'collectMediaAndDispatch');
        $gather->setAccessible(true);
        $gather->invoke($this->face, [
            ['id' => 'x1', 'filename' => 'big.png', 'content_type' => 'image/png', 'url' => 'http://media.discordapp.net/big.png', 'size' => 2097152],
            ['id' => 'x2', 'filename' => 'img1.png', 'content_type' => 'image/png', 'url' => 'http://media.discordapp.net/img1.png', 'size' => 10],
            ['id' => 'x3', 'filename' => 'img2.png', 'content_type' => 'image/png', 'url' => 'http://media.discordapp.net/img2.png', 'size' => 10],
            ['id' => 'x4', 'filename' => 'doc1.pdf', 'content_type' => 'application/pdf', 'url' => 'http://media.discordapp.net/doc1.pdf', 'size' => 10],
            ['id' => 'x5', 'filename' => 'doc2.pdf', 'content_type' => 'application/pdf', 'url' => 'http://media.discordapp.net/doc2.pdf', 'size' => 10],
            ['id' => 'x6', 'content_type' => 'text/plain', 'url' => 'http://media.discordapp.net/notes.txt', 'size' => 10],
        ], 'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm1'], 'look', false, 'm1', ['userId' => 'u1', 'name' => 'U']);
        $isNotice = static fn (array $c): bool => \str_contains((string) ($c['body']['content'] ?? ''), LiteralText::of('Skipped 6 attachment(s)'));
        $this->settled(3000, fn(): bool => \count(\array_filter($this->api->calls, $isNotice)) > 0);
        $notices = \array_values(\array_filter($this->api->calls, $isNotice));
        self::assertCount(1, $notices, 'one disclosed notice must carry all six skip reasons');
        $content = (string) $notices[0]['body']['content'];
        foreach ([
            'attachment (unsupported type)',
            'big.png (over the 1 MB cap)',
            'img2.png (past the image limit of 1)',
            'doc2.pdf (past the document limit of 1)',
            'img1.png (download failed)',
            'doc1.pdf (download failed)',
        ] as $expected) {
            self::assertStringContainsString(LiteralText::of($expected), $content);
        }
        self::assertStringNotContainsString('{', $content, 'no catalog placeholder may ship unfilled');
    }

    public function testTheBatchBudgetRefusesPastTheReservationAndTheSecondMessageStillStacksAfterRelease(): void
    {
        // §7.8 batch budget: two 900 KiB reservations fit the 2 MB total,
        // the third is refused BEFORE dialing; once the batch settles the
        // reservations are released, so the next message gets the SAME
        // bounded share — concurrent messages stack bounded, not on top of
        // leftovers from batches that already finished.
        $cdn = new FakeMediaCdn($this->loop);
        $cdn->declaredLength = 943718;
        $cdn->streamBytes = 943718;
        $cdn->streamChunkBytes = 65536;
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['media' => ['maxMb' => 100, 'maxTotalMb' => 2, 'images' => 4, 'documents' => 2]], null, $cdn->connector());
        $gather = new \ReflectionMethod(DiscordAccount::class, 'collectMediaAndDispatch');
        $gather->setAccessible(true);
        $gather->invoke($this->face, $this->threeImages('one'), 'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm1'], 'look one', false, 'm1', ['userId' => 'u1', 'name' => 'U']);
        $this->settled(1200, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $gather->invoke($this->face, $this->threeImages('two'), 'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm2'], 'look two', false, 'm2', ['userId' => 'u1', 'name' => 'U']);
        $this->settle(1200);
        $cdn->stop();
        self::assertSame(4, $cdn->requests, 'exactly two dials per message may fit the 2 MB budget');
        $skips = \array_values(\array_filter($this->api->calls, static fn (array $c): bool => \str_contains((string) ($c['body']['content'] ?? ''), LiteralText::of('Skipped 1 attachment(s)'))));
        self::assertCount(2, $skips, 'each message must disclose exactly one budget skip');
        self::assertStringContainsString(LiteralText::of('three-one.png (past the 2 MB batch budget)'), (string) $skips[0]['body']['content']);
        self::assertStringContainsString(LiteralText::of('three-two.png (past the 2 MB batch budget)'), (string) $skips[1]['body']['content'],
            'a stranded in-flight reservation would skip ALL of message two, not just its third row');
    }

    public function testAMediaBatchOutstandingConcurrentlyBlocksTheNextMessageDownToBudget(): void
    {
        // Both messages down-select while the first batch is still in
        // flight: the shared reservation lets message one take the budget
        // and message two must be refused on ALL rows, loudly, before dial.
        $cdn = new FakeMediaCdn($this->loop);
        $cdn->declaredLength = 943718;
        $cdn->streamBytes = 943718;
        $cdn->streamChunkBytes = 65536;
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['media' => ['maxMb' => 100, 'maxTotalMb' => 2, 'images' => 4, 'documents' => 2]], null, $cdn->connector());
        $gather = new \ReflectionMethod(DiscordAccount::class, 'collectMediaAndDispatch');
        $gather->setAccessible(true);
        $gather->invoke($this->face, $this->threeImages('one'), 'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm1'], 'look one', false, 'm1', ['userId' => 'u1', 'name' => 'U']);
        $gather->invoke($this->face, $this->threeImages('two'), 'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm2'], 'look two', false, 'm2', ['userId' => 'u1', 'name' => 'U']);
        $this->settle(1200);
        $cdn->stop();
        self::assertSame(2, $cdn->requests, 'the second concurrent message must not dial past the shared budget');
        $notice = null;
        foreach ($this->api->calls as $call) {
            if (\str_contains((string) ($call['body']['content'] ?? ''), LiteralText::of('Skipped 3 attachment(s)'))) {
                $notice = $call;
            }
        }
        self::assertNotNull($notice, 'message two must disclose its three budget skips');
    }

    public function testTheSettledBytesRecheckRefusesALyingDeclaredSizeBeforeBase64(): void
    {
        // The declarations all fit (100 KiB each under the 2 MB total) so
        // three jobs dial — but the ACTUAL bytes are the truth: the first
        // 1.9 MB stream fills the budget and the two settled rows past it
        // are dropped with notes BEFORE any base64 doubling happens.
        $cdn = new FakeMediaCdn($this->loop);
        $cdn->declaredLength = 1939866;
        $cdn->streamBytes = 1939866;
        $cdn->streamChunkBytes = 65536;
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(['media' => ['maxMb' => 100, 'maxTotalMb' => 2, 'images' => 4, 'documents' => 2]], null, $cdn->connector());
        $gather = new \ReflectionMethod(DiscordAccount::class, 'collectMediaAndDispatch');
        $gather->setAccessible(true);
        $smallDeclared = static function (string $tag): array {
            return [
                ['id' => 'a1', 'filename' => "one-{$tag}.png", 'content_type' => 'image/png', 'url' => "https://media.discordapp.net/attachments/1/2/one-{$tag}.png", 'size' => 102400],
                ['id' => 'a2', 'filename' => "two-{$tag}.png", 'content_type' => 'image/png', 'url' => "https://media.discordapp.net/attachments/1/2/two-{$tag}.png", 'size' => 102400],
                ['id' => 'a3', 'filename' => "three-{$tag}.png", 'content_type' => 'image/png', 'url' => "https://media.discordapp.net/attachments/1/2/three-{$tag}.png", 'size' => 102400],
            ];
        };
        $gather->invoke($this->face, $smallDeclared('lied'), 'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm1'], 'look', false, 'm1', ['userId' => 'u1', 'name' => 'U']);
        $this->settle(2000);
        $cdn->stop();
        self::assertSame(3, $cdn->requests, 'all three declared-small rows may dial');
        $notice = null;
        foreach ($this->api->calls as $call) {
            if (\str_contains((string) ($call['body']['content'] ?? ''), LiteralText::of('Skipped 2 attachment(s)'))) {
                $notice = $call;
            }
        }
        self::assertNotNull($notice, 'the two settled rows past the budget must be skipped with notes');
        self::assertStringContainsString('past the 2 MB batch budget', (string) $notice['body']['content']);
    }

    /**
     * candy-discord-003: a throw INSIDE the media settle used to be an
     * unhandled promise rejection — nothing logged, no reply sent, the
     * inbound lost and its dedupe row stranded pending. The two-arg settle
     * must log once, answer the user, and confirm the claim.
     */
    public function testAThrowingMediaSettleLogsAnswersAndNeverStrandsTheClaim(): void
    {
        $lines = [];
        $cdn = new FakeMediaCdn($this->loop);
        $cdn->declaredLength = 10;
        $cdn->streamBytes = 10;
        $cdn->streamChunkBytes = 10;
        $this->store->writeDiscordPairing('default', [], ['u1']);
        $this->buildFace(
            ['media' => ['maxMb' => 100, 'images' => 4, 'documents' => 2]],
            new Log(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            }),
            $cdn->connector(),
        );
        // The ledger-dying-mid-dispatch shape the old single-arg settle lost
        // whole, driven through the REAL router: drop the bindings table
        // under the live connection, so inbound() lands the seen_inbound
        // claim and then throws on its next PDO read (sessionIdFor) — the
        // store sets ERRMODE_EXCEPTION. seen_inbound survives, so the
        // handler's confirmInbound and the state assertion below run on the
        // same ledger the face wrote.
        (new \PDO('sqlite:' . $this->tempDir . '/sessions.db'))->exec('DROP TABLE bindings');
        $gather = new \ReflectionMethod(DiscordAccount::class, 'collectMediaAndDispatch');
        $gather->setAccessible(true);
        $gather->invoke($this->face,
            [['id' => 'a1', 'filename' => 'pic.png', 'content_type' => 'image/png', 'url' => 'https://media.discordapp.net/attachments/1/2/pic.png', 'size' => 10]],
            'discord:default:dm:u1', ['channelId' => 'c1', 'messageId' => 'm1'], 'look', false, 'm1', ['userId' => 'u1', 'name' => 'U']);
        $this->settled(2000, fn(): bool => $this->api->callsTo('/messages') >= 1);
        $cdn->stop();

        $settleFailures = \array_values(\array_filter($lines, static fn (string $l): bool => \str_contains($l, 'discord_media_settle_failed')));
        self::assertCount(1, $settleFailures, 'the throwing settle logs exactly once: ' . \implode(' | ', $lines));
        $reply = $this->api->lastCallFor('/messages');
        self::assertNotNull($reply, 'the failed settle must answer the user, not go silent');
        self::assertStringContainsString('Something went wrong while preparing the attachments', (string) $reply['body']['content']);
        self::assertSame(1, $this->api->callsTo('/messages'), 'the error reply is the only message — no half-built media prompt was dispatched');
        $ledger = new \PDO('sqlite:' . $this->tempDir . '/sessions.db');
        $state = $ledger->query("SELECT state FROM seen_inbound WHERE platform = 'discord' AND inbound_id = 'default:m1'")->fetchColumn();
        self::assertSame('confirmed', (string) $state, 'the claim must not strand pending once the failure has been answered');
    }

    /** @return list<array<string,mixed>> three 900 KiB image rows under $tag */
    private function threeImages(string $tag): array
    {
        $row = static fn (string $name): array => [
            'id' => 'a-' . $name,
            'filename' => "{$name}-{$tag}.png",
            'content_type' => 'image/png',
            'url' => "https://media.discordapp.net/attachments/1/2/{$name}-{$tag}.png",
            'size' => 943718,
        ];

        return [$row('one'), $row('two'), $row('three')];
    }

    /**
     * N5: a face that deployed globally retracts exactly its global roster
     * when the channel tears it down — the deploy path scoped it global, so
     * the walk-back must list and delete global, never a guild.
     */
    public function testDisablingAFaceUndeploysItsGlobalCommands(): void
    {
        $this->buildFace([]);
        $gateway = $this->faceGateway;
        self::assertNotNull($gateway);
        $gateway->applicationId = 'app-9';

        $this->face->stop();
        $this->settled(1000, fn(): bool => $this->api->callsTo('/commands/cmd2') >= 1);

        $deletes = [];
        $listedGlobal = false;
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'GET' && $call['path'] === '/applications/app-9/commands') {
                $listedGlobal = true;
            }
            if ($call['method'] === 'DELETE') {
                $deletes[] = $call['path'];
            }
        }
        self::assertTrue($listedGlobal, 'the undeploy walk must list the global roster');
        self::assertSame(
            ['/applications/app-9/commands/cmd1', '/applications/app-9/commands/cmd2'],
            $deletes,
        );
    }

    /**
     * N5: a guild-scoped face walks back each listed guild and touches no
     * global roster — the scope law mirrors the deploy exactly.
     */
    public function testAGuildScopedFaceUndeploysOnlyItsGuild(): void
    {
        $this->buildFace(['guilds' => ['g1' => []]]);
        $gateway = $this->faceGateway;
        self::assertNotNull($gateway);
        $gateway->applicationId = 'app-9';

        $this->face->stop();
        $this->settled(1000, fn(): bool => $this->api->callsTo('/commands/cmd2') >= 1);

        $deletes = [];
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'DELETE') {
                $deletes[] = $call['path'];
            }
            self::assertNotSame('/applications/app-9/commands', $call['path'], 'no global listing for a guild-scoped face');
        }
        self::assertSame(
            [
                '/applications/app-9/guilds/g1/commands/cmd1',
                '/applications/app-9/guilds/g1/commands/cmd2',
            ],
            $deletes,
        );
    }

    /**
     * N5: a deployless face (appCommands false) retracts nothing and says
     * nothing — no listing, no deletes, no notice, teardown still lands.
     */
    public function testADeploylessFaceRetractsNothingAndSaysNothing(): void
    {
        $lines = [];
        $this->buildFace(['appCommands' => false], new Log(
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $gateway = $this->faceGateway;
        self::assertNotNull($gateway);
        $gateway->applicationId = 'app-9';

        $this->face->stop();
        $this->settle();

        foreach ($this->api->calls as $call) {
            self::assertFalse(
                \str_ends_with($call['path'], '/commands')
                    || (bool) \preg_match('#/commands/cmd[0-9]+$#', $call['path']),
                'a never-deployed face must not retract: ' . $call['method'] . ' ' . $call['path'],
            );
        }
        self::assertSame([], \array_filter($lines, static fn (string $l): bool => \str_contains($l, 'discord_slash_undeploy')));
        // stop() returning without throwing is itself the teardown proof;
        // stopped() reads the reconnect ladder's give-up flag, not teardown.
    }

    /**
     * N5: the retraction is a COURTESY — one transport failure notices once,
     * and the teardown proceeds regardless (the gateway is stopped either
     * way; stop() returning normally is itself the never-blocks assertion).
     */
    public function testAFailingUndeployNoticesOnceAndTeardownProceeds(): void
    {
        $lines = [];
        $this->buildFace([], new Log(
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $gateway = $this->faceGateway;
        self::assertNotNull($gateway);
        $gateway->applicationId = 'app-9';
        $this->api->failNextWith = 503;

        $this->face->stop();
        $this->settled(1000, static function () use (&$lines): bool {
            foreach ($lines as $line) {
                if (str_contains($line, 'discord_slash_undeploy_failed')) {
                    return true;
                }
            }

            return false;
        });

        $notices = \array_filter($lines, static fn (string $l): bool => \str_contains($l, 'discord_slash_undeploy_failed'));
        self::assertCount(1, $notices, 'the failure notices exactly once: ' . \implode(' | ', $lines));
        self::assertSame(
            [],
            \array_filter($lines, static fn (string $l): bool => \str_contains($l, 'discord_slash_undeployed')),
        );
        $listed = false;
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'GET' && $call['path'] === '/applications/app-9/commands') {
                $listed = true;
            }
        }
        self::assertTrue($listed, 'the retraction was attempted: the notice follows a real leg, and stop() itself never blocks');
    }

    /**
     * N5 keystone for loud-ONCE: two failing legs (both guild listings die
     * under the persistent knob) still produce a single notice — without the
     * guard this test sees two and the face would shout per leg on teardown.
     */
    public function testALoudOnceNoticeDoesNotStutterAcrossLegs(): void
    {
        $lines = [];
        $this->buildFace(['guilds' => ['g1' => [], 'g2' => []]], new Log(
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $gateway = $this->faceGateway;
        self::assertNotNull($gateway);
        $gateway->applicationId = 'app-9';
        $this->api->failAllWith = 500;

        $this->face->stop();
        $this->settled(1000, static function () use (&$lines): bool {
            foreach ($lines as $line) {
                if (str_contains($line, 'discord_slash_undeploy_failed')) {
                    return true;
                }
            }

            return false;
        });

        $notices = \array_filter($lines, static fn (string $l): bool => \str_contains($l, 'discord_slash_undeploy_failed'));
        self::assertCount(1, $notices, 'two dead legs must still notice once: ' . \implode(' | ', $lines));
        $g1 = false;
        $g2 = false;
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'GET' && $call['path'] === '/applications/app-9/guilds/g1/commands') {
                $g1 = true;
            }
            if ($call['method'] === 'GET' && $call['path'] === '/applications/app-9/guilds/g2/commands') {
                $g2 = true;
            }
        }
        self::assertTrue($g1, 'the first guild leg was attempted before the single notice');
        self::assertTrue($g2, 'the second guild leg was attempted before the single notice');
    }

    private function buildFace(array $cfg, ?Log $faceLog = null, ?\React\Socket\ConnectorInterface $mediaConnector = null, array $policy = []): void
    {
        $rest = new Rest('tok', Log::silent(), 'http://127.0.0.1:' . $this->apiPort(), $mediaConnector);
        $this->faceGateway = new Gateway('tok', Log::silent(), $this->loop, 'ws://127.0.0.1:1/never');
        $router = new ConversationRouter(
            // No serve answers a create: the face's "could not open a session" wall.
            (new FakeServe($this->loop, refuseCreates: true))->client(),
            new SessionMap($this->tempDir . '/sessions.db'),
            Log::silent(),
            new TextSafety(),
            $this->loop,
            $policy,
        );
        $this->faceLog = $faceLog ?? Log::silent();
        $this->faceSafety = new TextSafety();
        $this->face = new DiscordAccount('default', $rest, $this->faceGateway, $router, $cfg, $this->faceLog,
            $this->pairing, $this->faceSafety, $this->loop);
        $router->addChannel($this->face, 'default');
        $own = new \ReflectionProperty(DiscordAccount::class, 'ownUserId');
        $own->setAccessible(true);
        $own->setValue($this->face, 'bot-9');
    }

    /** @param array<string,mixed> $ask */
    private function presentApproval(array $ask): void
    {
        $prompt = ApprovalPrompt::of($ask, $this->faceSafety->outbound(...), static fn (string $key, array $params = []): string => Lang::t('channels.discord.' . $key, $params));
        $this->face->promptApproval(['channelId' => 'c1', 'messageId' => 'm1'], 'sess_1', $ask, '', $prompt);
    }

    private function apiPort(): int
    {
        $port = new \ReflectionProperty(FakeDiscordApi::class, 'server');
        $port->setAccessible(true);
        $parts = \parse_url((string) $port->getValue($this->api)?->getAddress());

        return (int) ($parts['port'] ?? 0);
    }

    private function intake(array $message): void
    {
        $on = new \ReflectionMethod(DiscordAccount::class, 'onMessage');
        $on->setAccessible(true);
        $on->invoke($this->face, $message);
    }

    private static function dmMessage(string $authorId, string $content): array
    {
        return ['id' => 'm' . \substr(\md5($authorId . $content), 0, 6), 'channel_id' => 'c1',
            'author' => ['id' => $authorId], 'content' => $content, 'mentions' => []];
    }

    private function settle(int $ms = 300): void
    {
        Settle::window($this->loop, $ms);
    }

    /** Run the loop until the awaited delivery lands (cap, not window). */
    private function settled(int $capMs, callable $done): void
    {
        Settle::await($this->loop, $capMs, $done);
    }
}
