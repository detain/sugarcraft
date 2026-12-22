<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Runs\RunEntry;
use SugarCraft\Code\Tui\Runs\RunListPane;
use SugarCraft\Code\Tui\Runs\RunListSource;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

final class RunListPaneTest extends TestCase
{
    public function testAWideListShowsStateNameTaskAndFigures(): void
    {
        $this->assertSame([
            '┌' . str_repeat('─', 98) . '┐',
            '│ ▸ ⠋ explore     map the login flow · starting…                                   0:42 · 4.1K tok │',
            '│     ⠋ reviewer  check it · starting…                                                        0:42 │',
            '│   ⠋ workflow    release · stage 2/4                                                         0:42 │',
            '│   ✗ coder       port it · failed: out of tokens                                             0:00 │',
            '│ ↑↓ move · enter open · Ctrl+X c stop · Ctrl+X x dismiss · esc main chat                          │',
            '└' . str_repeat('─', 98) . '┘',
        ], self::painted(self::four(), 0, 100, 8));
    }

    public function testANarrowListDropsTheFiguresThenTheDetail(): void
    {
        $sixty = implode("\n", self::painted(self::four(), 0, 60, 8));
        $this->assertStringContainsString('▸ ⠋ explore     map the login flow · starting…', $sixty);
        $this->assertStringNotContainsString('0:42', $sixty);

        $forty = implode("\n", self::painted(self::four(), 2, 40, 8));
        $this->assertStringContainsString('▸ ⠋ workflow', $forty);
        $this->assertStringNotContainsString('release', $forty);
        $this->assertStringNotContainsString('map the login', $forty);
    }

    public function testANarrowListStillSaysHowToStopARun(): void
    {
        foreach (['en' => 'stop', 'de' => 'stoppen', 'fr' => 'arrêter', 'ja' => '停止', 'ru' => 'стоп'] as $locale => $word) {
            T::setLocale($locale);
            try {
                foreach ([24, 40, 60, 80, 100] as $width) {
                    $this->assertStringContainsString("Ctrl+X c {$word}", implode("\n", self::painted(self::four(), 0, $width, 8)), "{$locale} at {$width}");
                }
            } finally {
                T::setLocale('en');
            }
        }
    }

    public function testNoLineIsWiderThanTheBoxAtAnyWidth(): void
    {
        foreach ([1, 4, 5, 8, 12, 20, 44, 45, 69, 70, 80, 200] as $width) {
            foreach (self::painted(self::four(), 1, $width, 8) as $line) {
                $this->assertLessThanOrEqual($width, Width::string($line), "width {$width}: {$line}");
            }
        }
    }

    public function testFewLinesKeepRowsAndGiveUpTheKeys(): void
    {
        $lines = self::painted(self::runs(40), 20, 80, 3);

        $this->assertCount(5, $lines);
        $this->assertStringContainsString('↑ 20 more', $lines[1]);
        $this->assertStringContainsString('▸ ⠋ agent-21', $lines[2]);
        $this->assertStringContainsString('↓ 19 more', $lines[3]);
        $this->assertStringContainsString('esc main chat', implode('', self::painted(self::runs(2), 0, 80, 3)));
    }

    /** Only the rows on screen are laid out: a name is made safe once for each, however many runs there are. */
    public function testALongListCostsWhatItsVisibleRowsCost(): void
    {
        $entries = self::runs(500);
        $lines = self::painted($entries, 250, 120, 20, true);

        $this->assertCount(RunListPane::MAX_ROWS + 3, $lines, 'the rows, the keys and the border');
        $box = RunListPane::render($entries, 250, 120, 20, Theme::dark(), 0, 1042.0, true);
        $this->assertSame(RunListPane::MAX_ROWS - 2, preg_match_all('/run:r\d+/', $box, $ids) / 2, 'a zone for each row shown, and none for the others');
        $this->assertContains('run:r251', $ids[0]);
    }

    public function testANameCannotForgeAZone(): void
    {
        $live = AgentLiveRegistry::new(static fn (): float => 1000.0);
        $live->apply(self::frame('r1', "ev\u{E000}il", 'x'));
        $box = RunListPane::render(RunListSource::entries($live, [], null), 0, 80, 8, Theme::dark(), 0, 1000.0, true);

        $this->assertStringContainsString('evil', $box);
        $this->assertSame(2, substr_count($box, "\u{E000}"));
        $this->assertSame(0, substr_count(RunListPane::render(RunListSource::entries($live, [], null), 0, 80, 8, Theme::dark(), 0, 1000.0), "\u{E000}"));
    }

    /**
     * @param list<RunEntry> $entries
     *
     * @return list<string>
     */
    private static function painted(array $entries, int $selected, int $width, int $lines): array
    {
        $box = RunListPane::render($entries, $selected, $width, $lines, Theme::dark(), 0, 1042.0);

        return $box === '' ? [] : explode("\n", Ansi::strip($box));
    }

    /** @return list<RunEntry> */
    private static function four(): array
    {
        $live = AgentLiveRegistry::new(static fn (): float => 1000.0);
        $live->apply(self::frame('r1', 'explore', 'map the login flow', ['startedAt' => 1000.0, 'tokensIn' => 4000, 'tokensOut' => 100]));
        $live->apply(self::frame('wf', 'workflow', 'release · stage 2/4', ['startedAt' => 1000.0], workflow: 'plan-1'));
        $live->apply(self::frame('r3', 'coder', 'port it'));
        $live->apply(self::frame('r2', 'reviewer', 'check it', parent: 'r1'));
        $live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, 'r3', 'coder', '', 2, '', outcome: SubAgentActivity::OUTCOME_FAILED, error: 'out of tokens'));

        return RunListSource::entries($live, [], null);
    }

    /** @return list<RunEntry> */
    private static function runs(int $count): array
    {
        $live = AgentLiveRegistry::new(static fn (): float => 1000.0);
        for ($i = 1; $i <= $count; $i++) {
            $live->apply(self::frame("r{$i}", "agent-{$i}", "task {$i}"));
        }

        return RunListSource::entries($live, [], null);
    }

    /** @param array<string, int|float> $stats */
    private static function frame(string $id, string $name, string $task, array $stats = [], ?string $parent = null, ?string $workflow = null): SubAgentActivity
    {
        return new SubAgentActivity(
            SubAgentActivity::OP_STARTED, $id, $name, $task, 1, '',
            parentCallId: 'call_1', parentAgentId: $parent, description: $task, stats: $stats, workflowRunId: $workflow,
        );
    }
}
