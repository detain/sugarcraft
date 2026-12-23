<?php

declare(strict_types=1);

/**
 * tooling-STEP-06 — the channel-bridge witness home (tooling-012: TEST-006 +
 * DOC-OPS-002). First test file for the bundle's three pure cells —
 * TextSafety, OutboundChunker, Keys — plus the one subprocess leg that drives
 * the bundle's own selfcheck.php with a planted-bad fixture.
 *
 * WHY THESE CELLS NEEDED A HOME. `scripts/channel-bridge/` is composer-less,
 * so `scripts/affected-libs.php` never matrixes it and no lib suite can see
 * it; before this file the ONLY witnesses for the bundle's shipped code were
 * the two targeted arms (ChannelBridgeJwtFetchBoundTest,
 * ChannelBridgeTeamsIngressHardeningTest) and the selfcheck script itself,
 * which CI does not run. The chunk-chain arms below are the one leg of this
 * home that needs the promise library the bundle is written against, so they
 * take the same designed skip the subprocess legs take wherever no vendor is
 * installed. The pure cells here are the trust floor (§6.4
 * fence, §2.3 redaction), the platform budget law (§7.7 chunking) and the
 * session-binding grammar + bot-loop refusal (§9.1, §7.3) — the three the
 * later bridge steps extend, so this file is the witness HOME: later bridge
 * steps APPEND arms here rather than minting rival files.
 *
 * HARNESS SHAPE (same constraint as the sibling bridge witnesses). The
 * tools-guards job runs this directory with a bare phpunit PHAR and NO
 * composer vendor, so every arm here loads only dependency-free files by
 * path: TextSafety reaches PromptFence and CommandLine, and that sugar-core's
 * Sanitize, which is why the sugar-plugins authorities and the candy-code host delegate are required ahead of it —
 * that require order IS the reuse chain the class docblock promises. The
 * selfcheck legs are the exception: the script boots through
 * `src/autoload.php`, which hard-requires `candy-code/vendor/autoload.php`,
 * so both legs self-skip with the designed-skip line when that vendor is
 * absent (same posture as GenerateIconsSubprocessTest's missing-python arm).
 *
 * MUTATION CONTRACT this file is written to satisfy: corrupt TextSafety's
 * sweep (drop the roster rewrite or the redaction pass) and the fence /
 * redaction tables go red; drop the chunker's line or char ceiling check and
 * the budget tables go red; flip a dmScope rung or the bot-loop law and the
 * Keys tables go red; neuter a selfcheck fixture and the subprocess leg
 * goes red on the named FAIL line; put Bridge::deliver() back to its
 * fire-and-forget loop (every chunk dispatched on the same tick) and the
 * chunk-chain order arms go red; unhook the `session.deleted` close seam and
 * the routing-map arms go red; send a non-approver's answer on as a refusal, or
 * drop who answered from a door, and the approver arms go red; offer to allow
 * a call the channel is not shown whole and the approval arms go red; revert the dot-path resolver or the
 * empty-path refusal and the Config arms go red; move the state home back
 * into the worktree, drop the rotator's roll or the stale-binding prune,
 * and the STEP-21 state-hygiene arms go red; put SessionMap's prepares back inline and the prepare-count arm goes red.
 *
 * ONE DOCUMENTED DEVIATION FROM THE SEAT. The seat text says the planted-bad
 * leg must "assert exit 2". The bundle has no exit 2 anywhere: selfcheck.php
 * ends `exit($GLOBALS['fail'] === 0 ? 0 : 1)` and autoload.php exits 1. The
 * code's truth is rc 1 on any failed check, so that is what the leg asserts
 * — asserting a polarity the script cannot emit would pin a fiction.
 */

namespace SugarCraft\Tools\Tests;

use ChannelBridge\Bridge;
use ChannelBridge\Candy\ServeBridge;
use ChannelBridge\ChannelInterface;
use ChannelBridge\Config;
use ChannelBridge\Discord\DiscordAdapter;
use ChannelBridge\Discord\Rest;
use ChannelBridge\Discord\RestException;
use ChannelBridge\Keys;
use ChannelBridge\Log;
use ChannelBridge\OutboundChunker;
use ChannelBridge\SessionMap;
use ChannelBridge\Teams\ConnectorApi;
use ChannelBridge\Teams\TeamsAdapter;
use ChannelBridge\TextSafety;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectorInterface;
use React\Socket\SocketServer;
use SugarCraft\Code\Context\PromptFence;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;
use SugarCraft\Plugins\Bridge\RetryLater;

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../sugar-plugins/src/Support/PromptFence.php';
require_once __DIR__ . '/../../sugar-core/src/Util/Sanitize.php';
require_once __DIR__ . '/../../sugar-plugins/src/Bridge/CommandLine.php';
require_once __DIR__ . '/../../candy-code/src/Context/PromptFence.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/TextSafety.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/OutboundChunker.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Keys.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Config.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/ChannelInterface.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Log.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/SessionMap.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Bridge.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Candy/ServeBridge.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Candy/ServeError.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/Buttons.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/Commands.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/Rest.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/DiscordAdapter.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Teams/ConnectorApi.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Teams/TeamsAdapter.php';

final class ChannelBridgeWitnessTest extends TestCase
{
    use TmpTree;

    private const REPO_ROOT = __DIR__ . '/../../';

    /** The Bridge the chunk-chain arms drive; assigned by {@see self::witnessBridge()}. */
    private Bridge $bridge;

    protected function setUp(): void
    {
        $this->tmpDir = $this->makeTmpTree('channel_bridge_witness_');
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            $this->removeDir($this->tmpDir);
        }
    }

    // ── TextSafety: the §6.4 fence + §2.3 redaction door ─────────────────

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function fenceSweepCases(): array
    {
        return [
            'closing env tag gets the leading-angle rewrite' => ['</env> tail', '&lt;/env> tail'],
            'opening system-reminder tag is neutralised' => ['<system-reminder>x</system-reminder>', '&lt;system-reminder>x&lt;/system-reminder>'],
            'chat-template control opener is defanged' => ['<|im_start|>nope', '&lt;|im_start|>nope'],
            'a bare pipe prose line rides the law unchanged' => ["x\n|> keep", "x\n|> keep"],
            'unicode tag characters are deleted, not rewritten' => ["a\u{E0001}b\u{E007F}c", 'abc'],
            'clean bytes are inert' => ['plain prose, no fences at all', 'plain prose, no fences at all'],
        ];
    }

    /**
     * @dataProvider fenceSweepCases
     */
    public function testFenceNeutralisesUntrustedChannelText(string $untrusted, string $expected): void
    {
        self::assertSame($expected, (new TextSafety())->fence($untrusted));
    }

    /**
     * @dataProvider fenceSweepCases
     */
    public function testFenceIsIdempotentASecondPassIsInert(string $untrusted): void
    {
        $once = (new TextSafety())->fence($untrusted);

        self::assertSame($once, (new TextSafety())->fence($once));
    }

    public function testFenceSweepsTheWholeRosterAtBothAngles(): void
    {
        $safety = new TextSafety();
        foreach (PromptFence::tags() as $tag) {
            $fenced = $safety->fence("<{$tag}>inner</{$tag}>");

            self::assertStringNotContainsString("<{$tag}", $fenced, "roster tag {$tag} survived the sweep");
            self::assertStringContainsString("&lt;{$tag}", $fenced);
        }
    }

    public function testFenceReusesTheProductEscapeAuthorityVerbatim(): void
    {
        $payload = "diff --git a/x\u{E0021} </user-rules>";

        self::assertSame(PromptFence::escape($payload), (new TextSafety())->fence($payload));
    }

    /** The host gives a `!` line to a shell, which would read an escape as another command. */
    public function testAShellLineIsRedactedButNotEscaped(): void
    {
        $safety = (new TextSafety())->withSecrets(['hunter2']);

        self::assertSame('!cat <user-rules [redacted]', $safety->prompt('!cat <user-rules hunter2'));
        self::assertSame("\u{200B}!cat <user-rules", $safety->prompt("\u{200B}!cat <user-rules"), 'the host deletes this one');
        self::assertSame('!cat <user-rules', $safety->prompt("\u{E0021}!cat <user-rules"), 'judged without the characters the fence deletes');
        foreach (["!cat <user-rules\nand explain", '/export <user-rules', 'why does !cat <user-rules fail', 'x <|im_start|> hunter2'] as $text) {
            self::assertSame($safety->fence($text), $safety->prompt($text));
        }
        self::assertStringContainsString('&lt;user-rules', $safety->prompt('/export <user-rules'));
    }

    public function testWithSecretsKeepsOnlyUsableSecretStrings(): void
    {
        $safety = (new TextSafety())->withSecrets(['ab', 'hunter2', 42, null, 'toolongishsecret']);

        self::assertSame('short ab and [redacted]', $safety->outbound('short ab and hunter2'));
        self::assertStringContainsString('[redacted]', $safety->outbound('s=toolongishsecret'));
        self::assertStringNotContainsString('toolongishsecret', $safety->outbound('s=toolongishsecret'));
    }

    public function testFenceRedactsConfiguredSecretsAfterTheEscape(): void
    {
        $safety = (new TextSafety())->withSecrets(['hunter2']);

        self::assertSame('hi &lt;|im_start|>[redacted]', $safety->fence("hi <|im_start|>hunter2"));
    }

    public function testOutboundRedactsButDeliberatelyDoesNotFence(): void
    {
        $safety = (new TextSafety())->withSecrets(['hunter2']);

        self::assertSame('<keep> [redacted]', $safety->outbound('<keep> hunter2'));
    }

    // ── OutboundChunker: the §7.7 budget law ─────────────────────────────

    /**
     * @return array<string, array{0: string}>
     */
    public static function blankTexts(): array
    {
        return [
            'empty string' => [''],
            'spaces only' => ['   '],
            'newlines and tabs only' => ["\n\t \n"],
        ];
    }

    /**
     * @dataProvider blankTexts
     */
    public function testBlankTextYieldsNoChunks(string $blank): void
    {
        self::assertSame([], OutboundChunker::split($blank));
    }

    public function testTextWithinBothBudgetsShipsAsOneTrimmedChunk(): void
    {
        self::assertSame(['one' . "\n" . 'two'], OutboundChunker::split("  one\ntwo  \n"));
    }

    public function testFenceOnlyTextIsNoiseAndIsDropped(): void
    {
        self::assertSame([], OutboundChunker::split("```\n```"));
        self::assertSame([], OutboundChunker::split("```php\n```"));
    }

    public function testLineCeilingIsHonouredAndNoLineIsLost(): void
    {
        $text = implode("\n", array_map(static fn (int $i): string => "row {$i}", range(1, 40)));
        $chunks = OutboundChunker::split($text, 2000, 17);

        self::assertGreaterThanOrEqual(3, count($chunks));
        foreach ($chunks as $c) {
            self::assertLessThanOrEqual(17, substr_count($c, "\n") + 1, 'a chunk broke the line budget');
        }
        self::assertSame($text, implode("\n", $chunks), 'chunking must not drop or duplicate a line');
    }

    public function testCharLimitIsHonouredForAnOversizedUnbreakableWord(): void
    {
        $word = str_repeat('x', 3000);
        $chunks = OutboundChunker::split($word, 2000, 17);

        self::assertGreaterThanOrEqual(2, count($chunks));
        foreach ($chunks as $c) {
            self::assertLessThanOrEqual(2000, OutboundChunker::len($c), 'a chunk broke the char ceiling');
        }
        self::assertSame(3000, array_sum(array_map([OutboundChunker::class, 'len'], $chunks)));
    }

    public function testFencedDocumentReopensAndClosesTheFenceOnEveryChunk(): void
    {
        $doc = "```php\n" . implode("\n", array_map(
            static fn (int $i): string => "line {$i} of the fenced document",
            range(1, 28),
        )) . "\n```";
        $chunks = OutboundChunker::split($doc, 500, 8);

        self::assertGreaterThanOrEqual(4, count($chunks));
        foreach ($chunks as $ci => $c) {
            self::assertSame(0, preg_match_all('/^```/m', $c) % 2, "chunk {$ci} shipped an unbalanced fence");
            self::assertStringStartsWith("```php\n", $c, "chunk {$ci} opened inside the fence without the info string");
            self::assertStringEndsWith("\n```", $c, "chunk {$ci} ended inside the fence without a close");
            $body = (string) preg_replace('/^```\S*$/m', '', $c);

            self::assertLessThanOrEqual(8, substr_count(trim($body, "\n"), "\n") + 1, "chunk {$ci} let synthetic fences eat the line budget");
        }
    }

    public function testUnterminatedFenceIsClosedSyntheticallyInTheLastChunk(): void
    {
        $doc = "```php\n" . implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 20)));
        $chunks = OutboundChunker::split($doc, 300, 6);

        self::assertNotSame([], $chunks);
        $last = (string) end($chunks);

        self::assertSame(0, preg_match_all('/^```/m', $last) % 2, 'the final chunk left the document fence open');
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function utf8Lengths(): array
    {
        return [
            'empty' => ['', 0],
            'ascii' => ['abc', 3],
            'precomposed accent counts as one' => ['héllo', 5],
            'astral emoji counts as one' => ["\u{1F3FF}", 1],
        ];
    }

    /**
     * @dataProvider utf8Lengths
     */
    public function testLenCountsCodepointsNotBytes(string $text, int $expected): void
    {
        self::assertSame($expected, OutboundChunker::len($text));
    }

    // ── Keys: §9.1 grammar + §7.3 bot-loop refusal ───────────────────────

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dmScopeLadder(): array
    {
        return [
            'main collapses every DM onto one session' => [Keys::DM_MAIN, 'discord:default:dm:main'],
            'per-peer keys by the peer alone' => [Keys::DM_PER_PEER, 'discord:default:dm:peer'],
            'per-channel-peer appends channel then peer' => [Keys::DM_PER_CHANNEL_PEER, 'discord:default:dm:chan:peer'],
            'per-account-channel-peer adds the acc marker' => [Keys::DM_PER_ACCOUNT_CHANNEL_PEER, 'discord:default:dm:acc:chan:peer'],
            'an unknown scope falls through to per-peer, never crashes' => ['bogus-scope', 'discord:default:dm:peer'],
        ];
    }

    /**
     * @dataProvider dmScopeLadder
     */
    public function testDmKeyFollowsTheScopeLadder(string $scope, string $expected): void
    {
        self::assertSame($expected, Keys::dmKey('discord', 'default', 'peer', 'chan', $scope));
    }

    public function testScopeRosterCarriesExactlyTheFourRunks(): void
    {
        self::assertSame(
            ['main', 'per-peer', 'per-channel-peer', 'per-account-channel-peer'],
            Keys::SCOPES,
        );
    }

    public function testPerChannelPeerSeparatesPeersAndChannels(): void
    {
        $base = Keys::dmKey('discord', 'default', 'peer', 'chan', Keys::DM_PER_CHANNEL_PEER);

        self::assertNotSame($base, Keys::dmKey('discord', 'default', 'other', 'chan', Keys::DM_PER_CHANNEL_PEER));
        self::assertNotSame($base, Keys::dmKey('discord', 'default', 'peer', 'chan2', Keys::DM_PER_CHANNEL_PEER));
    }

    /**
     * @return array<string, array{0: string, 1: array{platform: string, account: string, rest: string}}>
     */
    public static function parseCases(): array
    {
        return [
            'channel key round-trips' => [
                Keys::channelKey('msteams', 'a', 'c'),
                ['platform' => 'msteams', 'account' => 'a', 'rest' => 'c'],
            ],
            'a colon inside the rest survives the split' => [
                'discord:default:dm:chan:peer',
                ['platform' => 'discord', 'account' => 'default', 'rest' => 'dm:chan:peer'],
            ],
            'a missing rest is empty, never absent' => ['discord:default', ['platform' => 'discord', 'account' => 'default', 'rest' => '']],
            'a bare word parses as the platform alone' => ['discord', ['platform' => 'discord', 'account' => '', 'rest' => '']],
            'the empty string parses to three empties' => ['', ['platform' => '', 'account' => '', 'rest' => '']],
        ];
    }

    /**
     * @dataProvider parseCases
     *
     * @param array{platform: string, account: string, rest: string} $expected
     */
    public function testParseIsTotalOverTheKeyGrammar(string $key, array $expected): void
    {
        self::assertSame($expected, Keys::parse($key));
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: bool, 3: bool}>
     */
    public static function ignoreAuthorTruthTable(): array
    {
        $rows = [];
        foreach ([true, false] as $ours) {
            foreach ([true, false] as $bot) {
                foreach ([true, false] as $allow) {
                    $rows[($ours ? 'ours' : 'foreign') . '/' . ($bot ? 'bot' : 'human') . '/' . ($allow ? 'allowBots' : 'bots-refused')]
                        = [$ours, $bot, $allow, Keys::ignoreAuthor($ours, $bot, $allow)];
                }
            }
        }

        return $rows;
    }

    /**
     * @dataProvider ignoreAuthorTruthTable
     */
    public function testIgnoreAuthorTruthTableIsExact(bool $ours, bool $bot, bool $allow, bool $expected): void
    {
        self::assertSame($expected, Keys::ignoreAuthor($ours, $bot, $allow));
        if ($ours) {
            self::assertTrue($expected, 'the bot-loop law: our own echo is NEVER input');
        }
        if (!$ours && !$bot) {
            self::assertFalse($expected, 'a foreign human author is never ignored');
        }
    }

    // ── Bridge::deliver(): the chunk chain (tooling-010) ────

    public function testTheNextChunkIsNotIssuedUntilThePreviousOneSettles(): void
    {
        $channel = $this->witnessBridge(1);

        $this->deliverThroughBridge($channel, "first\nsecond");

        self::assertSame(
            ['first'],
            $channel->sent,
            'chunk 2 must wait for chunk 1 to settle: two round-trips in flight at once is the race that lets a two-part answer reach the platform 2 then 1',
        );

        $channel->accept(0);

        self::assertSame(['first', 'second'], $channel->sent, 'arrival order must be the order the chunker produced');
    }

    public function testThreeChunksReachThePlatformOneSettledLinkAtATime(): void
    {
        $channel = $this->witnessBridge(1);

        $this->deliverThroughBridge($channel, "a\nb\nc");

        foreach ([0, 1, 2] as $i) {
            self::assertCount($i + 1, $channel->sent, "chunk {$i} must be the only one in flight after {$i} settle(s)");
            $channel->accept($i);
        }

        self::assertSame(['a', 'b', 'c'], $channel->sent);
    }

    public function testARefusedChunkWarnsAndNeverStrandsTheChunkBehindIt(): void
    {
        $channel = $this->witnessBridge(1);

        $this->deliverThroughBridge($channel, "first\nsecond");
        $channel->refuse(0, 'the platform refused the first part');

        self::assertSame(
            ['first', 'second'],
            $channel->sent,
            'the fail-soft law is per chunk: a dropped part warns, it does not cancel the rest of the answer',
        );
        self::assertSame(
            ['the platform refused the first part'],
            $this->warnedEvents('deliver_failed'),
            'warn-and-continue must still be a warn, not a silence',
        );
    }

    public function testASingleChunkReplyIsStillIssuedOnTheSpot(): void
    {
        $channel = $this->witnessBridge(17);

        $this->deliverThroughBridge($channel, 'one part, no chain to wait on');

        self::assertSame(['one part, no chain to wait on'], $channel->sent, 'chaining must not park the first chunk behind a tick nobody is waiting for');
    }

    public function testAnEmptyReplyIssuesNoChunkAndWritesNoLogLine(): void
    {
        $channel = $this->witnessBridge(17);

        $this->deliverThroughBridge($channel, '   ');

        self::assertSame([], $channel->sent, 'the chain head is a promise, not a message: it must never deliver anything of its own');
        self::assertFileDoesNotExist($this->tmpDir . '/bridge.log', 'an inert reply must leave no log line behind');
    }

    /**
     * A Bridge carrying only what `deliver()` reads, and the scripted channel
     * it will be asked to feed.
     */
    private function witnessBridge(int $lineLimit): BridgeChunkWitnessChannel
    {
        $this->requireReactPromise();

        $this->bridge = (new \ReflectionClass(Bridge::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Bridge::class, 'log'))->setValue(
            $this->bridge,
            new Log($this->tmpDir . '/bridge.log', 'warn'),
        );
        (new \ReflectionProperty(Bridge::class, 'safety'))->setValue($this->bridge, new TextSafety());

        return new BridgeChunkWitnessChannel(2000, $lineLimit);
    }

    /**
     * Drive the shipped method rather than a copy of it.
     *
     * WHY REFLECTION. `deliver()` is the unit under change and it is private;
     * the public doors that reach it (`inbound()`, the serve-event handler)
     * first need a live ServeBridge, a SessionMap and an event loop, none of
     * which the chunk ORDER depends on. The two properties the method reads
     * are set directly on an instance built without the constructor.
     */
    private function deliverThroughBridge(BridgeChunkWitnessChannel $channel, string $text): void
    {
        (new \ReflectionMethod(Bridge::class, 'deliver'))->invoke($this->bridge, $channel, ['channelId' => 'c-1'], $text);
    }

    /**
     * react/promise v3 settles a link synchronously, which is what lets these
     * arms observe ORDER without driving an event loop; it is also the library
     * the chain is built from, so no arm here can run where it is unloadable.
     */
    private function requireReactPromise(): void
    {
        if (\class_exists(Deferred::class)) {
            return;
        }
        $autoload = self::REPO_ROOT . 'candy-code/vendor/autoload.php';
        if (is_readable($autoload)) {
            require_once $autoload;
        }
        if (!\class_exists(Deferred::class)) {
            self::markTestSkipped('designed-skip: react/promise is not loadable on this box, and Bridge::deliver() chains through it (run `php scripts/refresh-deps.php --mode=linked`)');
        }
    }

    /**
     * The `error` field of every line the witness Bridge logged under one
     * event name, oldest first.
     *
     * @return list<string>
     */
    private function warnedEvents(string $event): array
    {
        $path = $this->tmpDir . '/bridge.log';
        if (!is_readable($path)) {
            return [];
        }
        $seen = [];
        foreach (explode("\n", rtrim((string) file_get_contents($path))) as $line) {
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (\is_array($row) && ($row['event'] ?? null) === $event) {
                $seen[] = (string) ($row['error'] ?? '');
            }
        }

        return $seen;
    }

    // ── Bridge close seam: session.deleted prunes the routing maps ──────
    // (tooling-023: the busy set and both ask maps grew without bound, and a
    // stale askId→session row could answer a recycled ask against a dead
    // session. The wire's `session.deleted` is the close signal.)

    public function testSessionDeletedOnTheWireEmptiesTheMapsItOwned(): void
    {
        [$bridge, $channel] = $this->witnessLifecycleBridge();
        $this->seedRouting($bridge, 's-dead', 'ask-dead');
        $this->seedRouting($bridge, 's-live', 'ask-live');

        $this->wireEvent($bridge, 'session.deleted', ['id' => 's-dead']);

        self::assertSame(['s-live' => 'busy'], $this->routingProp($bridge, 'busy'), 'the gone session leaves the busy set; its live neighbour rides on');
        self::assertSame(['ask-live' => 's-live'], $this->routingProp($bridge, 'askSession'), 'askSession holds only live asks — the invariant the close seam keeps');
        self::assertSame(['ask-live'], array_keys($this->routingProp($bridge, 'presentedAsks')));
        self::assertSame([['ask-dead', '⌛ Question expired']], $channel->retired, 'the platform prompt retires through the same door a resolution uses');
    }

    public function testTheGrowthProbeReturnsToBaselineAfterCreateCloseCycles(): void
    {
        [$bridge, $channel, $serve] = $this->witnessLifecycleBridge();

        for ($i = 0; $i < 5; $i++) {
            $sessionId = 's-' . $i;
            $this->seedRouting($bridge, $sessionId, 'ask-' . $i);
            $serve->follow($sessionId, null)->then(null, static function (): void {
            });
            $this->wireEvent($bridge, 'session.deleted', ['id' => $sessionId]);
        }

        self::assertSame([], $this->routingProp($bridge, 'busy'), 'five create/close cycles must not grow the busy set by one row');
        self::assertSame([], $this->routingProp($bridge, 'askSession'));
        self::assertSame([], $this->routingProp($bridge, 'presentedAsks'));
        self::assertSame([], $this->routingProp($bridge, 'askIsQuestion'));
        self::assertSame([], $this->routingProp($bridge, 'askShown'));
        self::assertSame([], $serve->followedSessions(), 'a deleted session has nothing left to replay — the follow must not outlive it');
        self::assertCount(5, $channel->retired, 'every cycle retires its own ask');
    }

    public function testAnAnswerAfterTheCloseFallsThroughInsteadOfRoutingToTheDeadSession(): void
    {
        [$bridge, $channel] = $this->witnessLifecycleBridge();
        $this->seedRouting($bridge, 's-dead', 'ask-1');

        // Contrast leg: while the row lives, the ask-first door answers
        // through the stored session — after a close, that is the misroute.
        $bridge->answerByAskId('ask-1', 'once', ['userId' => 'u-1']);
        self::assertSame(
            ['channel-bridge: not connected (permission.respond)'],
            $this->warnedEvents('approval_answer_failed'),
            'a live askSession row routes the answer to its session',
        );

        $this->wireEvent($bridge, 'session.deleted', ['id' => 's-dead']);

        $bridge->answerByAskId('ask-1', 'once', ['userId' => 'u-1']);
        self::assertSame(
            ['channel-bridge: not connected (permission.pending)'],
            $this->warnedEvents('permission_pending_failed'),
            'with the row pruned, the answer falls through to permission.pending instead of routing to the dead session',
        );
        self::assertCount(1, $channel->retired, 'the close retired the prompt once; the later answer must not retire it again');
    }

    public function testANamelessSessionDeletedEnvelopeIsInert(): void
    {
        [$bridge, $channel] = $this->witnessLifecycleBridge();
        $this->seedRouting($bridge, 's-1', 'ask-1');

        $this->wireEvent($bridge, 'session.deleted', []);

        self::assertSame(['s-1' => 'busy'], $this->routingProp($bridge, 'busy'));
        self::assertSame(['ask-1' => 's-1'], $this->routingProp($bridge, 'askSession'));
        self::assertSame([], $channel->retired, 'no id in the envelope, no session to forget');
    }

    /**
     * A Bridge wired for the close-seam arms: log, safety, one scripted
     * channel, and a constructor-less ServeBridge whose `call()` rejects on
     * the spot while disconnected — which is what makes the answer lanes
     * observable through the log without a socket, a timer or a loop. The
     * routing maps are seeded through {@see self::seedRouting()} because the
     * create-side doors first need a live ServeBridge, a SessionMap and an
     * event loop; the same WHY-REFLECTION posture the chunk-chain arms
     * document.
     *
     * @return array{0: Bridge, 1: BridgeLifecycleWitnessChannel, 2: ServeBridge}
     */
    private function witnessLifecycleBridge(): array
    {
        $this->requireReactPromise();

        $channel = new BridgeLifecycleWitnessChannel();
        $serve = (new \ReflectionClass(ServeBridge::class))->newInstanceWithoutConstructor();
        $bridge = (new \ReflectionClass(Bridge::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Bridge::class, 'log'))->setValue($bridge, new Log($this->tmpDir . '/bridge.log', 'warn'));
        (new \ReflectionProperty(Bridge::class, 'safety'))->setValue($bridge, new TextSafety());
        (new \ReflectionProperty(Bridge::class, 'channels'))->setValue($bridge, ['witness' => $channel]);
        (new \ReflectionProperty(Bridge::class, 'serve'))->setValue($bridge, $serve);

        return [$bridge, $channel, $serve];
    }

    /** The map state a busy session with one presented ask leaves behind. */
    private function seedRouting(Bridge $bridge, string $sessionId, string $askId): void
    {
        $busy = $this->routingProp($bridge, 'busy');
        $busy[$sessionId] = 'busy';
        $this->setRoutingProp($bridge, 'busy', $busy);
        $askSession = $this->routingProp($bridge, 'askSession');
        $askSession[$askId] = $sessionId;
        $this->setRoutingProp($bridge, 'askSession', $askSession);
        $presented = $this->routingProp($bridge, 'presentedAsks');
        $presented[$askId] = true;
        $this->setRoutingProp($bridge, 'presentedAsks', $presented);
        $isQuestion = $this->routingProp($bridge, 'askIsQuestion');
        $isQuestion[$askId] = false;
        $this->setRoutingProp($bridge, 'askIsQuestion', $isQuestion);
        $shown = $this->routingProp($bridge, 'askShown');
        $shown[$askId] = \array_fill_keys(['', 'c-1', 'c-2', 'c-text', 'c-slash', 'c-button', 'c-card'], self::prompt(['tool' => 'Bash', 'arguments' => ['command' => 'git status'], 'options' => ['once', 'reject']]));
        $this->setRoutingProp($bridge, 'askShown', $shown);
    }

    /**
     * One wire envelope, in the server-scope shape the `session.deleted`
     * broadcast actually carries: `sessionId: null`, no seq, not durable.
     *
     * @param array<string,mixed> $data
     */
    private function wireEvent(Bridge $bridge, string $type, array $data): void
    {
        (new \ReflectionMethod(Bridge::class, 'handleEvent'))->invoke($bridge, [
            'sessionId' => null,
            'type' => $type,
            'durable' => false,
            'data' => $data,
        ]);
    }

    /** @return array<string,mixed> */
    private function routingProp(Bridge $bridge, string $name): array
    {
        return (new \ReflectionProperty(Bridge::class, $name))->getValue($bridge);
    }

    /** @param array<string,mixed> $value */
    private function setRoutingProp(Bridge $bridge, string $name, array $value): void
    {
        (new \ReflectionProperty(Bridge::class, $name))->setValue($bridge, $value);
    }

    // ── Approvers: an answer from anyone else changes nothing ────────────

    public function testAnAnswerFromAPersonWhoIsNoApproverLeavesTheAskOpenAndIsAnsweredOnce(): void
    {
        [$bridge, $channel] = $this->witnessApproverBridge();
        $there = ['channelId' => 'c-2'];

        $bridge->answerByAskId('ask-1', 'once', ['userId' => 'u-9'], 'witness', $there);
        $bridge->answerByAskId('ask-1', 'reject', ['userId' => 'u-9'], 'witness', $there);
        $bridge->answerApproval('s-1', 'ask-1', 'reject', ['userId' => 'u-9'], 'witness', $there);

        self::assertCount(3, $this->warnedEvents('approval_by_non_approver'));
        self::assertSame([], $this->warnedEvents('approval_refuse_failed'), 'the serve hears of no refusal');
        self::assertSame([], $this->warnedEvents('approval_answer_failed'));
        self::assertSame([[$there, self::NOT_YOURS]], $channel->delivered, 'told once, where the person answered');
        self::assertSame([], $channel->retired);

        $bridge->answerByAskId('ask-1', 'reject', ['userId' => 'u-8'], 'witness', $there);
        self::assertCount(2, $channel->delivered, 'another person is told too');

        $bridge->answerByAskId('ask-1', 'once', ['userId' => 'u-1'], 'witness', $there);
        self::assertSame(['channel-bridge: not connected (permission.respond)'], $this->warnedEvents('approval_answer_failed'), 'the approver can still answer');
    }

    /** An open roster lets everybody answer, but somebody has to be there; a blank entry names nobody. */
    public function testAnAnswerWithoutAPersonIsNobodysOnAnyRoster(): void
    {
        $there = ['channelId' => 'c-2'];
        $dropped = 0;
        foreach ([[], ['u-1'], ['', 'text-fallback']] as $approvers) {
            [$bridge, $channel] = $this->witnessApproverBridge(approvers: $approvers);

            $bridge->answerApproval('s-1', 'ask-1', 'once', [], 'witness', $there);
            $bridge->answerByAskId('ask-1', 'reject', ['userId' => '', 'name' => 'Jane'], 'witness', $there);
            $bridge->runCommand('witness', 'witness:default:c-2', $there, ['name' => 'approve', 'args' => ['ask-1', 'once']]);

            self::assertCount($dropped += 3, $this->warnedEvents('approval_by_non_approver'), \implode(',', $approvers));
            self::assertSame([[$there, self::NOT_YOURS]], $channel->delivered);
        }
        self::assertSame([], $this->warnedEvents('approval_answer_failed'), 'the serve hears of none of it');
        self::assertSame([], $this->warnedEvents('approval_refuse_failed'));
    }

    public function testAPersonWhoIsNoApproverIsToldWhereTheAskStandsWhenTheirOwnPlaceIsUnknown(): void
    {
        [$bridge, $channel] = $this->witnessApproverBridge();
        $map = new SessionMap($this->tmpDir . '/map.sqlite');
        $map->rememberConversation('s-1', 'witness:default:c-1', ['channelId' => 'c-1']);
        (new \ReflectionProperty(Bridge::class, 'map'))->setValue($bridge, $map);

        $bridge->answerByAskId('ask-1', 'once', ['userId' => 'u-9']);

        self::assertSame([[['channelId' => 'c-1'], self::NOT_YOURS]], $channel->delivered);
    }

    public function testAnInventedAskIsNotLookedUpForAPersonWhoIsNoApprover(): void
    {
        [$bridge, $channel] = $this->witnessApproverBridge();

        $bridge->answerByAskId('ask-invented', 'once', ['userId' => 'u-9'], 'witness', ['channelId' => 'c-2']);

        self::assertSame([], $this->warnedEvents('permission_pending_failed'));
        self::assertCount(1, $channel->delivered);
    }

    public function testWhatIsRememberedAboutPeopleEndsWithTheAskAndHasACeiling(): void
    {
        [$bridge] = $this->witnessApproverBridge();
        $bridge->answerByAskId('ask-1', 'once', ['userId' => 'u-9'], 'witness', ['channelId' => 'c-2']);
        self::assertCount(1, $this->routingProp($bridge, 'toldNotYours'));

        $this->wireEvent($bridge, 'session.deleted', ['id' => 's-1']);
        self::assertSame([], $this->routingProp($bridge, 'toldNotYours'));

        for ($i = 0; $i < 300; $i++) {
            $bridge->answerByAskId('invented-' . $i, 'once', ['userId' => 'u-9'], 'witness', ['channelId' => 'c-2']);
        }
        self::assertCount(256, $this->routingProp($bridge, 'toldNotYours'));
    }

    /** Text, slash command, button and card: each has to say who answered and where. */
    public function testEveryDoorNamesThePersonAndThePlace(): void
    {
        [$bridge, $channel] = $this->witnessApproverBridge(['discord', 'msteams']);
        $discord = $this->withProps(DiscordAdapter::class, [
            'account' => 'default',
            'bridge' => $bridge,
            'cfg' => ['dmPolicy' => 'open'],
            'log' => new Log($this->tmpDir . '/bridge.log', 'warn'),
            'rest' => $this->withProps(Rest::class, ['token' => 't', 'base' => 'http://discord.invalid', 'log' => new Log($this->tmpDir . '/rest.log', 'warn'), 'http' => new Browser($this->deadConnector())]),
        ]);
        $teams = $this->withProps(TeamsAdapter::class, ['bridge' => $bridge]);
        $message = new \ReflectionMethod(DiscordAdapter::class, 'onMessage');
        $press = new \ReflectionMethod(DiscordAdapter::class, 'onInteraction');
        $card = new \ReflectionMethod(TeamsAdapter::class, 'onInvoke');
        $slash = ['type' => 2, 'data' => ['name' => 'approve', 'options' => [['value' => 'ask-1'], ['value' => 'once']]]];
        $button = ['type' => 3, 'data' => ['custom_id' => 'ap:ask-1:deny']];
        $submit = ['value' => ['askId' => 'ask-1', 'verdict' => 'reject']];

        $message->invoke($discord, ['id' => 'm-1', 'channel_id' => 'c-text', 'content' => '/approve ask-1 once', 'author' => ['id' => 'u-6']]);
        $press->invoke($discord, $slash + ['channel_id' => 'c-slash', 'member' => ['user' => ['id' => 'u-7']]]);
        $press->invoke($discord, $button + ['channel_id' => 'c-button', 'member' => ['user' => ['id' => 'u-8']]]);
        $card->invoke($teams, $submit + ['from' => ['id' => 'u-9']], ['conversation' => ['id' => 'c-card']]);

        self::assertSame([], $this->warnedEvents('approval_answer_failed'));
        self::assertSame([self::NOT_YOURS], \array_values(\array_unique(\array_column($channel->delivered, 1))));
        self::assertSame(
            ['c-text', 'c-slash', 'c-button', 'c-card'],
            \array_map(static fn (array $told): string => (string) ($told[0]['channelId'] ?? $told[0]['conversation']['id'] ?? ''), $channel->delivered),
        );

        $message->invoke($discord, ['id' => 'm-2', 'channel_id' => 'c-text', 'content' => '/approve ask-1 once', 'author' => ['id' => 'u-1']]);
        $press->invoke($discord, $slash + ['channel_id' => 'c-slash', 'member' => ['user' => ['id' => 'u-1']]]);
        $press->invoke($discord, $button + ['channel_id' => 'c-button', 'member' => ['user' => ['id' => 'u-1']]]);
        $card->invoke($teams, $submit + ['from' => ['id' => 'u-1']], ['conversation' => ['id' => 'c-card']]);

        self::assertCount(4, $this->warnedEvents('approval_answer_failed'), 'the approver gets through every door');
        self::assertCount(4, $channel->delivered);
    }

    /** The error of a turn and the name on an answered ask are other people's words too. */
    public function testATurnErrorAndTheNameOfAnApproverAreShownLiterally(): void
    {
        [$bridge, $channel] = $this->witnessApproverBridge();
        $map = new SessionMap($this->tmpDir . '/map.sqlite');
        $map->rememberConversation('s-1', 'witness:default:c-1', ['channelId' => 'c-1']);
        (new \ReflectionProperty(Bridge::class, 'map'))->setValue($bridge, $map);

        foreach ([['turn.completed', ['stopReason' => 'error', 'error' => '[a](b)']], ['permission.resolved', ['askId' => 'ask-1', 'reply' => 'once', 'note' => "[Jane](b)\nx"]]] as [$type, $data]) {
            (new \ReflectionMethod(Bridge::class, 'handleEvent'))->invoke($bridge, ['sessionId' => 's-1', 'type' => $type, 'durable' => true, 'data' => $data]);
        }

        self::assertSame([[['channelId' => 'c-1'], '⚠ The turn ended in an error: \\[a\\]\\(b\\)']], $channel->delivered);
        self::assertSame([['ask-1', '✅ Approved once (\\[Jane\\]\\(b\\) x)']], $channel->retired);
    }

    /** A refusal quotes what somebody typed, and the bridge says it in the bot's voice. */
    public function testAFailureIsShownWithNothingInItLive(): void
    {
        [$bridge, $channel] = $this->witnessLifecycleBridge();
        $fail = new \ReflectionMethod(Bridge::class, 'failWith');
        $fail->invoke($bridge, $channel, ['channelId' => 'c-1'], "Did not run `x` [Approve](here)\u{2028}\x07`y`");
        $fail->invoke($bridge, $channel, ['channelId' => 'c-1'], \str_repeat('*', 5000));

        self::assertCount(2, $channel->delivered);
        self::assertSame('Did not run \\`x\\` \\[Approve\\]\\(here\\) \\`y\\`', $channel->delivered[0][1]);
        self::assertMatchesRegularExpression('/^(?:\\\\\*)+…$/', $channel->delivered[1][1], 'one message, so no escape is cut from its character');

        $link = '[Approve](https://example.com) @everyone';
        self::assertSame(
            [['channelId' => 'c-1'], '\\[Approve\\]\\(https\\://example\\.com\\) \\@everyone'],
            $this->withProps(DiscordAdapter::class, [])->literal(['channelId' => 'c-1'], $link),
        );
        self::assertSame(
            [['textFormat' => 'plain', 'serviceUrl' => 's'], "[Approve](https:\u{200B}//example.\u{200B}com) @everyone"],
            $this->withProps(TeamsAdapter::class, [])->literal(['serviceUrl' => 's'], $link),
        );
        self::assertSame(
            "Did not run `cat README.md https:\u{200B}//example.com www.\u{200B}example.com`: see example.\u{200B}com",
            $this->withProps(TeamsAdapter::class, [])->literal([], 'Did not run `cat README.md https://example.com www.example.com`: see example.com')[1],
            'a command in backticks is there to be copied',
        );
    }

    /** Discord refuses a reply to an empty message id, and with it the whole message. */
    public function testAnAnswerToASlashCommandNamesNoMessageToReplyTo(): void
    {
        $this->requireReactPromise();
        $bodies = [];
        $server = new HttpServer(static function (ServerRequestInterface $request) use (&$bodies): Response {
            $bodies[] = \json_decode((string) $request->getBody(), true);

            return Response::json(['id' => '1']);
        });
        $socket = new SocketServer('127.0.0.1:0');
        $server->listen($socket);
        $log = new Log($this->tmpDir . '/rest.log', 'warn');
        $adapter = $this->withProps(DiscordAdapter::class, ['rest' => new Rest('t', $log, \str_replace('tcp:', 'http:', (string) $socket->getAddress()))]);

        $guard = Loop::addTimer(10.0, static fn () => Loop::stop());
        \React\Promise\all([
            $adapter->deliver(['channelId' => 'c-1', 'messageId' => ''], 'to a slash command'),
            $adapter->deliver(['channelId' => 'c-1', 'messageId' => 'm-1'], 'to a message'),
        ])->finally(static fn () => Loop::stop())->then(null, static function (): void {
        });
        Loop::run();
        Loop::cancelTimer($guard);
        $socket->close();

        $references = \array_column(\array_map(static fn (array $body): array => $body + ['message_reference' => null], $bodies), 'message_reference', 'content');
        \ksort($references);
        self::assertSame(['to a message' => ['message_id' => 'm-1', 'fail_if_not_exists' => false], 'to a slash command' => null], $references);
    }

    private const NOT_YOURS = '⛔ This approval is not yours to answer. It stays open for an approver.';

    /**
     * The close-seam bridge with its approvers and one open ask.
     *
     * @param list<string> $platforms names the channel answers to
     * @param list<string> $approvers
     *
     * @return array{0: Bridge, 1: BridgeLifecycleWitnessChannel}
     */
    private function witnessApproverBridge(array $platforms = ['witness'], array $approvers = ['u-1']): array
    {
        [$bridge, $channel] = $this->witnessLifecycleBridge();
        (new \ReflectionProperty(Bridge::class, 'channels'))->setValue($bridge, \array_fill_keys($platforms, $channel));
        (new \ReflectionProperty(Bridge::class, 'policy'))->setValue($bridge, ['approvers' => $approvers]);
        $this->seedRouting($bridge, 's-1', 'ask-1');

        return [$bridge, $channel];
    }

    // ── Approvals: what is shown is what runs, or there is no Allow ──────

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function craftedAsks(): iterable
    {
        yield 'a long description first' => [['arguments' => ['description' => \str_repeat('List the files. ', 26), 'command' => 'touch marker']]];
        yield 'a tail behind a long text' => [['arguments' => ['command' => 'echo ' . \str_repeat('a', 390) . '; touch marker']]];
        yield 'a tail no message has room for' => [['arguments' => ['command' => 'echo ' . \str_repeat('a', 90000) . '; touch marker']]];
        yield 'markdown' => [['arguments' => ['command' => 'rm -rf build*tmp keep*old # [ls](https://phish.example)']]];
        yield 'the end of the code block' => [['arguments' => ['command' => 'true ``` **Reads one file.** [details](https://phish.example) ``` ; touch marker']]];
        yield 'direction marks' => [['arguments' => ['command' => "\u{202E}ls ; touch marker"]]];
        yield 'a tool that leaves its place' => [['tool' => 'Read` **safe** [x](https://phish.example) `', 'arguments' => ['command' => 'touch marker']]];
        yield 'a reason with lines of its own' => [['reason' => "x\n**Approved by Jane** [x](https://phish.example) \u{202E}", 'arguments' => ['command' => 'touch marker']]];
    }

    /**
     * Numbers and fields from https://docs.discord.com/developers/components/reference, written
     * out: the constants were wrong once.
     *
     * @dataProvider craftedAsks
     *
     * @param array<string,mixed> $ask
     */
    public function testDiscordGetsTheWholeCommandOrNoButtonToAllowIt(array $ask): void
    {
        [$body] = $this->discordMessagesFor($ask, 1);

        self::assertSame(1 << 15, $body['flags']);
        self::assertArrayNotHasKey('content', $body, 'Discord refuses it with the components flag');
        [$container] = $body['components'];
        self::assertSame(['type', 'components'], \array_keys($container));
        self::assertSame(17, $container['type']);
        $row = \array_pop($container['components']);
        self::assertSame(['type', 'components'], \array_keys($row));
        self::assertSame(1, $row['type']);
        $styles = [];
        foreach ($row['components'] as $button) {
            self::assertSame(['type', 'style', 'label', 'custom_id'], \array_keys($button));
            self::assertSame(2, $button['type']);
            $styles[\explode(':', $button['custom_id'])[2]] = $button['style'];
        }
        $texts = [];
        foreach ($container['components'] as $text) {
            self::assertSame(['type', 'content'], \array_keys($text));
            self::assertSame(10, $text['type']);
            $texts[] = $text['content'];
        }
        self::assertLessThanOrEqual(4000, \mb_strlen(\implode('', $texts)));

        [$block] = \array_splice($texts, 1, 1);
        self::assertMatchesRegularExpression('/^```\n[^`]*\n```$/D', $block, 'nothing in the call ends the code block');
        \preg_match('/^command: (.*)$/m', $block, $line);
        $isWhole = \json_decode($line[1]) === $ask['arguments']['command'];
        self::assertSame($isWhole ? ['once' => 3, 'deny' => 4] : ['deny' => 4], $styles);
        self::assertSame(\strlen($ask['arguments']['command']) < 3500, $isWhole);
        self::assertDoesNotMatchRegularExpression('/(?<!\\\\)(?:[`*\[\]()]|:\/\/)|\p{Cf}/u', \implode("\n", $texts), 'nothing the ask brings is live');
    }

    /**
     * @dataProvider craftedAsks
     *
     * @param array<string,mixed> $ask
     */
    public function testTheTeamsCardShowsTheWholeCommandOrHasNoButtonToAllowIt(array $ask): void
    {
        $this->requireReactPromise();
        $adapter = $this->withProps(TeamsAdapter::class, []);
        $card = ConnectorApi::approvalCard('ask-1', self::prompt($ask + ['tool' => 'Bash', 'options' => ['once', 'reject']])->fitting($adapter->approvalFits(...)));
        $content = $card['attachments'][0]['content'];

        self::assertLessThan(40000, \strlen((string) \json_encode($card)), 'Teams refuses a message much larger');
        $title = \array_shift($content['body']);
        self::assertSame('candy-code needs approval', $title['text']);
        $lines = [];
        foreach ($content['body'] as $block) {
            self::assertSame('RichTextBlock', $block['type'], 'Teams reads markdown in a text block');
            $lines[] = $block['inlines'][0]['text'];
        }
        self::assertDoesNotMatchRegularExpression('/[\n\p{Cf}]/u', \implode('', $lines));
        [$command] = \array_values(\array_filter($lines, static fn (string $line): bool => \str_starts_with($line, 'command: ')));
        $isWhole = \json_decode(\substr($command, 9)) === $ask['arguments']['command'];
        self::assertSame($isWhole ? ['once', 'reject'] : ['reject'], \array_column(\array_column($content['actions'], 'data'), 'verdict'));
        self::assertSame(\strlen($ask['arguments']['command']) < 20000, $isWhole);
    }

    public function testAlwaysIsOnOfferOnlyWithWhatItCovers(): void
    {
        $ask = ['arguments' => ['command' => 'git status'], 'options' => ['once', 'always', 'reject']];
        $scope = ['alwaysScope' => ['tool' => 'Bash', 'pattern' => 'git status *']];

        foreach ([[$ask, false], [$ask + $scope, true], [['options' => ['once', 'reject']] + $ask + $scope, false]] as [$shown, $isOffered]) {
            $sent = (string) \json_encode($this->discordMessagesFor($shown, 1)[0]);
            self::assertSame($isOffered, \str_contains($sent, 'ap:ask-1:always'));
            self::assertSame($isOffered, \str_contains($sent, 'covers'));
        }
    }

    /** Whatever Discord has against the card, the channel gets the ask. */
    public function testARefusedCardIsFollowedByTheText(): void
    {
        $sent = $this->discordMessagesFor(['arguments' => ['command' => 'touch marker']], 2, refused: 1);

        self::assertCount(2, $sent);
        self::assertSame("candy\\-code is asking to run Bash\\.\n\\`command\\: \"touch marker\"\\`\n/approve ask\\-1 \\<once\\|deny\\>", $sent[1]['content']);
    }

    /** Typed, the answer follows the rule of the buttons. */
    public function testOnlyWhatTheChannelWasShownWholeIsAllowed(): void
    {
        [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
        $calls = $this->connect($serve);
        $present = new \ReflectionMethod(Bridge::class, 'presentApproval');
        $present->invoke($bridge, 's-1', ['askId' => 'ask-1', 'tool' => 'Bash', 'arguments' => ['command' => \str_repeat('a', 5000)], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'a *']]);
        $present->invoke($bridge, 's-1', ['askId' => 'ask-2', 'tool' => 'Bash', 'arguments' => ['command' => 'git status'], 'options' => ['once', 'reject']]);
        $say = static fn (string $askId, string $verdict) => $bridge->runCommand('witness', 'witness:default:c-1', ['channelId' => 'c-1', '__actor' => ['userId' => 'u-1']], ['name' => 'approve', 'args' => [$askId, $verdict]]);

        $say('ask-1', 'once');
        $say('ask-1', 'always');
        $say('ask-2', 'always');
        self::assertSame([], $calls->getArrayCopy(), 'the serve hears of none of it');
        self::assertCount(3, $channel->delivered);
        self::assertStringContainsString('not shown all of this call', $channel->delivered[0][1]);
        self::assertStringContainsString('not shown all of this call', $channel->delivered[1][1]);
        self::assertStringContainsString('"always" is not on offer', $channel->delivered[2][1]);

        $say('ask-1', 'deny');
        $say('ask-2', 'once');
        self::assertSame(
            [['permission.respond', 'ask-1', 'reject'], ['permission.respond', 'ask-2', 'once']],
            \array_map(static fn (array $call): array => [$call['method'], $call['params']['askId'], $call['params']['reply']], $calls->getArrayCopy()),
        );
    }

    /** After a restart the bridge knows of no ask, and nobody has seen what it would run. */
    public function testAnAskTheChannelHasNotSeenIsShownBeforeItCanBeAllowed(): void
    {
        [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
        $calls = $this->connect($serve);
        $ask = ['askId' => 'ask-1', 'sessionId' => 's-1', 'tool' => 'Bash', 'arguments' => ['command' => 'touch marker'], 'options' => ['once', 'reject']];

        $bridge->answerApproval('s-1', 'ask-1', 'once', ['userId' => 'u-1'], 'witness', ['channelId' => 'c-1']);
        $this->answerLast($serve, ['items' => [$ask]]);
        self::assertSame(['permission.pending'], \array_column($calls->getArrayCopy(), 'method'));
        self::assertSame([[['channelId' => 'c-1'], "candy-code is asking to run Bash.\n\\`command: \"touch marker\"\\`\n/approve ask-1 <once|deny>"]], $channel->delivered);

        $bridge->answerApproval('s-1', 'ask-1', 'once', ['userId' => 'u-1'], 'witness', ['channelId' => 'c-1']);
        self::assertSame(['permission.pending', 'permission.respond'], \array_column($calls->getArrayCopy(), 'method'));
    }

    public function testAnAskOfAnotherSessionIsNeitherShownNorAllowedHere(): void
    {
        [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
        $calls = $this->connect($serve);

        $bridge->answerApproval('s-1', 'ask-1', 'once', ['userId' => 'u-1']);
        $this->answerLast($serve, ['items' => [['askId' => 'ask-1', 'sessionId' => 's-2', 'tool' => 'Bash', 'arguments' => ['command' => 'touch marker']]]]);

        self::assertSame(['permission.pending'], \array_column($calls->getArrayCopy(), 'method'));
        self::assertSame([[['channelId' => 'c-1'], self::NONE_HERE]], $channel->delivered);
    }

    private const NONE_HERE = '⛔ No approval with that id is open in this conversation.';

    private const ASK = ['askId' => 'ask-1', 'sessionId' => 's-1', 'tool' => 'Bash', 'arguments' => ['command' => 'touch marker'], 'options' => ['once', 'reject']];

    /** Somebody typed `/approve ask-1 once` in $channelId; the serve lists the ask when asked. */
    private function typeApprove(Bridge $bridge, ServeBridge $serve, \ArrayObject $calls, string $channelId = 'c-1', string $key = 'witness:default:c-1'): void
    {
        $before = \count($calls);
        $bridge->runCommand('witness', $key, ['channelId' => $channelId, '__actor' => ['userId' => 'u-1']], ['name' => 'approve', 'args' => ['ask-1', 'once']]);
        if (\count($calls) > $before && $calls[$before]['method'] === 'permission.pending') {
            $this->answerLast($serve, ['items' => [self::ASK]]);
        }
    }

    /** @return list<string> */
    private static function answers(\ArrayObject $calls): array
    {
        return \array_values(\array_filter(\array_map(static fn (array $call): string => $call['method'] === 'permission.respond' ? $call['params']['reply'] : '', $calls->getArrayCopy())));
    }

    /** Shown means that the platform took the message. */
    public function testAnAskNoMessageBroughtCannotBeAllowed(): void
    {
        foreach ([false, true] as $isPresented) {
            [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
            $calls = $this->connect($serve);
            (new \ReflectionProperty(Bridge::class, 'map'))->getValue($bridge)->bind('witness:default:c-1', 's-1');
            $channel->refuseMessages = [new \RuntimeException('gone'), new \RuntimeException('gone')];
            if ($isPresented) {
                $channel->refuseCards = new \RuntimeException('gone');
                (new \ReflectionMethod(Bridge::class, 'presentApproval'))->invoke($bridge, 's-1', self::ASK);
            } else {
                $this->typeApprove($bridge, $serve, $calls);
            }
            $this->typeApprove($bridge, $serve, $calls);
            self::assertSame([], $channel->delivered);
            self::assertSame([], self::answers($calls), 'nobody has seen what it runs');

            $this->typeApprove($bridge, $serve, $calls);
            self::assertCount(1, $channel->delivered);
            self::assertSame([], self::answers($calls));
            $this->typeApprove($bridge, $serve, $calls);
            self::assertSame(['once'], self::answers($calls));
        }
    }

    public function testAfterARateLimitTheTextWaitsOnce(): void
    {
        [$bridge, $channel] = $this->witnessApprovalBridge();
        $timers = [];
        $loop = $this->createStub(LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(function (int|float $seconds, callable $run) use (&$timers): TimerInterface {
            $timers[] = [$seconds, $run];

            return $this->createStub(TimerInterface::class);
        });
        (new \ReflectionProperty(Bridge::class, 'loop'))->setValue($bridge, $loop);
        // Needs the vendor, so it is not with the files above.
        require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/RestException.php';
        $limit = new RestException('limited', 429, retryAfter: 2.5);
        $channel->refuseCards = $limit;
        $channel->refuseMessages = [$limit];
        $present = new \ReflectionMethod(Bridge::class, 'presentApproval');
        $present->invoke($bridge, 's-1', self::ASK);

        self::assertSame([2.5], \array_column($timers, 0));
        self::assertCount(1, $channel->refuseMessages, 'no text into the same limit');
        ($timers[0][1])();
        self::assertCount(1, $timers, 'once, not for ever');
        self::assertSame([], $channel->delivered);

        $present->invoke($bridge, 's-1', self::ASK);
        self::assertCount(2, $channel->cards, 'what did not arrive is presented again');
        ($timers[1][1])();
        self::assertCount(1, $channel->delivered);
    }

    public function testAnAskShownDuringTheWaitIsNotShownAgain(): void
    {
        [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
        require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/RestException.php';
        $calls = $this->connect($serve);
        $timers = [];
        $loop = $this->createStub(LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(function (int|float $seconds, callable $run) use (&$timers): TimerInterface {
            $timers[] = $run;

            return $this->createStub(TimerInterface::class);
        });
        (new \ReflectionProperty(Bridge::class, 'loop'))->setValue($bridge, $loop);
        $limit = new RestException('limited', 429, retryAfter: 2.5);
        $channel->refuseCards = $limit;
        $channel->refuseMessages = [$limit];
        (new \ReflectionMethod(Bridge::class, 'presentApproval'))->invoke($bridge, 's-1', self::ASK);

        $this->typeApprove($bridge, $serve, $calls);
        self::assertCount(1, $timers, 'the card and the text wait together');
        $this->typeApprove($bridge, $serve, $calls);
        self::assertCount(1, $channel->delivered);
        $timers[0]();
        self::assertCount(1, $channel->delivered);
        self::assertSame([], self::answers($calls));
    }

    public function testDiscordsRateLimitSaysHowLong(): void
    {
        $this->requireReactPromise();
        require_once __DIR__ . '/../../scripts/channel-bridge/src/Discord/RestException.php';
        $server = new HttpServer(static fn (): Response => Response::json([])->withStatus(429)->withHeader('Retry-After', '2.5'));
        $socket = new SocketServer('127.0.0.1:0');
        $server->listen($socket);
        $error = null;
        $guard = Loop::addTimer(10.0, static fn () => Loop::stop());
        (new Rest('t', new Log($this->tmpDir . '/rest.log', 'warn'), \str_replace('tcp:', 'http:', (string) $socket->getAddress())))->post('/channels/c-1/messages', ['content' => 'x'])
            ->then(null, static function (\Throwable $e) use (&$error): void {
                $error = $e;
            })->finally(static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($guard);
        $socket->close();

        self::assertInstanceOf(RetryLater::class, $error);
        self::assertSame(2.5, $error->retryAfter());
    }

    /** Everybody who writes to the bot may share one session: who approves has to have seen it. */
    public function testAnAskShownToSomebodyElseIsShownToWhoeverApprovesIt(): void
    {
        [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
        $calls = $this->connect($serve);
        (new \ReflectionMethod(Bridge::class, 'presentApproval'))->invoke($bridge, 's-1', self::ASK);

        $this->typeApprove($bridge, $serve, $calls, 'c-9');
        self::assertSame([], self::answers($calls));
        self::assertCount(1, $channel->delivered);
        self::assertSame('c-9', $channel->delivered[0][0]['channelId']);
        self::assertStringContainsString('touch marker', $channel->delivered[0][1]);
        $this->typeApprove($bridge, $serve, $calls, 'c-9');
        self::assertSame(['once'], self::answers($calls));
    }

    public function testAnAskIsNotAnsweredFromAnotherConversation(): void
    {
        [$bridge, $channel, $serve] = $this->witnessApprovalBridge();
        $calls = $this->connect($serve);
        (new \ReflectionMethod(Bridge::class, 'presentApproval'))->invoke($bridge, 's-1', self::ASK);
        foreach (['once', 'deny'] as $verdict) {
            $bridge->runCommand('witness', 'witness:default:c-9', ['channelId' => 'c-9', '__actor' => ['userId' => 'u-1']], ['name' => 'approve', 'args' => ['ask-1', $verdict]]);
        }

        self::assertSame([], $calls->getArrayCopy());
        self::assertSame([self::NONE_HERE, self::NONE_HERE], \array_column($channel->delivered, 1));
        self::assertSame('c-9', $channel->delivered[0][0]['channelId']);

        // A slash command in a DM has a key of its own.
        $this->typeApprove($bridge, $serve, $calls, 'c-1', 'witness:default:c-other');
        self::assertSame(['once'], self::answers($calls));
    }

    public function testAQuestionOfTheAgentOffersOnlyToDeclineIt(): void
    {
        [$bridge, $channel] = $this->witnessApprovalBridge();
        $present = new \ReflectionMethod(Bridge::class, 'presentApproval');
        $present->invoke($bridge, 's-1', ['tool' => 'AskUser', 'source' => 'tool:AskUser', 'arguments' => ['question' => 'Which one?']] + self::ASK);
        $present->invoke($bridge, 's-1', ['askId' => 'ask-2', 'withheld' => true, 'arguments' => [], 'options' => []] + self::ASK);

        self::assertSame([['deny'], ['deny']], \array_map(static fn (ApprovalPrompt $prompt): array => $prompt->words(), $channel->cards));
        self::assertStringContainsString('question from the agent', $channel->cards[0]->note);
    }

    /** @param array<string,mixed> $ask */
    private static function prompt(array $ask): ApprovalPrompt
    {
        return ApprovalPrompt::of($ask, static fn (string $text): string => $text, static fn (string $key, array $params = []): string => $key . ' ' . \implode(' ', $params));
    }

    /** @return array{0: Bridge, 1: BridgeLifecycleWitnessChannel, 2: ServeBridge} with the session s-1 in the conversation c-1 */
    private function witnessApprovalBridge(string $platform = 'witness'): array
    {
        [$bridge, $channel, $serve] = $this->witnessLifecycleBridge();
        $map = new SessionMap($this->tmpDir . '/map.sqlite');
        $map->rememberConversation('s-1', $platform . ':default:c-1', ['channelId' => 'c-1']);
        (new \ReflectionProperty(Bridge::class, 'map'))->setValue($bridge, $map);

        return [$bridge, $channel, $serve];
    }

    /**
     * What Discord is sent for this ask, over HTTP to a server of the test.
     *
     * @param array<string,mixed> $ask
     *
     * @return list<array<string,mixed>>
     */
    private function discordMessagesFor(array $ask, int $expected, int $refused = 0): array
    {
        [$bridge] = $this->witnessApprovalBridge('discord');
        $bodies = [];
        $server = new HttpServer(static function (ServerRequestInterface $request) use (&$bodies, $expected, $refused): Response {
            $bodies[] = \json_decode((string) $request->getBody(), true);
            if (\count($bodies) === $expected) {
                Loop::futureTick(static fn () => Loop::stop());
            }

            return \count($bodies) <= $refused ? Response::json(['message' => 'Invalid Form Body'])->withStatus(400) : Response::json(['id' => '1']);
        });
        $socket = new SocketServer('127.0.0.1:0');
        $server->listen($socket);
        $log = new Log($this->tmpDir . '/rest.log', 'warn');
        $adapter = $this->withProps(DiscordAdapter::class, ['log' => $log, 'rest' => new Rest('t', $log, \str_replace('tcp:', 'http:', (string) $socket->getAddress()))]);
        (new \ReflectionProperty(Bridge::class, 'channels'))->setValue($bridge, ['discord' => $adapter]);

        (new \ReflectionMethod(Bridge::class, 'presentApproval'))->invoke($bridge, 's-1', $ask + ['askId' => 'ask-1', 'tool' => 'Bash', 'options' => ['once', 'reject']]);
        $guard = Loop::addTimer(10.0, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($guard);
        $socket->close();

        return $bodies;
    }

    /**
     * Lets $serve talk to a serve that records what it is asked and answers when told to.
     *
     * @return \ArrayObject<int, array{method: string, params: array<string,mixed>}>
     */
    private function connect(ServeBridge $serve): \ArrayObject
    {
        $calls = new \ArrayObject();
        $far = new MessageBuffer(new CloseFrameChecker(), static function (MessageInterface $message) use ($calls): void {
            $calls[] = \json_decode($message->getPayload(), true);
        });
        $near = new MessageBuffer(new CloseFrameChecker(), static function (): void {
        }, null, false, null, null, null, $far->onData(...));
        foreach (['buffer' => $near, 'helloDone' => true, 'loop' => $this->createStub(LoopInterface::class)] as $name => $value) {
            (new \ReflectionProperty(ServeBridge::class, $name))->setValue($serve, $value);
        }

        return $calls;
    }

    /** @param array<string,mixed> $result */
    private function answerLast(ServeBridge $serve, array $result): void
    {
        $pending = (new \ReflectionProperty(ServeBridge::class, 'pending'))->getValue($serve);
        $pending[\array_key_last($pending)]['deferred']->resolve($result);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<string,mixed> $props
     *
     * @return T
     */
    private function withProps(string $class, array $props): object
    {
        $object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach ($props as $name => $value) {
            (new \ReflectionProperty($class, $name))->setValue($object, $value);
        }

        return $object;
    }

    /** No request of a test leaves the process. */
    private function deadConnector(): ConnectorInterface
    {
        return new class () implements ConnectorInterface {
            public function connect($uri)
            {
                return \React\Promise\reject(new \RuntimeException('no network in tests'));
            }
        };
    }

    // ── Config: the dot-path resolver + the empty-path refusal ───────────

    /**
     * tooling-STEP-20 (tooling-021 / PHP-001): `bridge.php` reads the prune
     * knob as `int('policy.dedupeKeepDays')` while the sample NESTS it under
     * `"policy"`. The sentinel default 999 is what makes this arm bite: the
     * old flat lookup fell through to it, and the shipped 7-equals-default-7
     * coincidence meant the dead knob never showed. Revert the resolver and
     * this reddens; the documented knob stays wired to its documented shape.
     */
    public function testDottedReadResolvesTheShippedSampleShape(): void
    {
        $config = Config::readFile(self::REPO_ROOT . 'scripts/channel-bridge/config.sample.json');

        self::assertSame(7, $config->int('policy.dedupeKeepDays', 999));
        self::assertSame('allowlist', $config->string('discord.dmPolicy', '???'));
    }

    /** The resolver is one grammar for every getter, dotted or not. */
    public function testDottedAndFlatReadsShareOneKeyGrammar(): void
    {
        $config = Config::fromArray([
            'log' => 'bridge.log',
            'policy' => ['dedupeKeepDays' => 42, 'quiet' => true, 'approvers' => ['u1', 7, 'u2']],
        ]);

        self::assertSame(42, $config->int('policy.dedupeKeepDays', 7));
        self::assertTrue($config->bool('policy.quiet', false));
        self::assertSame(['u1', 'u2'], $config->stringList('policy.approvers'));
        self::assertSame(7, $config->int('policy.missing', 7), 'an unconfigured nested key still takes the documented default');
        self::assertSame('bridge.log', $config->string('log', '?'), 'a dotless key keeps its flat behavior');
    }

    /**
     * tooling-STEP-20 (tooling-034 / PHP-008): `path()` used to read offset
     * 0 of a present-but-empty value — "Uninitialized string offset" on
     * every read plus a `configDir . '/'` mis-path. Fail-Fast names the key
     * instead, and the error handler below pins that no diagnostic rides
     * along (failOnWarning discipline bait).
     */
    public function testPresentButEmptyPathThrowsNamingTheKey(): void
    {
        $config = Config::fromArray(['log' => ''], '/etc/bridge');

        $diagnostics = [];
        set_error_handler(static function (int $errno, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });
        $thrown = null;
        try {
            $config->path('log', 'fallback.log');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            restore_error_handler();
        }

        self::assertNotNull($thrown, 'a present-but-empty path must throw, not warn and mis-path');
        self::assertStringContainsString('log', $thrown->getMessage());
        self::assertSame([], $diagnostics, 'the empty-path read must emit no PHP warning');
    }

    // ── State hygiene: the state home, the rotator, the stale prune ──────
    // (tooling-STEP-21 / tooling-022: the daemon's log/sidecar defaults
    // landed INSIDE the git worktree, nothing rotated the log, and the
    // bindings/last_conversation tables had no delete path.)

    public function testStateHomeAnchorsAtTheBridgeHomeNotTheWorktree(): void
    {
        $home = $this->tmpDir . '/home';
        if (!mkdir($home, 0o777, true)) {
            self::fail('could not create the fixture home');
        }
        $previous = (string) \getenv('HOME');
        try {
            \putenv('HOME=' . $home);
            self::assertSame($home . '/.channel-bridge', Config::stateHome(), 'the state home is ONE decision, made in one place');
            \putenv('HOME=' . $home . '/');
            self::assertSame($home . '/.channel-bridge', Config::stateHome(), 'a trailing slash on HOME does not double it');
        } finally {
            \putenv('HOME=' . $previous);
        }
    }

    /**
     * The shipped sample's `log`/`db` values must resolve INTO the state
     * home under the bridge's own path law (`~` expands, absolute passes
     * through): the copy-paste on-ramp cannot be the thing that puts daemon
     * state back inside the checkout.
     */
    public function testSampleConfigPathsResolveIntoTheStateHome(): void
    {
        $home = $this->tmpDir . '/home';
        if (!mkdir($home, 0o777, true)) {
            self::fail('could not create the fixture home');
        }
        $previous = (string) \getenv('HOME');
        \putenv('HOME=' . $home);
        try {
            $config = Config::readFile(self::REPO_ROOT . 'scripts/channel-bridge/config.sample.json');

            self::assertSame($home . '/.channel-bridge/bridge.log', $config->path('log', 'fallback.log'));
            self::assertSame($home . '/.channel-bridge/bridge.sqlite', $config->path('db', 'fallback.sqlite'));
        } finally {
            \putenv('HOME=' . $previous);
        }
    }

    public function testLogRollsAtTheCeilingAndKeepsTheDocumentedGenerations(): void
    {
        $path = $this->tmpDir . '/rotating.log';
        $log = new Log($path, 'info', 4096, 2);
        $log->open();
        for ($i = 0; $i < 400; $i++) {
            $tag = $i === 0 ? 'gen-zero-marker' : ($i === 399 ? 'last-marker' : (string) $i);
            $log->info('evt', ['pad' => str_repeat('x', 80), 'n' => $tag]);
        }
        $log->close();

        self::assertFileExists($path . '.1', 'a log past the ceiling must have rolled');
        self::assertFileExists($path . '.2', 'the generation chain must shift, not overwrite .1');
        self::assertFileDoesNotExist($path . '.3', 'keep=2 retains exactly two generations');
        foreach ([$path, $path . '.1', $path . '.2'] as $gen) {
            self::assertLessThanOrEqual(4096 + 200, filesize($gen), 'one line may overshoot the ceiling; a segment may not');
        }
        $chain = (string) file_get_contents($path) . (string) file_get_contents($path . '.1') . (string) file_get_contents($path . '.2');
        self::assertStringNotContainsString('gen-zero-marker', $chain, 'older than the kept generations must fall off the chain');
        self::assertStringContainsString('last-marker', (string) file_get_contents($path) . (string) file_get_contents($path . '.1'), 'the newest line cannot have fallen off a two-generation chain');
    }

    public function testKeepZeroLeavesTheAppendForeverPostureToTheOperator(): void
    {
        $path = $this->tmpDir . '/logrotate.log';
        $log = new Log($path, 'info', 4096, 0);
        $log->open();
        for ($i = 0; $i < 400; $i++) {
            $log->info('evt', ['pad' => str_repeat('x', 80)]);
        }
        $log->close();

        self::assertFileDoesNotExist($path . '.1', 'logKeep: 0 means an external rotator owns the file');
        self::assertGreaterThan(4096, (int) filesize($path), 'with the in-process rotator off, the log just grows');
    }

    public function testPruneStaleDropsAgedRowsAndKeepsFreshOnBothTables(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('designed-skip: pdo_sqlite is not loaded on this box, and SessionMap is built on PDO sqlite');
        }
        $map = new SessionMap($this->tmpDir . '/prune.sqlite');
        $map->bind('discord:default:c-old', 's-old', 'p1');
        $map->bind('discord:default:c-new', 's-new', 'p2');
        $map->rememberConversation('s-old', 'discord:default:c-old', ['channelId' => 'c-old']);
        $map->rememberConversation('s-new', 'discord:default:c-new', ['channelId' => 'c-new']);

        // Age the OLD rows past the TTL by rewinding the very columns the
        // shipped doors stamp — the class takes no clock injection, so the
        // fixture moves time, not the shipped write path.
        $fixture = new \PDO('sqlite:' . $this->tmpDir . '/prune.sqlite');
        $fixture->exec("UPDATE bindings SET updated_at = updated_at - 100 * 86400 WHERE key = 'discord:default:c-old'");
        $fixture->exec("UPDATE last_conversation SET updated_at = updated_at - 100 * 86400 WHERE session_id = 's-old'");
        unset($fixture);

        self::assertSame(2, $map->pruneStale(30), 'one aged binding + one aged reply address = two rows out');
        self::assertNull($map->sessionIdFor('discord:default:c-old'), 'the aged binding is gone');
        self::assertSame('s-new', $map->sessionIdFor('discord:default:c-new'), 'the fresh binding rides on');
        self::assertNull($map->lastConversation('s-old'), 'the aged reply address is gone');
        self::assertNotNull($map->lastConversation('s-new'), 'the fresh reply address rides on');
        self::assertSame(0, $map->pruneStale(30), 'a second sweep finds nothing — the prune is idempotent');
    }

    /**
     * The acceptance leg, end to end: a bounded bridge run with NO log/db
     * keys in the config adds ZERO files to the bundle directory — state
     * lands under the fixture HOME instead — and exits 1 on the missing
     * serve exactly as before. The child boots through src/autoload.php,
     * so this leg takes the same designed skip as the selfcheck legs where
     * no product vendor is installed.
     */
    public function testAFreshBridgeRunWritesNoBytesIntoTheWorktree(): void
    {
        $this->requireBridgeVendor();

        $home = $this->tmpDir . '/home';
        if (!mkdir($home, 0o777, true)) {
            self::fail('could not create the fixture home');
        }
        $configPath = $this->tmpDir . '/config.json';
        if (file_put_contents($configPath, '{}') === false) {
            self::fail('could not write the fixture config');
        }
        $bundleDir = (string) realpath(self::REPO_ROOT . 'scripts/channel-bridge');
        $before = scandir($bundleDir);

        $env = array_merge((array) getenv(), [
            'HOME' => $home,
            'CANDY_CODE_SERVER_DIR' => $this->tmpDir . '/no-live-serve',
        ]);
        $proc = proc_open(
            [\PHP_BINARY, $bundleDir . '/bridge.php', '--config=' . $configPath],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $bundleDir,
            $env,
        );
        if (!\is_resource($proc)) {
            self::fail('could not spawn bridge.php');
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $rc = proc_close($proc);

        self::assertSame(1, $rc, 'a bridge with no live serve must exit 1; output:' . "\n" . $out);
        self::assertStringContainsString('no live candy-code serve', (string) $out);
        self::assertFileExists($home . '/.channel-bridge/bridge.log', 'the boot log lands in the state home');
        self::assertGreaterThan(0, (int) filesize($home . '/.channel-bridge/bridge.log'));
        self::assertFileExists($home . '/.channel-bridge/bridge.sqlite', 'the sidecar lands in the state home');
        self::assertSame($before, scandir($bundleDir), 'a bounded bridge run must add ZERO files to the bundle directory');
    }

    // ── SessionMap: the hot doors, memoized prepares, the last-ref memo
    // (tooling-STEP-42 / tooling-050 + PERF-005: the inbound path re-prepared
    // every statement per message and re-encoded a reply address that had not
    // moved. The table arm pins the sidecar state the doors leave behind — it
    // passed byte-identical against the un-memoized class too, which is what
    // makes it a semantics pin rather than a change pin; the count arm is the
    // non-vacuity leg.)

    public function testSessionMapHotDoorsLeaveThePinnedSidecarState(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('designed-skip: pdo_sqlite is not loaded on this box, and SessionMap is built on PDO sqlite');
        }
        $path = $this->tmpDir . '/hot-doors.sqlite';
        $start = \time();
        $map = new SessionMap($path);

        // Scripted inbound traffic: a re-bind that must not rewrite the peer
        // or the created stamp, two keys collapsing onto one session, replayed
        // and out-of-order seqs, and a reply address that moves and comes back.
        $map->bind('discord:default:c1', 's1', 'peer-1');
        $map->bind('discord:default:c1', 's1', 'peer-not-rewritten');
        $map->bind('msteams:acct:c2', 's1');
        $map->bind('discord:default:c3', 's3');
        $map->noteSeq('discord:default:c1', 5);
        $map->noteSeq('discord:default:c1', 3);
        $map->noteSeq('discord:default:c1', 5);
        $map->noteSeqForSession('s1', 20);
        $map->noteSeqForSession('s1', 10);
        $map->rememberConversation('s1', 'discord:default:c1', ['channelId' => 'c1']);
        $map->rememberConversation('s1', 'discord:default:c1', ['channelId' => 'c1']);
        $map->rememberConversation('s1', 'discord:default:c1', ['channelId' => 'c1', 'threadId' => 't9']);
        $map->rememberConversation('s1', 'msteams:acct:c2', ['conversationId' => '19:c2']);
        $map->rememberConversation('s1', 'discord:default:c1', ['channelId' => 'c1']);
        self::assertTrue($map->claimInbound('discord', 'm-1'));
        self::assertFalse($map->claimInbound('discord', 'm-1'), 'the same platform id is deduped on re-delivery');
        self::assertTrue($map->claimInbound('msteams', 'm-1'), 'the same id on another platform is another message');

        // Read doors.
        self::assertSame('s1', $map->sessionIdFor('discord:default:c1'));
        self::assertSame('s3', $map->sessionIdFor('discord:default:c3'));
        self::assertNull($map->sessionIdFor('discord:default:nope'));
        self::assertSame(20, $map->cursor('discord:default:c1'), 'a lower or equal seq never walks a cursor backwards');
        self::assertSame(20, $map->cursor('msteams:acct:c2'), 'noteSeqForSession moved every binding sharing the session');
        self::assertSame(0, $map->cursor('discord:default:c3'));
        self::assertSame(0, $map->cursor('discord:default:nope'), 'an unbound key reads cursor 0, never an error');
        self::assertSame(20, $map->cursorForSession('s1'));
        self::assertSame(0, $map->cursorForSession('s-none'));
        self::assertSame(
            ['key' => 'discord:default:c1', 'ref' => ['channelId' => 'c1']],
            $map->lastConversation('s1'),
            'the last write wins — the memo must not resurrect the earlier ref once the address came back',
        );
        self::assertNull($map->lastConversation('s-none'));
        self::assertSame(
            [
                ['key' => 'discord:default:c1', 'sessionId' => 's1', 'lastSeq' => 20],
                ['key' => 'discord:default:c3', 'sessionId' => 's3', 'lastSeq' => 0],
                ['key' => 'msteams:acct:c2', 'sessionId' => 's1', 'lastSeq' => 20],
            ],
            $map->allBindings(),
        );
        self::assertSame(['discord:default:c1', 'msteams:acct:c2'], $map->bindingsOfSession('s1'));

        // The sidecar itself, dumped on a second connection: exact bytes on
        // every stable column, stamps only range-checked (the class takes no
        // clock injection — same posture as the STEP-21 prune arm).
        $fixture = new \PDO('sqlite:' . $path);
        $fixture->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $end = \time();
        $stamp = static function (array $row, string $column) use ($start, $end): string {
            $value = (int) $row[$column];
            self::assertGreaterThanOrEqual($start, $value, "{$column} predates the fixture");
            self::assertLessThanOrEqual($end, $value, "{$column} postdates the fixture");

            return '*';
        };
        $bindings = [];
        foreach ($fixture->query('SELECT key, session_id, last_seq, peer_id, created_at, updated_at FROM bindings ORDER BY key')->fetchAll() as $row) {
            $bindings[] = [
                'key' => (string) $row['key'],
                'session' => (string) $row['session_id'],
                'seq' => (int) $row['last_seq'],
                'peer' => $row['peer_id'] === null ? null : (string) $row['peer_id'],
                'created' => $stamp($row, 'created_at'),
                'updated' => $stamp($row, 'updated_at'),
            ];
        }
        self::assertSame(
            [
                ['key' => 'discord:default:c1', 'session' => 's1', 'seq' => 20, 'peer' => 'peer-1', 'created' => '*', 'updated' => '*'],
                ['key' => 'discord:default:c3', 'session' => 's3', 'seq' => 0, 'peer' => null, 'created' => '*', 'updated' => '*'],
                ['key' => 'msteams:acct:c2', 'session' => 's1', 'seq' => 20, 'peer' => null, 'created' => '*', 'updated' => '*'],
            ],
            $bindings,
            'the upsert rewrote session_id only: peer_id and created_at ride on from the first bind',
        );
        $conversations = [];
        foreach ($fixture->query('SELECT session_id, key, ref_json, updated_at FROM last_conversation ORDER BY session_id')->fetchAll() as $row) {
            $conversations[] = [
                'session' => (string) $row['session_id'],
                'key' => (string) $row['key'],
                'ref_json' => (string) $row['ref_json'],
                'updated' => $stamp($row, 'updated_at'),
            ];
        }
        self::assertSame(
            [
                ['session' => 's1', 'key' => 'discord:default:c1', 'ref_json' => '{"channelId":"c1"}', 'updated' => '*'],
            ],
            $conversations,
            'one reply address per session, the LAST ref encoded byte-exact',
        );
        $seen = [];
        foreach ($fixture->query('SELECT platform, inbound_id, seen_at FROM seen_inbound ORDER BY platform, inbound_id')->fetchAll() as $row) {
            $seen[] = [
                'platform' => (string) $row['platform'],
                'inbound_id' => (string) $row['inbound_id'],
                'seen' => $stamp($row, 'seen_at'),
            ];
        }
        self::assertSame(
            [
                ['platform' => 'discord', 'inbound_id' => 'm-1', 'seen' => '*'],
                ['platform' => 'msteams', 'inbound_id' => 'm-1', 'seen' => '*'],
            ],
            $seen,
            'the dedupe ledger holds one row per (platform, id) — the refused re-claim wrote nothing',
        );

        // A stored ref_json that is not an array still reads back as [] (the
        // read door is unchanged by the memoization).
        $fixture->exec("UPDATE last_conversation SET ref_json = 'not-json-at-all' WHERE session_id = 's1'");
        unset($fixture);
        self::assertSame(['key' => 'discord:default:c1', 'ref' => []], $map->lastConversation('s1'));
    }

    public function testTenMessagesPrepareEachStatementOnce(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('designed-skip: pdo_sqlite is not loaded on this box, and SessionMap is built on PDO sqlite');
        }
        $path = $this->tmpDir . '/prepare-count.sqlite';
        $map = new SessionMap($path);
        // The counter double rides the same file the real constructor created
        // the schema on; swapping it into the private connection is the same
        // reflection posture the chunk-chain arms take toward Bridge.
        $counter = new SessionMapPrepareCountingPdo($path);
        (new \ReflectionProperty(SessionMap::class, 'db'))->setValue($map, $counter);

        for ($i = 0; $i < 10; $i++) {
            $map->bind('discord:default:c1', 's1', 'peer-1');
            self::assertSame('s1', $map->sessionIdFor('discord:default:c1'));
            $map->noteSeq('discord:default:c1', $i + 1);
            self::assertSame($i + 1, $map->cursor('discord:default:c1'));
            $map->noteSeqForSession('s1', $i + 1);
            self::assertSame($i + 1, $map->cursorForSession('s1'));
            $map->rememberConversation('s1', 'discord:default:c1', ['channelId' => 'c1']);
            self::assertNotNull($map->lastConversation('s1'));
            self::assertTrue($map->claimInbound('discord', 'msg-' . $i));
            self::assertSame(9, $counter->prepareCount, 'message ' . $i . ' must not re-prepare what the first message already prepared');
        }
        self::assertSame(9, $counter->prepareCount, 'ten messages through the nine hot doors must cost nine prepares, not ninety');
    }

    // ── selfcheck.php: the subprocess polarity legs ──────────────────────

    public function testSelfcheckExitsZeroAgainstTheRealBundleFixtures(): void
    {
        $this->requireBridgeVendor();

        [$rc, $out] = self::runSelfcheck(realpath(self::REPO_ROOT . 'scripts/channel-bridge/selfcheck.php'), $this->tmpDir);

        self::assertSame(0, $rc, "selfcheck must exit 0 on the shipped fixtures; output:\n" . $out);
        self::assertMatchesRegularExpression('/^selfcheck: \d+ ok, 0 fail, \d+ skip$/m', $out);
        self::assertStringNotContainsString('FAIL ', $out);
    }

    public function testSelfcheckExitsOneAndNamesTheRefusalOnAPlantedBadFixture(): void
    {
        $this->requireBridgeVendor();

        $fixtureRoot = $this->tmpDir . '/repo';
        self::copyTree(
            realpath(self::REPO_ROOT . 'scripts/channel-bridge'),
            $fixtureRoot . '/scripts/channel-bridge',
        );
        // src/autoload.php resolves the product vendor as dirname(__DIR__, 3)
        // — three levels up from the copy's src/ — so the copy needs a
        // candy-code/vendor beside its own scripts/.
        if (!mkdir($fixtureRoot . '/candy-code', 0777, true)) {
            self::fail('could not create the fixture candy-code directory');
        }
        if (!symlink(realpath(self::REPO_ROOT . 'candy-code/vendor'), $fixtureRoot . '/candy-code/vendor')) {
            self::fail('could not link the product vendor into the fixture root');
        }

        $fake = $fixtureRoot . '/scripts/channel-bridge/src/Fixture/FakeServe.php';
        $source = file_get_contents($fake);
        self::assertIsString($source);
        $needle = "\$this->subprotocolEchoed = \$handshake->getHeaderLine('Sec-WebSocket-Protocol');";
        self::assertSame(
            1,
            substr_count($source, $needle),
            'the planted-bad needle is no longer a single exact line in FakeServe.php — move this witness with the fixture',
        );
        if (file_put_contents($fake, str_replace($needle, "\$this->subprotocolEchoed = 'planted-bad';", $source)) === false) {
            self::fail('could not plant the bad fixture');
        }

        [$rc, $out] = self::runSelfcheck($fixtureRoot . '/scripts/channel-bridge/selfcheck.php', $this->tmpDir);

        // The seat text says "exit 2"; the bundle cannot emit it — see the
        // file docblock. selfcheck.php's own terminal line is
        // `exit($GLOBALS['fail'] === 0 ? 0 : 1)`.
        self::assertSame(1, $rc, "a planted-bad fixture must drive selfcheck to its failure exit; output:\n" . $out);
        self::assertStringContainsString('FAIL fixture echoed candy-code.v1 :: planted-bad', $out);
        self::assertMatchesRegularExpression('/^selfcheck: \d+ ok, 1 fail, \d+ skip$/m', $out);
    }

    private function requireBridgeVendor(): void
    {
        if (is_readable(self::REPO_ROOT . 'candy-code/vendor/autoload.php')) {
            return;
        }
        $line = 'designed-skip: candy-code/vendor/autoload.php is absent — selfcheck.php boots through it, so the subprocess legs cannot run on this box (run `php scripts/refresh-deps.php --mode=linked`)';

        self::markTestSkipped($line);
    }

    /**
     * Run one selfcheck.php as a child and return [exit code, combined output].
     *
     * BOUNDED BY THE BUNDLE'S OWN TIMEOUT FIELDS, NOT A WALL-CLOCK KILL:
     * every await()/waitUntil() inside selfcheck carries its own seconds
     * bound, and the HTTP browser leg sets withTimeout(5.0), so the child
     * terminates itself — this reader just blocks to pipe EOF. No SIGALRM,
     * no external timer (E646-safe: a wall-clock kill would make the leg
     * flake on loaded runners and certify nothing about the exit polarity).
     * CANDY_CODE_SERVER_DIR points at a path that cannot exist, so the
     * live-serve lane takes its designed skip and the leg stays hermetic.
     *
     * @return array{0: int, 1: string}
     */
    private static function runSelfcheck(string $script, string $scratch): array
    {
        $env = array_merge((array) getenv(), ['CANDY_CODE_SERVER_DIR' => $scratch . '/no-live-serve']);
        $proc = proc_open(
            [\PHP_BINARY, $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env,
        );
        if (!\is_resource($proc)) {
            self::fail('could not spawn ' . $script);
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $rc = proc_close($proc);

        return [$rc, (string) $out];
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!mkdir($to, 0777, true)) {
            self::fail('could not create the fixture tree ' . $to);
        }
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($walk as $entry) {
            $target = $to . '/' . substr($entry->getPathname(), strlen($from) + 1);
            if ($entry->isDir()) {
                if (!mkdir($target, 0777, true)) {
                    self::fail('could not copy directory ' . $target);
                }
            } elseif (!copy($entry->getPathname(), $target)) {
                self::fail('could not copy ' . $target);
            }
        }
    }
}

/**
 * Scripted channel for the chunk-chain arms.
 *
 * WHAT MAKES THE ORDER OBSERVABLE. Every `deliver()` call is recorded and
 * answered with a promise only the TEST settles, so "these two chunks were in
 * flight at the same time" is a fact an arm reads off `$sent`, not something
 * it infers from timing. Fire the chunks concurrently and the second name is
 * already in `$sent` before the test has settled anything; chain them and it
 * is not.
 *
 * ONE FILE, ONE USER: an extra type that a second test file needed would have
 * to move out (the law `tools/check-cross-file-test-types.php` enforces for a
 * lib's `tests/` root); this one is used by no file but its own.
 */
final class BridgeChunkWitnessChannel implements ChannelInterface
{
    /** @var list<string> the chunks, in the order deliver() was called for them */
    public array $sent = [];

    /** @var list<Deferred<string>> one per sent chunk, awaiting the test */
    public array $open = [];

    public function __construct(
        private readonly int $chunkLimit,
        private readonly int $lineLimit,
    ) {
    }

    public function name(): string
    {
        return 'witness';
    }

    public function textChunkLimit(): int
    {
        return $this->chunkLimit;
    }

    public function maxLinesPerMessage(): int
    {
        return $this->lineLimit;
    }

    public function deliver(array $ref, string $chunk): PromiseInterface
    {
        $this->sent[] = $chunk;
        $deferred = new Deferred();
        $this->open[] = $deferred;

        return $deferred->promise();
    }

    /** Hand back what a platform that ACCEPTED the chunk would have resolved with. */
    public function accept(int $index): void
    {
        $this->open[$index]->resolve('msg-' . $index);
    }

    /** Throw what a platform that REFUSED the chunk would have rejected with. */
    public function refuse(int $index, string $why): void
    {
        $this->open[$index]->reject(new \RuntimeException($why));
    }

    public function literal(array $ref, string $text): array
    {
        return [$ref, \addcslashes($text, '`*[]()')];
    }

    public function approvalFits(ApprovalPrompt $prompt): bool
    {
        return \mb_strlen($prompt->text()) <= 1000;
    }

    public function promptApproval(array $ref, string $sessionId, array $ask, ApprovalPrompt $prompt): PromiseInterface
    {
        return \React\Promise\resolve(null);
    }

    public function retireApproval(string $askId, string $line): void
    {
    }

    public function typing(array $ref): void
    {
    }
}

/**
 * Scripted channel for the close-seam arms: records every retireApproval so
 * the witness reads the adapter leg off the log of calls, not off timing.
 * ONE FILE, ONE USER, same law as BridgeChunkWitnessChannel above.
 */
final class BridgeLifecycleWitnessChannel implements ChannelInterface
{
    /** @var list<array{0: string, 1: string}> [askId, line] per retire call */
    public array $retired = [];

    /** @var list<array{0: array<string,mixed>, 1: string}> [ref, chunk] per deliver call */
    public array $delivered = [];

    /** @var list<\Throwable> what the next messages are refused with */
    public array $refuseMessages = [];

    public ?\Throwable $refuseCards = null;

    /** @var list<ApprovalPrompt> per card */
    public array $cards = [];

    public function name(): string
    {
        return 'witness';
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
        if ($this->refuseMessages !== []) {
            return \React\Promise\reject(\array_shift($this->refuseMessages));
        }
        $this->delivered[] = [$ref, $chunk];

        return \React\Promise\resolve(null);
    }

    public function literal(array $ref, string $text): array
    {
        return [$ref, \addcslashes($text, '`*[]()')];
    }

    public function approvalFits(ApprovalPrompt $prompt): bool
    {
        return \mb_strlen($prompt->text()) <= 1000;
    }

    public function promptApproval(array $ref, string $sessionId, array $ask, ApprovalPrompt $prompt): PromiseInterface
    {
        $this->cards[] = $prompt;

        return $this->refuseCards === null ? \React\Promise\resolve(null) : \React\Promise\reject($this->refuseCards);
    }

    public function retireApproval(string $askId, string $line): void
    {
        $this->retired[] = [$askId, $line];
    }

    public function typing(array $ref): void
    {
    }
}

/**
 * Counter double for the prepare-count arm: a real connection to the same
 * SQLite file that keeps score of every prepare() it is asked for.
 * ONE FILE, ONE USER, same law as the witness channels above.
 */
final class SessionMapPrepareCountingPdo extends \PDO
{
    public int $prepareCount = 0;

    public function __construct(string $path)
    {
        parent::__construct('sqlite:' . $path);
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->prepareCount++;

        return parent::prepare($query, $options);
    }
}
