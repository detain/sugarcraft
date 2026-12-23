<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Who the chat platform says sent a message.
 *
 * `platform`, `tenantId` and `userId` together identify the person and are
 * compared exactly, in the one spelling of {@see Identifier::spelling()}. `email` finds the account and is null unless it is one
 * plain address, see {@see EmailAddress}. `name` is for display; nothing may
 * match on it.
 */
final class PersonIdentity
{
    public readonly string $tenantId;
    public readonly string $userId;
    public readonly ?string $email;
    public readonly ?string $upn;
    public readonly string $name;
    public readonly bool $guest;

    /** @throws InvalidShapeException */
    public function __construct(
        public readonly string $platform,
        string $tenantId,
        string $userId,
        ?string $email,
        ?string $upn = null,
        string $name = '',
        bool $guest = false,
    ) {
        Identifier::check($platform, 'platform');
        $this->tenantId = Identifier::spelling(Identifier::check($tenantId, 'tenantId'));
        $this->userId = Identifier::spelling(Identifier::check($userId, 'userId'));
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
        // Identifiers hold no control characters, so NUL cannot occur in one.
        return "{$this->platform}\0{$this->tenantId}\0{$this->userId}";
    }
}
