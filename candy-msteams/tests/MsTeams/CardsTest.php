<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\MsTeams\Cards;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;

/**
 * docs/SPEC.md §8.4 card-shape pins: the approval envelope Teams expects, the answer
 * vocabulary shared by both answer paths, and the retired replacement that
 * leaves NO action behind. Pure builders — no fake needed, no network, no
 * wall clock. The roster leg below is display-only by design; the answer
 * WALL lives in the router and is pinned in its own window.
 */
final class CardsTest extends TestCase
{
    public function testTheApprovalCardCarriesTheAskAndThreeSubmitActions(): void
    {
        $prompt = ApprovalPrompt::of(
            ['tool' => 'Bash', 'reason' => 'no rule', 'arguments' => ['command' => 'ls -la'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'ls *']],
            static fn (string $text): string => $text,
            static fn (string $key, array $params = []): string => Lang::t('channels.msteams.' . $key, $params),
        );
        $card = Cards::approvalCard('ask_9', $prompt, ['**boss**', 'backup']);

        self::assertSame('AdaptiveCard', $card['type']);
        self::assertSame('1.4', $card['version']);
        self::assertSame(Cards::CARD_SCHEMA, $card['$schema']);
        self::assertSame(['TextBlock', 'candy-code approval'], [$card['body'][0]['type'], $card['body'][0]['text']]);
        $lines = [];
        foreach (\array_slice($card['body'], 1) as $block) {
            self::assertSame('RichTextBlock', $block['type'], 'a text block would read markdown');
            self::assertCount(1, $block['inlines']);
            self::assertSame('TextRun', $block['inlines'][0]['type']);
            $lines[] = $block['inlines'][0]['text'];
        }
        self::assertSame(['candy-code is asking to run Bash.', 'Reason: no rule', 'command: "ls -la"', '"always" covers: ls *', 'Approvers: **boss**, backup'], $lines);
        self::assertSame('Monospace', $card['body'][3]['inlines'][0]['fontType']);

        self::assertCount(3, $card['actions']);
        $words = [];
        foreach ($card['actions'] as $action) {
            self::assertSame('Action.Submit', $action['type']);
            self::assertSame('ask_9', $action['data'][Cards::DATA_KEY]);
            $words[] = $action['data']['verdict'];
        }
        self::assertSame(['once', 'always', 'deny'], $words, 'the ask must offer exactly the docs/SPEC.md §8.4 vocabulary');
    }

    public function testTheCardActivityWrapsTheAdaptiveContentType(): void
    {
        $activity = Cards::cardActivity('app-9', Cards::retiredCard('done'));

        self::assertSame('message', $activity['type']);
        self::assertSame('application/vnd.microsoft.card.adaptive', $activity['attachments'][0]['contentType']);
        self::assertSame('done', $activity['attachments'][0]['content']['body'][0]['inlines'][0]['text']);
    }

    public function testTheRetiredCardLeavesNoClickableAction(): void
    {
        $card = Cards::retiredCard('✅ Approved once by boss');

        self::assertSame('AdaptiveCard', $card['type']);
        self::assertArrayNotHasKey('actions', $card, 'a retired card must not collect a second answer');
        self::assertSame([['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => '✅ Approved once by boss', 'isSubtle' => true]]]], $card['body'], 'a text run reads no markdown out of a name');
    }

    public function testTheTextFallbackParsesBothFormsAndMapsTheVerdict(): void
    {
        self::assertSame(
            ['askId' => 'ask_9', 'verdict' => 'once'],
            Cards::parseTextApprove('/approve ask_9'),
            'a bare /approve answers once — the conservative reading',
        );
        self::assertSame(
            ['askId' => 'ask_9', 'verdict' => 'reject'],
            Cards::parseTextApprove('  /APPROVE ask_9 DENY  '),
            'deny maps to the serve-side reject word',
        );
        self::assertSame(
            ['askId' => 'ask_9', 'verdict' => 'always'],
            Cards::parseTextApprove('/approve ask_9 always'),
        );
        self::assertNull(Cards::parseTextApprove('please approve this'));
        self::assertNull(Cards::parseTextApprove('/approve'), 'an approval line without an id is not an answer');
        self::assertNull(Cards::parseTextApprove('/approve ask_9 maybe'), 'unknown verdict words are not answers');
    }

    public function testTheSubmitValueCarriesTheSameVocabulary(): void
    {
        self::assertSame(
            ['askId' => 'ask_9', 'verdict' => 'always', 'nonce' => ''],
            Cards::parseSubmitValue([Cards::DATA_KEY => 'ask_9', 'verdict' => 'ALWAYS']),
            'a nonce-less value parses (it is the pre-C-1/crafted shape) — the router gate refuses it fail-closed',
        );
        self::assertNull(
            Cards::parseSubmitValue([Cards::DATA_KEY => 'ask_9', 'verdict' => 'wat']),
            'SEC-8: an unknown verdict word inside a crafted submit fails CLOSED — no grant, the ask stays pending',
        );
        self::assertNull(
            Cards::parseSubmitValue([Cards::DATA_KEY => 'ask_9']),
            'SEC-8: a submit with no verdict key at all fails CLOSED',
        );
        self::assertNull(
            Cards::parseSubmitValue([Cards::DATA_KEY => 'ask_9', 'verdict' => '']),
            'SEC-8: an empty verdict string fails CLOSED — only approvalCard-minted words are answers',
        );
        self::assertNull(Cards::parseSubmitValue(['command' => 'anything-else']), 'ordinary value objects are not approvals');
        self::assertNull(Cards::parseSubmitValue([Cards::DATA_KEY => '']));
    }

    public function testTheVerdictMapIsTheSharedLawAcrossBothAnswerPaths(): void
    {
        self::assertSame(['once' => 'once', 'always' => 'always', 'deny' => 'reject'], Cards::VERDICTS);
    }
}
