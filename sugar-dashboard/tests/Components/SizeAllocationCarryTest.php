<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Components\Calendar\Calendar;
use SugarCraft\Dashboard\Components\Card\Badge;
use SugarCraft\Dashboard\Components\Feedback\InlineAlert;
use SugarCraft\Dashboard\Components\Form\Input;
use SugarCraft\Dashboard\Components\Instruments\Sparkline;
use SugarCraft\Dashboard\Components\Media\Avatar;
use SugarCraft\Dashboard\Components\Modal\Modal;
use SugarCraft\Dashboard\Components\Nav\Navbar;
use SugarCraft\Dashboard\Components\Select\Select;
use SugarCraft\Dashboard\Components\StatusBar\StatusBar;
use SugarCraft\Dashboard\Components\System\Log;
use SugarCraft\Dashboard\Components\Table\TableZebra;
use SugarCraft\Dashboard\Components\Tabs\Tabs;
use SugarCraft\Dashboard\Components\Toast\Tooltip;
use SugarCraft\Dashboard\Components\Card\Text;
use SugarCraft\Dashboard\Components\Tree\Tree;
use SugarCraft\Dashboard\Components\Tree\TreeNode;

/**
 * Fleet guard for the setSize() allocation-carry class (S81 / F2, finding
 * sugar-dashboard-030).
 *
 * A present-group component that answers `setSize()` stores the box in
 * fields the constructor does not own, so every `with*()` that rebuilds
 * through `new self(...)`/`new static(...)` silently forgets the
 * allocation: the documented composition flow
 * `$card->setSize(60, 20)->withStyle('outline')` re-renders at the
 * component's natural width instead of the allocated one, and nothing in
 * the rendered bytes says so. The family law is in
 * {@see Modal::withContent()} — the four files the earlier per-finding
 * screens cured each carry a dated note, which is how this class was
 * measured rather than guessed.
 *
 * The guard is SourceSizeRatchet-shaped: the sweep is 87 files across
 * sixteen sub-packages and lands per sub-package, so the census may not
 * simply demand a green tree on day one. It demands two things instead —
 * the violator set equals {@see self::RATCHET} exactly, which fails closed
 * the moment a new dropping wither appears, and it fails loudly when a
 * roster row goes stale, which is what forces each later lane to lower
 * the ratchet rather than to widen it. The roster only ever shrinks.
 *
 * The behavioural leg is the point: a source census can be satisfied by a
 * comment, so every cured sub-package keeps a pin that runs the composition
 * flow and compares the two orderings of allocation and restyling. Those
 * must paint the same bytes.
 */
final class SizeAllocationCarryTest extends TestCase
{
    private const STEP_ID = 'sugar-dashboard-STEP-81';

    private const FINDING_ID = 'sugar-dashboard-030';

    /**
     * Files whose `with*()`/`add*()` rebuilds still drop the allocation, as
     * frozen by the S81 sweep. Lower this roster; never widen it.
     *
     * @var list<string>
     */
    private const RATCHET = [];

    public function testTheCensusOfComponentsMatchesTheRatchetExactly(): void
    {
        $found = self::census();
        $roster = array_map(static fn (string $f): string => realpath(dirname(__DIR__, 2) . '/' . $f), self::RATCHET);
        sort($roster);

        foreach (self::RATCHET as $relative) {
            $this->assertFileExists(
                dirname(__DIR__, 2) . '/' . $relative,
                "$relative is a ratchet row; if the file went away, the row goes with it",
            );
        }

        $this->assertSame(
            $roster,
            $found,
            "The setSize() allocation census no longer matches the " . self::STEP_ID . ' ratchet — '
            . 'a dropping wither is back (fail closed) or a cured file is still listed (stale generosity).',
        );
    }

    public function testTheRatchetIsClosedAtZero(): void
    {
        // This leg is the floor itself, not the era count it closed from:
        // the sweep landed 87 files / 538 withers (the review's figures of
        // record), and the dated-note test below pins the 87. If a later
        // refactor re-opens the class, the census test reddens first.
        $this->assertCount(
            0,
            self::RATCHET,
            'the S81 sweep closed this class; a row here means a wither dropped the box again',
        );
    }

    public function testEveryCuredSeatCarriesTheDatedNote(): void
    {
        // The census is a regex over source; this is what stops a dropping
        // wither from being silenced by an unrelated mention of $this->width.
        $noted = 0;
        foreach (self::componentFiles() as $path) {
            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'S81 allocation carry')) {
                continue;
            }
            $this->assertStringContainsString(
                self::FINDING_ID,
                $source,
                "$path carries a dated S81 seat without the finding id it dates",
            );
            $noted++;
        }
        // Per-file, not a global floor: the old >80 let up to seven
        // reverted notes pass (S81 fix round 2). A new sweep leg moves
        // this pin deliberately; a reverted one reddens here.
        $this->assertSame(
            87,
            $noted,
            'the S81 carry sweep dated 87 files; a different count means a dated seat was reverted',
        );
    }

    /**
     * One survival pin per sub-package the sweep touched: a factory, and a
     * restyle that used to rebuild without the box.
     *
     * @return array<string, array{0: string, 1: class-string, 2: callable(): object, 3: callable(object): object, 4: bool}>
     */
    public static function seats(): array
    {
        return [
            'Calendar' => ['Calendar', Calendar::class, static fn (): object => Calendar::now(),
                static fn (object $c): object => $c->withHighlightDay(9), false],
            'Card' => ['Card', Badge::class, static fn (): object => Badge::new('Label'),
                static fn (object $c): object => $c->withStyle('subtle'), true],
            'Feedback' => ['Feedback', InlineAlert::class, static fn (): object => InlineAlert::new('Disk almost full'),
                static fn (object $c): object => $c->withTitle('Heads up'), true],
            'Form' => ['Form', Input::class, static fn (): object => Input::new('ada@example.com'),
                static fn (object $c): object => $c->withLabel('Email'), true],
            'Instruments' => ['Instruments', Sparkline::class, static fn (): object => Sparkline::new('Load'),
                static fn (object $c): object => $c->withFill(true), false],
            'Media' => ['Media', Avatar::class, static fn (): object => Avatar::fromName('Ada Lovelace'),
                static fn (object $c): object => $c->withSize(3), true],
            'Modal' => ['Modal', Modal::class, static fn (): object => Modal::new('body text'),
                static fn (object $c): object => $c->withTitle('Ship it'), true],
            'Nav' => ['Nav', Navbar::class, static fn (): object => Navbar::new(),
                static fn (object $c): object => $c->withBrand('SugarCraft'), true],
            'Select' => ['Select', Select::class, static fn (): object => Select::new([['label' => 'one'], ['label' => 'two']]),
                static fn (object $c): object => $c->withSelectedIndex(1), false],
            'StatusBar' => ['StatusBar', StatusBar::class, static fn (): object => StatusBar::new(),
                static fn (object $c): object => $c->withLeft('ready'), true],
            'System' => ['System', Log::class, static fn (): object => Log::new(),
                static fn (object $c): object => $c->withMaxEntries(5), false],
            'Table' => ['Table', TableZebra::class, static fn (): object => TableZebra::new(['A', 'B'], [['1', '2']]),
                static fn (object $c): object => $c->withShowSeparators(true), true],
            'Tabs' => ['Tabs', Tabs::class, static fn (): object => Tabs::new([['label' => 'One', 'content' => Text::new('first')]]),
                static fn (object $c): object => $c->withActiveColor(Color::hex('#ff0000')), true],
            'Toast' => ['Toast', Tooltip::class, static fn (): object => Tooltip::new('a hint'),
                static fn (object $c): object => $c->withPosition('top'), true],
            'Tree' => ['Tree', Tree::class, static fn (): object => Tree::new([TreeNode::new('Root'), TreeNode::new('Leaf')]),
                static fn (object $c): object => $c->withShowLines(false), false],
        ];
    }

    /**
     * Allocation and restyling must commute. Restyling after `setSize()` is
     * the documented composition flow, and before the carry it rebuilt the
     * component without the box, so the two orderings painted different
     * bytes off the same starting component.
     */
    #[DataProvider('seats')]
    public function testAllocationAndRestylingCommute(string $label, string $fqcn, callable $factory, callable $restyle, bool $honoursBox): void
    {
        $this->assertTrue(
            is_a($fqcn, \SugarCraft\Charts\Plot\Foundation\SizedItem::class, true)
            || is_a($fqcn, \SugarCraft\Dashboard\Foundation\SizedItem::class, true),
            "{$label} is no longer a SizedItem, so the census that owns this pin has to change with it",
        );

        $sizeFirst = $restyle($factory()->setSize(48, 6));
        $styleFirst = $restyle($factory())->setSize(48, 6);

        $this->assertSame(
            $styleFirst->render(),
            $sizeFirst->render(),
            "{$label}: setSize() then wither() painted differently from wither() then setSize() — the wither dropped the allocation",
        );
    }

    /**
     * The pin above is only worth what the allocation is worth on that
     * surface, so each seat also proves the box is observable: sizing the
     * restyled component has to change what it paints. Four seats read their
     * dims zero times on the default surface today (the honoring leg is the
     * 146 store family, as {@see DataWitherCarryTest} already records), so
     * they keep the commuting pin and sit this one out.
     */
    #[DataProvider('seats')]
    public function testTheAllocationIsObservableOnThePinnedSurface(string $label, string $fqcn, callable $factory, callable $restyle, bool $honoursBox): void
    {
        if (! $honoursBox) {
            $this->markTestSkipped("{$label} does not read its allocation on the default surface yet");
        }

        $plain = $restyle($factory())->render();
        $sized = $restyle($factory())->setSize(48, 6)->render();

        $this->assertNotSame('', $plain, "{$label} rendered empty — the pins below would compare vacuums");
        $this->assertNotSame(
            $plain,
            $sized,
            "{$label}: a 48x6 allocation changed nothing it paints, so the commuting pin above is vacuous for this seat",
        );
    }

    /**
     * @return list<string> absolute paths of the violators, sorted
     */
    private static function census(): array
    {
        $violators = [];
        foreach (self::componentFiles() as $path) {
            if (self::droppingWithers($path) !== []) {
                $violators[] = realpath($path);
            }
        }
        sort($violators);

        return $violators;
    }

    /**
     * @return list<string> every PHP file under src/Components
     */
    private static function componentFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Components', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The withers of one file that rebuild without carrying the box.
     *
     * A method carries when it clones (so the fields come along), when it
     * mentions the allocation properties the way setSize() stored them, or
     * when it hands the rebuild to a same-file helper that carries.
     *
     * @return list<string>
     */
    private static function droppingWithers(string $path): array
    {
        $source = (string) file_get_contents($path);
        if (!preg_match('/function setSize\s*\(/', $source)) {
            return [];
        }
        $props = self::allocationProps($source);
        if ($props === null) {
            return [];
        }
        [$wProp, $hProp] = $props;

        $bodies = self::methodBodies($source);
        $dropping = [];
        foreach ($bodies as $name => $body) {
            // [A-Z0-9], not [A-Z]: a digit after the prefix is still a
            // wither — Clock::with24Hour() sat invisible to the old filter
            // and kept dropping the box through the sweep (S81 fix round 2).
            if (!preg_match('/^(with|add)[A-Z0-9]/', $name)) {
                continue;
            }
            if (self::carries($body, $bodies, $wProp, $hProp, 0)) {
                continue;
            }
            $dropping[] = $name;
        }

        return $dropping;
    }

    /**
     * The property names setSize() stores the box under — `width`/`height`
     * in the canon, but the family has `sizerHeight` and `allocatedWidth`
     * seats too.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function allocationProps(string $source): ?array
    {
        preg_match_all('/\$\w+->(\w+)\s*=\s*\$width\b/', $source, $w);
        preg_match_all('/\$\w+->(\w+)\s*=\s*\$height\b/', $source, $h);
        $wProp = $w[1][0] ?? null;
        $hProp = $h[1][0] ?? null;
        if ($wProp === null || $hProp === null) {
            // setSize() forwards the box somewhere else (a wrapped child);
            // there is no field for a wither to drop.
            return null;
        }

        return [$wProp, $hProp];
    }

    /**
     * @param array<string, string> $bodies
     */
    private static function carries(string $body, array $bodies, string $wProp, string $hProp, int $depth): bool
    {
        if (preg_match('/clone\s+\$this/', $body) && !preg_match('/new\s+(self|static)\s*\(/', $body)) {
            return true;
        }
        if (preg_match('/\$this->' . preg_quote($wProp, '/') . '\b/', $body)
            || preg_match('/\$this->' . preg_quote($hProp, '/') . '\b/', $body)) {
            return true;
        }
        if ($depth >= 4) {
            return false;
        }
        // A wither that hands the rebuild to a private helper of the same
        // file carries whatever that helper carries.
        if (preg_match_all('/\$this->([a-z]\w*)\s*\(/', $body, $calls)) {
            foreach (array_unique($calls[1]) as $helper) {
                if ($helper === 'setSize' || !isset($bodies[$helper])) {
                    continue;
                }
                if (self::carries($bodies[$helper], $bodies, $wProp, $hProp, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Brace-matched bodies keyed by method name, read from the tokenizer so a
     * heredoc or an apostrophe in prose cannot shift the extents.
     *
     * @return array<string, string>
     */
    private static function methodBodies(string $source): array
    {
        $tokens = \token_get_all($source);
        $text = static fn (int $i, array $tokens): string => is_array($tokens[$i]) ? $tokens[$i][1] : (string) $tokens[$i];
        $ignorable = static fn (int $i, array $tokens): bool => is_array($tokens[$i])
            && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);

        $bodies = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && $ignorable($j, $tokens)) {
                $j++;
            }
            if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue;
            }
            $name = $tokens[$j][1];
            // A static `with*()` is a named constructor, not a wither: there
            // is no allocation on $this for it to drop.
            $vis = $i - 1;
            while ($vis >= 0 && $ignorable($vis, $tokens)) {
                $vis--;
            }
            while ($vis >= 0 && is_array($tokens[$vis])
                && in_array($tokens[$vis][0], [T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC], true)) {
                if ($tokens[$vis][0] === T_STATIC) {
                    continue 2;
                }
                $vis--;
            }
            $k = $j + 1;
            while ($k < $count && $text($k, $tokens) !== '(') {
                $k++;
            }
            $depth = 0;
            while ($k < $count) {
                $tx = $text($k, $tokens);
                if ($tx === '(') {
                    $depth++;
                } elseif ($tx === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                $k++;
            }
            while ($k < $count && $text($k, $tokens) !== '{') {
                $k++;
            }
            $open = $k;
            $depth = 0;
            while ($k < $count) {
                $tx = $text($k, $tokens);
                if ($tx === '{') {
                    $depth++;
                } elseif ($tx === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                $k++;
            }
            if ($open >= $count) {
                continue;
            }
            $bodies[$name] = implode('', array_map(static fn (int $t): string => $text($t, $tokens), range($open, $k)));
        }

        return $bodies;
    }
}
