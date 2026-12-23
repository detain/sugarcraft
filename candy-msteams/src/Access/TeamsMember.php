<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\PersonIdentity;

/**
 * The one place that knows what the Bot Framework answers about a member of a
 * conversation (`GET /v3/conversations/{id}/members/{user}`).
 *
 * Microsoft documents the SDK call and not these fields, so nothing here is assumed: an
 * answer without one of the required fields identifies nobody.
 *
 *     {"id": "29:1a…", "objectId": "<guid>", "name": "Jane", "email": "jane@example.com",
 *      "userPrincipalName": "jane@example.com", "tenantId": "<guid>", "userRole": "user"}
 */
final class TeamsMember
{
    /** The platform of a person who was looked up in Teams. */
    public const PLATFORM = 'msteams';

    /** The object id goes by both names, depending on the endpoint and the SDK that asks. */
    private const OBJECT_ID = ['objectId', 'aadObjectId'];

    /** Any of these may say what kind of member this is, and none has to be there. */
    private const KIND = ['userRole', 'role', 'userType'];

    /**
     * The person behind $sender, from what Teams answered about them.
     *
     * @param array<mixed> $answer
     * @param string       $tenantId the account's own tenant, in the spelling of channels.json
     *
     * @throws MemberException when the answer does not name exactly this person
     */
    public static function identify(array $answer, Sender $sender, string $tenantId): PersonIdentity
    {
        $ids = [];
        foreach (self::OBJECT_ID as $field) {
            if (isset($answer[$field])) {
                $ids[] = \strtolower(self::required($answer, $field));
            }
        }
        if ($ids === []) {
            throw MemberException::refused('no object id');
        }
        foreach ($ids as $id) {
            if ($id !== $sender->objectId) {
                throw MemberException::refused('another object id than the message');
            }
        }
        if (\strcasecmp(self::required($answer, 'tenantId'), $tenantId) !== 0) {
            throw MemberException::refused('another tenant');
        }

        $guest = false;
        foreach (self::KIND as $field) {
            $kind = $answer[$field] ?? '';
            if (!\is_string($kind)) {
                throw MemberException::refused("{$field} is not text");
            }
            $kind = \strtolower(\trim($kind));
            if (\str_contains($kind, 'anonymous')) {
                throw MemberException::refused('an anonymous member');
            }
            $guest = $guest || \str_contains($kind, 'guest');
        }

        $name = $answer['name'] ?? '';
        try {
            $person = new PersonIdentity(
                self::PLATFORM,
                $tenantId,
                $sender->objectId,
                self::required($answer, 'email'),
                self::required($answer, 'userPrincipalName'),
                \is_string($name) ? $name : '',
                $guest,
            );
        } catch (InvalidShapeException $e) {
            throw MemberException::refused('an unusable id: ' . $e->getMessage());
        }

        return $person;
    }

    /** @param array<mixed> $answer */
    private static function required(array $answer, string $field): string
    {
        $value = $answer[$field] ?? null;
        if (!\is_string($value) || \trim($value) === '') {
            throw MemberException::refused("no {$field}");
        }

        return $value;
    }
}
