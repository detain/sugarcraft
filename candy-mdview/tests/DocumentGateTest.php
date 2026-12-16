<?php

declare(strict_types=1);

namespace SugarCraft\MdView\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\MdView\DocumentGate;
use Symfony\Component\Console\Command\Command;

/**
 * candy-mdview-001/002: the parser under this gate dies on long unmatched
 * emphasis delimiter runs with an uncatchable SIGSEGV (rc=139), so the door
 * must refuse the class BEFORE any parse. The ceiling is measured, not
 * guessed: the pair fixture `str_repeat("*",N)."x".str_repeat("*",N)`
 * crashes today at N=32,768 and renders clean at N=32,256 (binary-searched
 * 2026-12-16), and MAX_DELIMITER_RUN=4096 sits 8x below that onset.
 */
final class DocumentGateTest extends TestCase
{
    private const MAX = DocumentGate::MAX_DELIMITER_RUN;

    /** The finding's crash shape: two delimiter runs split by one byte. */
    private static function pair(int $n): string
    {
        return str_repeat('*', $n) . 'x' . str_repeat('*', $n);
    }

    /** @return resource an in-memory stream over $content, rewound */
    private static function streamOf(string $content)
    {
        $stream = fopen('php://temp', 'r+');
        self::assertNotFalse($stream);
        fwrite($stream, $content);
        fseek($stream, 0);

        return $stream;
    }

    public function testDelimiterRunCeilingIsPinnedBelowTheMeasuredOnset(): void
    {
        // 4096, and at least the 2x margin the register demands below the
        // measured crash onset (32,768 — clean at 32,256).
        $this->assertSame(4096, self::MAX);
        $this->assertGreaterThanOrEqual(self::MAX * 2, 32_768, 'the ceiling must sit at least 2x below the onset');
    }

    public function testReadFileRefusesThePairFixtureOneOverTheCeiling(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mdview-run-') . '.md';
        $this->assertNotFalse(file_put_contents($path, self::pair(self::MAX + 1)));
        try {
            DocumentGate::readFile($path);
            $this->fail('a 2×(MAX+1) pair must refuse on the file door');
        } catch (\InvalidArgumentException $refusal) {
            $this->assertStringContainsString('4096', $refusal->getMessage(), 'the refusal names the run ceiling');
            $this->assertStringContainsString($path, $refusal->getMessage(), 'the refusal names the path');
        } finally {
            unlink($path);
        }
    }

    public function testReadStreamRefusesThePairFixtureOneOverTheCeiling(): void
    {
        $stream = self::streamOf(self::pair(self::MAX + 1));
        try {
            DocumentGate::readStream($stream, 'standard input');
            $this->fail('a 2×(MAX+1) pair must refuse on the stdin door');
        } catch (\InvalidArgumentException $refusal) {
            $this->assertStringContainsString('4096', $refusal->getMessage());
            $this->assertStringContainsString('standard input', $refusal->getMessage());
        } finally {
            fclose($stream);
        }
    }

    public function testUnderscoreRunsRefuseOnTheSameCeiling(): void
    {
        $content = str_repeat('_', self::MAX + 1) . 'x' . str_repeat('_', self::MAX + 1);
        $stream  = self::streamOf($content);
        try {
            $this->expectException(\InvalidArgumentException::class);
            DocumentGate::readStream($stream, 'underscore pair');
        } finally {
            fclose($stream);
        }
    }

    public function testBoundaryPairAtTheCeilingPassesBothDoors(): void
    {
        // Exactly MAX per side is legal: the guard refuses MAX+1, never MAX,
        // so a dropped-one-byte off-by-one goes red here.
        $raw = self::pair(self::MAX);

        $path = tempnam(sys_get_temp_dir(), 'mdview-run-') . '.md';
        $this->assertNotFalse(file_put_contents($path, $raw));
        try {
            $this->assertSame($raw, DocumentGate::readFile($path));
        } finally {
            unlink($path);
        }

        $stream = self::streamOf($raw);
        try {
            $this->assertSame($raw, DocumentGate::readStream($stream, 'boundary pair'));
        } finally {
            fclose($stream);
        }
    }

    public function testAlternatingDelimitersNeverFormARun(): void
    {
        // `*_*_*…` is 6000 delimiter bytes and zero single-character runs:
        // the guard counts RUNS, not total delimiter characters, so honest
        // emphasis-heavy Markdown stays legal.
        $stream = self::streamOf(str_repeat('*_', 3000));
        try {
            $this->assertSame(str_repeat('*_', 3000), DocumentGate::readStream($stream, 'alternating'));
        } finally {
            fclose($stream);
        }
    }

    public function testRepeatedCeilingLengthRunsWithSeparatorsPass(): void
    {
        // Eight runs of exactly MAX separated by '-': no accumulation across
        // a separator may tip the refusal.
        $content = str_repeat(str_repeat('*', self::MAX) . '-', 8);
        $stream  = self::streamOf($content);
        try {
            $this->assertSame($content, DocumentGate::readStream($stream, 'repeated boundary runs'));
        } finally {
            fclose($stream);
        }
    }

    public function testOverlongRunIsRefusedEvenMidDocument(): void
    {
        $content = "intro\n" . str_repeat('*', self::MAX + 1) . "\nend\n";
        $stream  = self::streamOf($content);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/4096/');
            DocumentGate::readStream($stream, 'mid-document run');
        } finally {
            fclose($stream);
        }
    }

    /**
     * Drive the real binary. Children are always reaped; streams drained to
     * EOF before judging (pipe-EOF law) — same discipline as
     * RenderCommandTest::runBinWithStdin().
     *
     * @param list<string> $args
     *
     * @return array{0:int,1:string,2:string} rc + stdout + stderr
     */
    private function runBin(string $stdin, array $args): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', dirname(__DIR__) . '/bin/candy-mdview', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        self::assertIsResource($proc);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    public function testBinRefusesAPathologicalFileWithExitTwoNotSegfault(): void
    {
        // The register's whole point: rc=139 must never be reachable via
        // the bin for this class again. The refusal is the named usage
        // fault (exit 2) and the document channel stays byte-empty.
        $path = tempnam(sys_get_temp_dir(), 'mdview-bin-') . '.md';
        $this->assertNotFalse(file_put_contents($path, self::pair(self::MAX + 1)));
        try {
            [$rc, $out, $err] = $this->runBin('', [$path]);
            $this->assertSame(Command::INVALID, $rc, 'the pathological file door must exit 2, never 139');
            $this->assertStringContainsString('4096', $err, 'stderr names the run ceiling');
            $this->assertSame('', $out, 'the refusal writes nothing to the document channel');
        } finally {
            unlink($path);
        }
    }

    public function testBinRefusesAPathologicalStdinWithExitTwoNotSegfault(): void
    {
        [$rc, $out, $err] = $this->runBin(self::pair(self::MAX + 1), []);
        $this->assertSame(Command::INVALID, $rc, 'the pathological stdin door must exit 2, never 139');
        $this->assertStringContainsString('4096', $err);
        $this->assertSame('', $out);
    }
}
