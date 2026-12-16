<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Toast\{AlertTypeDefinition, AlertTypeRegistry, Position, SymbolSet, Toast, ToastType};

/**
 * TST-CUSTTYPE seam leg: bubbleup's RegisterNewAlertType as an immutable
 * registry value. (The old built-in-spellings-only coverage lives in
 * ToastTypeSpellingTest — this file exercises the registry.)
 */
final class ToastCustomTypeRegistryTest extends TestCase
{
    private function registry(): AlertTypeRegistry
    {
        return AlertTypeRegistry::new()->with(
            AlertTypeDefinition::new('deploy', '🚀', Color::hex('#a855f7'), ToastType::Success)
        );
    }

    private function toast(): Toast
    {
        return Toast::new(40)->withPosition(Position::TopLeft)->withTypeRegistry($this->registry());
    }

    public function testRegisteredStringTypePaintsItsPrefixAndColour(): void
    {
        $out = $this->toast()->alert('deploy', 'v2.4 is live')->view('', 50, 6);
        $this->assertStringContainsString('🚀', $out);
        $this->assertStringContainsString("38;2;168;85;247m🚀", $out);
        $this->assertStringNotContainsString('✔', $out, 'the base type glyph does not leak');
    }

    public function testLookupIsCaseInsensitiveAndRegistryResolvesBeforeBuiltIns(): void
    {
        $reg = $this->registry()->with(AlertTypeDefinition::new('error', '!!'));
        $out = Toast::new(40)->withTypeRegistry($reg)->alert('ERROR', 'boom')->view('', 50, 6);
        $this->assertStringContainsString('!!', Ansi::strip($out));
        $this->assertStringNotContainsString('✖', $out);
        $this->assertNotNull($this->registry()->resolve('DEPLOY'));
    }

    public function testBuiltInsStillResolveAndUnknownStillThrowsNamingKnownKeys(): void
    {
        $toast = $this->toast();
        $this->assertCount(1, $toast->alert('info', 'x')->activeAlerts());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown toast type: nope (known: error, warning, info, success, deploy');
        $toast->alert('nope', 'x');
    }

    public function testWithoutARegistryACustomKeyStillThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Toast::new()->alert('deploy', 'x');
    }

    public function testAlertCarriesDefinitionAndBaseSeverity(): void
    {
        $alert = $this->toast()->alert('deploy', 'x')->activeAlerts()[0];
        $this->assertSame(ToastType::Success, $alert->type);
        $this->assertSame('deploy', $alert->definition?->key);
        $kept = $alert->withProgress(0.5);
        $this->assertSame($alert->definition, $kept->definition, 'mutate() carries the definition');
    }

    public function testAsciiSetAndAccessibleTextUseTheBaseUnlessOverridden(): void
    {
        $out = Ansi::strip(
            $this->toast()->withSymbolSet(SymbolSet::Ascii)->withAccessibleText()->alert('deploy', 'ok')->view('', 50, 6)
        );
        $this->assertStringContainsString('[S] Success ok', $out);

        $reg = AlertTypeRegistry::new()->with(
            AlertTypeDefinition::new('deploy', '🚀', null, ToastType::Success, 'Shipped', '[D]')
        );
        $out = Ansi::strip(
            Toast::new(40)->withTypeRegistry($reg)->withSymbolSet(SymbolSet::Ascii)->withAccessibleText()
                ->alert('deploy', 'ok')->view('', 50, 6)
        );
        $this->assertStringContainsString('[D] Shipped ok', $out);
    }

    public function testProgressToastResolvesCustomTypesToo(): void
    {
        $out = $this->toast()->progressToast('deploy', 'ship', 0.5)->view('', 50, 6);
        $this->assertStringContainsString('🚀', $out);
    }

    public function testRegistryIsImmutable(): void
    {
        $empty = AlertTypeRegistry::new();
        $with = $empty->with(AlertTypeDefinition::new('a', 'A'));
        $this->assertSame([], $empty->keys());
        $this->assertSame(['a'], $with->keys());
        $this->assertSame('B', $with->with(AlertTypeDefinition::new('a', 'B'))->resolve('a')?->prefix);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badDefinitions')]
    public function testMalformedDefinitionsAreRefused(string $key, string $prefix): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AlertTypeDefinition::new($key, $prefix);
    }

    /** @return array<string, array{string,string}> */
    public static function badDefinitions(): array
    {
        return [
            'upper key' => ['Deploy', 'x'],
            'empty key' => ['', 'x'],
            'spaced key' => ['a b', 'x'],
            'empty prefix' => ['ok', ''],
            'escape in prefix' => ['ok', "\x1b[31m"],
            'newline in prefix' => ['ok', "a\nb"],
            'osc-ish C1' => ['ok', "\u{9b}31m"],
            'too wide' => ['ok', '123456789'],
        ];
    }

    public function testAsciiPrefixMustBePrintableAscii(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AlertTypeDefinition::new('ok', 'x', asciiPrefix: '🚀');
    }

    /**
     * sugar-toast-011: the `/u` control/PUA class sees NOTHING on a
     * malformed-UTF-8 subject (preg_match returns false, not 0), so before
     * the mb_check_encoding first-clause a truncated multi-byte sequence —
     * e.g. the first three bytes of '🚀' — sailed through the gate with raw
     * bytes intact. Contrast Action::normaliseLabel (src/Action.php), which
     * keeps a deliberate byte-fallback arm for that false outcome; this door
     * refuses whole instead. Mutation: dropping the encoding clause reddens
     * exactly this test — every case below is a well-formed string the old
     * gate already handled.
     */
    public function testMalformedUtf8IsRefusedAtTheDoor(): void
    {
        $truncated = "\xf0\x9f\x9a"; // '🚀' minus its final continuation byte
        $this->assertFalse(\mb_check_encoding($truncated, 'UTF-8'), 'the witness is malformed UTF-8');
        $this->assertFalse(
            \preg_match('/[\x00-\x1f\x7f\x{80}-\x{9f}\x{e000}-\x{f8ff}]/u', $truncated),
            'the /u gate alone cannot see it: preg_match returns false on the malformed subject'
        );

        $builds = [
            'prefix' => static fn (string $v): AlertTypeDefinition => AlertTypeDefinition::new('ok', $v),
            'label' => static fn (string $v): AlertTypeDefinition => AlertTypeDefinition::new('ok', 'x', label: $v),
            'asciiPrefix' => static fn (string $v): AlertTypeDefinition => AlertTypeDefinition::new('ok', 'x', asciiPrefix: $v),
        ];
        foreach ($builds as $field => $build) {
            try {
                $build($truncated);
                $this->fail("AlertTypeDefinition accepted malformed UTF-8 in {$field}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(
                    "AlertTypeDefinition {$field} must be non-empty text with no control or private-use characters",
                    $e->getMessage(),
                    'the existing throw wording is kept for the encoding refusal'
                );
            }
        }

        // Well-formed C1 still dies (the /u class keeps its original duty)…
        try {
            AlertTypeDefinition::new('ok', "\u{9b}31m"); // U+009B in valid UTF-8
            $this->fail('a well-formed C1 prefix must still be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('no control or private-use characters', $e->getMessage());
        }

        // …and a clean value still registers.
        $def = AlertTypeDefinition::new('clean', '🚀', label: 'Deploy', asciiPrefix: '[D]');
        $this->assertSame('🚀', $def->prefix);
        $this->assertSame('Deploy', $def->label);
        $this->assertSame('[D]', $def->asciiPrefix);
    }
}
