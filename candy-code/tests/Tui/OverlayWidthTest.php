<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tui\DirectoryPicker\DirectoryPicker;
use SugarCraft\Code\Tui\HistorySearch;
use SugarCraft\Code\Tui\MessagePicker\MessagePicker;
use SugarCraft\Code\Tui\OverlayWidth;
use SugarCraft\Code\Tui\PermissionModal\PermissionModalGeometry;
use SugarCraft\Code\Tui\SessionPicker;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * The one width ladder the centered overlays share: the pickers and the key
 * reference keep the width they always had on an 80-column pane and grow on
 * a wide one, the way the command palette and the permission modal do.
 */
final class OverlayWidthTest extends TestCase
{
    protected function tearDown(): void
    {
        KeyBindingRegistry::useOverrides([]);
        parent::tearDown();
    }

    public function testTheLadderKeepsItsFloorGrowsWithContentAndStopsAtItsCap(): void
    {
        self::assertSame(60, OverlayWidth::inner(80, 10, 60, 140, 6), 'short content keeps the floor');
        self::assertSame(64, OverlayWidth::inner(80, 500, 60, 140, 6), 'the pane share caps it');
        self::assertSame(140, OverlayWidth::inner(250, 500, 60, 140, 6), 'the ceiling caps it');
        self::assertSame(90, OverlayWidth::inner(250, 90, 60, 140, 6), 'content drives it in between');
        self::assertSame(34, OverlayWidth::inner(40, 500, 60, 140, 6), 'a narrow pane gives the whole pane less chrome, as before');
    }

    public function testTheModalGeometryIsTheSharedLadder(): void
    {
        foreach ([[20, 400], [80, 30], [80, 400], [160, 90], [250, 400]] as [$cols, $natural]) {
            self::assertSame(
                OverlayWidth::inner($cols, $natural, PermissionModalGeometry::MIN_INNER, PermissionModalGeometry::MAX_INNER, PermissionModalGeometry::CHROME_COLS),
                PermissionModalGeometry::for($cols, 40, $natural)->inner(),
            );
        }
    }

    /**
     * @return iterable<string, array{\Closure(int, int, int): array{0: int, 1: int}, int}>
     */
    public static function pickers(): iterable
    {
        yield 'session picker' => [SessionPicker::overlayGeometry(...), 20];
        yield 'history search' => [HistorySearch::overlayGeometry(...), 16];
        yield 'message picker' => [MessagePicker::overlayGeometry(...), 16];
        yield 'directory picker' => [DirectoryPicker::overlayGeometry(...), 16];
    }

    /**
     * @param \Closure(int, int, int): array{0: int, 1: int} $geometry
     */
    #[DataProvider('pickers')]
    public function testEveryPickerKeepsItsOldWidthOnANarrowPaneAndGrowsOnAWideOne(\Closure $geometry, int $least): void
    {
        $chrome = Renderer::SHELL_CHROME_COLS;
        foreach ([80, 60, 30] as $cols) {
            $inner = max(20, $cols - $chrome);
            self::assertSame(max($least, min($inner - 4, 76)), $geometry($cols, 40, $chrome)[0], "the old width at {$cols} columns");
        }
        self::assertSame(OverlayWidth::PICKER_MAX, $geometry(250, 40, $chrome)[0], 'a 250-column pane widens the picker to its ceiling');
        self::assertGreaterThan(76, $geometry(160, 40, $chrome)[0], 'a 160-column pane widens it too');
        self::assertSame(36, $geometry(250, 40, $chrome)[1], 'the height rule is unchanged');
    }

    public function testTheKeyReferenceWidensToItsLongestRowWhereThePaneHasRoom(): void
    {
        self::assertSame(64 + 4, self::width($this->keyHelp(80, 40)), 'an 80-column pane keeps the old width');

        // Tall enough that every row is in one viewport: on a wide pane no
        // description is clipped any more.
        $box = $this->keyHelp(250, 300);
        self::assertGreaterThan(64 + 4, self::width($box), 'the shipped rows are wider than the old box');
        self::assertLessThanOrEqual(100 + 4, self::width($box), 'up to its ceiling');
        $text = Ansi::strip($box);
        foreach (KeyBindingRegistry::live() as $binding) {
            self::assertStringContainsString($binding->description, $text, 'painted in full on a wide pane');
        }

        KeyBindingRegistry::useOverrides([KeyBindingRegistry::COMMAND_BINDING_PREFIX . str_repeat('verylongcommandname', 5) => 'ctrl+g']);
        self::assertSame(100 + 4, self::width($this->keyHelp(250, 40)), 'a user row past the ceiling stops at it');
        self::assertSame(64 + 4, self::width($this->keyHelp(80, 40)));
    }

    private function keyHelp(int $cols, int $rows): string
    {
        $chat = (new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
        ))->withSize($cols, $rows)->withKeyHelp(0);
        $rendered = (new \ReflectionMethod(Renderer::class, 'renderKeyHelp'))
            ->invoke(null, $chat, $chat->theme(), Renderer::publishedFrame());
        self::assertIsString($rendered);
        self::assertNotSame('', $rendered, "fixture: a box at {$cols} columns");

        return $rendered;
    }

    private static function width(string $box): int
    {
        return Width::of(explode("\n", Ansi::strip($box))[0]);
    }
}
