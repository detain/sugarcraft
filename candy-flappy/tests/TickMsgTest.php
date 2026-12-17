<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Kind;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Flappy\Bird;
use SugarCraft\Flappy\Game;
use SugarCraft\Flappy\TickMsg;

use SugarCraft\Flappy\Tests\Support\UsesHermeticConfig;

/**
 * STEP-39 (flappy-035): the old legs instantiated an empty class and asked
 * the reflection whether it was itself — true for any class by construction.
 * TickMsg's actual contract is the cadence chain that mints it: Game's
 * 'game-tick' subscription fires it every Game::TICK_SECONDS, which is
 * 1/Bird::TICKS_PER_SEC. These reads pin that triple, so a constant drift
 * at either end (or a produce closure returning anything else) reddens here.
 */
final class TickMsgTest extends TestCase
{
    use UsesHermeticConfig;

    public function testImplementsMsgInterface(): void
    {
        $this->assertInstanceOf(Msg::class, new TickMsg());
    }

    public function testIsFinalClass(): void
    {
        $reflection = new \ReflectionClass(TickMsg::class);
        $this->assertTrue($reflection->isFinal());
    }

    public function testTheCadenceConstantsAgreeAtThirtyTicksPerSecond(): void
    {
        // The shipped figure is a contract with the physics: Bird's spring
        // integrates at Spring::fps(TICKS_PER_SEC) and the loop timer fires
        // at TICK_SECONDS — the two must stay exact reciprocals, and 30 is
        // the advertised frame rate (usage text, README).
        $this->assertSame(30, Bird::TICKS_PER_SEC);
        $this->assertSame(1 / Bird::TICKS_PER_SEC, Game::TICK_SECONDS);
    }

    public function testTheLiveGameSubscribesTheTickThatProducesIt(): void
    {
        // A flapped board is live, so subscriptions() carries the chain;
        // reading the Subscription is the observable the Program arms its
        // timer from — id, kind, interval and the produced Msg.
        [$game, ] = Game::start(static fn (int $max): int => 0, $this->hermeticConfigDir())
            ->update(new KeyMsg(KeyType::Space));
        $subs = $game->subscriptions();
        $this->assertNotNull($subs, 'a live board must carry the tick chain');

        $tick = null;
        foreach ($subs->all() as $subscription) {
            if ($subscription->id === Game::TICK_SUBSCRIPTION) {
                $tick = $subscription;
            }
        }
        $this->assertNotNull($tick, 'the chain must carry the game-tick id');
        $this->assertSame(Kind::Tick, $tick->kind);
        $this->assertSame(Game::TICK_SECONDS, $tick->params['seconds'], 'the armed interval is the cadence contract');
        $this->assertInstanceOf(TickMsg::class, ($tick->produce)());
    }

    public function testAFrozenBoardStandsTheTickChainDown(): void
    {
        // The other half of the source contract: with no subscription a
        // TickMsg can never arrive, so the ready card (started === false)
        // must not burn a 30 Hz timer.
        $game = Game::start(static fn (int $max): int => 0, $this->hermeticConfigDir());
        $this->assertNull($game->subscriptions(), 'the ready card must carry no tick source');
    }
}
