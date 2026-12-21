<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests;

use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Forms\Field\Confirm;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;
use SugarCraft\Forms\FormAsyncValidatedMsg;
use SugarCraft\Forms\Group;
use SugarCraft\Forms\Lang;
use PHPUnit\Framework\TestCase;

/**
 * SF-20 (sugar-forms-020, owner ruling WIRE — not document-a-host-duty):
 * Enter on the last field must not resolve the form while async validators
 * are still answering. The submit parks in a seq-guarded round; verdicts
 * ride back as {@see FormAsyncValidatedMsg}.
 */
final class FormAsyncSubmitGateTest extends TestCase
{
    private function focused(Form $f): Form
    {
        $fields = $f->fieldsByGroup[count($f->groups) - 1];
        $last = array_key_last($fields);
        // Focus the final field directly (the submit chord only fires there).
        [$focused, ] = $f->focusField($fields[$last]->key());

        return $focused;
    }

    /** @return array{0:Form, 1:AsyncCmd|null} */
    private function pressEnter(Form $f): array
    {
        [$next, $cmd] = $f->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertInstanceOf(Form::class, $next);

        return [$next, $cmd === null ? null : $cmd()];
    }

    /** Dispatch a non-submit key and keep the Form. */
    private function press(Form $f, KeyType $type): Form
    {
        [$next, ] = $f->update(new KeyMsg($type, ''));
        $this->assertInstanceOf(Form::class, $next);

        return $next;
    }

    private function asyncInput(string $key, Deferred $d): Input
    {
        return Input::new($key)
            ->withValue('x')
            ->withAsyncValidator(static fn (string $v): PromiseInterface => $d->promise());
    }

    public function testPendingRoundParksSubmitAndIgnoresSecondEnter(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)));
        [$f, $ac] = $this->pressEnter($this->focused($form));

        $this->assertFalse($f->submitted, 'submit held while the validator answers');
        $this->assertTrue($f->asyncValidating);
        $this->assertSame(1, $f->asyncValidationSeq);
        $this->assertInstanceOf(AsyncCmd::class, $ac);

        [$again, $cmd2] = $f->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertSame($f, $again, 'a second Enter while pending is ignored');
        $this->assertNull($cmd2);
        $this->assertStringContainsString('validating', $f->view());
    }

    public function testCleanVerdictFiresTheDeferredSubmit(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)));
        [$f, $ac] = $this->pressEnter($this->focused($form));

        $settled = null;
        $ac->promise->then(static function (FormAsyncValidatedMsg $m) use (&$settled): void {
            $settled = $m;
        });
        $d->resolve(null);
        $this->assertNotNull($settled);
        $this->assertSame([], $settled->errors);

        [$done, $quit] = $f->update($settled);
        $this->assertTrue($done->submitted);
        $this->assertFalse($done->asyncValidating);
        $this->assertNotNull($quit);
        $this->assertInstanceOf(QuitMsg::class, $quit());
    }

    public function testRejectionKeepsFormOpenPaintsInlineAndMovesFocus(): void
    {
        $name = new Deferred();
        $email = new Deferred();
        $form = Form::groups(Group::new(
            $this->asyncInput('name', $name),
            $this->asyncInput('email', $email),
        ));
        $focusedForm = $this->focused($form);
        $this->assertSame(1, $focusedForm->focusedIndex);
        [$f, $ac] = $this->pressEnter($focusedForm);

        $settled = null;
        $ac->promise->then(static function (FormAsyncValidatedMsg $m) use (&$settled): void {
            $settled = $m;
        });
        $name->resolve('name taken');
        $email->resolve(null);

        [$blocked, ] = $f->update($settled);
        $this->assertInstanceOf(FormAsyncValidatedMsg::class, $settled);
        $this->assertFalse($blocked->submitted);
        $this->assertSame(['name' => 'name taken'], $blocked->asyncErrors);
        $this->assertSame(0, $blocked->focusedIndex, 'focus moved to the failing field');
        $this->assertStringContainsString('! name taken', $blocked->view());
        $this->assertStringNotContainsString('validating', $blocked->view(), 'round closed');
    }

    public function testValueEditClearsTheAsyncOverlay(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)));
        [$f, $ac] = $this->pressEnter($this->focused($form));
        $settled = null;
        $ac->promise->then(static function ($m) use (&$settled): void {
            $settled = $m;
        });
        $d->resolve('nope');
        [$blocked, ] = $f->update($settled);
        $this->assertNotEmpty($blocked->asyncErrors);

        [$edited, ] = $blocked->update(new KeyMsg(KeyType::Char, 'z'));
        $this->assertSame([], $edited->asyncErrors, 'the verdict judged pre-edit bytes');
        $this->assertFalse($edited->submitted);
    }

    public function testStaleSeqVerdictsAreDropped(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)));
        [$f, ] = $this->pressEnter($this->focused($form));

        [$same, $cmd] = $f->update(new FormAsyncValidatedMsg([], 99));
        $this->assertSame($f, $same);
        $this->assertNull($cmd);
        $this->assertFalse($same->submitted, 'a superseded round cannot submit the form');
    }

    public function testVerdictAfterResolveIsDiscarded(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)));
        [$f, $ac] = $this->pressEnter($this->focused($form));
        $settled = null;
        $ac->promise->then(static function ($m) use (&$settled): void {
            $settled = $m;
        });
        $d->resolve(null);
        [$done, ] = $f->update($settled);
        $this->assertTrue($done->submitted);

        [$after, $cmd] = $done->update(new FormAsyncValidatedMsg(['name' => 'late'], 1));
        $this->assertSame($done, $after, 'post-submit verdict changes nothing');
        $this->assertNull($cmd);
    }

    public function testSyncErrorShortCircuitsBeforeAnyFlight(): void
    {
        $d = new Deferred();
        $input = Input::new('name')
            ->withValidator(static fn (string $v): ?string => 'always wrong')
            ->withAsyncValidator(static fn (string $v): PromiseInterface => $d->promise());
        $form = Form::groups(Group::new($input));
        [$f, $ac] = $this->pressEnter($this->focused($form));

        $this->assertNull($ac, 'a sync failure never dispatches the async batch');
        $this->assertFalse($f->asyncValidating);
        $this->assertFalse($f->submitted);
    }

    public function testZeroAsyncSubmitIsImmediateAndUnmoved(): void
    {
        $form = Form::groups(Group::new(Input::new('name')->withValue('x')));
        [$f, $ac] = $this->pressEnter($this->focused($form));

        $this->assertTrue($f->submitted, 'plain forms submit on the spot (byte pin)');
        $this->assertFalse($f->asyncValidating);
        $this->assertNotNull($ac);
        $this->assertInstanceOf(QuitMsg::class, $ac);
    }

    public function testRefusingValidatorBlocksClosedWithTypedVerdict(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)));
        [$f, $ac] = $this->pressEnter($this->focused($form));

        $settled = null;
        $ac->promise->then(static function ($m) use (&$settled): void {
            $settled = $m;
        });
        $d->reject(new \RuntimeException('network down'));

        $this->assertNotNull($settled, 'a rejecting batch still settles the round');
        $this->assertArrayHasKey('name', $settled->errors, 'fail-closed: unanswered != passed');
        $this->assertStringContainsString('network down', $settled->errors['name']);
        $this->assertStringContainsString(
            Lang::t('form.async_unavailable', ['field' => 'name', 'reason' => 'network down']),
            $settled->errors['name'],
        );
    }

    /**
     * sugar-forms-002 (sf-S02): a value edit WHILE a round is in flight
     * supersedes it — the pending verdict judged bytes that no longer
     * exist (TOCTOU). The seat's probe: always-clean async validator +
     * required email seeded `a@b.co`; Enter starts round 1, six
     * Backspaces empty the field, and the clean verdict
     * `FormAsyncValidatedMsg([], 1)` used to submit anyway while
     * `validateAll()` still failed. One lifecycle story pins the three
     * acceptance arms: (a) the supersede-on-edit arm discards the stale
     * verdict (no submit, no quit), (c) that discard holds for the
     * verdict landing after the edits, and (b) the normal completion
     * arm — once the edits settle, Enter re-runs the gate and the
     * current-seq verdict still submits.
     */
    public function testValueEditDuringFlightSupersedesTheRound(): void
    {
        $email = Input::new('email')
            ->withValue('a@b.co')
            ->required()
            ->withAsyncValidator(static fn (string $v): PromiseInterface => \React\Promise\resolve(null));
        [$f, $ac] = $this->pressEnter($this->focused(Form::groups(Group::new($email))));
        $this->assertTrue($f->asyncValidating, 'round 1 is in flight');
        $this->assertSame(1, $f->asyncValidationSeq);

        // Six Backspaces empty the field while the round is pending.
        // The first supersedes the round; the rest are plain edits.
        $edited = $f;
        for ($i = 0; $i < 6; $i++) {
            [$edited, ] = $edited->update(new KeyMsg(KeyType::Backspace, ''));
            $this->assertInstanceOf(Form::class, $edited);
        }
        $this->assertSame('', $edited->values()['email'], 'the value the round judged is gone');
        $this->assertFalse($edited->asyncValidating, 'the edit supersedes the in-flight round');
        $this->assertSame(2, $edited->asyncValidationSeq, 'the round seq is retired');

        // (a)+(c) The superseded round's clean verdict lands — it drops
        // at the seq guard instead of submitting on empty bytes.
        [$after, $cmd] = $edited->update(new FormAsyncValidatedMsg([], 1));
        $this->assertInstanceOf(Form::class, $after);
        $this->assertFalse($after->submitted, 'a stale clean verdict cannot submit');
        $this->assertNull($cmd, 'no quit rides a discarded verdict');
        $this->assertArrayHasKey('email', $after->validateAll(), 'the sync gate still fails: value is required');

        // (b) The edits settle: re-type, Enter fires a fresh round on
        // the current bytes, and its current-seq verdict completes the
        // submit.
        [$typed, ] = $after->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertInstanceOf(Form::class, $typed);
        [$round2, $ac2] = $this->pressEnter($typed);
        $this->assertTrue($round2->asyncValidating, 'a fresh round runs after the supersede');
        $this->assertSame(3, $round2->asyncValidationSeq);
        $settled = null;
        $ac2->promise->then(static function (FormAsyncValidatedMsg $m) use (&$settled): void {
            $settled = $m;
        });
        $this->assertInstanceOf(FormAsyncValidatedMsg::class, $settled);
        $this->assertSame(3, $settled->seq, 'the new round carries the current seq');
        [$done, $quit] = $round2->update($settled);
        $this->assertTrue($done->submitted, 'the current-seq verdict still submits');
        $this->assertNotNull($quit);
        $this->assertInstanceOf(QuitMsg::class, $quit());
    }

    public function testErrorSummarySurfacesAsyncVerdicts(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('name', $d)))->withErrorSummary(true);
        [$f, $ac] = $this->pressEnter($this->focused($form));
        $settled = null;
        $ac->promise->then(static function ($m) use (&$settled): void {
            $settled = $m;
        });
        $d->resolve('too loud');

        [$blocked, ] = $f->update($settled);
        $this->assertSame(['name' => 'too loud'], $blocked->errors());
        $this->assertTrue($blocked->hasErrors());
        $this->assertStringContainsString('too loud', $blocked->view());
    }

    /**
     * sugar-forms-013 (sf-S03): a verdict for a field the submit gate does
     * not judge must not brick the gate. The seat's pin, in order: seed an
     * async failure, hide the field between the press and the settle (Up is
     * navigation and Left commits the Confirm — neither is a value edit, so
     * the S02 supersede arm does not fire), settle, and the round lands as a
     * form-level notice naming the key instead of an unbreakable lock. The
     * overlay stays empty, focus never lands on the invisible field, and the
     * next Enter reaches the submit — the path the old `target === null`
     * branch left blocked with no reachable fix.
     */
    public function testHiddenFieldVerdictNoticesInsteadOfBlocking(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new(
            Confirm::new('toggle'),
            Input::new('email')
                ->withValue('x')
                ->withAsyncValidator(static fn (string $v): PromiseInterface => $d->promise())
                ->withHideFunc(static fn (array $values): bool => ($values['toggle'] ?? false) === true),
        ));
        [$f, $ac] = $this->pressEnter($this->focused($form));
        $this->assertTrue($f->asyncValidating, 'round 1 is in flight');

        $settled = null;
        $ac->promise->then(static function (FormAsyncValidatedMsg $m) use (&$settled): void {
            $settled = $m;
        });

        $f = $this->press($f, KeyType::Up);
        $f = $this->press($f, KeyType::Left);
        $this->assertTrue($f->values()['toggle'], 'the field is hidden when the verdict lands');
        $this->assertTrue($f->asyncValidating, 'a visibility toggle does not supersede the round');

        $d->resolve('email taken');
        [$blocked, $cmd] = $f->update($settled);
        $this->assertInstanceOf(Form::class, $blocked);
        $this->assertFalse($blocked->asyncValidating, 'the round is closed');
        $this->assertSame([], $blocked->asyncErrors, 'an unreachable verdict cannot hold the gate');
        $this->assertArrayHasKey('email', $blocked->asyncNotices, 'the key is named, not swallowed');
        $this->assertFalse($blocked->hasErrors(), 'the notice is non-blocking');
        $this->assertSame(0, $blocked->focusedIndex, 'focus never lands on an invisible field');
        $this->assertNull($cmd, 'no quit rides a notice');
        $this->assertFalse($blocked->submitted);
        $this->assertStringContainsString(
            Lang::t('form.async_verdict_hidden', ['field' => 'email', 'verdict' => 'email taken']),
            $blocked->view(),
            'the form-level notice names the key',
        );

        [$done, $quit] = $this->pressEnter($blocked);
        $this->assertTrue($done->submitted, 'the submit path reaches the submit, never the dead-lock');
        $this->assertInstanceOf(QuitMsg::class, $quit, 'pressEnter() already resolved the Cmd');
        $this->assertStringContainsString('email', $done->view(), 'the notice outlives the resolve');
    }

    /**
     * The same rule for a verdict naming a key the form does not have at all
     * (a field removed between press and settle, or a hand-built message):
     * told as a notice, never merged into the blocking error surface.
     */
    public function testUnknownKeyVerdictNoticesInsteadOfBlocking(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new($this->asyncInput('email', $d)));
        [$f, ] = $this->pressEnter($this->focused($form));

        [$blocked, $cmd] = $f->update(new FormAsyncValidatedMsg(['ghost' => 'boom'], $f->asyncValidationSeq));
        $this->assertNull($cmd, 'an orphan verdict neither submits nor quits');
        $this->assertSame([], $blocked->asyncErrors);
        $this->assertSame(
            ['ghost' => Lang::t('form.async_verdict_unknown', ['field' => 'ghost', 'verdict' => 'boom'])],
            $blocked->asyncNotices,
            'the unknown key is called out as unknown',
        );
        $this->assertFalse($blocked->hasErrors(), 'a verdict for no field is not a form error');
        $this->assertStringNotContainsString('validating', $blocked->view(), 'the round is closed');
        $this->assertStringContainsString('ghost', $blocked->view());

        [$next, $ac] = $this->pressEnter($blocked);
        $this->assertTrue($next->asyncValidating, 'the next Enter is judged, not dead-locked');
        $this->assertSame([], $next->asyncNotices, 'a fresh round retires the old notice');
        $this->assertInstanceOf(AsyncCmd::class, $ac);
    }

    /**
     * A batch that fails both a visible field and an orphan keeps the old
     * blocking behaviour for the one the user can act on, and tells the
     * other beside it.
     */
    public function testMixedVerdictBlocksTheVisibleFieldAndNoticesTheOrphan(): void
    {
        $d = new Deferred();
        $form = Form::groups(Group::new(
            $this->asyncInput('name', $d),
            Input::new('email')->withValue('e'),
        ));
        [$f, ] = $this->pressEnter($this->focused($form));

        [$blocked, ] = $f->update(new FormAsyncValidatedMsg(
            ['name' => 'name taken', 'ghost' => 'boom'],
            $f->asyncValidationSeq,
        ));
        $this->assertSame(['name' => 'name taken'], $blocked->asyncErrors, 'only the actionable verdict blocks');
        $this->assertSame(0, $blocked->focusedIndex, 'focus goes where the user can fix it');
        $this->assertTrue($blocked->hasErrors());
        $this->assertStringContainsString('! name taken', $blocked->view());
        $this->assertStringContainsString('ghost', $blocked->view(), 'the orphan is named beside it');
    }
}
