<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Forms\Field\Color;
use SugarCraft\Forms\Field\Confirm;
use SugarCraft\Forms\Field\Date;
use SugarCraft\Forms\Field\FilePicker;
use SugarCraft\Forms\Field\Note;
use SugarCraft\Forms\Form;

/**
 * sugar-forms-017 (sf-S09): the documented exemptions escaped the form's
 * clip entirely — Date's fixed grid and a FilePicker row carrying a whole
 * filesystem path overshot the declared width budget, soft-wrapping the
 * terminal and desyncing height/mouse zones. The form's clipToWidth is now
 * a HARD SAFETY CEILING on every emitted block: exempt fields keep their
 * natural composition (no width knob is threaded into them), but no line
 * leaves view() wider than the budget. The clip is cell-safe for these
 * widgets because Width::truncateAnsi is SGR-aware — the same pipeline the
 * width-aware set and the form chrome were already on.
 */
final class FormClipCeilingTest extends TestCase
{
    private const WIDE = '标题非常长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长长'; // >80 cells of wide text

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf09-' . uniqid('', true);
        mkdir($this->root);
        file_put_contents($this->root . '/alpha.txt', 'x');
        file_put_contents($this->root . '/beta.txt', 'y');
    }

    protected function tearDown(): void
    {
        foreach ([$this->root . '/alpha.txt', $this->root . '/beta.txt', $this->root] as $junk) {
            (is_dir($junk) ? @rmdir($junk) : @unlink($junk));
        }
    }

    /** @return list<int> */
    private function lineCells(string $view): array
    {
        return array_map(
            static fn (string $line): int => Width::of(Ansi::strip($line)),
            explode("\n", $view),
        );
    }

    /** @param list<int> $cells */
    private function assertWithinBudget(array $cells, int $budget, string $who = 'form'): void
    {
        foreach ($cells as $i => $width) {
            $this->assertLessThanOrEqual(
                $budget,
                $width,
                "$who line $i overshoots the $budget-cell ceiling",
            );
        }
    }

    public function testDateGridAndFilePickerPathFitAn80ColForm(): void
    {
        // The seat pin: a Date grid + FilePicker row with a 500-char path
        // inside an 80-col form emit ZERO lines > budget.
        $notes  = [];
        $picker = FilePicker::new('file', $this->root)
            ->hydrateValue(str_repeat('p', 500), $notes);
        $this->assertSame(str_repeat('p', 500), $picker->picker->selected(), 'fixture: the 500-char path is the selection');
        $form = Form::new(Date::new('when'), $picker)->withWidth(80);
        $view = $form->view();
        $this->assertStringContainsString(str_repeat('p', 70), $view, 'fixture: the path row is painted, not dropped');
        $this->assertWithinBudget($this->lineCells($view), 80);
    }

    public function testDateGridClipsAtNarrowBudget(): void
    {
        // The weekday header and grid rows are ~27 cells fixed: under a
        // 20-col budget the grid itself is the overshoot, and the ceiling
        // binds it — natural composition stays, the wide title does not
        // escape either.
        $date = Date::new('when')->withTitle(self::WIDE);
        $form = Form::new($date)->withWidth(20);
        $this->assertGreaterThan(20, max($this->lineCells($date->view())), 'the field composes wide on its own');
        $this->assertWithinBudget($this->lineCells($form->view()), 20, 'Date');
    }

    public function testEveryExemptFieldClassClipsAtTheCeiling(): void
    {
        $notes  = [];
        $fields = [
            'Confirm'    => Confirm::new('c')->withTitle(self::WIDE),
            'Note'       => Note::new('n')->withTitle(self::WIDE)->withDescription(self::WIDE),
            'Date'       => Date::new('d')->withTitle(self::WIDE),
            'Color'      => Color::new('col')->withTitle(self::WIDE),
            'FilePicker' => FilePicker::new('f', $this->root)->hydrateValue(str_repeat('q', 300), $notes),
        ];
        foreach ($fields as $name => $field) {
            $form = Form::new($field)->withWidth(40);
            $this->assertWithinBudget($this->lineCells($form->view()), 40, $name);
        }
    }

    public function testZeroBudgetLeavesExemptLinesUnclipped(): void
    {
        // width 0 = no budget: the ceiling must not touch a byte of the
        // historical unbounded shape (clipToWidth stays a documented no-op).
        $notes  = [];
        $picker = FilePicker::new('f', $this->root)->hydrateValue(str_repeat('p', 500), $notes);
        $this->assertStringContainsString(
            str_repeat('p', 500),
            Form::new($picker)->withWidth(0)->view(),
            'no budget, no clip — exempt lines ship exactly as the field painted them',
        );
    }
}
