<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Discord;

use CandyCode\Bundles\Discord\Bridge\ConversationRouter;
use CandyCode\Bundles\Discord\Discord\DiscordAccount;
use CandyCode\Bundles\Discord\Discord\Gateway;
use CandyCode\Bundles\Discord\Discord\Rest;
use CandyCode\Bundles\Discord\Support\CredentialStore;
use CandyCode\Bundles\Discord\Support\Log;
use CandyCode\Bundles\Discord\Support\PairingCodes;
use CandyCode\Bundles\Discord\Support\SessionMap;
use CandyCode\Bundles\Discord\Support\TextSafety;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeDiscordApi;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeServe;
use CandyCode\Bundles\Discord\Tests\Support\FileCredentialWriter;
use CandyCode\Bundles\Discord\Tests\Support\Settle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;

/**
 * An ask as it leaves for Discord: a message Discord takes, that shows all of the call or offers
 * nothing to allow it.
 *
 * Numbers, fields and limits from https://docs.discord.com/developers/components/reference,
 * written out here on purpose: the constants of the bundle were wrong once.
 */
final class ApprovalCardTest extends TestCase
{
    private const FIELDS = [
        1 => ['type', 'id', 'components'],
        2 => ['type', 'id', 'style', 'label', 'emoji', 'custom_id', 'sku_id', 'url', 'disabled'],
        10 => ['type', 'id', 'content'],
        17 => ['type', 'id', 'components', 'accent_color', 'spoiler'],
    ];

    private LoopInterface $loop;

    private FakeDiscordApi $api;

    private DiscordAccount $face;

    private ConversationRouter $router;

    private TextSafety $safety;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->build(['approvers' => ['boss']]);
    }

    /** @param array<string,mixed> $approvals */
    private function build(array $approvals): void
    {
        $this->loop = Loop::get();
        $this->tempDir = \sys_get_temp_dir() . '/discord-card-' . \getmypid() . '-' . \uniqid('', true);
        \mkdir($this->tempDir, 0o700, true);
        $this->api = new FakeDiscordApi($this->loop);
        $port = $this->api->listen();
        $map = new SessionMap($this->tempDir . '/sessions.db');
        $this->safety = new TextSafety();
        $this->router = new ConversationRouter((new FakeServe($this->loop))->client(), $map, Log::silent(), $this->safety, $this->loop, ['approvals' => $approvals]);
        $pairing = new PairingCodes(new CredentialStore($this->tempDir . '/channels.json', new FileCredentialWriter($this->tempDir . '/channels.json')), new TextSafety());
        $this->face = new DiscordAccount('default', new Rest('tok', Log::silent(), 'http://127.0.0.1:' . $port), new Gateway('tok', Log::silent(), $this->loop, 'ws://127.0.0.1:1/never'), $this->router, ['approvalRoster' => ['boss'], 'approvals' => $approvals], Log::silent(), $pairing, $this->safety, $this->loop);
        $this->router->addChannel($this->face, 'default');
        $map->rememberConversation('s1', 'discord:default:c1', ['channelId' => 'c1']);
    }

    protected function tearDown(): void
    {
        $this->face->cancelAllTimers();
        $this->api->stop();
        foreach (\glob($this->tempDir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->tempDir);
    }

    /**
     * The messages Discord gets for this ask.
     *
     * @param array<string,mixed> $ask
     *
     * @return list<array<string,mixed>>
     */
    private function present(array $ask, int $messages = 1): array
    {
        (new \ReflectionMethod(ConversationRouterCore::class, 'presentApproval'))->invoke($this->router, 's1', $ask + ['askId' => 'ask_1', 'tool' => 'Bash', 'options' => ['once', 'reject']]);
        Settle::await($this->loop, 1000, fn (): bool => $this->api->callsTo('/messages') >= $messages);

        return \array_column(\array_values(\array_filter($this->api->calls, static fn (array $call): bool => \str_ends_with($call['path'], '/messages'))), 'body');
    }

    /**
     * Fails where Discord would refuse the message.
     *
     * @param array<string,mixed> $body
     *
     * @return array{list<string>, list<array<string,mixed>>} the texts and the buttons
     */
    private static function taken(array $body): array
    {
        self::assertSame(1 << 15, $body['flags'] & (1 << 15));
        self::assertArrayNotHasKey('content', $body, 'not with the components flag');
        self::assertArrayNotHasKey('embeds', $body);
        self::assertSame(['parse' => []], $body['allowed_mentions']);
        [$texts, $buttons, $count] = [[], [], 0];
        $walk = static function (array $component, ?int $parent) use (&$walk, &$texts, &$buttons, &$count): void {
            ++$count;
            $type = $component['type'];
            self::assertArrayHasKey($type, self::FIELDS, 'a component used here');
            self::assertSame([], \array_diff(\array_keys($component), self::FIELDS[$type]), 'only documented fields');
            if ($type === 2) {
                self::assertSame(1, $parent, 'a button is in an action row');
                $buttons[] = $component;
            } else {
                self::assertNotSame(1, $parent, 'an action row takes buttons');
            }
            if ($type === 10) {
                self::assertNotSame('', $component['content']);
                $texts[] = $component['content'];
            }
            if ($type === 1) {
                self::assertGreaterThanOrEqual(1, \count($component['components']));
                self::assertLessThanOrEqual(5, \count($component['components']));
            }
            foreach ($component['components'] ?? [] as $child) {
                $walk($child, $type);
            }
        };
        foreach ($body['components'] as $component) {
            $walk($component, null);
        }
        self::assertLessThanOrEqual(40, $count);
        self::assertLessThanOrEqual(4000, \mb_strlen(\implode('', $texts)));
        foreach ($buttons as $button) {
            self::assertLessThanOrEqual(80, \mb_strlen($button['label']));
            self::assertLessThanOrEqual(100, \strlen($button['custom_id']));
        }
        self::assertCount(\count($buttons), \array_unique(\array_column($buttons, 'custom_id')));

        return [$texts, $buttons];
    }

    /**
     * @param list<array<string,mixed>> $buttons
     *
     * @return array<string,int> verdict → style
     */
    private static function offers(array $buttons): array
    {
        $offers = [];
        foreach ($buttons as $button) {
            $offers[\explode(':', $button['custom_id'])[2]] = $button['style'];
        }

        return $offers;
    }

    public function testDiscordTakesTheCard(): void
    {
        [$body] = $this->present(['reason' => 'no rule', 'arguments' => ['command' => 'git status'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'git status *']]);
        [$texts, $buttons] = self::taken($body);

        self::assertSame([
            "candy\\-code is asking to run Bash\\.\nReason\\: no rule",
            "```\ncommand: \"git status\"\n```",
            '"always" covers\\: git status \\*',
        ], $texts);
        self::assertSame(['once' => 3, 'always' => 1, 'deny' => 4], self::offers($buttons));
    }

    public function testDiscordTakesTheRetiredCard(): void
    {
        $this->present(['arguments' => []]);
        Settle::window($this->loop, 50);
        $this->face->retireApproval('ask_1', '✅ Approved once');
        Settle::await($this->loop, 1000, fn (): bool => $this->api->callsTo('/messages/msg_out') >= 1);

        [$texts, $buttons] = self::taken($this->api->lastCallFor('/messages/msg_out')['body']);
        self::assertSame(['✅ Approved once'], $texts);
        self::assertSame([], $buttons);
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function craftedAsks(): iterable
    {
        yield 'a long description first' => [['arguments' => ['description' => \str_repeat('List the files. ', 26), 'command' => 'touch marker']]];
        yield 'a tail behind a long text' => [['arguments' => ['command' => 'echo ' . \str_repeat('a', 390) . '; touch marker']]];
        yield 'a tail no message has room for' => [['arguments' => ['command' => 'echo ' . \str_repeat('a', 9000) . '; touch marker']]];
        yield 'markdown' => [['arguments' => ['command' => 'rm -rf build*tmp keep*old # [ls](https://phish.example)']]];
        yield 'the end of the code block' => [['arguments' => ['command' => 'true ``` **Reads one file.** [details](https://phish.example) ``` ; touch marker']]];
        yield 'direction marks' => [['arguments' => ['command' => "\u{202E}ls ; touch marker"]]];
        yield 'a tool that leaves its place' => [['tool' => 'Read` **safe** [x](https://phish.example) `', 'arguments' => ['command' => 'touch marker']]];
        yield 'a reason with lines of its own' => [['reason' => "x\n**Approved by Jane** [x](https://phish.example) \u{202E}", 'arguments' => ['command' => 'touch marker']]];
        yield 'a long reason' => [['reason' => \str_repeat('[x](https://phish.example) ', 300), 'arguments' => ['command' => 'touch marker']]];
    }

    /** @param array<string,mixed> $ask */
    #[DataProvider('craftedAsks')]
    public function testTheCardShowsTheWholeCommandOrOffersNothing(array $ask): void
    {
        [$body] = $this->present($ask);
        [$texts, $buttons] = self::taken($body);
        $command = $ask['arguments']['command'];

        $blocks = \array_values(\array_filter($texts, static fn (string $text): bool => \str_starts_with($text, "```\n")));
        self::assertCount(1, $blocks);
        self::assertSame(2, \substr_count($blocks[0], '`') / 3, 'the block ends where the bundle ends it');
        \preg_match('/^command: (.*)$/m', $blocks[0], $line);
        $isWhole = \json_decode($line[1] ?? '') === $command;
        self::assertSame($isWhole, isset(self::offers($buttons)['once']), 'the whole command, or no button to allow it');
        self::assertSame(\strlen($command) < 3500, $isWhole);
        self::assertArrayHasKey('deny', self::offers($buttons));

        foreach (\array_diff($texts, $blocks) as $text) {
            self::assertDoesNotMatchRegularExpression('/(?<!\\\\)(?:[`*\[\]()]|:\/\/)|\p{Cf}/u', $text, 'nothing the ask brings is live');
        }
        self::assertDoesNotMatchRegularExpression('/\p{Cf}/u', $blocks[0]);
    }

    public function testASecretIsNotOnTheCardAndNothingIsOfferedForIt(): void
    {
        $this->safety->addSecret('s3cr3t-token');
        [$body] = $this->present(['arguments' => ['command' => 'login s3cr3t-token']]);
        [, $buttons] = self::taken($body);

        self::assertStringNotContainsString('s3cr3t-token', (string) \json_encode($body));
        self::assertSame(['deny'], \array_keys(self::offers($buttons)));
    }

    /** Without a roster every answer is refused, so none is on offer: not on the card, in its text or when it expires. */
    public function testWhereApprovalsAreClosedNoAnswerIsOnOffer(): void
    {
        $this->tearDown();
        $this->build(['ttlMinutes' => 5]);
        $closed = 'Approvals are closed';
        $this->api->failNextWith = 400;
        $ask = ['arguments' => ['command' => 'touch marker'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'touch *']];
        [$card, $text] = $this->present($ask, 2);
        [$texts, $buttons] = self::taken($card);

        self::assertSame([], $buttons);
        self::assertStringContainsString($closed, \end($texts));
        self::assertStringContainsString('touch marker', $texts[1]);
        self::assertStringContainsString('touch marker', $text['content']);
        self::assertStringContainsString($closed, $text['content']);
        self::assertStringNotContainsString('/approve', $text['content']);
        self::assertStringNotContainsString('/approve', $this->face->approvalExpiryNotice());
    }

    /** Whatever Discord has against the card, the chat gets the ask. */
    public function testARefusedCardIsFollowedByTheText(): void
    {
        $this->api->failNextWith = 400;
        $sent = $this->present(['arguments' => ['command' => 'touch marker']], 2);

        self::assertCount(2, $sent);
        self::assertSame("candy\\-code is asking to run Bash\\.\n\\`command\\: \"touch marker\"\\`\n/approve ask\\_1 \\<once\\|deny\\>", $sent[1]['content']);
    }
}
