<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\MsTeams\Commands;
use CandyCode\Bundles\MsTeams\Tests\Fixture\AccessFace;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `/whoami` tells everybody who is let in what they may do, and nobody else anything. */
final class WhoAmITest extends TestCase
{
    use AccessFace;

    protected function tearDown(): void
    {
        if (isset($this->door)) {
            $this->shutDown();
        }
    }

    public function testItTellsWhatCountsWhereItIsAsked(): void
    {
        $this->boot(authorization: [
            'profiles' => [
                'admin' => ['tools' => ['Read', 'Bash'], 'deny' => ['Write'], 'commands' => ['model'], 'approve' => 'any', 'dmOnly' => true],
                'reader' => ['tools' => ['Read']],
            ],
            'assign' => [
                ['grant' => 'role:admin', 'profile' => 'admin'],
                ['grant' => 'role:admin', 'profile' => 'reader'],
            ],
        ]);
        $this->take($this->dm(Members::ALICE, '/whoami'), $this->room(Members::ALICE, '/whoami'));

        $said = \array_map(static fn (string $text): string => \str_replace("\u{200B}", '', $text), $this->said());
        self::assertStringContainsString("You are Alice Example, account acc-01.\nIn direct messages with the bot:\nProfiles: admin, reader\nTools: Read, Bash\nNever allowed: Write\nCommands: ", $said[0]);
        self::assertStringContainsString('/model', $said[0]);
        self::assertStringContainsString(Lang::t('channels.msteams.whoami.approve_any'), $said[0]);
        self::assertSame("You are Alice Example.\nIn rooms like this one:\nProfiles: reader\nFor the details, write /whoami to me in a direct message.", $said[1], 'the others in the room read along');
        self::assertStringNotContainsString('@example.com', \implode('', $said));
        self::assertSame([], $this->host->calls, 'the host has nothing to do with it');
    }

    public function testANameIsShownAsItIs(): void
    {
        $this->boot();
        $this->api->setMember(Members::teamsId(Members::BOB), Members::answer(Members::BOB, 'bob', ['name' => '[Bob](https://example.com)']));
        $this->take($this->dm(Members::BOB, '/whoami'));

        $post = $this->api->lastCallFor('/activities', 'POST');
        self::assertSame('plain', ((array) \json_decode($post['body'] ?? '', true))['textFormat']);
    }

    public function testNobodyElseHearsAnything(): void
    {
        $this->boot();
        $this->take($this->dm(Members::CAROL, '/whoami'));

        self::assertSame([Lang::t('channels.msteams.access.refused')], $this->said());
    }

    /** @return iterable<string, array{bool}> */
    public static function modes(): iterable
    {
        yield 'on' => [true];
        yield 'off' => [false];
    }

    #[DataProvider('modes')]
    public function testItExistsOnlyWithAccessControl(bool $on): void
    {
        self::assertSame($on ? ['name' => 'whoami', 'args' => []] : null, Commands::parseText('<at>bot</at> /whoami', $on));
        self::assertSame($on, \str_contains(Commands::helpText($on), '/whoami'));
    }

    public function testHelpListsItHere(): void
    {
        $this->boot();
        $this->take($this->dm(Members::BOB, '/help'));

        self::assertStringContainsString('/whoami', $this->said()[0]);
    }
}
