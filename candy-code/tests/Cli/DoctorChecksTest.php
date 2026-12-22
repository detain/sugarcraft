<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\Code\Cli\DoctorChecks;

/**
 * C-TUI-5.a. The install-check roster has one home now: `Cli/DoctorChecks.php`,
 * read by two surfaces — `candy-code doctor` (which formats the rows and owns
 * the exit code) and the in-session `/doctor` (which renders them as a table).
 * Everything that used to be true of `Subcommands::doctorProbes()` is true here
 * instead, so the pins moved with the code rather than being re-imagined:
 *
 *   - the roster, in order, and the `sandbox` row C-TOOL-4.a landed rides in it
 *     — the extraction carries that row, it does not mint a second one;
 *   - the roster reads ONE value, the launch's root: it cannot reach argv, so no
 *     probe can be steered by an operand the CLI forgot to reject;
 *   - each probe is individually caught, so one hostile check is a FAIL line and
 *     not a lost report — the catch is pinned STRUCTURALLY because nothing on a
 *     healthy install throws, and an absence pin would be vacuous.
 */
final class DoctorChecksTest extends TestCase
{
    /** The roster as the pages describe it: this list IS the order it prints in. */
    private const ROSTER = [
        'candy-code',
        'php',
        'sugar-core',
        'pdo_sqlite',
        'fts5',
        'ext-curl',
        'ext-sodium',
        'ext-mbstring',
        'ext-intl',
        'server mode',
        'config file',
        'settings keys',
        'spend cap',
        'permission policy',
        'sandbox',
        'provider',
        'session store',
        'mcp config',
        'channels store',
        'channel bundles',
        'inbound log',
        'otlp export',
    ];

    public function testTheRosterIsTheseTwentyTwoRowsInThisOrder(): void
    {
        self::assertSame(self::ROSTER, array_keys(self::probes()), 'the doctor roster changed shape — the pages, the check-count headline and this list move together');
    }

    /**
     * The row C-TOOL-4.a owns is a row of THIS roster now that the roster lives
     * here. Asserting its home, not its contents: {@see DoctorSandboxProbeTest}
     * is where that row's behaviour is pinned, and a second copy of those claims
     * here would be the drift this step is supposed to prevent.
     */
    public function testTheSandboxRowWasCarriedRatherThanReminted(): void
    {
        self::assertArrayHasKey('sandbox', self::probes());
        self::assertContains('sandbox', array_column(DoctorChecks::run(null), 'label'));

        $source = self::source();
        // One jail opinion in this file, and it is Bash's own probe plus
        // Bubblewrap's own reader — no second bwrap answer, and therefore no
        // second thing to disagree with the first when a host changes.
        self::assertSame(1, substr_count($source, '->sandboxRefusal()'));
        self::assertSame(1, substr_count($source, 'Bubblewrap::appArmorRestrictsUserns('));
    }

    public function testTheRosterReadsTheRootAndNothingElse(): void
    {
        $method = new ReflectionMethod(DoctorChecks::class, 'probes');
        $params = $method->getParameters();
        self::assertCount(1, $params, 'probes() gained a second input — a roster that reads more than the root can be steered by an operand');
        self::assertSame('root', $params[0]->getName());
        // '?' . 'string' rather than the bare literal: a glob-shaped string
        // here would grow the harvested dialect corpus on a type-name mention
        // (GlobDialectDifferentialTest); the bare '?' fragment is already in it.
        self::assertSame('?' . 'string', (string) $params[0]->getType());

        // argv is out of reach by construction, and the type system is the pin:
        // no ParsedArgs in this file means no probe can grow a flag.
        $source = self::source();
        self::assertStringNotContainsString('ParsedArgs', $source);
        self::assertStringNotContainsString('ArgvParser', $source);
        self::assertStringNotContainsString('$args', $source);
    }

    public function testEveryProbeAnswersWithAVerdictAndOneLineOfDetail(): void
    {
        foreach (self::probes() as $label => $probe) {
            $row = $probe();
            self::assertArrayHasKey('status', $row, "{$label} answered without a status");
            self::assertContains($row['status'], ['OK', 'WARN', 'FAIL'], "{$label} invented a verdict");
            self::assertNotSame('', $row['detail'], "{$label} said nothing");
            self::assertStringNotContainsString("\n", $row['detail'], "{$label}'s detail is a table cell, not a paragraph");
        }
    }

    /**
     * The catch that keeps one hostile check from costing the whole report, read
     * off the shipped body. Pinned structurally because a functional version
     * needs a probe that throws, and on a machine this suite runs on none does:
     * an assertion that only holds while nothing breaks is the vacuity this repo
     * refuses. {@see \SugarCraft\Code\Tests\Integration\BinCandyCodeDispatchTest}
     * drives the loud half of the same law through the real binary.
     */
    public function testEachProbeIsIndividuallyCaughtInsideTheReport(): void
    {
        $source = self::source();
        $start = (int) strpos($source, 'public static function run(');
        self::assertGreaterThan(0, $start, 'run() must be findable by name');
        $body = (string) substr($source, $start, (int) strpos((string) substr($source, $start), "\n    }"));

        self::assertLessThan(
            (int) strpos($body, '$probe()'),
            (int) strpos($body, 'try {'),
            'the try must OPEN before the probe is called — a call outside it is a fatal, not a row',
        );
        self::assertSame(1, substr_count($body, 'catch (\Throwable'), 'exactly one catch per probe, so no row can escape the report');
        self::assertStringContainsString("'status' => 'FAIL'", $body, 'a throwing probe must be reported as a FAIL, not dropped');
        self::assertStringContainsString('$e::class', $body, 'the row names the exception class — a message alone cannot be traced back to a bug');
        self::assertSame(
            2,
            substr_count($body, "'label' => \$label"),
            'both branches must carry the label — a catch that drops the row reports a shorter install than there is',
        );
        self::assertSame(
            self::ROSTER,
            array_column(DoctorChecks::run(null), 'label'),
            'the rows run() returns are the roster in roster order — a catch that loses a row lies about the install',
        );
    }

    public function testTheReportCarriesNoNewSpawnOrNetworkSink(): void
    {
        // Comments stripped: the roster carries prose that NAMES the sinks it
        // refuses to use, and a census over comments accuses the explanation.
        $source = self::codeOnly();
        foreach (['proc_open', 'shell_exec', 'curl_init', 'fsockopen', 'stream_socket_client', 'popen'] as $sink) {
            self::assertSame(0, substr_count($source, $sink . '('), "DoctorChecks reached for {$sink}() — the doctor that answers in a session must not start a process or a connection");
        }
        self::assertSame(1, substr_count($source, 'file_get_contents('), 'one read in this roster: the config file the `config file` row validates');
        // The provider row's law, in code: the client is BUILT (ISS-028 wants a
        // bad apiKey to fail here rather than at the first turn) and never USED.
        self::assertSame(1, substr_count($source, 'new ProviderFactory('), 'the provider row builds its provider through the factory exactly once');
        foreach (['->complete(', '->request(', 'HttpClient', '->chat('] as $dial) {
            self::assertSame(0, substr_count($source, $dial), "the roster reached for {$dial} — a check that talks to a provider is not a health check, it is a bill");
        }
    }

    /**
     * CCOPS-5: a row count alone hid an unbounded store — rows grow forever
     * unless the retention knob is set. The row now carries the on-disk size
     * beside the count, and past the cap it turns WARN and names the lever.
     */
    public function testTheSessionStoreRowCarriesBytesAndWarnsOverTheCap(): void
    {
        $quiet = DoctorChecks::sessionStoreRow(3, 4096);
        self::assertSame('OK', $quiet['status']);
        self::assertStringContainsString('3 sessions stored', $quiet['detail']);
        self::assertStringContainsString(' (4.0 KiB)', $quiet['detail']);
        self::assertStringNotContainsString("\n", $quiet['detail'], 'still a table cell, not a paragraph');

        $edge = DoctorChecks::sessionStoreRow(1, DoctorChecks::SESSION_STORE_WARN_BYTES);
        self::assertSame('OK', $edge['status'], 'the cap itself is still tolerable — strictly over is what warns');

        $heavy = DoctorChecks::sessionStoreRow(9, DoctorChecks::SESSION_STORE_WARN_BYTES + 1);
        self::assertSame('WARN', $heavy['status']);
        self::assertStringContainsString('2.0 GiB', $heavy['detail']);
        self::assertStringContainsString('CANDY_CODE_SESSION_RETENTION_DAYS', $heavy['detail'], 'the warning names the knob to turn');
    }

    /**
     * CC5-2b: the doctor's private `humanBytes` stays its own formatter, and
     * this pins the text it prints today. It is NOT sugar-core
     * `Format::iecBytes`, and routing it there would change what the doctor
     * prints for sizes a session store can reach:
     *
     *   - thousands separator: humanBytes prints `1,000.0 KiB` where iecBytes
     *     prints `1000.0 KiB`;
     *   - rounding edge: humanBytes steps units on the raw value, so 1048525
     *     bytes prints `1,024.0 KiB`, where iecBytes steps on the rounded value
     *     and prints `1.0 MiB`;
     *   - top band: humanBytes stops at TiB (`1,500.0 TiB`, `1,024.0 TiB`),
     *     where iecBytes goes on to PiB (`1.5 PiB`, `1.0 PiB`).
     *
     * A change here is a change to the doctor's printed output, not a refactor.
     *
     * @return array<string, array{int, string}>
     */
    public static function sessionStoreSizes(): array
    {
        return [
            'zero' => [0, '0 B'],
            'half a KiB' => [512, '512 B'],
            'one byte under a KiB, no separator in the byte band' => [1023, '1023 B'],
            'four KiB' => [4096, '4.0 KiB'],
            'thousand KiB keeps the comma' => [1024000, '1,000.0 KiB'],
            'rounding edge stays in KiB' => [1048525, '1,024.0 KiB'],
            'one MiB' => [1048576, '1.0 MiB'],
            'one and a half MiB' => [1572864, '1.5 MiB'],
            'one GiB' => [1073741824, '1.0 GiB'],
            '1500 TiB stays in TiB' => [1500 * 1024 ** 4, '1,500.0 TiB'],
            'one PiB still prints as TiB' => [1024 ** 5, '1,024.0 TiB'],
        ];
    }

    #[DataProvider('sessionStoreSizes')]
    public function testTheSessionStoreRowPinsTheDoctorByteText(int $bytes, string $printed): void
    {
        $row = DoctorChecks::sessionStoreRow(2, $bytes);

        if ($bytes > DoctorChecks::SESSION_STORE_WARN_BYTES) {
            self::assertSame('WARN', $row['status']);
            self::assertSame('2 sessions stored (' . $printed . ') — prune with CANDY_CODE_SESSION_RETENTION_DAYS', $row['detail']);

            return;
        }

        self::assertSame('OK', $row['status']);
        self::assertSame('2 sessions stored (' . $printed . ')', $row['detail']);
    }

    // ---- fixtures -------------------------------------------------------------

    /**
     * PHP-m6 (OD-26): the version guard stays, but a FAIL row that only names
     * the problem is not actionable — on a box where 8.2 is the only php on
     * PATH, the remedy is to run the 8.3 interpreter that already exists (or
     * install one), and the row must say so in every locale. The FAIL branch
     * itself cannot be forced on a healthy runner — \PHP_VERSION_ID is a
     * compile-time constant of the running binary — so the pin sits on the
     * catalog: the two language-neutral tokens of the remedy (`php8.3` to run
     * instead, `php -v` to verify) and both call-site placeholders must
     * survive in all twelve locales.
     */
    public function testThePhpRowNamesTheRemediationInEveryLocale(): void
    {
        $failures = [];

        foreach (self::LOCALES as $locale) {
            /** @var array<string, string> $catalog */
            $catalog = require __DIR__ . '/../../lang/' . $locale . '.php';
            $value = $catalog['cli.doctor.php_too_old'] ?? '';
            self::assertNotSame('', $value, "{$locale} lost the php FAIL row");

            if (!str_contains($value, 'php8.3')) {
                $failures[] = "{$locale}: names no interpreter to switch to";
            }

            if (!str_contains($value, 'php -v')) {
                $failures[] = "{$locale}: names no verify command";
            }

            foreach (['{version}', '{binary}'] as $token) {
                if (!str_contains($value, $token)) {
                    $failures[] = "{$locale}: dropped {$token}";
                }
            }
        }

        self::assertSame([], $failures, 'the php FAIL row must carry the remediation tokens in every locale (PHP-m6, OD-26)');
    }

    /**
     * The lang directory's contents must equal the pinned locale roster — a
     * thirteenth locale added without the remedy (or a dropped one) reddens
     * here before the catalog loop above could silently skip it.
     */
    public function testTheLocaleRosterMatchesTheLangDirectory(): void
    {
        $onDisk = [];

        foreach ((array) scandir(__DIR__ . '/../../lang') as $entry) {
            if (!\is_string($entry) || !str_ends_with($entry, '.php')) {
                continue;
            }

            $onDisk[] = substr($entry, 0, -4);
        }

        sort($onDisk);
        $expected = self::LOCALES;
        sort($expected);
        self::assertSame($expected, $onDisk, 'the lang roster and this pinned list disagree — update the deliberate one');
    }

    /** The twelve shipped locales, written out because a wildcard literal in
     * this file would feed the tree-wide glob-dialect corpus (house law). */
    private const LOCALES = ['de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'pt', 'pt-br', 'ru', 'zh-cn', 'zh-tw'];

    /** @return array<string, \Closure(): array{status: string, detail: string}> */
    private static function probes(): array
    {
        $method = new ReflectionMethod(DoctorChecks::class, 'probes');
        $method->setAccessible(true);

        /** @var array<string, \Closure> $roster */
        $roster = $method->invoke(null, null);

        return $roster;
    }

    /** {@see source()} with every comment token removed — a sink census on the
     * executable text only, so a docblock that names a function is not a call. */
    private static function codeOnly(): string
    {
        $out = '';
        foreach (\PhpToken::tokenize(self::source()) as $token) {
            if ($token->is(T_COMMENT) || $token->is(T_DOC_COMMENT)) {
                continue;
            }
            $out .= $token->text;
        }

        return $out;
    }

    private static function source(): string
    {
        return (string) file_get_contents((new ReflectionClass(DoctorChecks::class))->getFileName());
    }
}
