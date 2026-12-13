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
use SugarCraft\Releases\ReleaseSelector;
use SugarCraft\Releases\ReleaseSource;
use SugarCraft\Releases\StaticManifestReleaseProvider;

/**
 * The static-manifest dialect (BO-27): a publisher-authored JSON catalog on
 * any plain host, read once, reshaped to the GitHub vocabulary the selector
 * already judges. Hermetic behind a fake handler throughout.
 */
final class StaticManifestReleaseProviderTest extends TestCase
{
    private const HOST = 'https://releases.example.test';

    private string $dir = '';

    /** @var list<string> */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/bo27-static-' . \bin2hex(\random_bytes(4));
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

    public function testADirectoryUrlResolvesToTheDefaultManifestName(): void
    {
        $client = $this->transport([
            '/dist/releases.json' => [200, '[]', ''],
        ]);

        [$refusal] = $this->provider($client, self::HOST . '/dist/')->listReleases();

        self::assertNull($refusal);
        self::assertSame([self::HOST . '/dist/releases.json'], $this->seen);
    }

    public function testASignedUrlKeepsItsQueryWhileGainingTheManifestName(): void
    {
        $client = $this->transport([
            '/bucket/releases.json' => [200, '[]', ''],
        ]);

        $this->provider($client, self::HOST . '/bucket/?X-Amz-Credential=abc')->listReleases();

        self::assertSame([self::HOST . '/bucket/releases.json?X-Amz-Credential=abc'], $this->seen);
    }

    public function testABareListManifestPassesEntriesThroughUnjudged(): void
    {
        $entries = [
            ['tag_name' => 'candy-x/v1.0.0', 'assets' => [
                ['name' => 'candy-x.phar', 'browser_download_url' => self::HOST . '/v1/candy-x.phar'],
                ['name' => 'candy-x.phar.sha256', 'browser_download_url' => self::HOST . '/v1/candy-x.phar.sha256'],
            ]],
        ];
        $client = $this->transport(['/releases.json' => [200, (string) \json_encode($entries), '']]);

        [$refusal, $releases] = $this->provider($client, self::HOST . '/releases.json')->listReleases();

        self::assertNull($refusal);
        self::assertSame($entries, $releases);
        $picked = ReleaseSelector::for($this->source())->selectRelease($releases);
        self::assertSame('v1.0.0', $picked['version'] ?? null);
    }

    public function testAWrappedCatalogUnwrapsAndLinkRowsNormalizeThroughTheSharedMapper(): void
    {
        $manifest = ['generated' => 'by-pipeline', 'releases' => [
            ['tag_name' => 'candy-x/v2.0.0', 'assets' => ['links' => [
                ['name' => 'candy-x.phar', 'url' => self::HOST . '/v2/candy-x.phar'],
                ['name' => 'notes.txt', 'url' => self::HOST . '/v2/notes.txt'],
            ]]],
        ]];
        $client = $this->transport(['/releases.json' => [200, (string) \json_encode($manifest), '']]);

        [$refusal, $releases] = $this->provider($client, self::HOST . '/releases.json')->listReleases();

        self::assertNull($refusal);
        self::assertCount(1, $releases, 'the wrapper object contributes no entry of its own');
        self::assertSame([
            ['name' => 'candy-x.phar', 'browser_download_url' => self::HOST . '/v2/candy-x.phar'],
            ['name' => 'notes.txt', 'browser_download_url' => self::HOST . '/v2/notes.txt'],
        ], $releases[0]['assets']);
    }

    public function testGarbageBodyContributesNoEntriesWithoutRefusing(): void
    {
        $client = $this->transport(['/releases.json' => [200, 'a html index listing', '']]);

        [$refusal, $releases] = $this->provider($client, self::HOST . '/releases.json')->listReleases();

        self::assertNull($refusal);
        self::assertSame([], $releases, 'an unreadable catalog is the selector\'s no-release answer, not a transport lie');
    }

    public function testAMissingManifestRefusesWithTheRenderedStatusAndKeepsTheSinkLaws(): void
    {
        $client = $this->transport([
            '/releases.json' => [404, 'nope', ''],
            '/files/candy-x.phar' => [404, 'nope', ''],
        ]);
        $sink = $this->dir . '/doomed.phar';
        \file_put_contents($sink, 'STALE');

        [$refusal] = $this->provider($client, self::HOST . '/releases.json')->listReleases();
        self::assertStringContainsString('HTTP 404', (string) $refusal);

        [$assetRefusal] = $this->provider($client, self::HOST . '/releases.json')
            ->fetchAsset(self::HOST . '/files/candy-x.phar', 'candy-x.phar', $sink);
        self::assertStringContainsString('HTTP 404', (string) $assetRefusal);
        self::assertFileDoesNotExist($sink);
    }

    public function testTheManifestUrlGrammarRefusesCredentialsAndSchemelessPaths(): void
    {
        foreach ([
            'https://user:pw@releases.test/index.json',
            'file:///etc/passwd',
            '/relative/releases.json',
            'releases.json',
        ] as $rejected) {
            try {
                StaticManifestReleaseProvider::new($this->source(), $rejected);
                self::fail('the manifest grammar accepted: ' . $rejected);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('absolute http(s) URL without credentials', $e->getMessage());
            }
        }
    }

    public function testTheStaticFeedCarriesNoCredentialSurfaceByConstruction(): void
    {
        // A manifest host has nothing to authenticate against; shipping a
        // token knob here would only widen the secret-handling audit surface.
        self::assertFalse(\method_exists(StaticManifestReleaseProvider::class, 'withPrivateToken'));
        self::assertFalse(\str_contains((string) \json_encode(StaticManifestReleaseProvider::manifestOptions($this->source())), 'TOKEN'));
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

    private function provider(Client $client, string $manifest): StaticManifestReleaseProvider
    {
        return StaticManifestReleaseProvider::new($this->source(), $manifest)->withHttp($client);
    }

    private function source(): ReleaseSource
    {
        return ReleaseSource::new('detain/bo27-repo', 'candy-x');
    }
}
