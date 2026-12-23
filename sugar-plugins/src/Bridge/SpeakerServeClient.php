<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Host\ApprovalRight;
use SugarCraft\Plugins\Host\AuthorizesSessions;

/**
 * {@see PeopleServeClient} as one {@see Speaker} uses it: what is asked here is done for them.
 *
 * $approval is not passed on, since the host goes by their policy.
 */
final class SpeakerServeClient implements ServeClient
{
    public function __construct(
        private readonly PeopleServeClient $people,
        private readonly AuthorizesSessions $host,
        private readonly Speaker $who,
    ) {
    }

    public function onEvent(\Closure $listener): void
    {
        $this->people->onEvent($listener);
    }

    public function onFollowResult(\Closure $listener): void
    {
        $this->people->onFollowResult($listener);
    }

    public function follow(string $sessionId, ?int $afterSeq, ?\Closure $cursor = null): PromiseInterface
    {
        return $this->people->follow($sessionId, $afterSeq, $cursor);
    }

    public function call(string $method, array $params = []): PromiseInterface
    {
        if ($method !== 'command.exec') {
            return $this->people->call($method, $params);
        }
        $sessionId = (string) ($params['sessionId'] ?? '');

        return $this->people->actFor($this->who, $method, $sessionId, fn (string $id): PromiseInterface => $this->host->execCommand(
            $sessionId,
            (string) ($params['name'] ?? ''),
            (string) ($params['args'] ?? ''),
            authorizationId: $id,
        ));
    }

    public function send(string $sessionId, string $text, string $delivery = 'queue', ?string $idempotencyKey = null, array $images = [], array $documents = [], ApprovalRight $approval = ApprovalRight::None): PromiseInterface
    {
        return $this->people->actFor($this->who, 'session.send', $sessionId, fn (string $id): PromiseInterface => $this->host->sendTurn(
            $sessionId,
            $text,
            $delivery,
            $idempotencyKey,
            $images,
            $documents,
            authorizationId: $id,
        ));
    }

    public function createSession(?string $name = null, ?string $permissionMode = null): PromiseInterface
    {
        return $this->people->createFor($this->who, $name, $permissionMode);
    }

    public function respondPermission(string $sessionId, string $askId, string $reply, ?string $note = null): PromiseInterface
    {
        return $this->people->actFor($this->who, 'permission.respond', $sessionId, fn (string $id): PromiseInterface => $this->host->respondPermission($sessionId, $askId, $reply, $note, authorizationId: $id));
    }

    public function cancel(string $sessionId, string $mode = 'hard'): PromiseInterface
    {
        return $this->people->actFor($this->who, 'session.cancel', $sessionId, fn (string $id): PromiseInterface => $this->host->cancelSession($sessionId, $mode, $id));
    }
}
