<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;

/**
 * candy-minesweeper-004: the "Run it" section once advertised `composer
 * global require` followed by a bare `candy-minesweeper` — a promise no
 * shipped install mode keeps. None of the real forms (checkout `./bin/`,
 * consumer `./vendor/bin/`, phar via `php`) puts that bare name on PATH.
 *
 * This guard pins the four shipped forms and censuses both advertised
 * surfaces so a bare-name line can never come back: every fenced command
 * in README.md, and every code block in the public site body
 * (docs/_data/candy-minesweeper.body.html). A leading `composer`, `wget`,
 * `php`, `sha256sum` or path prefix is a real form; a bare program token
 * as the first word is not.
 *
 * The site body file lives at repository root, outside a standalone
 * split-repo checkout of this lib — its absence degrades to a skip, never
 * a false failure (candy-sql SiteBodyTruthTest pattern).
 */
final class ReadmeInvocationTruthTest extends TestCase
{
    /** Phrases the retired global-install promise used — they must stay gone. */
    private const FORBIDDEN_PHRASES = [
        'play from anywhere',
        'composer global require',
    ];

    /** Command prefixes that DO ship: each maps to a real install mode. */
    private const ADVERTISED_FORMS = [
        './bin/candy-minesweeper',
        './vendor/bin/candy-minesweeper',
        'php candy-minesweeper.phar',
    ];

    private function readme(): string
    {
        return (string) file_get_contents(__DIR__ . '/../README.md');
    }

    private function body(): ?string
    {
        $path = __DIR__ . '/../../docs/_data/candy-minesweeper.body.html';
        if (!is_file($path)) {
            return null; // standalone split-repo checkout — no site tree here
        }

        return (string) file_get_contents($path);
    }

    private function isBareInvocation(string $line): bool
    {
        return preg_match('/^candy-minesweeper(\s|$|#)/', ltrim($line)) === 1;
    }

    /**
     * @return list<string> one entry per offending command line, labeled
     *                      with its position so a failure names the fix.
     */
    private function bareInvocationsInReadme(string $text): array
    {
        $violations = [];
        $inside = false;
        $number = 0;
        foreach (explode("\n", $text) as $line) {
            ++$number;
            if (preg_match('/^\s*```/', $line) === 1) {
                $inside = !$inside;
                continue;
            }
            if ($inside && $this->isBareInvocation($line)) {
                $violations[] = 'README line ' . $number . ': ' . trim($line);
            }
        }

        return $violations;
    }

    /**
     * @return list<string> one entry per offending line inside any <pre><code>
     *                      block of the site body.
     */
    private function bareInvocationsInBody(string $text): array
    {
        $violations = [];
        if (preg_match_all('#<pre[^>]*><code[^>]*>(.*?)</code></pre>#s', $text, $blocks) > 0) {
            $number = 0;
            foreach ($blocks[1] as $block) {
                foreach (explode("\n", html_entity_decode($block, ENT_QUOTES)) as $line) {
                    ++$number;
                    if ($this->isBareInvocation($line)) {
                        $violations[] = 'site-body code line ' . $number . ': ' . trim($line);
                    }
                }
            }
        }

        return $violations;
    }

    public function testReadmeAdvertisesOnlyFormsThatShip(): void
    {
        $this->assertSame(
            [],
            $this->bareInvocationsInReadme($this->readme()),
            'README fenced a bare-name invocation: no shipped install puts `candy-minesweeper` on PATH under that name'
        );
    }

    public function testSiteBodyAdvertisesOnlyFormsThatShip(): void
    {
        $body = $this->body();
        if ($body === null) {
            $this->markTestSkipped('repository docs/_data tree not present');
        }

        $this->assertSame(
            [],
            $this->bareInvocationsInBody($body),
            'site body fenced a bare-name invocation — mirror the README forms instead'
        );
    }

    public function testTheGlobalInstallPromiseIsGone(): void
    {
        foreach (self::FORBIDDEN_PHRASES as $phrase) {
            $this->assertStringNotContainsString(
                $phrase,
                $this->readme(),
                "retired global-install promise reappeared in README: {$phrase}"
            );
        }

        $body = $this->body();
        if ($body === null) {
            return; // standalone split-repo checkout — the README leg above governs
        }

        foreach (self::FORBIDDEN_PHRASES as $phrase) {
            $this->assertStringNotContainsString(
                $phrase,
                $body,
                "retired global-install promise reappeared in the site body: {$phrase}"
            );
        }
    }

    public function testEveryShippedFormIsAdvertised(): void
    {
        foreach (self::ADVERTISED_FORMS as $form) {
            $this->assertStringContainsString(
                $form,
                $this->readme(),
                "a shipped invocation form dropped out of the README: {$form}"
            );
        }
    }

    public function testTheAdvertisedCommandPathsResolveOnDisk(): void
    {
        $libRoot = \dirname(__DIR__);

        // The checkout form ./bin/candy-minesweeper and the consumer form
        // ./vendor/bin/candy-minesweeper both derive from this bin entry;
        // the phar form wraps the same program.
        $this->assertFileExists($libRoot . '/bin/candy-minesweeper');

        $manifest = json_decode((string) file_get_contents($libRoot . '/composer.json'), true);
        $this->assertIsArray($manifest);
        $this->assertSame(['bin/candy-minesweeper'], $manifest['bin']);

        // The README's example line promises both runnable examples.
        $this->assertFileExists($libRoot . '/examples/play.php');
        $this->assertFileExists($libRoot . '/examples/headless.php');
    }
}
