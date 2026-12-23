<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * The person a turn runs for: who they are on the chat platform, and the account
 * the operator's directory knows them by.
 *
 * `id` and `account` decide things. `label` is only shown, and is cut to one line
 * of visible text; a host that puts it in front of a model still has to escape it.
 */
final class Principal
{
    public const MAX_LABEL = 64;

    public readonly string $label;

    /**
     * @param string $id      the platform's user id
     * @param string $account the account id in the operator's directory
     *
     * @throws InvalidShapeException
     */
    public function __construct(
        public readonly string $platform,
        public readonly string $id,
        public readonly string $account,
        string $label,
    ) {
        Identifier::require($platform, 'platform');
        Identifier::require($id, 'id');
        Identifier::require($account, 'account');
        $this->label = OneLine::of($label, self::MAX_LABEL);
        if ($this->label === '') {
            throw new InvalidShapeException('label', 'must contain visible text');
        }
    }

    /** @return array{platform: string, id: string, account: string, label: string} */
    public function toArray(): array
    {
        return ['platform' => $this->platform, 'id' => $this->id, 'account' => $this->account, 'label' => $this->label];
    }

    /**
     * Exactly the shape {@see toArray()} writes: every key present, no other key.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidShapeException
     */
    public static function fromArray(array $data): self
    {
        $in = StrictReader::object($data, '', ['platform', 'id', 'account', 'label']);

        return new self($in->string('platform'), $in->string('id'), $in->string('account'), $in->string('label'));
    }
}
