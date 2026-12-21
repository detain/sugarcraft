<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Field;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Cursor\BlinkMsg;
use SugarCraft\Forms\Cursor\Cursor;
use SugarCraft\Forms\Cursor\Mode;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Forms\TextInput\TextInput;
use SugarCraft\Style\Style;

/**
 * sugar-forms-022 / STEP-23: the caret mode was private state.
 *
 * Both text widgets build `cursor: Cursor::new()` in `new()` and the only
 * writer of that slot was a private `withCursor()` / the internal `mutate()`,
 * so `Mode::Static` and `Mode::Hidden` — which `Cursor` implements and its own
 * suite pins — were unreachable from a host. The escape hatch sugar-widgets
 * documented in its place was "stop forwarding BlinkMsg", which leaves the
 * field blinking for one frame after the last tick and does nothing about the
 * Cmd the runtime already armed. `withCursorMode()` is the door: a host that
 * reads REDUCE_MOTION (the fleet read point is
 * `SugarCraft\ColorProfile\Probe::reducedMotion()`) picks `Mode::Static`, and
 * the blink loop never starts.
 *
 * These are snapshot-byte legs (the project's `view()` → raw SGR mode) plus
 * the Cmd arm/refusal each mode implies. `Blink` is the shipped default and is
 * pinned byte-unchanged, so the door cannot widen by repainting anyone.
 */
final class CursorModeTest extends TestCase
{
    /** Reverse-video caret on the `h` of "hi" with the caret parked at column 0. */
    private const BLOCK = "> \x1b[7mh\x1b[0mi";

    /** The same render with no caret decoration at all (the `h` still paints). */
    private const PLAIN = '> hi';

    private function input(Mode $mode): TextInput
    {
        [$focused, ] = TextInput::new()->setValue('hi')->setCursor(0)->withCursorMode($mode)->focus();
        return $focused;
    }

    public function testDefaultIsBlinkAndStillArmsTheTickLoop(): void
    {
        [$untouched, $cmd] = TextInput::new()->setValue('hi')->setCursor(0)->focus();
        $this->assertSame(Mode::Blink, $untouched->cursor->mode());
        $this->assertNotNull($cmd, 'the shipped default keeps scheduling blink ticks');
        $this->assertSame(self::BLOCK, $untouched->view());

        // Explicit Blink is the identity on the render, not a new spelling of
        // something else: the wither must not move a host that never calls it.
        [$explicit, $explicitCmd] = TextInput::new()->setValue('hi')->setCursor(0)
            ->withCursorMode(Mode::Blink)->focus();
        $this->assertSame($untouched->view(), $explicit->view());
        $this->assertNotNull($explicitCmd);
    }

    public function testStaticPaintsASteadyBlockAndArmsNoTick(): void
    {
        [$focused, $cmd] = TextInput::new()->setValue('hi')->setCursor(0)
            ->withCursorMode(Mode::Static)->focus();

        $this->assertNull($cmd, 'Static must never start the blink loop');
        $this->assertSame(self::BLOCK, $focused->view(), 'Static paints the reverse-video block while focused');
    }

    public function testStaticRefusesAnInFlightBlinkTick(): void
    {
        // Non-vacuity against the leg above: Blink one tick later renders
        // exactly the plain bytes Static renders forever, so a regression that
        // re-hard-wired the cursor would still show a block on the first
        // frame. The tick is what separates them.
        $blink = $this->input(Mode::Blink);
        [$blinkOff, ] = $blink->update(new BlinkMsg($blink->cursor->id()));
        $this->assertSame(self::PLAIN, $blinkOff->view());

        $static = $this->input(Mode::Static);
        [$stillOn, $cmd] = $static->update(new BlinkMsg($static->cursor->id()));
        $this->assertSame(self::BLOCK, $stillOn->view(), 'the block never blinks');
        $this->assertNull($cmd, 'a refused tick must not reschedule the loop');
    }

    public function testHiddenPaintsNoCaretAtAll(): void
    {
        [$focused, $cmd] = TextInput::new()->setValue('hi')->setCursor(0)
            ->withCursorMode(Mode::Hidden)->focus();

        $this->assertNull($cmd);
        $this->assertSame(self::PLAIN, $focused->view(), 'Hidden emits no SGR around the caret cell');
        $this->assertStringNotContainsString("\x1b[7m", $focused->view());
    }

    public function testTheModeArmCarriesTheBlinkLineage(): void
    {
        // Routing is by lineage id: an id-less retune would orphan the tick the
        // runtime already armed and let it land on whichever cursor came next.
        $field = TextInput::new()->setValue('hi');
        $before = $field->cursor->id();
        $after = $field->withCursorMode(Mode::Static)->cursor;

        $this->assertSame($before, $after->id(), 'retuning a mode keeps the cursor lineage');
        $this->assertSame(Mode::Static, $after->mode());
    }

    public function testTheCursorArmAdoptsAPreConfiguredCursor(): void
    {
        $field = TextInput::new()->setValue('hi')->setCursor(0);
        $cursor = Cursor::new(' ', Mode::Static)->withStyle(Style::new()->bold());
        [$focused, $cmd] = $field->withCursorMode($cursor)->focus();

        $this->assertSame($cursor->id(), $focused->cursor->id(), 'the adopted cursor is the one that renders');
        $this->assertNull($cmd);
        $this->assertStringStartsWith("> \x1b[1m", $focused->view(), 'the caller style beats the reverse-video default');
        $this->assertStringNotContainsString("\x1b[7m", $focused->view());
    }

    public function testTheWitherIsImmutable(): void
    {
        $field = TextInput::new()->setValue('hi');
        $tuned = $field->withCursorMode(Mode::Hidden);

        $this->assertNotSame($field, $tuned);
        $this->assertSame(Mode::Blink, $field->cursor->mode(), 'the receiver is untouched');
        $this->assertSame(Mode::Hidden, $tuned->cursor->mode());
    }

    public function testTheModeSurvivesBlurRefocusAndEdits(): void
    {
        $static = $this->input(Mode::Static);
        $blurred = $static->blur();
        $this->assertSame(Mode::Static, $blurred->cursor->mode(), 'blur retunes focus, never the mode');

        [$refocused, $cmd] = $blurred->focus();
        $this->assertSame(Mode::Static, $refocused->cursor->mode());
        $this->assertNull($cmd, 'a re-focus must not restart the blink loop');

        $edited = $refocused->setValue('hij');
        $this->assertSame(Mode::Static, $edited->cursor->mode(), 'typing must not rebuild the cursor');
        $this->assertStringContainsString("\x1b[7m \x1b[0m", $edited->view());
    }

    public function testTextAreaTwinReachesBothModes(): void
    {
        $area = TextArea::new()->setValue('hi')->setCursor(0, 0);

        [$static, $staticCmd] = $area->withCursorMode(Mode::Static)->focus();
        $this->assertNull($staticCmd);
        $this->assertSame("\x1b[7mh\x1b[0mi", $static->view());

        [$hidden, $hiddenCmd] = $area->withCursorMode(Mode::Hidden)->focus();
        $this->assertNull($hiddenCmd);
        $this->assertSame('hi', $hidden->view());

        [$default, $defaultCmd] = $area->focus();
        $this->assertNotNull($defaultCmd, 'the multi-line default keeps blinking');
        $this->assertSame($default->view(), $area->withCursorMode(Mode::Blink)->focus()[0]->view());
    }

    public function testATickArmedForTheOldLineageIsInert(): void
    {
        // The Cursor arm swaps lineages, so the tick the runtime armed for the
        // OLD cursor can still arrive. It must be inert, not destructive: the
        // id guard drops it and the steady state is unchanged.
        $field = TextInput::new()->setValue('hi')->setCursor(0);
        $oldId = $field->cursor->id();
        [$hidden, ] = $field->withCursorMode(Cursor::new(' ', Mode::Hidden))->focus();
        [$after, $cmd] = $hidden->update(new BlinkMsg($oldId));

        $this->assertSame(self::PLAIN, $after->view());
        $this->assertNull($cmd);
    }
}
