<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels\Support;

use PHPUnit\Framework\Assert;
use React\EventLoop\Loop;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Bundles\Bundle;
use SugarCraft\Code\Channels\ChannelRegistry;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\Serve;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Tests\Server\Support\EngineFixture;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\SharedLoopResidue;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\Write;

/**
 * Everything between a chat platform and the model, with nothing replaced in
 * between: the installed bundle comes through the trust gate, the registry
 * starts it as the serve does, on the host calls the serve hands it, and the
 * session it opens has a real engine and permission gate. Only the platform
 * and the model are stand-ins.
 *
 * HOME must be a sandbox: the bundle's settings and credentials are read from
 * there.
 */
abstract class ChatChain
{
    /** Ends a wait for something that is not going to happen. */
    private const GIVE_UP_AFTER_SECONDS = 20;

    protected ChannelRegistry $registry;

    /** @var \Closure(): array{ChannelRegistry, array<string, mixed>} */
    private readonly \Closure $boot;

    private readonly ProtocolFixture $fixture;

    /** @var list<string> what the channel logged */
    private array $log = [];

    /** @var resource held while a turn has to go on */
    private $turnLock;

    /** @param array<string, string> $files under the project root */
    protected function __construct(string $bundle, PermissionGate $gate, array $files)
    {
        $configDir = Bootstrap::trustedConfigDirPath();
        $lockFile = $configDir . '/turn.lock';
        $lock = fopen($lockFile, 'c');
        Assert::assertIsResource($lock);
        $this->turnLock = $lock;

        $engine = EngineBackend::new(new ScriptedProvider([ChainModel::holdingAt($lockFile)]), 'm')->withPermissionGate($gate);
        $this->fixture = ProtocolFixture::new(arrange: static function ($workspace, string $root) use ($engine, $files) {
            foreach ($files as $path => $content) {
                file_put_contents($root . '/' . $path, $content);
            }

            return EngineFixture::arrange($engine->withTools([new Bash($root), new Read($root), new Write($root)]))($workspace, $root);
        });

        $installed = Bundle::fromDir(InstalledBundle::dir($bundle), 'user');
        Assert::assertNotNull($installed);
        $boot = $this->boot = function () use ($installed, $bundle, $configDir): array {
            $registry = ChannelRegistry::new();
            $buckets = $registry->boot(
                [$installed],
                [$bundle],
                ChannelsStore::new(),
                $this->fixture->root,
                Loop::get(),
                function (string $line): void {
                    $this->log[] = $line;
                },
                null,
                static fn (string $name): array => match ($name) {
                    'candy-discord' => Bootstrap::channelsDiscordSettings(),
                    'candy-msteams' => Bootstrap::channelsMsteamsSettings(),
                },
                $configDir,
                Serve::channelHostFactory($this->fixture->dispatcher, Loop::get()),
            );

            return [$registry, $buckets];
        };
        [$first] = $boot();
        Assert::assertSame([], $first->startedNames(), 'a bundle nobody has seen yet is only listed');
        [$this->registry, $buckets] = $boot();
        Assert::assertSame([], [...$buckets['quarantined'], ...$buckets['refusals']]);
        Assert::assertCount(1, $this->registry->startedNames());
        $this->fixture->dispatcher->start();
    }

    /** Let the hub close every idle session to make room, as it does past `server.maxOpenSessions`. */
    public function crowdOut(): void
    {
        $this->untilNothingRuns();
        $hub = $this->fixture->hub;
        $old = $hub->openSessionIds();
        Assert::assertNotSame([], $old);
        while (array_intersect($hub->openSessionIds(), $old) !== []) {
            $hub->create();
        }
        $this->fixture->run();
    }

    /** Close every session, as `session.close` of another client does. */
    public function closeSessions(): void
    {
        $this->untilNothingRuns();
        $client = $this->fixture->client('another');
        foreach ($this->fixture->hub->openSessionIds() as $id) {
            $client->call('session.close', ['sessionId' => $id]);
        }
        $client->close();
        Assert::assertSame([], $this->fixture->hub->openSessionIds());
    }

    /** Stop the bot and the sessions, and start both again on what they have stored. */
    public function restart(): void
    {
        $this->registry->disposeAll();
        $this->fixture->hub->closeAll();
        [$this->registry] = ($this->boot)();
        Assert::assertCount(1, $this->registry->startedNames());
    }

    /** Send what $who writes in $where, to the bot. */
    abstract protected function say(string $who, string $text, string $where): void;

    /**
     * What the bot has written in $where, oldest first; an approval is no text.
     *
     * @return list<string>
     */
    abstract protected function texts(string $where): array;

    /** The directory of the project the sessions work in. */
    public function path(string $name): string
    {
        return $this->fixture->root . '/' . $name;
    }

    /** Let a turn that says `hold the line` wait until {@see release()}. */
    public function hold(): void
    {
        Assert::assertTrue(flock($this->turnLock, \LOCK_EX));
    }

    public function release(): void
    {
        flock($this->turnLock, \LOCK_UN);
    }

    /**
     * Run the loop until $condition answers something true, and return that.
     *
     * @template T
     * @param \Closure(): T $condition
     * @return T
     */
    public function until(\Closure $condition, string $what): mixed
    {
        $deadline = hrtime(true) + self::GIVE_UP_AFTER_SECONDS * 1_000_000_000;
        while (!($answer = $condition())) {
            if (hrtime(true) > $deadline) {
                Assert::fail("Waited in vain for {$what}.\n" . $this->report());
            }
            $this->fixture->run(0.005);
        }

        return $answer;
    }

    /** Wait for a text in $where that contains $part, the first after the $skip oldest, and return it. */
    public function hear(string $part, string $where, int $skip = 0): string
    {
        return $this->until(function () use ($part, $where, $skip): ?string {
            foreach (\array_slice($this->texts($where), $skip) as $text) {
                if (str_contains($text, $part)) {
                    return $text;
                }
            }

            return null;
        }, "\"{$part}\" in {$where}");
    }

    public function untilATurnRuns(): void
    {
        $this->until(fn (): bool => $this->isWorking(), 'a turn');
    }

    public function untilNothingRuns(): void
    {
        $this->until(fn (): bool => !$this->isWorking(), 'the sessions to finish');
    }

    /**
     * Wait until everything said so far is dealt with, also what nobody is
     * told of. The bot writes in one place in order, so what it had left to
     * write there is there once it has answered a later message.
     */
    public function settle(string $where): void
    {
        $this->untilNothingRuns();
        $ping = 'ping ' . bin2hex(random_bytes(3));
        $this->say('alice', $ping, $where);
        $this->hear($ping, $where);
        $this->untilNothingRuns();
    }

    public function close(): void
    {
        flock($this->turnLock, \LOCK_UN);
        $this->registry->disposeAll();
        $this->fixture->tearDown();
        // The child of a stopped turn is let go at the engine's next look.
        for ($i = 0; $i < 250 && SharedLoopResidue::census()['timers'] > 0; $i++) {
            $this->fixture->run(0.02);
        }
    }

    /** What the platform was sent, for the message of a failure. */
    abstract protected function report(): string;

    /** @return list<string> */
    protected function log(): array
    {
        return $this->log;
    }

    private function isWorking(): bool
    {
        foreach ($this->fixture->hub->openSessionIds() as $id) {
            $session = $this->fixture->hub->get($id);
            if ($session !== null && ($session->isBusy() || $session->queued() !== [])) {
                return true;
            }
        }

        return false;
    }
}
