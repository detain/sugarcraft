<?php

declare(strict_types=1);

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\TestCase;

/**
 * The guard for `scripts/paratest-lpt-config.php`, the scheduler that turns a
 * durations table into the longest-first `<file>` list `paratest.sh` feeds
 * ParaTest — the list that IS the schedule, because ParaTest 7.4.x dispatches
 * `<file>` entries in order and sorts only `<directory>` entries
 * alphabetically.
 *
 * WHY THIS ARM EXISTED AT ALL. Before this file the script's comparator, its
 * unknown-first rule, and its machine-readable `lpt:` summary had zero
 * behavioral coverage anywhere: an inverted comparator key would land green
 * while silently destroying shard tuning — CI still passes, just slower, and
 * the slowness gets blamed on the suite, not on the commit that changed the
 * ordering. The ScriptsShellHygieneTest roster row for paratest.sh used to
 * imply a guard that only drove paratest-conservation.php; this file is the
 * missing pin, byte-exact in the MakeShardsTest idiom.
 *
 * THE FIXTURE IS A FAKE LIB IN A THROWAWAY TREE, and it selects its files
 * through `<file>` entries only, never `<directory>`: the directory branch
 * runs SebastianBergmann\FileIterator, which exists only inside a real lib
 * vendor, and the tools-guards job runs these files with a phpunit PHAR and
 * no vendor at all. The comparator, the unknown-first partition and the
 * summary math sit BELOW that branch — the fixture exercises them through
 * `<file>` entries exactly as CI exercises them through a lib's real
 * directories.
 *
 * THE DURATIONS SPELLINGS ARE THE POINT OF THE FIRST CASES: the tool header
 * promises a junit "recorded in another checkout of the repo still applies",
 * so repo-root TSV rows, lib-relative rows and absolute foreign-checkout
 * rows must all land on the same lib-relative key. A miss on any spelling
 * shows up as a wrong order or a wrong `unknown=` figure, both asserted.
 *
 * @internal
 */
final class ParatestLptConfigTest extends TestCase
{
    use TmpTree;

    protected function setUp(): void
    {
        $this->tmpDir = $this->makeTmpTree('paratest_lpt_');
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            $this->removeDir($this->tmpDir);
        }
    }

    public function testTheComparatorOrdersKnownFilesLongestFirstAcrossEveryPathSpelling(): void
    {
        $lib = $this->makeLib();
        $slug = \basename($lib);
        $tsv = $this->tmpDir . '/durations.tsv';
        \file_put_contents($tsv, "path\tseconds\n"
            . "{$slug}/tests/BetaTest.php\t3.0\n"
            . "tests/Sub/GammaTest.php\t2.0\n"
            . "/home/other/clone/{$slug}/tests/AlphaTest.php\t1.0\n");

        $out = $this->tmpDir . '/phpunit-lpt.xml';
        $run = $this->drive([$lib, $tsv, $out]);
        $this->assertSame(0, $run['exit'], 'stderr: ' . $run['stderr']);

        $this->assertSame(
            ['tests/DeltaTest.php', 'tests/BetaTest.php', 'tests/Sub/GammaTest.php', 'tests/AlphaTest.php'],
            $this->fileOrder($out, $lib),
            'unknown file first, then descending duration — each durations row above arrives in a '
            . 'different spelling and all three must land on the same lib-relative key; an inverted '
            . 'comparator key reverses the known block',
        );
        $this->assertStringEndsWith(
            "lpt: files=4 unknown=1 total=6.0 longest=3.0 suggested-k=3",
            $run['stderr'],
            'the last stderr line is the machine contract paratest.sh sed-extracts suggested-k from',
        );
        $this->assertStringContainsString("lpt: longest file tests/BetaTest.php (3.0s)", $run['stderr']);
        $this->assertStringNotContainsString('WARNING', $run['stderr'], 'one unknown of four must not warn');
    }

    public function testEqualDurationsBreakByAscendingPath(): void
    {
        $lib = $this->makeLib();
        $tsv = $this->tmpDir . '/ties.tsv';
        \file_put_contents($tsv, "tests/BetaTest.php\t2.0\ntests/AlphaTest.php\t2.0\ntests/Sub/GammaTest.php\t2.0\n");

        $out = $this->tmpDir . '/phpunit-lpt.xml';
        $run = $this->drive([$lib, $tsv, $out]);
        $this->assertSame(0, $run['exit'], 'stderr: ' . $run['stderr']);

        $this->assertSame(
            ['tests/DeltaTest.php', 'tests/AlphaTest.php', 'tests/BetaTest.php', 'tests/Sub/GammaTest.php'],
            $this->fileOrder($out, $lib),
            'the comparator tie-break is strcmp ascending; drop it and the order of equal-duration '
            . 'files becomes usort-stable-at-that-moment, not pinned',
        );
        $this->assertStringEndsWith("lpt: files=4 unknown=1 total=6.0 longest=2.0 suggested-k=4", $run['stderr']);
    }

    public function testTheJunitPathSumsTestcaseTimesPerFileAndWarnsOnMostlyUnknown(): void
    {
        $lib = $this->makeLib();
        $slug = \basename($lib);
        $xml = $this->tmpDir . '/junit.xml';
        \file_put_contents($xml, <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="s" tests="3">
                <testcase class="A" name="t1" file="/home/other/clone/{$slug}/tests/AlphaTest.php" time="1.5"/>
                <testcase class="A" name="t2" file="/home/other/clone/{$slug}/tests/AlphaTest.php" time="0.0"/>
                <testcase class="A" name="t3" file="/home/other/clone/{$slug}/tests/AlphaTest.php" time="1.0"/>
              </testsuite>
            </testsuites>

            XML);

        $out = $this->tmpDir . '/phpunit-lpt.xml';
        $run = $this->drive([$lib, $xml, $out]);
        $this->assertSame(0, $run['exit'], 'stderr: ' . $run['stderr']);

        $this->assertSame(
            ['tests/BetaTest.php', 'tests/Sub/GammaTest.php', 'tests/DeltaTest.php', 'tests/AlphaTest.php'],
            $this->fileOrder($out, $lib),
            'a file\'s junit time is the SUM of its testcases (1.5+0.0+1.0=2.5 > any unknown '
            . 'placement rule), and the unknowns keep their config order; last-wins aggregation '
            . 'would put Alpha at 1.0 or 1.5 and move it below the unknown-first block boundary',
        );
        $this->assertStringContainsString('WARNING 3 of 4 files have no duration', $run['stderr']);
        $this->assertStringEndsWith("lpt: files=4 unknown=3 total=2.5 longest=2.5 suggested-k=2", $run['stderr']);
    }

    public function testTheRewrittenConfigCarriesAbsolutePathsAndTheBootstrapOverride(): void
    {
        $lib = $this->makeLib();
        $out = $this->tmpDir . '/phpunit-lpt.xml';
        $run = $this->drive([$lib, 'none', $out, '--bootstrap=/custom/bootstrap.php']);
        $this->assertSame(0, $run['exit'], 'stderr: ' . $run['stderr']);

        $dom = new \DOMDocument();
        $dom->load($out);
        $root = $dom->documentElement;
        $this->assertSame('/custom/bootstrap.php', $root->getAttribute('bootstrap'));
        $this->assertSame(
            "{$lib}/.phpunit.cache",
            $root->getAttribute('cacheDirectory'),
            'the generated file lives outside the lib, where the relative cacheDirectory dangles',
        );
        $this->assertFalse(
            $root->hasAttribute('xsi:noNamespaceSchemaLocation'),
            'the relative schema path must go, or phpunit rejects the generated config',
        );
        $this->assertSame(
            ['tests/AlphaTest.php', 'tests/BetaTest.php', 'tests/Sub/GammaTest.php', 'tests/DeltaTest.php'],
            $this->fileOrder($out, $lib),
            'with no durations every file is unknown, so the config order survives untouched',
        );
        $this->assertStringContainsString(
            'GENERATED by scripts/paratest-lpt-config.php',
            (string) \file_get_contents($out),
            'the provenance comment is what tells a reader the file is generated, not hand-edited',
        );
        $this->assertStringEndsWith("lpt: files=4 unknown=4 total=0.0 longest=0.0 suggested-k=0", $run['stderr']);
        $this->assertStringNotContainsString('lpt: longest file', $run['stderr'], 'no known file, no longest line');
    }

    public function testEveryUsageRefusalKeepsItsOwnExitCodeAndTheUnknownMajorityWarns(): void
    {
        $lib = $this->makeLib();
        $bare = $this->tmpDir . '/no-config';
        \mkdir($bare . '/vendor', 0777, true);
        \file_put_contents($bare . '/vendor/autoload.php', "<?php\n");
        $noVendor = $this->tmpDir . '/no-vendor';
        \mkdir($noVendor . '/tests', 0777, true);
        \file_put_contents($noVendor . '/tests/OnlyTest.php', "<?php\n");
        \file_put_contents($noVendor . '/phpunit.xml', "<?xml version=\"1.0\"?>\n<phpunit bootstrap=\"vendor/autoload.php\"><testsuites><testsuite name=\"d\"><file>tests/OnlyTest.php</file></testsuite></testsuites></phpunit>\n");
        $empty = $this->tmpDir . '/empty-suite';
        \mkdir($empty . '/vendor', 0777, true);
        \file_put_contents($empty . '/vendor/autoload.php', "<?php\n");
        \file_put_contents($empty . '/phpunit.xml', "<?xml version=\"1.0\"?>\n<phpunit><testsuites/></phpunit>\n");

        $cases = [
            'too few arguments' => [[$lib, $this->tmpDir . '/durations.tsv'], 2, 'usage:'],
            'no phpunit.xml in the lib' => [[$bare, 'none', $this->tmpDir . '/o.xml'], 2, 'no phpunit.xml in'],
            'no vendor in the lib' => [[$noVendor, 'none', $this->tmpDir . '/o.xml'], 2, 'vendor is missing'],
            'durations file missing' => [[$lib, $this->tmpDir . '/absent.tsv', $this->tmpDir . '/o.xml'], 2, 'not found'],
            'config selects no test files' => [[$empty, 'none', $this->tmpDir . '/o.xml'], 1, 'selects no test files'],
        ];
        foreach ($cases as $label => [$args, $exit, $needle]) {
            $run = $this->drive($args);
            $this->assertSame($exit, $run['exit'], "{$label} stderr: {$run['stderr']}");
            $this->assertStringContainsString($needle, $run['stderr'], $label);
        }
    }

    // -----------------------------------------------------------------
    // Instruments
    // -----------------------------------------------------------------

    /**
     * A throwaway lib: phpunit.xml selecting four test files through `<file>`
     * entries (two at top level, one nested), plus the vendor/autoload.php the
     * script insists on requiring.
     */
    private function makeLib(): string
    {
        $slug = 'fake-lpt-lib';
        $lib = $this->tmpDir . '/' . $slug;
        \mkdir($lib . '/tests/Sub', 0777, true);
        \mkdir($lib . '/vendor', 0777, true);
        foreach (['tests/AlphaTest.php', 'tests/BetaTest.php', 'tests/Sub/GammaTest.php', 'tests/DeltaTest.php'] as $f) {
            \file_put_contents("{$lib}/{$f}", "<?php\n");
        }
        \file_put_contents($lib . '/vendor/autoload.php', "<?php\n");
        \file_put_contents($lib . '/phpunit.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/10.5/phpunit.xsd" bootstrap="vendor/autoload.php" cacheDirectory=".phpunit.cache" colors="true">
              <testsuites>
                <testsuite name="default">
                  <file>tests/AlphaTest.php</file>
                  <file>tests/BetaTest.php</file>
                  <file>tests/Sub/GammaTest.php</file>
                  <file>tests/DeltaTest.php</file>
                </testsuite>
              </testsuites>
            </phpunit>

            XML);

        return $lib;
    }

    /**
     * The `<file>` order of the generated `lpt` suite, lib-relative.
     *
     * @return list<string>
     */
    private function fileOrder(string $xmlPath, string $lib): array
    {
        $dom = new \DOMDocument();
        $dom->load($xmlPath);
        $xp = new \DOMXPath($dom);
        $files = [];
        foreach ($xp->query('/phpunit/testsuites/testsuite[@name="lpt"]/file') as $node) {
            $files[] = \substr((string) $node->textContent, \strlen($lib) + 1);
        }

        return $files;
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, stderr: string}
     */
    private function drive(array $args): array
    {
        $cmd = \escapeshellarg(\PHP_BINARY)
            . ' ' . \escapeshellarg(\dirname(__DIR__, 2) . '/scripts/paratest-lpt-config.php')
            . ' ' . \implode(' ', \array_map('escapeshellarg', $args)) . ' 2>&1';
        $lines = [];
        $exitCode = 0;
        \exec($cmd, $lines, $exitCode);

        return ['exit' => $exitCode, 'stderr' => \implode("\n", $lines)];
    }
}
