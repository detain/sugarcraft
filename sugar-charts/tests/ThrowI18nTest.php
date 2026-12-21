<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SugarCraft\Charts\Aggregation\BucketByTime;
use SugarCraft\Charts\Aggregation\MovingAverage;
use SugarCraft\Charts\Aggregation\Resample;
use SugarCraft\Charts\Lang;
use SugarCraft\Charts\MarkLine;
use SugarCraft\Charts\OHLC\Candle;
use SugarCraft\Charts\Support\Range;
use SugarCraft\Core\I18n\T;

/**
 * sugar-charts-061: user-visible domain refusals must carry translated
 * strings (routed through Lang::t), while the wording stays stable under
 * the default 'en' locale so existing message pins keep holding.
 *
 * sugar-charts-STEP-135 (SC-DD04, adjudicated path (b)): the routing law is
 * now enforced by a tree-wide scan instead of a hand-picked file list. Every
 * raw English refusal that survives on disk is rostered below into one of
 * the four families carved out in {@see Lang}'s convention docblock, and the
 * scan fails in both directions — a new raw throw outside the roster is red,
 * and so is a rostered line whose throw has since been localized or deleted.
 * Declared allowance is the point: the mixing stops being silent.
 */
final class ThrowI18nTest extends TestCase
{
    /**
     * @return array<string, array{0: callable, 1: string}>
     */
    public static function refusalProvider(): array
    {
        return [
            'range.min-exceeds-max' => [
                static fn () => Range::pin(10.0, 5.0, 'y'),
                'Invalid y range: min (10) must not exceed max (5)',
            ],
            'range.lone-pin-excludes-data' => [
                static fn () => Range::resolve(20.0, null, 0.0, 10.0, 'x'),
                'Invalid x range: min (20) must not exceed max (10) — a lone pinned end that excludes the whole data set leaves no drawable domain',
            ],
            'ohlc.high-below-low' => [
                static fn () => new Candle(1.0, 2.0, 5.0, 3.0),
                'Invalid OHLC bar: high (2) must not be below low (5)',
            ],
            'markline.empty-dataset' => [
                static fn () => MarkLine::fromDataset([], MarkLine::MIN),
                'Cannot derive MarkLine from empty dataset',
            ],
            'markline.invalid-type' => [
                static fn () => MarkLine::fromDataset([1.0, 2.0], 'median'),
                'Invalid MarkLine type: median (expected one of: min, max, average)',
            ],
            'movingaverage.window-positive' => [
                static fn () => MovingAverage::simple(0),
                'Window size must be > 0, got 0',
            ],
            'movingaverage.alpha-range' => [
                static fn () => MovingAverage::ema(3, [1.0, 2.0], 5.0),
                'EMA alpha must be in (0, 1], got 5',
            ],
            'bucketbytime.interval-positive' => [
                static fn () => BucketByTime::sum(0),
                'Bucket interval must be > 0, got 0',
            ],
            'resample.interval-positive' => [
                static fn () => Resample::new(0),
                'Target interval must be > 0, got 0',
            ],
        ];
    }

    /**
     * @dataProvider refusalProvider
     */
    public function testRefusalCarriesTheRoutedEnglishWording(callable $fire, string $exact): void
    {
        try {
            $fire();
            self::fail('expected refusal: ' . $exact);
        } catch (InvalidArgumentException $e) {
            self::assertSame($exact, $e->getMessage());
        }
    }

    /**
     * @dataProvider refusalProvider
     */
    public function testRefusalNeverLeaksTheTranslationKey(callable $fire, string $exact): void
    {
        try {
            $fire();
            self::fail('expected refusal');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString('charts.', $e->getMessage());
            // An unregistered namespace renders the raw dotted key — the
            // phrasing above proves the catalog answered instead.
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testGermanLocaleTranslatesTheRoutedRefusals(): void
    {
        T::setLocale('de');
        try {
            try {
                new Candle(1.0, 2.0, 5.0, 3.0);
                self::fail('expected refusal');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('darf nicht unter', $e->getMessage());
            }
            try {
                MovingAverage::simple(0);
                self::fail('expected refusal');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('Fenstergröße muss > 0 sein, erhalten 0', $e->getMessage());
            }
            try {
                MarkLine::fromDataset([], MarkLine::MIN);
                self::fail('expected refusal');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('leeren Datensatz', $e->getMessage());
            }
        } finally {
            T::setLocale('en');
        }
    }

    public function testAllSixteenLocalesCarryTheNewKeys(): void
    {
        $keys = [
            'range.min_exceeds_max',
            'range.pinned_min_exceeds_max',
            'ohlc.high_below_low',
            'markline.empty_dataset',
            'markline.invalid_type',
            'movingaverage.window_positive',
            'movingaverage.alpha_range',
            'bucketbytime.interval_positive',
            'resample.interval_positive',
        ];
        $files = glob(__DIR__ . '/../lang/*.php');
        self::assertCount(16, $files, 'sixteen locale files expected');
        foreach ($files as $f) {
            /** @var array<string, string> $catalog */
            $catalog = require $f;
            foreach ($keys as $k) {
                self::assertArrayHasKey($k, $catalog, basename($f) . ' missing ' . $k);
            }
        }
    }

    public function testPlaceholderTokensSurviveEveryLocale(): void
    {
        // i18n law: {tokens} are catalog structure, not prose — a locale
        // that dropped one would silently print un-substituted braces.
        $expect = [
            'range.min_exceeds_max' => ['{axis}', '{min}', '{max}'],
            'range.pinned_min_exceeds_max' => ['{axis}', '{min}', '{max}'],
            'ohlc.high_below_low' => ['{high}', '{low}'],
            'markline.invalid_type' => ['{type}', '{allowed}'],
            'movingaverage.window_positive' => ['{given}'],
            'movingaverage.alpha_range' => ['{given}'],
            'bucketbytime.interval_positive' => ['{given}'],
            'resample.interval_positive' => ['{given}'],
        ];
        foreach (glob(__DIR__ . '/../lang/*.php') as $f) {
            /** @var array<string, string> $catalog */
            $catalog = require $f;
            foreach ($expect as $key => $tokens) {
                foreach ($tokens as $token) {
                    self::assertStringContainsString(
                        $token,
                        $catalog[$key],
                        basename($f) . ': ' . $key . ' lost ' . $token
                    );
                }
            }
        }
        self::assertTrue(Lang::t('markline.empty_dataset') !== '', 'catalog answers');
    }

    /**
     * Every raw English refusal in src/, adjudicated into the four families
     * carved out in {@see Lang}'s convention docblock. Each line is a site's
     * own leading message literal (whitespace collapsed, capped at 64 chars),
     * so the roster travels with the file rather than with a line number, and
     * rewording a carved-out message is a deliberate roster edit.
     *
     * Census at sugar-charts-STEP-135: 45 raw sites, 63 routed ones.
     */
    private const RAW_ROSTER = [
        // Belts around the tick-ladder / cell-index arithmetic: the sentence
        // describes an impossibility inside the library's own scale machinery
        // (and one is a LogicException). A locale cannot help the developer
        // who reads it — the payload is the algorithm's domain, not UI copy.
        'belt' => [
            'Canvas/Graph.php' => [
                'Graph::niceNumbers(%s, %s): finite endpoints whose difference ov',
                'Graph::niceNumbers(%s, %s): step %.3g pushes the first tick belo',
                'Graph::niceNumbers(%s, %s): the range %.3g is too small to resol',
                'Graph::niceNumbers(%s, %s, %d): step %.3g produced more than tar',
            ],
            'Chart/NiceScale.php' => [
                'NiceScale::ceiling(%s) overflows the finite ceiling domain (max',
            ],
            'Plot/Foundation/Buffer.php' => [
                'Coordinates ($x, $y) are out of bounds',
                'Coordinates ($x, $y) are out of bounds',
            ],
            'Plot/Foundation/GradientStore.php' => [
                'Unknown gradient "%s"',
            ],
        ],
        // Private invariant helpers: the throwing method is unreachable from
        // outside its own class, so the trace names a private method no
        // application calls. testPrivateGuardSites... re-checks the visibility,
        // so widening one of these to public forces a fresh adjudication.
        'private-guard' => [
            'LineChart/LineChart.php' => [
                'dataset name',
                'dataset-point name',
                'lineStyle must be a Graph::LINE_* runeset keyed by rune name, %s',
                'lineStyle must carry exactly the %d Graph::LINE_* rune keys, %d',
            ],
            'Plot/Braille/DualSampleGraph.php' => [
                'DualSampleGraph gradient callback must return a %s or an SGR str',
                'DualSampleGraph samples must be finite',
                'Unknown DualSampleGraph family "%s" (expected braille, block, bl',
            ],
            'Plot/Chart/Donut.php' => [
                'Invalid donut segment value %s; expected a numeric value.',
            ],
            'Plot/Chart/Heatmap.php' => [
                'Heatmap label formats must carry exactly one conversion; got',
            ],
            'Plot/DistanceFade.php' => [
                'DistanceFade "%s" ramp must be a list of 101 Colors (see Gradien',
                'DistanceFade needs selectMax >= 1, got %d',
            ],
            'Plot/Foundation/NetAutoScale.php' => [
                'Direction must be "%s" or "%s", got "%s"',
            ],
            'Plot/ProcRow/ProcRowComposer.php' => [
                'ProcRowComposer columns need %d cells, row is %d',
            ],
            'Treemap/TreemapChart.php' => [
                'each treemap item needs a string label and a numeric value',
            ],
        ],
        // The chart family absorbed from sugar-dashboard (commit ec930400c9),
        // which that lib still twins under sugar-dashboard/src/Plot/**. The
        // CH-46 catalog sweep routed the library's own top-level renderers and
        // never reached this subtree; localizing it is SC-DD04's path (a) — a
        // 16-locale mint that has to move the twin in the same pass. Rostered
        // here so the family is frozen: it cannot grow by accident.
        'plot-family' => [
            'Plot/Braille/Bresenham.php' => [
                'Circle octant must be 0 (whole circle) or 1..8, got {$octant}',
            ],
            'Plot/Braille/DualSampleGraph.php' => [
                'DualSampleGraph needs width and height >= 1, got %dx%d',
            ],
            'Plot/Chart/Donut.php' => [
                'Invalid donut aspect ratio "%s"; expected a finite positive floa',
                'Unknown donut fill style "%s"; expected "%s" or "%s".',
                'Unknown donut render mode "%s"; expected "%s" or "%s".',
            ],
            'Plot/Chart/GaugeCircle.php' => [
                'Invalid gauge aspect ratio "%s"; expected a finite positive floa',
            ],
            'Plot/Chart/Meter.php' => [
                'Meter glyph must not be empty',
            ],
            'Plot/Foundation/Threshold.php' => [
                'Threshold::of() requires at least one stop',
            ],
            'Plot/Gradient101.php' => [
                'Gradient needs at least 2 color stops, got %d',
                'Gradient stop %d must be a %s, got %s',
            ],
            'Plot/Graph/Graph.php' => [
                'Graph value range is inverted: min',
            ],
            'Plot/Plot.php' => [
                'Plot maximum',
                'Plot minimum',
                'Unknown plot mode "',
            ],
            'Plot/ProcRow/ProcColumns.php' => [
                'ProcColumns needs prog >= 0 and user >= 1, got prog=%d user=%d',
            ],
            'Plot/ProcRow/ProcGraphTracker.php' => [
                'ProcGraphTracker cpu must be finite',
            ],
            'Plot/ProcRow/ProcRow.php' => [
                'ProcRow cpu and memPercent must be finite',
            ],
            'Plot/ProcRow/ProcRowComposer.php' => [
                'ProcRowComposer graphs must be one row tall',
                'ProcRowComposer needs selectMax >= 1, got %d',
            ],
            'Plot/ProcRow/ProcRowPalette.php' => [
                'ProcRowPalette %s ramp must be a list of 101 Colors',
                'ProcRowPalette %s ramp must be a list of 101 Colors',
            ],
        ],
        // Signature contracts naming a code identifier or a PHP type — the
        // pre-existing 'signature violations stay raw' clause. The words that
        // carry the meaning (MarkLine, Graph::LINE_*, the SPL ValueError) are
        // code vocabulary a translator must not be asked to localize.
        'type-contract' => [
            'LineChart/LineChart.php' => [
                'MarkLine list must contain only MarkLine instances, %s given',
            ],
            'Plot/RingBuffer.php' => [
                'Ring buffer size must be at least 1, got {$size}',
            ],
        ],
    ];

    public function testRawThrowRosterMatchesTheWholeSrcTree(): void
    {
        $found = [];
        foreach (self::scanSrc() as $site) {
            if ($site['kind'] === 'raw') {
                $found[$site['file']][] = $site['sig'];
            }
        }
        ksort($found);

        $rostered = [];
        foreach (self::RAW_ROSTER as $family => $files) {
            foreach ($files as $file => $sigs) {
                self::assertNotEmpty($sigs, $family . ' carries an empty roster line for ' . $file);
                $rostered[$file] = array_merge($rostered[$file] ?? [], $sigs);
            }
        }
        ksort($rostered);

        self::assertSame(
            array_keys($rostered),
            array_keys($found),
            'the rostered files and the files throwing raw English have drifted apart: '
                . implode(' | ', self::diffNote(array_keys($rostered), array_keys($found))),
        );

        foreach ($rostered as $file => $sigs) {
            sort($sigs);
            $onDisk = $found[$file];
            sort($onDisk);
            self::assertSame(
                $sigs,
                $onDisk,
                $file . ' mixes raw throws outside its adjudicated roster: ' . implode(' | ', self::diffNote($sigs, $onDisk)),
            );
        }
    }

    public function testPrivateGuardSitesAreStillUnreachableFromOutsideTheirClass(): void
    {
        $sitesByFile = [];
        foreach (self::scanSrc() as $site) {
            if ($site['kind'] === 'raw') {
                $sitesByFile[$site['file']][$site['sig']][] = $site;
            }
        }

        $widened = [];
        foreach (self::RAW_ROSTER['private-guard'] as $file => $sigs) {
            foreach ($sigs as $sig) {
                foreach ($sitesByFile[$file][$sig] ?? [] as $site) {
                    if (!str_contains((string) $site['modifiers'], 'private')) {
                        $widened[] = $file . ':' . $site['line'] . ' ' . $site['method']
                            . ' (' . ($site['modifiers'] === '' ? 'implicit public' : $site['modifiers']) . ')';
                    }
                }
            }
        }

        self::assertSame(
            [],
            $widened,
            'a private-guard carve-out only holds while the throwing method stays private — these sites are '
                . 'now callable from outside their class and must be re-adjudicated (routed, or moved to a '
                . 'family whose reason fits): ' . implode(', ', $widened),
        );
    }

    public function testEveryRosteredFamilyIsCarvedOutInTheLangConvention(): void
    {
        // The roster and the docblock that excuses it are one document: a
        // family may not exist in the test without a stated reason in src/.
        $convention = (string) (new ReflectionClass(Lang::class))->getDocComment();
        foreach (array_keys(self::RAW_ROSTER) as $family) {
            self::assertStringContainsString(
                '- ' . $family . ' ',
                $convention,
                'family ' . $family . ' is rostered in ThrowI18nTest but not carved out in src/Lang.php',
            );
        }
    }

    public function testNoThrowCarriesAnUnadjudicatedDynamicMessage(): void
    {
        $dynamic = [];
        foreach (self::scanSrc() as $site) {
            if ($site['kind'] === 'dynamic') {
                $dynamic[] = $site['file'] . ':' . $site['line'] . ' ' . $site['class'];
            }
        }
        self::assertSame(
            [],
            $dynamic,
            'a throw whose message is neither a Lang::t() call nor a string literal hides its dialect '
                . 'from both the catalog and the roster; adjudicate it before it lands',
        );
    }

    /**
     * Human-readable set difference for the roster assertions above.
     *
     * @param list<string> $expected
     * @param list<string> $actual
     * @return list<string>
     */
    private static function diffNote(array $expected, array $actual): array
    {
        $note = [];
        foreach (array_diff($expected, $actual) as $gone) {
            $note[] = 'rostered but no longer raw: ' . $gone;
        }
        foreach (array_diff($actual, $expected) as $new) {
            $note[] = 'raw and unrostered: ' . $new;
        }

        return $note;
    }

    /**
     * Walk every PHP file under src/ and classify each `throw new ...` by the
     * shape of its message argument.
     *
     * kind is `routed` when the message is a `Lang::t(...)` call, `raw` when
     * the message starts from an English string literal (including the
     * sprintf/concat forms that wrap one), and `dynamic` when the message is
     * neither — a variable or a rethrown object.
     *
     * @return list<array{file: string, line: int, kind: string, class: string, sig: string, modifiers: string, method: string}>
     */
    private static function scanSrc(): array
    {
        $root = dirname(__DIR__) . '/src';
        $files = [];
        $walk = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($walk as $node) {
            if ($node->isFile() && $node->getExtension() === 'php') {
                $files[] = $node->getPathname();
            }
        }
        sort($files);

        $sites = [];
        foreach ($files as $path) {
            $tokens = token_get_all((string) file_get_contents($path));
            $count = count($tokens);
            $brace = 0;
            $paren = 0;
            $frames = [];
            $pending = null;
            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                $text = is_array($token) ? $token[1] : $token;
                if (is_array($token)) {
                    if ($token[0] === T_FUNCTION) {
                        $name = '{closure}';
                        for ($j = $i + 1; $j < $count; $j++) {
                            $next = $tokens[$j];
                            if (is_array($next) && ($next[0] === T_WHITESPACE || $next[0] === T_COMMENT || $next[0] === T_DOC_COMMENT)) {
                                continue;
                            }
                            if (!(is_array($next) && $next[1] === '(')) {
                                $name = is_array($next) ? $next[1] : $next;
                            }
                            break;
                        }
                        $modifiers = '';
                        for ($j = $i - 1; $j >= 0; $j--) {
                            $prev = $tokens[$j];
                            if (is_array($prev) && in_array($prev[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                                continue;
                            }
                            if (is_array($prev) && in_array($prev[0], [T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY], true)) {
                                $modifiers = trim($prev[1] . ' ' . $modifiers);
                                continue;
                            }
                            break;
                        }
                        $pending = ['name' => $name, 'modifiers' => $modifiers];
                        continue;
                    }
                    if ($token[0] !== T_THROW) {
                        continue;
                    }
                    $statement = '';
                    $depth = 0;
                    for ($j = $i + 1; $j < $count; $j++) {
                        $part = $tokens[$j];
                        $partText = is_array($part) ? $part[1] : $part;
                        if ($depth === 0 && $partText === ';') {
                            break;
                        }
                        if ($partText === '(' || $partText === '[' || $partText === '{') {
                            $depth++;
                        } elseif ($partText === ')' || $partText === ']' || $partText === '}') {
                            $depth--;
                        }
                        $statement .= $partText;
                    }
                    $statement = trim((string) preg_replace('/\s+/', ' ', $statement));
                    $class = preg_match('/^((?:\\\\?[A-Za-z_\\\\])+)\s*\(/', $statement, $m) === 1 ? ltrim($m[1], '\\') : '?';
                    $arguments = (string) preg_replace('/^\((.*)\)\s*$/', '$1', $statement);
                    $message = '';
                    $argDepth = 0;
                    foreach (str_split($arguments) as $char) {
                        if ($char === '(' || $char === '[') {
                            $argDepth++;
                        } elseif ($char === ')' || $char === ']') {
                            $argDepth--;
                        } elseif ($char === ',' && $argDepth === 0) {
                            break;
                        }
                        $message .= $char;
                    }
                    $message = trim($message);
                    if (str_contains($message, 'Lang::t(')) {
                        $kind = 'routed';
                    } elseif (preg_match('/([\'"]).*\1/s', $message) === 1) {
                        $kind = 'raw';
                    } else {
                        $kind = 'dynamic';
                    }
                    // The signature is the message's own leading literal: the
                    // wording a roster line adjudicates, stable across line
                    // moves and independent of the interpolation around it.
                    $sig = preg_match('/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/s', $message, $lit) === 1
                        ? mb_substr(str_replace(['\\\\', "\\'", '\\"'], ['\\', "'", '"'], mb_substr($lit[0], 1, -1)), 0, 64)
                        : '';
                    $sites[] = [
                        'file' => str_replace($root . '/', '', $path),
                        'line' => $token[2],
                        'kind' => $kind,
                        'class' => $class,
                        'sig' => trim((string) preg_replace('/\s+/', ' ', $sig)),
                        'modifiers' => $frames === [] ? '' : (string) end($frames)['modifiers'],
                        'method' => $frames === [] ? '(top-level)' : (string) end($frames)['name'],
                    ];
                    continue;
                }
                if ($text === '{') {
                    if ($pending !== null && $paren === 0) {
                        $frames[] = ['name' => $pending['name'], 'modifiers' => $pending['modifiers'], 'depth' => $brace];
                        $pending = null;
                    }
                    $brace++;
                } elseif ($text === '}') {
                    $brace--;
                    while ($frames !== [] && (int) end($frames)['depth'] >= $brace) {
                        array_pop($frames);
                    }
                } elseif ($text === '(') {
                    $paren++;
                } elseif ($text === ')') {
                    $paren--;
                }
            }
        }

        return $sites;
    }
}
