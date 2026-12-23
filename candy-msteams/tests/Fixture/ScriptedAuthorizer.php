<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Fixture;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerInterface;
use SugarCraft\Plugins\Authorization\PersonIdentity;

use function React\Promise\reject;
use function React\Promise\resolve;

/** A directory a test can change. */
final class ScriptedAuthorizer implements AuthorizerInterface
{
    public int $lookups = 0;

    /** @param array<string, null|list<string>> $grants object id → grants; null: it cannot be asked about them; missing: unknown */
    public function __construct(public array $grants)
    {
    }

    public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
    {
        $this->lookups++;
        if (!\array_key_exists($person->userId, $this->grants)) {
            return resolve(AuthorizerAnswer::refuse());
        }
        $grants = $this->grants[$person->userId];

        return $grants === null
            ? reject(new \RuntimeException('the directory is down'))
            : resolve(AuthorizerAnswer::allow('acc-' . \substr($person->userId, -2), $person->name, $grants));
    }

    public function close(): void
    {
    }
}
