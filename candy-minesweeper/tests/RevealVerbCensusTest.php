<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One verb per action: the footer's rules, keyboard and mouse lines must all
 * say "reveal" in the locale's own word, so a player never wonders whether
 * "open" and "reveal" are two different moves. A locale drifting back to the
 * old split verb fails here. And one verb is not enough: the middle-click
 * leg must say reveal AROUND, never the bare single-reveal verb again
 * (candy-minesweeper-017 — de shipped "aufdecken" for both moves and this
 * file's stem census passed right over the collision).
 */
final class RevealVerbCensusTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> locale => [code, reveal stem, retired stem or ''] */
    public static function verbs(): array
    {
        return [
            'ar' => ['ar', 'كشف', 'فتح'],
            'cs' => ['cs', 'odkr', ''],
            'de' => ['de', 'deck', 'öffne'],
            'en' => ['en', 'reveal', 'open'],
            'es' => ['es', 'revel', 'abr'],
            'fr' => ['fr', 'révél', 'ouvr'],
            'it' => ['it', 'rivela', 'apri'],
            'ja' => ['ja', '開', ''],
            'ko' => ['ko', '열', ''],
            'nl' => ['nl', 'onthul', 'open'],
            'pl' => ['pl', 'odkryj', 'otwórz'],
            'pt' => ['pt', 'revel', 'abr'],
            'pt-br' => ['pt-br', 'revel', 'abr'],
            'ru' => ['ru', 'откр', ''],
            'tr' => ['tr', 'aç', ''],
            'zh-cn' => ['zh-cn', '翻开', '打开'],
        ];
    }

    #[DataProvider('verbs')]
    public function testHelpLinesShareOneRevealVerb(string $code, string $stem, string $retired): void
    {
        $t = require __DIR__ . "/../lang/$code.php";
        $line = $t['ui.help_rules'] . ' | ' . $t['ui.help_moves'] . ' | ' . $t['ui.help_board'];
        $this->assertGreaterThanOrEqual(3, mb_substr_count(mb_strtolower($line), $stem), "$code: reveal verb missing from a help line");
        foreach (['ui.help_rules', 'ui.help_moves', 'ui.help_board'] as $k) {
            $this->assertStringContainsString($stem, mb_strtolower($t[$k]), "$code: $k");
            if ($retired !== '') {
                $this->assertStringNotContainsString($retired, mb_strtolower($t[$k]), "$code: $k kept the retired verb");
            }
        }
    }

    /**
     * The middle-click leg's around-qualifier, per locale (candy-minesweeper-017).
     * The stem census above cannot see the reveal-vs-reveal-around collision:
     * de's board line once read plain `aufdecken` for BOTH the left-click and
     * the middle-click leg and passed every stem assertion with flying colors,
     * because the verb was right and only the QUALIFIER was missing. Each
     * value here is the around-word that locale's board line carries at tip
     * (de's is S03's `ringsum` — `Umgebung aufdecken` measured 90 cells and
     * FooterWidthGuard's 80-cell budget refuses it; the bare around-adverb is
     * the shape ru/es/it/nl/cs already ship verified-qualifying).
     *
     * @return array<string, array{0: string, 1: string}> locale => [code, around stem]
     */
    public static function aroundQualifiers(): array
    {
        return [
            'ar' => ['ar', 'المحيط'],
            'cs' => ['cs', 'okolí'],
            'de' => ['de', 'ringsum'],
            'en' => ['en', 'around'],
            'es' => ['es', 'alrededor'],
            'fr' => ['fr', 'autour'],
            'it' => ['it', 'intorno'],
            'ja' => ['ja', '周囲'],
            'ko' => ['ko', '주변'],
            'nl' => ['nl', 'rondom'],
            'pl' => ['pl', 'okolice'],
            'pt' => ['pt', 'redor'],
            'pt-br' => ['pt-br', 'redor'],
            'ru' => ['ru', 'вокруг'],
            'tr' => ['tr', 'çevre'],
            'zh-cn' => ['zh-cn', '周围'],
        ];
    }

    #[DataProvider('aroundQualifiers')]
    public function testMiddleClickLegKeepsItsAroundQualifier(string $code, string $qualifier): void
    {
        $t = require __DIR__ . "/../lang/$code.php";
        $board = mb_strtolower($t['ui.help_board']);
        $this->assertStringContainsString($qualifier, $board, "$code: the middle-click leg lost its around-qualifier and collides with the single reveal again");
    }

    public function testEveryLocaleIsCovered(): void
    {
        $files = array_map(static fn ($p) => basename($p, '.php'), glob(__DIR__ . '/../lang/*.php') ?: []);
        sort($files);
        $keys = array_keys(self::verbs());
        sort($keys);
        $this->assertSame($files, $keys);
    }
}
