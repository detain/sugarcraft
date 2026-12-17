<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;

/**
 * Example-hygiene guard (SC-MM05, sugar-charts-016/-041).
 *
 * The four locked examples are the de-facto copy-paste template, so two
 * properties are pinned at the process boundary rather than in-process:
 *  - every output line fits the 80-cell terminal budget at COLUMNS=80,
 *    in the default environment AND under NO_COLOR=1 (the finding's
 *    "scanner pin" — the 86-cell dashboard bar row and the 105-cell
 *    picture hex annotation are exactly what used to escape);
 *  - NO_COLOR=1 comes back SGR-free, headers included: the raw
 *    `echo "\x1b[36m…"` section headers ignored the documented ladder,
 *    so the emitted stream carried colour the environment refused.
 *
 * Scope is the four examples SC-MM05 locks; the other eight scripts are
 * untouched here (dashboard-complex keeps its wide-grid render, which is
 * a separate finding's business).
 */
final class ExampleHygieneTest extends TestCase
{
    /** Column budget the finding measures against (its COLUMNS=80 probe). */
    private const WIDTH_BUDGET_CELLS = 80;

    /** @var list<string> the examples this step locks */
    private const EXAMPLES = ['bar', 'scatter', 'picture', 'dashboard-charts'];

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function provideLockedExamples(): iterable
    {
        foreach (self::EXAMPLES as $slug) {
            yield $slug => [$slug];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideLockedExamples')]
    public function testOutputFitsTheCellBudgetByDefault(string $slug): void
    {
        $stdout = $this->runExample($slug, ['COLUMNS' => '80', 'NO_COLOR' => null, 'CLICOLOR' => null, 'CLICOLOR_FORCE' => null, 'FORCE_COLOR' => null]);
        $this->assertWidestLineWithinBudget($slug, $stdout, 'default');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideLockedExamples')]
    public function testOutputFitsTheCellBudgetUnderNoColor(string $slug): void
    {
        $stdout = $this->runExample($slug, ['COLUMNS' => '80', 'NO_COLOR' => '1']);
        $this->assertWidestLineWithinBudget($slug, $stdout, 'NO_COLOR=1');
    }

    /**
     * The finding's exact acceptance: NO_COLOR=1 emits no raw `ESC[36m`
     * header in any of the four locked examples.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideLockedExamples')]
    public function testNoColorEmitsNoRawCyanHeader(string $slug): void
    {
        $stdout = $this->runExample($slug, ['COLUMNS' => '80', 'NO_COLOR' => '1']);
        $this->assertStringNotContainsString(
            "\x1b[36m",
            $stdout,
            "{$slug}: raw cyan header escape survived NO_COLOR=1"
        );
    }

    /**
     * The stronger arm for the three examples whose headers this step
     * routed through the ladder: NO_COLOR=1 comes back wholly SGR-free —
     * the headers AND the chart bodies (the README's "every text
     * renderer's view() comes back SGR-free" promise). dashboard-charts
     * is excluded here: its Plot-family renderers emit SGR under
     * NO_COLOR=1 too, but that lives in src/Plot/ and is outside this
     * step's examples/ lock.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideLadderExamples')]
    public function testNoColorEmitsNoSgr(string $slug): void
    {
        $stdout = $this->runExample($slug, ['COLUMNS' => '80', 'NO_COLOR' => '1']);
        $this->assertDoesNotMatchRegularExpression(
            "/\x1b\[[0-9;]*m/",
            $stdout,
            "{$slug}: NO_COLOR=1 output still carries SGR"
        );
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function provideLadderExamples(): iterable
    {
        foreach (['bar', 'scatter', 'picture'] as $slug) {
            yield $slug => [$slug];
        }
    }

    /**
     * Sanity arm for the NO_COLOR tests above: the default run must
     * actually carry colour, or "zero SGR under NO_COLOR" proves nothing.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideLockedExamples')]
    public function testDefaultRunCarriesColorSoTheSuppressionArmIsNotVacuous(string $slug): void
    {
        $stdout = $this->runExample($slug, ['COLUMNS' => '80', 'NO_COLOR' => null, 'CLICOLOR' => null, 'CLICOLOR_FORCE' => null, 'FORCE_COLOR' => null]);
        $this->assertMatchesRegularExpression(
            "/\x1b\[[0-9;]*m/",
            $stdout,
            "{$slug}: default run carries no SGR — the NO_COLOR arms would pass vacuously"
        );
    }

    /**
     * Run one example in a child php with the given env overrides (null
     * unsets), stdin from /dev/null, and return its captured stdout.
     *
     * @param array<string,string|null> $env
     */
    private function runExample(string $slug, array $env): string
    {
        $script = dirname(__DIR__) . '/examples/' . $slug . '.php';
        $this->assertFileExists($script);

        $saved = [];
        foreach ($env as $var => $value) {
            $saved[$var] = getenv($var);
            if ($value === null) {
                putenv($var);
            } else {
                putenv($var . '=' . $value);
            }
        }

        $outFile = tempnam(sys_get_temp_dir(), 'sc-hygiene-');
        $this->assertIsString($outFile);
        try {
            $command = escapeshellarg(PHP_BINARY)
                . ' -d max_execution_time=15'
                . ' ' . escapeshellarg($script)
                . ' </dev/null >' . escapeshellarg($outFile) . ' 2>/dev/null';
            exec($command, $ignored, $status);
            $this->assertSame(0, $status, "examples/{$slug}.php exited {$status}");
            return (string) file_get_contents($outFile);
        } finally {
            @unlink($outFile);
            foreach ($saved as $var => $value) {
                if ($value === false) {
                    putenv($var);
                } else {
                    putenv($var . '=' . $value);
                }
            }
        }
    }

    private function assertWidestLineWithinBudget(string $slug, string $stdout, string $mode): void
    {
        $this->assertNotSame('', $stdout, "examples/{$slug}.php produced no output ({$mode})");
        $worst  = 0;
        $worstLn = 0;
        foreach (explode("\n", $stdout) as $index => $line) {
            $cells = Width::string($line);
            if ($cells > $worst) {
                $worst   = $cells;
                $worstLn = $index + 1;
            }
        }
        $this->assertLessThanOrEqual(
            self::WIDTH_BUDGET_CELLS,
            $worst,
            sprintf('examples/%s.php line %d is %d cells wide under %s (budget %d)', $slug, $worstLn, $worst, $mode, self::WIDTH_BUDGET_CELLS)
        );
    }
}
