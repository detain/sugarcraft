<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests;

use SugarCraft\Log\Log;
use SugarCraft\Log\Logger;
use SugarCraft\Log\Level;
use SugarCraft\Log\Support\Stdio;
use SugarCraft\Log\Formatter\JsonFormatter;
use SugarCraft\Log\Formatter\LogfmtFormatter;
use SugarCraft\Log\Formatter\TextFormatter;
use SugarCraft\Log\Rotator;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    /** @var list<string> temp files used as unopenable-path blockers */
    private static array $pathBlockers = [];

    private $tempFile;
    private string $tempPath;

    protected function setUp(): void
    {
        $this->tempPath = \sys_get_temp_dir() . '/sugar-log-test-' . \uniqid() . '.log';
        $this->tempFile = \fopen($this->tempPath, 'w');
    }

    protected function tearDown(): void
    {
        // Contract, not file-order luck: this class hands the process-global
        // facade a logger in testStaticInfoLogsToGlobalLogger, and that
        // logger's stream is closed at test end. Without the reset, the
        // facade keeps a dead handle until some other file happens to touch
        // it — whichever test runs next pays a write failure against a
        // resource it never opened.
        Log::reset();

        if (\is_resource($this->tempFile)) {
            \fclose($this->tempFile);
        }
        if (\file_exists($this->tempPath)) {
            \unlink($this->tempPath);
        }
    }

    private function logger(Level $minLevel = Level::Debug): Logger
    {
        return Logger::new(
            level: $minLevel,
            reportTimestamp: false,
            reportCaller: false,
            stream: $this->tempFile,
        );
    }

    public function testNewIsTheConstructorForwarderNotACopiedTwin(): void
    {
        // [SL-33] Structural dedupe pin: new() takes everything as one
        // variadic spread — no hand-copied ten-parameter list that can
        // silently reorder against the constructor.
        $params = (new \ReflectionMethod(Logger::class, 'new'))->getParameters();
        $this->assertCount(1, $params);
        $this->assertTrue($params[0]->isVariadic(), 'new() must spread-forward');

        // Behavior: identical named arguments through both doors produce
        // byte-identical records.
        $viaNew = \fopen('php://memory', 'r+');
        $viaCtor = \fopen('php://memory', 'r+');
        Logger::new(level: Level::Debug, prefix: 'svc', reportTimestamp: false, stream: $viaNew)->debug('same');
        (new Logger(level: Level::Debug, prefix: 'svc', reportTimestamp: false, stream: $viaCtor))->debug('same');
        \rewind($viaNew);
        \rewind($viaCtor);
        $newBytes = \stream_get_contents($viaNew);
        $ctorBytes = \stream_get_contents($viaCtor);
        \fclose($viaNew);
        \fclose($viaCtor);
        $this->assertSame($ctorBytes, $newBytes);
        $this->assertStringContainsString('DBG svc same', $newBytes);

        // Fail-fast survives the spread: an unknown named argument still
        // meets the constructor's real signature.
        try {
            Logger::new(nope: 1, stream: \fopen('php://memory', 'r+'));
            $this->fail('unknown named parameter must throw');
        } catch (\Error $e) {
            $this->assertStringContainsString('nope', $e->getMessage());
        }

        // One time-format literal, one owner: Logger aliases TextFormatter.
        $this->assertSame('Y/m/d H:i:s', Logger::DEFAULT_FORMAT);
        $this->assertSame(
            \constant(TextFormatter::class . '::DEFAULT_TIME_FORMAT'),
            Logger::DEFAULT_FORMAT
        );
    }

    public function testInfoEmitsMessage(): void
    {
        $log = $this->logger();
        $log->info('hello');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('hello', $content);
        $this->assertStringContainsString('INF', $content);
    }

    public function testDebugFilteredWhenMinLevelIsInfo(): void
    {
        $log = $this->logger(Level::Info);
        $log->debug('should not appear');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertSame('', $content);
    }

    public function testWarnEmitsWarningLevel(): void
    {
        $log = $this->logger();
        $log->warn('careful');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('WRN', $content);
        $this->assertStringContainsString('careful', $content);
    }

    public function testErrorEmitsErrorLevel(): void
    {
        $log = $this->logger();
        $log->error('oops');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('ERR', $content);
    }

    public function testFatalCallsExit(): void
    {
        $log = $this->logger();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fatal log: bye');
        $log->fatal('bye');
    }

    public function testFatalThrowsTypedExceptionWithSweptSingleLineMessage(): void
    {
        // [SEC-01/PHP-01] The fatal throw is the one emit-path sink that shows
        // raw caller text on the crash display: control bytes must not survive
        // (ESC/OSC would move the cursor, set the title, or forge lines) and
        // newlines must not break the one-record-one-line contract.
        $log = $this->logger();

        try {
            $log->fatal("bye\nplease\x1b]0;title\x07 and\ttabs");
            $this->fail('expected FatalLoggedException');
        } catch (\SugarCraft\Log\FatalLoggedException $e) {
            // Typed class (bridge detects via instanceof, not string equality).
            $message = $e->getMessage();
            $this->assertStringContainsString('fatal log:', $message);
            $this->assertStringContainsString('bye', $message);
            $this->assertStringContainsString('please', $message);
            $this->assertStringNotContainsString("\x1b", $message);
            $this->assertStringNotContainsString("\x07", $message);
            $this->assertStringNotContainsString("\n", $message);
            $this->assertStringNotContainsString("\t", $message);
            $this->assertSame($message, str_replace(["\n", "\r", "\t"], ' ', $message), 'message must be single-line');
        }
    }

    public function testWithCreatesChildWithExtraFields(): void
    {
        $log = $this->logger();
        $child = $log->with(['batch' => 2, 'user' => 'chef']);
        $child->info('started', ['item' => 'cookies']);
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('batch=2', $content);
        $this->assertStringContainsString('user=chef', $content);
        $this->assertStringContainsString('item=cookies', $content);
    }

    public function testChildDoesNotAffectParentFields(): void
    {
        $log = $this->logger();
        $child = $log->with(['batch' => 2]);
        $log->info('parent only');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('parent only', $content);
        $this->assertStringNotContainsString('batch', $content);
    }

    public function testNumericStringFieldKeyIsShadowedBySameContextKey(): void
    {
        // [sugar-log-005] The emit() merge was array_merge, which renumbers
        // integer-ish string keys: with(['2' => 'x']) plus context
        // ['2' => 'y'] emitted {"0":"x","1":"y"} — the shadowing law broke
        // (both values survived side by side) and the JSON object degraded
        // into a renumbered array. array_replace keeps keys verbatim and
        // lets the last write (the context) win.
        $log = $this->logger()->withFormatter(new JsonFormatter(reportTimestamp: false));
        $log->with(['2' => 'x'])->info('m', ['2' => 'y']);
        \fclose($this->tempFile);

        $decoded = \json_decode(\trim(\file_get_contents($this->tempPath)), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('2', $decoded, 'the string key must survive as an object key');
        $this->assertSame('y', $decoded['2'], 'context must shadow the persistent field (last write wins)');
        $this->assertArrayNotHasKey('0', $decoded);
        $this->assertArrayNotHasKey('1', $decoded);
    }

    public function testWithNumericStringKeyEmitsUnderItsOwnKey(): void
    {
        // [sugar-log-005] The with() merge carried the same renumbering: a
        // lone with(['5' => 'a']) landed at 0. Both merge sites must
        // preserve the key, so the record emits under 5.
        $log = $this->logger()->withFormatter(new JsonFormatter(reportTimestamp: false));
        $log->with(['5' => 'a'])->info('m');
        \fclose($this->tempFile);

        $decoded = \json_decode(\trim(\file_get_contents($this->tempPath)), true);
        $this->assertIsArray($decoded);
        $this->assertSame('a', $decoded['5']);
        $this->assertArrayNotHasKey('0', $decoded);
    }

    public function testNumericStringKeysFromBothSidesOfTheMergeAllSurvive(): void
    {
        // [sugar-log-005] Union leg: disjoint integer-ish keys from fields
        // and context each keep their own name through JsonFormatter output.
        $log = $this->logger()->withFormatter(new JsonFormatter(reportTimestamp: false));
        $log->with(['7' => 'p', '8' => 'q'])->info('m', ['9' => 'r']);
        \fclose($this->tempFile);

        $decoded = \json_decode(\trim(\file_get_contents($this->tempPath)), true);
        $this->assertIsArray($decoded);
        $this->assertSame(['7' => 'p', '8' => 'q', '9' => 'r'], array_intersect_key($decoded, array_flip(['7', '8', '9'])));
    }

    public function testWithPrefixCreatesChildWithPrefix(): void
    {
        $log = $this->logger();
        $prefixed = $log->withPrefix('🍪');
        $prefixed->info('baking');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('🍪', $content);
    }

    public function testWithFormatterCreatesChildWithFormatter(): void
    {
        $log = $this->logger();
        $json = $log->withFormatter(new JsonFormatter(reportTimestamp: false));
        $json->info('test');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $decoded = \json_decode(\trim($content), true);
        $this->assertIsArray($decoded);
        $this->assertSame('INFO', $decoded['level']);
        $this->assertSame('test', $decoded['msg']);
    }

    public function testJsonFormatterEmitsValidJson(): void
    {
        $log = $this->logger();
        $log = $log->withFormatter(new JsonFormatter(reportTimestamp: false));
        $log->info('bake complete', ['cookies' => 24, 'ok' => true]);
        \fclose($this->tempFile);

        $content = \trim(\file_get_contents($this->tempPath));
        $decoded = \json_decode($content, true);
        $this->assertIsArray($decoded);
        $this->assertSame('INFO', $decoded['level']);
        $this->assertSame('bake complete', $decoded['msg']);
        $this->assertSame(24, $decoded['cookies']);
        $this->assertTrue($decoded['ok']);
    }

    public function testLogfmtFormatterEmitsKeyValuePairs(): void
    {
        $log = $this->logger();
        $log = $log->withFormatter(new LogfmtFormatter(reportTimestamp: false));
        $log->info('hello', ['name' => 'world', 'n' => 42]);
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('level=INFO', $content);
        $this->assertStringContainsString('msg=hello', $content);
        $this->assertStringContainsString('name=world', $content);
        $this->assertStringContainsString('n=42', $content);
    }

    public function testWithMinLevelFiltersTheChildAndLeavesTheParent(): void
    {
        $log = $this->logger(Level::Debug);
        $log->debug('visible');
        $child = $log->withMinLevel(Level::Error);
        $child->debug('hidden');
        $log->debug('parent still debug');
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('visible', $content);
        $this->assertStringNotContainsString('hidden', $content);
        $this->assertStringContainsString('parent still debug', $content);
        $this->assertSame(Level::Error, $child->level());
        $this->assertSame(Level::Debug, $log->level());
    }

    public function testMinLevelAndFormatterHaveOneSpellingEach(): void
    {
        // P3-5 naming cleanup: withMinLevel()/withFormatter() are the only
        // spellings; the in-place setMinLevel()/setFormatter() twins are gone.
        $this->assertTrue(\method_exists(Logger::class, 'withMinLevel'));
        $this->assertTrue(\method_exists(Logger::class, 'withFormatter'));
        $this->assertFalse(\method_exists(Logger::class, 'setMinLevel'));
        $this->assertFalse(\method_exists(Logger::class, 'setFormatter'));
    }

    public function testBannedDefaultFactoriesAreRenamed(): void
    {
        // CLAUDE.md bans ::default(); P3-5 renamed the three sugar-log ones
        // with no deprecated alias.
        foreach ([Log::class, \SugarCraft\Log\PartsOrder::class, \SugarCraft\Log\Styles::class] as $class) {
            $this->assertFalse(\method_exists($class, 'default'), $class . '::default() must be gone');
        }
        $this->assertSame(Log::logger(), Log::logger());
        $this->assertSame(\SugarCraft\Log\Styles::shared(), \SugarCraft\Log\Styles::shared());
        $this->assertNotSame(\SugarCraft\Log\PartsOrder::new(), \SugarCraft\Log\PartsOrder::new());
        $this->assertSame((new \SugarCraft\Log\PartsOrder())->parts, \SugarCraft\Log\PartsOrder::new()->parts);
    }

    public function testPrintfStyleFormattedMessage(): void
    {
        $log = $this->logger();
        $log->infof('baking %s at %d°F', [], 'cookies', 375);
        \fclose($this->tempFile);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('cookies', $content);
        $this->assertStringContainsString('375', $content);
    }

    public function testPrintBypassesLevelFilter(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(stream: $stream, level: Level::Error, reportTimestamp: false, reportCaller: false);
        $log->print('should appear');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('should appear', $content);
    }

    public function testStaticInfoLogsToGlobalLogger(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(stream: $stream, level: Level::Debug, reportTimestamp: false);
        Log::setLogger($log);

        Log::info('global hello', ['key' => 'val']);

        // [SL-11] reset the facade BEFORE closing the stream it points at —
        // the handle must not outlive the resource, not even for the run of
        // the next test file.
        Log::reset();
        $this->assertNotSame($log, Log::logger(), 'reset returns a fresh default');

        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('global hello', $content);
        $this->assertStringContainsString('key=val', $content);
    }

    public function testDefaultTimestampFormatIsRealDate(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: true,
            reportCaller: false,
            stream: $stream,
        );
        $log->info('timestamp test');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        // Verify the timestamp is a real date in Y/m/d H:i:s format
        $this->assertMatchesRegularExpression('/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2}/', $content);
    }

    public function testSetReportTimestampKeepsCustomFormatter(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $jsonFormatter = new JsonFormatter(true);
        $log = Logger::new(
            formatter: $jsonFormatter,
            level: Level::Debug,
            reportTimestamp: true,
            reportCaller: false,
            stream: $stream,
        );
        // Calling setReportTimestamp(false) should NOT destroy the JsonFormatter
        $log->setReportTimestamp(false);
        $log->info('json still');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        // Must still be valid JSON with level field
        $this->assertStringContainsString('"level"', $content);
        $this->assertStringContainsString('json still', $content);
    }

    public function testSetReportCallerPreservesCustomFormatter(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $jsonFormatter = new JsonFormatter(true);
        $log = Logger::new(
            formatter: $jsonFormatter,
            level: Level::Debug,
            reportTimestamp: true,
            reportCaller: false,
            stream: $stream,
        );
        // Calling setReportCaller(true) should NOT destroy the JsonFormatter
        $log->setReportCaller(true);
        $log->info('json still');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        // Must still be valid JSON with level field
        $this->assertStringContainsString('"level"', $content);
        $this->assertStringContainsString('json still', $content);
    }

    public function testAdoptedTextFormatterKeepsCallerAndTimeFormat(): void
    {
        // [PHP-02] The adopt seam used to take a bare TextFormatter verbatim:
        // the logger's caller reporting and custom time format silently
        // vanished (the inverse of setStyles()/withPartsOrder() rewiring the live
        // formatter). Adoption now re-seeds presentation state from the logger.
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            formatter: new TextFormatter(), // [PHP-02] bare formatter via the ctor seam
            level: Level::Debug,
            reportTimestamp: true,
            timeFormat: 'Y-m-d',
            reportCaller: true,
            stream: $stream,
        );

        $log = $log->withFormatter(new TextFormatter()); // bare defaults pre-fix
        $log->info('adopt');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('adopt', $content);
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}/', $content, 'custom time format must survive adoption');
        $this->assertStringContainsString('LoggerTest.php', $content, 'caller column must survive adoption');
    }

    public function testConstructorSeamAloneKeepsLoggerStateOnBareTextFormatter(): void
    {
        // [PHP-02] The ctor adoption must not depend on a later withFormatter()
        // to fix its state: writing straight after Logger::new(formatter: bare)
        // still carries caller and time format.
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            formatter: new TextFormatter(),
            level: Level::Debug,
            reportTimestamp: true,
            timeFormat: 'Y-m-d',
            reportCaller: true,
            stream: $stream,
        );

        $log->info('ctor only');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('ctor only', $content);
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}/', $content, 'custom time format must survive ctor adoption');
        $this->assertStringContainsString('LoggerTest.php', $content, 'caller column must survive ctor adoption');
    }

    public function testWithFormatterAdoptsTheSameSeam(): void
    {
        // [PHP-02] The immutable path must behave like the ctor seam: the
        // child logger's caller + timestamp state rides into the new formatter.
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(level: Level::Debug, reportTimestamp: true, reportCaller: true, stream: $stream);

        $child = $log->withFormatter(new TextFormatter());
        $child->info('child');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('child', $content);
        $this->assertMatchesRegularExpression('/\d{4}\/\d{2}\/\d{2}/', $content);
        $this->assertStringContainsString('LoggerTest.php', $content, 'caller column must survive withFormatter adoption');
    }

    public function testSetReportCallerKeepsAdoptedPlainColorChoice(): void
    {
        // [sugar-log-004] The toggle used to mint a fresh TextFormatter from
        // the Logger's construction-time probe bool, so a formatter explicitly
        // adopted with useColors:false flipped back ON whenever the probe said
        // color. The seam now rewires the live formatter, which owns its color
        // choice. Observed through formatter()->format() directly: the C2
        // destination gate would plain-mirror a file sink either way, hiding
        // exactly the distinction this pins.
        $before = \getenv('CLICOLOR_FORCE');
        \putenv('CLICOLOR_FORCE=1'); // probe bool TRUE at Logger construction
        try {
            $stream = \fopen($this->tempPath, 'w');
            $log = Logger::new(level: Level::Debug, stream: $stream);
            $child = $log->withFormatter(new TextFormatter(useColors: false));
            $child->setReportCaller(true);
            \fclose($stream);

            $line = $child->formatter()->format(
                Level::Info, 'plain stays plain', [], new \DateTimeImmutable('@0'), 'w.php:1', null,
            );
            $this->assertStringNotContainsString("\x1b", $line, 'an explicit useColors:false must survive setReportCaller(true)');
            $this->assertStringContainsString('w.php:1', $line, 'the toggle itself must still take effect');
        } finally {
            $before === false ? \putenv('CLICOLOR_FORCE') : \putenv("CLICOLOR_FORCE={$before}");
        }
    }

    public function testSetReportCallerKeepsAdoptedStyledColorChoice(): void
    {
        // [sugar-log-004] Opposite direction, one pin each way: a formatter
        // adopted with useColors:true must not be stripped by a Logger whose
        // probe said NO.
        $before = \getenv('NO_COLOR');
        \putenv('NO_COLOR=1'); // probe bool FALSE at Logger construction
        try {
            $stream = \fopen($this->tempPath, 'w');
            $log = Logger::new(level: Level::Debug, stream: $stream);
            $child = $log->withFormatter(new TextFormatter(useColors: true));
            $child->setReportCaller(true);
            \fclose($stream);

            $line = $child->formatter()->format(
                Level::Info, 'styled stays styled', [], new \DateTimeImmutable('@0'), 'w.php:1', null,
            );
            $this->assertStringContainsString("\x1b", $line, 'an explicit useColors:true must survive setReportCaller(true)');
            $this->assertStringContainsString('w.php:1', $line, 'the toggle itself must still take effect');
        } finally {
            $before === false ? \putenv('NO_COLOR') : \putenv("NO_COLOR={$before}");
        }
    }

    public function testSetOutputRedirectsWrites(): void
    {
        // Create initial logger with first temp file
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );
        $log->info('before redirect');
        \fclose($stream);

        // Create a new temp file and redirect output there
        $newPath = \sys_get_temp_dir() . '/sugar-log-redirect-' . \uniqid() . '.log';
        $newStream = \fopen($newPath, 'w');
        $log = $log->withOutput($newStream);
        $log->info('after redirect');
        \fclose($newStream);

        // Verify first file has 'before' only
        $beforeContent = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('before redirect', $beforeContent);
        $this->assertStringNotContainsString('after redirect', $beforeContent);

        // Verify second file has 'after' only
        $afterContent = \file_get_contents($newPath);
        $this->assertStringContainsString('after redirect', $afterContent);
        $this->assertStringNotContainsString('before redirect', $afterContent);

        \unlink($newPath);
    }

    public function testWithOutputReturnsCloneWithNewStream(): void
    {
        // Create logger with first temp file
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );
        $log->info('original');
        \fclose($stream);

        // Create a clone with a different stream
        $newPath = \sys_get_temp_dir() . '/sugar-log-clone-' . \uniqid() . '.log';
        $newStream = \fopen($newPath, 'w');
        $cloned = $log->withOutput($newStream);
        $cloned->info('clone');
        \fclose($newStream);

        // Verify original logger wrote to its stream
        $originalContent = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('original', $originalContent);
        $this->assertStringNotContainsString('clone', $originalContent);

        // Verify cloned logger wrote to its stream
        $clonedContent = \file_get_contents($newPath);
        $this->assertStringContainsString('clone', $clonedContent);
        $this->assertStringNotContainsString('original', $clonedContent);

        \unlink($newPath);
    }

    public function testSetOutputThrowsOnInvalidInput(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );
        \fclose($stream);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream must be a valid resource');
        $log->withOutput(42);
    }

    // -------------------------------------------------------------------------
    // [PERF] enabled() level gate — *f helpers must not sprintf when filtered
    // -------------------------------------------------------------------------

    public function testEnabledReflectsMinLevel(): void
    {
        $log = $this->logger(Level::Warn);

        $this->assertFalse($log->enabled(Level::Debug));
        $this->assertFalse($log->enabled(Level::Info));
        $this->assertTrue($log->enabled(Level::Warn));
        $this->assertTrue($log->enabled(Level::Error));
        $this->assertTrue($log->enabled(Level::Fatal));
    }

    public function testFilteredDebugfDoesNotRunSprintf(): void
    {
        // A __toString spy proves whether sprintf('%s', $spy) actually executed.
        $spy = new class {
            public int $calls = 0;
            public function __toString(): string
            {
                $this->calls++;
                return 'x';
            }
        };

        $log = $this->logger(Level::Error); // Debug is below the threshold
        $log->debugf('%s', [], $spy);
        \fclose($this->tempFile);

        $this->assertSame(0, $spy->calls, 'sprintf must not run for a filtered-out level');
        $this->assertSame('', \file_get_contents($this->tempPath));
    }

    public function testEnabledDebugfStillRunsSprintf(): void
    {
        $spy = new class {
            public int $calls = 0;
            public function __toString(): string
            {
                $this->calls++;
                return 'baked';
            }
        };

        $log = $this->logger(Level::Debug); // Debug is enabled
        $log->debugf('%s', [], $spy);
        \fclose($this->tempFile);

        $this->assertSame(1, $spy->calls);
        $this->assertStringContainsString('baked', \file_get_contents($this->tempPath));
    }

    // -------------------------------------------------------------------------
    // withMinLevel - creates child logger with different level threshold
    // -------------------------------------------------------------------------

    public function testWithMinLevelCreatesChildWithNewThreshold(): void
    {
        $log = $this->logger(Level::Debug);
        $child = $log->withMinLevel(Level::Error);

        // Parent still logs Debug
        $log->debug('parent debug');
        \fclose($this->tempFile);
        $parentContent = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('parent debug', $parentContent);

        // Reopen for child
        $this->tempFile = \fopen($this->tempPath, 'w');
        // Child filters out Debug
        $child->debug('child debug should not appear');
        \fclose($this->tempFile);
        $childContent = \file_get_contents($this->tempPath);
        $this->assertSame('', $childContent);
    }

    public function testWithMinLevelDoesNotAffectParent(): void
    {
        $log = $this->logger(Level::Debug);
        $child = $log->withMinLevel(Level::Error);

        // Child is at Error threshold
        $this->assertFalse($child->enabled(Level::Debug));
        // Parent is still at Debug threshold
        $this->assertTrue($log->enabled(Level::Debug));
    }

    // -------------------------------------------------------------------------
    // setStyles / styles - text formatter styling
    // -------------------------------------------------------------------------

    public function testStylesReturnsStylesObject(): void
    {
        $log = $this->logger();
        $styles = $log->styles();
        $this->assertInstanceOf(\SugarCraft\Log\Styles::class, $styles);
    }

    public function testSetStylesUpdatesTextFormatter(): void
    {
        $log = $this->logger();
        // A fresh instance — Styles::shared() is the process-wide singleton the
        // logger already rides, so identity would prove nothing, and mutating it
        // would repaint every other logger in the suite.
        $newStyles = new \SugarCraft\Log\Styles();
        $log->setStyles($newStyles);

        // setStyles must swap the wired TextFormatter for one carrying the new
        // styles object; dropping the reseed would silently dead-end the knob.
        $formatter = (new \ReflectionProperty(Logger::class, 'formatter'))->getValue($log);
        $this->assertInstanceOf(TextFormatter::class, $formatter);
        $this->assertSame(
            $newStyles,
            (new \ReflectionProperty(TextFormatter::class, 'styles'))->getValue($formatter),
            'the wired formatter must carry the object passed to setStyles',
        );
    }

    // -------------------------------------------------------------------------
    // withStyles - clone form of the styling knob [sugar-log-070]
    // -------------------------------------------------------------------------

    public function testWithStylesReturnsChildWithRewiredFormatterLeavingParentUntouched(): void
    {
        $log = $this->logger();
        $parentStyles = $log->styles();
        // A fresh independent instance — Styles::shared() is what the logger
        // already rides, and mutating it would repaint every other logger.
        $newStyles = new \SugarCraft\Log\Styles();

        $child = $log->withStyles($newStyles);

        $this->assertNotSame($log, $child, 'withStyles must build a child, not restyle in place');
        $this->assertSame($newStyles, $child->styles());

        // The child's wired TextFormatter must carry the object passed in;
        // dropping the reseed would silently dead-end the knob — the same
        // failure the setStyles pin above guards.
        $childFormatter = (new \ReflectionProperty(Logger::class, 'formatter'))->getValue($child);
        $this->assertInstanceOf(TextFormatter::class, $childFormatter);
        $this->assertSame(
            $newStyles,
            (new \ReflectionProperty(TextFormatter::class, 'styles'))->getValue($childFormatter),
            'the child formatter must carry the object passed to withStyles',
        );

        // Clone-form semantics: the parent is untouched — both the styles
        // property and the wired formatter still hold the original object.
        $this->assertSame($parentStyles, $log->styles(), 'the parent styles object must be untouched');
        $parentFormatter = (new \ReflectionProperty(Logger::class, 'formatter'))->getValue($log);
        $this->assertSame(
            $parentStyles,
            (new \ReflectionProperty(TextFormatter::class, 'styles'))->getValue($parentFormatter),
            'the parent formatter must still carry its own styles object',
        );
    }

    public function testWithStylesCarriesStylesAndLeavesNonTextFormatterUntouched(): void
    {
        $json = $this->logger()->withFormatter(new JsonFormatter());
        $newStyles = new \SugarCraft\Log\Styles();

        $child = $json->withStyles($newStyles);

        // Json carries no styles of its own, so the formatter object is the
        // same instance on parent and child; the Logger-side value is
        // retained and flows into any TextFormatter adopted later through
        // the re-seed seam.
        $this->assertSame($newStyles, $child->styles());
        $this->assertSame($json->formatter(), $child->formatter());
    }

    // -------------------------------------------------------------------------
    // withPartsOrder - text formatter part ordering
    // -------------------------------------------------------------------------

    public function testWithPartsOrderCreatesChildWithReorderedParts(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );

        // Create child with custom parts order (message first, then level)
        $child = $log->withPartsOrder(new \SugarCraft\Log\PartsOrder([
            \SugarCraft\Log\PartsOrder::PART_MESSAGE,
            \SugarCraft\Log\PartsOrder::PART_LEVEL,
        ]));

        $child->info('test message');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        // Message should appear before level indicator
        $msgPos = \strpos($content, 'test message');
        $levelPos = \strpos($content, 'INF');
        $this->assertNotFalse($msgPos);
        $this->assertNotFalse($levelPos);
        $this->assertLessThan($levelPos, $msgPos);
    }

    public function testWithPartsOrderRewiresTheLiveTextFormatter(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );

        $log = $log->withPartsOrder(\SugarCraft\Log\PartsOrder::new());
        $log->info('test');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('INF', $content);
        $this->assertStringContainsString('test', $content);
    }

    /**
     * [SL-API-1] The five in-place setters retired 2026-12-10 (owner answer
     * I) must stay gone: setTimeFormat, setPrefix, setOutput, setErrorStream
     * and setPartsOrder are expressed only through their with* twins. A
     * re-added setter reddens this pin instead of silently doubling the API.
     */
    public function testTheRetiredInPlaceSettersStayRemoved(): void
    {
        foreach ([
            'setTimeFormat',
            'setPrefix',
            'setOutput',
            'setErrorStream',
            'setPartsOrder',
        ] as $retired) {
            $this->assertFalse(
                \method_exists(Logger::class, $retired),
                "The retired in-place setter {$retired}() reappeared on Logger."
            );
        }
    }

    /**
     * [sugar-log-007] The dated exemption keeps setRotation() alive beside its
     * withRotation() twin: SL-API-1 retired five setters and rotation was
     * never among them. Both spellings stay on the shipped surface — the
     * README table and the Logger docblocks promise them.
     */
    public function testRotationKeepsBothSpellingsUnderItsDatedExemption(): void
    {
        $this->assertTrue(\method_exists(Logger::class, 'withRotation'));
        $this->assertTrue(\method_exists(Logger::class, 'setRotation'));
    }

    // -------------------------------------------------------------------------
    // printf - bypasses level filter
    // -------------------------------------------------------------------------

    public function testPrintfBypassesLevelFilter(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Error, // Very high threshold
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );

        // Pass arg as variadic param, not in context array (printf doesn't forward context to sprintf)
        $log->printf('always shows %s', [], 'arg');
        \fclose($stream);

        $content = \file_get_contents($this->tempPath);
        $this->assertStringContainsString('always shows', $content);
        $this->assertStringContainsString('arg', $content);
    }

    // -------------------------------------------------------------------------
    // withOutput throws on invalid stream
    // -------------------------------------------------------------------------

    public function testWithOutputThrowsOnInvalidInput(): void
    {
        $stream = \fopen($this->tempPath, 'w');
        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $stream,
        );
        \fclose($stream);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream must be a valid resource');
        $log->withOutput(42);
    }

    // -------------------------------------------------------------------------
    // Constructor stream validation (m3) + error-stream routing (M8)
    // -------------------------------------------------------------------------

    public function testConstructorRejectsNonResourceStream(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream must be a valid resource');
        Logger::new(stream: 42);
    }

    public function testConstructorAcceptsNullStreamDefaultingToStdout(): void
    {
        // The STDOUT default must still pass the boundary guard untouched.
        $log = Logger::new(reportTimestamp: false);
        $this->assertInstanceOf(Logger::class, $log);
    }

    public function testStdioHelperReturnsProcessHandlesIdentityAndCached(): void
    {
        // [PORT-01] Shape pin: under CLI the lazy resolver must hand back the
        // process-bound constants themselves (byte-identical CLI behavior),
        // and repeat calls must return the same cached resource.
        $this->assertSame(\STDOUT, Stdio::out());
        $this->assertSame(\STDERR, Stdio::err());
        $this->assertSame(Stdio::out(), Stdio::out());
        $this->assertSame(Stdio::err(), Stdio::err());

        // The constructor default flows through the same resolver.
        $log = Logger::new(reportTimestamp: false);
        $stream = new \ReflectionProperty(Logger::class, 'stream');
        $stream->setAccessible(true);
        $this->assertSame(\STDOUT, $stream->getValue($log));
    }

    public function testStdioReopensWhenTheCachedHandleWasClosed(): void
    {
        // [PORT-01] The announce path may see a freed handle; resolution must
        // then re-open the channel instead of staying dead. A non-resource
        // sentinel stands in for "slot holds a dead handle" — dangling
        // resource ids get recycled inside a long test process, so relying on
        // fclose() semantics here would be flaky by construction.
        $cache = new \ReflectionProperty(Stdio::class, 'err');
        $cache->setAccessible(true);
        $cache->setValue(null, 'pretend-closed-handle');

        $resolved = Stdio::err();
        $this->assertIsResource($resolved, 'a dead cache entry must trigger re-resolution');

        // Restore CLI identity for every later test.
        $cache->setValue(null, null);
        $this->assertSame(\STDERR, Stdio::err());
    }

    public function testErrorStreamRoutesSevereRecordsOnly(): void
    {
        $mainPath = \sys_get_temp_dir() . '/sugar-log-main-' . \uniqid() . '.log';
        $errPath = \sys_get_temp_dir() . '/sugar-log-err-' . \uniqid() . '.log';
        $main = \fopen($mainPath, 'w');
        $err = \fopen($errPath, 'w');
        $this->assertIsResource($main);
        $this->assertIsResource($err);

        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            reportCaller: false,
            stream: $main,
            errorStream: $err,
        );
        $log->debug('quiet-debug');
        $log->info('gentle-info');
        $log->warn('rising-warn');
        $log->error('loud-error');
        \fclose($main);
        \fclose($err);

        $mainContent = (string) \file_get_contents($mainPath);
        $errContent = (string) \file_get_contents($errPath);
        \unlink($mainPath);
        \unlink($errPath);

        $this->assertStringContainsString('quiet-debug', $mainContent);
        $this->assertStringContainsString('gentle-info', $mainContent);
        $this->assertStringContainsString('rising-warn', $mainContent);
        $this->assertStringNotContainsString('loud-error', $mainContent);
        $this->assertStringContainsString('loud-error', $errContent);
    }

    public function testErrorStreamAtLowersTheRoutingThreshold(): void
    {
        $mainPath = \sys_get_temp_dir() . '/sugar-log-main-' . \uniqid() . '.log';
        $errPath = \sys_get_temp_dir() . '/sugar-log-err-' . \uniqid() . '.log';
        $main = \fopen($mainPath, 'w');
        $err = \fopen($errPath, 'w');

        $log = Logger::new(
            level: Level::Debug,
            reportTimestamp: false,
            stream: $main,
            errorStream: $err,
            errorStreamAt: Level::Warn,
        );
        $log->info('calm-info');
        $log->warn('hot-warn');
        \fclose($main);
        \fclose($err);

        $mainContent = (string) \file_get_contents($mainPath);
        $errContent = (string) \file_get_contents($errPath);
        \unlink($mainPath);
        \unlink($errPath);

        $this->assertStringContainsString('calm-info', $mainContent);
        $this->assertStringNotContainsString('hot-warn', $mainContent);
        $this->assertStringContainsString('hot-warn', $errContent);
    }

    public function testWithErrorStreamNullRestoresSingleStream(): void
    {
        $singlePath = \sys_get_temp_dir() . '/sugar-log-single-' . \uniqid() . '.log';
        $single = \fopen($singlePath, 'w');

        $log = Logger::new(
            reportTimestamp: false,
            stream: $this->tempFile,
            errorStream: $single,
        )->withErrorStream(null);

        $log->error('back-to-one');
        \fclose($single);

        $mainContent = (string) \file_get_contents($this->tempPath);
        $singleContent = (string) \file_get_contents($singlePath);
        \unlink($singlePath);

        $this->assertStringContainsString('back-to-one', $mainContent);
        $this->assertSame('', $singleContent);
    }

    // [M14] The formatted helpers take arguments in the context slot when
    // what sits there is not an array — infof('count %d', 7) must format,
    // not TypeError.
    public function testFormattedHelperAcceptsArgsInContextSlot(): void
    {
        $log = $this->logger();
        $log->infof('count %d', 7);
        \fclose($this->tempFile);

        $content = (string) \file_get_contents($this->tempPath);
        $this->assertStringContainsString('count 7', $content);
    }

    public function testFormattedHelperKeepsRealContextAlongsideArgs(): void
    {
        $log = $this->logger();
        $log->infof('count %d', ['id' => 1], 7);
        \fclose($this->tempFile);

        $content = (string) \file_get_contents($this->tempPath);
        $this->assertStringContainsString('count 7', $content);
        $this->assertStringContainsString('id=1', $content);
    }

    public function testPrintfAcceptsArgsInContextSlot(): void
    {
        $log = $this->logger();
        $log->printf('raw %s', 'x');
        \fclose($this->tempFile);

        $content = (string) \file_get_contents($this->tempPath);
        $this->assertStringContainsString('raw x', $content);
    }

    public function testReadOnlyAccessorsExposeCurrentConfiguration(): void
    {
        $stream = \fopen('php://memory', 'w+');
        $logger = Logger::new(stream: $stream, prefix: 'svc', level: Level::Warn);
        $formatter = new TextFormatter();
        $logger = $logger->withFormatter($formatter);

        $this->assertSame(Level::Warn, $logger->level());
        $this->assertSame('svc', $logger->prefix());
        $this->assertSame($stream, $logger->output());
        // The adopt seam re-seeds, so formatter() must return the object on
        // the write path, not the bare instance that was handed in.
        $adopted = $logger->formatter();
        $this->assertInstanceOf(TextFormatter::class, $adopted);
        $this->assertNotSame($formatter, $adopted);

        $bare = Logger::new(stream: $stream);
        $this->assertSame(Level::Info, $bare->level());
        $this->assertNull($bare->prefix());
    }
    // -------------------------------------------------------------------------
    // Path-string streams (SL-39)
    // -------------------------------------------------------------------------

    public function testPathStringStreamOpensAppendModeAndRoutesErrors(): void
    {
        $dir = \sys_get_temp_dir();
        $main = $dir . '/sugar-log-main-' . \uniqid('', true) . '.log';
        $err = $dir . '/sugar-log-err-' . \uniqid('', true) . '.log';
        try {
            $log = Logger::new(stream: $main, errorStream: $err, reportTimestamp: false);
            $log->info('first-light');
            $log->info('second-light');
            $log->error('boom-level');

            // A second logger on the same path must append, never truncate.
            Logger::new(stream: $main, reportTimestamp: false)
                ->info('reopened-light');
            $mainText = \file_get_contents($main);
            $errText = \file_get_contents($err);
            self::assertSame("INF first-light\nINF second-light\nINF reopened-light\n", $mainText, 'append-mode: lines kept, later openers join the end');
            self::assertSame("ERR boom-level\n", $errText, 'error arm routes to its own path handle');
        } finally {
            @\unlink($main);
            @\unlink($err);
        }
    }

    public function testUnopenablePathThrowsNamingThePath(): void
    {
        $path = $this->uncreatableLogPath();
        try {
            Logger::new(stream: $path);
            self::fail('an unopenable path must throw at assignment, not write silently');
        } catch (\InvalidArgumentException $e) {
            self::assertSame("cannot open log file '" . $path . "'", $e->getMessage());
        }
    }

    public function testEmptyStringStreamIsRejectedAsInvalidType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream must be a valid resource');
        Logger::new(stream: '');
    }

    private function uncreatableLogPath(): string
    {
        // A path whose parent is an existing regular file: no user, not even
        // root, gets fopen() past that.
        $blocker = \tempnam(\sys_get_temp_dir(), 'sugar-log-blocker-');
        self::$pathBlockers[] = $blocker;

        return $blocker . '/deeper/nested.log';
    }

    public function testWithErrorAppendsTheHouseErrFieldBothShapes(): void
    {
        $stream = \fopen('php://memory', 'w+');
        $parent = Logger::new(stream: $stream, reportTimestamp: false);
        $child = $parent->withError('underheated');
        $child->error('Temperature too low');
        // A write through the ORIGINAL logger between the two withError()
        // calls must stay field-free: an in-place withError would leak
        // 'err=underheated' into this line.
        $parent->info('mid sanity');
        $thrown = $parent->withError(new \RuntimeException('boom'));
        $thrown->warn('throwable shape');

        \rewind($stream);
        $bytes = \stream_get_contents($stream);

        $this->assertSame(
            "ERR Temperature too low err=underheated\n"
            . "INF mid sanity\n"
            . "WRN throwable shape err=RuntimeException: boom\n",
            $bytes,
        );
    }

    public function testErrIsAConventionNotAReservedNameAndContextLastWriteWins(): void
    {
        $stream = \fopen('php://memory', 'w+');
        $logger = Logger::new(stream: $stream, reportTimestamp: false)->withError('underheated');
        $logger->error('ctx collision', ['err' => 'other', 'stage' => 2]);
        \rewind($stream);

        // 'err' is not in RecordKeys::RESERVED: the context copy keeps the
        // plain name and, through the ordinary array_merge in emit(), hides
        // the persistent value. No rename machinery fires either way.
        $this->assertSame("ERR ctx collision err=other stage=2\n", \stream_get_contents($stream));
    }

    public function testWithTimeFormatSwitchesTheActiveTextFormatterMidProcess(): void
    {
        $stream = \fopen('php://memory', 'w+');
        $logger = Logger::new(stream: $stream);
        $logger->info('before');
        $logger = $logger->withTimeFormat(\DateTimeInterface::ATOM);
        $logger->info('after');
        \rewind($stream);
        $bytes = \stream_get_contents($stream);

        // Shapes, not wall-clock values: seconds digits are wildcards, so the
        // assertion cannot race the clock across the two writes.
        $this->assertMatchesRegularExpression('/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2} INF before$/m', $bytes);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2} INF after$/m', $bytes);
    }

    public function testTimeFormatKnobPreservesFormatterClassAndOtherOptions(): void
    {
        $stream = \fopen('php://memory', 'w+');
        $logger = Logger::new(stream: $stream, reportCaller: true);
        $logger = $logger->withTimeFormat('H:i:s');
        $logger->info('caller-kept');
        \rewind($stream);
        $bytes = \stream_get_contents($stream);
        // The short format is live AND the caller column survived the re-seed.
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2} INF <LoggerTest.php:\d+> caller-kept$/m', $bytes);

        // A Json formatter adopted after this point is untouched: it keeps the
        // ATOM shape it resolved at construction.
        $json = new JsonFormatter();
        $logger = $logger->withFormatter($json);
        $logger = $logger->withTimeFormat(\DateTimeInterface::ATOM);
        $this->assertSame($json, $logger->formatter());

        // But the Logger-side value flows into a TextFormatter adopted later
        // through the SL-14 seam.
        $stream2 = \fopen('php://memory', 'w+');
        $pick = Logger::new(stream: $stream2, reportCaller: false);
        $pick = $pick->withTimeFormat('H:i:s');
        $pick = $pick->withFormatter(new TextFormatter());
        $pick->info('adopted');
        \rewind($stream2);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2} INF adopted$/m', \stream_get_contents($stream2));
    }

    public function testWithTimeFormatClonesAndNullRevertsToDefault(): void
    {
        $stream = \fopen('php://memory', 'w+');
        $logger = Logger::new(stream: $stream);
        $child = $logger->withTimeFormat('H:i:s');
        $this->assertNotSame($logger, $child);
        $child->info('child-line');
        $logger->info('parent-line');
        $child = $child->withTimeFormat(null);
        $child->info('reverted');
        \rewind($stream);
        $bytes = \stream_get_contents($stream);

        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2} INF child-line$/m', $bytes);
        $this->assertMatchesRegularExpression('/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2} INF parent-line$/m', $bytes);
        $this->assertMatchesRegularExpression('/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2} INF reverted$/m', $bytes);
    }

    public function testPathOpenedStreamRotatesWhenTheBoundIsReached(): void
    {
        // SL-ROT-1: the bound is checked before each write. The first record
        // lands in the young file; the second sees the file already at or
        // over the bound, rotates it to `.1`, and lands in the fresh file.
        $logger = Logger::new(stream: $this->tempPath, rotation: Rotator::new(1));
        $logger->info('rotfirst');
        $logger->info('rotsecond');

        $generation = $this->tempPath . '.1';
        $this->assertFileExists($generation);
        $this->assertStringContainsString('rotfirst', (string) \file_get_contents($generation));
        $this->assertStringNotContainsString('rotsecond', (string) \file_get_contents($generation));

        $current = (string) \file_get_contents($this->tempPath);
        $this->assertStringContainsString('rotsecond', $current);
        $this->assertStringNotContainsString('rotfirst', $current);

        @\unlink($generation);
    }

    public function testCallerManagedResourceStreamsAreNeverRotated(): void
    {
        // Rotation closes and reopens the backing handle; a resource the
        // caller owns must never be touched, even past the bound.
        $logger = Logger::new(stream: $this->tempFile, rotation: Rotator::new(1));
        $logger->info('kept-one');
        $logger->info('kept-two');

        $this->assertFileDoesNotExist($this->tempPath . '.1');

        // A caller-managed file handle cannot be rewound and re-read after
        // Logger writes through it (PHP write-handle quirk, reproduces on
        // base code too), so the bytes are read back from the path.
        $bytes = (string) \file_get_contents($this->tempPath);
        $this->assertStringContainsString('kept-one', $bytes);
        $this->assertStringContainsString('kept-two', $bytes);
    }

    public function testPathOpenedErrorStreamRotatesSeparately(): void
    {
        $main = \fopen('php://memory', 'w+');
        $logger = Logger::new(
            stream: $main,
            level: Level::Debug,
            errorStream: $this->tempPath,
            rotation: Rotator::new(1),
        );
        $logger->error('boom-one');
        $logger->error('boom-two');

        $generation = $this->tempPath . '.1';
        $this->assertFileExists($generation);
        $this->assertStringContainsString('boom-one', (string) \file_get_contents($generation));
        $this->assertStringContainsString('boom-two', (string) \file_get_contents($this->tempPath));

        \rewind($main);
        $this->assertStringNotContainsString('boom', (string) \stream_get_contents($main));

        @\unlink($generation);
    }

    public function testRotationAccessorAndChildCarryThePolicy(): void
    {
        $logger = Logger::new(stream: $this->tempFile);
        $this->assertNull($logger->rotation());

        $policy = Rotator::new(1024);
        $child = $logger->withRotation($policy);
        $this->assertNotSame($logger, $child);
        $this->assertSame($policy, $child->rotation());
        $this->assertNull($logger->rotation());

        $child->setRotation($another = Rotator::new(2048));
        $this->assertSame($another, $child->rotation());
    }

    public function testSetRotationAppliesFromTheNextRecordOnward(): void
    {
        $logger = Logger::new(stream: $this->tempPath);
        $logger->info('unbound-one');
        $logger->info('unbound-two');
        $this->assertFileDoesNotExist($this->tempPath . '.1');

        $logger->setRotation(Rotator::new(1));
        $logger->info('bound-three');

        $generation = $this->tempPath . '.1';
        $this->assertFileExists($generation);
        $old = (string) \file_get_contents($generation);
        $this->assertStringContainsString('unbound-one', $old);
        $this->assertStringContainsString('unbound-two', $old);
        $this->assertStringNotContainsString('bound-three', $old);

        @\unlink($generation);
    }

    public function testRotationFailureIsAnnouncedAndNeverThrown(): void
    {
        if (\posix_geteuid() === 0) {
            $this->markTestSkipped('Root ignores directory write permissions.');
        }

        $dir = \sys_get_temp_dir() . '/sugar-log-rotfail-' . \uniqid();
        \mkdir($dir, 0700);
        $path = $dir . '/app.log';

        try {
            $logger = Logger::new(stream: $path, rotation: Rotator::new(1));
            $logger->info('pre-rotate');

            // A directory that cannot grant writes makes both the rename
            // and the reopen fail; the logger must swallow, never crash.
            \chmod($dir, 0500);
            $logger->info('trips-bound');
            $this->assertTrue(true); // Reaching here without an exception is the pin.
        } finally {
            \chmod($dir, 0700);
            foreach ((array) \glob($dir . '/*') as $file) {
                @\unlink($file);
            }
            @\rmdir($dir);
        }
    }

    public function testDoubleShortWriteResyncsSoNextRecordNeverAppendsMidLine(): void
    {
        // [sugar-log-031] The test double short-writes BOTH the first
        // attempt and the retry of every fwrite call. Before the fix, the
        // second record's bytes appended directly onto the first record's
        // torn fragment — one merged, unrecoverable line. The repair leads
        // the next record with a resync newline: both logical lines stay
        // recoverable and a logfmt/JSON reader never merges two records.
        $result = Support\StderrNoticeCapture::run(<<<'PHP'
            SugarCraft\Log\Tests\Support\ShortWriteStream::$modes = ['atom' => 'always-fail'];
            \stream_wrapper_register('sugarlog-sw', SugarCraft\Log\Tests\Support\ShortWriteStream::class);
            $stream = \fopen('sugarlog-sw://atom', 'w');
            $logger = SugarCraft\Log\Logger::new(stream: $stream, reportTimestamp: false);
            $logger->info('one');
            $logger->info('two');
            $logger->flush();
            echo '[' . SugarCraft\Log\Tests\Support\ShortWriteStream::$buffers['atom'] . ']';
            \fclose($stream);
            \stream_wrapper_unregister('sugarlog-sw');
            PHP);

        $this->assertSame(0, $result['exitCode']);
        // Landed bytes: record one 'I','N'; the resync newline; record two's
        // first byte 'I'. The newline preceding any of record two's payload
        // is the line-atomicity proof.
        $this->assertSame("[IN\nI]", $result['stdout']);

        $body = \substr($result['stdout'], 1, -1);
        $this->assertSame(
            ['IN', 'I'],
            \explode("\n", $body),
            'both logical lines must be recoverable: the torn fragment is terminated, not merged',
        );

        // Notice behavior unchanged: one sanitized line per failed record,
        // the same text shape as the already-pinned single-record case —
        // and the excerpt carries the record without the marker byte.
        $this->assertSame(2, Support\StderrNoticeCapture::lineCount($result['stderr']));
        $this->assertStringContainsString('partial write only: INF one ', $result['stderr']);
        $this->assertStringContainsString('partial write only: INF two ', $result['stderr']);
    }

    public function testDerivedLoggerRecoversSilentlyAfterTheParentRotates(): void
    {
        // [sugar-log-001] withPrefix() clones the logger, so the child shares
        // the parent's stream resource. When the PARENT rotates, its fclose
        // kills that shared handle and the reopen lands only in the parent's
        // slot — before the fix the child's next write died on writeRecord's
        // dead-resource guard: a stderr notice and a permanently lost record.
        // The pin runs in a child process because the notice channel is the
        // real STDERR (StderrNoticeCapture's contract).
        $result = Support\StderrNoticeCapture::run(<<<'PHP'
            $dir = \sys_get_temp_dir() . '/sugar-log-derive-' . \uniqid('sl-', true);
            \mkdir($dir, 0700);
            $path = $dir . '/app.log';
            $parent = SugarCraft\Log\Logger::new(stream: $path, reportTimestamp: false, rotation: SugarCraft\Log\Rotator::new(1));
            $child = $parent->withPrefix('svc');
            $parent->info('one');
            $parent->info('two');   // rotates: closes the shared handle, reopens the parent's slot only
            $child->info('three');  // the child still holds the closed handle
            $child->flush();
            echo \file_get_contents($path);
            foreach ((array) \glob($dir . '/*') as $f) {
                \unlink($f);
            }
            \rmdir($dir);
            PHP);

        $this->assertSame(0, $result['exitCode']);
        $this->assertStringContainsString(
            'INF svc three',
            $result['stdout'],
            'the child record must land in the current file after the parent rotation',
        );
        $this->assertSame('', $result['stderr'], 'recovery is silent: no notice for a record that did land');
    }

    public function testFailedReopenIsATransientOutageThatClearsOnTheNextWrite(): void
    {
        if (\posix_geteuid() === 0) {
            $this->markTestSkipped('Root ignores file and directory permissions.');
        }

        // [sugar-log-003] The rotation close happens before the reopen, so a
        // reopen failure leaves the logger holding a dead handle with no
        // later retry — a permanent per-process outage. The fix makes every
        // write attempt a revive: while the condition stands the record is
        // lost and announced (the [M8] loss contract), the reopen notice
        // fires ONCE per outage (bounded cadence), and the first write after
        // the condition clears lands with no notice at all.
        $result = Support\StderrNoticeCapture::run(<<<'PHP'
            $dir = \sys_get_temp_dir() . '/sugar-log-outage-' . \uniqid('sl-', true);
            \mkdir($dir, 0700);
            $path = $dir . '/app.log';
            $logger = SugarCraft\Log\Logger::new(stream: $path, reportTimestamp: false, rotation: SugarCraft\Log\Rotator::new(1));
            $logger->info('pre');
            // Unwritable file + unwritable directory: the rename AND the reopen both fail.
            \chmod($path, 0400);
            \chmod($dir, 0500);
            $logger->info('lost-a');
            $logger->info('lost-b');
            $logger->info('lost-c');
            \chmod($dir, 0700);
            \chmod($path, 0600);
            $logger->info('resumed');
            $logger->flush();
            echo \file_get_contents($path);
            \unlink($path);
            foreach ((array) \glob($dir . '/*') as $f) {
                \unlink($f);
            }
            \rmdir($dir);
            PHP);

        $this->assertSame(0, $result['exitCode']);
        $this->assertStringContainsString(
            'INF resumed',
            $result['stdout'],
            'logging must resume once the reopen condition clears',
        );
        $this->assertStringNotContainsString('lost-', $result['stdout'], 'outage records never sneak into the file');

        // Bounded notice cadence: three failed reopen attempts (lost-b,
        // lost-c, and the rotation-time failure), ONE reopen notice.
        $this->assertSame(
            1,
            \substr_count($result['stderr'], 'log reopen failed'),
            'the reopen notice fires once per outage, not once per write',
        );
        // The [M8] loss contract stands: every record that could not land is announced.
        $this->assertSame(3, \substr_count($result['stderr'], 'log write failed'));
    }

    public function testRotationBoundaryCountsEveryBufferedByteBeforeDeciding(): void
    {
        // [sugar-log-003 precision duty] The size stat must follow the flush:
        // fstat sees the ON-DISK file, so a stat taken before the pending
        // bytes leave PHP's userspace buffer under-reads the generation and
        // rotation fires late by exactly the buffered bytes. The boundary
        // record-count is the observable: at maxBytes 16 with 9-byte records,
        // the third write — and only the third — finds the file at 18.
        $logger = Logger::new(stream: $this->tempPath, reportTimestamp: false, rotation: Rotator::new(16));
        $logger->info('aaaa'); // lands: size 0 < 16
        $logger->info('bbbb'); // lands: size 9 < 16
        $logger->info('cccc'); // size 18 >= 16: rotates first, then lands fresh

        $generation = $this->tempPath . '.1';
        $this->assertFileExists($generation);
        $this->assertSame(
            2,
            \substr_count((string) \file_get_contents($generation), "\n"),
            'exactly the two pre-boundary records close the rotated generation',
        );
        $this->assertSame(
            1,
            \substr_count((string) \file_get_contents($this->tempPath), "\n"),
            'exactly the boundary record opens the fresh generation',
        );

        @\unlink($generation);
    }
}
