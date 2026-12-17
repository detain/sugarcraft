<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundJobCount;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tests\Support\RosterAgent;

/**
 * #16 wiring: each paint sets the status bar's background-job count from the
 * chat, and resets it after, so a count never outlives the frame that owned it.
 * P1-8: the shells behind that count are observed once per poll period, not
 * once per paint.
 */
final class BackgroundJobCountTest extends TestCase
{
    private ?string $root = null;

    protected function tearDown(): void
    {
        Renderer::setBackgroundJobCount(0);
        if ($this->root !== null) {
            foreach (glob($this->root . '/*/*') ?: [] as $file) {
                @unlink($file);
            }
            foreach (glob($this->root . '/*') ?: [] as $dir) {
                @rmdir($dir);
            }
            @rmdir($this->root);
        }
        parent::tearDown();
    }

    public function testAChatWithNoBackgroundWorkCountsZero(): void
    {
        $chat = new Chat(history: [Message::user('hi')], backend: new EchoBackend());

        self::assertSame(0, $chat->backgroundJobCount());
    }

    /**
     * A timed-out session stays in the supervisor's active set, but nothing
     * will ever run in it again: it is not background work, and counting it
     * kept "1 bg" on the status bar for the life of the process.
     */
    public function testASettledSessionIsNotCountedAsBackgroundWork(): void
    {
        $supervisor = new BackgroundSupervisor();
        foreach (['s-run' => BackgroundSessionStatus::Running, 's-late' => BackgroundSessionStatus::TimedOut] as $id => $status) {
            $supervisor->addSession(new BackgroundSession(id: $id, name: $id, agent: RosterAgent::named('bg'), task: 't', workingDirectory: '/tmp', status: $status));
        }

        self::assertCount(2, $supervisor->activeSessions(), 'precondition: the supervisor still counts it active');
        self::assertSame(1, BackgroundJobCount::of($supervisor, null, null));
    }

    public function testAPaintSetsTheCountAndLeavesNoneBehind(): void
    {
        $chat = new Chat(history: [Message::user('hi')], backend: new EchoBackend(), rows: 30, cols: 100);
        Renderer::setBackgroundJobCount(5);

        $chat->view();

        self::assertSame(0, Renderer::publishedFrame()->backgroundJobCount(), 'the paint overwrites the stale count and resets it');
    }

    public function testAFinishedShellDropsOffAtTheNextPollNotTheNextPaint(): void
    {
        $registry = $this->registry();
        $id = (string) $registry->start('sleep 120', 'sleeper', [], 'mine')['shell']['id'];

        self::assertSame(1, BackgroundJobCount::of(null, $registry, 'mine', now: 100.0));
        $registry->stop($id, 'mine');
        self::assertNotSame('running', $registry->status($id, 'mine')['state'] ?? null);

        self::assertSame(1, BackgroundJobCount::of(null, $registry, 'mine', now: 101.0), 'a paint inside the period reads the observed count');
        self::assertSame(0, BackgroundJobCount::of(null, $registry, 'mine', now: 100.0 + BackgroundJobCount::REFRESH_SECONDS), 'the next period observes again');
    }

    public function testANewShellCountsOnTheNextPaint(): void
    {
        $registry = $this->registry();
        self::assertSame(0, BackgroundJobCount::of(null, $registry, 'mine', now: 100.0));

        $id = (string) $registry->start('sleep 120', 'sleeper', [], 'mine')['shell']['id'];
        try {
            self::assertSame(1, BackgroundJobCount::of(null, $registry, 'mine', now: 100.5), 'a changed id list is observed at once');
            self::assertSame(0, BackgroundJobCount::of(null, $registry, 'theirs', now: 100.5), 'counted per owner');
        } finally {
            $registry->stop($id, 'mine');
        }
    }

    private function registry(): BackgroundShellRegistry
    {
        $this->root = sys_get_temp_dir() . '/bjc-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700, true);

        return BackgroundShellRegistry::forSession('bjc-test', $this->root);
    }
}
