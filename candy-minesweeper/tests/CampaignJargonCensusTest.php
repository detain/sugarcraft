<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;

/**
 * candy-minesweeper-012 (STEP-10): the published README and the `--help`
 * legend carried campaign-internal evidence — `msw-NN`, `G5-b`, "the
 * sibling-pin wave", `P3-8c`/`P4-3b` step tokens, `candy-minesweeper-019`
 * annotation ids — as the proof behind true claims. None of it resolves for
 * a player: the findings registry is not shipped inside the package, so the
 * citation channel points at nothing downstream. The cure is presentation,
 * not content — every claim stays, the parenthetical goes.
 *
 * This guard censuses the three SHIPPED user-facing copies (README.md, the
 * text `--help` prints, the public-site body mirror) against that token
 * family, and re-derives the option roster from the binary's own parser so a
 * legend edit can never quietly drop a documented flag (the
 * candy-code ReadmeRosterDrift shape: docs are checked against their
 * generator, not against each other).
 *
 * Prose comments inside src/, bin/ and tests/ are deliberately NOT policed:
 * those are maintainer-facing, and the campaign ids there are the audit trail
 * this family is a record of. Only what a player reads is in scope.
 */
final class CampaignJargonCensusTest extends TestCase
{
    /**
     * Campaign-internal citation tokens with no resolvable meaning outside
     * the review pipeline. `wave` covers the "sibling-pin wave" event name;
     * the two phrases are the surviving paraphrases of it.
     */
    private const JARGON_PATTERNS = [
        'msw id'              => '/msw-[0-9]+/',
        'owner ruling id'     => '/G[0-9]+-[a-z]\b/',
        'step token'          => '/\bSTEP-[0-9]+\b/',
        'phase task token'    => '/\bP[0-9]+-[0-9]+[a-z]*\b/',
        'annotation id'       => '/candy-minesweeper-[0-9]{3}\b/',
        'campaign event word' => '/\bwave\b/i',
        'fleet cure'          => '/fleet cure/i',
        'pin wave'            => '/pin wave/i',
    ];

    /** @return list<string> one labeled entry per hit, so a failure names the line */
    private function jargonIn(string $text, string $surface): array
    {
        $hits = [];
        foreach (explode("\n", $text) as $number => $line) {
            foreach (self::JARGON_PATTERNS as $label => $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    $hits[] = sprintf('%s line %d [%s]: %s', $surface, $number + 1, $label, trim($line));
                }
            }
        }

        return $hits;
    }

    private function readme(): string
    {
        return (string) file_get_contents(\dirname(__DIR__) . '/README.md');
    }

    private function binSource(): string
    {
        return (string) file_get_contents(\dirname(__DIR__) . '/bin/candy-minesweeper');
    }

    /** @return array{0:int,1:string} exit code and stdout of a piped binary run */
    private function runBinary(array $args): array
    {
        $bin = realpath(\dirname(__DIR__) . '/bin/candy-minesweeper');
        self::assertIsString($bin, 'sanity: binary exists');

        $proc = proc_open(
            [PHP_BINARY, $bin, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            // Hermetic HOME (the slot echo rides it) and no stats file: --help
            // answers before either is touched, but pinning keeps the child
            // from reading the developer's own config.
            ['HOME' => sys_get_temp_dir(), 'PATH' => (string) getenv('PATH')],
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);

        $out = '';
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            if (!proc_get_status($proc)['running']) {
                break;
            }
            usleep(20000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc);
            self::fail('binary did not exit within 10s for args: ' . implode(' ', $args));
        }
        $out .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out];
    }

    /**
     * The option roster the parser actually accepts, read out of bin source:
     * the preset map's keys plus the flags matched by name. This is the
     * generator the two docs are checked against.
     *
     * @return list<string>
     */
    private function parsedOptions(): array
    {
        $options = [];
        foreach (token_get_all($this->binSource()) as $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $value = substr($token[1], 1, -1);
            // A whole literal that IS an option token: `--easy`, `-p`, or the
            // bare `--` end-of-options door. Anything longer than that is a
            // sentence, not a flag.
            if (preg_match('/^-{1,2}[a-z]*$/', $value) === 1) {
                $options[$value] = true;
            }
        }

        $options = array_keys($options);
        sort($options);

        return $options;
    }

    /**
     * Long-option tokens fenced in the README "Run it" block — the documented
     * invocation surface, taken from the fenced command lines only so prose
     * mentions cannot satisfy the roster.
     *
     * @return list<string>
     */
    private function readmeFencedOptions(): array
    {
        $options = [];
        $inside = false;
        foreach (explode("\n", $this->readme()) as $line) {
            if (preg_match('/^\s*```/', $line) === 1) {
                $inside = !$inside;
                continue;
            }
            if (!$inside || preg_match('#candy-minesweeper#', $line) !== 1) {
                continue;
            }
            if (preg_match_all('/--(?P<name>[a-z][a-z-]*)/', $line, $flags) > 0) {
                foreach ($flags[0] as $flag) {
                    $options[$flag] = true;
                }
            }
        }

        $options = array_keys($options);
        sort($options);

        return $options;
    }

    public function testReadmeCarriesNoCampaignJargon(): void
    {
        $this->assertSame([], $this->jargonIn($this->readme(), 'README.md'));
    }

    public function testHelpLegendCarriesNoCampaignJargon(): void
    {
        [$code, $out] = $this->runBinary(['--help']);
        $this->assertSame(0, $code, '--help must answer on a pipe');
        $this->assertStringContainsString('usage: candy-minesweeper', $out, 'sanity: the legend printed');
        $this->assertSame([], $this->jargonIn($out, '--help output'));
    }

    public function testPrintableBinStringsCarryNoCampaignJargon(): void
    {
        // The censused surface is what the binary CAN print, not the file:
        // the tokenizer's string literals. Maintainer comments in bin keep
        // their campaign ids — that trail is the record of why each claim is
        // true — and only player-facing text is policed.
        $printed = [];
        foreach (token_get_all($this->binSource()) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $printed[] = $token[1];
            }
        }
        self::assertNotEmpty($printed, 'sanity: the tokenizer found bin string literals');

        $this->assertSame(
            [],
            $this->jargonIn(implode("\n", $printed), 'bin/candy-minesweeper literals'),
        );
    }

    public function testSiteBodyMirrorCarriesNoCampaignJargon(): void
    {
        $path = \dirname(__DIR__, 2) . '/docs/_data/candy-minesweeper.body.html';
        if (!is_file($path)) {
            $this->markTestSkipped('repository docs/_data tree not present');
        }

        $this->assertSame(
            [],
            $this->jargonIn(html_entity_decode((string) file_get_contents($path), ENT_QUOTES), 'site body'),
        );
    }

    public function testTheRosterIsDerivable(): void
    {
        // Vacuity killer: the parser census must actually find the flags, or
        // the two roster legs below pass on an empty list.
        $parsed = $this->parsedOptions();
        foreach (['--easy', '--standard', '--medium', '--expert', '--pick', '--version', '--help'] as $expected) {
            $this->assertContains($expected, $parsed, "the parser census must find {$expected}");
        }
    }

    public function testHelpLegendNamesEveryParsedOption(): void
    {
        [, $out] = $this->runBinary(['--help']);
        foreach ($this->parsedOptions() as $option) {
            // The standalone `--` end-of-options door is taught in words, not
            // as a token, so it is the one roster entry the legend may not
            // quote verbatim.
            if ($option === '--') {
                $this->assertStringContainsString('ends option parsing', $out);
                continue;
            }
            $this->assertStringContainsString($option, $out, "--help must teach {$option}");
        }
    }

    public function testReadmeAdvertisesNoOptionTheParserRefuses(): void
    {
        $parsed = $this->parsedOptions();
        $fenced = $this->readmeFencedOptions();
        self::assertNotEmpty($fenced, 'sanity: the README fences option flags');
        foreach ($fenced as $option) {
            $this->assertContains($option, $parsed, "README fences an option the parser never accepts: {$option}");
        }
    }
}
