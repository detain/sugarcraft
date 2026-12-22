<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server\Support;

use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\SocketServer;

/**
 * A bad line between a client and a server on this machine: it swallows what
 * one side sends, cuts the connection, and takes no new one until told to.
 */
final class TcpRelay
{
    /** What the client sends does not arrive. */
    public bool $swallowsRequests = false;

    /** What the server sends does not arrive. */
    public bool $swallowsAnswers = false;

    /** Bytes the client sent since {@see $swallowsRequests} or {@see $swallowsAnswers} was last looked at. */
    public int $sent = 0;

    private readonly SocketServer $listener;

    /** @var array<int, ConnectionInterface> */
    private array $ends = [];

    private bool $down = false;

    public function __construct(private readonly int $port)
    {
        $this->listener = new SocketServer('127.0.0.1:0', [], Loop::get());
        $this->listener->on('connection', function (ConnectionInterface $client): void {
            if ($this->down) {
                $client->close();

                return;
            }
            $this->ends[] = $client;
            $client->pause();
            (new Connector([], Loop::get()))->connect('127.0.0.1:' . $this->port)->then(function (ConnectionInterface $server) use ($client): void {
                $this->ends[] = $server;
                $client->on('data', function (string $bytes) use ($server): void {
                    $this->sent += \strlen($bytes);
                    if (!$this->swallowsRequests) {
                        $server->write($bytes);
                    }
                });
                $server->on('data', function (string $bytes) use ($client): void {
                    if (!$this->swallowsAnswers) {
                        $client->write($bytes);
                    }
                });
                $client->on('close', $server->close(...));
                $server->on('close', $client->close(...));
                $client->resume();
            });
        });
    }

    public function port(): int
    {
        return (int) \parse_url((string) $this->listener->getAddress(), \PHP_URL_PORT);
    }

    public function cut(): void
    {
        $this->down = true;
        $ends = $this->ends;
        $this->ends = [];
        foreach ($ends as $end) {
            $end->close();
        }
    }

    /** The line is there again, and lets everything through. */
    public function restore(): void
    {
        $this->down = $this->swallowsRequests = $this->swallowsAnswers = false;
    }

    public function close(): void
    {
        $this->cut();
        $this->listener->close();
    }
}
