<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tests\Commands\ResetsDerivedRuneSets;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Transcript\RowWalkUnits;

/**
 * rv-a11y M3(c): Ctrl+O no longer stops at the newest row. The first press of
 * a burst keeps Chat's newest expansion byte-for-byte; every further press
 * within TOOL_WALK_WINDOW_SECONDS walks one transcript row older, cycling when
 * the history runs out. This is the only keyboard route to an older tool
 * result or settled thought once a newer row has arrived.
 *
 * v2:a11y-F1 (fix1021): the cursor became a place, not a moment. `Ctrl+F`
 * moves it one row older WITHOUT toggling, and a `Ctrl+O` on a settled cursor
 * toggles exactly the focused row — expand an older row directly, the click's
 * power on the keyboard. A settled cursor tracks its ROW (identity by key),
 * survives a burst window's expiry, and refuses the same modals the walk
 * refuses.
 *
 * @internal
 */
final class ToolOutputWalkTest extends TestCase
{
    use ResetsDerivedRuneSets;

    private ProviderInterface $provider;

    protected function setUp(): void
    {
        $this->provider = $this->createMock(ProviderInterface::class);
    }

    /**
     * The per-row walk's fixtures: every row stands alone, separated by model
     * prose, so no two calls fold into one activity group ({@see spaced()}).
     *
     * @param list<Message> $history
     */
    private function app(array $history): App
    {
        return $this->groupedApp(self::spaced($history));
    }

    /**
     * The history as given — consecutive calls DO fold into a group.
     *
     * @param list<Message> $history
     */
    private function groupedApp(array $history): App
    {
        $chat = new Chat(history: $history, backend: new EchoBackend());
        [$app] = App::new($this->provider, 'gpt-4')
            ->withChat($chat)
            ->update(new WindowSizeMsg(100, 30));

        return $app;
    }

    /**
     * Model prose between every row: prose ends an activity run, so each
     * call keeps its own row and the per-row walk is what these tests see.
     *
     * @param list<Message> $rows
     *
     * @return list<Message>
     */
    private static function spaced(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $row) {
            if ($i > 0) {
                $out[] = Message::assistant('and then');
            }
            $out[] = $row;
        }

        return $out;
    }

    private function pressO(App $app): array
    {
        return $app->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
    }

    private function pressF(App $app): array
    {
        return $app->update(new KeyMsg(KeyType::Char, 'f', ctrl: true));
    }

    public function testFocusingARowChangesWhatCtrlOToggles(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        [$afterO] = $this->pressO($app);
        [$afterF, $cmd] = $this->pressF($afterO);

        $this->assertNull($cmd, 'moving the cursor raises nothing');
        $this->assertSame(1, $afterF->toolWalkState['index']);
        $this->assertTrue($afterF->toolWalkState['settled']);
        $this->assertSame('call_old', $afterF->toolWalkState['key']);
        $this->assertFalse(
            $afterF->chat->isToolOutputExpanded('call_old'),
            'focus moves the cursor; it does not toggle the row it lands on',
        );
        $this->assertTrue(
            $afterF->chat->isToolOutputExpanded('call_new'),
            'and leaves the newest row exactly where the burst left it',
        );

        [$toggled] = $this->pressO($afterF);
        $this->assertTrue(
            $toggled->chat->isToolOutputExpanded('call_old'),
            'the focused row is what Ctrl+O now opens',
        );
        $this->assertTrue(
            $toggled->chat->isToolOutputExpanded('call_new'),
            'the newest row keeps its own state — one row was targeted, not re-walked',
        );
        $this->assertTrue($toggled->toolWalkState['settled'], 'the cursor stays put across the toggle');

        [$collapsed] = $this->pressO($toggled);
        $this->assertFalse($collapsed->chat->isToolOutputExpanded('call_old'), 'and closes again the same way');
        $this->assertTrue($collapsed->chat->isToolOutputExpanded('call_new'));
    }

    public function testAFocusedRowTracksItsRowWhenNewerRowsArrive(): void
    {
        $rows = [
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_a')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_b')]),
            Message::assistant('c')->withToolResults([ToolResult::ok('grep', 'c', 'call_c')]),
        ];
        $app = $this->app($rows);

        [$afterO] = $this->pressO($app);
        [$afterF] = $this->pressF($afterO);
        $this->assertSame(1, $afterF->toolWalkState['index']);
        $this->assertSame('call_b', $afterF->toolWalkState['key']);

        $shifted = $afterF->withChat(new Chat(
            history: self::spaced([...$rows, Message::assistant('d')->withToolResults([ToolResult::ok('grep', 'd', 'call_d')])]),
            backend: new EchoBackend(),
        ));

        [$toggled] = $this->pressO($shifted);
        $this->assertTrue(
            $toggled->chat->isToolOutputExpanded('call_b'),
            'Ctrl+O opens the row that was focused, not the one its index now points at',
        );
        $this->assertFalse(
            $toggled->chat->isToolOutputExpanded('call_d'),
            'and a brand-newest arrival is NOT the target',
        );
        $this->assertSame(2, $toggled->toolWalkState['index'], 'the index follows the row');
        $this->assertSame('call_b', $toggled->toolWalkState['key']);
    }

    public function testCtrlFTypesNothingAndRaisesNothingOnAnIdleShell(): void
    {
        $app = $this->app([Message::user('hello')]);

        [$next, $cmd] = $this->pressF($app);

        $this->assertSame($app, $next, 'no rows, no cursor, no state change');
        $this->assertNull($cmd);
        $this->assertNull($next->toolWalkState);
        $this->assertSame('', $next->chat->inputBuf, 'the chord types nothing into the draft');
    }

    public function testFocusingUnderAModalIsRefused(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        [$withPalette] = $app->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertNotNull($withPalette->chat->palette(), 'fixture: the palette is up');

        [$refused, $cmd] = $this->pressF($withPalette);
        $this->assertNull($cmd);
        $this->assertNull($refused->toolWalkState, 'the chord reached the palette, not the cursor');
        $this->assertNotNull($refused->chat->palette(), 'and the palette rides on');
    }

    /**
     * v2:a11y-F1 parity with the mouse: a click on a docked Tools row names
     * the exact row, so the keyboard cursor settles there and the next
     * `Ctrl+O` answers the row the user last touched by ANY input. Driven
     * through the real chrome the way the drift observation drives
     * `mouse.side-row`: paint, read the published zone, press, release.
     */
    public function testAClickOnASideRowSettlesTheKeyboardCursor(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        $dock = \SugarCraft\Constraints\Dock\DockLayout::new('chat')
            ->withSlotAdded(\SugarCraft\Constraints\Dock\Side::Right, 'tools');
        [$docked] = $app->withDock($dock)->update(new WindowSizeMsg(160, 40));

        $click = static function (App $app): App {
            \SugarCraft\Code\Tui\Renderer::chromeScanner()->clear();
            (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);
            \SugarCraft\Code\Tui\Renderer::renderView($app, 160, 40);
            $zone = \SugarCraft\Code\Tui\Renderer::chromeScanner()
                ->get(Renderer::SIDE_ROW_ZONE_PREFIX . 'tools:call_old');
            self::assertNotNull($zone, 'fixture: the docked row is a click target');
            [$app] = $app->update(new \SugarCraft\Core\Msg\MouseClickMsg(
                $zone->startCol,
                $zone->startRow,
                \SugarCraft\Core\MouseButton::Left,
                \SugarCraft\Core\MouseAction::Press,
            ));
            [$app] = $app->update(new \SugarCraft\Core\Msg\MouseReleaseMsg(
                $zone->startCol,
                $zone->startRow,
                \SugarCraft\Core\MouseButton::Left,
                \SugarCraft\Core\MouseAction::Release,
            ));

            return $app;
        };

        $clicked = $click($docked);
        $this->assertNotNull($clicked->toolWalkState);
        $this->assertTrue($clicked->toolWalkState['settled']);
        $this->assertSame('call_old', $clicked->toolWalkState['key']);
        $this->assertTrue(
            $clicked->chat->isToolOutputExpanded('call_old'),
            'the click itself expanded the row it named',
        );

        [$collapsed] = $this->pressO($clicked);
        $this->assertFalse(
            $collapsed->chat->isToolOutputExpanded('call_old'),
            'and Ctrl+O answers that same row, not the newest',
        );
        $this->assertFalse(
            $collapsed->chat->isToolOutputExpanded('call_new'),
            'the newest row was never touched by either gesture',
        );
        \SugarCraft\Code\Tui\Renderer::chromeScanner()->clear();
    }

    public function testFirstPressKeepsChatsNewestExpansionByteIdentical(): void
    {
        $newest = ToolResult::ok('grep', 'b', 'call_new');
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([$newest]),
        ]);

        [$next, $cmd] = $this->pressO($app);

        $this->assertNull($cmd);
        $this->assertTrue($next->chat->isToolOutputExpanded('call_new'), 'the newest tool opens');
        $this->assertFalse($next->chat->isToolOutputExpanded('call_old'), 'and the walk has not moved yet');
        $this->assertNotNull($next->toolWalkState, 'the burst cursor is armed');
        $this->assertSame(0, $next->toolWalkState['index']);
    }

    public function testSecondPressWalksOneTranscriptRowOlder(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        [$first] = $this->pressO($app);
        [$second, $cmd] = $this->pressO($first);

        $this->assertNull($cmd);
        $this->assertTrue($second->chat->isToolOutputExpanded('call_new'), 'the newest row stays as the first press left it');
        $this->assertTrue($second->chat->isToolOutputExpanded('call_old'), 'the older row opens next');
        $this->assertSame(1, $second->toolWalkState['index']);
    }

    public function testTheWalkCyclesWhenTheTranscriptRunsOut(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_one')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_two')]),
            Message::assistant('c')->withToolResults([ToolResult::ok('grep', 'c', 'call_three')]),
        ]);

        [$a] = $this->pressO($app);            // newest (call_three)
        [$b] = $this->pressO($a);              // call_two
        [$c] = $this->pressO($b);              // call_one
        $this->assertSame(2, $c->toolWalkState['index']);

        [$d] = $this->pressO($c);              // wraps back to the newest row

        $this->assertSame(0, $d->toolWalkState['index'], 'the burst wraps to index 0');
        $this->assertFalse($d->chat->isToolOutputExpanded('call_three'), 're-opening the newest row collapses it again');
        $this->assertTrue($d->chat->isToolOutputExpanded('call_one'));
        $this->assertTrue($d->chat->isToolOutputExpanded('call_two'));
    }

    public function testThoughtsAreWalkedToo(): void
    {
        $olderThought = 'settled reasoning on the older row';
        $newestThought = 'settled reasoning on the newest row';
        $app = $this->app([
            Message::assistant('older', null, $olderThought)->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('newest', null, $newestThought)->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        // A thought plus its call is two settled items, so each row is a
        // folded activity group: the walk opens a group, then walks into it.
        [$a] = $this->pressO($app);
        $this->assertTrue($a->chat->isToolOutputExpanded('group.' . Renderer::thoughtKey($newestThought)), 'press 1 opens the newest group');
        [$a] = $this->pressO($a);
        $this->assertTrue($a->chat->isToolOutputExpanded(Renderer::thoughtKey($newestThought)), 'press 2 opens the newest unit (thought with its row, as Chat pairs them)');
        $this->assertTrue($a->chat->isToolOutputExpanded('call_new'));

        [$b] = $this->pressO($a);
        $this->assertTrue($b->chat->isToolOutputExpanded('group.' . Renderer::thoughtKey($olderThought)), 'press 3 opens the older group');
        [$b] = $this->pressO($b);

        $this->assertTrue($b->chat->isToolOutputExpanded(Renderer::thoughtKey($olderThought)), 'the older thought row opens on the walk');
        $this->assertTrue($b->chat->isToolOutputExpanded('call_old'), 'as one unit with its tool body');
        $this->assertTrue($b->chat->isToolOutputExpanded('call_new'), 'the newest unit stays where press 2 left it');
    }

    public function testHiddenRowsAndStepNarrationYieldNoWalkUnit(): void
    {
        // A step record carries the same thought its tool row shows, and a
        // hidden harness row may carry one the person never sees: neither
        // is a row the walk can land on, or a Ctrl+F press would light
        // nothing on screen.
        $app = $this->groupedApp([
            Message::user('go'),
            Message::assistant('Reading it.', null, 'step thought')
                ->withToolCalls([new ToolCall('grep', [], 'call_a')])
                ->withStepId('s_w_1')
                ->withUserVisible(false),
            Message::assistant('', null, 'step thought')->withToolResults([ToolResult::ok('grep', 'a', 'call_a')])->withStepId('s_w_1'),
            Message::assistant('', null, 'hidden thought')->withUserVisible(false),
            Message::assistant('Done.')->withStepId('s_w_2'),
        ]);

        $seen = [];
        for ($i = 0, $a = $app; $i < 4; $i++) {
            [$a] = $this->pressF($a);
            $seen[] = $a->focusedToolRowKeys();
        }

        $this->assertContains(['group.' . Renderer::thoughtKey('step thought')], $seen, 'the painted group is a unit');
        $this->assertNotContains([Renderer::thoughtKey('hidden thought')], $seen, 'a hidden row is never a unit');
        $this->assertNotContains([Renderer::thoughtKey('step thought')], $seen, 'the narration takes no unit of its own for its tool row\'s thought');
    }

    public function testAnIdleShellWithoutToolRowsIsANoOp(): void
    {
        $app = $this->app([Message::user('hi'), Message::assistant('hello')]);

        [$next, $cmd] = $this->pressO($app);

        $this->assertNull($cmd, 'the chord raises nothing');
        $this->assertSame($app, $next, 'and mutates nothing');
        $this->assertSame('', $next->chat->inputBuf, 'Ctrl+O never types an "o" into the input');
    }

    public function testAModalOnScreenDisarmsTheWalk(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        [$armed] = $this->pressO($app);          // walk cursor sits at index 0
        $this->assertSame(0, $armed->toolWalkState['index']);

        // With the command palette up, Ctrl+O belongs to Chat's palette arm,
        // never to the walk: the burst must not resume through the modal.
        [$withPalette] = $armed->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertNotNull($withPalette->chat?->palette(), 'fixture: the palette is open');

        [$next] = $this->pressO($withPalette);

        $this->assertNotNull($next->chat?->palette(), 'the palette rides out the chord');
        $this->assertSame(0, $next->toolWalkState['index'], 'the burst cursor froze — no older row opened through the modal');
        $this->assertFalse($next->chat->isToolOutputExpanded('call_old'), 'and the older transcript row is untouched');
    }

    // =========================================================================
    // W7-B: the paint seam's read of the cursor — which ROW KEYS the settled
    // cursor names. Nothing is visible yet; this is the contract the renderer
    // highlight will be fed.
    // =========================================================================

    public function testASettledCursorNamesItsRowsForThePaintSeam(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        $this->assertSame([], $app->focusedToolRowKeys(), 'no gesture yet, no rows named');

        [$afterF] = $this->pressF($app);
        $this->assertSame(['call_old'], $afterF->focusedToolRowKeys(), 'the cursor names the row it landed on');

        [$cycled] = $this->pressF($afterF);
        $this->assertSame(['call_new'], $cycled->focusedToolRowKeys(), 'and follows the cycle, unit for unit');
    }

    public function testABurstCursorNamesNoRowsUntilItSettles(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        [$walked] = $this->pressO($app);
        $this->assertNotNull($walked->toolWalkState, 'a live burst carries an index');
        $this->assertSame([], $walked->focusedToolRowKeys(), 'but nothing is FOCUSED — the paint seam stays dark');

        [$second] = $this->pressO($walked);
        $this->assertSame([], $second->focusedToolRowKeys(), 'the same one frame after walking older');
    }

    public function testAPaintSeamCursorGoesDarkWithItsRow(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ]);

        [$afterF] = $this->pressF($app);
        $this->assertSame(['call_old'], $afterF->focusedToolRowKeys());

        // The focused row leaves the transcript: the cursor decays (the
        // identity is the key, so an index fallback would PAINT a row nobody
        // picked) and the seam reads empty.
        $survivor = $afterF->withChat(new Chat(
            history: [Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')])],
            backend: new EchoBackend(),
        ));
        $this->assertNotNull($survivor->toolWalkState, 'the stale state rides along — same as before the paint seam existed');
        $this->assertSame([], $survivor->focusedToolRowKeys(), 'a cursor whose row is gone names nothing');
    }

    public function testAUnitNamesEveryRowItsToggleAnswers(): void
    {
        // One message, one thought, two results: the unit is the TOGGLE unit,
        // so the highlight must name all three rows — what the user sees lit
        // and what Ctrl+O opens can never disagree.
        $reasoning = 'weighing the options';
        $app = $this->app([
            Message::assistant('x')->withReasoning($reasoning)
                ->withToolResults([
                    ToolResult::ok('grep', 'a', 'call_b'),
                    ToolResult::ok('grep', 'c', 'call_c'),
                ]),
            Message::assistant('y')->withToolResults([ToolResult::ok('grep', 'd', 'call_new')]),
        ]);
        // Thought plus two calls fold into a group; opened, its member row
        // is a unit again, one past the group's own header.
        $app = $app->withChat($app->chat->toggleToolOutput('group.' . Renderer::thoughtKey($reasoning)));

        [$afterF] = $this->pressF($app);
        $this->assertSame(['group.' . Renderer::thoughtKey($reasoning)], $afterF->focusedToolRowKeys());
        [$afterF] = $this->pressF($afterF);
        $this->assertSame(
            [Renderer::thoughtKey($reasoning), 'call_b', 'call_c'],
            $afterF->focusedToolRowKeys(),
            'the settled unit is named whole, thought lead first',
        );
    }

    /**
     * A folded activity group is ONE unit: Ctrl+O's first press opens the
     * group (Chat's own newest-target rule), the next press walks INTO it —
     * its newest member first — and only then on to the older rows.
     */
    public function testABurstOpensTheNewestGroupThenWalksItsMembers(): void
    {
        $app = $this->groupedApp([
            Message::user('look'),
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'a', 'call_a')]),
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'b', 'call_b')]),
        ]);

        [$one] = $this->pressO($app);
        $this->assertTrue($one->chat->isToolOutputExpanded('group.call_a'), 'press 1 opens the folded group');
        $this->assertFalse($one->chat->isToolOutputExpanded('call_b'), 'and not the members inside it');

        [$two] = $this->pressO($one);
        $this->assertSame(1, $two->toolWalkState['index']);
        $this->assertTrue($two->chat->isToolOutputExpanded('call_b'), 'press 2 walks into the open group, newest member first');
        $this->assertFalse($two->chat->isToolOutputExpanded('call_a'));

        [$three] = $this->pressO($two);
        $this->assertTrue($three->chat->isToolOutputExpanded('call_a'), 'press 3 reaches the older member');
    }

    /** The settled cursor on a folded group names the group — the one row the summary paints. */
    public function testTheCursorOnAFoldedGroupNamesTheGroupRow(): void
    {
        $app = $this->groupedApp([
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'a', 'call_a')]),
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'b', 'call_b')]),
            Message::assistant('a reply'),
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'c', 'call_c')]),
        ]);

        [$afterF] = $this->pressF($app);
        $this->assertSame(['group.call_a'], $afterF->focusedToolRowKeys());

        [$afterO] = $this->pressO($afterF);
        $this->assertTrue($afterO->chat->isToolOutputExpanded('group.call_a'), 'Ctrl+O on the cursor opens exactly that group');
        $this->assertFalse($afterO->chat->isToolOutputExpanded('call_c'));
    }

    /** A call still running stays its own unit below a folded group, as it stays painted. */
    public function testARunningCallBelowAFoldedGroupKeepsItsOwnUnit(): void
    {
        $app = $this->groupedApp([
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'a', 'call_a')]),
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'b', 'call_b')]),
            Message::toolRunning(new \SugarCraft\Code\ToolCall('bash', ['command' => 'make'], 'call_live')),
        ]);

        [$afterF] = $this->pressF($app);
        $this->assertSame(['call_live'], $afterF->focusedToolRowKeys(), 'one older than the group header is the running call');
    }

    /** A burst that starts on an OPEN group does not toggle the row Chat just answered twice. */
    public function testABurstStartingOnAnOpenGroupWalksPastTheRowChatOpened(): void
    {
        $app = $this->groupedApp([
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'a', 'call_a')]),
            Message::assistant('')->withToolResults([ToolResult::ok('grep', 'b', 'call_b')]),
        ]);
        $app = $app->withChat($app->chat->toggleToolOutput('group.call_a'));

        [$one] = $this->pressO($app);
        $this->assertTrue($one->chat->isToolOutputExpanded('call_b'), 'press 1 is Chat\'s per-row newest inside the open group');
        [$two] = $this->pressO($one);
        $this->assertTrue($two->chat->isToolOutputExpanded('call_b'), 'press 2 leaves it open');
        $this->assertTrue($two->chat->isToolOutputExpanded('call_a'), 'and walks to the older member');
    }

    // =========================================================================
    // The paint's walk budget: the units list reads the whole history, and a
    // long session's history is megabytes of thoughts. A frame with no
    // settled cursor must not walk it at all, and a frame with one walks it at
    // most once — the docked Tools pane reads the frame's answer.
    // =========================================================================

    public function testAFrameWithNoSettledCursorNeverWalksTheTranscript(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ])->togglePaneDocking(Pane::Tools)->togglePaneDocking(Pane::Todo);
        [$walked] = $this->pressO($app);

        $walks = 0;
        RowWalkUnits::forgetForTesting();
        RowWalkUnits::observeWalksForTesting(function () use (&$walks): void {
            $walks++;
        });
        try {
            $app->view();
            $walked->view();
        } finally {
            RowWalkUnits::observeWalksForTesting(null);
        }

        $this->assertSame(0, $walks);
    }

    public function testASettledCursorWalksAtMostOncePerFrameAndNotAgainWhileTheTranscriptHolds(): void
    {
        $app = $this->app([
            Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_old')]),
            Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_new')]),
        ])->togglePaneDocking(Pane::Tools)->togglePaneDocking(Pane::Todo);
        [$afterF] = $this->pressF($app);

        $walks = 0;
        RowWalkUnits::forgetForTesting();
        RowWalkUnits::observeWalksForTesting(function () use (&$walks): void {
            $walks++;
        });
        try {
            $first = self::body($afterF->view());
            $this->assertSame(1, $walks, 'the first frame walks once, for the renderer and both Tools pane passes');
            $again = self::body($afterF->view());
            $this->assertSame(1, $walks, 'the next frame over the same transcript walks nothing');
            $this->assertSame($first, $again);

            $opened = $afterF->withChat($afterF->chat->toggleToolOutput('call_new'));
            $this->assertSame(['call_old'], $opened->focusedToolRowKeys());
            $this->assertSame(2, $walks, 'a changed expansion map is a new walk');
        } finally {
            RowWalkUnits::observeWalksForTesting(null);
        }
    }

    /**
     * Two sessions asked in turn — tabs switched back and forth on a
     * settled cursor — each keep their walk, rather than each frame
     * evicting the other's.
     */
    public function testTwoTranscriptsAskedInTurnEachKeepTheirWalk(): void
    {
        $one = new \SugarCraft\Code\Chat([Message::assistant('a')->withToolResults([ToolResult::ok('grep', 'a', 'call_one')])]);
        $other = new \SugarCraft\Code\Chat([Message::assistant('b')->withToolResults([ToolResult::ok('grep', 'b', 'call_other')])]);

        $walks = 0;
        RowWalkUnits::forgetForTesting();
        RowWalkUnits::observeWalksForTesting(function () use (&$walks): void {
            $walks++;
        });
        try {
            $first = RowWalkUnits::of($one);
            $second = RowWalkUnits::of($other);
            $this->assertSame(2, $walks);
            $this->assertSame($first, RowWalkUnits::of($one));
            $this->assertSame($second, RowWalkUnits::of($other));
            $this->assertSame(2, $walks, 'neither session walks again');
        } finally {
            RowWalkUnits::observeWalksForTesting(null);
        }
    }

    public function testTheMessageThoughtKeyIsTheTextsKey(): void
    {
        $msg = Message::assistant('')->withReasoning('weighing the options');

        $this->assertSame(Renderer::thoughtKey('weighing the options'), Renderer::messageThoughtKey($msg));
        $this->assertSame(Renderer::messageThoughtKey($msg), Renderer::messageThoughtKey($msg));
    }

    private static function body(string|\SugarCraft\Core\View $view): string
    {
        return $view instanceof \SugarCraft\Core\View ? $view->body : $view;
    }
}
