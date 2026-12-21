<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Cite-form + port/original boundary pins (st-S03, findings sugar-style-015/036).
 *
 * WHY THE FORM MATTERS. A `Mirrors` line is the only machine-checkable claim
 * that a piece of this package is a port rather than an invention. A
 * shorthand `Mirrors lipgloss ...` loses the owner, so a reader cannot
 * resolve it to a repository, and a file with no cite at all is
 * indistinguishable from a file nobody ever claimed. Both shapes let an
 * un-cited port read as original work, which is what this package's
 * truth-claim discipline exists to prevent.
 *
 * WHAT IS PINNED, as measurements and not as feelings:
 *
 *   1. no shorthand `Mirrors lipgloss` cite survives anywhere under src/;
 *   2. every cite sentence that names lipgloss carries the `charmbracelet/`
 *      owner prefix, so the upstream stays resolvable;
 *   3. every file under src/ declares which side of the boundary it is on:
 *      either a cite into one of {@see UPSTREAMS} or the
 *      {@see ORIGINAL_MARKER} sentence. The count of files carrying neither
 *      must stay zero;
 *   4. no cite sentence opens with a lowercase verb, which reads as prose
 *      rather than as a claim.
 *
 * {@see UPSTREAMS} is a roster, not a discovery: citing a genuinely new
 * upstream has to be added here on purpose, which is the same deliberate act
 * the cite itself is.
 */
final class MirrorCiteFormTest extends TestCase
{
    /** The marker a file carries when it is SugarCraft work, quoted verbatim. */
    private const ORIGINAL_MARKER = 'Original — no upstream counterpart';

    /** Owner-prefixed upstreams this package is allowed to cite. */
    private const UPSTREAMS = [
        'charmbracelet/',
        'ratatui',
        'termui',
        'Textualize/',
        'btop',
        'muesli/',
    ];

    /**
     * Every src file with its comment leaders and whitespace flattened away,
     * so a cite wrapped across three docblock lines is still one sentence.
     *
     * @return array<string, string> src-relative path => flattened text
     */
    private static function flattenedSources(): array
    {
        $root = dirname(__DIR__) . '/src';
        $files = [];
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($walk as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            $text = preg_replace('/^\s*\*+\s*/m', ' ', $text) ?? $text;
            $text = preg_replace('/^\s*\/\/+\s*/m', ' ', $text) ?? $text;

            $files[substr($file->getPathname(), strlen($root) + 1)]
                = preg_replace('/\s+/u', ' ', $text) ?? $text;
        }
        ksort($files);

        return $files;
    }

    /** @return list<string> every upstream this test will accept after the verb */
    private static function upstreamAlternation(): string
    {
        return implode('|', array_map(
            static fn (string $upstream): string => preg_quote($upstream, '/'),
            self::UPSTREAMS,
        ));
    }

    public function testNoShorthandLipglossCiteSurvives(): void
    {
        foreach (self::flattenedSources() as $path => $text) {
            self::assertStringNotContainsString(
                'Mirrors lipgloss',
                $text,
                $path . ' still cites lipgloss without the charmbracelet/ owner prefix',
            );
        }
    }

    public function testEveryLipglossCiteCarriesTheOwnerPrefix(): void
    {
        foreach (self::flattenedSources() as $path => $text) {
            // One cite sentence runs from the verb to the next full stop.
            preg_match_all('/Mirrors?\s+[^.]*/u', $text, $cites);
            foreach ($cites[0] as $cite) {
                if (!str_contains($cite, 'lipgloss')) {
                    continue;
                }
                self::assertStringContainsString(
                    'charmbracelet/lipgloss',
                    $cite,
                    $path . ' cites a lipgloss symbol no reader can resolve: ' . $cite,
                );
            }
        }
    }

    public function testEverySourceFileDeclaresPortOrOriginal(): void
    {
        $undeclared = [];
        foreach (self::flattenedSources() as $path => $text) {
            if (str_contains($text, self::ORIGINAL_MARKER)) {
                continue;
            }
            $cited = preg_match(
                '/\bMirrors?\s+(?:the\s+|upstream\s+)?(' . self::upstreamAlternation() . ')/u',
                $text,
            ) === 1;
            if (!$cited) {
                $undeclared[] = $path;
            }
        }

        self::assertSame(
            [],
            $undeclared,
            'src files carrying neither an upstream cite nor the port/original marker: '
                . implode(', ', $undeclared),
        );
    }

    public function testNoCiteSentenceOpensWithALowercaseVerb(): void
    {
        foreach (self::flattenedSources() as $path => $text) {
            self::assertSame(
                0,
                preg_match_all(
                    '/\bmirrors?\s+(?:the\s+)?(?:' . self::upstreamAlternation() . ')/',
                    $text,
                ),
                $path . ' opens a cite with a lowercase verb, which reads as prose and not as a claim',
            );
        }
    }
}
