<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * What an authorizer said about one person: no, or yes with the account and its
 * grants. Grants are opaque strings; what they mean is up to the profiles.
 */
final class AuthorizerAnswer
{
    public const VERSION = 1;

    /** Bytes an answer may have, whatever way it arrives. */
    public const MAX_BYTES = 65_536;

    /** @param list<string> $grants */
    private function __construct(
        public readonly bool $allowed,
        public readonly string $account,
        public readonly string $label,
        public readonly array $grants,
    ) {
    }

    public static function refuse(): self
    {
        return new self(false, '', '', []);
    }

    /**
     * @param array<array-key, mixed> $grants
     *
     * @throws InvalidShapeException
     */
    public static function allow(string $account, string $label, array $grants): self
    {
        Identifier::require($account, 'account.id');
        $label = OneLine::of($label, Principal::MAX_LABEL);
        if ($label === '') {
            throw new InvalidShapeException('account.label', 'must contain visible text');
        }
        if (!\array_is_list($grants)) {
            throw new InvalidShapeException('grants', 'must be a list');
        }
        foreach ($grants as $i => $grant) {
            if (!\is_string($grant)) {
                throw new InvalidShapeException("grants[{$i}]", 'must be a non-empty string');
            }
            Identifier::require($grant, "grants[{$i}]");
        }

        return new self(true, $account, $label, \array_values(\array_unique($grants)));
    }

    public function toJson(): string
    {
        $data = ['version' => self::VERSION, 'allowed' => $this->allowed];
        if ($this->allowed) {
            $data['account'] = ['id' => $this->account, 'label' => $this->label];
            $data['grants'] = $this->grants;
        }

        return \json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * Accepts exactly the two documented shapes. A "no" that names an account, or a
     * "yes" that lacks one, comes from a broken program and is neither.
     *
     * @throws InvalidShapeException
     */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        if (\strlen($json) > self::MAX_BYTES) {
            throw new InvalidShapeException('answer', 'is too long');
        }
        $data = StrictReader::decode($json, 'answer');
        $yes = ($data['allowed'] ?? null) === true;
        $in = StrictReader::object($data, 'answer', $yes ? ['version', 'allowed', 'account', 'grants'] : ['version', 'allowed']);
        $in->int('version', self::VERSION, self::VERSION);
        if (!$in->bool('allowed')) {
            return self::refuse();
        }
        $account = StrictReader::object($in->raw('account'), $in->at('account'), ['id', 'label']);

        return self::allow($account->string('id'), $account->string('label'), $in->list('grants'));
    }
}
