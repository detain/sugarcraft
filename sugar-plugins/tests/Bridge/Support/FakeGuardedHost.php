<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;
use SugarCraft\Plugins\Host\AuthorizesSessions;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * A host with guarded sessions that writes down every call. It holds nobody to anything:
 * what a test looks at is who a call was made for, and under which policy that person was.
 */
final class FakeGuardedHost implements AuthorizesSessions
{
    /** @var list<string> every call that does something, as `method session who text` */
    public array $calls = [];

    /** @var array<string, AccessPolicy> `session who` → what they may do now */
    public array $policies = [];

    /** While true, authorizations wait until {@see release()}. */
    public bool $hold = false;

    /** @var list<\React\Promise\Deferred<string>> */
    private array $held = [];

    /** How many of the next calls made for somebody find that the host forgot them. */
    public int $forgets = 0;

    /** What every call made for somebody is refused with, while set. */
    public ?\Throwable $refuses = null;

    /** @var null|\Closure(): void what happens while a call for somebody is dealt with */
    public ?\Closure $during = null;

    /** How it says a message was taken. */
    public string $admitted = 'started';

    /** What a session is doing when it is asked. */
    public string $status = 'idle';

    /** @var list<array<string, mixed>> */
    public array $pending = [];

    /** @var list<\Closure(array<string, mixed>): void> */
    private array $listeners = [];

    private int $sessions = 0;

    public function authorizeSession(string $sessionId, Principal $principal, AccessPolicy $policy): PromiseInterface
    {
        $this->calls[] = "authorize {$sessionId} {$principal->account} " . ($policy->tools === [] ? 'nothing' : \implode(',', $policy->tools));
        $this->policies["{$sessionId} {$principal->account}"] = $policy;
        if ($this->hold) {
            $this->held[] = $held = new \React\Promise\Deferred();

            return $held->promise()->then(static fn (): string => $principal->account);
        }

        return resolve($principal->account);
    }

    public function release(): void
    {
        $this->hold = false;
        [$held, $this->held] = [$this->held, []];
        foreach ($held as $one) {
            $one->resolve('');
        }
    }

    /** @param array<string, mixed> $data */
    public function push(string $sessionId, string $type, array $data = [], int $seq = 1): void
    {
        foreach ($this->listeners as $listener) {
            $listener(['sessionId' => $sessionId, 'type' => $type, 'durable' => true, 'seq' => $seq, 'data' => $data]);
        }
    }

    private function for(?string $id, string $call): PromiseInterface
    {
        if ($this->forgets > 0) {
            $this->forgets--;
            $this->calls[] = "unknown {$call}";

            return reject(new FakeRefusedCall(self::UNKNOWN));
        }
        if ($this->during !== null) {
            ($this->during)();
        }
        $this->calls[] = $call . ($id === null ? ' for nobody' : " for {$id}");

        return $this->refuses === null ? resolve(['admitted' => $this->admitted, 'cancelled' => true, 'answered' => true, 'rows' => []]) : reject($this->refuses);
    }

    public function sendTurn(string $sessionId, string $text, string $delivery, ?string $idempotencyKey, array $images, array $documents, string $approval = 'none', ?string $authorizationId = null): PromiseInterface
    {
        return $this->for($authorizationId, "send {$sessionId} {$delivery} {$text}");
    }

    public function execCommand(string $sessionId, string $name, string $args, string $approval = 'none', ?string $authorizationId = null): PromiseInterface
    {
        return $this->for($authorizationId, "exec {$sessionId} {$name}");
    }

    public function respondPermission(string $sessionId, string $askId, string $reply, ?string $note, string $scope = '', ?string $authorizationId = null): PromiseInterface
    {
        return $this->for($authorizationId, "respond {$sessionId} {$askId} {$reply}");
    }

    public function cancelSession(string $sessionId, string $mode, ?string $authorizationId = null): PromiseInterface
    {
        return $this->for($authorizationId, "cancel {$sessionId}");
    }

    public function createSession(?string $name, ?string $permissionMode): PromiseInterface
    {
        $this->calls[] = 'create';

        return resolve(['id' => 's' . ++$this->sessions]);
    }

    public function connect(): PromiseInterface
    {
        return resolve(null);
    }

    public function disconnect(): PromiseInterface
    {
        return resolve(null);
    }

    public function isConnected(): PromiseInterface
    {
        return resolve(true);
    }

    public function hello(): PromiseInterface
    {
        return resolve([]);
    }

    public function subscribeSession(string $sessionId, ?int $afterSeq, ?\Closure $cursor): PromiseInterface
    {
        return resolve([]);
    }

    public function unsubscribeSession(string $sessionId): PromiseInterface
    {
        return resolve(null);
    }

    public function sessionSnapshot(string $sessionId, int $limit): PromiseInterface
    {
        return resolve(['status' => $this->status]);
    }

    public function pendingPermissions(): PromiseInterface
    {
        return resolve(['items' => $this->pending]);
    }

    public function subscribeEvents(\Closure $listener): PromiseInterface
    {
        $this->listeners[] = $listener;

        return resolve(null);
    }

    public function subscribeFollowResults(\Closure $listener): PromiseInterface
    {
        return resolve(null);
    }

    public function followedSessions(): PromiseInterface
    {
        return resolve([]);
    }
}
