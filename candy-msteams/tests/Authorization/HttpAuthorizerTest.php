<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Authorization;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\Promise;
use React\Socket\SocketServer;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerException;
use SugarCraft\Plugins\Authorization\AuthorizerFailure;
use SugarCraft\Plugins\Authorization\HttpAuthorizer;
use SugarCraft\Plugins\Authorization\PersonIdentity;

/**
 * The `http` authorizer of sugar-plugins over its real client. That library only
 * suggests react/http; this bundle requires it.
 */
final class HttpAuthorizerTest extends TestCase
{
    private const YES = '{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"},"grants":["role:staff"]}';

    private SocketServer $socket;

    /** @var list<ServerRequestInterface> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->socket = new SocketServer('127.0.0.1:0');
        (new HttpServer(function (ServerRequestInterface $request): Response|Promise {
            $this->requests[] = $request;

            return match ($request->getUri()->getPath()) {
                '/yes' => new Response(200, [], self::YES),
                '/redirect' => new Response(302, ['Location' => '/yes']),
                '/long' => new Response(200, [], self::YES . \str_repeat(' ', AuthorizerAnswer::MAX_BYTES)),
                '/slow' => new Promise(
                    static function (): void {
                    }
                ),
                default => new Response(500, [], self::YES),
            };
        }))->listen($this->socket);
    }

    protected function tearDown(): void
    {
        $this->socket->close();
    }

    private function ask(string $path, float $timeout = 10.0, ?string $tokenFile = null): AuthorizerAnswer|\Throwable
    {
        $url = \str_replace('tcp://', 'http://', (string) $this->socket->getAddress()) . $path;
        $settled = null;
        $keep = static function (mixed $result) use (&$settled): void {
            $settled = $result;
            Loop::stop();
        };
        (new HttpAuthorizer($url, $timeout, Loop::get(), $tokenFile))
            ->authorize(new PersonIdentity('msteams', 't', 'u', 'jane@example.com'), null)
            ->then($keep, $keep);
        $limit = Loop::addTimer(20.0, static fn () => Loop::stop());
        if ($settled === null) {
            Loop::run();
        }
        Loop::cancelTimer($limit);

        return $settled ?? self::fail('the lookup never settled');
    }

    public function testAsksAServiceAndReadsItsAnswer(): void
    {
        $answer = $this->ask('/yes');

        self::assertInstanceOf(AuthorizerAnswer::class, $answer);
        self::assertSame(['role:staff'], $answer->grants);
        self::assertSame('POST', $this->requests[0]->getMethod());
        self::assertSame('jane@example.com', \json_decode((string) $this->requests[0]->getBody(), true)['email']);
    }

    public function testSendsTheTokenAndDoesNotTakeItToAnotherAddress(): void
    {
        // Not directly in the temporary directory: others may write there, so a secret
        // in it is refused.
        $dir = \sys_get_temp_dir() . '/authorizer-token-' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0700);
        try {
            \file_put_contents($dir . '/token', "hunter2\n");
            \chmod($dir . '/token', 0600);
            self::assertInstanceOf(AuthorizerAnswer::class, $this->ask('/yes', 10.0, $dir . '/token'));
            self::assertInstanceOf(AuthorizerException::class, $this->ask('/redirect', 10.0, $dir . '/token'));
        } finally {
            \unlink($dir . '/token');
            \rmdir($dir);
        }

        self::assertCount(2, $this->requests);
        self::assertSame('Bearer hunter2', $this->requests[0]->getHeaderLine('Authorization'));
        self::assertSame('/redirect', $this->requests[1]->getUri()->getPath());
    }

    public function testDoesNotFollowARedirect(): void
    {
        $error = $this->ask('/redirect');

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertSame(AuthorizerFailure::Failed, $error->failure);
        self::assertCount(1, $this->requests);
    }

    public function testGivesUpOnALongAnAbsentAndAFailedAnswer(): void
    {
        foreach (['/long' => AuthorizerFailure::TooLong, '/slow' => AuthorizerFailure::TimedOut, '/broken' => AuthorizerFailure::Failed] as $path => $failure) {
            $error = $this->ask($path, $path === '/slow' ? 0.2 : 10.0);
            self::assertInstanceOf(AuthorizerException::class, $error);
            self::assertSame($failure, $error->failure, $path);
        }
    }
}
