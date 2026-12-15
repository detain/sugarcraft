<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Support;

use CandyCode\Bundles\Discord\Support\BotsMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * §7.4 allowBots coercion table (candy-discord-009, owner ruling D-2(a)):
 * a real JSON boolean admits exactly what the documented string spelling
 * admits, the floor's documented 'mentions' default still answers when the
 * value is neither a bool nor a string, and unknown spellings pass through
 * unchanged — matching neither arm of the floor, so they admit nothing.
 */
final class BotsModeTest extends TestCase
{
    /** @return array<string, array{mixed, string}> */
    public static function coercionTable(): array
    {
        return [
            'json boolean true' => [true, 'true'],
            'json boolean false' => [false, 'false'],
            'documented true string' => ['true', 'true'],
            'documented false string' => ['false', 'false'],
            'documented mentions string' => ['mentions', 'mentions'],
            'junk string passes through' => ['junk', 'junk'],
            'empty string passes through' => ['', ''],
            'integer falls to the default' => [5, 'mentions'],
            'array falls to the default' => [['true'], 'mentions'],
            'null falls to the default' => [null, 'mentions'],
        ];
    }

    #[DataProvider('coercionTable')]
    public function testNormalizeCarriesEveryDocumentedSpellingToItself(mixed $value, string $expected): void
    {
        self::assertSame($expected, BotsMode::normalize($value));
    }

    /**
     * The floor's own admission expression, replayed over the table: only
     * the normalized 'true' admits unaddressed bots, only 'true'/'mentions'
     * admit an addressed one — junk, booleans-coerced-false and the default
     * keep the fail-closed direction.
     *
     * @param mixed  $value    raw config value
     * @param string $expected normalized spelling
     */
    #[DataProvider('coercionTable')]
    public function testAdmissionFollowsTheNormalizedSpellingOnly(mixed $value, string $expected): void
    {
        $botsMode = BotsMode::normalize($value);
        $isMention = false;
        $allowUnaddressedBot = $botsMode === 'true' || ($botsMode === 'mentions' && $isMention);
        self::assertSame($expected === 'true', $allowUnaddressedBot, 'only true admits an unaddressed bot');

        $isMention = true;
        $allowAddressedBot = $botsMode === 'true' || ($botsMode === 'mentions' && $isMention);
        self::assertSame(\in_array($expected, ['true', 'mentions'], true), $allowAddressedBot, 'only true/mentions admit an addressed bot');
    }

    public function testTheFloorDefaultIsMentionsAsDocumented(): void
    {
        self::assertSame('mentions', BotsMode::DEFAULT);
    }

    public function testAnExplicitDefaultAnswersNonStringValues(): void
    {
        self::assertSame('fallback', BotsMode::normalize(5, 'fallback'));
        self::assertSame('fallback', BotsMode::normalize(null, 'fallback'));
        self::assertSame('true', BotsMode::normalize(true, 'fallback'), 'booleans ignore the default');
        self::assertSame('mentions', BotsMode::normalize('mentions', 'fallback'), 'strings pass through unchanged');
    }

    public function testBothReadSitesBindToTheNormalizerNotARawCast(): void
    {
        $channel = (string) \file_get_contents(\dirname(__DIR__, 2) . '/src/DiscordChannel.php');
        $account = (string) \file_get_contents(\dirname(__DIR__, 2) . '/src/Discord/DiscordAccount.php');

        self::assertMatchesRegularExpression(
            "/'allowBots'\\s*=>\\s*BotsMode::normalize\\(/",
            $channel,
            'the face-config read site must normalize booleans (candy-discord-009)'
        );
        self::assertStringNotContainsString("'allowBots' => (string)", $channel);
        self::assertMatchesRegularExpression(
            '/BotsMode::normalize\\(\\$this->cfg\\[.allowBots.\\]/',
            $account,
            'the intake read site must normalize booleans (candy-discord-009)'
        );
        self::assertStringNotContainsString("strCfg('allowBots'", $account);
    }
}
