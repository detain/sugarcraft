<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\AnthropicProvider;
use SugarCraft\Code\Providers\CarriesFailureKind;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\CustomProvider;
use SugarCraft\Code\Providers\ProviderFailure;
use SugarCraft\Code\Providers\ProviderFailureKind;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Providers\ProviderResponseException;
use SugarCraft\Code\Providers\ProviderStreamException;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;

/**
 * What a failed provider call tells the user, through the two providers that
 * report a failure as a response.
 *
 * Every error body here is a stream that can be read once, which is what a
 * streamed request really gets: a body that rewinds would hide a second reader
 * that finds it empty.
 */
final class ProviderFailureTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    /** No format the redactor knows, so only its value gives it away. */
    private const CREDENTIAL = 'team-seven-local-credential';

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();

        parent::tearDown();
    }

    /** @return iterable<string, array{string, bool, int, string, ProviderFailureKind, string}> */
    public static function failures(): iterable
    {
        $cases = [
            400 => ['Unknown model gpt-9.', ProviderFailureKind::Request, 'HTTP 400: Unknown model gpt-9.'],
            401 => ['Incorrect API key provided.', ProviderFailureKind::Access, 'HTTP 401: Incorrect API key provided.'],
            403 => ['This key may not use the model.', ProviderFailureKind::Access, 'HTTP 403: This key may not use the model.'],
            413 => ['Request too large.', ProviderFailureKind::Overflow, 'Context window exceeded: Request too large.'],
            422 => ['prompt is too long: 9 tokens > 8 maximum', ProviderFailureKind::Overflow, 'Context window exceeded: prompt is too long: 9 tokens > 8 maximum'],
            429 => ['Please try again in 20s.', ProviderFailureKind::Busy, 'HTTP 429: Please try again in 20s.'],
            500 => ['The engine is restarting.', ProviderFailureKind::Busy, 'HTTP 500: The engine is restarting.'],
        ];
        foreach (['custom', 'anthropic'] as $provider) {
            foreach ([false, true] as $streamed) {
                foreach ($cases as $status => [$message, $kind, $expected]) {
                    yield "{$provider} {$status}" . ($streamed ? ' streamed' : '') => [$provider, $streamed, $status, $message, $kind, $expected];
                }
            }
        }
    }

    #[DataProvider('failures')]
    public function testTheServersOwnMessageAndTheKindReachTheResponse(string $provider, bool $streamed, int $status, string $message, ProviderFailureKind $kind, string $expected): void
    {
        $response = self::failed($provider, $streamed, $status, $message);

        self::assertTrue($response->isError);
        self::assertSame($expected, $response->errorMessage);
        self::assertSame($kind, $response->errorKind);
        self::assertSame($kind === ProviderFailureKind::Overflow, $response->errorContextOverflow);
        self::assertSame($kind === ProviderFailureKind::Busy, $response->errorTransient);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function arms(): iterable
    {
        yield 'custom' => ['custom', false];
        yield 'custom streamed' => ['custom', true];
        yield 'anthropic' => ['anthropic', false];
        yield 'anthropic streamed' => ['anthropic', true];
    }

    #[DataProvider('arms')]
    public function testAKeyTheServerQuotesIsNotShown(string $provider, bool $streamed): void
    {
        $known = 'sk-proj-' . str_repeat('aB3', 10);
        $response = self::failed($provider, $streamed, 401, 'Incorrect API key ' . self::CREDENTIAL . ' (also tried ' . $known . ').');

        self::assertSame('HTTP 401: Incorrect API key [REDACTED] (also tried [REDACTED]).', $response->errorMessage);
    }

    public function testAReasonGivenAsAPlainStringIsShown(): void
    {
        foreach (['error', 'detail'] as $field) {
            $body = new NoSeekStream(Utils::streamFor((string) json_encode([$field => 'model "x" not found'])));
            $response = self::provider('custom', new Response(404, [], $body))
                ->complete(new CompleteRequest(model: 'x', messages: [new UserMessage('Hello')]));

            self::assertSame('HTTP 404: model "x" not found', $response->errorMessage);
        }
    }

    public function testAKeyInABodyWithoutAMessageIsNotShownEither(): void
    {
        $response = self::failed('custom', false, 401, null, 'denied for ' . self::CREDENTIAL);

        self::assertStringContainsString('401', (string) $response->errorMessage);
        self::assertStringNotContainsString(self::CREDENTIAL, (string) $response->errorMessage);
        self::assertSame(ProviderFailureKind::Access, $response->errorKind);
    }

    public function testAPlaceholderKeyDoesNotBlankOrdinaryWords(): void
    {
        $response = self::failed('custom', false, 400, 'The field is empty: none given', key: 'none');

        self::assertSame('HTTP 400: The field is empty: none given', $response->errorMessage);
    }

    public function testAFailureWithoutAResponseKeepsItsTextAndHasNoKind(): void
    {
        $failure = ProviderFailure::of(new ConnectException('Connection refused', new Request('POST', 'http://localhost')));

        self::assertSame('Connection refused', $failure->message);
        self::assertNull($failure->kind);
        self::assertTrue($failure->transient);
    }

    public function testTheKindIsReadThroughWrappersAndFromStreamErrors(): void
    {
        $inBand = ProviderStreamException::fromErrorEvent(['error' => ['message' => 'slow down', 'code' => 429]]);
        self::assertNotNull($inBand);
        self::assertSame(ProviderFailureKind::Busy, ProviderFailureKind::of($inBand));
        self::assertSame(ProviderFailureKind::Busy, ProviderFailureKind::of(new \RuntimeException('wrapped', 0, $inBand)));

        $reported = ProviderResponseException::fromResponse(new CompleteResponse(content: '', isError: true, errorMessage: 'no', errorKind: ProviderFailureKind::Access));
        self::assertSame(ProviderFailureKind::Access, ProviderFailureKind::of($reported));
        self::assertNull(ProviderFailureKind::of(new \LogicException('not a provider failure')));
    }

    public function testAnAnthropicErrorObjectIsClassifiedByItsType(): void
    {
        self::assertSame(ProviderFailureKind::Access, ProviderFailureKind::ofAnthropicError(['type' => 'authentication_error']));
        self::assertSame(ProviderFailureKind::Busy, ProviderFailureKind::ofAnthropicError(['type' => 'overloaded_error']));
        self::assertSame(ProviderFailureKind::Request, ProviderFailureKind::ofAnthropicError(['type' => 'not_found_error']));
        self::assertSame(ProviderFailureKind::Overflow, ProviderFailureKind::ofAnthropicError(['type' => 'invalid_request_error', 'message' => 'prompt is too long']));
        self::assertNull(ProviderFailureKind::ofAnthropicError('nonsense'));
    }

    /** The turn runs in a forked worker, and only plain data crosses back. */
    public function testTheKindCrossesFromTheWorkerProcess(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('completeAsync() only forks with ext-pcntl + ext-posix.');
        }

        $backend = new EngineBackend(self::provider('custom', new Response(401, [], self::body('Incorrect API key provided.'))), 'gpt-4');

        $error = null;
        $loop = Loop::get();
        $guard = $loop->addTimer(30.0, static fn() => $loop->stop());
        $backend->completeAsync([Message::user('go')])->then(
            static fn() => $loop->stop(),
            static function (\Throwable $e) use (&$error, $loop): void {
                $error = $e;
                $loop->stop();
            },
        );
        $loop->run();
        $loop->cancelTimer($guard);

        self::assertInstanceOf(CarriesFailureKind::class, $error);
        self::assertSame('HTTP 401: Incorrect API key provided.', $error->getMessage());
        self::assertSame(ProviderFailureKind::Access, $error->failureKind());
    }

    private static function failed(string $provider, bool $streamed, int $status, ?string $message, string $rawBody = '', string $key = self::CREDENTIAL): CompleteResponse
    {
        $response = new Response($status, [], $message === null ? $rawBody : self::body($message));
        $provider = self::provider($provider, $response, $key);
        $request = new CompleteRequest(model: 'claude-sonnet-4-6', messages: [new UserMessage('Hello')]);
        if (!$streamed) {
            return $provider->complete($request);
        }

        $chunks = iterator_to_array($provider->completeStream($request), false);
        self::assertCount(1, $chunks);

        return $chunks[0];
    }

    private static function body(string $message): NoSeekStream
    {
        return new NoSeekStream(Utils::streamFor((string) json_encode(['error' => ['message' => $message, 'type' => 'x']])));
    }

    private static function provider(string $type, Response $response, string $key = self::CREDENTIAL): ProviderInterface
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        if ($type === 'custom') {
            $client = new Client(['handler' => $stack, 'base_uri' => 'https://api.example.com', 'headers' => ['Authorization' => 'Bearer ' . $key]]);

            return new CustomProvider('custom', 'https://api.example.com', 'gpt-4', $key, $client, true, true);
        }

        $provider = new AnthropicProvider($key);
        $client = (new \ReflectionProperty(AnthropicProvider::class, 'httpClient'))->getValue($provider);
        self::assertInstanceOf(Client::class, $client);
        $handler = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $handler);
        $handler->setHandler(new MockHandler([$response]));

        return $provider;
    }
}
