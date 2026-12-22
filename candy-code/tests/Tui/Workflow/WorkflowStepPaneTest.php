<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Workflow;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Support\WorkflowRunOnDisk;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\DisplayPath;
use SugarCraft\Code\Tui\Workflow\WorkflowStepPane;
use SugarCraft\Code\Tui\Workflow\WorkflowViewState;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

final class WorkflowStepPaneTest extends TestCase
{
    private WorkflowRunOnDisk $run;

    protected function setUp(): void
    {
        $this->run = new WorkflowRunOnDisk();
        $this->run->start('step-1', 'plan', says: 'Planned.');
        $this->run->settle('step-1', 'plan');
        $this->run->start('step-2', 'build', 'login', 'Building.');
        $this->run->settle('step-2', 'build', 'failed', 'login', "the tests\nfail");
        $this->run->start('step-3', 'build', 'logout', 'Building.');
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testATallPaneListsTheSteps(): void
    {
        $lines = $this->painted(100, 40);

        self::assertCount(4, $lines);
        self::assertMatchesRegularExpression('/^  ✓ plan            coder · opus {40,}0:0\d · 12K tok$/u', $lines[0]);
        self::assertMatchesRegularExpression('/^  ✗ build · login   the tests fail {38,}0:0\d · 12K tok$/u', $lines[1]);
        self::assertMatchesRegularExpression('/^▸ ⠋ build · logout  coder · opus {40,}0:0\d$/u', $lines[2]);
        self::assertStringStartsWith('── step 3 of 3 · following the run ──', $lines[3]);
        self::assertSame([100, 100], [Width::of($lines[0]), Width::of($lines[3])]);
    }

    /** A failure the run went on without is said to be one, in words, on the row and on the single line. */
    public function testAStepTheRunWentOnWithoutSaysSo(): void
    {
        $this->run->journal->stage('build', 'failed', 1, 'the tests fail', optional: true);

        self::assertMatchesRegularExpression('/^  ✗ build · login · optional   the tests fail /u', $this->painted(100, 40)[1]);
        self::assertStringNotContainsString('optional', $this->painted(100, 40)[0]);
    }

    public function testAMiddlingPaneHasAFewLinesAndAShortOneASingleLine(): void
    {
        for ($i = 4; $i <= 40; $i++) {
            $this->run->start("step-{$i}", 'check', "item {$i}");
        }

        self::assertCount(WorkflowStepPane::MAX_LINES + 1, $this->painted(80, 60));
        self::assertCount(8, $this->painted(80, 21));
        self::assertCount(5, $this->painted(80, WorkflowStepPane::LISTED));
        self::assertSame(['step 40 of 40 · check · item 40 · coder · opus'], $this->painted(80, WorkflowStepPane::LISTED - 1));
        self::assertSame(['step 40 of 40 · check · item 40 · coder · opus'], $this->painted(80, 60, small: true));
    }

    public function testANarrowPaneDropsTheFiguresAndThenTheAgent(): void
    {
        self::assertSame('▸ ⠋ build · logout  coder · opus', $this->painted(60, 40)[2]);
        self::assertSame('▸ ⠋ build · logout', $this->painted(40, 40)[2]);
        foreach ([1, 2, 5, 6, 12, 30, 44, 45, 69, 70, 71, 200] as $width) {
            foreach ([...$this->painted($width, 40), ...$this->painted($width, 6)] as $line) {
                self::assertLessThanOrEqual($width, Width::of($line), "{$width}: {$line}");
            }
        }
    }

    public function testAStepWithoutALabelGoesByItsName(): void
    {
        self::assertSame('coder', WorkflowStepPane::label(new \SugarCraft\Code\Workflows\WorkflowStep('step-9', 'agent-9', new \SugarCraft\Code\Workflows\StepLabel(), name: 'coder')));
        self::assertSame(
            'build · login · round 2 · try 3',
            WorkflowStepPane::label(new \SugarCraft\Code\Workflows\WorkflowStep('step-9', 'agent-9', new \SugarCraft\Code\Workflows\StepLabel('build', 'login', round: 2), attempt: 3)),
        );
    }

    public function testEveryRowIsAZoneOfItsStep(): void
    {
        $lines = $this->render(80, 40, zones: true);

        foreach (['step-1', 'step-2', 'step-3'] as $row => $id) {
            self::assertStringContainsString(WorkflowStepPane::ZONE_PREFIX . $id, $lines[$row]);
        }
        self::assertStringNotContainsString(WorkflowStepPane::ZONE_PREFIX, implode('', $this->render(80, 40)));
    }

    /** @return list<string> */
    private function painted(int $width, int $rows, bool $small = false): array
    {
        return array_map(Ansi::strip(...), $this->render($width, $rows, $small));
    }

    /** @return list<string> */
    private function render(int $width, int $rows, bool $small = false, bool $zones = false): array
    {
        return WorkflowStepPane::render(WorkflowViewState::open($this->run->journal->path(), DisplayPath::new('/repo')), $width, $rows, $small, Theme::dark(), 0, microtime(true), $zones);
    }
}
