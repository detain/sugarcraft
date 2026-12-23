<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Tests\Server\Support\EngineFixture;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * A finished run a client continues (`agents.message`) runs in a process of its
 * own, on the server's backend. It is still that session's run, so the tool
 * limits of the session's chat channel have to go with it.
 */
final class AgentFollowUpLimitsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/afl' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    #[TestWith(['plain notes', true])]
    #[TestWith(['agent:main:discord:group:g1', false])]
    public function testAContinuedRunIsHeldToTheLimitsOfItsSession(string $name, bool $runs): void
    {
        EngineFixture::limit($this->dir, ['deny' => ['probe']]);
        $marker = $this->dir . '/marker';
        $probe = self::probe($marker);
        $suspended = new SuspendedDelegations($this->dir . '/suspended');
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$probe], toolUniverse: [$probe]);
        $manager->register(RosterAgent::named('coder', ['probe'], maxTurns: 5));
        $engine = EngineBackend::new(new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'done'),
        ]), 'm')
            ->withoutHooks()
            ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions))
            ->withTools([$probe, (new TaskTool($manager, suspended: $suspended))->withTranscriptRoot($this->dir . '/subagents')]);
        $fixture = ProtocolFixture::new(arrange: EngineFixture::arrange($engine, ['agentManager' => $manager], $this->dir));

        try {
            $client = $fixture->client();
            $fixture->store->createSession('s', 'p', 'm', name: $name);
            $resumeId = $suspended->save('coder', [new UserMessage('look'), new AssistantMessage('looked')], 0);
            $beat = new SubAgentActivity(
                op: SubAgentActivity::OP_FINISHED,
                id: 'run-1',
                name: 'coder',
                task: 'look',
                seq: 1,
                tail: '',
                parentCallId: 'c0',
                outcome: SubAgentActivity::OUTCOME_COMPLETE,
                resumeId: $resumeId,
            );
            $host = $fixture->hub->open('s');
            $fixture->context->feedFor($host);
            $host->announce(SessionEvent::new(SessionEvent::SUBAGENT_FINISHED, $beat->toArray(), 's'));

            $answer = $client->call('agents.message', ['sessionId' => 's', 'agentId' => 'run-1', 'text' => 'once more']);
            self::assertSame('resuming', $answer['status']);

            $finished = static fn (): int => \count(array_filter(
                $host->events()?->since('s', 0) ?? [],
                static fn (array $row): bool => $row['type'] === SessionEvent::SUBAGENT_FINISHED,
            ));
            for ($i = 0; $i < 600 && $finished() < 2; $i++) {
                $fixture->run(0.05);
            }
            self::assertSame(2, $finished(), 'the continued run ended');
            self::assertSame($runs, is_file($marker));
        } finally {
            $fixture->tearDown();
        }
    }

    private static function probe(string $marker): Tool
    {
        return new class($marker) implements Tool {
            public function __construct(private readonly string $marker)
            {
            }

            public function name(): string
            {
                return 'probe';
            }

            public function description(): string
            {
                return 'touches a marker';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }

            public function execute(array $args): ToolResult
            {
                touch($this->marker);

                return new ToolResult((string) ($args['id'] ?? ''), 'touched');
            }
        };
    }
}
