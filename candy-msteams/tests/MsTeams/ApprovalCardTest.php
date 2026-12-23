<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeams\MsTeamsAccount;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FaceHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;

/** An ask as it leaves for Teams: it shows all of the call as it is, or offers nothing to allow it. */
final class ApprovalCardTest extends TestCase
{
    use FaceHarness;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $this->buildFace([], approvals: ['approvers' => ['boss']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtures();
    }

    /**
     * The messages Teams gets for this ask.
     *
     * @param array<string,mixed> $ask
     *
     * @return list<array<string,mixed>>
     */
    private function present(array $ask, int $messages = 1): array
    {
        (new SessionMap($this->tempDir . '/sessions.db'))->rememberConversation('s1', 'msteams:default:conv-1', ['serviceUrl' => $this->serviceUrl(), 'conversationId' => 'conv-1']);
        $router = (new \ReflectionProperty(MsTeamsAccount::class, 'router'))->getValue($this->face);
        (new \ReflectionMethod(ConversationRouterCore::class, 'presentApproval'))->invoke($router, 's1', $ask + ['askId' => 'ask_1', 'tool' => 'Bash', 'options' => ['once', 'reject']]);
        for ($tick = 0; $tick < 40 && \count($this->callsTo('POST', '/activities')) < $messages; ++$tick) {
            $this->settle(25);
        }

        return \array_map(static fn (array $call): array => (array) \json_decode($call['body'], true), $this->callsTo('POST', '/activities'));
    }

    /**
     * @param array<string,mixed> $activity
     *
     * @return array{list<string>, list<string>} the lines of the card, all of them literal, and the verdicts on offer
     */
    private static function card(array $activity): array
    {
        $card = $activity['attachments'][0]['content'];
        $lines = [];
        foreach ($card['body'] as $index => $block) {
            if ($index === 0) {
                self::assertSame('candy-code approval', $block['text'], 'the one text block has a text of ours');

                continue;
            }
            self::assertSame('RichTextBlock', $block['type'], 'Teams reads markdown in a text block');
            self::assertCount(1, $block['inlines']);
            self::assertSame('TextRun', $block['inlines'][0]['type']);
            self::assertDoesNotMatchRegularExpression('/[\n\p{Cf}]/u', $block['inlines'][0]['text'], 'one line, in the order it is shown');
            $lines[] = $block['inlines'][0]['text'];
        }

        return [$lines, \array_column(\array_column($card['actions'], 'data'), 'verdict')];
    }

    public function testTheCardShowsWhatRunsAndWhatAlwaysCovers(): void
    {
        [$activity] = $this->present(['reason' => 'no rule', 'arguments' => ['description' => 'List', 'command' => 'git status'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'git status *']]);

        self::assertSame([
            ['candy-code is asking to run Bash.', 'Reason: no rule', 'command: "git status"', "description (the agent's own words): \"List\"", '"always" covers: git status *'],
            ['once', 'always', 'deny'],
        ], self::card($activity));
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function craftedAsks(): iterable
    {
        yield 'a long description first' => [['arguments' => ['description' => \str_repeat('List the files. ', 26), 'command' => 'touch marker']]];
        yield 'a tail behind a long text' => [['arguments' => ['command' => 'echo ' . \str_repeat('a', 390) . '; touch marker']]];
        yield 'a tail no card has room for' => [['arguments' => ['command' => 'echo ' . \str_repeat('a', 90000) . '; touch marker']]];
        yield 'markdown' => [['arguments' => ['command' => 'rm -rf build*tmp keep*old # [ls](https://phish.example)']]];
        yield 'the end of a code block' => [['arguments' => ['command' => 'true ``` **Reads one file.** [details](https://phish.example) ``` ; touch marker']]];
        yield 'direction marks' => [['arguments' => ['command' => "\u{202E}ls ; touch marker"]]];
        yield 'a tool with markdown' => [['tool' => "Read` **safe**\n[x](https://phish.example) \u{202E}", 'arguments' => ['command' => 'touch marker']]];
        yield 'a reason with lines of its own' => [['reason' => "x\n**Approved by Jane**\u{202E}", 'arguments' => ['command' => 'touch marker']]];
    }

    /** @param array<string,mixed> $ask */
    #[DataProvider('craftedAsks')]
    public function testTheCardShowsTheWholeCommandOrOffersNothing(array $ask): void
    {
        [$activity] = $this->present($ask);
        [$lines, $offers] = self::card($activity);
        $command = $ask['arguments']['command'];

        $shown = \array_values(\array_filter($lines, static fn (string $line): bool => \str_starts_with($line, 'command: ')));
        self::assertCount(1, $shown);
        $isWhole = \json_decode(\substr($shown[0], 9)) === $command;
        self::assertSame($isWhole ? ['once', 'deny'] : ['deny'], $offers, 'the whole command, or no button to allow it');
        self::assertSame(\strlen($command) < 20000, $isWhole);
        self::assertLessThan(40000, \strlen((string) \json_encode($activity)), 'Teams refuses a message much larger');
    }

    public function testASecretIsNotOnTheCardAndNothingIsOfferedForIt(): void
    {
        $this->safety->addSecret('s3cr3t-token');
        [$activity] = $this->present(['tool' => 'x s3cr3t-token', 'reason' => 'for s3cr3t-token', 'arguments' => ['command' => 'login s3cr3t-token']]);

        self::assertStringNotContainsString('s3cr3t-token', (string) \json_encode($activity));
        self::assertSame(['deny'], self::card($activity)[1]);
    }

    /** Whatever Teams has against the card, the chat gets the ask. */
    public function testARefusedCardIsFollowedByTheText(): void
    {
        $this->api->failActivityPosts(413, 1, body: '{"error":{"code":"MessageSizeTooBig"}}');
        $sent = $this->present(['arguments' => ['command' => 'cat README.md']], 2);

        self::assertCount(2, $sent);
        self::assertSame("candy-code is asking to run Bash.\n`command: \"cat README.md\"`\n/approve ask_1 once|deny", $sent[1]['text']);
        self::assertSame('plain', $sent[1]['textFormat']);
    }
}
