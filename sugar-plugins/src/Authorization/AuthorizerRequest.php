<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** The question an authorizer gets, as one JSON object. */
final class AuthorizerRequest
{
    public const VERSION = 1;

    public function __construct(
        public readonly PersonIdentity $person,
        public readonly ?string $pinnedAccount,
    ) {
    }

    public function toJson(): string
    {
        return \json_encode([
            'version' => self::VERSION,
            'platform' => $this->person->platform,
            'tenantId' => $this->person->tenantId,
            'userId' => $this->person->userId,
            'email' => $this->person->email,
            'upn' => $this->person->upn,
            'name' => $this->person->name,
            'guest' => $this->person->guest,
            'pinnedAccount' => $this->pinnedAccount,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** @throws InvalidShapeException */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        $in = StrictReader::object(StrictReader::decode($json, 'request'), 'request', [
            'version', 'platform', 'tenantId', 'userId', 'email', 'upn', 'name', 'guest', 'pinnedAccount',
        ]);
        $in->int('version', self::VERSION, self::VERSION);
        $name = $in->raw('name');
        if (!\is_string($name)) {
            throw new InvalidShapeException($in->at('name'), 'must be a string');
        }

        return new self(
            new PersonIdentity(
                $in->identifier('platform'),
                $in->identifier('tenantId'),
                $in->identifier('userId'),
                $in->raw('email') === null ? null : $in->string('email'),
                $in->raw('upn') === null ? null : $in->string('upn'),
                $name,
                $in->bool('guest'),
            ),
            $in->raw('pinnedAccount') === null ? null : $in->identifier('pinnedAccount'),
        );
    }
}
