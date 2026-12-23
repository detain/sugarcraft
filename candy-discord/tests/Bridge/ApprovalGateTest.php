<?php

/**
 * C-1 (cc-review-1111 CC-TEAM-B): the approval-answer gate. Before this
 * lane, answerApproval checked ONLY a configured approver roster — an
 * empty roster (the default) let any clicker, any forged custom_id, and
 * any cross-conversation answer reach permission.respond. These pins
 * prove the gate: a button/card answer must carry the per-ask nonce
 * minted at presentation AND arrive in the ask's own conversation; a
 * text /approve must arrive in that conversation (its sender passed the
 * account's dmPolicy/guild floor upstream); an answer from outside a
 * configured roster is ignored first; retirement clears the nonce so a stale card
 * cannot double-answer; and the documented post-restart /approve
 * recovery still binds through the session's own conversation.
 *
 * D-1(b) (candy-discord-004, 2026-12): the empty roster is no longer the
 * open posture by default — enabled + empty + no opt-in is FAIL-CLOSED.
 * This suite's gate pins run under the explicit `approvals.open: true`
 * opt-in (presentAsk()'s default), and the fail-closed default gets its
 * own pins below.
 */

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Bridge;

use CandyCode\Bundles\Discord\Bridge\ConversationRouter;
use CandyCode\Bundles\Discord\Bridge\PlatformFace;
use CandyCode\Bundles\Discord\Discord\Buttons;
use CandyCode\Bundles\Discord\Support\Log;
use CandyCode\Bundles\Discord\Support\OutboundChunker;
use CandyCode\Bundles\Discord\Support\SessionMap;
use CandyCode\Bundles\Discord\Support\TextSafety;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeServe;
use CandyCode\Bundles\Discord\Tests\Support\Settle;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;

use function React\Promise\resolve;

/** Records presentations (incl. the C-1 nonce) and deliveries; dials nothing. */
final class GatedRouterFace implements PlatformFace
{
    /** @var list<string> */
    public array $delivered = [];

    /** @var list<array> */
    public array $prompted = [];

    /** @var array<string,string> askId → nonce the router minted */
    public array $promptNonces = [];

    /** @var array<string,string> askId → presentation ref channel */
    public array $promptRefs = [];

    public function name(): string
    {
        return 'discord';
    }

    public function textChunkLimit(): int
    {
        return 2000;
    }

    public function maxLinesPerMessage(): int
    {
        return 17;
    }

    public function deliver(array $ref, string $chunk): PromiseInterface
    {
        $this->delivered[] = $chunk;

        return resolve(null);
    }

    public function approvalFits(ApprovalPrompt $prompt): bool
    {
        return true;
    }

    public function promptApproval(array $ref, string $sessionId, array $ask, string $nonce, ApprovalPrompt $prompt): PromiseInterface
    {
        $this->prompted[] = $ask;
        $askId = (string) ($ask['askId'] ?? '');
        $this->promptNonces[$askId] = $nonce;
        $this->promptRefs[$askId] = (string) ($ref['channelId'] ?? '');

        return resolve(null);
    }

    public function retireApproval(string $askId, string $line): void
    {
        $this->delivered[] = '[retired ' . $askId . '] ' . $line;
    }

    public function typing(array $ref): void
    {
    }
}

final class ApprovalGateTest extends TestCase
{
    private LoopInterface $loop;

    private FakeServe $serve;

    private \SugarCraft\Plugins\Bridge\ServeClient $bridge;

    private SessionMap $map;

    private GatedRouterFace $face;

    private ConversationRouter $router;

    private string $tempDir = '';

    private const DM_KEY = 'discord:default:dm:peer-1';

    private const CHANNEL_KEY = 'discord:default:chan-9';

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
        $this->serve = new FakeServe($this->loop);
        $this->bridge = $this->serve->client();

        $this->tempDir = \sys_get_temp_dir() . '/f-c1-gate-' . \getmypid() . '-' . \uniqid('', true);
        $this->map = new SessionMap($this->tempDir . '/map/map.sqlite');
        $this->face = new GatedRouterFace();
    }

    protected function tearDown(): void
    {
        $this->serve->disconnect();
        if ($this->tempDir !== '') {
            $this->removeTree($this->tempDir);
        }
    }

    // ── payload shapes ──

    public function testThePayloadCarriesTheNonceInEveryCustomId(): void
    {
        $payload = Buttons::approvalPayload('ask_9', ApprovalPrompt::of(
            ['tool' => 'Bash', 'arguments' => ['command' => 'ls'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'ls *']],
            static fn (string $text): string => $text,
            static fn (string $key, array $params = []): string => $key,
        ), 'cafebabe01');
        $buttons = \array_slice($payload['components'][0]['components'], -1)[0]['components'];
        self::assertCount(3, $buttons);
        foreach ($buttons as $button) {
            self::assertSame(1, \preg_match('#^ap:ask_9:(once|always|deny):cafebabe01$#', (string) $button['custom_id']), 'every button carries the per-ask nonce: ' . (string) $button['custom_id']);
        }
    }

    public function testALegacyThreeSegmentCustomIdParsesWithAnEmptyNonce(): void
    {
        $parsed = Buttons::parseButton([
            'type' => Buttons::INTERACTION_TYPE_BUTTON,
            'data' => ['custom_id' => 'ap:ask_9:once'],
        ]);
        self::assertNotNull($parsed);
        self::assertSame('ask_9', $parsed['askId']);
        self::assertSame('once', $parsed['verdict']);
        self::assertSame('', $parsed['nonce'], 'a pre-C-1 (or forged) custom id parses WITHOUT a nonce — the gate then refuses it');
    }

    public function testANonceBearingCustomIdRoundTrips(): void
    {
        $parsed = Buttons::parseButton([
            'type' => Buttons::INTERACTION_TYPE_BUTTON,
            'data' => ['custom_id' => 'ap:ask_9:deny:cafebabe01'],
        ]);
        self::assertNotNull($parsed);
        self::assertSame('reject', $parsed['verdict']);
        self::assertSame('cafebabe01', $parsed['nonce']);
    }

    // ── the gate ──

    public function testAPresentedCardCarriesAStoredNonceAndAnswersWhenBound(): void
    {
        $nonce = $this->presentAsk();
        self::assertNotSame('', $nonce, 'presentation must mint a per-ask nonce');

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->respondSeen, 'a legitimate bound click answers — under the explicit open opt-in the same-conversation everyone still stands');
        self::assertSame('once', $this->serve->lastReply);
    }

    public function testAButtonAnswerWithAForgedNonceIsRefused(): void
    {
        $this->presentAsk();

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], 'cafebabe01', self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'a guessed nonce must never reach the permission wire');
        self::assertContainsRefusal();
    }

    public function testAlwaysWithoutAConfiguredApproverIsRefusedAndTheAskStaysOpen(): void
    {
        $nonce = $this->presentAsk();

        $this->router->answerByAskId('ask_9', 'always', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'a persistent grant with no named approver must not reach the wire');
        $said = \implode("\n", $this->face->delivered);
        self::assertStringContainsString(\CandyCode\Bundles\Discord\Lang::t('channels.discord.approval.always_needs_approver'), $said);
    }

    public function testAButtonAnswerWithoutANonceIsRefused(): void
    {
        $this->presentAsk();

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], '', self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'the button face has no nonce-less spelling — stale pre-C-1 cards die fail-closed');
        self::assertContainsRefusal();
    }

    public function testAButtonAnswerFromAnotherConversationIsRefused(): void
    {
        $nonce = $this->presentAsk();

        // Even with the right nonce, an answer arriving on a different
        // conversation key is not the conversation the card lives in.
        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::CHANNEL_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen);
        self::assertContainsRefusal();
    }

    public function testATextAnswerFromAnotherConversationIsRefused(): void
    {
        $this->presentAsk();

        $this->router->answerApproval('sess_fixture_1', 'ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], '', self::CHANNEL_KEY, 'text');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'a cross-conversation /approve cannot answer someone else session-ask');
        self::assertContainsRefusal();
    }

    public function testAnAnswerFromOutsideTheRosterIsIgnoredAndTheApproverCanStillAnswer(): void
    {
        $nonce = $this->presentAsk(['approvals' => ['approvers' => ['boss']]]);

        foreach (['once', 'reject'] as $verdict) {
            $this->router->answerByAskId('ask_9', $verdict, ['userId' => 'rando', 'name' => 'R'], $nonce, self::DM_KEY, 'button');
        }
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'the host never hears of it, so the ask stays open');
        self::assertCount(
            1,
            \array_filter($this->face->delivered, static fn (string $d): bool => \str_contains($d, 'This approval is not yours to answer.')),
            'the person is told, and once',
        );

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'boss', 'name' => 'B'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);
        self::assertSame(1, $this->serve->respondSeen);
        self::assertSame('once', $this->serve->lastReply);
    }

    public function testARosteredInsiderStillNeedsNonceAndBinding(): void
    {
        $nonce = $this->presentAsk(['approvals' => ['approvers' => ['boss']]]);

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'boss', 'name' => 'B'], 'forged', self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'being on the roster is not a licence to answer with a forged card');
        self::assertContainsRefusal();
    }

    public function testTheNeverPresentedTextAnswerBindsToTheSessionsOwnConversation(): void
    {
        // Post-restart recovery (§7.5): the ask was never presented in
        // THIS process; a /approve arriving on the session's own
        // conversation binds lazily and answers. Under D-1(b) this
        // recovery admits only in the explicitly opted-in open posture.
        $this->bootRouter(['approvals' => ['open' => true]]);
        $this->inboundDm('bind me', false, 'm-1');
        $this->serve->pendingItems = [['askId' => 'ask_restart', 'sessionId' => 'sess_fixture_1', 'tool' => 'Bash', 'arguments' => ['command' => 'touch marker'], 'options' => ['once', 'reject'], 'source' => 'gate']];

        $this->router->answerApproval('sess_fixture_1', 'ask_restart', 'once', ['userId' => 'peer-1', 'name' => 'P'], '', self::DM_KEY, 'text');
        self::runFor($this->loop, 300);
        self::assertSame(0, $this->serve->respondSeen, 'the first answer only shows what it would run');
        self::assertStringContainsString('touch marker', \implode('', $this->face->delivered));

        $this->router->answerApproval('sess_fixture_1', 'ask_restart', 'once', ['userId' => 'peer-1', 'name' => 'P'], '', self::DM_KEY, 'text');
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->respondSeen, 'the documented expired-/approve recovery must survive the new gate');
        self::assertSame('once', $this->serve->lastReply);
    }

    public function testARetiredAskCannotBeDoubleAnsweredByItsOldCard(): void
    {
        $nonce = $this->presentAsk(['approvals' => ['approvers' => ['boss']]]);
        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'boss', 'name' => 'B'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);
        self::assertSame(1, $this->serve->respondSeen);

        $this->pushSettled($this->envelope('permission.resolved', 81, ['askId' => 'ask_9', 'reply' => 'once']));

        // A second click on the same (now retired) card: the nonce died
        // with retirement, so the stale click is refused fail-closed
        // instead of reaching an already-resolved ask. Routed straight to
        // answerApproval (the askSession row is gone post-retirement, so
        // answerByAskId would stop at 'unknown ask' — this spelling pins
        // that the NONCE itself was cleared, and the deny line is visible).
        $this->router->answerApproval('sess_fixture_1', 'ask_9', 'always', ['userId' => 'boss', 'name' => 'B'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->respondSeen, 'retirement must clear the binding — the old card is dead');
        self::assertContainsRefusal();
    }

    // ── harness ──

    /**
     * D-1(b) (candy-discord-004): enabled + empty roster + no opt-in is the
     * fail-closed default and refuses EVERY verdict — `once`, `deny` and
     * `always` alike — before anything reaches the permission wire. The ask
     * itself is untouched (it resolves by the host's own ttl default); the
     * refusal lands in the ask's conversation.
     */
    public function testFailClosedDefaultRefusesEvenABoundValidOnceAnswer(): void
    {
        $nonce = $this->presentAsk(['approvals' => ['enabled' => true]]);

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'the fail-closed default must not let the same-conversation everyone reach the wire');
        $this->assertContainsClosedNotice();
    }

    public function testFailClosedDefaultRefusesDenyAndAlwaysAlike(): void
    {
        $nonce = $this->presentAsk(['approvals' => ['enabled' => true]]);

        $this->router->answerByAskId('ask_9', 'deny', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::DM_KEY, 'button');
        $this->router->answerByAskId('ask_9', 'always', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'even a deny press is refused: the ask resolves by the host default, not by an unpermitted clicker');
        $this->assertContainsClosedNotice();
    }

    public function testFailClosedDefaultRefusesThePostRestartTextRecoveryToo(): void
    {
        $this->bootRouter(['approvals' => ['enabled' => true]]);
        $this->inboundDm('bind me', false, 'm-1');

        $this->router->answerApproval('sess_fixture_1', 'ask_restart', 'once', ['userId' => 'peer-1', 'name' => 'P'], '', self::DM_KEY, 'text');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'fail-closed is not bypassed by the ask-first recovery path');
    }

    public function testTheExplicitOpenOptInIsTheDocumentedWideAnswerPath(): void
    {
        $nonce = $this->presentAsk(['approvals' => ['enabled' => true, 'open' => true]]);

        $this->router->answerByAskId('ask_9', 'once', ['userId' => 'peer-1', 'name' => 'P'], $nonce, self::DM_KEY, 'button');
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->respondSeen, 'approvals.open: true is the explicit opt-in and admits exactly as the old default did');
        self::assertSame('once', $this->serve->lastReply);
    }

    public function testBootPosturesAnnounceThemselvesContentFree(): void
    {
        $capture = static function (array &$rows): Log {
            return new Log(static function (string $line) use (&$rows): void {
                $rows[] = $line;
            });
        };
        /** @param list<string> $rows */
        $filter = static fn (array $rows, string $needle): array => \array_values(\array_filter($rows, static fn (string $r): bool => \str_contains($r, $needle)));

        $closedRows = [];
        new ConversationRouter($this->bridge, $this->map, $capture($closedRows), new TextSafety(), $this->loop, ['approvals' => ['enabled' => true]]);
        self::assertCount(1, $filter($closedRows, 'approvals_closed_no_roster'), 'the fail-closed default must announce itself exactly once at boot');
        self::assertSame([], $filter($closedRows, 'approvals_open_roster'), 'fail-closed is not the open posture — no open warning');

        $openRows = [];
        new ConversationRouter($this->bridge, $this->map, $capture($openRows), new TextSafety(), $this->loop, ['approvals' => ['enabled' => true, 'open' => true]]);
        self::assertCount(1, $filter($openRows, 'approvals_open_roster'), 'an opted-in empty roster is the open posture — it must say so once at boot');
        self::assertSame([], $filter($openRows, 'approvals_closed_no_roster'));

        $gatedRows = [];
        new ConversationRouter($this->bridge, $this->map, $capture($gatedRows), new TextSafety(), $this->loop, ['approvals' => ['enabled' => true, 'approvers' => ['boss']]]);
        self::assertSame([], $filter($gatedRows, 'approvals_open_roster'), 'a configured roster is not the open posture — no warning');
        self::assertSame([], $filter($gatedRows, 'approvals_closed_no_roster'), 'a configured roster is not the closed posture — no warning');

        $offRows = [];
        new ConversationRouter($this->bridge, $this->map, $capture($offRows), new TextSafety(), $this->loop, ['approvals' => ['enabled' => false]]);
        self::assertSame([], $filter($offRows, 'approvals_open_roster'), 'buttons-off posture is a presentation choice, not an open-roster boot warning');
        self::assertSame([], $filter($offRows, 'approvals_closed_no_roster'), 'buttons-off posture names no approvals wall either');
    }

    /** @param array<string,mixed> $policy */
    private function bootRouter(array $policy = []): void
    {
        $this->router = new ConversationRouter($this->bridge, $this->map, Log::silent(), new TextSafety(), $this->loop, $policy);
        $this->router->addChannel($this->face, 'default');

        $started = false;
        $this->serve->connect()->then(static function () use (&$started): void {
            $started = true;
        });
        for ($tick = 0; $tick < 20 && !$started; $tick++) {
            self::runFor($this->loop, 100);
        }
        if (!$started) {
            self::fail('serve handshake never admitted');
        }
    }

    /** @param array<string,mixed> $policy */
    private function presentAsk(array $policy = []): string
    {
        // The gate suite pins answer mechanics under the OPEN posture, which
        // D-1(b) made an explicit opt-in; the fail-closed default has its
        // own pins (testFailClosedDefault*).
        if ($policy === []) {
            $policy = ['approvals' => ['open' => true]];
        }
        $this->bootRouter($policy);
        $this->inboundDm('bind me', false, 'm-1');
        $this->pushSettled($this->envelope('permission.requested', 80, ['askId' => 'ask_9', 'tool' => 'Bash', 'arguments' => [], 'options' => ['once', 'reject']]));
        self::assertCount(1, $this->face->prompted);

        return $this->face->promptNonces['ask_9'] ?? '';
    }

    /** @param array<string,mixed> $data */
    private function envelope(string $type, ?int $seq, array $data): array
    {
        return ['sessionId' => 'sess_fixture_1', 'seq' => $seq, 'type' => $type, 'ts' => 1, 'durable' => $seq !== null, 'data' => $data];
    }

    private function pushSettled(array $envelope): void
    {
        $this->serve->pushEvent($envelope);
        self::runFor($this->loop, 250);
    }

    private function inboundDm(string $text, bool $isMention, string $inboundId): void
    {
        $this->router->inbound('discord', self::DM_KEY, ['channelId' => 'chan-9', 'messageId' => $inboundId], $text, $isMention, $inboundId);
        self::runFor($this->loop, 300);
    }

    private function assertContainsRefusal(): void
    {
        foreach ($this->face->delivered as $chunk) {
            if (\str_contains($chunk, \CandyCode\Bundles\Discord\Lang::t('channels.discord.approval.refused'))) {
                return;
            }
        }
        self::fail('expected the loud deny line delivered to the ask conversation; got: ' . \json_encode(\array_map(
            static fn (string $s): string => OutboundChunker::len($s) . 'b:' . \substr($s, 0, 40),
            $this->face->delivered,
        )));
    }

    private function assertContainsClosedNotice(): void
    {
        foreach ($this->face->delivered as $chunk) {
            if (\str_contains($chunk, \CandyCode\Bundles\Discord\Lang::t('channels.discord.approval.closed'))) {
                return;
            }
        }
        self::fail('expected the fail-closed deny line delivered to the ask conversation; got: ' . \json_encode(\array_map(
            static fn (string $s): string => OutboundChunker::len($s) . 'b:' . \substr($s, 0, 40),
            $this->face->delivered,
        )));
    }

    private static function runFor(LoopInterface $loop, int $ms): void
    {
        Settle::window($loop, $ms);
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir()) {
                @\rmdir($item->getPathname());
            } else {
                @\unlink($item->getPathname());
            }
        }
        @\rmdir($dir);
    }

    public function testEveryRawRestSendSiteCarriesARedactionToken(): void
    {
        // Asserted allowlist (discord-12): every DiscordAccount site that
        // puts channel content on the wire must carry, within a few lines,
        // either @redaction-choke (the text passed through safety->outbound)
        // or @allow-raw-send (an acknowledged fixed-string surface). A new
        // untokenised content send fails this test.
        $root = \dirname(__DIR__, 2) . '/src';
        $sites = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        for ($iterator->rewind(); $iterator->valid(); $iterator->next()) {
            $file = $iterator->current();
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $lines = \file($file->getPathname());
            foreach ($lines as $index => $line) {
                if (\preg_match('~->rest->(?:send\(|post\(.*/messages")~', (string) $line) !== 1) {
                    continue;
                }
                $window = \implode("\n", \array_slice($lines, \max(0, $index - 5), 6));
                self::assertMatchesRegularExpression(
                    '/@(?:redaction-choke|allow-raw-send)/',
                    $window,
                    \sprintf('%s:%d sends channel content without a redaction token', $file->getFilename(), $index + 1),
                );
                $sites[] = $file->getFilename() . ':' . ($index + 1);
            }
        }
        // 6th site (candy-discord-003, 2026-12-16): the media-settle failure
        // reply — a fixed-template Lang::t string riding safety->outbound.
        self::assertCount(6, $sites, 'the raw-send roster changed shape: ' . \implode(', ', $sites));
    }
}
