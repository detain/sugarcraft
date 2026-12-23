<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerInterface;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Bridge\PeopleServeClient;
use SugarCraft\Plugins\Bridge\Speaker;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Access control around a {@see FakeGuardedHost}: a directory a test can change, a clock
 * that is a number, and a loop whose timers fire by hand.
 */
final class AccessBench implements AuthorizerInterface
{
    public const CACHE_SECONDS = 100;

    /** @var array<string, list<string>|null> name → grants; null while the directory cannot be asked */
    public array $directory = [
        'alice' => ['role:admin'],
        'bob' => ['role:reader'],
        'erin' => ['role:own'],
    ];

    public float $now = 1000.0;

    /** @var list<string> who was looked up */
    public array $lookups = [];

    /** @var null|Deferred<null> while set, lookups wait for it */
    public ?Deferred $slow = null;

    public readonly FakeGuardedHost $host;
    public readonly ManualLoop $loop;
    public readonly RecordingLog $log;
    public readonly AuthorizationGate $gate;
    public readonly PeopleServeClient $people;

    public function __construct(string $dir)
    {
        $this->host = new FakeGuardedHost();
        $this->loop = new ManualLoop();
        $this->log = new RecordingLog();
        $config = AuthorizationConfig::fromArray([
            'enabled' => true,
            'authorizer' => ['type' => 'static', 'people' => []],
            'cacheSeconds' => self::CACHE_SECONDS,
            'profiles' => [
                'admin' => ['tools' => ['Read', 'Bash'], 'modeCeiling' => 'auto', 'commands' => ['new', 'model', 'queue', 'stop', 'pair'], 'approve' => 'any'],
                'reader' => ['tools' => ['Read'], 'commands' => ['queue'], 'approve' => 'none'],
                'own' => ['tools' => ['Edit'], 'commands' => ['queue', 'pair'], 'approve' => 'own'],
            ],
            'assign' => [
                ['grant' => 'role:admin', 'profile' => 'admin'],
                ['grant' => 'role:reader', 'profile' => 'reader'],
                ['grant' => 'role:own', 'profile' => 'own'],
            ],
        ]);
        $this->gate = new AuthorizationGate($config, $this, AccountPins::open($dir . '/pins/account-pins.db'), $this->loop, fn (): float => $this->now);
        $this->people = new PeopleServeClient($this->host, $this->gate, $this->log, $this->loop, self::CACHE_SECONDS);
    }

    public static function person(string $name): PersonIdentity
    {
        return new PersonIdentity('msteams', 't', $name, $name . '@example.com');
    }

    public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
    {
        $this->lookups[] = $person->userId;
        $answer = function () use ($person): PromiseInterface {
            $grants = \array_key_exists($person->userId, $this->directory) ? $this->directory[$person->userId] : [];

            return match ($grants) {
                null => reject(new \RuntimeException('no directory')),
                [] => resolve(AuthorizerAnswer::refuse()),
                default => resolve(AuthorizerAnswer::allow($person->userId, \ucfirst($person->userId), $grants)),
            };
        };

        return $this->slow === null ? $answer() : $this->slow->promise()->then($answer);
    }

    public function close(): void
    {
    }

    /** Lets somebody in as a face does. */
    public function speaker(string $name, Place $place = Place::Room): Speaker
    {
        $speaker = null;
        $this->letIn($name, $place)->then(static function (Speaker $admitted) use (&$speaker): void {
            $speaker = $admitted;
        });

        return $speaker ?? throw new \LogicException("{$name} was not let in");
    }

    /** @return PromiseInterface<Speaker> */
    private function letIn(string $name, Place $place): PromiseInterface
    {
        $person = self::person($name);

        return $this->gate->authorize($person, $place)->then(function ($decision) use ($name, $place, $person): Speaker {
            if (!$decision->isAllowed()) {
                $this->people->withdraw($person, $place);

                throw new \RuntimeException('refused');
            }

            return $this->people->admit($person, $place, $decision, fn (): PromiseInterface => $this->letIn($name, $place));
        });
    }

    /** @return array<string, mixed> somebody let in, as a face names them to the router */
    public function actor(string $name, Place $place = Place::Room): array
    {
        $speaker = $this->speaker($name, $place);

        return ['userId' => $name, 'name' => $speaker->principal->label, Speaker::KEY => $speaker];
    }
}
