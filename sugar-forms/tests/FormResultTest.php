<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Note;
use SugarCraft\Forms\Form;
use SugarCraft\Forms\FormResult;

/**
 * P2-6 leg: {@see FormResult} is the completion of a form as data, and
 * {@see Form::result()} must agree with the three reads it folds —
 * `values()`, `isSubmitted()`, `isAborted()` — in every outcome state.
 */
final class FormResultTest extends TestCase
{
    public function testFreshFormResultIsPending(): void
    {
        $form = Form::new(Input::new('a'), Input::new('b'));
        $result = $form->result();

        $this->assertTrue($result->pending(), 'a form nobody finished yet is pending');
        $this->assertFalse($result->submitted, 'fresh form has no submit verdict');
        $this->assertFalse($result->aborted, 'fresh form has no abort verdict');
        $this->assertFalse($result->ok(), 'pending is not ok');
        $this->assertSame($form->values(), $result->values, 'values mirror the model read');
    }

    public function testSubmittedFormResultIsOkAndCarriesTheFinalValues(): void
    {
        $form = Form::new(Input::new('a'), Input::new('b'));
        [$form, ] = $form->update(new KeyMsg(KeyType::Tab));
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));

        $result = $form->result();
        $this->assertTrue($result->submitted, 'the last-field Enter verdict rides the result');
        $this->assertTrue($result->ok(), 'a clean submit is the only ok outcome');
        $this->assertFalse($result->pending());
        $this->assertSame($form->values(), $result->values, 'values() is final at submit');
    }

    public function testAbortedFormResultIsNotOk(): void
    {
        $form = Form::new(Input::new('a'), Input::new('b'));
        [$form, ] = $form->update(new KeyMsg(KeyType::Escape));

        $result = $form->result();
        $this->assertTrue($result->aborted, 'Esc verdict rides the result');
        $this->assertFalse($result->submitted);
        $this->assertFalse($result->ok(), 'an abort is never ok');
        $this->assertFalse($result->pending());
    }

    public function testSkippableNotesAreAbsentFromTheSnapshot(): void
    {
        $form = Form::new(Note::new('readme'), Input::new('a'));
        $result = $form->result();

        $this->assertArrayNotHasKey('readme', $result->values, 'the values() exclusion carries');
        $this->assertNull($result->value('readme'), 'absent keys read null');
        $this->assertSame($form->values(), $result->values);
    }

    public function testValueReadReturnsTheCollectedAnswer(): void
    {
        $result = FormResult::new(['a' => 'yes', 'b' => ['x', 'y']], submitted: true);

        $this->assertSame('yes', $result->value('a'));
        $this->assertSame(['x', 'y'], $result->value('b'), 'list answers ride untouched');
        $this->assertNull($result->value('missing'));
    }

    public function testFactoryDefaultsArePending(): void
    {
        $result = FormResult::new();

        $this->assertSame([], $result->values);
        $this->assertTrue($result->pending());
        $this->assertFalse($result->ok());
    }

    public function testContradictoryVerdictIsNotOk(): void
    {
        // The model never sets both flags, but the VO math is pinned: ok()
        // demands submitted AND not-aborted, so a forged both-true snapshot
        // fails closed rather than reporting a clean run.
        $result = FormResult::new(['a' => 1], submitted: true, aborted: true);

        $this->assertFalse($result->ok(), 'abort wins the ok() math');
        $this->assertFalse($result->pending(), 'a verdict arrived, whatever it was');
    }
}
