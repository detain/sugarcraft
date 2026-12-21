<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\PngScanlineStream;

/**
 * The Lang catalog completeness census (finding 039).
 *
 * Every user-facing string in this lib goes through `Lang::t('key', params)`,
 * and a key that is not in `lang/en.php` does not fail: the shared i18n door
 * falls back to the raw key, so `image.apng.bad_chunk_crc` ships to the
 * terminal dressed as an error message. Nothing in the suite asserted the
 * catalog covers the call sites, so a rename at one call site — or a value
 * deleted from the catalog — was invisible until a human read a terminal.
 *
 * The census walks src/ with the tokenizer (not a grep, so a docblock that
 * names Lang::t() is not mistaken for a call) and asserts the pair both ways:
 * every key a call site can name exists in the catalog, and no catalog value
 * is unreachable. It also floors the site and key counts, so a census that
 * stops seeing the tree goes red instead of turning vacuously green — the
 * GdCallIdiomCensusTest idiom this lib already ships.
 *
 * The three call sites whose first argument is not a string literal are skipped
 * by the walker and named in {@see self::DYNAMIC_ARG_SITES} with the keys they
 * reach: an unnamed new dynamic site reddens the guard, and a key reachable only
 * through a constant or a ternary is never mistaken for an orphan value.
 *
 * 2026-12-21 (sugar-image-STEP-28). Pairs with the anchored APNG refusal pins
 * (finding 018): those assert the rendered copy, this asserts the copy exists.
 */
final class LangCatalogCompletenessTest extends TestCase
{
    /**
     * Lang::t() sites the walker cannot read a literal key from, keyed by
     * `<basename>|<first argument as written>`, valued with the catalog keys
     * each can reach.
     *
     * @var array<string, list<string>>
     */
    private const DYNAMIC_ARG_SITES = [
        // Lang::t(self::VERIFY_MESSAGE)
        'PngScanlineStream.php|self::VERIFY_MESSAGE' => ['png.verify_interrupted'],
        // Lang::t($this->apngFrame ? 'apng.bad_frame_length' : 'png.bad_idat_length', [...])
        "PngScanlineStream.php|\$this->apngFrame ? 'apng.bad_frame_length' : 'png.bad_idat_length'" => [
            'apng.bad_frame_length',
            'png.bad_idat_length',
        ],
        // Lang::t(PngScanlineStream::VERIFY_MESSAGE)
        'PngVerifier.php|PngScanlineStream::VERIFY_MESSAGE' => ['png.verify_interrupted'],
    ];

    /**
     * Anti-vacuity floor, measured at the 2026-12-21 landing (237 literal sites
     * / 122 distinct keys). A new call site may raise the count; a census that
     * reads fewer than this is not reading the tree.
     */
    private const MIN_LITERAL_SITES = 230;
    private const MIN_DISTINCT_KEYS = 120;

    /**
     * @return array<string, array{0: string}>
     */
    public static function catalogKeyProvider(): array
    {
        $rows = [];
        foreach (self::knownKeys() as $key) {
            $rows[$key] = [$key];
        }

        return $rows;
    }

    #[DataProvider('catalogKeyProvider')]
    public function testEveryNamedKeyExistsInTheCatalog(string $key): void
    {
        $this->assertArrayHasKey(
            $key,
            $this->catalog(),
            sprintf('a Lang::t() call site names "%s" but lang/en.php has no such value', $key)
        );
    }

    public function testNoOrphanValuesShip(): void
    {
        $orphans = array_values(array_diff(array_keys($this->catalog()), self::knownKeys()));
        sort($orphans);

        $this->assertSame(
            [],
            $orphans,
            sprintf('lang/en.php carries %d value(s) no call site can reach', count($orphans))
        );
    }

    public function testDynamicArgSitesAreExactlyTheAllowlistedOnes(): void
    {
        $discovered = self::walk()[1];

        $expected = array_keys(self::DYNAMIC_ARG_SITES);
        $actual = array_keys($discovered);
        sort($expected);
        sort($actual);

        $this->assertSame(
            $expected,
            $actual,
            'a Lang::t() site with a non-literal first argument appeared without an allowlist entry '
            . '(or an allowlisted one moved): name it in DYNAMIC_ARG_SITES'
        );
    }

    /**
     * The allowlist must not be a list of claims nobody checked: every literal a
     * skipped expression carries has to be named by the entry standing in for it.
     */
    public function testAllowlistCoversTheLiteralsInsideEachDynamicSite(): void
    {
        foreach (self::walk()[1] as $identity => $literals) {
            $this->assertArrayHasKey($identity, self::DYNAMIC_ARG_SITES, $identity . ' is not allowlisted');
            foreach ($literals as $literal) {
                $this->assertContains(
                    $literal,
                    self::DYNAMIC_ARG_SITES[$identity],
                    sprintf('the allowlist entry for %s does not name the literal %s it carries', $identity, $literal)
                );
            }
        }

        $this->assertNotEmpty(self::DYNAMIC_ARG_SITES, 'the allowlist must be populated to mean anything');
    }

    /**
     * The two constant-argument sites reach the catalog through one public
     * const; if it is retargeted at a key nobody ships, the census above cannot
     * see it (a constant is not a literal). Pin the value itself.
     */
    public function testTheVerifyInterruptedConstantNamesACatalogKey(): void
    {
        $this->assertArrayHasKey(PngScanlineStream::VERIFY_MESSAGE, $this->catalog());
    }

    public function testTheCensusActuallyReadsTheTree(): void
    {
        $walk = self::walk();

        $this->assertGreaterThanOrEqual(self::MIN_LITERAL_SITES, $walk[2], 'the walker lost literal call sites');
        $this->assertGreaterThanOrEqual(self::MIN_DISTINCT_KEYS, count($walk[0]), 'the walker lost distinct keys');
    }

    /**
     * Every PHP file under src/, recursively.
     *
     * @return list<string>
     */
    private static function srcFiles(): array
    {
        $root = dirname(__DIR__) . '/src';
        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        if ($files === []) {
            self::fail('the census root must exist: ' . $root);
        }

        return $files;
    }

    /**
     * Walk src/ for Lang::t() calls.
     *
     * @return array{list<string>, array<string, list<string>>, int}
     *   [sorted distinct literal keys, dynamic sites (identity => literals in the
     *   expression), literal call count]
     */
    private static function walk(): array
    {
        $literalKeys = [];
        $literalSites = 0;
        $dynamic = [];

        foreach (self::srcFiles() as $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                // `Lang::t(` (imported) and `\SugarCraft\Image\Lang::t(` (fully
                // qualified) are the same call site; miss the second form and a
                // future one would leave this census quietly short.
                $isLang = is_array($token)
                    && ($token[0] === T_STRING ? $token[1] === 'Lang' : $token[0] === T_NAME_FULLY_QUALIFIED && str_ends_with($token[1], '\\Lang'));
                if (!$isLang) {
                    continue;
                }
                $colon = $tokens[$i + 1] ?? null;
                if (!is_array($colon) || $colon[0] !== T_DOUBLE_COLON) {
                    continue;
                }
                $method = $tokens[$i + 2] ?? null;
                if (!is_array($method) || $method[0] !== T_STRING || $method[1] !== 't') {
                    continue;
                }
                if (($tokens[$i + 3] ?? null) !== '(') {
                    continue;
                }

                $at = $i + 4;
                while (is_array($tokens[$at] ?? null) && $tokens[$at][0] === T_WHITESPACE) {
                    $at++;
                }
                $first = $tokens[$at] ?? null;

                // The first argument's token span, up to the top-level ',' or ')'.
                // Whitespace collapses to one space, so the identity below is
                // stable under reformatting but still reads like the source.
                $text = '';
                $inner = [];
                $depth = 0;
                for ($j = $at; $j < $count; $j++) {
                    $tok = $tokens[$j];
                    if ($tok === '(' || $tok === '[') {
                        $depth++;
                    } elseif ($tok === ')' || $tok === ']') {
                        if ($depth === 0) {
                            break;
                        }
                        $depth--;
                    } elseif ($depth === 0 && ($tok === ',' || $tok === ';')) {
                        break;
                    }

                    if (is_array($tok) && $tok[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $inner[] = trim(substr($tok[1], 1, -1));
                    }

                    $text .= is_array($tok) && $tok[0] === T_WHITESPACE ? ' ' : (is_array($tok) ? $tok[1] : $tok);
                }

                if (is_array($first) && $first[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $literalKeys[trim(substr($first[1], 1, -1))] = true;
                    $literalSites++;
                    continue;
                }

                $identity = basename($file) . '|' . trim((string) preg_replace('/ {2,}/', ' ', $text));
                sort($inner);
                $dynamic[$identity] = array_values(array_unique($inner));
            }
        }

        $keys = array_keys($literalKeys);
        sort($keys);
        ksort($dynamic);

        return [$keys, $dynamic, $literalSites];
    }

    /**
     * Every key the lib can ask the catalog for: the literals the walker read,
     * plus every key the allowlist says a dynamic site reaches.
     *
     * @return list<string>
     */
    private static function knownKeys(): array
    {
        $reachable = self::walk()[0];
        foreach (self::DYNAMIC_ARG_SITES as $keys) {
            foreach ($keys as $key) {
                $reachable[] = $key;
            }
        }

        $reachable = array_values(array_unique($reachable));
        sort($reachable);

        return $reachable;
    }

    /**
     * @return array<string, string>
     */
    private function catalog(): array
    {
        $catalog = require dirname(__DIR__) . '/lang/en.php';

        $this->assertIsArray($catalog, 'lang/en.php must return a key => value array');

        return $catalog;
    }
}
