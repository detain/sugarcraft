<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Fixture;

/**
 * People of an invented company, as the member lookup shows them. The shapes follow what
 * Microsoft's own SDKs read; no real tenant has confirmed them yet.
 */
final class Members
{
    public const TENANT = '11111111-2222-3333-4444-5555aaaabbbb';

    public const ALICE = 'aaaaaaaa-0000-4000-8000-000000000001';
    public const BOB = 'aaaaaaaa-0000-4000-8000-000000000002';
    public const CAROL = 'aaaaaaaa-0000-4000-8000-000000000003';
    public const DAVE = 'aaaaaaaa-0000-4000-8000-000000000004';

    /** `from.id` of somebody, which is not their object id. */
    public static function teamsId(string $objectId): string
    {
        return '29:1' . \substr($objectId, -2) . 'handle';
    }

    /**
     * @param array<string, mixed> $changes a null value takes the field away
     *
     * @return array<string, mixed>
     */
    public static function answer(string $objectId = self::ALICE, string $first = 'alice', array $changes = []): array
    {
        $answer = $changes + [
            'id' => self::teamsId($objectId),
            'objectId' => $objectId,
            'name' => \ucfirst($first) . ' Example',
            'givenName' => \ucfirst($first),
            'surname' => 'Example',
            'email' => $first . '@example.com',
            'userPrincipalName' => $first . '@example.com',
            'tenantId' => self::TENANT,
            'userRole' => 'user',
        ];

        return \array_filter($answer, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * An activity as Teams sends it from somebody.
     *
     * @param array<string, mixed> $changes replace whole top-level keys
     *
     * @return array<string, mixed>
     */
    public static function activity(string $objectId, string $serviceUrl, array $changes = []): array
    {
        return $changes + [
            'type' => 'message',
            'id' => 'act-' . \bin2hex(\random_bytes(6)),
            'channelId' => 'msteams',
            'serviceUrl' => $serviceUrl,
            'from' => ['id' => self::teamsId($objectId), 'aadObjectId' => $objectId, 'name' => 'Somebody'],
            'conversation' => ['id' => 'a:dm-' . \substr($objectId, -2), 'conversationType' => 'personal', 'tenantId' => self::TENANT],
            'text' => 'hello',
        ];
    }
}
