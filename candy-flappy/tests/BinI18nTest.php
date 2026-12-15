<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use PHPUnit\Framework\TestCase;

/**
 * candy-flappy-STEP-17 (findings -012/-013): every line the bin itself
 * prints rides the `bin.*` catalogue — usage, the refusals, the keys-file
 * warning, and the post-exit new-best ack. These pins drive the real
 * `bin/candy-flappy` under a REPLACED environment (PATH + LANG only, so an
 * ambient LC_ALL cannot out-vote the test's locale) and assert both
 * polarities: the German render proves the catalogue is consulted, the
 * English control proves the bytes the old literals carried are preserved
 * exactly, and the source-pin proves the autoload bail stays the ONE
 * fixed-English line — printed before any catalogue can load.
 */
final class BinI18nTest extends TestCase
{
    private const BIN = __DIR__ . '/../bin/candy-flappy';

    /**
     * @param array<int, string> $args
     * @return array{0:int, 1:string, 2:string}
     */
    private static function drive(array $args, string $lang): array
    {
        $handle = proc_open(
            ['php', self::BIN, ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => (string) getenv('PATH'), 'LANG' => $lang],
        );
        self::assertIsResource($handle);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($handle), $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
    }

    public function testGermanLocaleRendersTheUsageThroughTheCatalogue(): void
    {
        [$code, $out] = self::drive(['--help'], 'de');
        self::assertSame(0, $code);
        self::assertStringContainsString('Schlagen', $out, 'the flap legend must render in German');
        self::assertStringContainsString('Neustart', $out);
        self::assertStringContainsString('62x21', $out, 'the size contract is kept verbatim across locales');
        self::assertStringContainsString('--version', $out, 'flag literals never translate');
        self::assertStringContainsString('Usage:', $out, 'the command table header is the parseable contract');
        self::assertStringNotContainsString('r restart', $out, 'the legend must not stay English under de');
    }

    public function testGermanLocaleRendersTheUnknownArgumentRefusal(): void
    {
        [$code, $out, $err] = self::drive(['--nope'], 'de');
        self::assertSame(2, $code);
        self::assertSame('', $out, 'refusals keep stdout clean');
        self::assertStringContainsString('unbekanntes Argument: --nope', $err);
        self::assertStringNotContainsString('unknown argument', $err);
        self::assertSame(1, substr_count($err, 'Usage:'), 'the usage block still rides once after the refusal');
    }

    public function testEnglishLocalePrintsTheHistoricUsageBytesExactly(): void
    {
        // The migration to the catalogue must not move a single byte of the
        // English surface: this is the historic literal, verbatim.
        [$code, $out] = self::drive(['--help'], 'en');
        self::assertSame(0, $code);
        self::assertSame(
            "candy-flappy — a Flappy-Bird-style game for the terminal\n\n"
            . "Usage:\n"
            . "  candy-flappy            Play\n"
            . "  candy-flappy --version  Print the version\n"
            . "  candy-flappy -h, --help Show this help\n"
            . "\n"
            . "space/Enter/up/w flap · r restart · q/Esc quit — needs a 62x21 terminal\n",
            $out,
        );
    }

    public function testGermanLocaleRendersTheNoTtyRefusal(): void
    {
        // Piped stdout, no FORCE_COLOR: the preflight refuses exit 1 — in
        // German when the locale says so.
        [$code, $out, $err] = self::drive([], 'de');
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('interaktives Terminal', $err);
        self::assertStringNotContainsString('interactive terminal', $err);
    }

    public function testTheAutoloadBailStaysTheSingleFixedEnglishLine(): void
    {
        // Exemption law (README 'localization'): the autoload refusal is the
        // one line the catalogue cannot serve — it prints before vendor/
        // autoload.php (and with it the catalogue) exists. If a future edit
        // localizes it, or moves setLocale() above it, this pin reddens.
        $src = (string) file_get_contents(self::BIN);
        self::assertStringContainsString('cannot find composer autoload.php', $src);
        self::assertLessThan(
            (int) strpos($src, 'T::setLocale'),
            (int) strpos($src, 'cannot find composer autoload.php'),
            'the autoload bail must stay above the locale binding',
        );
    }
}
