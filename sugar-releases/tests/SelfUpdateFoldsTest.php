<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\ReleaseSource;
use SugarCraft\Releases\RetryPolicy;
use SugarCraft\Releases\SelfUpdate;
use SugarCraft\Releases\UpdateOptions;

/**
 * The four folds P3-8 brought into the engine, pinned end-to-end through the
 * public seams (no reflection — these are shipped behaviors, not internals):
 * the Finding-157 old-anchor refusal, the Finding-138 download notice, the
 * audit-M6/m33 stderr escape sweep, and the retry budget riding the engine's
 * own transport. The swap legs themselves are pinned exhaustively in
 * SelfUpdateTest and InstallerTest; this file only proves the folds landed
 * and that their OFF defaults keep the shipped shape byte-identical.
 */
final class SelfUpdateFoldsTest extends TestCase
{
    /** @var string */
    private string $dir = '';

    /** @var string */
    private string $phar = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/p38-fold-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0777, true);
        $this->phar = $this->dir . '/candy-x.phar';
        \file_put_contents($this->phar, 'OLD-PHAR-BYTES');
        \chmod($this->phar, 0755);
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->dir);
    }

    public function testTheDefaultEngineStillRetiresAnUnclaimedAnchorLikeShipped(): void
    {
        $stream = $this->foldStream();
        $engine = $this->foldsEngine($stream, $this->foldsMock([$this->listResponse(), $this->sidecarResponse(), $this->pharResponse()]));

        self::assertSame(SelfUpdate::EXIT_OK, $engine->run(UpdateOptions::new(), '1.0.0'));
        // The retire law: copy() overwrites the stale anchor with the running
        // bytes, and the swap completes. Default OFF must not change a thing.
        self::assertSame('OLD-PHAR-BYTES', \file_get_contents($this->phar . '.old'));
        self::assertSame('NEW-PHAR-BYTES', \file_get_contents($this->phar));
    }

    public function testTheOptInAnchorRefusalStopsTheVerbBeforeTheFirstRequest(): void
    {
        \file_put_contents($this->phar . '.old', 'LEGACY-ANCHOR');
        // The single canned response is a transport refusal: if the engine
        // reached the network at all, this text would surface in the report.
        $mock = new MockHandler([new ConnectException('TOUCHED-THE-NETWORK', new \GuzzleHttp\Psr7\Request('GET', 'http://fake.invalid/'))]);
        $stream = $this->foldStream();
        $engine = $this->foldsEngine($stream, $this->foldsMock($mock))->withOldAnchorRefusal();

        self::assertSame(SelfUpdate::EXIT_FAILURE, $engine->run(UpdateOptions::new(), '1.0.0'));
        $report = $this->drain($stream);

        self::assertStringContainsString('rollback anchor', $report, 'the Finding-157 refusal names the anchor law');
        self::assertStringNotContainsString('TOUCHED-THE-NETWORK', $report);
        self::assertSame('LEGACY-ANCHOR', \file_get_contents($this->phar . '.old'), 'the anchor is left for its owner to claim');
        self::assertSame('OLD-PHAR-BYTES', \file_get_contents($this->phar), 'and nothing was swapped');
    }

    public function testTheCheckVerbIsNeverGatedByTheAnchorRefusal(): void
    {
        \file_put_contents($this->phar . '.old', 'LEGACY-ANCHOR');
        $stream = $this->foldStream();
        $engine = $this->foldsEngine($stream, $this->foldsMock([$this->listResponse()]))
            ->withOldAnchorRefusal();

        // Up to date: the check leg never downloads, so the anchor cannot
        // block a status question.
        self::assertSame(SelfUpdate::EXIT_OK, $engine->run(UpdateOptions::new()->withCheck(), '2.0.0'));
        $report = $this->drain($stream);

        self::assertStringNotContainsString('rollback anchor', $report);
        self::assertStringContainsString('up to date', $report);
    }

    public function testTheDownloadNoticeIsSilentByDefaultAndAnnouncesWhenOptedIn(): void
    {
        $quiet = $this->foldStream();
        $quietEngine = $this->foldsEngine($quiet, $this->foldsMock([$this->listResponse(), $this->sidecarResponse(), $this->pharResponse()]));
        self::assertSame(SelfUpdate::EXIT_OK, $quietEngine->run(UpdateOptions::new(), '1.0.0'));
        $quietReport = $this->drain($quiet);
        self::assertStringNotContainsString('downloading', $quietReport, 'the shipped shape printed nothing mid-verb');

        $loud = $this->foldStream();
        $loudEngine = $this->foldsEngine($loud, $this->foldsMock([$this->listResponse(), $this->sidecarResponse(), $this->pharResponse()]))
            ->withDownloadNotice();
        self::assertSame(SelfUpdate::EXIT_OK, $loudEngine->run(UpdateOptions::new(), '1.0.0'));
        $loudReport = $this->drain($loud);

        // Finding 138: the notice lands BEFORE the swap completes, so the
        // quiet gap is at least narrated.
        self::assertMatchesRegularExpression(
            '/downloading candy-x\.phar for v2\.0\.0.*self-update replaced/s',
            $loudReport,
        );
    }

    public function testServerInfluencedReasonBytesCannotCarryEscapesToTheTerminal(): void
    {
        $mock = new MockHandler([new ConnectException("stalled \x1b]0;pwned\x07 mid-handshake", new \GuzzleHttp\Psr7\Request('GET', 'http://fake.invalid/'))]);
        $stream = $this->foldStream();
        $engine = $this->foldsEngine($stream, $this->foldsMock($mock));

        self::assertSame(SelfUpdate::EXIT_FAILURE, $engine->run(UpdateOptions::new(), '1.0.0'));
        $report = $this->drain($stream);

        self::assertStringContainsString('could not read the release list', $report, 'the refusal stays legible');
        self::assertStringContainsString('stalled', $report);
        self::assertStringNotContainsString("\x1b", $report, 'audit M6/m33: no raw escape leaves the engine');
        self::assertStringNotContainsString('pwned' . "\x07", $report);
    }

    public function testARetryBudgetRidesTheEnginesOwnListLeg(): void
    {
        $sleeps = [];
        $policy = RetryPolicy::new()
            ->withAttempts(3)
            ->withSleeper(static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            });
        $stream = $this->foldStream();
        $engine = $this->foldsEngine($stream, $this->foldsMock([
            new Response(500, [], 'busy'),
            $this->listResponse(),
            $this->sidecarResponse(),
            $this->pharResponse(),
        ]))->withRetryPolicy($policy);

        self::assertSame(SelfUpdate::EXIT_OK, $engine->run(UpdateOptions::new(), '1.0.0'));
        self::assertSame([1.0], $sleeps, 'one transient 500 cost exactly the first backoff step');
        self::assertSame('NEW-PHAR-BYTES', \file_get_contents($this->phar));
        $this->drain($stream);
    }

    /** @param array<int,Response|ConnectException>|MockHandler $responses */
    private function foldsMock(array|MockHandler $responses): Client
    {
        $mock = $responses instanceof MockHandler ? $responses : new MockHandler($responses);

        return new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
    }

    /** @param resource $stream */
    private function foldsEngine(mixed $stream, Client $http): SelfUpdate
    {
        return SelfUpdate::new(ReleaseSource::new('detain/sugarcraft', 'candy-x')->withPublicKey(''))
            ->withHttp($http)
            ->withPharPath($this->phar)
            ->withWindows(false)
            ->withErrorStream($stream);
    }

    /** @return resource */
    private function foldStream(): mixed
    {
        $stream = \fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);

        return $stream;
    }

    /** @param resource $stream */
    private function drain(mixed $stream): string
    {
        \rewind($stream);
        $text = \stream_get_contents($stream);
        \fclose($stream);
        self::assertIsString($text);

        return $text;
    }

    private function listResponse(): Response
    {
        $release = [
            'tag_name' => 'candy-x/v2.0.0',
            'draft' => false,
            'prerelease' => false,
            'target_commitish' => 'main',
            'assets' => [
                ['name' => 'candy-x.phar', 'browser_download_url' => 'http://fake.invalid/candy-x.phar'],
                ['name' => 'candy-x.phar.sha256', 'browser_download_url' => 'http://fake.invalid/candy-x.phar.sha256'],
            ],
        ];

        return new Response(200, [], \json_encode([$release], \JSON_THROW_ON_ERROR));
    }

    private function sidecarResponse(): Response
    {
        return new Response(200, [], \hash('sha256', 'NEW-PHAR-BYTES') . ' candy-x.phar');
    }

    private function pharResponse(): Response
    {
        return new Response(200, [], 'NEW-PHAR-BYTES');
    }
}
