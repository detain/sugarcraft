<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AnimatedCells;
use SugarCraft\Code\App\AnimationTickMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Chat\AnimationClock;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\View;

/** When the one animation clock ticks, how often, and when it does not. */
final class AnimationClockTest extends TestCase
{
    private float $now = 1000.0;

    /** @var \ArrayObject<int, array{0: int, 1: object}> */
    private \ArrayObject $inbox;

    private AgentLiveRegistry $live;

    protected function setUp(): void
    {
        $this->inbox = new \ArrayObject();
        $this->live = AgentLiveRegistry::of($this->inbox, fn (): float => $this->now);
    }

    protected function tearDown(): void
    {
        AgentLiveRegistry::setStaticSpinner(false);
        AnimatedCells::reset();
    }

    public function testItTicksTenTimesASecondWhileARunGoesAndNotInAParkedTab(): void
    {
        $chat = new Chat(backend: new EchoBackend(), liveToolEvents: $this->inbox);
        self::assertNull($chat->subscriptions(), 'nothing runs');

        $this->beat(SubAgentActivity::OP_STARTED, 1);
        self::assertSame(0.1, self::interval($chat->subscriptions(), AnimationClock::SUBSCRIPTION));
        self::assertNull($chat->subscriptions(parked: true), 'the tab in front ticks for all of them');

        AgentLiveRegistry::setStaticSpinner(true);
        self::assertSame(1.0, self::interval($chat->subscriptions(), AnimationClock::SUBSCRIPTION), 'with the spinner still only the seconds move');
    }

    public function testTheTurnsOwnPumpIsTheClockDuringATurn(): void
    {
        $this->beat(SubAgentActivity::OP_STARTED, 1);
        $subscriptions = (new Chat(backend: new EchoBackend(), inFlight: true, liveToolEvents: $this->inbox))->subscriptions();

        self::assertSame(AnimationClock::TICK_SECONDS, self::interval($subscriptions, 'code.tool-event-poll'));
        self::assertFalse($subscriptions?->has(AnimationClock::SUBSCRIPTION));
    }

    public function testAnEndedRunIsWaitedOutWithOneTick(): void
    {
        $this->beat(SubAgentActivity::OP_STARTED, 1);
        $this->beat(SubAgentActivity::OP_FINISHED, 2);
        $this->now += 3.0;
        $this->live->advance();

        self::assertEqualsWithDelta(7.05, self::interval(AnimationClock::arm(null, $this->live), AnimationClock::LINGER_SUBSCRIPTION), 0.001);
    }

    /** A `/bg` session or a shell has no run in the registry; its age on screen is what needs the clock. */
    public function testAnAgeOfRunningWorkOnScreenKeepsItGoing(): void
    {
        AnimatedCells::beginPaint($this->live);
        $view = new View(AnimatedCells::age(3, static fn (float $seconds): string => (int) $seconds . 's'));
        AnimatedCells::endPaint();
        AnimatedCells::resolve($view);

        self::assertTrue(AnimationClock::arm(null, $this->live)?->has(AnimationClock::SUBSCRIPTION));
    }

    public function testATickMovesTheClockAndNothingElse(): void
    {
        $chat = new Chat(backend: new EchoBackend(), liveToolEvents: $this->inbox);
        $this->now += 0.1;

        self::assertSame([$chat, null], $chat->update(new AnimationTickMsg()));
        self::assertSame($this->now, $this->live->now());
        self::assertSame(1, $this->live->spinnerFrame());
    }

    private function beat(string $op, int $seq): void
    {
        $this->live->apply(new SubAgentActivity($op, 'r1', 'explore', 'a task', $seq, '', parentCallId: 'call_1'));
    }

    private static function interval(?Subscriptions $subscriptions, string $id): ?float
    {
        foreach ($subscriptions?->all() ?? [] as $subscription) {
            if ($subscription->id === $id) {
                return $subscription->params['seconds'];
            }
        }

        return null;
    }
}
