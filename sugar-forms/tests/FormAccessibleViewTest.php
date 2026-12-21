<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests;

use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\Field\Confirm;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\MultiSelect;
use SugarCraft\Forms\Field\Text;
use SugarCraft\Forms\Form;
use SugarCraft\Forms\FormAsyncValidatedMsg;
use SugarCraft\Forms\Group;

/**
 * Accessible mode renders "title: value" for the focused field. It used a
 * raw `(string)` cast, so a MultiSelect (array value) raised "Array to
 * string conversion" and printed the literal "Array" — on exactly the
 * field types screen-reader users need. It now shares getString()'s
 * coercion (arrays imploded with ", ").
 *
 * sugar-forms-005: the line also silently dropped everything the async
 * submit gate and the run state tell in the TUI view — the validating
 * hint, settled overlay verdicts, notices and the [submitted]/[aborted]
 * line — plus the group/Step-X-of-Y context (UXD-08). Those rows now
 * render here too. sugar-forms-051: the ONE-line contract for the field
 * row is pinned against newline-carrying values.
 */
final class FormAccessibleViewTest extends TestCase
{
    public function testMultiSelectValueIsImplodedNotArray(): void
    {
        $form = Form::new(
            MultiSelect::new('langs')->withTitle('Languages')
                ->withOptions('PHP', 'Go', 'Rust')
                ->withValue(['PHP', 'Rust']),
        )->withAccessible();

        $warnings = [];
        set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
            $warnings[] = $msg;
            return true;
        });
        try {
            $out = $form->view();
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertSame('Languages: PHP, Rust', $out);
        $this->assertSame($form->getString('langs'), 'PHP, Rust');
    }

    public function testScalarValuesKeepTheirSpelling(): void
    {
        $this->assertSame('Name: bob', Form::new(Input::new('n')->withTitle('Name')->withValue('bob'))->withAccessible()->view());
        $confirm = Form::new(Confirm::new('ok')->withTitle('OK?'))->withAccessible()->view();
        $this->assertMatchesRegularExpression('/^OK\?: (true|false)$/', $confirm);
    }

    /**
     * SF-2 (C2): the accessible line used to read value() verbatim, so a
     * password field — masked on every normal render surface — spoke the
     * secret aloud to screen readers. It now consults the echo-safe display
     * projection (TextInput::displayedValue()) instead.
     */
    public function testPasswordFieldProjectsEchoCharsNotTheSecret(): void
    {
        $form = Form::new(
            Input::new('secret')->withTitle('Pass')->withPassword(true)->withValue('hunter2secret'),
        )->withAccessible();

        $out = $form->view();
        $this->assertStringNotContainsString('hunter2', $out);
        $this->assertSame('Pass: ' . str_repeat('*', 13), $out);
    }

    /** Same projection for the mask arm: matched runs mask, the rest passes. */
    public function testMaskedFieldProjectsMaskedRunsNotTheRawValue(): void
    {
        $form = Form::new(
            Input::new('card')->withTitle('Card')->withPasswordMask('\d+')->withValue('card-1234'),
        )->withAccessible();

        $out = $form->view();
        $this->assertStringNotContainsString('1234', $out);
        $this->assertSame('Card: card-****', $out);
    }

    /**
     * sugar-forms-005: while the async round parks Enter, the accessible
     * view says so — the same `form.validating` copy the TUI view paints.
     */
    public function testAsyncValidatingEmitsHintLine(): void
    {
        $form = Form::groups(Group::new(
            Input::new('n')->withTitle('N')->withValue('x')
                ->withAsyncValidator(static fn (string $v): PromiseInterface => (new Deferred())->promise()),
        ))->withAccessible();
        [$focused, ] = $form->focusField('n');
        [$busy, $cmd] = $focused->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertInstanceOf(Form::class, $busy);
        $this->assertTrue($busy->asyncValidating, 'the round is in flight');
        $this->assertNotNull($cmd);

        $this->assertSame("N: x\nvalidating…", $busy->view());
    }

    /**
     * sugar-forms-005: a settled async rejection is form-held overlay
     * state the field cannot know — the accessible view announces it as
     * the `! <message>` row, and showErrors(false) gates it exactly like
     * the TUI composition.
     */
    public function testSettledAsyncVerdictPaintsOverlayRow(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new(
            Input::new('n')->withTitle('N')->withValue('x')
                ->withAsyncValidator(static fn (string $v): PromiseInterface => $d->promise()),
        ))->withAccessible();
        [$focused, ] = $form->focusField('n');
        [$pending, $cmd] = $focused->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertInstanceOf(Form::class, $pending);
        $this->assertNotNull($cmd);

        $settled = null;
        $cmd()->promise->then(static function (FormAsyncValidatedMsg $m) use (&$settled): void {
            $settled = $m;
        });
        $d->resolve('name taken');
        $this->assertNotNull($settled);
        [$blocked, ] = $pending->update($settled);
        $this->assertInstanceOf(Form::class, $blocked);

        $this->assertSame("N: x\n! name taken", $blocked->view());
        $this->assertStringNotContainsString(
            'name taken',
            $blocked->withShowErrors(false)->view(),
            'showErrors gates the overlay row like the sync one',
        );
    }

    /**
     * sugar-forms-005: the run-state line the TUI view appends after
     * submit/abort reaches the accessible view too.
     */
    public function testRunStateLineAfterSubmitAndAbort(): void
    {
        $form = Form::groups(Group::new(
            Input::new('n')->withTitle('N')->withValue('x'),
        ))->withAccessible();

        [$submitted, ] = $form->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertInstanceOf(Form::class, $submitted);
        $this->assertTrue($submitted->submitted);
        $this->assertSame("N: x\n[submitted]", $submitted->view());

        [$aborted, ] = $form->update(new KeyMsg(KeyType::Escape, ''));
        $this->assertInstanceOf(Form::class, $aborted);
        $this->assertTrue($aborted->aborted);
        $this->assertSame("N: x\n[aborted]", $aborted->view());
    }

    /**
     * UXD-08 (absorbed into sugar-forms-005): the group title/description
     * and the Step-of-N line are context a screen-reader user cannot
     * reconstruct from the field row alone — they render here, under the
     * same gates the TUI view uses.
     */
    public function testGroupAndStepContextIncluded(): void
    {
        $two = Form::groups(
            Group::new(Input::new('a')->withTitle('A')->withValue('1'))
                ->withTitle('Basics')
                ->withDescription('fill these in'),
            Group::new(Input::new('b')->withTitle('B')),
        )->withAccessible();
        $this->assertSame("Basics\nfill these in\nStep 1 of 2\nA: 1", $two->view());

        // A single group paginates nothing (same rule as view()), and
        // withShowHelp(false) hides the step line (same rule as view()).
        $one = Form::groups(Group::new(Input::new('a')->withTitle('A')->withValue('1')))->withAccessible();
        $this->assertSame('A: 1', $one->view());
        $this->assertStringNotContainsString(
            'Step',
            $two->withShowHelp(false)->view(),
        );
    }

    /**
     * sugar-forms-051: RenderSafe::clean deliberately spares LF, so a
     * Text value carrying newlines used to forge extra rows and break the
     * ONE-line contract. Each LF now folds into a visible separator.
     */
    public function testMultiLineValueFoldsToTheOneLineContract(): void
    {
        $form = Form::new(
            Text::new('body')->withTitle('Notes')->withValue("line1\nline2\nline3"),
        )->withAccessible();

        $out = $form->view();
        $this->assertStringNotContainsString("\n", $out, 'the field row stays ONE line');
        $this->assertSame('Notes: line1 · line2 · line3', $out);
    }

    /** CR is stripped by the clean before the fold, so CRLF folds too. */
    public function testCarriageReturnsDoNotForgeRowsThroughTheFold(): void
    {
        $form = Form::new(
            Text::new('body')->withTitle('Notes')->withValue("a\r\nb"),
        )->withAccessible();

        $this->assertSame('Notes: a · b', $form->view());
    }
}
