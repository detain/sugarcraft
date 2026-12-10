<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Minesweeper\Support\Keymap;

/**
 * P4-3b: the shipped verb table, the fold semantics the map replaces, and
 * the keys.json loader. The file doors themselves belong to core's
 * KeyBindings::fromFile(); these pins prove the wiring (defaults arrive,
 * overrides REPLACE, and a refused slot never half-loads onto the table
 * the game boots from).
 */
final class KeymapTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:KeyMsg}>
     */
    public static function defaultPresses(): array
    {
        return [
            'up-arrow'    => ['up', new KeyMsg(KeyType::Up)],
            'up-vim'      => ['up', new KeyMsg(KeyType::Char, 'k')],
            'down-arrow'  => ['down', new KeyMsg(KeyType::Down)],
            'down-vim'    => ['down', new KeyMsg(KeyType::Char, 'j')],
            'left-arrow'  => ['left', new KeyMsg(KeyType::Left)],
            'left-vim'    => ['left', new KeyMsg(KeyType::Char, 'h')],
            'right-arrow' => ['right', new KeyMsg(KeyType::Right)],
            'right-vim'   => ['right', new KeyMsg(KeyType::Char, 'l')],
            'home'        => ['jumpStart', new KeyMsg(KeyType::Home)],
            'end'         => ['jumpEnd', new KeyMsg(KeyType::End)],
            'pageup'      => ['pageUp', new KeyMsg(KeyType::PageUp)],
            'pagedown'    => ['pageDown', new KeyMsg(KeyType::PageDown)],
            'space'       => ['reveal', new KeyMsg(KeyType::Space)],
            'enter'       => ['reveal', new KeyMsg(KeyType::Enter)],
            'space-rune'  => ['reveal', new KeyMsg(KeyType::Char, ' ')],
            'flag'        => ['flag', new KeyMsg(KeyType::Char, 'f')],
            'chord'       => ['chord', new KeyMsg(KeyType::Char, 'c')],
            'restart'     => ['restart', new KeyMsg(KeyType::Char, 'r')],
            'difficulty'  => ['difficulty', new KeyMsg(KeyType::Char, 'n')],
            'quit-q'      => ['quit', new KeyMsg(KeyType::Char, 'q')],
            'quit-esc'    => ['quit', new KeyMsg(KeyType::Escape)],
        ];
    }

    public function testTableDeclaresExactlyTheMapVerbs(): void
    {
        $this->assertSame(array_keys(Keymap::MAP), Keymap::table()->actions());
        foreach (Keymap::MAP as $id => $tokens) {
            $this->assertSame($tokens, Keymap::table()->tokens($id), $id);
        }
    }

    #[DataProvider('defaultPresses')]
    public function testEveryDefaultPressActuatesItsVerb(string $verb, KeyMsg $msg): void
    {
        $this->assertSame($verb, Keymap::table()->actionFor($msg));
    }

    public function testShiftAndCapsArriveAsThePlainVerb(): void
    {
        $keys = Keymap::table();
        // The old hand-written fold gave a CapsLock player 'Q' and 'F';
        // the registry keeps that by dropping shift over printable runes.
        $this->assertSame('quit', $keys->actionFor(new KeyMsg(KeyType::Char, 'Q', shift: true)));
        $this->assertSame('flag', $keys->actionFor(new KeyMsg(KeyType::Char, 'F')));
    }

    public function testUppercaseSaveAndLoadNeverArriveThroughTheMap(): void
    {
        // The whole reason 'S'/'L' stay literal gates in Game: chords are
        // canonicalised to lowercase, so the registry can never see them
        // as themselves. 's' has no verb at all (a slip cannot save);
        // 'L' FOLDS INTO 'right' — which is exactly why Game's load arm
        // sits above the movement dispatch (pinned in GameKeymapTest),
        // and why binding save/load through the map could never work.
        $keys = Keymap::table();
        $this->assertNull($keys->actionFor(new KeyMsg(KeyType::Char, 'S', shift: true)));
        $this->assertNull($keys->actionFor(new KeyMsg(KeyType::Char, 's')));
        $this->assertSame('right', $keys->actionFor(new KeyMsg(KeyType::Char, 'l')));
        $this->assertSame('right', $keys->actionFor(new KeyMsg(KeyType::Char, 'L', shift: true)));
    }

    public function testOverrideReplacesRatherThanAdds(): void
    {
        $keys = Keymap::table()->withOverride('reveal', 'x');
        $this->assertSame('reveal', $keys->actionFor(new KeyMsg(KeyType::Char, 'x')));
        $this->assertNull($keys->actionFor(new KeyMsg(KeyType::Space)));
        $this->assertNull($keys->actionFor(new KeyMsg(KeyType::Enter)));
        // Unnamed verbs ride through untouched.
        $this->assertSame('flag', $keys->actionFor(new KeyMsg(KeyType::Char, 'f')));
    }

    public function testLoadWithoutASlotBootsTheTable(): void
    {
        foreach ([null, '', '   '] as $slot) {
            $this->assertSame(Keymap::table()->map(), Keymap::load($slot)->map());
        }
        $absent = sys_get_temp_dir() . '/msw-keys-' . bin2hex(random_bytes(6)) . '/keys.json';
        $this->assertSame(Keymap::table()->map(), Keymap::load($absent)->map());
    }

    public function testLoadFoldsAValidOverrideFileOntoTheTable(): void
    {
        $file = self::slot();
        file_put_contents($file, json_encode(['flag' => ['g']]));
        $keys = Keymap::load($file);
        $this->assertSame('flag', $keys->actionFor(new KeyMsg(KeyType::Char, 'g')));
        $this->assertNull($keys->actionFor(new KeyMsg(KeyType::Char, 'f')));
        $this->assertSame('quit', $keys->actionFor(new KeyMsg(KeyType::Escape)));
    }

    public function testBlankFileIsNoOverrides(): void
    {
        $file = self::slot();
        file_put_contents($file, '   ');
        $this->assertSame(Keymap::table()->map(), Keymap::load($file)->map());
    }

    public function testDirectorySlotIsRefused(): void
    {
        $dir = sys_get_temp_dir() . '/msw-keys-' . bin2hex(random_bytes(6)) . '.d';
        mkdir($dir);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/regular file/');
        Keymap::load($dir);
    }

    public function testMalformedJsonIsRefused(): void
    {
        $file = self::slot();
        file_put_contents($file, '{"flag": [');
        try {
            Keymap::load($file);
            $this->fail('a half-written JSON slot must throw, not boot unbound');
        } catch (\RuntimeException $e) {
            // Every core refusal interpolates the path; that is the
            // locale-proof identity of the message.
            $this->assertStringContainsString($file, $e->getMessage());
        }
    }

    public function testUnknownActionIsRefusedAndNothingHalfLoads(): void
    {
        $file = self::slot();
        file_put_contents($file, json_encode(['qiut' => ['x'], 'flag' => ['g']]));
        try {
            Keymap::load($file);
            $this->fail('a misspelled action must throw, not bind nothing');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('qiut', $e->getMessage());
        }
        // The table Keymap hands out is static and must be unharmed.
        $this->assertSame('flag', Keymap::table()->actionFor(new KeyMsg(KeyType::Char, 'f')));
    }

    public function testBadChordIsRefused(): void
    {
        $file = self::slot();
        file_put_contents($file, json_encode(['up' => ['spce']]));
        try {
            Keymap::load($file);
            $this->fail('a misspelled key must throw at wiring time, not bind nothing');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($file, $e->getMessage());
        }
    }

    public function testLoadReturnsKeyBindingsForTheGameToConsume(): void
    {
        $this->assertInstanceOf(KeyBindings::class, Keymap::load(null));
    }

    private static function slot(): string
    {
        $dir = sys_get_temp_dir() . '/msw-keys-' . bin2hex(random_bytes(6));
        mkdir($dir);
        return $dir . '/keys.json';
    }
}
