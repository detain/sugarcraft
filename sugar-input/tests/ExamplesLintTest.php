<?php

declare(strict_types=1);

namespace SugarCraft\Input\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Lint door over examples/ (sugar-input-044): every shipped example must
 * survive `php -l`. Examples are the first thing a reader runs, yet a
 * syntax error there is invisible to the unit suite (nothing requires them)
 * and to php-cs-fixer (it only rewrites parseable files), so they need
 * their own gate.
 *
 * The roster is fail-closed: an empty or missing examples/ reddens too, so
 * deleting the gate's inputs cannot silently disable it.
 */
final class ExamplesLintTest extends TestCase
{
    private const EXAMPLES_DIR = __DIR__ . '/../examples';

    public function testExamplesRosterIsNotEmpty(): void
    {
        $this->assertDirectoryIsReadable(self::EXAMPLES_DIR, 'examples/ must exist for the lint door to have inputs');
        $this->assertNotEmpty(
            glob(self::EXAMPLES_DIR . '/*.php'),
            'examples/ holds no *.php — the lint door would pass vacuously',
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function exampleFileProvider(): array
    {
        $cases = [];
        foreach ((array) glob(self::EXAMPLES_DIR . '/*.php') as $file) {
            $cases[basename($file)] = [$file];
        }

        return $cases;
    }

    /**
     * @dataProvider exampleFileProvider
     */
    public function testEveryExamplePassesLint(string $file): void
    {
        $output = [];
        $exitCode = 0;
        // PHP_BINARY: lint with the same interpreter running the suite, so a
        // feature the CI PHP cannot parse reddens here and not only locally.
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);

        $this->assertSame(
            0,
            $exitCode,
            sprintf("%s failed `php -l` (exit %d):\n%s", $file, $exitCode, implode("\n", $output)),
        );
    }
}
