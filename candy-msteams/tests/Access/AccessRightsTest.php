<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\MsTeams\Cards;
use CandyCode\Bundles\MsTeams\Tests\Fixture\AccessFace;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeRefusal;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Host\AuthorizesSessions;

/** What somebody who was let in may do in a Teams chat: commands, approvals, pairing, and what they hear if not. */
final class AccessRightsTest extends TestCase
{
    use AccessFace;

    protected function tearDown(): void
    {
        $this->shutDown();
    }

    private function dmOf(string $who): void
    {
        $key = 'msteams:default:dm:' . $who;
        $this->map->bind($key, 's9');
        $this->map->rememberConversation('s9', $key, ['conversationId' => 'a:dm-' . \substr($who, -2), 'serviceUrl' => $this->serviceUrl()]);
    }

    private function roomSession(): void
    {
        $this->map->bind('msteams:default:' . self::ROOM, 's9');
        $this->map->rememberConversation('s9', 'msteams:default:' . self::ROOM, ['conversationId' => self::ROOM, 'serviceUrl' => $this->serviceUrl()]);
    }

    /** @return iterable<string, array{string, list<string>, ?string}> command, what is done, what is said if it is refused */
    public static function commandsOfAReader(): iterable
    {
        yield 'new' => ['/new', [], 'new'];
        yield 'model' => ['/model x', [], 'model'];
        yield 'cost' => ['/cost', [], 'cost'];
        yield 'pair' => ['/pair', [], 'pair'];
        yield 'queue' => ['/queue x', ['send s9 queue x for acc-02'], null];
        yield 'stop' => ['/stop', ['cancel s9 for acc-02'], null];
        yield 'help' => ['/help', [], null];
        yield 'status' => ['/status', [], null];
    }

    /** @param list<string> $done */
    #[DataProvider('commandsOfAReader')]
    public function testACommandNeedsToBeListed(string $command, array $done, ?string $refused): void
    {
        $this->boot();
        $this->dmOf(Members::BOB);
        $this->take($this->dm(Members::BOB, $command));

        self::assertSame($done, $this->done());
        if ($refused !== null) {
            self::assertSame([Lang::t('channels.msteams.access.command', ['name' => $refused])], $this->said());
        } else {
            self::assertStringNotContainsString('⛔', \implode("\n", $this->said()));
        }
    }

    public function testWhatTheHostRefusesIsSaidInItsWords(): void
    {
        $this->boot();
        $this->dmOf(Members::BOB);
        $this->host->refuses = new FakeRefusal(AuthorizesSessions::DENIED, 'You may not run shell commands here.');
        $this->take($this->dm(Members::BOB, '!touch x'));

        self::assertSame(['You may not run shell commands here.'], $this->said());
    }

    // ── approvals ───────────────────────────────────────────────────────

    /** @return iterable<string, array{string, string, string, ?string, string}> who clicks, whose turn, verdict, sent as, a word of what is said */
    public static function clicks(): iterable
    {
        yield 'an admin, for somebody else' => [Members::ALICE, Members::BOB, 'always', 'always', ''];
        yield 'a reader, their own' => [Members::BOB, Members::BOB, 'once', 'once', ''];
        yield 'a reader, their own for good' => [Members::BOB, Members::BOB, 'always', null, 'approval.no_always'];
        yield 'a reader, somebody else\'s' => [Members::BOB, Members::ALICE, 'once', null, 'approval.not_yours'];
    }

    #[DataProvider('clicks')]
    public function testAClickCountsByThePolicyOfWhoeverClicks(string $who, string $whose, string $verdict, ?string $sent, string $said): void
    {
        $this->boot(['approvalRoster' => [$who]]);
        $this->roomSession();
        $this->host->push('s9', 'permission.requested', ['askId' => 'ask-1', 'tool' => 'Bash', 'arguments' => ['command' => 'touch x'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'touch *'], 'reason' => 'r', 'principalId' => $whose]);
        $this->rest();
        $card = \implode('', \array_column($this->api->calls, 'body'));
        self::assertSame(1, \preg_match('/"nonce":"([0-9a-f]+)"/', $card, $nonce));
        $before = \count($this->said());
        $this->take($this->room($who, '', changes: ['type' => 'invoke', 'value' => [Cards::DATA_KEY => 'ask-1', 'verdict' => $verdict, 'nonce' => $nonce[1]]]));

        self::assertSame($sent === null ? [] : ["respond s9 ask-1 {$sent} for acc-" . \substr($who, -2)], $this->done());
        self::assertSame($said === '' ? [] : [Lang::t('channels.msteams.' . $said)], \array_slice($this->said(), $before));
    }

    // ── pairing ─────────────────────────────────────────────────────────

    public function testWhoMayApproveEverythingAndUsePairCanPair(): void
    {
        $this->boot(['dmPolicy' => 'pairing']);
        // The roster names nobody, and nobody is paired yet.
        $this->take($this->dm(Members::BOB, 'hello'));
        self::assertSame([], $this->host->calls);
        self::assertSame(0, $this->memberLookups(), 'somebody unpaired gets a code, and is not looked up');
        $code = (string) $this->pairing->pending('default')[0]['code'];

        $this->take($this->dm(Members::ALICE, "/pair approve {$code}"));
        self::assertTrue($this->pairing->isPaired('default', Members::BOB));
        $this->take($this->dm(Members::BOB, 'hello again'));
        self::assertSame(['create', 'send s1 queue hello again for acc-02'], $this->done());
    }

    public function testNobodyPairsThemselves(): void
    {
        $this->boot(['dmPolicy' => 'pairing']);
        $this->take($this->dm(Members::BOB, 'hello'), $this->dm(Members::CAROL, 'hello'));
        foreach ($this->pairing->pending('default') as $row) {
            $this->take($this->dm((string) $row['userId'], "/pair approve {$row['code']}"));
        }

        self::assertFalse($this->pairing->isPaired('default', Members::BOB));
        self::assertFalse($this->pairing->isPaired('default', Members::CAROL));
        self::assertSame([], $this->host->calls);
    }

    public function testThereIsNoPairingWhenTheDirectoryDecides(): void
    {
        $this->boot();
        $code = (string) $this->pairing->request('default', Members::CAROL)['code'];
        $this->take($this->dm(Members::ALICE, "/pair approve {$code}"), $this->room(Members::ALICE, '/pair'));

        self::assertFalse($this->pairing->isPaired('default', Members::CAROL));
        self::assertSame(\array_fill(0, 2, Lang::t('channels.msteams.access.command', ['name' => 'pair'])), $this->said());
    }

    public function testHelpIsForEverybodyWhoIsLetIn(): void
    {
        $this->boot();
        $this->take($this->room(Members::BOB, '/help'));

        self::assertStringContainsString(Lang::t('channels.msteams.help.heading'), $this->said()[0]);
    }
}
