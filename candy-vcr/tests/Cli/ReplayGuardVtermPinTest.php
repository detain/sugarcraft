<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Cli\ReplayCommand;

/**
 * Migration pins for P3-1c-vcr: the replay guard constants now derive from
 * sugar-vterm's Mode\AltScreen catalog instead of hand-rolled bytes.
 *
 * Two independent truths are pinned here. The guard must still emit EXACTLY
 * the bytes candy-vcr shipped with before the migration (the expectations
 * below are historical literals written independently of the library
 * constants, so a flip of either side reddens this file). And the derivation
 * itself is structural: the source lines that DEFINE the constants must
 * reference the AltScreen catalog — re-attaching raw literals to the consts
 * while the bytes still happen to agree would silently undo the migration,
 * and that detach must not pass.
 */
final class ReplayGuardVtermPinTest extends TestCase
{
    public function testGuardConstantsStillEmitTheHistoricalBytes(): void
    {
        self::assertSame("\x1b[?1049s", self::constValue(ReplayCommand::class, 'SCREEN_GUARD_SAVE'));
        self::assertSame("\x1b[?1049u\x1b[?25h\x1b[0m", self::constValue(ReplayCommand::class, 'SCREEN_GUARD_RESTORE'));
    }

    public function testTheGuardConstantsAreDerivedFromTheVtermCatalog(): void
    {
        $source = file_get_contents(__DIR__ . '/../../src/Cli/ReplayCommand.php');
        self::assertIsString($source, 'ReplayCommand source must be readable from the pin');

        $save = self::guardDefinitionLine($source, 'SCREEN_GUARD_SAVE');
        $restore = self::guardDefinitionLine($source, 'SCREEN_GUARD_RESTORE');

        self::assertStringContainsString('AltScreen::SAVE', $save);
        self::assertStringContainsString('AltScreen::RESTORE_GUARD', $restore);
    }

    /**
     * @return string the single source line that defines the named guard constant
     */
    private static function guardDefinitionLine(string $source, string $constant): string
    {
        $matches = [];
        $found = preg_match('/public const ' . $constant . '\s*=.*$/m', $source, $matches);

        self::assertSame(1, $found, 'the ' . $constant . ' definition must exist in source');

        return $matches[0];
    }

    /**
     * Reads a class constant through reflection so PHPStan cannot constant-
     * fold it against the historical literal in the pin: these are golden
     * byte pins and the comparison must stay a live runtime check.
     *
     * @param class-string $class
     */
    private static function constValue(string $class, string $name): string
    {
        $value = (new \ReflectionClassConstant($class, $name))->getValue();
        self::assertIsString($value);

        return $value;
    }
}
