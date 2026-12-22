<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Toast;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Toast\Level;
use SugarCraft\Dashboard\Components\Toast\Notification;
use SugarCraft\Dashboard\Components\Toast\NotificationQueue;
use SugarCraft\Dashboard\Components\Toast\Toast;
use SugarCraft\Charts\Plot\Foundation\Theme;
use SugarCraft\Toast\ToastType;

/**
 * Adapter tests for the sugar-toast migration: Level -> ToastType mapping,
 * per-level palette, the queue bridge, and Notification DTO stability.
 */
final class ToastAdapterTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Level -> ToastType mapping
    // ═══════════════════════════════════════════════════════════════

    /**
     * @return iterable<string, array{0: Level, 1: ToastType}>
     */
    public static function provideLevelTypePairs(): iterable
    {
        yield 'info'    => [Level::Info, ToastType::Info];
        yield 'warning' => [Level::Warning, ToastType::Warning];
        yield 'error'   => [Level::Error, ToastType::Error];
        yield 'success' => [Level::Success, ToastType::Success];
    }

    /**
     * @dataProvider provideLevelTypePairs
     */
    public function testTypeForLevelMapsEachLevel(Level $level, ToastType $expected): void
    {
        $this->assertSame($expected, Toast::typeForLevel($level));
        // The two enums share string values, so the mapping is value-stable.
        $this->assertSame($level->value, $expected->value);
    }

    // ═══════════════════════════════════════════════════════════════
    // fromNotification — icon + per-level palette
    // ═══════════════════════════════════════════════════════════════

    /**
     * @return iterable<string, array{0: Level, 1: string, 2: string}>
     */
    public static function provideLevelRendering(): iterable
    {
        // level => [engine icon, per-level border truecolor SGR fragment]
        yield 'info'    => [Level::Info, 'ℹ', '38;2;59;130;246'];
        yield 'warning' => [Level::Warning, '⚠', '38;2;245;158;11'];
        yield 'error'   => [Level::Error, '✖', '38;2;239;68;68'];
        yield 'success' => [Level::Success, '✔', '38;2;34;197;94'];
    }

    /**
     * @dataProvider provideLevelRendering
     */
    public function testFromNotificationMapsLevelIconAndColor(Level $level, string $icon, string $borderSgr): void
    {
        $toast = Toast::fromNotification(new Notification('payload', $level));
        $rendered = $toast->render();

        $this->assertStringContainsString('payload', $rendered);
        $this->assertStringContainsString($icon, $rendered, "expected {$level->value} icon");
        $this->assertStringContainsString($borderSgr, $rendered, "expected {$level->value} border colour");
    }

    public function testFromNotificationPreservesTitle(): void
    {
        $toast = Toast::fromNotification(Notification::warning('body text', 'Heads up'));
        $rendered = $toast->render();

        $this->assertStringContainsString('Heads up', $rendered);
        $this->assertStringContainsString('body text', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // fromQueue bridge
    // ═══════════════════════════════════════════════════════════════

    public function testFromQueueReturnsNullWhenEmpty(): void
    {
        $this->assertNull(Toast::fromQueue(NotificationQueue::new()));
    }

    public function testFromQueueRendersCurrentHead(): void
    {
        $queue = NotificationQueue::new()
            ->push(Notification::error('first fault'))
            ->push(Notification::info('later note'));

        $toast = Toast::fromQueue($queue);

        $this->assertInstanceOf(Toast::class, $toast);
        $rendered = $toast->render();
        // current() is the oldest active item (FIFO head).
        $this->assertStringContainsString('first fault', $rendered);
        $this->assertStringContainsString('✖', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Notification DTO shape (must stay byte-stable)
    // ═══════════════════════════════════════════════════════════════

    public function testNotificationDtoShapeUnchanged(): void
    {
        $n = new Notification('hello', Level::Error, 'Title');
        $this->assertSame('hello', $n->message);
        $this->assertSame(Level::Error, $n->level);
        $this->assertSame('Title', $n->title);
    }

    public function testNotificationDefaultsInfoLevelAndNullTitle(): void
    {
        $n = new Notification('only message');
        $this->assertSame(Level::Info, $n->level);
        $this->assertNull($n->title);
    }

    /**
     * @return iterable<string, array{0: callable(): Notification, 1: Level}>
     */
    public static function provideNotificationFactories(): iterable
    {
        yield 'info'    => [static fn (): Notification => Notification::info('m'), Level::Info];
        yield 'warning' => [static fn (): Notification => Notification::warning('m'), Level::Warning];
        yield 'error'   => [static fn (): Notification => Notification::error('m'), Level::Error];
        yield 'success' => [static fn (): Notification => Notification::success('m'), Level::Success];
    }

    /**
     * @dataProvider provideNotificationFactories
     *
     * @param callable(): Notification $make
     */
    public function testNotificationFactoriesSetLevel(callable $make, Level $expected): void
    {
        $n = $make();
        $this->assertSame('m', $n->message);
        $this->assertSame($expected, $n->level);
        $this->assertNull($n->title);
    }

    // ═══════════════════════════════════════════════════════════════
    // Theme seam on the DTO bridge (finding 136)
    // ═══════════════════════════════════════════════════════════════

    public function testFromNotificationTakesTheThemeSeam(): void
    {
        $theme = Theme::dark();

        $themed = Toast::fromNotification(new Notification('payload', Level::Warning), $theme)->render();

        // Theme::dark(): warning #E0AF68 borders a warning, background
        // #1A1B26 fills the box; the built-in amber #F59E0B and brown #451A03
        // are gone rather than layered under.
        $this->assertStringContainsString('38;2;224;175;104', $themed);
        $this->assertStringContainsString('48;2;26;27;38', $themed);
        $this->assertStringNotContainsString('38;2;245;158;11', $themed);
        $this->assertStringNotContainsString('48;2;69;26;3', $themed);
        $this->assertStringContainsString('payload', $themed);
        $this->assertStringContainsString('⚠', $themed, 'the severity icon still comes from the engine');
    }

    public function testFromNotificationWithoutAThemeIsUnchanged(): void
    {
        $this->assertSame(
            Toast::fromNotification(new Notification('payload', Level::Error))->render(),
            Toast::fromNotification(new Notification('payload', Level::Error), null)->render(),
        );
    }

    public function testFromQueueForwardsTheThemeToTheHeadToast(): void
    {
        $theme = Theme::dark();
        $note = Notification::success('done');
        $queue = NotificationQueue::new()->push($note);

        $this->assertSame(
            Toast::fromNotification($note, $theme)->render(),
            Toast::fromQueue($queue, $theme)?->render(),
            'the queue bridge is a pass-through, not a second palette',
        );
        $this->assertNull(Toast::fromQueue(NotificationQueue::new(), $theme), 'the empty edge still answers null');
    }

    /**
     * The palette table on the severity VO is the ONE source of the built-in
     * triples: each row must be exactly what the matching preset and the DTO
     * bridge render, so the duplication finding 136 named (the same four
     * triples spelled twice) cannot come back unnoticed — and finding
     * sugar-dashboard-041's unification (the table living on Level, not per
     * component) stays true.
     */
    public function testBuiltInPaletteTableIsWhatEveryPresetAndBridgeRenders(): void
    {
        $palette = (new \ReflectionClass(Level::class))->getConstant('PALETTE');
        $this->assertIsArray($palette);
        $this->assertSame(
            ['info', 'warning', 'error', 'success'],
            array_map(static fn (Level $l): string => $l->value, Level::cases()),
            'the enum spelling the palette table is keyed by',
        );
        $this->assertCount(4, $palette, 'a palette row with no severity behind it');

        $presetFor = [
            'info' => static fn (): Toast => Toast::info('payload'),
            'warning' => static fn (): Toast => Toast::warning('payload'),
            'error' => static fn (): Toast => Toast::error('payload'),
            'success' => static fn (): Toast => Toast::success('payload'),
        ];

        foreach (Level::cases() as $level) {
            $this->assertArrayHasKey($level->value, $palette, "every severity needs its own palette row: {$level->value}");
            [$background, $foreground, $border] = $palette[$level->value];

            $expected = [
                '48;2;' . self::rgb($background),
                '38;2;' . self::rgb($foreground),
                '38;2;' . self::rgb($border),
            ];

            $fromPreset = $presetFor[$level->value]()->render();
            $fromBridge = Toast::fromNotification(new Notification('payload', $level))->render();

            foreach ($expected as $sgr) {
                $this->assertStringContainsString($sgr, $fromPreset, "preset {$level->value} must render its palette row");
                $this->assertStringContainsString($sgr, $fromBridge, "bridge {$level->value} must render its palette row");
            }
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // The widened severity door (finding sugar-dashboard-041)
    // ═══════════════════════════════════════════════════════════════

    /**
     * The ctor's type slot takes the library-wide Level VO and its string
     * spelling, not only the engine's ToastType, and every spelling lands on
     * the same rendered bytes.
     *
     * @return iterable<string, array{0: Level, 1: ToastType|string}>
     */
    public static function provideSeverityDoorSpellings(): iterable
    {
        foreach (Level::cases() as $level) {
            yield $level->value . ' as Level' => [$level, $level];
            yield $level->value . ' as string' => [$level, $level->value];
            yield $level->value . ' as ToastType' => [$level, $level->toToastType()];
        }
    }

    /**
     * @dataProvider provideSeverityDoorSpellings
     */
    public function testCtorSeverityDoorCoercesEverySpelling(Level $level, ToastType|Level|string $spelling): void
    {
        // All three spellings must land on the same bytes as the enum leg —
        // the door coerces, it does not re-style (colors stay the caller's
        // slots; only the engine severity is read off the type).
        $this->assertSame(
            (new Toast(message: 'payload', type: $level))->render(),
            (new Toast(message: 'payload', type: $spelling))->render(),
            'the widened door must coerce ' . $level->value . ' to the same engine severity',
        );
        // And the severity must actually reach the paint: the engine draws
        // its own icon from the coerced ToastType leg (its success glyph is
        // the engine's ✔, not the VO's ✓ — that is the engine's vocabulary,
        // not the door's).
        $this->assertStringContainsString(
            $level->toToastType()->unicodeIcon(),
            (new Toast(message: 'payload', type: $spelling))->render(),
            'coerced ' . $level->value . ' must paint its severity icon',
        );
    }

    public function testCtorDefaultSeverityIsInfo(): void
    {
        $this->assertSame(
            (new Toast(message: 'payload', type: Level::Info))->render(),
            (new Toast(message: 'payload'))->render(),
            'the unseverityed default stays the Info leg it always mapped to',
        );
    }

    /**
     * `#rrggbb` to the packed 24-bit SGR triplet the renderer emits.
     */
    private static function rgb(string $hex): string
    {
        return sprintf(
            '%d;%d;%d',
            (int) hexdec(substr($hex, 1, 2)),
            (int) hexdec(substr($hex, 3, 2)),
            (int) hexdec(substr($hex, 5, 2)),
        );
    }
}
