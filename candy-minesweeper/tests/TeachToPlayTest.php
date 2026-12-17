<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Lang;
use SugarCraft\Minesweeper\Renderer;

/**
 * M13 teach-to-play pin (review R1 §7): the help footer must state the
 * winning rule — "a number counts nearby mines" — not just the key legend.
 * These pins prove the copy reaches the rendered output through the
 * production render path (Renderer::render), so deleting the
 * Lang::t('ui.help_rules') call site in Renderer::frame() goes red here.
 */
final class TeachToPlayTest extends TestCase
{
    private string $priorLocale = 'en';

    protected function setUp(): void
    {
        $this->priorLocale = T::locale();
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::setLocale($this->priorLocale);
    }

    public function testTheEnglishSourceCarriesTheRulesSentence(): void
    {
        $en = require __DIR__ . '/../lang/en.php';
        // The key must sit with its help_* siblings, before the key legend,
        // so the parity guard's order assertion pins the footer sequence too.
        $keys = array_keys($en);
        $rulesAt = array_search('ui.help_rules', $keys, true);
        $movesAt = array_search('ui.help_moves', $keys, true);
        $this->assertIsInt($rulesAt, 'ui.help_rules missing from en.php');
        $this->assertLessThan($movesAt, $rulesAt, 'rules must precede the key legend');
        $this->assertStringContainsString('number', $en['ui.help_rules']);
        $this->assertStringContainsString('mine', $en['ui.help_rules']);
    }

    public function testTheFreshBoardFrameCarriesTheRulesLine(): void
    {
        $frame = Renderer::render(Game::withDifficulty(Difficulty::Easy, static fn(int $max): int => 0));
        $rules = Lang::t('ui.help_rules');
        $this->assertNotSame('ui.help_rules', $rules, 'facade fell through to the raw key');
        $this->assertStringContainsString($rules, $frame);
    }

    public function testTheRulesLineLeadsTheKeyLegendInTheFooter(): void
    {
        $frame = Renderer::render(Game::withDifficulty(Difficulty::Easy, static fn(int $max): int => 0));
        $rulesPos = strpos($frame, Lang::t('ui.help_rules'));
        $movesPos = strpos($frame, Lang::t('ui.help_moves'));
        $this->assertNotFalse($rulesPos);
        $this->assertNotFalse($movesPos);
        $this->assertLessThan($movesPos, $rulesPos, 'a first-timer must read the rule before the keys');
    }

    public function testTheRulesLineIsTranslatedNotHardcoded(): void
    {
        T::setLocale('de');
        $frame = Renderer::render(Game::withDifficulty(Difficulty::Easy, static fn(int $max): int => 0));
        $de = require __DIR__ . '/../lang/de.php';
        $en = require __DIR__ . '/../lang/en.php';
        $this->assertStringContainsString($de['ui.help_rules'], $frame);
        $this->assertStringNotContainsString($en['ui.help_rules'], $frame);
    }
    /**
     * candy-minesweeper-STEP-25: the custom-form hint teaches the real
     * navigator. "enter for next" double-tasked Enter (advance AND start)
     * and read as a verb, so fresh users kept pressing it; Tab is the
     * first-class field navigator (Game::onForm advances on KeyType::Tab).
     * Every locale's form_hint must name Tab exactly once, and none may
     * fall back to the lowercase "· esc " token the old values carried.
     */
    public function testEveryLocaleFormHintNamesTabOnceAndEscProperly(): void
    {
        foreach (glob(__DIR__ . '/../lang/*.php') ?: [] as $file) {
            $locale = basename($file, '.php');
            $values = require $file;
            $hint = $values['ui.form_hint'];
            $this->assertSame(
                1,
                substr_count($hint, 'Tab'),
                "$locale: form_hint must name the Tab navigator exactly once"
            );
            $this->assertStringNotContainsString(
                '· esc ',
                $hint,
                "$locale: form_hint must carry the capitalised Esc key token"
            );
        }
    }

    /**
     * One gesture per token in the English source of truth: Enter appears
     * once (the start chord at the mines field), never as a lowercase verb.
     */
    public function testTheEnglishFormHintGivesEachKeyOneGesture(): void
    {
        $en = require __DIR__ . '/../lang/en.php';
        $hint = $en['ui.form_hint'];
        $this->assertSame(1, substr_count($hint, 'Enter'), 'Enter must teach only the start gesture');
        $this->assertSame(1, substr_count($hint, 'Esc'));
        $this->assertSame(0, substr_count($hint, 'enter'), 'no lowercase verb-token collision');
    }
}
