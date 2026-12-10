<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests;

use SugarCraft\Dashboard\Components\Calendar\HeatmapCalendar;
use SugarCraft\Dashboard\Components\Card\Diff;
use SugarCraft\Dashboard\Components\Feedback\LoadingText;
use SugarCraft\Dashboard\Components\Feedback\Spinner;
use SugarCraft\Dashboard\Components\Form\CommandPalette;
use SugarCraft\Dashboard\Components\Form\Cursor;
use SugarCraft\Dashboard\Components\Form\Editor;
use SugarCraft\Dashboard\Components\GridTable\Cell;
use SugarCraft\Dashboard\Components\GridTable\Filter;
use SugarCraft\Dashboard\Components\GridTable\Footer;
use SugarCraft\Dashboard\Components\GridTable\GridTable;
use SugarCraft\Dashboard\Components\GridTable\Header;
use SugarCraft\Dashboard\Components\GridTable\Overflow;
use SugarCraft\Dashboard\Components\GridTable\Scrolling;
use SugarCraft\Dashboard\Components\GridTable\Sort;
use SugarCraft\Dashboard\Components\Media\Video;
use SugarCraft\Dashboard\Components\StatusBar\StatusIndicator;
use SugarCraft\Dashboard\Components\System\LogViewer;
use SugarCraft\Dashboard\Components\System\Stopwatch;
use SugarCraft\Dashboard\Components\System\Terminal;
use SugarCraft\Dashboard\Components\System\Timer;
use SugarCraft\Dashboard\Components\Tree\BranchStyle;
use SugarCraft\Dashboard\Components\Tree\DendrogramNode;
use SugarCraft\Dashboard\Components\Tree\DrilldownTree;
use SugarCraft\Dashboard\Components\Tree\SunburstSegment;
use SugarCraft\Dashboard\Components\Tree\UMLClass;
use SugarCraft\Dashboard\Foundation\Buffer;
use SugarCraft\Dashboard\Foundation\Theme;
use SugarCraft\Dashboard\Keys\KeyMap;
use SugarCraft\Dashboard\Module\BaseModule;
use SugarCraft\Dashboard\Layout\Boxer\Boxer;
use SugarCraft\Dashboard\Layout\Boxer\Node;
use SugarCraft\Dashboard\Layout\FocusManager;
use SugarCraft\Dashboard\Layout\Tile\BaseTile;
use SugarCraft\Dashboard\Layout\Tile\Tile;
use SugarCraft\Charts\Plot\Braille\BrailleCanvas;
use SugarCraft\Charts\Plot\Canvas\Canvas;
use SugarCraft\Charts\Plot\Chart\Heatmap;
use SugarCraft\Charts\Plot\Chart\OHLCPoint;
use SugarCraft\Charts\Plot\Chart\PartitionSegment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the accessor-deprecation era (2026-10-24, ruling 3b) and its
 * close (lane C1, 2.0 legacy-surface cleanup, 2026-12-09).
 *
 * The 88 swept legacy get*() forwarders are GONE. The roster is kept
 * as a regression pin so no pair can re-grow: the BC legs now assert
 * the forwarder is removed while the bare twin remains and answers,
 * the src/ census must find zero MARKED get*() forwarders, and the
 * README Accessor-deprecation table must be absent. The non-get deprecated
 * holdovers (copyGrids, Stopwatch and Timer withElapsed) retired in this
 * same P3-12 pass; Chart::resetPreviousFrame left the roster with the
 * 2026-12-10 owner ruling that deleted the no-op method itself
 * (BC-disclosed, zero callers). The string scans
 * here stay get*-scoped on purpose, and
 * {@see self::testTheNonGetHoldoversAreGone()} below pins the three
 * remaining absences semantically.
 */
final class AccessorDeprecationTest extends TestCase
{
    private const MARKER = 'REMOVED-IN: 2.0.0';

    /**
     * Names that stay get*() by construction: the bare name is taken
     * by a different member, so the getter cannot move there.
     *
     * (D-133 retired the only seat this list carried — Address, a VO
     * no production door ever consumed, now gone with it.)
     */
    private const NAMED_CARVE_OUTS = [];

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string, 3: list<mixed>}>
     */
    public static function deprecatedAccessors(): array
    {
        return [
            'HeatmapCalendar::getAverageValue' => [HeatmapCalendar::class, 'getAverageValue', 'averageValue', []],
            'HeatmapCalendar::getDataDimensions' => [HeatmapCalendar::class, 'getDataDimensions', 'dataDimensions', []],
            'Diff::getStats' => [Diff::class, 'getStats', 'stats', []],
            'LoadingText::getCurrentFrame' => [LoadingText::class, 'getCurrentFrame', 'currentFrame', []],
            'LoadingText::getFrameAt' => [LoadingText::class, 'getFrameAt', 'frameAt', [0]],
            'LoadingText::getInterval' => [LoadingText::class, 'getInterval', 'interval', []],
            'LoadingText::getStyle' => [LoadingText::class, 'getStyle', 'style', []],
            'Spinner::getCurrentFrame' => [Spinner::class, 'getCurrentFrame', 'currentFrame', []],
            'Spinner::getFrameAt' => [Spinner::class, 'getFrameAt', 'frameAt', [0]],
            'Spinner::getFrameCount' => [Spinner::class, 'getFrameCount', 'frameCount', []],
            'CommandPalette::getFilteredCommands' => [CommandPalette::class, 'getFilteredCommands', 'filteredCommands', []],
            'Cursor::getCursorChar' => [Cursor::class, 'getCursorChar', 'cursorChar', []],
            'Editor::getContent' => [Editor::class, 'getContent', 'content', []],
            'Editor::getCursorPosition' => [Editor::class, 'getCursorPosition', 'cursorPosition', []],
            'Editor::getLine' => [Editor::class, 'getLine', 'line', [0]],
            'Editor::getLineCount' => [Editor::class, 'getLineCount', 'lineCount', []],
            'Cell::getFormat' => [Cell::class, 'getFormat', 'format', []],
            'Cell::getValue' => [Cell::class, 'getValue', 'value', []],
            'Filter::getFilter' => [Filter::class, 'getFilter', 'filter', ['col-a']],
            'Filter::getFilters' => [Filter::class, 'getFilters', 'filters', []],
            'Footer::getSummaryColumns' => [Footer::class, 'getSummaryColumns', 'summaryColumns', []],
            'GridTable::getFilterText' => [GridTable::class, 'getFilterText', 'filterText', []],
            'GridTable::getFrozenColumns' => [GridTable::class, 'getFrozenColumns', 'frozenColumns', []],
            'GridTable::getHeight' => [GridTable::class, 'getHeight', 'height', []],
            'GridTable::getPagination' => [GridTable::class, 'getPagination', 'pagination', []],
            'GridTable::getSortState' => [GridTable::class, 'getSortState', 'sortState', []],
            'GridTable::getWidth' => [GridTable::class, 'getWidth', 'width', []],
            'Header::getColumns' => [Header::class, 'getColumns', 'columns', []],
            'Header::getSortedColumn' => [Header::class, 'getSortedColumn', 'sortedColumn', []],
            'Overflow::getHorizontal' => [Overflow::class, 'getHorizontal', 'horizontal', []],
            'Overflow::getVertical' => [Overflow::class, 'getVertical', 'vertical', []],
            'Scrolling::getRowHeight' => [Scrolling::class, 'getRowHeight', 'rowHeight', []],
            'Scrolling::getTotalHeight' => [Scrolling::class, 'getTotalHeight', 'totalHeight', []],
            'Scrolling::getVisibleRows' => [Scrolling::class, 'getVisibleRows', 'visibleRows', []],
            'Sort::getColumn' => [Sort::class, 'getColumn', 'column', []],
            'Sort::getDirection' => [Sort::class, 'getDirection', 'direction', []],
            'Video::getProgressWidth' => [Video::class, 'getProgressWidth', 'progressWidth', []],
            'StatusIndicator::getStatus' => [StatusIndicator::class, 'getStatus', 'status', []],
            'StatusIndicator::getSymbol' => [StatusIndicator::class, 'getSymbol', 'symbol', []],
            'LogViewer::getEntryCount' => [LogViewer::class, 'getEntryCount', 'entryCount', []],
            'Stopwatch::getElapsedMilliseconds' => [Stopwatch::class, 'getElapsedMilliseconds', 'elapsedMilliseconds', []],
            'Stopwatch::getElapsedSeconds' => [Stopwatch::class, 'getElapsedSeconds', 'elapsedSeconds', []],
            'Terminal::getHistory' => [Terminal::class, 'getHistory', 'history', []],
            'Terminal::getInput' => [Terminal::class, 'getInput', 'input', []],
            'Terminal::getOutput' => [Terminal::class, 'getOutput', 'output', []],
            'Terminal::getPrompt' => [Terminal::class, 'getPrompt', 'prompt', []],
            'Timer::getRemainingSeconds' => [Timer::class, 'getRemainingSeconds', 'remainingSeconds', []],
            'BranchStyle::getConnectorChar' => [BranchStyle::class, 'getConnectorChar', 'connectorChar', []],
            'BranchStyle::getEndConnectorChar' => [BranchStyle::class, 'getEndConnectorChar', 'endConnectorChar', []],
            'BranchStyle::getLineChar' => [BranchStyle::class, 'getLineChar', 'lineChar', []],
            'DrilldownTree::getBreadcrumbItems' => [DrilldownTree::class, 'getBreadcrumbItems', 'breadcrumbItems', []],
            'DrilldownTree::getNavigationStack' => [DrilldownTree::class, 'getNavigationStack', 'navigationStack', []],
            'UMLClass::getAttributes' => [UMLClass::class, 'getAttributes', 'attributes', []],
            'UMLClass::getMethods' => [UMLClass::class, 'getMethods', 'methods', []],
            'UMLClass::getTemplateParams' => [UMLClass::class, 'getTemplateParams', 'templateParams', []],
            'Buffer::getCell' => [Buffer::class, 'getCell', 'cell', [0, 0]],
            'Theme::getName' => [Theme::class, 'getName', 'name', []],
            'KeyMap::getRegisteredKeys' => [KeyMap::class, 'getRegisteredKeys', 'registeredKeys', []],
            'Boxer::getHeight' => [Boxer::class, 'getHeight', 'height', []],
            'Boxer::getItem' => [Boxer::class, 'getItem', 'item', ['0']],
            'Boxer::getModelMap' => [Boxer::class, 'getModelMap', 'modelMap', []],
            'Boxer::getRoot' => [Boxer::class, 'getRoot', 'root', []],
            'Boxer::getWidth' => [Boxer::class, 'getWidth', 'width', []],
            'Node::getAddress' => [Node::class, 'getAddress', 'address', []],
            'Node::getHeight' => [Node::class, 'getHeight', 'height', []],
            'Node::getWidth' => [Node::class, 'getWidth', 'width', []],
            'FocusManager::getFocusedId' => [FocusManager::class, 'getFocusedId', 'focusedId', []],
            'BaseTile::getName' => [BaseTile::class, 'getName', 'name', []],
            'BaseTile::getSize' => [BaseTile::class, 'getSize', 'size', []],
            'Tile::getContent' => [Tile::class, 'getContent', 'content', []],
            'Tile::getParent' => [Tile::class, 'getParent', 'parent', []],
            'BaseModule::getState' => [BaseModule::class, 'getState', 'state', []],
            'BrailleCanvas::getCell' => [BrailleCanvas::class, 'getCell', 'cell', [0, 0]],
            'BrailleCanvas::getPixelSize' => [BrailleCanvas::class, 'getPixelSize', 'pixelSize', []],
            'Canvas::getPixel' => [Canvas::class, 'getPixel', 'pixel', [0, 0]],
            'Heatmap::getDataDimensions' => [Heatmap::class, 'getDataDimensions', 'dataDimensions', []],
            'Heatmap::getMaxValue' => [Heatmap::class, 'getMaxValue', 'maxValue', []],
            'Heatmap::getMinValue' => [Heatmap::class, 'getMinValue', 'minValue', []],
            'OHLCPoint::getBodySize' => [OHLCPoint::class, 'getBodySize', 'bodySize', []],
            'OHLCPoint::getRange' => [OHLCPoint::class, 'getRange', 'range', []],
            'HeatmapCalendar::getTotalValue' => [HeatmapCalendar::class, 'getTotalValue', 'totalValue', []],
            'DendrogramNode::getDepth' => [DendrogramNode::class, 'getDepth', 'depth', []],
            'DendrogramNode::getTotalValue' => [DendrogramNode::class, 'getTotalValue', 'totalValue', []],
            'SunburstSegment::getTotalValue' => [SunburstSegment::class, 'getTotalValue', 'totalValue', []],
            'Boxer::getNode' => [Boxer::class, 'getNode', 'node', ['0']],
            'Node::getChildren' => [Node::class, 'getChildren', 'children', []],
            'PartitionSegment::getDepth' => [PartitionSegment::class, 'getDepth', 'depth', []],
            'PartitionSegment::getTotalValue' => [PartitionSegment::class, 'getTotalValue', 'totalValue', []],
        ];
    }

    private static function fixture(string $class): object
    {
        return match ($class) {
            HeatmapCalendar::class => new HeatmapCalendar([[1, 2, 3], [4, 5, 6]]),
            Diff::class => new Diff("a\nb", "b\nc"),
            LoadingText::class => new LoadingText(),
            Spinner::class => new Spinner(),
            CommandPalette::class => new CommandPalette([['name' => 'Save', 'shortcut' => 'Ctrl+S']]),
            Cursor::class => new Cursor(),
            Editor::class => new Editor("line one\nline two"),
            Cell::class => new Cell(42, '%d'),
            Filter::class => new Filter(),
            Footer::class => new Footer(),
            GridTable::class => new GridTable(['a', 'b'], [[1, 2]]),
            Header::class => new Header(['a', 'b']),
            Overflow::class => new Overflow(),
            Scrolling::class => new Scrolling(),
            Sort::class => new Sort('a'),
            Video::class => new Video(),
            StatusIndicator::class => new StatusIndicator(),
            LogViewer::class => new LogViewer([['message' => 'hello']]),
            Stopwatch::class => new Stopwatch(),
            Terminal::class => new Terminal(),
            Timer::class => new Timer(60),
            BranchStyle::class => new BranchStyle(),
            DrilldownTree::class => new DrilldownTree(),
            UMLClass::class => new UMLClass('c1', 'Widget'),
            Buffer::class => new Buffer(4, 4),
            Theme::class => Theme::dark(),
            KeyMap::class => new KeyMap(new Spinner()),
            Boxer::class => new Boxer(new Node()),
            BrailleCanvas::class => new BrailleCanvas(8, 8),
            Heatmap::class => new Heatmap([[1, 2], [3, 4]]),
            OHLCPoint::class => new OHLCPoint('x', 1.0, 2.0, 0.5, 1.5),
            PartitionSegment::class => new PartitionSegment('a', 'A', 10.0),
            DendrogramNode::class => new DendrogramNode('a', 'A', 10.0),
            SunburstSegment::class => new SunburstSegment('a', 'A', 10.0),
            BaseTile::class => new BaseTile('t'),
            Tile::class => new Tile('t'),
            Canvas::class => new Canvas(),
            FocusManager::class => new FocusManager(),
            Node::class => new Node(),
            BaseModule::class => new ProbeModule(),
            default => self::fail("no fixture for {$class}"),
        };
    }

    /**
     * Removal leg: the deprecated spelling is gone; the bare twin
     * remains as the only public accessor under the root name.
     *
     * @param class-string $class
     * @param list<mixed> $args
     */
    #[DataProvider('deprecatedAccessors')]
    public function testTheDeprecatedForwardersAreGoneAndBareTwinsRemain(string $class, string $legacy, string $bare, array $args): void
    {
        $object = self::fixture($class);
        $this->assertFalse(
            method_exists($object, $legacy),
            $class . '::' . $legacy . '() must stay removed by the 2.0 legacy-surface cleanup'
        );
        $this->assertTrue(method_exists($object, $bare), $class . "::" . $bare . "() must exist");
    }

    /**
     * Behaviour leg: the bare twin answers on a real fixture, so the
     * cleanup moved no behaviour — and reflecting the legacy name on
     * the class must now fail.
     *
     * @param class-string $class
     * @param list<mixed> $args
     */
    #[DataProvider('deprecatedAccessors')]
    public function testTheBareTwinAnswersAndTheForwarderCannotBeReflected(string $class, string $legacy, string $bare, array $args): void
    {
        $object = self::fixture($class);
        $object->{$bare}(...$args);
        $this->expectException(\ReflectionException::class);
        new \ReflectionMethod($class, $legacy);
    }

    /**
     * Census legs: the discovery-first scan of src/ must find zero
     * MARKED get*() forwarders, and the README must no longer carry
     * the Accessor-deprecation table.
     */
    public function testTheSrcCensusFindsExactlyTheTestedPairs(): void
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__) . '/src'));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = \PhpToken::tokenize(file_get_contents($file->getPathname()));
            foreach ($tokens as $i => $token) {
                if ($token->id !== T_FUNCTION) {
                    continue;
                }
                for ($j = $i + 1; $j < count($tokens); $j++) {
                    if ($tokens[$j]->id === T_WHITESPACE) {
                        continue;
                    }
                    break;
                }
                $name = $tokens[$j]->text;
                if (preg_match('/^get[A-Z]/', $name) !== 1) {
                    continue;
                }
                for ($k = $i - 1; $k >= 0; $k--) {
                    if (
                        $tokens[$k]->id === T_WHITESPACE
                        || $tokens[$k]->id === T_PUBLIC
                        || $tokens[$k]->id === T_STATIC
                        || $tokens[$k]->id === T_FINAL
                        || $tokens[$k]->id === T_ABSTRACT
                    ) {
                        continue;
                    }
                    break;
                }
                if ($tokens[$k]->id !== T_DOC_COMMENT || !str_contains($tokens[$k]->text, self::MARKER)) {
                    continue;
                }
                $found[] = basename($file->getFilename(), '.php') . '::' . $name;
            }
        }
        sort($found);
        // The 2.0 legacy-surface cleanup (lane C1) deleted every MARKED
        // get*() forwarder; only the non-get P3-12 holdovers carried the
        // REMOVED-IN marker outside this scan, and this scan is get*-scoped.
        $this->assertSame([], $found, 'no MARKED get*() forwarder may survive the 2.0 cleanup');
    }

    public function testTheReadmeTableAgreesWithTheSrcCensus(): void
    {
        $readme = (string) file_get_contents(\dirname(__DIR__) . '/README.md');
        $this->assertStringNotContainsString(
            '## Accessor deprecation',
            $readme,
            'the Accessor-deprecation table section must be removed with its 88 forwarders'
        );
    }

    /**
     * Discovery leg (inverse census): every public get*() in src/ must
     * be a MARKED forwarder, an interface declaration itself, a
     * protocol implementation (an implemented interface declares the
     * same name), or a named carve-out. An unmarked public getFoo()
     * anywhere makes this red — the era cannot silently re-grow, and
     * a name shared with TreeProvider no longer excuses a class that
     * does not implement it.
     */
    public function testNoPublicGetAccessorEscapesTheSweep(): void
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__) . '/src'));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = \PhpToken::tokenize(file_get_contents($file->getPathname()));
            $count = \count($tokens);
            $namespace = '';
            $inInterface = false;
            $className = '';
            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                if ($token->id === T_NAMESPACE) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j]->is([T_WHITESPACE])) {
                            continue;
                        }
                        if ($tokens[$j]->id === T_STRING || $tokens[$j]->id === T_NAME_QUALIFIED) {
                            $namespace = $tokens[$j]->text;
                        }
                        break;
                    }
                    continue;
                }
                if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j]->is([T_WHITESPACE])) {
                            continue;
                        }
                        if ($tokens[$j]->id === T_STRING) {
                            $inInterface = $token->id === T_INTERFACE;
                            $className = $tokens[$j]->text;
                        }
                        break;
                    }
                    continue;
                }
                if ($token->id !== T_FUNCTION) {
                    continue;
                }
                $name = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j]->is([T_WHITESPACE])) {
                        continue;
                    }
                    $name = $tokens[$j]->text;
                    break;
                }
                if (preg_match('/^get[A-Z]/', $name) !== 1) {
                    continue;
                }
                $private = false;
                $doc = null;
                for ($k = $i - 1; $k >= 0; $k--) {
                    $before = $tokens[$k];
                    if (
                        $before->is([T_WHITESPACE])
                        || $before->is([T_PUBLIC, T_STATIC, T_FINAL, T_ABSTRACT])
                        || (\defined('T_READONLY') && $before->id === T_READONLY)
                    ) {
                        continue;
                    }
                    if ($before->is([T_PRIVATE, T_PROTECTED])) {
                        $private = true;
                        break;
                    }
                    if ($before->id === T_DOC_COMMENT) {
                        $doc = $before->text;
                    }
                    break;
                }
                if ($private) {
                    continue;
                }
                $key = basename($file->getFilename(), '.php') . '::' . $name;
                if ($doc !== null && str_contains($doc, self::MARKER)) {
                    continue;
                }
                if ($inInterface) {
                    continue;
                }
                if ($className !== '') {
                    $fqcn = ($namespace !== '' ? $namespace . '\\' : '') . $className;
                    if (\class_exists($fqcn)) {
                        $protocolBound = false;
                        foreach (\class_implements($fqcn) as $interface) {
                            if (\interface_exists($interface) && \method_exists($interface, $name)) {
                                $protocolBound = true;
                                break;
                            }
                        }
                        if ($protocolBound) {
                            continue;
                        }
                    }
                }
                if (\in_array($key, self::NAMED_CARVE_OUTS, true)) {
                    continue;
                }
                $violations[] = $file->getPathname() . ':' . $token->line . ' ' . $key;
            }
        }
        $this->assertSame([], $violations, 'public get*() accessors escaped the deprecation sweep');
    }

    /**
     * Non-get retirement roster: the holdovers this guard's header
     * names, retired in the P3-12 pass; the Chart::resetPreviousFrame leg
     * was dropped with the 2026-12-10 owner-ruling deletion of the method
     * itself (BC-disclosed, zero callers). Pinned by reflection (method_exists
     * on the class) rather than by the string scans above, so a respelled
     * or re-added forwarder cannot walk past the guard; the class_exists
     * legs are the anti-vacuity doors — a roster typo can never silently
     * skip its test.
     *
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function nonGetRetirements(): array
    {
        return [
            'BrailleCanvas::copyGrids' => ['SugarCraft\Dashboard\Plot\Braille\BrailleCanvas', 'copyGrids'],
            'Stopwatch::withElapsed' => [Stopwatch::class, 'withElapsed'],
            'Timer::withElapsed' => [Timer::class, 'withElapsed'],
        ];
    }

    #[DataProvider('nonGetRetirements')]
    public function testTheNonGetHoldoversAreGone(string $class, string $method): void
    {
        $this->assertTrue(class_exists($class), "rostered class {$class} must exist");
        $this->assertFalse(
            method_exists($class, $method),
            "retired non-get holdover {$class}::{$method}() is back",
        );
    }

    /**
     * The deprecation era must not be lived in at home: no file under
     * src/ may CALL a rostered deprecated accessor (D-156, finding 218).
     * A call is exempt only when the calling file defines that name
     * itself — the receiver is then the file's own private helper, not
     * the deprecated public surface (the lib carries ~30 honest private
     * width/height calculators that share the rostered spellings).
     */
    public function testNoInternalCallerUsesADeprecatedSpelling(): void
    {
        $roster = [];
        foreach (self::deprecatedAccessors() as [$class, $legacy]) {
            $roster[$legacy] = true;
        }
        $srcDir = \dirname(__DIR__) . '/src';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir));
        // Pass 1: per-file definitions, and trait short-name => members so
        // adopting classes resolve their inherited private helpers.
        $fileDefinitions = [];
        $traitMembers = [];
        $fileTokens = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = \PhpToken::tokenize(file_get_contents($file->getPathname()));
            $fileTokens[$file->getPathname()] = $tokens;
            $defs = [];
            $count = \count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if ($tokens[$i]->id !== \T_FUNCTION) {
                    continue;
                }
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j]->id === \T_STRING) {
                        $defs[] = $tokens[$j]->text;
                        break;
                    }
                }
            }
            $fileDefinitions[$file->getPathname()] = $defs;
            if (\preg_match('/^\s*trait\s+(\w+)/m', file_get_contents($file->getPathname()), $m) === 1) {
                $traitMembers[$m[1]] = $defs;
            }
        }
        $violations = [];
        foreach ($fileTokens as $path => $tokens) {
            $ownDefinitions = array_flip($fileDefinitions[$path]);
            $count = \count($tokens);
            for ($i = 0; $i < $count; $i++) {
                // `use SomeTrait...;` adoption: exempt the members it brings.
                if ($tokens[$i]->id === \T_USE) {
                    $segments = [];
                    for ($j = $i + 1; $j < $count; $j++) {
                        $t = $tokens[$j];
                        if ($t->id === \T_WHITESPACE) {
                            continue;
                        }
                        if ($t->id === \T_STRING || $t->id === \T_NAME_QUALIFIED) {
                            $segments = array_merge($segments, \explode('\\', $t->text));
                        } elseif ($t->id === \T_COMMENT || $t->id === \T_DOC_COMMENT) {
                            continue;
                        } elseif ($t->text === ';') {
                            break;
                        } else {
                            $segments = [];
                            break;
                        }
                    }
                    $tail = $segments === [] ? '' : \end($segments);
                    if (isset($traitMembers[$tail])) {
                        foreach ($traitMembers[$tail] as $member) {
                            $ownDefinitions[$member] = true;
                        }
                    }
                }
                if ($tokens[$i]->id !== \T_OBJECT_OPERATOR && $tokens[$i]->id !== \T_NULLSAFE_OBJECT_OPERATOR) {
                    continue;
                }
                $name = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] instanceof \PhpToken && $tokens[$j]->id === \T_WHITESPACE) {
                        continue;
                    }
                    if ($tokens[$j]->id === \T_STRING && isset($roster[$tokens[$j]->text])) {
                        $name = $tokens[$j]->text;
                    }
                    break;
                }
                if ($name === null || isset($ownDefinitions[$name])) {
                    continue;
                }
                $violations[] = $path . ':' . $tokens[$i]->line . ' ->' . $name . '()';
            }
        }
        $this->assertSame([], $violations, 'internal callers still use the deprecated get*() spellings');
    }
}

/**
 * A concrete BaseModule stand-in: the lib class is abstract and
 * Module::name() is the only unimplemented member.
 */
final class ProbeModule extends \SugarCraft\Dashboard\Module\BaseModule
{
    public function name(): string
    {
        return 'probe';
    }
}
