<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Answers from a fixed list in the configuration, for a small team or a test.
 *
 * An entry names a person by address, by platform user id, or by both, and then
 * both have to match. Someone two entries match is refused.
 */
final class StaticAuthorizer implements AuthorizerInterface
{
    private bool $closed = false;

    /** @param list<array{userId: ?string, email: ?string, answer: AuthorizerAnswer}> $people */
    private function __construct(#[\SensitiveParameter] private readonly array $people)
    {
    }

    /**
     * @param array<array-key, mixed> $people
     *
     * @throws InvalidShapeException
     */
    public static function fromList(#[\SensitiveParameter] array $people, string $path = 'people'): self
    {
        $entries = [];
        $seen = [];
        foreach (\array_values($people) as $i => $raw) {
            $at = "{$path}[{$i}]";
            $in = StrictReader::object($raw, $at, ['account', 'grants'], ['userId', 'email', 'label']);
            $userId = $in->has('userId') ? $in->identifier('userId') : null;
            $email = $in->has('email') ? EmailAddress::normalize($in->string('email')) : null;
            if ($in->has('email') && $email === null) {
                throw new InvalidShapeException($in->at('email'), 'must be one plain email address');
            }
            if ($userId === null && $email === null) {
                throw new InvalidShapeException($at, 'must have an email or a userId');
            }
            $account = $in->identifier('account');
            foreach (['userId' => $userId, 'email' => $email, 'account' => $account] as $key => $value) {
                if ($value !== null && isset($seen[$key][$value])) {
                    throw new InvalidShapeException($in->at($key), 'is already used by another entry');
                }
                if ($value !== null) {
                    $seen[$key][$value] = true;
                }
            }
            $grants = $in->strings('grants');
            foreach ($grants as $n => $grant) {
                Identifier::check($grant, $in->at('grants') . "[{$n}]");
            }
            $label = $in->has('label') ? $in->string('label') : $account;
            if (OneLine::of($label, Principal::MAX_LABEL) === '') {
                throw new InvalidShapeException($in->at('label'), 'must contain visible text');
            }
            $entries[] = ['userId' => $userId, 'email' => $email, 'answer' => AuthorizerAnswer::allow($account, $label, $grants)];
        }

        return new self($entries);
    }

    public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
    {
        if ($this->closed) {
            return reject(new AuthorizerException(AuthorizerFailure::Stopped));
        }
        $found = \array_values(\array_filter(
            $this->people,
            static fn (array $entry): bool => ($entry['userId'] === null || $entry['userId'] === $person->userId)
                && ($entry['email'] === null || $entry['email'] === $person->email),
        ));

        return resolve(\count($found) === 1 ? $found[0]['answer'] : AuthorizerAnswer::refuse());
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
