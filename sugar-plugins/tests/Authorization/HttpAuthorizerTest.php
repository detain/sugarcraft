<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerException;
use SugarCraft\Plugins\Authorization\AuthorizerFailure;
use SugarCraft\Plugins\Authorization\HttpAuthorizer;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Tests\Support\Scratch;
use SugarCraft\Plugins\Tests\Support\Settle;

use function React\Promise\reject;
use function React\Promise\resolve;

/** The real client is tested in candy-msteams, which has react/http. */
final class HttpAuthorizerTest extends TestCase
{
    private const URL = 'https://directory.example.com/s3cret';
    private const YES = '{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"},"grants":[]}';

    /** @param \Closure(string, array<string, string>, string): PromiseInterface<mixed> $post */
    private function ask(\Closure $post, ?string $tokenFile = null, float $timeout = 10.0): AuthorizerAnswer|\Throwable
    {
        $loop = new StreamSelectLoop();
        $settled = null;
        (new HttpAuthorizer(self::URL, $timeout, $loop, $tokenFile, $post))
            ->authorize(new PersonIdentity('msteams', 't', 'u', 'jane@example.com'), null)
            ->then(static function (AuthorizerAnswer $a) use (&$settled): void {
                $settled = $a;
            }, static function (\Throwable $e) use (&$settled): void {
                $settled = $e;
            });
        self::assertTrue(Settle::await($loop, 10_000, static function () use (&$settled): bool {
            return $settled !== null;
        }));

        return $settled;
    }

    public function testPostsTheRequestAndReadsTheAnswer(): void
    {
        $sent = [];
        $answer = $this->ask(static function (string $url, array $headers, string $body) use (&$sent): PromiseInterface {
            $sent = [$url, $headers, \json_decode($body, true)];

            return resolve(new Response(200, [], self::YES));
        });
        self::assertInstanceOf(AuthorizerAnswer::class, $answer);
        self::assertSame('42', $answer->account);
        self::assertSame(self::URL, $sent[0]);
        self::assertSame('application/json', $sent[1]['Content-Type']);
        self::assertArrayNotHasKey('Authorization', $sent[1]);
        self::assertSame('jane@example.com', $sent[2]['email']);
    }

    /** @return iterable<string, array{int, string, AuthorizerFailure}> */
    public static function responses(): iterable
    {
        yield 'redirect' => [302, self::YES, AuthorizerFailure::Failed];
        yield 'not allowed' => [403, self::YES, AuthorizerFailure::Failed];
        yield 'server error' => [500, self::YES, AuthorizerFailure::Failed];
        yield 'created' => [201, self::YES, AuthorizerFailure::Failed];
        yield 'a page' => [200, '<html>Sign in</html>', AuthorizerFailure::Malformed];
        yield 'too long' => [200, self::YES . \str_repeat(' ', AuthorizerAnswer::MAX_BYTES), AuthorizerFailure::TooLong];
    }

    #[DataProvider('responses')]
    public function testAnythingButAnAnswerWithStatus200IsAnError(int $status, string $body, AuthorizerFailure $failure): void
    {
        $error = $this->ask(static fn (): PromiseInterface => resolve(new Response($status, ['Location' => 'https://elsewhere.example.com/'], $body)));

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertSame($failure, $error->failure);
    }

    public function testAFailedRequestDoesNotQuoteTheAddress(): void
    {
        $error = $this->ask(static fn (): PromiseInterface => reject(new \RuntimeException('Connection to ' . self::URL . ' refused')));

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertStringNotContainsString('s3cret', $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    public function testAServiceThatNeverAnswersIsGivenUpAndTheRequestCancelled(): void
    {
        $cancelled = false;
        $error = $this->ask(static function () use (&$cancelled): PromiseInterface {
            return (new Deferred(static function () use (&$cancelled): void {
                $cancelled = true;
            }))->promise();
        }, null, 0.05);

        self::assertInstanceOf(AuthorizerException::class, $error);
        self::assertSame(AuthorizerFailure::TimedOut, $error->failure);
        self::assertTrue($cancelled);
    }

    public function testClosingCancelsTheRequestsAndSendsNoMore(): void
    {
        $cancelled = 0;
        $sent = 0;
        $authorizer = new HttpAuthorizer(self::URL, 10.0, new StreamSelectLoop(), null, static function () use (&$cancelled, &$sent): PromiseInterface {
            $sent++;

            return (new Deferred(static function () use (&$cancelled): void {
                $cancelled++;
            }))->promise();
        });
        $failures = [];
        $ask = static function () use ($authorizer, &$failures): void {
            $authorizer->authorize(new PersonIdentity('msteams', 't', 'u', 'jane@example.com'), null)->catch(
                static function (AuthorizerException $e) use (&$failures): void {
                    $failures[] = $e->failure;
                },
            );
        };
        $ask();
        $ask();
        $authorizer->close();
        $authorizer->close();
        $ask();

        self::assertSame([2, 2], [$sent, $cancelled]);
        self::assertSame([AuthorizerFailure::Stopped, AuthorizerFailure::Stopped, AuthorizerFailure::Stopped], $failures);
    }

    public function testTheTokenComesFromAPrivateFileOrNothingIsSent(): void
    {
        $dir = Scratch::dir('token');
        try {
            $file = Scratch::put($dir . '/token', "hunter2\n");
            $calls = [];
            $post = static function (string $url, array $headers) use (&$calls): PromiseInterface {
                $calls[] = $headers['Authorization'] ?? null;

                return resolve(new Response(200, [], self::YES));
            };
            if (\DIRECTORY_SEPARATOR !== '\\') {
                self::assertInstanceOf(AuthorizerException::class, $this->ask($post, $file), 'the file is world-readable');
                self::assertSame([], $calls);
            }

            \chmod($file, 0600);
            self::assertInstanceOf(AuthorizerAnswer::class, $this->ask($post, $file));
            self::assertSame(['Bearer hunter2'], $calls);
        } finally {
            Scratch::remove($dir);
        }
    }

    public function testAnUnsafeAddressIsRefused(): void
    {
        $this->expectException(InvalidShapeException::class);
        new HttpAuthorizer('http://directory.example.com/', 5.0, new StreamSelectLoop(), null, static fn (): PromiseInterface => resolve(null));
    }
}
