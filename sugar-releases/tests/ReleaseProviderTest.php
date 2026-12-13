<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SugarCraft\Releases\ReleaseProvider;
use SugarCraft\Releases\ReleaseProviderInterface;
use SugarCraft\Releases\ReleaseSource;
use SugarCraft\Releases\RetryPolicy;

/**
 * The transport surface: a GitHub Releases client with pagination, HTTP
 * status judgment, an optional typed retry budget, and ceiling options —
 * every leg hermetic behind a fake handler, no socket ever opened.
 */
final class ReleaseProviderTest extends TestCase
{
    private const ORIGIN = 'http://release-provider.invalid';

    private string $dir = '';

    /** @var list<string> */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/p38-provider-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0777, true);
        $this->seen = [];
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            \is_dir($file) ? @\rmdir($file) : @\unlink($file);
        }
        @\rmdir($this->dir);
    }

    public function testTheWalkAccumulatesEverySameAuthorityPageInTheChain(): void
    {
        $client = $this->transport([
            '/releases?page=1' => [200, '[{"tag_name":"candy-x/v1.0.0"}]', '<' . self::ORIGIN . '/releases?page=2>; rel="next", <' . self::ORIGIN . '/releases?page=2>; rel="last"'],
            '/releases?page=2' => [200, '[{"tag_name":"candy-x/v2.0.0"}]', ''],
        ]);

        [$refusal, $releases] = $this->provider($client)->listReleases(self::ORIGIN . '/releases?page=1');

        self::assertNull($refusal);
        self::assertSame(['/releases?page=1', '/releases?page=2'], \array_map(
            static fn (string $uri): string => \substr($uri, \strlen(self::ORIGIN)),
            $this->seen,
        ));
        self::assertCount(2, $releases);
        self::assertSame('candy-x/v1.0.0', $releases[0]['tag_name']);
        self::assertSame('candy-x/v2.0.0', $releases[1]['tag_name']);
    }

    public function testThePageLimitStopsTheWalkNoMatterHowDeepTheChainRuns(): void
    {
        $client = $this->transport([
            '/releases?page=1' => [200, '[]', '<' . self::ORIGIN . '/releases?page=2>; rel="next"'],
            '/releases?page=2' => [200, '[{"tag_name":"candy-x/v2.0.0"}]', '<' . self::ORIGIN . '/releases?page=3>; rel="next"'],
            '/releases?page=3' => [200, '[{"tag_name":"candy-x/v3.0.0"}]', ''],
        ]);

        [$refusal, $releases] = $this->provider($client)->withPageLimit(2)->listReleases(self::ORIGIN . '/releases?page=1');

        self::assertNull($refusal);
        self::assertCount(2, $this->seen, 'the cap counts the page it stops at, never reads past it');
        self::assertCount(1, $releases);
    }

    public function testAHopOffTheFirstPageAuthorityEndsTheWalkInsteadOfFollowingIt(): void
    {
        $client = $this->transport([
            '/releases?page=1' => [200, '[{"tag_name":"candy-x/v1.0.0"}]', '<http://foreign-authority.invalid/page-2>; rel="next"'],
        ]);

        [$refusal, $releases] = $this->provider($client)->listReleases(self::ORIGIN . '/releases?page=1');

        self::assertNull($refusal);
        self::assertCount(1, $this->seen, 'a rel=next hop naming another host is the end of the walk, not an instruction to follow');
        self::assertCount(1, $releases);
    }

    /**
     * The same-authority law is on EVERY hop (MINOR-1, P3-8 review): an
     * unparseable seed authority is '', and '' must not match a hostless
     * hop's own '' — a page whose origin cannot be named ends the walk
     * after itself instead of chaining into the dark.
     */
    public function testAPageWhoseOriginCannotBeNamedNeverSeedsAHop(): void
    {
        $entry = [['tag_name' => 'candy-x/v9.9.9']];
        $client = $this->transport([
            '/release-list.json' => [200, \json_encode($entry), '<file:///next-page.json>; rel="next"'],
            '/next-page.json' => [200, \json_encode([['tag_name' => 'candy-x/v9.9.99']]), ''],
        ]);

        [$refusal, $releases] = $this->provider($client)->listReleases('file:///release-list.json');

        self::assertNull($refusal);
        self::assertSame($entry, $releases, 'the page that was actually fetched still answers');
        self::assertCount(1, $this->seen, 'a seed that names no authority never chains to its hostless next hop');
        self::assertSame('file:///release-list.json', $this->seen[0]);
    }

    public function testAFailedPageRefusesWithTheRenderedStatusNamingText(): void
    {
        $client = $this->transport(['/releases' => [500, 'boom', '']]);

        [$refusal, $releases] = $this->provider($client)->listReleases(self::ORIGIN . '/releases');

        self::assertIsString($refusal);
        self::assertStringContainsString('could not read the release list', $refusal);
        self::assertStringContainsString('HTTP 500', $refusal);
        self::assertSame([], $releases);
    }

    public function testATransferFailureRefusesWithItsReasonAndNoPhantomBody(): void
    {
        $handler = static function (RequestInterface $request): RejectedPromise {
            return new RejectedPromise(new ConnectException('name-resolver-down', $request));
        };
        $client = new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);

        [$refusal, $releases] = $this->provider($client)->listReleases(self::ORIGIN . '/releases');

        self::assertIsString($refusal);
        self::assertStringContainsString('name-resolver-down', $refusal);
        self::assertSame([], $releases);
    }

    public function testANonJsonPageContributesNothingAndEndsNothing(): void
    {
        $client = $this->transport([
            '/releases?page=1' => [200, 'a html error document', '<' . self::ORIGIN . '/releases?page=2>; rel="next"'],
            '/releases?page=2' => [200, '[{"tag_name":"candy-x/v2.0.0"}]', ''],
        ]);

        [$refusal, $releases] = $this->provider($client)->listReleases(self::ORIGIN . '/releases?page=1');

        self::assertNull($refusal);
        self::assertCount(1, $releases);
        self::assertSame('candy-x/v2.0.0', $releases[0]['tag_name']);
    }

    public function testAssetFetchAnswersBodySinkAndStatusTogether(): void
    {
        $client = $this->transport([
            '/good.phar' => [200, 'PAYLOAD', ''],
            '/gone.sha256' => [404, 'nope', ''],
        ]);
        $provider = $this->provider($client);

        [$refusal, $body] = $provider->fetchAsset(self::ORIGIN . '/good.phar', 'candy-x.phar');
        self::assertNull($refusal);
        self::assertSame('PAYLOAD', $body);

        $sink = $this->dir . '/sink.bin';
        [$refusal] = $provider->fetchAsset(self::ORIGIN . '/good.phar', 'candy-x.phar', $sink);
        self::assertNull($refusal);
        self::assertFileExists($sink);
        self::assertSame('PAYLOAD', \file_get_contents($sink));

        [$refusal, $body] = $provider->fetchAsset(self::ORIGIN . '/gone.sha256', 'candy-x.phar.sha256');
        self::assertIsString($refusal);
        self::assertStringContainsString('HTTP 404', $refusal);
        self::assertSame('', $body);
    }

    public function testAStatusFailedSinkFetchDeletesTheHalfWrittenFileBeforeRefusing(): void
    {
        $client = $this->transport(['/bad.phar' => [503, 'half-truth', '']]);
        $sink = $this->dir . '/doomed.bin';
        \file_put_contents($sink, 'STALE');

        [$refusal] = $this->provider($client)->fetchAsset(self::ORIGIN . '/bad.phar', 'candy-x.phar', $sink);

        self::assertIsString($refusal);
        self::assertFileDoesNotExist($sink, 'a sink the transport failed over must not survive to the caller error path');
    }

    public function testWithoutAPolicyOneTransientStatusIsTheEndOfIt(): void
    {
        $client = $this->transport(['/releases' => [503, 'again', '']]);

        $this->provider($client)->listReleases(self::ORIGIN . '/releases');

        self::assertCount(1, $this->seen, 'one attempt is the shipped shape; retries are opt-in');
    }

    public function testTheTypedBudgetReissuesOnlyTransientStatusesAndSpendsTheSleeper(): void
    {
        $client = $this->transport([
            '/releases' => [503, 'stalled', ''],
            '/releases.ok' => [200, '[{"tag_name":"candy-x/v2.0.0"}]', ''],
        ]);
        $slept = [];
        $policy = RetryPolicy::new()
            ->withAttempts(3)
            ->withBaseDelaySeconds(1.0)
            ->withSleeper(static function (float $seconds) use (&$slept): void {
                $slept[] = $seconds;
            });

        // A second route answers once the budget is in play: script per attempt.
        $attempts = 0;
        $handler = function (RequestInterface $request, array $options) use (&$attempts, &$slept): mixed {
            $attempts++;
            $this->seen[] = (string) $request->getUri();
            if ($attempts < 3) {
                return new FulfilledPromise(new Response(503, [], Utils::streamFor('stalled')));
            }

            return new FulfilledPromise(new Response(200, [], Utils::streamFor('[{"tag_name":"candy-x/v2.0.0"}]')));
        };
        $client = new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);

        [$refusal, $releases] = $this->provider($client)
            ->withRetryPolicy($policy)
            ->listReleases(self::ORIGIN . '/releases');

        self::assertNull($refusal);
        self::assertSame(3, $attempts);
        self::assertSame([1.0, 2.0], $slept, 'the exponential curve spends between attempts, not after the third');
        self::assertCount(1, $releases);
    }

    public function testTheNextLinkParseHonorsExactlyTheNextRelation(): void
    {
        self::assertNull(ReleaseProvider::nextPageUrl(''));
        self::assertNull(ReleaseProvider::nextPageUrl('<http://h/2>; rel="last"'));
        self::assertNull(ReleaseProvider::nextPageUrl('<http://h/2>; rel="next-page"'));
        self::assertSame('http://h/2', ReleaseProvider::nextPageUrl('<http://h/2>; rel=next'));
        self::assertSame('http://h/2', ReleaseProvider::nextPageUrl('<http://h/1>; rel="prev", <http://h/2>; rel="next"'));
    }

    public function testAuthorityFoldingMakesDefaultPortsEqualAndSchemesDistinct(): void
    {
        self::assertSame('http://h:80', ReleaseProvider::authorityOf('http://h/a'));
        self::assertSame('http://h:80', ReleaseProvider::authorityOf('http://h:80/a'));
        self::assertSame('https://h:443', ReleaseProvider::authorityOf('https://h/'));
        self::assertNotSame(ReleaseProvider::authorityOf('https://h/'), ReleaseProvider::authorityOf('http://h/'));
        self::assertSame('', ReleaseProvider::authorityOf('not a url at all'));
    }

    public function testClientOptionsCarryTheCeilingsAndTheStallPair(): void
    {
        $options = ReleaseProvider::clientOptions($this->source());

        self::assertFalse($options['http_errors']);
        // G5-F1: verification is an explicit construction intent, not an
        // inherited default — the options array says so, and so does the
        // client the lib actually builds from it.
        self::assertTrue($options['verify'], 'TLS peer verification is spelled out');
        self::assertTrue((new Client($options))->getConfig('verify'),
            'the constructed client carries the verified transport');
        self::assertSame(5.0, $options['connect_timeout']);
        self::assertSame(60.0, $options['read_timeout']);
        self::assertSame('application/vnd.github+json', $options['headers']['Accept']);
        self::assertSame('candy-x-self-update', $options['headers']['User-Agent']);
        if (\defined('CURLOPT_LOW_SPEED_LIMIT') && \defined('CURLOPT_LOW_SPEED_TIME')) {
            self::assertSame([
                \CURLOPT_LOW_SPEED_LIMIT => 1024,
                \CURLOPT_LOW_SPEED_TIME => 60,
            ], $options['curl']);
            self::assertArrayNotHasKey('timeout', $options);
        } else {
            self::assertSame(5.0, $options['timeout'], 'curl-less runtimes keep a scoped ceiling (S-X09)');
        }
    }

    public function testTheRendererSeamDecidesTheRefusalText(): void
    {
        $client = $this->transport(['/releases' => [500, 'boom', '']]);
        $seen = [];
        $provider = $this->provider($client)->withRenderer(
            static function (string $key, array $params) use (&$seen): string {
                $seen[] = [$key, $params];

                return 'rendered:' . $key;
            },
        );

        [$refusal] = $provider->listReleases(self::ORIGIN . '/releases');

        self::assertSame('rendered:selfupdate.fetch_failed', $refusal);
        self::assertSame('HTTP 500', $seen[0][1]['reason']);
    }

    /** @param array<string, array{0:int,1:string,2:string}> $routes */
    private function transport(array $routes): Client
    {
        $seen = &$this->seen;
        $handler = static function (RequestInterface $request, array $options) use ($routes, &$seen): mixed {
            $uri = (string) $request->getUri();
            $seen[] = $uri;
            $path = (string) \parse_url($uri, \PHP_URL_PATH);
            $query = (string) \parse_url($uri, \PHP_URL_QUERY);
            $route = $routes[$path . ($query === '' ? '' : '?' . $query)] ?? $routes[$path] ?? null;
            self::assertNotNull($route, 'unrouted URI: ' . $uri);
            [$status, $body, $link] = $route;
            $headers = $link === '' ? [] : ['Link' => $link];
            if (($options['sink'] ?? null) !== null) {
                if ($status < 400) {
                    \file_put_contents($options['sink'], $body);
                }

                return new FulfilledPromise(new Response($status, $headers));
            }

            return new FulfilledPromise(new Response($status, $headers, Utils::streamFor($body)));
        };

        return new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
    }

    private function provider(Client $client): ReleaseProvider
    {
        return ReleaseProvider::new($this->source())->withHttp($client);
    }

    private function source(): ReleaseSource
    {
        return ReleaseSource::new('detain/p38-test-repo', 'candy-x');
    }

    public function testTheGitHubClientStillSpeaksTheProviderContract(): void
    {
        // BO-27 widened the engine's feed type to an interface; the shipped
        // GitHub class answers it without any construction change.
        self::assertInstanceOf(ReleaseProviderInterface::class, ReleaseProvider::new($this->source()));
    }
}
