<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Layout;

use Closure;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Charts\Plot\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Foundation\Theme;
use SugarCraft\Dashboard\Layout\AlignItems;
use SugarCraft\Dashboard\Layout\Center;
use SugarCraft\Dashboard\Layout\FlexDirection;
use SugarCraft\Dashboard\Layout\FlexLayout;
use SugarCraft\Dashboard\Layout\FlexWrap;
use SugarCraft\Dashboard\Layout\Frame;
use SugarCraft\Dashboard\Layout\HAlign;
use SugarCraft\Dashboard\Layout\HStack;
use SugarCraft\Dashboard\Layout\JustifyContent;
use SugarCraft\Dashboard\Layout\LayoutDirection;
use SugarCraft\Dashboard\Layout\Pad;
use SugarCraft\Dashboard\Layout\Panel;
use SugarCraft\Dashboard\Layout\Screen;
use SugarCraft\Dashboard\Layout\Sidebar;
use SugarCraft\Dashboard\Layout\Split;
use SugarCraft\Dashboard\Layout\SplitDirection;
use SugarCraft\Dashboard\Layout\Stack;
use SugarCraft\Dashboard\Layout\StackLayout;
use SugarCraft\Dashboard\Layout\VAlign;
use SugarCraft\Dashboard\Layout\VStack;
use SugarCraft\Dashboard\Layout\Window;
use SugarCraft\Dashboard\Layout\ZStack;
use SugarCraft\Dashboard\Keys\KeyMap;
use SugarCraft\Style\Border;
use SugarCraft\Style\VAlign as StyleVAlign;

/**
 * D-16 carry across the whole layout family (findings sugar-dashboard-012
 * and sugar-dashboard-069).
 *
 * The box a container was allocated lives in private ?int props that only
 * setSize() writes; the wither family rebuilds through `new self(...)`, so
 * every wither silently dropped it and `->setSize(80,24)->withGap(2)`
 * rendered at natural size while `->withGap(2)->setSize(80,24)` did not -
 * an order-dependent footgun on the primary composition API. GridLayout,
 * TileLayout and RatioGrid already re-apply the dims (the pins in
 * LayoutWitherCarryTest); these are the 14 classes that did not.
 *
 * Two laws are pinned per class:
 *  1. an identity wither must not move a single byte of the sized frame;
 *  2. sizing then withering must equal withering then sizing, in render()
 *     bytes and in innerSize().
 *
 * Law 2 is the one that fails before the fix, and it is checked against
 * every public wither of the class, not one representative.
 */
final class AllocationCarryTest extends TestCase
{
    private const WIDTH = 80;
    private const HEIGHT = 24;

    /**
     * Every class whose setSize()/with*() chain must come back typed
     * concrete instead of as the bare Sizer interface (finding 069).
     */
    private const CHAINED = [
        FlexLayout::class,
        Stack::class,
        HStack::class,
        VStack::class,
        ZStack::class,
        StackLayout::class,
        Frame::class,
        Pad::class,
        Center::class,
        Split::class,
        Window::class,
        Panel::class,
        Sidebar::class,
        Screen::class,
        KeyMap::class,
    ];

    // ─── The 14 layout classes ─────────────────────────────────────

    public function testFlexLayoutCarriesTheAllocation(): void
    {
        $items = [self::probe(), self::text('beta')];
        $this->assertCarries(
            FlexLayout::class,
            new FlexLayout($items),
            'withGap',
            [
                'withItem' => fn (object $l): object => $l->withItem(self::text('gamma')),
                'withDirection' => fn (object $l): object => $l->withDirection(FlexDirection::Column),
                'withWrap' => fn (object $l): object => $l->withWrap(FlexWrap::Wrap),
                'withJustify' => fn (object $l): object => $l->withJustify(JustifyContent::End),
                'withAlignItems' => fn (object $l): object => $l->withAlignItems(AlignItems::Center),
                'withGap' => fn (object $l): object => $l->withGap(0),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testStackCarriesTheAllocation(): void
    {
        $items = [self::probe(), self::text('beta')];
        $this->assertCarries(
            Stack::class,
            new Stack($items, 0),
            'withItems',
            [
                'withItems' => fn (object $l): object => $l->withItems($items),
                'withAppended' => fn (object $l): object => $l->withAppended(self::text('gamma')),
                'withPrepended' => fn (object $l): object => $l->withPrepended(self::text('gamma')),
                'withSpacing' => fn (object $l): object => $l->withSpacing(2),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testHStackCarriesTheAllocation(): void
    {
        $items = [self::probe(), self::text('beta')];
        $this->assertCarries(
            HStack::class,
            new HStack($items, 0, HAlign::Left),
            'withItems',
            [
                'withItems' => fn (object $l): object => $l->withItems($items),
                'withAppended' => fn (object $l): object => $l->withAppended(self::text('gamma')),
                'withPrepended' => fn (object $l): object => $l->withPrepended(self::text('gamma')),
                'withSpacing' => fn (object $l): object => $l->withSpacing(2),
                'withAlignment' => fn (object $l): object => $l->withAlignment(HAlign::Center),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testVStackCarriesTheAllocation(): void
    {
        $items = [self::probe(), self::text('beta')];
        $this->assertCarries(
            VStack::class,
            new VStack($items, 0, HAlign::Left),
            'withItems',
            [
                'withItems' => fn (object $l): object => $l->withItems($items),
                'withAppended' => fn (object $l): object => $l->withAppended(self::text('gamma')),
                'withPrepended' => fn (object $l): object => $l->withPrepended(self::text('gamma')),
                'withSpacing' => fn (object $l): object => $l->withSpacing(2),
                'withAlignment' => fn (object $l): object => $l->withAlignment(HAlign::Center),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testZStackCarriesTheAllocation(): void
    {
        // ZStack paints the TOP (last) layer, so the sizing probe has to sit
        // last or the box it was handed never reaches the bytes.
        $items = [self::text('beta'), self::probe()];
        $this->assertCarries(
            ZStack::class,
            new ZStack($items, HAlign::Center, VAlign::Middle),
            'withItems',
            [
                'withItems' => fn (object $l): object => $l->withItems($items),
                'withTop' => fn (object $l): object => $l->withTop(self::text('gamma')),
                'withBottom' => fn (object $l): object => $l->withBottom(self::text('gamma')),
                'withAlignment' => fn (object $l): object => $l->withAlignment(HAlign::Center),
                'withVAlignment' => fn (object $l): object => $l->withVAlignment(VAlign::Middle),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testStackLayoutCarriesTheAllocation(): void
    {
        $items = [self::probe(), self::text('beta')];
        $this->assertCarries(
            StackLayout::class,
            new StackLayout($items, 0, LayoutDirection::Vertical),
            'withItems',
            [
                'withItems' => fn (object $l): object => $l->withItems($items),
                'withSpacing' => fn (object $l): object => $l->withSpacing(2),
            ],
        );
    }

    public function testFrameCarriesTheAllocation(): void
    {
        $this->assertCarries(
            Frame::class,
            new Frame(self::probe()),
            'withPadding',
            [
                'withBorder' => fn (object $l): object => $l->withBorder(Border::rounded()),
                'withBorderColor' => fn (object $l): object => $l->withBorderColor(Color::hex('#874BFD')),
                'withPadding' => fn (object $l): object => $l->withPadding(1),
                'withPaddingXY' => fn (object $l): object => $l->withPaddingXY(2, 3),
                'withTitle' => fn (object $l): object => $l->withTitle('status'),
                'withVerticalAlign' => fn (object $l): object => $l->withVerticalAlign(StyleVAlign::Middle),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testPadCarriesTheAllocation(): void
    {
        $this->assertCarries(
            Pad::class,
            new Pad(self::probe()),
            'withPadding',
            [
                'withPadding' => fn (object $l): object => $l->withPadding(0),
                'withPaddingXY' => fn (object $l): object => $l->withPaddingXY(2, 3),
                'withPaddingArray' => fn (object $l): object => $l->withPaddingArray([1, 2, 1, 2]),
                'withBorder' => fn (object $l): object => $l->withBorder(true),
                'withVerticalAlign' => fn (object $l): object => $l->withVerticalAlign(StyleVAlign::Middle),
            ],
        );
    }

    public function testCenterCarriesTheAllocation(): void
    {
        $this->assertCarries(
            Center::class,
            new Center(self::probe()),
            'withMinWidth',
            [
                'withMinWidth' => fn (object $l): object => $l->withMinWidth(0),
                'withMinHeight' => fn (object $l): object => $l->withMinHeight(6),
                'withContent' => fn (object $l): object => $l->withContent(self::text('other')),
            ],
        );
    }

    public function testSplitCarriesTheAllocation(): void
    {
        // Split falls back to 80x24 out of its own ?? literals when it was
        // never sized, so the acceptance box would be invisible here; the
        // carry is pinned against a box only setSize() can produce.
        $this->assertCarries(
            Split::class,
            new Split([self::probe(), self::probe()]),
            'withShowDividers',
            [
                'withDirection' => fn (object $l): object => $l->withDirection(SplitDirection::Vertical),
                'withRatios' => fn (object $l): object => $l->withRatios([0.3, 0.7]),
                'withShowDividers' => fn (object $l): object => $l->withShowDividers(true),
                'withDividerColor' => fn (object $l): object => $l->withDividerColor(Color::hex('#808080')),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
            63,
            17,
        );
    }

    public function testWindowCarriesTheAllocation(): void
    {
        $this->assertCarries(
            Window::class,
            new Window(self::probe()),
            'withPadding',
            [
                'withTitle' => fn (object $l): object => $l->withTitle('main'),
                'withTitleColor' => fn (object $l): object => $l->withTitleColor(Color::hex('#874BFD')),
                'withBorderColor' => fn (object $l): object => $l->withBorderColor(Color::hex('#808080')),
                'withPadding' => fn (object $l): object => $l->withPadding(1),
                'withPaddingXY' => fn (object $l): object => $l->withPaddingXY(2, 3),
                'withControls' => fn (object $l): object => $l->withControls('q: quit'),
                'withShadow' => fn (object $l): object => $l->withShadow(true),
                'withVerticalAlign' => fn (object $l): object => $l->withVerticalAlign(StyleVAlign::Middle),
            ],
        );
    }

    public function testPanelCarriesTheAllocation(): void
    {
        $this->assertCarries(
            Panel::class,
            new Panel(self::probe()),
            'withStyle',
            [
                'withContent' => fn (object $l): object => $l->withContent(self::text('other')),
                'withTitle' => fn (object $l): object => $l->withTitle('cpu'),
                'withHeader' => fn (object $l): object => $l->withHeader('load'),
                'withFooter' => fn (object $l): object => $l->withFooter('ok'),
                'withBorderColor' => fn (object $l): object => $l->withBorderColor(Color::hex('#808080')),
                'withTitleColor' => fn (object $l): object => $l->withTitleColor(Color::hex('#874BFD')),
                'withStyle' => fn (object $l): object => $l->withStyle('single'),
                'withTheme' => fn (object $l): object => $l->withTheme(Theme::dark()),
            ],
        );
    }

    public function testSidebarCarriesTheAllocation(): void
    {
        $items = [['label' => 'files'], ['label' => 'search'], ['label' => 'help']];
        $this->assertCarries(
            Sidebar::class,
            new Sidebar($items),
            'withCollapsed',
            [
                'withItems' => fn (object $l): object => $l->withItems($items),
                'withTitle' => fn (object $l): object => $l->withTitle('nav'),
                'withBorderColor' => fn (object $l): object => $l->withBorderColor(Color::hex('#808080')),
                'withActiveColor' => fn (object $l): object => $l->withActiveColor(Color::hex('#FF0000')),
                'withInactiveColor' => fn (object $l): object => $l->withInactiveColor(Color::hex('#00FF00')),
                'withBgColor' => fn (object $l): object => $l->withBgColor(Color::hex('#101010')),
                'withCollapsed' => fn (object $l): object => $l->withCollapsed(false),
                'withActiveItem' => fn (object $l): object => $l->withActiveItem(1),
            ],
        );
    }

    public function testScreenCarriesTheAllocation(): void
    {
        // Screen::DEFAULT_WIDTH/HEIGHT are exactly 80x24, so the acceptance
        // box is what an unsized Screen already resolves to; pin the carry
        // against a box only setSize() can hand it.
        $this->assertCarries(
            Screen::class,
            new Screen(self::probe()),
            'withShowCursor',
            [
                'withAlternateScreen' => fn (object $l): object => $l->withAlternateScreen(true),
                'withShowCursor' => fn (object $l): object => $l->withShowCursor(false),
                'withEnableMouse' => fn (object $l): object => $l->withEnableMouse(true),
                'withContent' => fn (object $l): object => $l->withContent(self::text('other')),
                'withAlternateScreenEnabled' => fn (object $l): object => $l->withAlternateScreenEnabled(),
                'withAlternateScreenDisabled' => fn (object $l): object => $l->withAlternateScreenDisabled(),
            ],
            63,
            17,
        );
    }

    public function testKeyMapCarriesTheAllocation(): void
    {
        // KeyMap is the wrapper half of the family: setSize() pushes the box
        // into the managed content, so a content swap has to re-apply it or
        // innerSize() keeps reporting a box the newcomer never received.
        $this->assertCarries(
            KeyMap::class,
            new KeyMap(self::probe()),
            'withContent',
            [
                'withContent' => fn (object $l): object => $l->withContent(self::probe()),
                'withAction' => fn (object $l): object => $l->withAction('x', static fn (): Item => self::text('handled')),
            ],
        );
    }

    // ─── Chain typing (finding sugar-dashboard-069) ────────────────

    public function testSetSizeAndWithersDeclareConcreteChainTypes(): void
    {
        foreach (self::CHAINED as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $name = $method->getName();
                if ($name !== 'setSize' && ! str_starts_with($name, 'with')) {
                    continue;
                }

                $type = $method->getReturnType();
                $this->assertInstanceOf(
                    ReflectionNamedType::class,
                    $type,
                    "$class::$name() must declare a single return type",
                );
                $this->assertSame(
                    'static',
                    $type->getName(),
                    "$class::$name() still types its chain as {$type->getName()} - a caller past setSize() loses the concrete class (finding sugar-dashboard-069)",
                );
            }
        }
    }

    // ─── Harness ───────────────────────────────────────────────────

    /**
     * Pin both carry laws for one class.
     *
     * @param class-string $label the subject class, for failure text
     * @param object $base the subject, never sized
     * @param string $identity name of a wither whose argument equals the current value
     * @param array<string, Closure(object): object> $withers every public wither of the class
     */
    private function assertCarries(string $label, object $base, string $identity, array $withers, int $width = self::WIDTH, int $height = self::HEIGHT): void
    {
        $sized = $base->setSize($width, $height);

        // A box the class ignores cannot prove a carry: fail loudly here
        // rather than let the two laws below pass for the wrong reason.
        $this->assertNotSame(
            $base->render(),
            $sized->render(),
            "$label: a {$width}x{$height} allocation is invisible in render() - the pins below would prove nothing",
        );

        $this->assertArrayHasKey($identity, $withers, "$label: no identity wither registered");

        // 1. An identity wither must not move a single byte of the frame.
        $carried = $withers[$identity]($sized);
        $this->assertSame(
            $sized->render(),
            $carried->render(),
            "$label: {$identity}() dropped the {$width}x{$height} allocation",
        );

        // 2. Order must not matter: size-then-wither == wither-then-size.
        foreach ($withers as $name => $apply) {
            $after = $apply($sized);
            $before = $apply($base)->setSize($width, $height);

            $this->assertSame(
                $before->render(),
                $after->render(),
                "$label: $name() is order-dependent - the allocation does not survive it",
            );
            $this->assertSame(
                $before->innerSize(),
                $after->innerSize(),
                "$label: $name() loses the allocation in innerSize()",
            );
        }
    }

    /**
     * A child that paints exactly the box its container handed it, so a
     * dropped allocation shows up as a byte difference in the parent.
     */
    private static function probe(): SizedItem
    {
        return new class implements SizedItem {
            private ?int $w = null;
            private ?int $h = null;

            public function setSize(int $width, int $height): Sizer
            {
                $clone = clone $this;
                $clone->w = $width;
                $clone->h = $height;

                return $clone;
            }

            public function innerSize(): array
            {
                return [$this->w ?? 0, $this->h ?? 0];
            }

            public function render(): string
            {
                $w = (int) $this->w;
                $h = (int) $this->h;
                if ($w <= 0 && $h <= 0) {
                    return 'unsized';
                }

                return implode("\n", array_fill(0, max(1, $h), str_repeat('#', max(1, $w))));
            }
        };
    }

    /**
     * A plain fixed-content item - enough to keep a container non-empty.
     */
    private static function text(string $text): Item
    {
        return new class($text) implements Item {
            public function __construct(private readonly string $text) {}

            public function render(): string
            {
                return $this->text;
            }
        };
    }
}
