<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Palette;

use SugarCraft\Code\Palette\PaletteAction;
use PHPUnit\Framework\TestCase;

final class PaletteActionTest extends TestCase
{
    public function testEveryActionHasALabelAndCategory(): void
    {
        foreach (PaletteAction::all() as $action) {
            $this->assertNotSame('', $action->label());
            $this->assertNotSame('', $action->category());
        }
    }

    public function testByLabelResolvesBackToTheSameAction(): void
    {
        foreach (PaletteAction::all() as $action) {
            $this->assertSame($action, PaletteAction::byLabel($action->label()));
        }
    }

    public function testByLabelReturnsNullForUnknownLabel(): void
    {
        $this->assertNull(PaletteAction::byLabel('Not a real action'));
    }

    public function testAnActionNamesTheKeyThatRunsItsCommand(): void
    {
        $this->assertSame('Ctrl+N', PaletteAction::NewSession->shortcut());
        $this->assertSame('Ctrl+C', PaletteAction::Exit->shortcut());
        $this->assertNull(PaletteAction::SwitchTheme->shortcut(), 'a command without a key names none');
    }
}
