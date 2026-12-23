<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Access\MemberException;
use CandyCode\Bundles\MsTeams\Access\Sender;
use CandyCode\Bundles\MsTeams\Access\TeamsMember;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\PersonIdentity;

/** What the member lookup may answer, and whom each answer identifies. */
final class TeamsMemberTest extends TestCase
{
    /** @param array<string, mixed> $changes */
    private static function identify(array $changes): PersonIdentity
    {
        $sender = Sender::of(Members::activity(Members::ALICE, 'https://smba.trafficmanager.net/amer'));
        self::assertNotNull($sender);

        return TeamsMember::identify(Members::answer(changes: $changes), $sender, Members::TENANT);
    }

    public function testAMemberIsIdentifiedWithTheIdsAndAddressesTeamsGave(): void
    {
        $person = self::identify(['userPrincipalName' => 'a.example@example.com']);

        self::assertSame(
            ['msteams', Members::TENANT, Members::ALICE, 'alice@example.com', 'a.example@example.com', 'Alice Example', false],
            [$person->platform, $person->tenantId, $person->userId, $person->email, $person->upn, $person->name, $person->guest],
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sameMember(): iterable
    {
        yield 'object id under its other name' => [['objectId' => null, 'aadObjectId' => Members::ALICE]];
        yield 'both names' => [['aadObjectId' => Members::ALICE]];
        yield 'upper case ids' => [['objectId' => \strtoupper(Members::ALICE), 'tenantId' => \strtoupper(Members::TENANT)]];
        yield 'no role' => [['userRole' => null]];
        yield 'no name' => [['name' => null]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('sameMember')]
    public function testWhatMayDifferLeavesThePersonTheSame(array $changes): void
    {
        $person = self::identify($changes);

        self::assertSame(self::identify([])->key(), $person->key());
        self::assertFalse($person->guest);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function guests(): iterable
    {
        yield 'by the principal name' => [['userPrincipalName' => 'alice_other.example#EXT#@example.onmicrosoft.com', 'userRole' => null]];
        yield 'by userRole' => [['userRole' => 'guest']];
        yield 'by role' => [['userRole' => null, 'role' => 'Guest']];
        yield 'by userType' => [['userType' => 'Guest']];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('guests')]
    public function testAGuestIsRecognized(array $changes): void
    {
        self::assertTrue(self::identify($changes)->guest);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusable(): iterable
    {
        foreach (['objectId', 'email', 'userPrincipalName', 'tenantId'] as $field) {
            yield "no {$field}" => [[$field => null]];
            yield "empty {$field}" => [[$field => ' ']];
            yield "{$field} is not text" => [[$field => 7]];
        }
        yield 'somebody else' => [['objectId' => Members::BOB]];
        yield 'two object ids that differ' => [['aadObjectId' => Members::BOB]];
        yield 'another tenant' => [['tenantId' => '99999999-2222-3333-4444-555555555555']];
        yield 'an anonymous meeting member' => [['userRole' => 'anonymous']];
        yield 'a role that is not text' => [['userRole' => ['user']]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('unusable')]
    public function testAnAnswerThatDoesNotNameThePersonIsRefused(array $changes): void
    {
        try {
            self::identify($changes);
        } catch (MemberException $e) {
            self::assertFalse($e->unavailable);
            foreach (['alice', Members::ALICE, Members::BOB, Members::TENANT] as $private) {
                self::assertStringNotContainsStringIgnoringCase($private, $e->getMessage());
            }

            return;
        }
        self::fail('identified somebody');
    }
}
