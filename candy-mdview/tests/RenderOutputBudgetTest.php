<?php

declare(strict_types=1);

namespace SugarCraft\MdView\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\Core\I18n\T;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;
use SugarCraft\MdView\Lang;
use SugarCraft\MdView\MdViewModel;
use SugarCraft\MdView\ReloadTickMsg;
use SugarCraft\MdView\RenderCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * candy-mdview-STEP-02 (findings 001/002): the host output budget.
 *
 * The 64 MiB input cap (DocumentGate) bounds what is PARSED; MAX_OUTPUT_BYTES
 * bounds what a parse may EMIT. Parsing amplifies — 1,048,576×'![a](b' is a
 * VALID autolink spelling that renders ~26.7 MiB (≈27x) in 25 s, and 500k×
 * '[](u)' renders 6.9 MiB — so the budget sits on the render RESULT and
 * truncates at the ceiling with one localized announcement line (house
 * truncation-announce law: never truncate silently).
 *
 * The suite drives the crossing with a 17 MB plain-text document (~2 s)
 * rather than the register's 25-second image bomb: the ceiling is
 * class-agnostic (every whole-document arm funnels through the same seam),
 * and the full-bomb timings are measured once in the lane log, not baked
 * into the run.
 */
final class RenderOutputBudgetTest extends TestCase
{
    /** @var array<string,string|false> env as found before setUp cleared it */
    private array $savedEnv = [];

    /** @var array<string,string|null> $_SERVER config layers as found */
    private array $savedServer = [];

    private string $savedLocale = 'en';

    private int $ceiling;

    protected function setUp(): void
    {
        parent::setUp();

        $const = (new ReflectionClass(RenderCommand::class))->getConstant('MAX_OUTPUT_BYTES');
        $this->assertIsInt($const);
        $this->ceiling = $const;

        foreach (['NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR', 'TERM', 'COLORTERM',
            'MDVIEW_THEME', 'MDVIEW_WIDTH', 'MDVIEW_PAGER', 'MDVIEW_CONFIG'] as $key) {
            $this->savedEnv[$key]    = getenv($key);
            $this->savedServer[$key] = isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
            putenv($key);
            unset($_SERVER[$key]);
        }
        putenv('MDVIEW_CONFIG=');
        $_SERVER['MDVIEW_CONFIG'] = '';

        $this->savedLocale = T::locale();
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::setLocale($this->savedLocale);
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        foreach ($this->savedServer as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
        RenderCommand::setColorProbeCallback(null);
        RenderCommand::setTerminalCheckCallback(null);
        RenderCommand::setStdinTtyCallback(null);
        RenderCommand::setPagerDevTtyCallback(null);
        parent::tearDown();
    }

    private function boundedOutput(string $rendered): string
    {
        $method = new ReflectionMethod(RenderCommand::class, 'boundedOutput');
        $method->setAccessible(true);
        return $method->invoke(null, $rendered);
    }

    /**
     * @param non-empty-string $method
     *
     * @return mixed the static method's return value
     */
    private function invokeStatic(string $method, array $args = [])
    {
        $ref = new ReflectionMethod(RenderCommand::class, $method);
        $ref->setAccessible(true);
        return $ref->invoke(null, ...$args);
    }

    /**
     * Default option rows for execute() probes (mirrors the RenderCommandTest
     * harness): width 0 = no wrap, theme plain = deterministic bytes.
     *
     * @param array<string,mixed> $overrides
     *
     * @return list<array{0:string,1:mixed}>
     */
    private function optionMap(array $overrides = []): array
    {
        $base = [
            'theme-config'      => '',
            'style'             => null,
            'theme'             => 'plain',
            'width'             => 0,
            'pager'             => false,
            'no-hyperlinks'     => false,
            'show-front-matter' => false,
        ];
        $merged = array_merge($base, $overrides);

        return array_map(
            static fn (string $name, mixed $value): array => [$name, $value],
            array_keys($merged),
            $merged,
        );
    }

    /**
     * Run execute() in print mode over $content (a temp file argument) and
     * capture the raw-write payload plus every writeln() line.
     *
     * @param array<string,mixed> $overrides
     *
     * @return array{0:int,1:string,2:string} rc + write payload + error lines
     */
    private function runPrint(string $content, array $overrides = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-budget-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $content);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn (string $name): mixed => $name === 'file' ? $tmp : null
            );
            $input->method('getOption')->willReturnMap($this->optionMap($overrides));

            $payload = null;
            $errors  = '';
            $output  = $this->createMock(OutputInterface::class);
            $output->method('write')->willReturnCallback(
                static function ($messages) use (&$payload): void {
                    $payload = (string) $messages;
                }
            );
            $output->method('writeln')->willReturnCallback(
                static function ($messages) use (&$errors): void {
                    $errors .= (string) $messages;
                }
            );

            $execute = new ReflectionMethod(RenderCommand::class, 'execute');
            $execute->setAccessible(true);
            $rc = $execute->invoke(new RenderCommand(), $input, $output);

            return [$rc, (string) $payload, $errors];
        } finally {
            unlink($tmp);
        }
    }

    /** The localized announcement line at the current locale. */
    private function notice(int $dropped): string
    {
        return Lang::t('render.output_truncated', [
            'limit'   => $this->ceiling,
            'dropped' => $dropped,
        ]);
    }

    // --- (a) under-budget passthrough is byte-exact ------------------------

    public function testUnderBudgetPrintIsByteIdenticalToTheRawRender(): void
    {
        // Frozen-behavior law: below the ceiling the budget is not allowed to
        // touch a byte. The print payload must equal the renderer's own bytes
        // for the same input, with no announcement anywhere.
        $doc = "# Hi\n\nbody **bold** and a [link](http://example.com/x)\n";

        $expected = (new Renderer(Theme::plain()))
            ->withWordWrap(null)
            ->withRawControlChars(false)
            ->withHyperlinks(false)
            ->render($doc);

        [$rc, $payload, $errors] = $this->runPrint($doc);

        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertSame($expected, $payload, 'an under-budget render must pass through byte-identical');
        $this->assertStringNotContainsString('output exceeds', $payload);
        $this->assertSame('', $errors);
    }

    public function testBoundedOutputPassesThroughAtTheExactCeiling(): void
    {
        // The boundary is <=, not <: a render of EXACTLY MAX_OUTPUT_BYTES
        // is a normal render. Mutation M1 (flip <= to <) reddens this pin.
        $at = str_repeat('a', $this->ceiling);

        $this->assertSame($at, $this->boundedOutput($at), 'the ceiling itself is still passthrough');
        $this->assertSame('', $this->boundedOutput(''));
    }

    // --- (b) over-budget truncation at the boundary ------------------------

    public function testBoundedOutputTruncatesAtTheCeilingAndAppendsOneNoticeLine(): void
    {
        // Exact-byte pin: head is the first MAX bytes, then (head had no
        // trailing newline) a newline, the notice, and its newline — nothing
        // else. The dropped figure must be the arithmetic, not a rounded
        // gesture.
        $dropped = 4096;
        $input   = str_repeat('a', $this->ceiling + $dropped);

        $out = $this->boundedOutput($input);

        $notice = $this->notice($dropped);
        $this->assertSame($this->ceiling + 1 + strlen($notice) + 1, strlen($out));
        $this->assertSame(str_repeat('a', $this->ceiling), substr($out, 0, $this->ceiling));
        $this->assertSame("\n" . $notice . "\n", substr($out, $this->ceiling));
        $this->assertStringContainsString((string) $dropped, $notice);
    }

    public function testBoundedOutputDoesNotDoubleTheNewlineWhenTheHeadEndsWithOne(): void
    {
        // A head that already ends in "\n" must not gain a blank row before
        // the notice — the same stray-blank-line discipline the print write
        // applies to the document itself.
        $dropped = 3;
        $input   = str_repeat('a', $this->ceiling - 1) . "\n" . 'xyz';

        $out = $this->boundedOutput($input);

        $notice = $this->notice($dropped);
        $this->assertSame($this->ceiling + strlen($notice) + 1, strlen($out));
        $this->assertStringEndsWith($notice . "\n", $out);
        $this->assertStringNotContainsString("\n\n" . $notice, $out);
    }

    public function testPrintLaneTruncatesAndAnnouncesAcrossTheFullBudget(): void
    {
        // End-to-end over the REAL ceiling: 17 MB of plain text renders past
        // 16,777,216 bytes, so stdout must stop at the ceiling and carry the
        // announcement, with exit 0 (the document is still delivered — this
        // is truncation, not refusal). ~2 s of render, wall-time pinned.
        $t0  = hrtime(true);
        $doc = str_repeat('a', 17_000_000) . "\n";

        [$rc, $payload, $errors] = $this->runPrint($doc);
        $ms = (hrtime(true) - $t0) / 1e6;

        $this->assertSame(Command::SUCCESS, $rc, 'a truncated render still exits 0');
        $this->assertSame('', $errors);
        $this->assertStringStartsWith(str_repeat('a', $this->ceiling), $payload);
        $this->assertStringEndsWith("\n", $payload);

        $tail = substr($payload, $this->ceiling);
        $this->assertMatchesRegularExpression(
            '/^\noutput exceeds 16777216 bytes: \d+ bytes dropped\n$/',
            $tail,
            'the announcement is the only thing past the ceiling',
        );
        $this->assertLessThan(20_000, $ms, 'a budget-crossing run must stay seconds, not the register\'s 25 s');
    }

    // --- (c) announce copy renders with the limit figure -------------------

    public function testAnnounceNamesTheLimitAndTheDroppedCountInEnglish(): void
    {
        $notice = $this->notice(222_784);

        $this->assertStringContainsString('16777216', $notice);
        $this->assertStringContainsString('222784', $notice);
        $this->assertStringContainsString('bytes', $notice);
        $this->assertStringNotContainsString('{', $notice, 'every placeholder must interpolate');
    }

    public function testAnnounceLocalizesWithTheLimitFigureIntact(): void
    {
        // The announcement rides Lang at the SEAM, not a hardcoded string:
        // drive boundedOutput itself under setLocale('de') and the bytes past
        // the ceiling must be German copy carrying the byte figures
        // untranslated (the TranslatedRenderingTest placeholder-survival
        // law). Hardcoding the English notice in boundedOutput reddens this
        // pin — the catalog-only assertions above cannot catch that mutation.
        T::setLocale('de');

        $out = $this->boundedOutput(str_repeat('a', $this->ceiling + 4096));
        $tail = substr($out, $this->ceiling);

        $this->assertStringContainsString('Ausgabe überschreitet', $tail);
        $this->assertStringContainsString('16777216', $tail);
        $this->assertStringContainsString('4096', $tail);
        $this->assertStringNotContainsString('bytes dropped', $tail);
    }

    // --- (d) refusal vocabulary shared with STEP-01 ------------------------

    public function testAnnounceSharesTheSizeRefusalVocabularyWithStepOne(): void
    {
        // STEP-01's door speaks "exceeds {limit} bytes"; the budget answers
        // in the same register so a user reads one grammar across both doors.
        $catalog = require dirname(__DIR__) . '/lang/en.php';

        $this->assertMatchesRegularExpression(
            '/exceeds \{limit\} bytes/',
            $catalog['render.output_truncated'],
            'the announce must share the size-refusal phrasing',
        );
        $this->assertMatchesRegularExpression(
            '/exceeds \{limit\} bytes/',
            $catalog['render.input_too_large'],
            'the first door\'s wording is the shared vocabulary this pin mirrors',
        );
    }

    public function testInputCapRemainsTheFirstDoor(): void
    {
        // Ordering law: an over-cap INPUT refuses at the gate (exit 2, named)
        // — the output budget must never get the chance to silently truncate
        // what was never allowed in. A sparse ftruncate is metadata-only, so
        // this stays a millisecond probe.
        $path   = sys_get_temp_dir() . '/mdview-budget-overcap-' . uniqid() . '.md';
        $handle = fopen($path, 'wb');
        $this->assertNotFalse($handle);
        $this->assertTrue(ftruncate($handle, 67_108_865));
        fclose($handle);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn (string $name): mixed => $name === 'file' ? $path : null
            );
            $input->method('getOption')->willReturnMap($this->optionMap());

            $payload = null;
            $errors  = '';
            $output  = $this->createMock(OutputInterface::class);
            $output->method('write')->willReturnCallback(
                static function ($messages) use (&$payload): void {
                    $payload = (string) $messages;
                }
            );
            $output->method('writeln')->willReturnCallback(
                static function ($messages) use (&$errors): void {
                    $errors .= (string) $messages;
                }
            );

            $execute = new ReflectionMethod(RenderCommand::class, 'execute');
            $execute->setAccessible(true);
            $rc = $execute->invoke(new RenderCommand(), $input, $output);

            $this->assertSame(Command::INVALID, $rc, 'the 64 MiB input cap answers before any render');
            $this->assertStringContainsString('input exceeds 67108864 bytes', $errors);
            $this->assertStringNotContainsString('output exceeds', $errors);
            $this->assertNull($payload, 'the refusal paints nothing into the document channel');
        } finally {
            unlink($path);
        }
    }

    // --- every whole-doc arm shares the seam (chain law for STEP-03) ------

    public function testWatchReRenderClosureIsBounded(): void
    {
        // The file-watch lane re-renders whole documents too: a 17 MB save
        // while paging must land truncated + announced, not raw. Driven
        // through the real armPagerWatch closure and the real reload ticks.
        $path = tempnam(sys_get_temp_dir(), 'mdview-watch-') . '.md';
        file_put_contents($path, "# Small\n");
        $this->assertNotFalse($path);

        try {
            $renderer = (new Renderer(Theme::plain()))->withWordWrap(null);
            $model    = $this->invokeStatic(
                'armPagerWatch',
                [MdViewModel::fromContent('stale', 60, 10), $path, $renderer],
            );
            $this->assertTrue($model->isWatching());

            file_put_contents($path, str_repeat('a', 17_000_000) . "\n");
            clearstatcache();

            [$detect, $cmd] = $model->update(new ReloadTickMsg());
            $this->assertNotNull($cmd, 'arming the watch keeps the re-arm chain alive');
            [$reloaded] = $detect->update(new ReloadTickMsg());

            $lines = $reloaded->viewport->lines;
            $this->assertCount(3, $lines, 'head row + notice row + trailing empty row — nothing else survives');
            $this->assertSame(str_repeat('a', $this->ceiling), $lines[0]);
            $this->assertStringStartsWith('output exceeds 16777216 bytes: ', $lines[1]);
        } finally {
            @unlink($path);
        }
    }

    public function testEveryRenderArmFlowsThroughTheResultSeam(): void
    {
        // Chain law: the budget sits on the render RESULT, not the write
        // call. STEP-03 landed the memo ON TOP of this seam, so the chain
        // is now arm → self::memoizedRender → self::boundedOutput: every
        // whole-doc arm funnels through the memo, and the memo's miss path
        // wraps the render in the budget so the cached bytes ARE bounded
        // bytes. Source-scan pin (house idiom, cf.
        // testPagerFileWatchIsWiredIntoTheExecuteBranch).
        $body = implode('', file((string) (new ReflectionMethod(RenderCommand::class, 'execute'))->getFileName()));

        $this->assertMatchesRegularExpression(
            '/\$rendered = self::memoizedRender\(\$renderer, \$renderer->wrapWidth, \$raw\);/',
            $body,
            'the initial print/pager render must flow through the memo on the budget seam',
        );
        $this->assertMatchesRegularExpression(
            '/static fn \(int \$cols\): string => self::memoizedRender\(\$renderer, max\(1, \$cols\), \$raw\)/',
            $body,
            'the resize-reflow arm must share the memo on the ceiling',
        );
        $this->assertMatchesRegularExpression(
            '/static fn\(string \$markdown\): string => self::memoizedRender\(\$renderer, \$renderer->wrapWidth, \$markdown\)/',
            $body,
            'the watch re-render arm must share the memo on the ceiling',
        );

        // The seam itself now lives one rung down, inside the memo's miss
        // path — if it ever moved back out, a cached render could be keyed
        // as if raw. Pin the boundedOutput call sits in memoizedRender.
        $memo = new ReflectionMethod(RenderCommand::class, 'memoizedRender');
        $memoBody = implode('', array_slice(
            file((string) $memo->getFileName()),
            $memo->getStartLine() - 1,
            $memo->getEndLine() - $memo->getStartLine() + 1,
        ));
        $this->assertMatchesRegularExpression(
            '/self::boundedOutput\(/',
            $memoBody,
            'the budget seam must sit inside the memo, on the miss path',
        );
    }

    public function testCeilingIsSixteenMebibytesAndBelowTheInputCap(): void
    {
        // The second door is strictly tighter than the first: 16 MiB out
        // under a 64 MiB in, so a maximal legitimate document still renders
        // whole only when the parse stays under four times its own size.
        $this->assertSame(16_777_216, $this->ceiling);
        $this->assertLessThan(\SugarCraft\MdView\DocumentGate::MAX_INPUT_BYTES, $this->ceiling);
    }
}
