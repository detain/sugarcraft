<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use SugarCraft\Toast\{Action, Alert, Position, SymbolSet, Toast, ToastType};
use SugarCraft\Core\Util\Color;
use SugarCraft\Testing\Snapshot\Assertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Golden-file snapshot tests for Toast Buffer rendering.
 *
 * These tests capture the byte-exact ANSI output of view() to detect
 * unintended changes to terminal rendering.
 */
final class GoldenRenderTest extends TestCase
{
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->fixturesDir = __DIR__ . '/fixtures';
    }

    public function testEmptyQueueRendersBackground(): void
    {
        $t = Toast::new(50)->withPosition(Position::TopLeft);
        $bg = \str_repeat("line\n", 12);
        $output = $t->view($bg, 80, 12);

        $this->assertNotEmpty($output);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/empty-queue.golden',
            $output,
        );
    }

    public function testSingleInfoAlertRendersAnsi(): void
    {
        $t = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->info('Operation completed successfully');
        $bg = \str_repeat("line\n", 12);
        $output = $t->view($bg, 80, 12);

        $this->assertNotEmpty($output);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/single-info-alert.golden',
            $output,
        );
    }

    public function testThreeStackedAlertsRendersAnsi(): void
    {
        $t = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->error('Something went wrong')
            ->warning('This is a warning')
            ->info('Here is some information');
        $bg = \str_repeat("line\n", 12);
        $output = $t->view($bg, 80, 12);

        $this->assertNotEmpty($output);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/three-stacked-alerts.golden',
            $output,
        );
    }

    public function testMaxConcurrentAlertsRendersAnsi(): void
    {
        $t = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->withMaxConcurrent(3)
            ->info('Alert 1')
            ->info('Alert 2')
            ->info('Alert 3')
            ->info('Alert 4'); // This one should be dropped (DropOldest)
        $bg = \str_repeat("line\n", 12);
        $output = $t->view($bg, 80, 12);

        $this->assertNotEmpty($output);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/max-concurrent-alerts.golden',
            $output,
        );
    }

    // ─── Golden expansion (sugar-toast-STEP-11, covers sugar-toast-018) ────

    /**
     * The missing visual scenes, each named by its dataset key. The four
     * pre-expansion goldens above pin TopLeft/Unicode/unstyled/plain stacks;
     * these pin the surfaces that were loose on substring asserts only —
     * progress rows, per-alert styled chrome, the action fold row,
     * fit-content narrowness, the non-top placement families and the Ascii
     * chrome set — so a regression that shifts surrounding chrome bytes
     * without deleting a pinned substring now reddens a golden.
     *
     * Minted through the house regen discipline: UPDATE_GOLDENS=1 is
     * create-only, so an existing baseline moves only by explicit
     * delete-and-re-mint.
     *
     * @return array<string, array{0: string, 1: callable(): string}>
     */
    public static function visualScenes(): array
    {
        return [
            'progress box' => [
                'progress-box.golden',
                static fn (): string => Toast::new(50)
                    ->withPosition(Position::TopLeft)
                    ->progressToast(ToastType::Info, 'Uploading...', 0.5)
                    ->view(\str_repeat("line\n", 12), 80, 12),
            ],
            'styled alerts (fg/bg/border)' => [
                'styled-alerts.golden',
                static function (): string {
                    // The hex trio mirrors ToastStyledRenderTest: the styled
                    // box pins truecolor fill/text/border SGR and STEP-15's
                    // border-by-grid-position law; the plain neighbour pins
                    // that styling does not bleed across boxes in a stack.
                    $styled = (new Alert(ToastType::Info, 'Styled message'))
                        ->withBackgroundColor(Color::hex('#1E3A5F'))
                        ->withForegroundColor(Color::hex('#E5E7EB'))
                        ->withBorderColor(Color::hex('#3B82F6'));

                    return Toast::new(50)
                        ->withPosition(Position::TopLeft)
                        ->push($styled)
                        ->push(new Alert(ToastType::Error, 'Plain neighbour'))
                        ->view(\str_repeat("line\n", 12), 80, 12);
                },
            ],
            'actions + [+N more] fold' => [
                'actions-fold.golden',
                static function (): string {
                    // 67 doors past the MAX_ACTIONS_PER_ALERT=64 cap: 64
                    // '[An]' button rows plus the expandable '[+3 more]' fold
                    // row. ToastMessageCapTest pins the rect math; this pins
                    // the bytes. Canvas 72 rows so the 68-row box fits whole
                    // and the stack fold-to-fit pass stays out of the scene.
                    $actions = [];
                    for ($i = 1; $i <= 67; $i++) {
                        $actions[] = Action::new("A{$i}", static function () {});
                    }

                    return Toast::new(50)
                        ->withPosition(Position::TopLeft)
                        ->alert(ToastType::Info, 'many doors', null, $actions)
                        ->view(\str_repeat("line\n", 72), 80, 72);
                },
            ],
            'fit-content narrow' => [
                'fit-content-narrow.golden',
                static fn (): string => Toast::new(50)
                    ->withFitContent(10)
                    ->withPosition(Position::TopLeft)
                    ->info('Hi')
                    ->view(\str_repeat(\str_repeat('B', 24) . "\n", 12), 24, 12),
            ],
            'Bottom/Middle placement' => [
                'bottom-middle-placement.golden',
                static function (): string {
                    // One file, both non-top families: a single view() places
                    // the whole stack at one anchor, so the scene is the two
                    // renders back to back over one blank separator row —
                    // bottom-centered first, middle-centered second.
                    $bg = \str_repeat("line\n", 12);

                    $bottom = Toast::new(50)
                        ->withPosition(Position::BottomCenter)
                        ->info('Bottom anchor')
                        ->view($bg, 80, 12);

                    $middle = Toast::new(50)
                        ->withPosition(Position::MiddleCenter)
                        ->info('Middle anchor')
                        ->view($bg, 80, 12);

                    return $bottom . "\n" . $middle;
                },
            ],
            'Ascii symbol set' => [
                'ascii-symbol-set.golden',
                static fn (): string => Toast::new(50)
                    ->withPosition(Position::TopLeft)
                    ->withSymbolSet(SymbolSet::Ascii)
                    ->info('Hi')
                    ->view(\str_repeat("line\n", 12), 80, 12),
            ],
        ];
    }

    #[DataProvider('visualScenes')]
    public function testVisualSceneRendersAnsi(string $fixture, callable $render): void
    {
        $output = $render();

        $this->assertNotEmpty($output);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/' . $fixture,
            $output,
        );
    }
}
