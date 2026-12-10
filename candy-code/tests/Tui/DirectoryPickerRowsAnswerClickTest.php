<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\DirectoryPicker\DirectoryPicker;

/**
 * D23 (plan :203): the folder picker's painted rows are click zones.
 *
 * The widget exposes a painted-geometry twin of {@see DirectoryPicker::render()}
 * ({@see DirectoryPicker::rowZoneLines()}) and an absolute
 * {@see DirectoryPicker::updateClick()} that ONLY moves the highlight —
 * activation (start here, descend, parent) stays keyboard, and the typed and
 * confirm legs are not a row list, so every row click there is refused.
 */
final class DirectoryPickerRowsAnswerClickTest extends TestCase
{
    private string $dir;

    private string $root;

    protected function setUp(): void
    {
        $this->dir = (string) \realpath(\sys_get_temp_dir()) . '/cm2-dirmouse-' . \bin2hex(\random_bytes(6));
        $this->root = $this->dir . '/project';
        foreach (['alpha', 'alpha/inner', 'beta', 'gamma'] as $sub) {
            \mkdir($this->root . '/' . $sub, 0o700, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (['alpha', 'beta', 'gamma'] as $sub) {
            @\chmod($this->root . '/' . $sub, 0o700);
        }
        \SugarCraft\Code\Tests\Server\Support\ProtocolFixture::removeTree($this->dir);
    }

    public function testPaintedRowsAreZoneLinesAndNothingElse(): void
    {
        $theme = Theme::byName('dark');
        $picker = DirectoryPicker::open($this->root);

        $page = $picker->render(40, 16, $theme);
        $lines = $picker->rowZoneLines(40, 16, $theme);

        // start-here plus the three directories: 4 rows, all on one screen.
        self::assertSame([0, 1, 2, 3], \array_keys($lines));
        foreach ($lines as $line) {
            self::assertStringContainsString($line, $page);
        }
    }

    public function testScrolledWindowKeepsOnlyPaintedRows(): void
    {
        $theme = Theme::byName('dark');
        $picker = DirectoryPicker::open($this->root);
        [$picker] = $picker->update(new KeyMsg(KeyType::End));
        $this->assertSame(3, $picker->selectedIndex());

        // body is max(1, 8 - 7) = 1 row: the window carries the highlighted
        // row 3 only, and the recorder must claim nothing else.
        $lines = $picker->rowZoneLines(40, 8, $theme);
        self::assertSame([3], \array_keys($lines));
        self::assertStringContainsString(reset($lines), $picker->render(40, 8, $theme));
    }

    public function testClickSelectsWithoutAction(): void
    {
        $theme = Theme::byName('dark');
        $picker = DirectoryPicker::open($this->root);

        [$next, $action] = $picker->updateClick(2);
        self::assertSame(2, $next->selectedIndex());
        self::assertNull($action, 'a click selects; activation stays keyboard');
        self::assertSame(0, $picker->selectedIndex(), 'the original is untouched');
        self::assertSame($picker->path(), $next->path(), 'no descent on a row click');
    }

    public function testClickOnTheSelectedRowIsIdentity(): void
    {
        $picker = DirectoryPicker::open($this->root);

        [$next, $action] = $picker->updateClick(0);
        self::assertSame($picker, $next);
        self::assertNull($action);
    }

    public function testClickOutsideTheRowsIsRefused(): void
    {
        $picker = DirectoryPicker::open($this->root);

        [$low] = $picker->updateClick(-1);
        self::assertSame($picker, $low);
        [$high] = $picker->updateClick(\count($picker->listing()->entries) + 99);
        self::assertSame($picker, $high);
    }

    public function testTypedLegRefusesEveryRow(): void
    {
        [$picker] = DirectoryPicker::open($this->root)->update(new KeyMsg(KeyType::Char, '/'));
        self::assertNotNull($picker->typedPath());

        [$next, $action] = $picker->updateClick(1);
        self::assertSame($picker, $next, 'while typing, the box is a path field, not a list');
        self::assertNull($action);
    }

    public function testConfirmLegRefusesEveryRow(): void
    {
        $picker = DirectoryPicker::open($this->root);
        [$picker] = $picker->update(new KeyMsg(KeyType::Down));
        [$picker] = $picker->update(new KeyMsg(KeyType::Right));
        [$picker] = $picker->update(new KeyMsg(KeyType::Char, 's'));
        self::assertNotNull($picker->confirming(), 'choosing a foreign root asks first');
        self::assertCount(1, $picker->listing()->entries, 'inside alpha the one row is inner/');

        [$next, $action] = $picker->updateClick(1);
        self::assertSame($picker, $next, 'while confirming, the box is a y/n prompt, not a list');
        self::assertNull($action);
    }

    public function testClickMovesAcrossTheWholeWindow(): void
    {
        $picker = DirectoryPicker::open($this->root);
        [$picker] = $picker->update(new KeyMsg(KeyType::End));
        self::assertSame(3, $picker->selectedIndex());

        [$next, $action] = $picker->updateClick(0);
        self::assertSame(0, $next->selectedIndex(), 'the click lands on the painted row exactly');
        self::assertNull($action);
    }

    public function testEmptyListingStillPaintsTheStartRowOnly(): void
    {
        $theme = Theme::byName('dark');
        $picker = DirectoryPicker::open($this->root . '/beta');

        $lines = $picker->rowZoneLines(40, 16, $theme);
        self::assertSame([0], \array_keys($lines), 'the "(no folders here)" state line is not a row');
    }
}
