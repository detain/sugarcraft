<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components;

use PHPUnit\Framework\TestCase;

/**
 * Dated guard for finding sugar-dashboard-140 (S56 / D21, dated 2026-12-23).
 *
 * The presentation suite (tests/Components/{Feedback,Card,System,Media}) used
 * to pin PRIVATE state through reflection — reading the frames array, the
 * spin interval, the color, the message, the leading/margins, the visible-line
 * and progress-bar widths — so a private-helper rename reddened the suite with
 * zero behavior change. Those probes now ride the public seams (frameAt(),
 * render() bytes, innerSize()), and this guard freezes what is left.
 *
 * The residue below is the set of probes that genuinely have NO public seam:
 *   - Feedback/SpinnerTest, Feedback/LoadingTextTest: the setSize allocation
 *     (private $width/$height) is never read back by render()/innerSize() for
 *     these two components, so a wither that dropped it is unobservable through
 *     any public method — yet the allocation-carry law (finding 079 / D-84) is
 *     a contract worth pinning.
 *   - System/TerminalTest: private $currentWorkingDir has no public setter (the
 *     distinctive cwd can only be injected by reflection), and the reader must
 *     stay neutral to the withers that legitimately change prompt().
 *   - Card/HighlightTest: the word-rule cache identity and the pattern-build
 *     counter are internal performance instrumentation with no public accessor.
 *
 * Adding a probe, or changing a count, reddens this guard. The fix is to convert
 * the new probe to a public behavior pin — not to widen the allowlist.
 */
final class PresentReflectionAllowlistTest extends TestCase
{
    /**
     * file (relative to tests/Components) => number of private-state probe lines.
     */
    private const ALLOWLIST = [
        'Card/HighlightTest.php' => 6,
        'Feedback/LoadingTextTest.php' => 1,
        'Feedback/SpinnerTest.php' => 3,
        'System/TerminalTest.php' => 4,
    ];

    /**
     * Signatures that read or write private/static state, or invoke a private
     * method. Bare ReflectionClass introspection (getName/getFileName/
     * getParameters/getConstants) is NOT listed: it reads the public shape of a
     * type, not its private state.
     */
    private const PROBE_PATTERN = '/('
        . 'ReflectionProperty'
        . '|->getValue\s*\('
        . '|->setValue\s*\('
        . '|->getProperty\s*\('
        . '|getStaticPropertyValue\s*\('
        . '|setStaticPropertyValue\s*\('
        . '|setAccessible\s*\('
        . '|->invoke\s*\('
        . '|->invokeArgs\s*\('
        . ')/';

    public function testPresentSuiteReflectionResidueMatchesAllowlist(): void
    {
        $base = __DIR__;
        $found = [];

        foreach (['Feedback', 'Card', 'System', 'Media'] as $dir) {
            foreach (glob($base . '/' . $dir . '/*Test.php') ?: [] as $file) {
                $count = 0;
                foreach (file($file) ?: [] as $line) {
                    if (preg_match(self::PROBE_PATTERN, $line)) {
                        $count++;
                    }
                }
                if ($count > 0) {
                    $found[substr($file, strlen($base) + 1)] = $count;
                }
            }
        }

        ksort($found);

        $this->assertSame(
            self::ALLOWLIST,
            $found,
            'Unallowlisted reflection probe (or a changed count) in the present '
            . 'suite. Convert it to a public behavior pin (frameAt()/render() '
            . 'bytes/innerSize()); do not widen the allowlist.'
        );
    }

    public function testConvertedPresentFilesCarryNoPrivateStateProbes(): void
    {
        // S56/D21 landed these conversions; a regression that reintroduces a
        // private-state probe in any of them must fail loudly here too.
        $base = __DIR__;
        $converted = [
            'Card/ParagraphTest.php',
            'System/LogViewerTest.php',
            'System/ProgressListTest.php',
        ];

        foreach ($converted as $rel) {
            $hits = 0;
            foreach (file($base . '/' . $rel) ?: [] as $line) {
                if (preg_match(self::PROBE_PATTERN, $line)) {
                    $hits++;
                }
            }
            $this->assertSame(0, $hits, "{$rel} must not read private state via reflection");
        }
    }
}
