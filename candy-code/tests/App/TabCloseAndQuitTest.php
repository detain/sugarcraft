<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\DetachForegroundAgents;
use SugarCraft\Code\App\RuntimeNoticePumpMsg;
use SugarCraft\Code\App\Tabs\CloseOtherTabsMsg;
use SugarCraft\Code\App\Tabs\TabScopedMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\App\TranscriptFlushMsg;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tui\Window\WindowAttention;
use SugarCraft\Code\App\StatusMsg;
use SugarCraft\Code\App\Tabs\CloseTabMsg;
use SugarCraft\Code\App\Tabs\OpenTabMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Lang;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * P-TABS.e close/quit law: closing a BUSY tab is a two-press gesture naming
 * the same tab (first press only arms and says so; no clock expires the arm),
 * the deck never closes its last tab, closing the foreground moves away
 * first, and quitting with a busy background tab asks exactly once.
 */
final class TabCloseAndQuitTest extends TestCase
{
    private ProviderInterface $provider;

    protected function setUp(): void
    {
        $this->provider = $this->createMock(ProviderInterface::class);
    }

    private function idleClosingChat(): Chat
    {
        return new Chat(backend: new EchoBackend());
    }

    private function closingApp(bool $foregroundBusy): App
    {
        $app = App::new($this->provider, 'test-model')
            ->withChat($foregroundBusy
                ? new Chat(backend: new EchoBackend(), inFlight: true, generation: 1)
                : $this->idleClosingChat())
            ->withTabFactory(fn (?string $sessionId): Chat => $this->idleClosingChat());
        [$app] = $app->update(new WindowSizeMsg(100, 30));

        return $app;
    }

    public function testClosingABusyParkedTabArmsFirstAndClosesOnTheConfirmingPress(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        self::assertSame(2, $opened->deck?->count());

        [$armed, $armCmd] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertNull($armCmd);
        self::assertSame(2, $armed->deck?->count(), 'the first press must not remove the tab');
        self::assertSame('tab-1', $armed->pendingTabClose);
        self::assertSame(Lang::t('tabs.close_arm'), $armed->status);

        [$closed] = $armed->update(new CloseTabMsg('tab-1'));
        self::assertSame(1, $closed->deck?->count());
        self::assertFalse($closed->deck?->has('tab-1'));
        self::assertNull($closed->pendingTabClose);
        self::assertNull($closed->status, 'R4-TABARM: the confirming close takes its notice with it');
    }

    public function testADifferentTargetSpendsNothingOfTheArm(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$armed] = $opened->update(new CloseTabMsg('tab-1'));

        // Pressing to close ANOTHER tab does not spend tab-1's arm.
        [$otherArm] = $armed->update(new CloseTabMsg('tab-2'));
        self::assertSame(1, $otherArm->deck?->count());
        self::assertFalse($otherArm->deck?->has('tab-2'));
        self::assertTrue($otherArm->deck?->has('tab-1'));
        self::assertNull($otherArm->pendingTabClose);
    }

    /**
     * P1-6: on a long session one frame took over 3 s, so a wall-time
     * window measured in update() had expired by the time the confirming
     * press was handled, and that press only re-armed. The arm now holds
     * no clock, so a frame's length cannot expire it and the test needs no
     * sleep: it pins the clock-free shape, then runs real frames and loop
     * messages between the presses, which must not disarm a working tab.
     */
    public function testTheSecondPressIsHonoredAfterAFrameSlowerThanThreeSeconds(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$armed] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertSame('tab-1', $armed->pendingTabClose, 'the arm is the target alone: no clock to expire it');

        $slow = $armed;
        $slow->view();
        foreach ([new WindowSizeMsg(100, 30), new WindowSizeMsg(101, 30)] as $tick) {
            [$slow] = $slow->update($tick);
            $slow->view();
        }
        self::assertSame('tab-1', $slow->pendingTabClose, 'the busy tab stays armed across frames and ticks');

        [$closed] = $slow->update(new CloseTabMsg('tab-1'));
        self::assertSame(1, $closed->deck?->count(), 'the confirming press closes, however late it lands');
        self::assertFalse($closed->deck?->has('tab-1'));
        self::assertNull($closed->pendingTabClose);
    }

    public function testTheArmLapsesOnceTheArmedTabGoesIdle(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$armed] = $app->update(new OpenTabMsg());
        [$armed] = $armed->update(new KeyMsg(KeyType::Tab, ctrl: true));
        [$armed] = $armed->update(new CloseTabMsg());
        self::assertSame('tab-1', $armed->pendingTabClose);

        // Cancel the foreground turn the way a user does (Chat's Escape arm).
        $idle = $armed;
        for ($guard = 0; $guard < 4 && ($idle->chat?->inFlight ?? false); $guard++) {
            [$idle] = $idle->update(new KeyMsg(KeyType::Escape));
        }
        self::assertFalse($idle->chat?->inFlight ?? true, 'fixture: the turn was cancelled');
        self::assertNull($idle->pendingTabClose, 'an arm must not carry over to the next turn on that tab');
        self::assertNull($idle->status, 'R4-TABARM: and its notice lapses with it');
    }

    public function testClosingAnIdleTabTakesOnePress(): void
    {
        $app = $this->closingApp(foregroundBusy: false);
        [$opened] = $app->update(new OpenTabMsg());

        [$closed] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertSame(1, $closed->deck?->count());
        self::assertFalse($closed->deck?->has('tab-1'));
        self::assertNull($closed->pendingTabClose);
    }

    public function testTheDeckNeverClosesItsLastTab(): void
    {
        $app = $this->closingApp(foregroundBusy: false);

        [$after, $cmd] = $app->update(new CloseTabMsg());

        self::assertSame($app, $after, 'refusing the last tab changes nothing at all');
        self::assertNull($cmd);
        self::assertSame(1, $after->deck?->count());
    }

    public function testClosingTheBusyForegroundMovesAwayFirstThenRemoves(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        self::assertSame('tab-2', $opened->deck?->activeKey());
        // Move back to the busy tab so the close targets the FOREGROUND.
        [$back] = $opened->update(new KeyMsg(KeyType::Tab, ctrl: true));
        self::assertSame('tab-1', $back->deck?->activeKey());

        [$armed] = $back->update(new CloseTabMsg());
        self::assertSame('tab-1', $armed->pendingTabClose);

        [$closed] = $armed->update(new CloseTabMsg());
        self::assertSame(1, $closed->deck?->count());
        self::assertFalse($closed->deck?->has('tab-1'));
        self::assertSame('tab-2', $closed->deck?->activeKey());
        self::assertNull($closed->pendingTabClose);
        self::assertNull($closed->status, 'R4-TABARM: the move-away inside the press carries the notice, the close at its end drops it');
    }

    public function testQuitWithABusyBackgroundTabAsksExactlyOnce(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());

        [$warned, $warnCmd] = $opened->update(new QuitMsg());
        self::assertNull($warnCmd);
        self::assertTrue($warned->tabQuitWarned);
        self::assertSame(Lang::t('tabs.quit_arm'), $warned->status);
        self::assertSame(2, $warned->deck?->count(), 'the warning press forwards nothing');

        [$passed] = $warned->update(new QuitMsg());
        // Chat itself ignores QuitMsg (the real quit rides the Cmd channel),
        // so the second press still runs the untouched pre-deck route and
        // forwards nothing. R4-B deliberately flipped this pin's old model
        // identity: the warning row is ARM-TAGGED now, so the shared notice
        // expiry rebuilds the model on every event after it — identity here
        // was exactly the session-stickiness the owner's row 6 removed.
        // The observable law stands: same text, nothing forwarded, still spent.
        self::assertSame($warned->status, $passed->status);
        self::assertSame(Lang::t('tabs.quit_arm'), $passed->status, 'the second press still shows the warning, forwarded nothing');
        self::assertTrue($passed->tabQuitWarned);
    }

    public function testQuitWithNoBusyBackgroundGoesStraightThrough(): void
    {
        $app = $this->closingApp(foregroundBusy: false);
        [$opened] = $app->update(new OpenTabMsg());

        [$after] = $opened->update(new QuitMsg());

        self::assertFalse($after->tabQuitWarned);
        self::assertNotSame(Lang::t('tabs.quit_arm'), $after->status);
    }

    /**
     * R4-TABARM (ported from the read-only lane's ProofStickyTabNoticeTest,
     * flipped from PROOF-OF-STICKINESS to REGRESSION-AGAINST-IT): a tab
     * switch is the user leaving the tab the warning was about — the notice
     * dies with the arm on the same mutate that drops the arm.
     */
    public function testATabSwitchDropsTheArmNoticeWithTheArm(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$armed] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertSame(Lang::t('tabs.close_arm'), $armed->status, 'fixture: the arm row is on screen');

        [$switched] = $armed->update(new KeyMsg(KeyType::Tab, ctrl: true));

        self::assertNull($switched->pendingTabClose, 'the switch clears the arm state');
        self::assertNull($switched->status, 'R4-TABARM: right away, not on the next unrelated notice');
    }

    /**
     * R4-TABARM separation pin: "disappears after a little while" is counted
     * in dispatched messages, and it expires the TEXT only. The arm itself
     * stays clock-free (P1-6) — a confirming press after the fade still
     * closes the tab it was armed for.
     */
    public function testTheArmNoticeFadesAfterEventsWhileTheArmStaysHonored(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$armed] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertSame(Lang::t('tabs.close_arm'), $armed->status);

        $later = $armed;
        for ($i = 0; $i < 10; $i++) {
            [$later] = $later->update(new WindowSizeMsg(100, 30));
        }

        self::assertNull($later->status, 'R4-TABARM: the notice fades after a while of traffic');
        self::assertSame('tab-1', $later->pendingTabClose, 'the arm — the PERMISSION — outlives its text');

        [$closed] = $later->update(new CloseTabMsg('tab-1'));
        self::assertFalse($closed->deck?->has('tab-1'), 'a press after the fade still closes: message expiry is not arm expiry');
    }

    /**
     * R4-TABARM: a fresh arm rewrites the row even after a previous notice
     * for the same gesture faded — the expiry is per-write, not a one-shot
     * mute of the line.
     */
    public function testAFreshArmRewritesTheRowAfterTheOldNoticeFaded(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$armed] = $opened->update(new CloseTabMsg('tab-1'));

        $faded = $armed;
        for ($i = 0; $i < 10; $i++) {
            [$faded] = $faded->update(new WindowSizeMsg(100, 30));
        }
        self::assertNull($faded->status, 'fixture: the first notice faded, the arm still holds');

        // Abandon the arm with a switch (state+notice drop together), come
        // back, and arm again: the row lights up a second time.
        [$away] = $faded->update(new KeyMsg(KeyType::Tab, ctrl: true));
        [$back] = $away->update(new KeyMsg(KeyType::Tab, ctrl: true));
        [$rearmed] = $back->update(new CloseTabMsg('tab-1'));

        self::assertSame(Lang::t('tabs.close_arm'), $rearmed->status, 'the fresh arm rewrites the notice');
    }

    /**
     * R4-B: the quit warning rides the same notice ledger as the close and
     * chip rows — its TEXT fades after the event budget, while the spent
     * flag (the PERMISSION half: ask once per standing warning) stands, so
     * a press after the fade still goes straight through. Were the write
     * back to an untagged withStatus(), this reddens on the fade assert.
     */
    public function testTheQuitNoticeFadesAfterTrafficWhileTheSpentFlagStands(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$warned] = $opened->update(new QuitMsg());
        self::assertSame(Lang::t('tabs.quit_arm'), $warned->status, 'fixture: the warning row is on screen');

        $later = $warned;
        for ($i = 0; $i < 10; $i++) {
            [$later] = $later->update(new WindowSizeMsg(100, 30));
        }
        self::assertNull($later->status, 'R4-B: the quit row ages out like the close and chip rows do');
        self::assertTrue($later->tabQuitWarned, 'text expiry is not a re-ask: no gesture made the warning stale');

        [$passed] = $later->update(new QuitMsg());
        self::assertSame(2, $passed->deck?->count(), 'a press after the fade still goes straight through');
    }

    /**
     * R4-B: a successful close changes the deck under the user's hands —
     * the same gesture family that already drops the close and chip arms —
     * so it retires the quit warning: the spent flag resets and the tagged
     * row dies with it, and a later busy-background story is asked about
     * afresh. Without the reset at the close seat, the re-ask asserts here
     * would run straight through and redden.
     */
    public function testASuccessfulCloseRetiresTheQuitWarning(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$one] = $app->update(new OpenTabMsg());
        [$two] = $one->update(new OpenTabMsg());
        self::assertSame(3, $two->deck?->count(), 'fixture: tab-1 busy parked, tabs 2-3 idle');

        [$warned] = $two->update(new QuitMsg());
        self::assertTrue($warned->tabQuitWarned);
        self::assertSame(Lang::t('tabs.quit_arm'), $warned->status);

        [$closed] = $warned->update(new CloseTabMsg('tab-2'));
        self::assertFalse($closed->deck?->has('tab-2'), 'fixture: the idle background tab closed in one press');
        self::assertFalse($closed->tabQuitWarned, 'R4-B: the close retires the spent flag');
        self::assertNull($closed->status, 'R4-B: and the tagged quit row with it');

        [$again] = $closed->update(new QuitMsg());
        self::assertTrue($again->tabQuitWarned, 'a fresh busy-background story is warned about again');
        self::assertSame(Lang::t('tabs.quit_arm'), $again->status);
    }

    /**
     * R4-B: a tab switch is the user leaving the story the warning was
     * about — the path that already drops the close and chip arms now
     * retires the quit warning too, so coming back and pressing quit asks
     * again. The old row-stickiness shape would leave tabQuitWarned spent
     * and the second arm silently forward the quit; both asserts catch it.
     */
    public function testATabSwitchRetiresTheQuitWarning(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$warned] = $opened->update(new QuitMsg());
        self::assertSame(Lang::t('tabs.quit_arm'), $warned->status, 'fixture: the warning row is on screen');

        [$away] = $warned->update(new KeyMsg(KeyType::Tab, ctrl: true));
        self::assertFalse($away->tabQuitWarned, 'R4-B: the switch retires the spent flag');
        self::assertNull($away->status, 'R4-B: and the tagged row it carries');

        [$back] = $away->update(new KeyMsg(KeyType::Tab, ctrl: true));
        [$again] = $back->update(new QuitMsg());
        self::assertTrue($again->tabQuitWarned, 'R4-B: quit asks afresh after the gesture that retired the warning');
        self::assertSame(Lang::t('tabs.quit_arm'), $again->status);
    }

    /**
     * R4-B (review cure): clearArmedNotice() is OWNER-gated — it may drop
     * the status row only while one of the dying arms owns it. A plain
     * (foreign) notice written over an armed row SURVIVES every arm-death
     * path: the arm's PERMISSION dies, the user's other message stays on
     * the row. Were any clear site to null the row unconditionally, exactly
     * this test reddens.
     */
    public function testAPlainNoticeSurvivesEveryCloseArmDeathPath(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$armed] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertSame(Lang::t('tabs.close_arm'), $armed->status, 'fixture: the arm row is on screen');

        // Death path one: the confirming close itself.
        [$foreign] = $armed->update(new StatusMsg('plain notice'));
        self::assertSame('plain notice', $foreign->status, 'fixture: the plain write owns the row now');
        [$closed] = $foreign->update(new CloseTabMsg('tab-1'));
        self::assertFalse($closed->deck?->has('tab-1'), 'fixture: the arm died with the close');
        self::assertSame('plain notice', $closed->status, 'the close spends its own notice, not somebody else\'s');

        // Death path two: a tab switch abandoning the arm.
        [$switched] = $armed->update(new StatusMsg('plain notice'));
        [$away] = $switched->update(new KeyMsg(KeyType::Tab, ctrl: true));
        self::assertNull($away->pendingTabClose, 'fixture: the switch cleared the arm');
        self::assertSame('plain notice', $away->status, 'the switch drops the row it owns, not the plain notice');

        // Death path three: the armed tab lapsing to idle on its own.
        [$onto] = $armed->update(new KeyMsg(KeyType::Tab, ctrl: true));
        [$rearmed] = $onto->update(new CloseTabMsg());
        self::assertSame('tab-1', $rearmed->pendingTabClose, 'fixture: the busy foreground tab is armed afresh');
        [$plain] = $rearmed->update(new StatusMsg('plain notice'));
        $lapsed = $plain;
        for ($guard = 0; $guard < 4 && ($lapsed->chat?->inFlight ?? false); $guard++) {
            [$lapsed] = $lapsed->update(new KeyMsg(KeyType::Escape));
        }
        self::assertNull($lapsed->pendingTabClose, 'fixture: the lapse disarmed');
        self::assertSame('plain notice', $lapsed->status, 'the passive lapse clears only its own row');
    }

    /**
     * Every real launch streams replies, so the setting is on for a tab that
     * does nothing. It must not read as work: not in the strip, not to the
     * bulk close, not to the close or quit warnings.
     */
    public function testAnIdleTabWithRepliesStreamedIsNotBusy(): void
    {
        $chat = static fn (): Chat => (new Chat(backend: new EchoBackend()))->withStreaming(true);
        [$app] = App::new($this->provider, 'test-model')
            ->withChat($chat())
            ->withTabFactory(static fn (?string $sessionId): Chat => $chat())
            ->update(new WindowSizeMsg(100, 30));
        [$opened] = $app->update(new OpenTabMsg());
        self::assertTrue($opened->deck?->model('tab-1')?->streamingEnabled(), 'fixture: the setting is on');
        self::assertSame(WindowAttention::Idle, $opened->windowList()?->find('tab-1')?->attention);

        // Housekeeping routed to the parked tab does not make it look busy.
        [$opened] = $opened->update(new TabScopedMsg('tab-1', new TranscriptFlushMsg()));
        self::assertSame(WindowAttention::Idle, $opened->windowList()?->find('tab-1')?->attention);

        [$quit] = $opened->update(new QuitMsg());
        self::assertFalse($quit->tabQuitWarned, 'nothing runs, so quitting warns about nothing');

        [$closed] = $opened->update(new CloseTabMsg('tab-1'));
        self::assertFalse($closed->deck?->has('tab-1'), 'one press closes an idle tab');

        [$others] = $opened->update(new CloseOtherTabsMsg());
        self::assertSame(Lang::t('tabs.close_others_done', ['count' => 1]), $others->status);

        self::assertSame(Lang::t('tui.app.detach_idle'), DetachForegroundAgents::answer($chat()));
    }

    /** A finished turn stays marked unseen while later housekeeping passes through the parked tab. */
    public function testAnUnseenFinishSurvivesHousekeepingUntilTheTabIsVisited(): void
    {
        $app = $this->closingApp(foregroundBusy: true);
        [$opened] = $app->update(new OpenTabMsg());
        [$done] = $opened->update(new TabScopedMsg('tab-1', new AssistantMsg(Message::assistant('done'), 1)));
        self::assertSame(WindowAttention::Unseen, $done->windowList()?->find('tab-1')?->attention, 'fixture: the reply landed');

        foreach ([new TranscriptFlushMsg(), new RuntimeNoticePumpMsg(), new ToolEventPumpMsg()] as $msg) {
            [$done] = $done->update(new TabScopedMsg('tab-1', $msg));
        }
        self::assertSame(WindowAttention::Unseen, $done->windowList()?->find('tab-1')?->attention);

        [$visited] = $done->update(new KeyMsg(KeyType::Tab, ctrl: true));
        self::assertSame(WindowAttention::Idle, $visited->windowList()?->find('tab-1')?->attention);
    }
}
