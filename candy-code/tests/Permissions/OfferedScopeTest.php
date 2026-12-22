<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\OfferedScope;

/**
 * A scope written in place of the one `always` offers: what may take its place
 * when it comes over the wire, and why not.
 */
final class OfferedScopeTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> command, scope, whether it may be granted */
    public static function scopes(): array
    {
        return [
            'the offer' => ['git push origin main', 'git push *', true],
            'the offer as a whole rule' => ['git push origin main', 'Bash(git push *)', true],
            'the command itself' => ['git push origin main', 'git push origin main', true],
            'fewer arguments free' => ['git push origin main', 'git push origin *', true],
            'the offer without arguments' => ['git push', 'git push', true],
            'a quoted semicolon in a plain command' => ['git commit -m "a; b"', 'git commit -m "a; b"', true],
            'one part of two narrowed' => ['git log -3 | head -5', 'git log -3, head *', true],
            'both parts as one line' => ['git log -3 | head -5', 'git log * | head -5', true],

            'the program' => ['git push origin main', 'git *', false],
            'everything' => ['git push origin main', '*', false],
            'a wildcard glued to the command' => ['git push origin main', 'git push*', false],
            'a letter left open' => ['git push origin main', 'git pus? *', false],
            'letters to choose from' => ['git push origin main', 'git [pr]u* *', false],
            'another command besides' => ['git push origin main', 'git push *, git push origin *, git pus*', false],
            'a quoted redirection beside a wildcard' => ['git push ">" x', 'git push ">" *', false],
            'a part made wider' => ['git log -3 | head -5', 'git *, head *', false],
            'a line of one part made wider' => ['git log -3 | head -5', 'git log * | hea*', false],
        ];
    }

    /** @dataProvider scopes */
    public function testAScopeMayOnlyNarrowTheOffer(string $command, string $scope, bool $granted): void
    {
        $offer = OfferedScope::of('Bash', ['command' => $command], null);
        $refusal = $offer->refusal($scope);

        self::assertSame($granted, $refusal === null, $refusal ?? 'granted');
        if (!$granted) {
            self::assertStringStartsWith('That allows more than was offered (Bash(git ', $refusal);
            self::assertNull($offer->refusal($scope, mayWiden: true), 'whoever sits at the machine may');
        }
    }

    public function testAScopeThatIsNoneOrMissesTheCallSaysSo(): void
    {
        $offer = OfferedScope::of('Bash', ['command' => 'git push origin main'], null);

        self::assertStringStartsWith('Not a pattern', (string) $offer->refusal(' '));
        self::assertStringStartsWith('That pattern does not cover this call', (string) $offer->refusal('git push origin dev'));
        self::assertStringStartsWith('That pattern does not cover this call', (string) $offer->refusal('Edit(a.txt)'));
    }

    /** An exact call, a file, a host and a whole tool have nothing narrower than themselves. */
    public function testOnlyAnOfferWithAWildcardCanBeNarrowed(): void
    {
        self::assertSame('git push *', OfferedScope::of('Bash', ['command' => 'git push origin main'], null)->narrowable());
        self::assertSame('git log *, head *', OfferedScope::of('Bash', ['command' => 'git log -3 | head -5'], null)->narrowable());
        foreach ([['Bash', ['command' => 'rm -rf build']], ['Edit', ['file_path' => 'a*.txt']], ['WebFetch', ['url' => 'https://example.com/a']], ['Task', ['prompt' => 'x']]] as [$tool, $arguments]) {
            self::assertNull(OfferedScope::of($tool, $arguments, null)->narrowable(), $tool);
        }

        $exact = OfferedScope::of('Bash', ['command' => 'rm -rf build'], null);
        self::assertTrue($exact->isOffer('rm  -rf build'));
        self::assertNull($exact->refusal('rm -rf build'));
        self::assertNotNull($exact->refusal('rm -rf *'));
        self::assertNotNull(OfferedScope::of('Edit', ['file_path' => 'src/a.txt'], null)->refusal('src/*'));
    }
}
