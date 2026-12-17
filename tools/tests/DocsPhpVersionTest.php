<?php

declare(strict_types=1);

/**
 * Pins every lib page's "PHP x.y+" footer to the PHP constraint that lib's
 * composer.json actually declares.
 *
 * WHY. `docs/_data/<slug>.json`'s `phpVersion` is hand-authored metadata that
 * `tools/gen-docs.php` copies verbatim into the footer of the public page, and
 * nothing tied it to the manifest. When the monorepo moved every lib to
 * `"php": "^8.3"`, 35 of the 60 pages kept saying "PHP 8.1+": a published
 * claim that the lib installs on a PHP version Composer refuses it on.
 *
 * The value is DERIVED from the constraint (lowest lower bound across the
 * `||` alternatives), never compared against a hardcoded "8.3+", so a lib that
 * moves to `^8.4` turns this red until its page follows.
 *
 * THE SECOND ARM (docs-010, landed 2026-12-17) is the same discipline aimed at
 * prose instead of a numeral: the AGENTS.md "Spelling" law — American English
 * throughout prose, comments and docs; identifiers keep their shipped
 * spelling — was stated but enforced nowhere, and the British forms crept back
 * onto the published surface five seats deep the first time anyone looked. So
 * the law is grepped, not trusted: every hand-authored published docs file is
 * scanned for `normalis*` / `finalis*` in PROSE, with three exemptions the law
 * itself carries — verbatim upstream files (CODE_OF_CONDUCT.md keeps the
 * Contributor Covenant's own spellings), identifiers (`FlatDocumentNormaliser`
 * is a shipped class name), and code (`normalise()` as a method signature is
 * the identifier, not the prose). Generated surfaces (`docs/lib/*.html`,
 * `docs/_data/*.api.html`) are not scanned because they render from sources
 * this walk covers, and the `.api.html` prose comes from src PHPDoc, which is
 * lib-suite territory, not this guard's.
 */

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocsPhpVersionTest extends TestCase
{
    use TmpTree;

    /** Root markdown shipped verbatim from upstream — its own spellings are the file. */
    private const VERBATIM_EXEMPT = ['CODE_OF_CONDUCT.md'];

    /** Tree directories that are archive or planning material, not the published surface. */
    private const UNPUBLISHED_DIRS = ['old', 'plans'];

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            $this->removeDir($this->tmpDir);
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    /**
     * The "x.y+" label for a composer PHP constraint, or null when the
     * constraint has a shape this derivation does not understand — which the
     * caller treats as a failure, not a skip.
     */
    private static function derive(string $constraint): ?string
    {
        $best = null;
        foreach (\preg_split('/\s*\|\|?\s*/', \trim($constraint)) ?: [] as $alternative) {
            if (!\preg_match('/^(?:\^|~|>=\s*|=)?v?(\d+)\.(\d+)(?:\.\d+|\.\*)?$/', \trim($alternative), $m)) {
                return null;
            }
            $version = [(int) $m[1], (int) $m[2]];
            if ($best === null || $version < $best) {
                $best = $version;
            }
        }

        return $best === null ? null : $best[0] . '.' . $best[1] . '+';
    }

    /** @return iterable<string, array{string, string}> */
    public static function derivations(): iterable
    {
        yield 'caret' => ['^8.3', '8.3+'];
        yield 'floor' => ['>=8.3', '8.3+'];
        yield 'floor with space' => ['>= 8.4', '8.4+'];
        yield 'tilde with patch' => ['~8.2.1', '8.2+'];
        yield 'alternatives take the lowest' => ['^8.4 || ^8.3', '8.3+'];
        yield 'single pipe alternatives' => ['^8.3|^9.0', '8.3+'];
    }

    #[DataProvider('derivations')]
    public function testTheDerivationReadsTheConstraintsTheTreeUses(string $constraint, string $expected): void
    {
        self::assertSame($expected, self::derive($constraint));
    }

    public function testAConstraintShapeItCannotReadIsRefusedNotGuessed(): void
    {
        self::assertNull(self::derive('8.3 - 8.4'));
        self::assertNull(self::derive('*'));
    }

    public function testEveryPagePhpVersionMatchesItsComposerConstraint(): void
    {
        $root = self::root();
        $pages = \glob($root . '/docs/_data/*.json') ?: [];
        self::assertNotSame([], $pages, 'no docs/_data/*.json found — the glob is wrong, not the docs');

        $mismatches = [];
        foreach ($pages as $page) {
            $slug = \basename($page, '.json');
            $meta = \json_decode((string) \file_get_contents($page), true, 512, \JSON_THROW_ON_ERROR);
            $manifest = $root . '/' . $slug . '/composer.json';
            if (!\is_file($manifest)) {
                $mismatches[] = "{$slug}: docs/_data/{$slug}.json has no {$slug}/composer.json to derive phpVersion from";
                continue;
            }
            $composer = \json_decode((string) \file_get_contents($manifest), true, 512, \JSON_THROW_ON_ERROR);
            $constraint = $composer['require']['php'] ?? null;
            if (!\is_string($constraint)) {
                $mismatches[] = "{$slug}: composer.json declares no require.php";
                continue;
            }
            $expected = self::derive($constraint);
            if ($expected === null) {
                $mismatches[] = "{$slug}: cannot derive a version label from \"{$constraint}\"";
                continue;
            }
            $actual = $meta['phpVersion'] ?? null;
            if ($actual !== $expected) {
                $mismatches[] = "{$slug}: phpVersion is " . \var_export($actual, true)
                    . " but composer.json requires \"{$constraint}\" (expected \"{$expected}\")";
            }
        }

        self::assertSame([], $mismatches, "docs/_data phpVersion drifted from composer.json — edit the JSON, then run php tools/gen-docs.php:\n" . \implode("\n", $mismatches));
    }

    // ---- British-spelling arm (docs-010, landed 2026-12-17) -----------------

    /**
     * The stems the AGENTS.md "Spelling" law bans in prose, matched only where
     * a word boundary could put them: a letter or digit before the stem means
     * it sits inside a longer identifier (`FlatDocumentNormaliser` is a shipped
     * class name and keeps its spelling), and code is stripped before the
     * match, so a method signature named `normalise()` is exempt the same way.
     */
    private const BRITISH_STEM = '/(?<![A-Za-z0-9_])[nf]ormalis|(?<![A-Za-z0-9_])[nf]inalis/i';

    public function testThePublishedDocsSurfaceCarriesNoBritishSpellingInProse(): void
    {
        $root = self::root();
        $files = self::publishedDocsSurface($root);
        // The empty-walk guard every cohort file carries: a roster that
        // iterates over nothing certifies perfect compliance for free.
        self::assertGreaterThan(30, \count($files), 'the published-surface walk found almost nothing — this arm is scanning an empty tree');

        $hits = self::britishProseHits($root, $files);

        self::assertSame(
            [],
            $hits,
            "British spellings in prose on the published docs surface — the AGENTS.md \"Spelling\" law is American English; identifiers keep their shipped spelling:\n"
            . \implode("\n", $hits),
        );
    }

    /**
     * The mutation proof: the arm must redden on a planted word, naming the
     * file and line. A guard that cannot go red launders the law as enforced
     * when it is not.
     */
    public function testTheArmRedsOnAPlantedProseWordAndNamesTheSeat(): void
    {
        $this->tmpDir = $this->makeTmpTree('britspelling-');
        @mkdir($this->tmpDir . '/docs/admin', 0o777, true);
        \file_put_contents(
            $this->tmpDir . '/docs/admin/planted.md',
            "# Title\n\nThe recorder finalises the cassette cleanly.\n",
        );

        self::assertSame(
            ['docs/admin/planted.md:3: The recorder finalises the cassette cleanly.'],
            self::britishProseHits($this->tmpDir, self::publishedDocsSurface($this->tmpDir)),
            'a planted British prose word must be reported as path:line: text, exactly once',
        );
    }

    /**
     * The exemption list is load-bearing in both directions: a verbatim
     * upstream file is never scanned even when it carries the banned stem,
     * and an identifier or code-span spelling inside a scanned file is not a
     * hit. Without this arm the real-tree test could only ever pass by
     * scrubbing the exemptions away.
     */
    public function testVerbatimFilesAndIdentifierSpellingsAreExempt(): void
    {
        $this->tmpDir = $this->makeTmpTree('britspelling-');
        @mkdir($this->tmpDir . '/docs/_data', 0o777, true);
        @mkdir($this->tmpDir . '/docs/old', 0o777, true);
        // Exempt by the documented verbatim-upstream rule.
        \file_put_contents($this->tmpDir . '/CODE_OF_CONDUCT.md', "We normalise all reports.\n");
        // Archive material, not the published surface.
        \file_put_contents($this->tmpDir . '/docs/old/report.md', "The client finalised the answer.\n");
        // Scanned file, but every stem occurrence is an identifier or code:
        // a bare shipped class name, an inline-code method reference, and a
        // fenced sample.
        \file_put_contents(
            $this->tmpDir . '/docs/_data/alpha.body.html',
            "<tr><td>FlatDocumentNormaliser</td><td>see <code>normalise()</code></td></tr>\n"
            . "<pre><code class=\"language-php\">\$x->normalise();</code></pre>\n",
        );
        \file_put_contents($this->tmpDir . '/README.md', "Rows use `URL normalisation`-free prose and the class FlatDocumentNormaliser.\n");

        self::assertSame(
            [],
            self::britishProseHits($this->tmpDir, self::publishedDocsSurface($this->tmpDir)),
            'the exemptions must hold: verbatim files, archive dirs, identifiers and code are not prose',
        );

        // And the same README row with the stem OUTSIDE code is a hit —
        // proof the arms above pass by exemption, not by a broken scanner.
        \file_put_contents($this->tmpDir . '/README.md', "The class URL normalisation is documented here.\n");
        self::assertSame(
            ['README.md:1: The class URL normalisation is documented here.'],
            self::britishProseHits($this->tmpDir, self::publishedDocsSurface($this->tmpDir)),
        );
    }

    /**
     * The hand-authored published docs surface: root prose markdown (minus
     * the verbatim-upstream exemptions), every markdown file under docs/
     * outside the archive and planning dirs, the `docs/_data` slug JSONs and
     * `*.body.html` bodies, and `.github` prose markdown. The GENERATED
     * surfaces (`docs/lib/*.html`, `docs/_data/*.api.html`, the `docs/*.html`
     * pages) are deliberately not walked: they render from the sources above,
     * and scanning them would double-report every seat and add a false one
     * for every src PHPDoc (whose prose is lib-suite territory).
     *
     * @return list<string> absolute paths, sorted
     */
    private static function publishedDocsSurface(string $root): array
    {
        $files = [];
        foreach (\glob($root . '/*.md') ?: [] as $path) {
            if (!\in_array(\basename($path), self::VERBATIM_EXEMPT, true)) {
                $files[] = $path;
            }
        }

        $walk = static function (string $dir) use ($root, &$files): void {
            if (!\is_dir($root . '/' . $dir)) {
                return;
            }
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($items as $item) {
                $path = $item->getPathname();
                if (!$item->isFile()) {
                    continue;
                }
                $rel = \substr($path, \strlen($root) + 1);
                if (self::isUnpublishedPath($rel)) {
                    continue;
                }
                $ext = \pathinfo($path, \PATHINFO_EXTENSION);
                if ($ext === 'md' || $ext === 'json') {
                    $files[] = $path;
                } elseif ($ext === 'html' && \str_starts_with($rel, 'docs/_data/') && \str_ends_with($rel, '.body.html')) {
                    $files[] = $path;
                }
            }
        };
        $walk('docs');
        $walk('.github');

        \sort($files);

        return $files;
    }

    /** Archive and planning material under docs/: history, not the published surface. */
    private static function isUnpublishedPath(string $rel): bool
    {
        foreach (self::UNPUBLISHED_DIRS as $dir) {
            if (\str_starts_with($rel, 'docs/' . $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $files
     *
     * @return list<string> one "relpath:line: text" per prose line carrying a banned stem
     */
    private static function britishProseHits(string $root, array $files): array
    {
        $hits = [];
        foreach ($files as $path) {
            $rel = \substr($path, \strlen($root) + 1);
            $prose = self::stripCode($path, (string) \file_get_contents($path));
            foreach (\preg_split('/\R/', $prose) ?: [] as $index => $line) {
                if (\preg_match(self::BRITISH_STEM, $line) === 1) {
                    $hits[] = $rel . ':' . ($index + 1) . ': ' . \trim($line);
                }
            }
        }

        return $hits;
    }

    /**
     * Replace code with blanks, keeping the line count so reported line
     * numbers still point at the real file. Markdown loses fenced blocks and
     * inline backtick spans; HTML/JSON prose loses `<code>` spans (per line —
     * a cross-line strip would swallow newlines and shift every later number)
     * and everything inside a `<pre>` block, where the quickstart samples
     * live.
     */
    private static function stripCode(string $path, string $content): string
    {
        $lines = \preg_split('/\R/', $content) ?: [];
        if (\pathinfo($path, \PATHINFO_EXTENSION) === 'md') {
            $inFence = false;
            foreach ($lines as $i => $line) {
                if (\preg_match('/^\s*(?:```|~~~)/', $line) === 1) {
                    $inFence = !$inFence;
                    $lines[$i] = '';

                    continue;
                }
                if ($inFence) {
                    $lines[$i] = '';

                    continue;
                }
                $lines[$i] = \preg_replace('/`[^`\n]*`/', ' ', $line) ?? $line;
            }

            return \implode("\n", $lines);
        }

        $inPre = false;
        foreach ($lines as $i => $line) {
            $lower = \strtolower($line);
            if ($inPre) {
                $lines[$i] = '';
                if (\str_contains($lower, '</pre>')) {
                    $inPre = false;
                }

                continue;
            }
            if (\str_contains($lower, '<pre')) {
                $inPre = !\str_contains($lower, '</pre>');
                $lines[$i] = '';

                continue;
            }
            $lines[$i] = \preg_replace('/<code\b[^>]*>.*?<\/code>/i', ' ', $line) ?? $line;
        }

        return \implode("\n", $lines);
    }
}
