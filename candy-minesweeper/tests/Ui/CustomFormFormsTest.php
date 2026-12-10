<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests\Ui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\Validator;
use SugarCraft\Minesweeper\Ui\CustomForm;

/**
 * P4-3b: the custom form's digit law is owned by a sugar-forms Validator.
 * These pins prove the delegation is real — the field caps come from the
 * Pattern shapes, over-cap and non-digit presses stay inert WITHOUT
 * clearing a carried refusal, and the submit bridge is untouched.
 */
final class CustomFormFormsTest extends TestCase
{
    public function testEveryFieldCarriesASugarFormsValidatorOverItsDigitCap(): void
    {
        $form = new CustomForm();
        foreach ([CustomForm::FIELD_WIDTH, CustomForm::FIELD_HEIGHT, CustomForm::FIELD_MINES] as $field) {
            self::assertInstanceOf(Validator::class, $form->validator($field));
        }

        $width = $form->validator(CustomForm::FIELD_WIDTH);
        self::assertTrue($width->validate('9') === true);
        self::assertTrue($width->validate('99') === true);
        self::assertIsString($width->validate('999'));

        $mines = $form->validator(CustomForm::FIELD_MINES);
        self::assertTrue($mines->validate('471') === true);
        self::assertIsString($mines->validate('4711'));
    }

    public function testTheValidatorIsMemoizedPerCap(): void
    {
        $form = new CustomForm();
        self::assertSame($form->validator(CustomForm::FIELD_WIDTH), $form->validator(CustomForm::FIELD_WIDTH));
        self::assertSame($form->validator(CustomForm::FIELD_HEIGHT), $form->validator(CustomForm::FIELD_WIDTH));
        self::assertNotSame($form->validator(CustomForm::FIELD_MINES), $form->validator(CustomForm::FIELD_WIDTH));
    }

    public function testAnUnknownFieldRefusesLoudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new CustomForm())->validator(7);
    }

    public function testTypingUpToTheCapExtendsTheField(): void
    {
        $form = new CustomForm();
        $one = $form->withDigit('9');
        self::assertNotSame($form, $one);
        self::assertSame('9', $one->width);

        $two = $one->withDigit('8');
        self::assertNotSame($one, $two);
        self::assertSame('98', $two->width);
    }

    public function testThePressPastTheCapIsInertAndKeepsTheBlameLine(): void
    {
        $full = (new CustomForm(width: '98'))->withError('columns must be at most 50');
        $press = $full->withDigit('7');
        self::assertSame($full, $press, 'an inert press must return the same instance');
        self::assertSame('columns must be at most 50', $press->error);
        self::assertSame('98', $press->width);
    }

    public function testTheMinesFieldTakesThreeDigitsNotFour(): void
    {
        $form = new CustomForm(field: CustomForm::FIELD_MINES);
        $filled = $form->withDigit('4')->withDigit('7')->withDigit('1');
        self::assertSame('471', $filled->mines);
        self::assertSame($filled, $filled->withDigit('0'));
    }

    public function testEmptyAndNonDigitPressesAreInertWithoutClearingErrors(): void
    {
        $form = (new CustomForm(width: '9'))->withError('boom');
        foreach (['', 'a', '1a', '-1'] as $press) {
            self::assertSame($form, $form->withDigit($press));
        }
    }

    public function testBackspaceBelowTheCapReopensTheRoom(): void
    {
        $full = (new CustomForm(width: '98'))->withError('too many');
        self::assertSame($full, $full->withDigit('7'));

        $oneBack = $full->withBackspace();
        self::assertNotSame($full, $oneBack);
        self::assertSame('9', $oneBack->width);
        self::assertNull($oneBack->error, 'a real edit answers the refusal');

        $refilled = $oneBack->withDigit('6');
        self::assertSame('96', $refilled->width);
    }

    public function testAWhollyEmptyDraftIsStillAValidFormStateUnderTheValidator(): void
    {
        // The input-event law keeps its own empty guard (an empty press
        // must not clear the error line), but the shared vocabulary says
        // "mid-typing nothing" is legal — that is why the guard sits in
        // withDigit() and not in the Pattern.
        self::assertTrue(
            (new CustomForm())->validator(CustomForm::FIELD_WIDTH)->validate('') === true
        );
    }

    public function testSubmitStillBridgesThroughTheCustomDifficultyValidator(): void
    {
        $difficulty = (new CustomForm(width: '12', height: '9', mines: '10'))->submit();
        self::assertSame(12, $difficulty->cols);
        self::assertSame(9, $difficulty->rows);
        self::assertSame(10, $difficulty->mines);
    }

    public function testTheSeedShapeSubmitsCleanlyEndToEnd(): void
    {
        $form = CustomForm::seeded();
        $difficulty = $form->submit();
        self::assertGreaterThan(0, $difficulty->mines);
    }
}
