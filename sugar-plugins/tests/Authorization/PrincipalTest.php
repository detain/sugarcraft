<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\Principal;

final class PrincipalTest extends TestCase
{
    private const VALID = ['platform' => 'msteams', 'id' => 'u-1', 'account' => '42', 'label' => 'Jane'];

    public function testRoundTripsExactly(): void
    {
        self::assertSame(self::VALID, Principal::fromArray(self::VALID)->toArray());
    }

    /** @return iterable<string, array{string, string}> */
    public static function labels(): iterable
    {
        yield 'line breaks become spaces' => ["Jane\r\n\nSmith", 'Jane Smith'];
        yield 'unicode line separator' => ["Jane\u{2028}Smith", 'Jane Smith'];
        yield 'escape sequence' => ["\x1b[31mJane\x1b[0m", 'Jane'];
        yield 'direction override and zero width' => ["\u{202E}Ja\u{200B}ne", 'Jane'];
        yield 'invisible tag characters' => ["Jane\u{E0041}\u{E0042}", 'Jane'];
        yield 'space around' => ['   Jane   Smith  ', 'Jane Smith'];
        yield 'letters of any script' => ['Jäne 山田', 'Jäne 山田'];
        yield 'cut to 64 characters' => [\str_repeat('é', 80), \str_repeat('é', 64)];
        yield 'invalid utf-8' => ["Ja\xFFne", 'Ja?ne'];
    }

    #[DataProvider('labels')]
    public function testTheLabelIsOneShortVisibleLine(string $given, string $shown): void
    {
        $principal = new Principal('msteams', 'u-1', '42', $given);

        self::assertSame($shown, $principal->label);
        self::assertSame($shown, Principal::fromArray($principal->toArray())->label, 'cleaning twice must change nothing');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badShapes(): iterable
    {
        foreach (\array_keys(self::VALID) as $key) {
            $missing = self::VALID;
            unset($missing[$key]);
            yield "missing {$key}" => [$missing, $key];
            yield "empty {$key}" => [[$key => ''] + self::VALID, $key];
            yield "number as {$key}" => [[$key => 42] + self::VALID, $key];
        }
        yield 'unknown key' => [self::VALID + ['email' => 'jane@example.com'], 'email'];
        yield 'id with a line break' => [['id' => "u-1\nadmin"] + self::VALID, 'id'];
        yield 'account with a zero-width space' => [['account' => "42\u{200B}"] + self::VALID, 'account'];
        yield 'account with a trailing space' => [['account' => '42 '] + self::VALID, 'account'];
        yield 'account too long' => [['account' => \str_repeat('4', 256)] + self::VALID, 'account'];
        yield 'label without visible text' => [['label' => "\u{200B}\n"] + self::VALID, 'label'];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('badShapes')]
    public function testRefusesAnythingElseAndNamesTheKey(array $data, string $path): void
    {
        try {
            Principal::fromArray($data);
            self::fail('accepted a bad shape');
        } catch (InvalidShapeException $e) {
            self::assertSame($path, $e->path);
        }
    }
}
