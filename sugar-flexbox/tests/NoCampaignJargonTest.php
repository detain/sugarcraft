<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Fail-closed guard: campaign-internal identifiers must never ship in
 * user-facing prose. Findings ledgers, planning-doc citations and ruling
 * labels mean nothing to a library reader; the substance they witnessed
 * belongs stated inline in its own words.
 *
 * The detector is proven, not trusted: a planted token in an isolated
 * fixture tree MUST be accused, so a broken walk can never turn this
 * guard silently green.
 *
 * Two surfaces, two rosters. BANNED literals are ledger citations of past
 * campaigns and are accused wherever they appear, tests included. The
 * shapes in BANNED_SHAPES are this lib's own step/finding vocabulary —
 * `tests/` legitimately records which finding a pin was written for, so
 * the shapes bind only the shipped prose (`src/` + README.md), which is
 * published to the site's API reference.
 */
final class NoCampaignJargonTest extends TestCase
{
    /** @var list<string> substrings that must not appear in shipped prose */
    private const BANNED = [
        'docs-fix-1023',
        'step 10.12',
        'ruling 3b',
        'docs/research/',
    ];

    /**
     * @var array<string, string> regex shapes of the same family, each mapped
     *                            to a token that proves the shape bites
     */
    private const BANNED_SHAPES = [
        // This lib's plan-step ids (FBX-NN) and its short finding ids
        // (FBX-NNN / FBX-SNN) — both ride the same FBX- prefix.
        '/FBX-S?\d+/'      => 'FBX-77',
        // The findings-ledger ids (finding-NNN, spaced spelling too).
        '/finding[-\s]\d+/i' => 'finding-077',
    ];

    /** @var list<string> package-relative surfaces scanned in full */
    private const SCANNED = ['src', 'tests'];

    /** @var list<string> surfaces the shipped-prose shapes bind */
    private const SHIPPED_SURFACES = ['src'];

    private const SCANNED_FILES = ['README.md'];

    /** @var list<string> this guard itself has to name the banned tokens */
    private const EXEMPT = ['NoCampaignJargonTest.php'];

    public function testShippedProseCarriesNoCampaignJargon(): void
    {
        $root = \dirname(__DIR__);
        $offenders = self::scan($root);
        $this->assertSame([], $offenders, 'campaign jargon in shipped prose: ' . implode(', ', $offenders));
    }

    public function testTheDetectorAccusesAPlantedToken(): void
    {
        // Reverse parity: the whole-tree pass above is only meaningful if
        // the detector actually sees files. Plant every banned token in a
        // throwaway tree and demand the accusation.
        $dir = \sys_get_temp_dir() . '/flexbox-jargon-probe-' . \uniqid('', true);
        \mkdir($dir . '/src', 0o777, true);
        \mkdir($dir . '/tests', 0o777, true);
        // The literals are planted across both surfaces; a shape token can
        // only be accused on the shipped one, so it goes into src/.
        $planted = [];
        foreach (self::BANNED as $i => $token) {
            $planted[($i % 2 === 0 ? 'src' : 'tests') . '/probe' . $i . '.php'] = $token;
        }
        // array_values(): BANNED_SHAPES is keyed by the regex, and the key
        // must not become part of the planted filename.
        foreach (array_values(self::BANNED_SHAPES) as $i => $example) {
            $planted['src/shape' . $i . '.php'] = $example;
        }
        try {
            foreach ($planted as $rel => $token) {
                \file_put_contents(
                    $dir . '/' . $rel,
                    "<?php // reviewed under " . $token . " OK\n",
                );
            }
            $offenders = self::scan($dir);
            \sort($offenders);
            $expected = \array_keys($planted);
            \sort($expected);
            $this->assertSame($expected, $offenders, 'detector missed planted tokens');
        } finally {
            foreach (\glob($dir . '/*/*') as $f) {
                @\unlink($f);
            }
            @\rmdir($dir . '/src');
            @\rmdir($dir . '/tests');
            @\rmdir($dir);
        }
    }

    public function testEveryShapeHasATokenThatBites(): void
    {
        // Forward parity on the widened roster: each mapped example must
        // actually match the shape it stands for, so a typo in either half
        // of the pair cannot leave the shape unproven.
        foreach (self::BANNED_SHAPES as $shape => $example) {
            $this->assertSame(
                1,
                \preg_match($shape, 'reviewed under ' . $example . ' and closed'),
                "{$example} must be accused by {$shape}",
            );
        }
    }

    /** @return list<string> package-relative paths of offending files */
    private static function scan(string $root): array
    {
        $offenders = [];
        $files = [];
        $shipped = [];
        foreach (self::SCANNED as $sub) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $sub, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $rel = \substr($file->getPathname(), \strlen($root) + 1);
                    $files[] = $rel;
                    if (\in_array($sub, self::SHIPPED_SURFACES, true)) {
                        $shipped[$rel] = true;
                    }
                }
            }
        }
        foreach (self::SCANNED_FILES as $rel) {
            $files[] = $rel;
            $shipped[$rel] = true;
        }
        \sort($files);
        foreach ($files as $rel) {
            if (\in_array(\basename($rel), self::EXEMPT, true)) {
                continue;
            }
            $path = $root . '/' . $rel;
            if (!\is_file($path)) {
                // The planted-token probe runs scan() against a throwaway
                // tree that ships no README; the live scan always finds one.
                continue;
            }
            if (self::accuses((string) \file_get_contents($path), isset($shipped[$rel]))) {
                $offenders[] = $rel;
            }
        }
        return $offenders;
    }

    /** Is this prose body carrying a banned token? */
    private static function accuses(string $body, bool $shippedSurface): bool
    {
        foreach (self::BANNED as $token) {
            if (\str_contains($body, $token)) {
                return true;
            }
        }
        if (!$shippedSurface) {
            return false;
        }
        foreach (\array_keys(self::BANNED_SHAPES) as $shape) {
            if (\preg_match($shape, $body) === 1) {
                return true;
            }
        }
        return false;
    }
}
