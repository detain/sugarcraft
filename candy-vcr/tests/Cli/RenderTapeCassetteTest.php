<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Cassette;
use SugarCraft\Vcr\CassetteHeader;
use SugarCraft\Vcr\Cli\Application;
use SugarCraft\Vcr\Event;
use SugarCraft\Vcr\EventKind;
use SugarCraft\Vcr\Format\JsonlFormat;
use SugarCraft\Vcr\Tests\Support\Stream;

/**
 * P4-9a: `render-tape` now opens on cassettes as well as tapes.
 *
 * The CLI-level pins: a cassette --dry-run streams the recorded events in
 * the very same JSONL shape the tape path prints (no compile of JSON text),
 * a cassette export writes the GIF and says so, and --exec/--shell on a
 * recording is refused instead of silently re-running the captured session.
 */
final class RenderTapeCassetteTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy-vcr-rtc-' . bin2hex(random_bytes(4));
        if (!mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            self::fail("Failed to create temp dir: {$this->dir}");
        }
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($this->dir . '/' . $entry);
            }
        }
        @rmdir($this->dir);
    }

    public function testDryRunOfACassetteStreamsRecordedEvents(): void
    {
        $cassettePath = $this->writeCassette('stream.cas');
        $gifPath = $this->dir . '/never-written.gif';

        [$exit, $out, $err] = $this->runCli(['render-tape', $cassettePath, '--dry-run', '-o', $gifPath]);

        $this->assertSame(0, $exit, 'cassette dry-run must succeed: ' . $out . $err);
        $this->assertFileDoesNotExist($gifPath, 'dry-run never writes the GIF');

        $lines = array_values(array_filter(explode("\n", $out), static fn ($l) => $l !== ''));
        $this->assertNotEmpty($lines, 'dry-run produced no output');

        $headerLine = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($headerLine);
        $this->assertArrayHasKey('_header', $headerLine, 'first line must be the header tagged with _header');
        $header = $headerLine['_header'];
        $this->assertIsArray($header, 'the _header block must decode as an object');
        $this->assertSame(80, $header['cols'] ?? null, 'the recorded grid must be reported verbatim');

        $event = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($event);
        $this->assertSame('output', $event['kind'] ?? null);
    }

    public function testCassetteExportsThroughTheCli(): void
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('ext/gd not available');
        }

        $cassettePath = $this->writeCassette('export.cas');
        $gifPath = $this->dir . '/exported.gif';

        [$exit, $out] = $this->runCli(['render-tape', $cassettePath, '-o', $gifPath, '--encoder', 'php']);

        $this->assertSame(0, $exit, 'cassette export must succeed: ' . $out);
        $this->assertFileExists($gifPath);
        $this->assertStringContainsString($gifPath, $out);
    }

    public function testExecFlagOnACassetteIsRefused(): void
    {
        $cassettePath = $this->writeCassette('refuse.cas');

        [$exit, $out, $err] = $this->runCli(['render-tape', $cassettePath, '--exec', '-o', $this->dir . '/refuse.gif']);

        $this->assertSame(1, $exit, 're-running a recording must be a loud refusal');
        $this->assertStringContainsString('already executed', $out . $err);
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function runCli(array $args): array
    {
        $stdout = Stream::memory('w+');
        $stderr = Stream::memory('w+');
        $this->assertNotFalse($stdout);
        $this->assertNotFalse($stderr);

        $exit = (new Application())->run(array_merge(['candy-vcr'], $args), $stdout, $stderr);

        rewind($stdout);
        rewind($stderr);
        $out = (string) stream_get_contents($stdout);
        $err = (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);

        return [$exit, $out, $err];
    }

    private function writeCassette(string $name): string
    {
        $header = new CassetteHeader(
            version: CassetteHeader::CURRENT_VERSION,
            createdAt: '2026-12-10T00:00:00+00:00',
            cols: 80,
            rows: 24,
            runtime: 'SugarCraft/Vcr',
            widthPx: 240,
            heightPx: 120,
        );
        $cassette = new Cassette($header, [
            new Event(t: 0.0, kind: EventKind::Output, payload: ['b' => 'x']),
        ]);

        $path = $this->dir . '/' . $name;
        (new JsonlFormat())->write($cassette, $path);

        return $path;
    }
}
