<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Support\HostProc;

/**
 * THE README HEADLINE FIGURE IS PINNED, AND THE PIN HAS TWO HALVES OF TWO
 * DIFFERENT KINDS — which is the decision this file exists to document (E669).
 *
 * `README.md` headlines the suite as "N tests / M assertions, F failures, S
 * skipped". Rounds 44-62 shipped that figure three times and every one of them
 * was stale on arrival — the last was behind the suite it was written against
 * the day it landed (the README itself confessed this and rested on "the
 * command above is the authority", which is true and still lets the figure
 * rot). This guard makes the two halves of the figure behave differently,
 * because deriving them costs wildly different amounts:
 *
 * TESTS — re-derivable LIVE in about three seconds. `phpunit --list-tests`
 * enumerates every collected test WITHOUT running any of it (the same
 * mechanism E634 measured with), and its line count is the number the README
 * spells. The child run is cheap, deterministic, and already precedented in
 * this tree ({@see \SugarCraft\Code\Tests\Support\RequirementDirectiveProvenanceTest}
 * launches a child phpunit with `timeout -s KILL` + `--log-junit` the same
 * way). So the tests figure is a HARD live pin: adding a test method without
 * updating the README reddens {@see testReadmeHeadlineTestsFigureMatchesTheLiveEnumeration}
 * on the next run of anything.
 *
 * ASSERTIONS — not re-derivable without the full ~8-minute run, and a guard
 * that re-runs the suite inside the suite is self-referential: the run it
 * would fail inside of is the run whose total it checks, it doubles CI cost
 * unboundedly (the child would want its own guard), and it cannot see its own
 * assertion count anyway. THAT is the rule-7 reason for the second shape: the
 * assertions figure is a MAINTAINED ARTIFACT —
 * `tests/Config/Support/suite-figure.json`, regenerated from a real run's
 * JUnit log by `tests/Config/Support/refresh-suite-figure.php` — and it is
 * kept honest by a LOUD STALENESS GUARD instead of a silent promise:
 * {@see testArtifactIsNotStaleAgainstTheLiveEnumeration} cross-checks the
 * artifact's tests figure against the same live enumeration. The moment a test
 * arrives without a regeneration, BOTH the README pin and the artifact pin go
 * red, and the documented remedy (a full run + the refresh script) re-derives
 * the assertions figure at the same time. The failure is never silent FOR THE
 * DIMENSION IT MEASURES — that is the whole design: staleness is converted
 * from a slow rot into a red test. THE SENTENCE USED TO STOP AT "never
 * silent", AND THE LIMIT IT HID: WHAT IT SAID: "The failure is never
 * silent." WHAT IS TRUE NOW: never-silent holds for the tests dimension,
 * which every arm re-derives live; the assertions figure is cross-checked
 * only AT A CONSTANT TEST COUNT, so a count-preserving test edit — a method's
 * body gaining or losing asserts — rots the assertions figure silently until
 * the next full-run refresh. The artifact's measured_at date discloses that
 * exposure window; it is a receipt, not a guard. Closing the window for real
 * would mean re-running the suite inside the suite, the self-reference the
 * design above refuses.
 *
 * VACUITY DISCIPLINE. Every arm fails loud rather than passing on absence:
 * the README pattern is asserted to match before it is compared (a reworded
 * headline is a failure, not a skip); the child run's exit status and a
 * 10,000-test floor are checked before its count is trusted, so a crashed or
 * partially-enumerated child cannot match a lowball README; and a missing or
 * malformed artifact is a failure. If the suite ever legitimately drops below
 * the floor, the floor itself is the thing that must be re-measured — loudly.
 *
 * @internal
 */
final class ReadmeSuiteFigureDriftTest extends TestCase
{
    /**
     * Wall-clock budget for the enumeration child. It takes ~3s here; the cap
     * is bound by {@see \SugarCraft\Code\Tests\Support\ChildWallClockBudgetTest}
     * to leave the parent's 60s defaultTimeLimit room to lose — this census
     * reddened 120 on the first full run, which is the guard working.
     */
    private const CHILD_WALL_CLOCK_BUDGET_SECONDS = 40;

    /**
     * Floor under which an enumeration result is treated as a crash, not a
     * measurement. MEASURED live at this commit via `phpunit --list-tests`
     * (see the artifact); this is not the suite total, it is a sanity floor.
     */
    private const LIVE_ENUMERATION_FLOOR = 10_000;

    private const ARTIFACT = __DIR__ . '/Support/suite-figure.json';

    /** One child run serves both arms. */
    private static ?int $liveTestCount = null;

    public function testReadmeHeadlineTestsFigureMatchesTheLiveEnumeration(): void
    {
        $headline = $this->parseReadmeHeadline();

        self::assertSame(
            self::liveTestCount(),
            $headline['tests'],
            'the README headline states a tests figure that the live `--list-tests` '
            . 'enumeration does not. Update the headline; the assertions figure in the same '
            . 'line is maintained through tests/Config/Support/suite-figure.json.',
        );
    }

    public function testReadmeHeadlineAgreesWithTheMaintainedArtifact(): void
    {
        $headline = $this->parseReadmeHeadline();
        $artifact = $this->readArtifact();

        self::assertSame(
            [$artifact['tests'], $artifact['assertions'], $artifact['failures'], $artifact['skipped']],
            [$headline['tests'], $headline['assertions'], $headline['failures'], $headline['skipped']],
            'the README headline and the maintained artifact have drifted apart — the headline '
            . 'was edited without the artifact (or the other way), which is exactly the pair '
            . 'this guard exists to keep welded. Regenerate both from one real run.',
        );
    }

    public function testArtifactIsNotStaleAgainstTheLiveEnumeration(): void
    {
        $artifact = $this->readArtifact();

        self::assertSame(
            self::liveTestCount(),
            $artifact['tests'],
            'the maintained artifact predates the current test set: it claims '
            . $artifact['tests'] . ' tests and the live enumeration collects '
            . self::liveTestCount() . '. Re-run the suite with --log-junit and '
            . '`php tests/Config/Support/refresh-suite-figure.php <junit.xml>` from '
            . 'candy-code/, then update the README headline from the same run. Until then '
            . 'the assertions figure in the artifact is by construction older than this '
            . 'message says, which is the rot the pair used to carry silently.',
        );
    }

    /**
     * The refresher's whole-suite gate is measured, so its refusals are
     * pinned. The gate used to be the sentence "a full run writes one
     * <testsuite>" plus a count===1 shape check — which refused nothing a
     * filtered run would trip, since a filtered run also writes exactly one
     * top-level <testsuite>. Each fixture below is shaped like the accident
     * its gate names, and neither refusal may touch the artifact.
     */
    public function testRefreshScriptRefusesLogsThatAreNotAGreenWholeRun(): void
    {
        $script = __DIR__ . '/Support/refresh-suite-figure.php';
        $artifactBefore = (string) sha1_file(self::ARTIFACT);

        $filteredLog = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="/fake/phpunit.xml" tests="3" assertions="7" errors="0" failures="0" skipped="0" time="0.01">
                <testsuite name="CandyCode" tests="3" assertions="7" errors="0" failures="0" skipped="0" time="0.01">
                  <testsuite name="Some\Filtered\DriftTest" tests="3" assertions="7" errors="0" failures="0" skipped="0" time="0.01">
                    <testcase name="a" class="c"/>
                    <testcase name="b" class="c"/>
                    <testcase name="c" class="c"/>
                  </testsuite>
                </testsuite>
              </testsuite>
            </testsuites>
            XML;

        $contradictingLog = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="/fake/phpunit.xml" tests="12000" assertions="1" errors="0" failures="0" skipped="0" time="0.01">
                <testcase name="a" class="c"/>
                <testcase name="b" class="c"/>
              </testsuite>
            </testsuites>
            XML;

        foreach ([
            'a filtered run' => [$filteredLog, 'below the suite floor'],
            'a log that contradicts itself' => [$contradictingLog, 'contradicts itself'],
        ] as $shape => [$fixture, $needle]) {
            // tempnam() creates the base; the '.xml' path is a second file.
            // Both are unlinked below or every loop iteration leaks a stub.
            $base = tempnam(sys_get_temp_dir(), 'suite-figure-');
            $path = $base . '.xml';
            file_put_contents($path, $fixture);

            $output = [];
            $status = 0;
            exec(\sprintf(
                '%s %s %s 2>&1',
                \escapeshellarg(\PHP_BINARY),
                \escapeshellarg($script),
                \escapeshellarg($path),
            ), $output, $status);
            unlink($path);
            unlink($base);

            self::assertSame(2, $status, "the refuser accepted {$shape} with exit {$status}");
            self::assertStringContainsString(
                $needle,
                implode("\n", $output),
                "the refusal of {$shape} did not name the gate that fired",
            );
        }

        self::assertSame(
            $artifactBefore,
            (string) sha1_file(self::ARTIFACT),
            'a refusal must never write the artifact — the maintained figures changed under a refused log',
        );
    }

    /**
     * The artifact and the README pin CI's counts. On a host where
     * SuiteRootRunRefusalTest's two TMPDIR=/ child arms skip, the regenerator
     * used to write the host's counts and drop `host_adjustment`, so following
     * the documented remedy reddened the README pair until someone restored
     * the fold by hand. The fold now comes from the log, and its per-arm
     * assertion counts are pinned against the method bodies here.
     */
    public function testRefreshScriptPinsCiShapeForHostGatedSkips(): void
    {
        $arms = [
            'testAChildBootstrapWithTmpdirRootRefusesTheLaunch' => 4,
            'testAChildBootstrapWithTheHatchStillRefusesTheTempRoot' => 3,
        ];

        foreach ($arms as $method => $count) {
            $reflection = new \ReflectionMethod(\SugarCraft\Code\Tests\SuiteRootRunRefusalTest::class, $method);
            $lines = \array_slice(
                (array) file((string) $reflection->getFileName()),
                $reflection->getStartLine() - 1,
                $reflection->getEndLine() - $reflection->getStartLine() + 1,
            );

            self::assertSame(
                $count,
                preg_match_all('/self::assert\w+\(/', implode('', $lines)),
                "SuiteRootRunRefusalTest::{$method} changed its assertion count — update CI_SHAPE_HOST_SKIPS in refresh-suite-figure.php to match",
            );
        }

        $hostShaped = $this->runRefresher(self::junitFixture(true));
        self::assertSame(
            [10_000, 20_007, 0, 1],
            [$hostShaped['tests'], $hostShaped['assertions'], $hostShaped['failures'], $hostShaped['skipped']],
            'a log where the two host-gated arms skipped must be written in CI shape: skipped 3 - 2, assertions 20,000 + 7',
        );
        self::assertIsString($hostShaped['host_adjustment'] ?? null, 'a folded figure must say so in host_adjustment');
        self::assertStringContainsString('3 skipped, 20,000 assertions', $hostShaped['host_adjustment']);

        $ciShaped = $this->runRefresher(self::junitFixture(false));
        self::assertSame(
            [10_000, 20_000, 0, 1],
            [$ciShaped['tests'], $ciShaped['assertions'], $ciShaped['failures'], $ciShaped['skipped']],
            'a log where the arms ran is already CI shape and must be written verbatim',
        );
        self::assertArrayNotHasKey('host_adjustment', $ciShaped);
    }

    /**
     * A green, floor-clearing log of 10,000 testcases with one ordinary skip.
     * With $armsSkipped the two TMPDIR=/ arms are among the testcases, skipped
     * with zero assertions; without it they ran and carry their 4 + 3.
     */
    private static function junitFixture(bool $armsSkipped): string
    {
        $class = 'SugarCraft\Code\Tests\SuiteRootRunRefusalTest';
        $cases = [
            '<testcase name="testAChildBootstrapWithTmpdirRootRefusesTheLaunch" class="' . $class . '" assertions="'
                . ($armsSkipped ? '0"><skipped/></testcase>' : '4"/>'),
            '<testcase name="testAChildBootstrapWithTheHatchStillRefusesTheTempRoot" class="' . $class . '" assertions="'
                . ($armsSkipped ? '0"><skipped/></testcase>' : '3"/>'),
            '<testcase name="other" class="Some\Skipping\Test" assertions="0"><skipped/></testcase>',
        ];

        for ($i = \count($cases); $i < 10_000; $i++) {
            $cases[] = '<testcase name="t' . $i . '" class="Some\Filler\Test" assertions="2"/>';
        }

        $assertions = 20_000;
        $skipped = $armsSkipped ? 3 : 1;

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<testsuites>\n"
            . '<testsuite name="" tests="10000" assertions="' . $assertions . '" errors="0" failures="0" skipped="' . $skipped . '" time="1">' . "\n"
            . implode("\n", $cases) . "\n</testsuite>\n</testsuites>\n";
    }

    /** @return array<string, mixed> */
    private function runRefresher(string $fixture): array
    {
        $script = __DIR__ . '/Support/refresh-suite-figure.php';
        $artifactBefore = (string) sha1_file(self::ARTIFACT);

        // tempnam() creates the base; the '.xml' and '.json' paths are two more
        // files, and all three are unlinked below.
        $base = tempnam(sys_get_temp_dir(), 'suite-figure-');
        $log = $base . '.xml';
        $out = $base . '.json';
        file_put_contents($log, $fixture);

        $output = [];
        $status = 0;
        exec(\sprintf(
            '%s %s %s %s 2>&1',
            \escapeshellarg(\PHP_BINARY),
            \escapeshellarg($script),
            \escapeshellarg($log),
            \escapeshellarg($out),
        ), $output, $status);

        $written = is_file($out) ? (string) file_get_contents($out) : '';
        @unlink($log);
        @unlink($out);
        unlink($base);

        self::assertSame(0, $status, 'the refresher refused a green whole-run fixture: ' . implode("\n", $output));
        self::assertSame(
            $artifactBefore,
            (string) sha1_file(self::ARTIFACT),
            'an explicit output path must leave the committed artifact untouched',
        );

        return json_decode($written, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The headline is one exact sentence; a rewording must update this pattern
     * deliberately rather than un-pin the figure by accident.
     *
     * @return array{tests: int, assertions: int, failures: int, skipped: int}
     */
    private function parseReadmeHeadline(): array
    {
        $readme = (string) file_get_contents(\dirname(__DIR__, 2) . '/README.md');

        $matched = preg_match(
            '/\*\*([\d,]+) tests \/ ([\d,]+) assertions, ([\d,]+) failures, ([\d,]+) skipped\*\*/',
            $readme,
            $m,
        );

        self::assertSame(
            1,
            $matched,
            'README.md no longer carries the pinned headline sentence patterned below. '
            . 'The figure may be reworded, but it may not silently '
            . 'escape the pin — re-point this test at the new spelling.',
        );

        return [
            'tests' => (int) str_replace(',', '', $m[1]),
            'assertions' => (int) str_replace(',', '', $m[2]),
            'failures' => (int) str_replace(',', '', $m[3]),
            'skipped' => (int) str_replace(',', '', $m[4]),
        ];
    }

    /** @return array{tests: int, assertions: int, failures: int, skipped: int, measured_at: string, php: string, command: string} */
    private function readArtifact(): array
    {
        self::assertFileExists(self::ARTIFACT, 'the maintained suite-figure artifact is missing');

        $decoded = json_decode((string) file_get_contents(self::ARTIFACT), true, 512, JSON_THROW_ON_ERROR);

        foreach (['tests', 'assertions', 'failures', 'skipped'] as $key) {
            self::assertIsInt($decoded[$key] ?? null, "artifact key {$key} is missing or not an int");
        }

        self::assertIsString($decoded['measured_at'] ?? null);
        self::assertIsString($decoded['command'] ?? null);

        return $decoded;
    }

    private static function liveTestCount(): int
    {
        if (self::$liveTestCount !== null) {
            return self::$liveTestCount;
        }

        $root = \dirname(__DIR__, 2);
        $status = 0;
        $output = [];

        exec(HostProc::sh(\sprintf(
            'cd %s && timeout -s KILL %d %s %s --list-tests -c %s 2>/dev/null',
            \escapeshellarg($root),
            self::CHILD_WALL_CLOCK_BUDGET_SECONDS,
            \escapeshellarg(\PHP_BINARY),
            \escapeshellarg($root . '/vendor/bin/phpunit'),
            \escapeshellarg($root . '/phpunit.xml'),
        )), $output, $status);

        self::assertSame(0, $status, 'the `--list-tests` child exited ' . $status
            . ' — the live enumeration half of this guard read nothing at all');

        $count = 0;
        foreach ($output as $line) {
            if (str_starts_with($line, ' - ')) {
                ++$count;
            }
        }

        self::assertGreaterThan(
            self::LIVE_ENUMERATION_FLOOR,
            $count,
            'the live enumeration collected only ' . $count . ' tests, below the sanity floor — '
            . 'treat as a crashed/partial run, not a figure. If the suite really shrank below '
            . self::LIVE_ENUMERATION_FLOOR . ', this floor is the stale claim to re-measure.',
        );

        return self::$liveTestCount = $count;
    }
}
