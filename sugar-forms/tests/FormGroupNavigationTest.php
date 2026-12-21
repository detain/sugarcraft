<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;
use SugarCraft\Forms\Group;

/**
 * Page-turn law for multi-group forms (sugar-forms-001 / -018).
 *
 * Before the fix, `advanceGroup(+1)` never revalidated the group being
 * left: Enter on a required-and-empty group 0 advanced to group 1 with
 * zero errors, and the group-0 error surfaced only in the final
 * `validateAll()` map at submit — the nextGroup() docblock's claim that
 * "validators ... are evaluated before the move" was false for
 * validators. Route (a): the forward page turn is now gated exactly like
 * the last-group submit gate (same revalidate, same hidden-field law,
 * same focus-first-error move), backwards moves stay ungated, and the
 * edges are no-ops. These tests pin all of it, including the public
 * nextGroup() / prevGroup() / activeGroup() surface the suite had never
 * exercised directly.
 */
final class FormGroupNavigationTest extends TestCase
{
    /** g0: required `a` (empty) | g1: `b`. */
    private static function gatedForm(): Form
    {
        return Form::groups(
            Group::new(Input::new('a')->required()),
            Group::new(Input::new('b')),
        );
    }

    public function testEnterOnLastFieldOfCleanNonLastGroupAdvances(): void
    {
        $form = Form::groups(
            Group::new(Input::new('a')),
            Group::new(Input::new('b')),
        );
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        $this->assertSame(1, $form->activeGroupIndex());
        $this->assertSame('b', $form->focusedField()?->key());
    }

    public function testEnterOnDirtyOutgoingGroupBlocksAndFocusesFirstError(): void
    {
        // The base-red shape: required `a` empty, Enter on group 0.
        $form = self::gatedForm();
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        $this->assertSame(0, $form->activeGroupIndex(), 'the page turn must not happen while the group fails');
        $this->assertSame(['a' => 'Value is required'], $form->errors());
        $this->assertSame('a', $form->focusedField()?->key(), 'focus follows the error');
        $this->assertFalse($form->isSubmitted());
    }

    public function testTabOffEndOfDirtyGroupIsGatedToo(): void
    {
        // Tab running off the end of a group routes through the same
        // advanceGroup(+1) — the gate applies to every forward page turn,
        // not only the Enter/submit chord.
        $form = self::gatedForm();
        [$form, ] = $form->update(new KeyMsg(KeyType::Tab));
        assert($form instanceof Form);
        $this->assertSame(0, $form->activeGroupIndex());
        $this->assertSame(['a' => 'Value is required'], $form->errors());
    }

    public function testFillAndEnterThenAdvancesWithCleanErrors(): void
    {
        $form = self::gatedForm();
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        [$form, ] = $form->update(new KeyMsg(KeyType::Char, 'x'));
        assert($form instanceof Form);
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        $this->assertSame(1, $form->activeGroupIndex());
        $this->assertSame([], $form->errors(), 'the gate revalidated the outgoing group, so its stale error is gone');
    }

    public function testHiddenGroupSkippedOnForwardNavigation(): void
    {
        $form = Form::groups(
            Group::new(Input::new('a')),
            Group::new(Input::new('b'))->withHideFunc(static fn(array $v): bool => true),
            Group::new(Input::new('c')),
        );
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        $this->assertSame(2, $form->activeGroupIndex());
        $this->assertSame('c', $form->focusedField()?->key());
    }

    public function testHiddenFieldDoesNotBlockThePageTurn(): void
    {
        // Same law as the submit gate: a hidden field — even required and
        // empty — neither blocks the move nor steals focus.
        $form = Form::groups(
            Group::new(
                Input::new('a'),
                Input::new('ghost')->required()->withHideFunc(static fn(array $v): bool => true),
            ),
            Group::new(Input::new('b')),
        );
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        $this->assertSame(1, $form->activeGroupIndex(), 'the hidden required field must not gate the turn');
        $this->assertSame('b', $form->focusedField()?->key());
    }

    public function testWrapAroundEdgesAreNoOps(): void
    {
        $form = Form::groups(
            Group::new(Input::new('a')),
            Group::new(Input::new('b')),
        );
        // Forward past the last group: the same instance, no validation run.
        $last = $form->withFocus('b');
        $this->assertSame(1, $last->activeGroupIndex());
        $this->assertSame($last, $last->nextGroup());
        // Back before the first group: the same instance.
        $this->assertSame($form, $form->prevGroup());
        $this->assertSame(0, $form->prevGroup()->activeGroupIndex());
    }

    public function testPrevGroupIsNeverGated(): void
    {
        // A dirty group can always be stepped back INTO, and stepping back
        // out of a later group validates nothing on the way.
        $form = Form::groups(
            Group::new(Input::new('a')),
            Group::new(Input::new('b')->required()),
        );
        $onSecond = $form->withFocus('b');
        $this->assertSame(1, $onSecond->activeGroupIndex());
        $back = $onSecond->prevGroup();
        $this->assertSame(0, $back->activeGroupIndex());
        $this->assertSame('a', $back->focusedField()?->key());
        // Shift+Tab off the start of group 1 retreats the same ungated way.
        [$retreated, ] = $onSecond->update(new KeyMsg(KeyType::Tab, shift: true));
        assert($retreated instanceof Form);
        $this->assertSame(0, $retreated->activeGroupIndex());
    }

    public function testBackwardIntoDirtyGroupThenForwardReblocks(): void
    {
        // Errors are not one-shot: retreating to a failing page and trying
        // to leave it forward again hits the gate again.
        $form = self::gatedForm();
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        [$form, ] = $form->update(new KeyMsg(KeyType::Char, 'x'));
        assert($form instanceof Form);
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));
        assert($form instanceof Form);
        $this->assertSame(1, $form->activeGroupIndex());
        // Break `a` again from the other page: erase its single char.
        $onSecond = $form->withFocus('a');
        [$broken, ] = $onSecond->update(new KeyMsg(KeyType::Backspace));
        assert($broken instanceof Form);
        [$blocked, ] = $broken->update(new KeyMsg(KeyType::Enter));
        assert($blocked instanceof Form);
        $this->assertSame(0, $blocked->activeGroupIndex(), 'the re-broken group gates the turn again');
        $this->assertSame(['a' => 'Value is required'], $blocked->errors());
    }

    public function testActiveGroupTracksTheCurrentPage(): void
    {
        $g0 = Group::new(Input::new('a'));
        $g1 = Group::new(Input::new('b'));
        $form = Form::groups($g0, $g1);
        $this->assertSame($g0, $form->activeGroup());
        $this->assertSame($g1, $form->nextGroup()->activeGroup());
        $this->assertSame(2, $form->nextGroup()->totalGroups());
    }

    public function testMultiGroupSubmitGateParity(): void
    {
        // Every group is gated on the way out, so a form that reaches the
        // final Enter with all pages clean submits; a dirty LAST group is
        // blocked by the same focus-first-error law as a dirty earlier
        // group (submitOrGateLastGroup vs. the navigation gate agree).
        $form = Form::groups(
            Group::new(Input::new('a')->required()),
            Group::new(Input::new('b')->required()),
            Group::new(Input::new('c')->required()),
        );
        foreach (['x', 'y'] as $typed) {
            [$form, ] = $form->update(new KeyMsg(KeyType::Enter));   // blocked: required-empty
            assert($form instanceof Form);
            $this->assertSame('Value is required', $form->errors()[$form->focusedField()?->key()] ?? null);
            [$form, ] = $form->update(new KeyMsg(KeyType::Char, $typed));
            assert($form instanceof Form);
            [$form, ] = $form->update(new KeyMsg(KeyType::Enter));   // clean: advance
            assert($form instanceof Form);
        }
        $this->assertSame(2, $form->activeGroupIndex());
        [$form, ] = $form->update(new KeyMsg(KeyType::Enter));       // last group: submit gate blocks
        assert($form instanceof Form);
        $this->assertFalse($form->isSubmitted(), 'the final gate holds the empty required `c`');
        $this->assertSame(['c' => 'Value is required'], $form->errors());
        [$form, ] = $form->update(new KeyMsg(KeyType::Char, 'z'));
        assert($form instanceof Form);
        [$form, $cmd] = $form->update(new KeyMsg(KeyType::Enter));   // all clean: submit
        assert($form instanceof Form);
        $this->assertTrue($form->isSubmitted());
        $this->assertSame(['a' => 'x', 'b' => 'y', 'c' => 'z'], $form->values());
        $this->assertSame([], $form->validateAll());
    }
}
