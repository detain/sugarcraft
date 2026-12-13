<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SugarCraft\Releases\ReleaseProvider;
use SugarCraft\Releases\ReleaseProviderInterface;
use SugarCraft\Releases\ReleaseSource;
use SugarCraft\Releases\SelfUpdate;
use SugarCraft\Releases\UpdateOptions;

/**
 * The BO-27 injection seam: {@see SelfUpdate::withProvider()} swaps the
 * whole release feed. The pins here prove the override is actually consulted
 * (a poisoned GitHub transport that would fail the run answers green), that
 * the artifact legs cross it with the feed's own asset names, and that the
 * default chain stays the shipped GitHub provider.
 */
final class SelfUpdateProviderInjectionTest extends TestCase
{
    private const PHAR_BYTES = 'FRESH-PHAR-BYTES';

    private string $dir = '';

    /** @var resource */
    private $errorStream;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/bo27-inject-' . \bin2hex(\random_bytes(4));
        self::assertTrue(\mkdir($this->dir . '/live', 0o700, true));
        self::assertNotFalse(\file_put_contents($this->dir . '/live/candy-x.phar', 'INSTALLED-PHAR-BYTES'));
        $stream = \fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        $this->errorStream = $stream;
    }

    protected function tearDown(): void
    {
        \fclose($this->errorStream);
        @\unlink($this->dir . '/live/candy-x.phar');
        @\rmdir($this->dir . '/live');
        @\rmdir($this->dir);
    }

    public function testTheCheckLegAnswersThroughTheInjectedFeedWithoutTouchingGitHub(): void
    {
        $provider = $this->recordingProvider();

        $exit = $this->drive($provider, null, UpdateOptions::new()->withCheck(), 'v0.1.0');
        $text = $this->errorText();

        self::assertSame(SelfUpdate::EXIT_FAILURE, $exit, 'a newer release on the injected feed is an available verdict');
        self::assertStringContainsString('update available', $text);
        self::assertSame(1, $provider->listCalls, 'the injected feed is the ONLY list transport');
        self::assertNull($provider->lastFirstPage, 'with no URL override the provider answers its own start URL');
    }

    public function testAReleasesUrlOverrideStillReachesTheInjectedFeed(): void
    {
        $provider = $this->recordingProvider();

        $exit = $this->drive($provider, 'https://mirror.example/catalog.json', UpdateOptions::new()->withCheck(), 'v9.9.9');

        self::assertSame(SelfUpdate::EXIT_OK, $exit);
        self::assertSame('https://mirror.example/catalog.json', $provider->lastFirstPage);
    }

    public function testTheProviderArrivesBareAndTheDefaultChainStaysUnmoved(): void
    {
        $engine = SelfUpdate::new(self::source());
        $provider = $this->recordingProvider();

        $withOverride = $engine->withProvider($provider);
        self::assertNotSame($engine, $withOverride, 'the fluent hop answers a new carrier');
        self::assertSame($provider, $this->activeOf($withOverride), 'the override is THE active transport');

        self::assertInstanceOf(ReleaseProvider::class, $this->activeOf($engine),
            'no override injected: the GitHub default chain still answers the run');
    }

    public function testTheArtifactLegsRouteThroughTheInjectedFeedWithTheFeedOwnAssetNames(): void
    {
        $provider = $this->recordingProvider();

        $exit = $this->drive($provider, null, UpdateOptions::new()->withAllowUnsigned(), 'v0.1.0');
        $text = $this->errorText();

        self::assertSame(SelfUpdate::EXIT_OK, $exit);
        self::assertStringContainsString('replaced', $text, 'the swap completed — proof the whole run crossed the injected feed');
        self::assertSame(['candy-x.phar.sha256', 'candy-x.phar'], \array_values($provider->assetsSeen),
            'sidecar then phar, the engine order, over the injected transport');
        self::assertSame(self::PHAR_BYTES, \file_get_contents($this->dir . '/live/candy-x.phar'),
            'the swapped bytes came from the injected feed, which the poisoned GitHub client could never have served');
    }

    public function testWithoutTheOverrideTheSameScenarioFailsAtTheDeadFeedInstead(): void
    {
        // Non-vacuity: the poison client behind the same run shape refuses
        // the list leg outright, so the tests above are evidence of routing,
        // not of a green-by-luck fixture.
        $exit = SelfUpdate::new(self::source())
            ->withHttp($this->poisonClient())
            ->withPharPath($this->dir . '/live/candy-x.phar')
            ->withPublicKey('')
            ->withWindows(false)
            ->withErrorStream($this->errorStream)
            ->run(UpdateOptions::new()->withCheck(), 'v0.1.0');

        self::assertSame(SelfUpdate::EXIT_FAILURE, $exit);
        self::assertStringContainsString('HTTP 599', $this->errorText());
    }

    private function drive(ReleaseProviderInterface $provider, ?string $releasesUrl, UpdateOptions $options, string $current): int
    {
        return SelfUpdate::new(self::source())
            ->withHttp($this->poisonClient())
            ->withProvider($provider)
            ->withReleasesUrl($releasesUrl)
            ->withPharPath($this->dir . '/live/candy-x.phar')
            ->withPublicKey('')
            ->withWindows(false)
            ->withErrorStream($this->errorStream)
            ->run($options, $current);
    }

    /** Every dial on the GitHub chain answers a dead status: a surviving run proves the override carried it. */
    private function poisonClient(): Client
    {
        $handler = static function (RequestInterface $request): mixed {
            return new FulfilledPromise(new Response(599, [], Utils::streamFor('the injected provider owns the transport')));
        };

        return new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
    }

    private function activeOf(SelfUpdate $engine): ReleaseProviderInterface
    {
        return (new \ReflectionMethod(SelfUpdate::class, 'activeProvider'))->invoke($engine);
    }

    /** The feed double: records every leg the engine drives through it. */
    private function recordingProvider(): ReleaseProviderInterface
    {
        return new class implements ReleaseProviderInterface {
            public int $listCalls = 0;

            public ?string $lastFirstPage = null;

            /** @var list<string> */
            public array $assetsSeen = [];

            /** @return array{0: ?string, 1: list<array<string, mixed>>} */
            public function listReleases(?string $firstPage = null): array
            {
                $this->listCalls++;
                $this->lastFirstPage = $firstPage;
                $origin = 'https://injected.example.test';

                return [null, [[
                    'tag_name' => 'candy-x/v9.9.9',
                    'assets' => [
                        ['name' => 'candy-x.phar', 'browser_download_url' => $origin . '/files/candy-x-v9.9.9.phar'],
                        ['name' => 'candy-x.phar.sha256', 'browser_download_url' => $origin . '/files/candy-x-v9.9.9.phar.sha256'],
                    ],
                ]]];
            }

            /** @return array{0: ?string, 1: string} */
            public function fetchAsset(string $url, string $asset, ?string $sink = null): array
            {
                $this->assetsSeen[] = $asset;
                $body = $asset === 'candy-x.phar.sha256'
                    ? \hash('sha256', 'FRESH-PHAR-BYTES') . '  candy-x.phar' . "\n"
                    : 'FRESH-PHAR-BYTES';
                if ($sink !== null) {
                    \file_put_contents($sink, $body);
                }

                return [null, $body];
            }
        };
    }

    private function errorText(): string
    {
        \rewind($this->errorStream);

        return (string) \stream_get_contents($this->errorStream);
    }

    private static function source(): ReleaseSource
    {
        return ReleaseSource::new('detain/bo27-inject', 'candy-x');
    }
}
