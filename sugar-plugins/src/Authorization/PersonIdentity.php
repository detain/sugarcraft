<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Who the chat platform says sent a message.
 *
 * `platform`, `tenantId` and `userId` together identify the person and are
 * compared exactly, so a platform whose ids are not case-sensitive has to pass
 * them in one spelling. `email` finds the account and is null unless it is one
 * plain address, see {@see EmailAddress}. `name` is for display; nothing may
 * match on it.
 */
final class PersonIdentity
{
    public readonly ?string $email;
    public readonly ?string $upn;
    public readonly string $name;
    public readonly bool $guest;

    /** @throws InvalidShapeException */
    public function __construct(
        public readonly string $platform,
        public readonly string $tenantId,
        public readonly string $userId,
        ?string $email,
        ?string $upn = null,
        string $name = '',
        bool $guest = false,
    ) {
        Identifier::require($platform, 'platform');
        Identifier::require($tenantId, 'tenantId');
        Identifier::require($userId, 'userId');
        $this->email = $email === null ? null : EmailAddress::normalize($email);
        $this->upn = $upn === null || Identifier::problem($upn) !== null ? null : $upn;
        $this->name = OneLine::of($name, 128);
        // Entra writes a guest's home address into the UPN this way. Read from the
        // raw value, so a UPN that was dropped above still counts.
        $this->guest = $guest || \stripos((string) $upn, '#EXT#') !== false;
    }

    /** One string per person, for use as an array key. */
    public function key(): string
    {
        return self::keyOf($this->platform, $this->tenantId, $this->userId);
    }

    public static function keyOf(string $platform, string $tenantId, string $userId): string
    {
        // Identifiers hold no control characters, so NUL cannot occur in one.
        return "{$platform}\0{$tenantId}\0{$userId}";
    }
}
