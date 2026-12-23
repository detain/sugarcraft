<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server\Support;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Channels\ChannelToolPolicyService;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Host\EventLog;

/**
 * Puts a real {@see EngineBackend} under a {@see ProtocolFixture}, for a test
 * that has to see a tool, a gate or a command really decide: pass the closure
 * as the fixture's `arrange`.
 */
final class EngineFixture
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $workspace named {@see WorkspaceContext::new()} arguments beside the fixture's own
     * @param string|null $channelsDir a directory whose `channels.json` limits the sessions of the bundle `candy-discord`
     * @return \Closure(WorkspaceContext, string): WorkspaceContext
     */
    public static function arrange(EngineBackend $engine, array $workspace = [], ?string $channelsDir = null): \Closure
    {
        return static function (WorkspaceContext $fixture, string $root) use ($engine, $workspace, $channelsDir): WorkspaceContext {
            $arranged = WorkspaceContext::new(...[
                'root' => $root,
                'sessionStore' => $fixture->sessionStore,
                'backend' => $engine->withRoot($root),
                'permissionGate' => $engine->permissionGate(),
                ...$workspace,
            ]);
            foreach ([TurnRunner::class, TurnController::class, TranscriptStore::class, EventLog::class] as $id) {
                $service = $fixture->service($id);
                $arranged = $service === null ? $arranged : $arranged->withService($id, $service);
            }

            return $channelsDir === null ? $arranged : $arranged->withService(
                ChannelToolPolicyService::class,
                ChannelToolPolicyService::forStore(ChannelsStore::new(static fn (): string => $channelsDir), ['candy-discord']),
            );
        };
    }

    /** Limit every session of the channel `discord`, or only of its $group, to $tools in $dir's `channels.json`. */
    public static function limit(string $dir, array $tools, ?string $group = null): void
    {
        $limits = ['tools' => $tools];
        $channel = $group === null ? $limits : ['groups' => [$group => $limits]];
        file_put_contents($dir . '/channels.json', json_encode(['channels' => ['candy-discord|discord' => $channel]], JSON_THROW_ON_ERROR));
    }
}
