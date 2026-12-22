<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\Live\ActivityItem;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Host\BackgroundEvents;
use SugarCraft\Code\Host\SessionEvent as E;
use SugarCraft\Code\Host\TranscriptProjector;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\EventEnvelope;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Methods\ServerMethods;
use SugarCraft\Code\Protocol\Schema\EventSchemas;
use SugarCraft\Code\Protocol\Schema\MethodSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\ConnectionTarget;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunLease;

/**
 * Every event type and every read method there is, walked: neither a call that
 * waits for its answer, nor one that was refused, nor what was said when
 * refusing it reaches a client without the `approve` scope, and no directory
 * of the server reaches a viewer. Both walks are over the catalogues, and one
 * added later fails here until somebody says what it holds: an event because
 * nothing describes it ({@see sampleOf()}), a method because it is not listed
 * ({@see WALKED}).
 *
 * And once more for a viewer pinned to a session: nothing of another session
 * or of the project's own background work reaches it, wherever in a call it
 * puts the other one's id.
 */
final class ClientSightWalkTest extends TestCase
{
    use HomeSandboxTrait;

    /** What a waiting and a refused call would have done. */
    private const COMMAND = 'curl-the-secret-host';

    private const APPROVERS_NOTE = 'note-of-the-approver';

    private const SPOKEN = 'prose of the conversation';

    /** What another session, its background run and its schedule are about. */
    private const FOREIGN = 'business-of-another-session';

    /** A place that is neither below the project nor below the home. */
    private const ELSEWHERE = '/opt/owners-disk/shared';

    /**
     * The read methods the walk calls, and what each answers with. One that is
     * new belongs here, called so that it answers ({@see converse()} makes the
     * params it needs), before {@see ClientSight} may be believed to hold it.
     */
    private const WALKED = [
        'agents.list' => 'the running delegations, with the calls in their activity',
        'agents.subtree' => 'the same of one run and those below it',
        'agents.transcript' => 'every call of a delegated run and its result',
        'audio.status' => 'a transcription, by its job',
        'bg.list' => 'background sessions: prompt, directory, last line',
        'bg.output' => 'what a background session printed',
        'checkpoints.changes' => 'the files a turn changed, with their diffs',
        'checkpoints.list' => 'the points a session can go back to',
        'client.viewing' => 'nothing',
        'command.list' => 'names and descriptions',
        'context.sources' => 'instruction files by path, and the largest rows of the transcript',
        'files.changed' => 'file names',
        'files.diff' => 'a diff',
        'files.read' => 'a file of the project',
        'fs.search' => 'file names',
        'generate.status' => 'a picture or a video being made, by its job',
        'mcp.resources' => 'what the MCP servers offer',
        'media.fetch' => 'a stored picture or video',
        'memory.list' => 'notes',
        'memory.log' => 'the history of the notes',
        'memory.search' => 'notes',
        'permission.pending' => 'the questions that are open',
        'permission.rules' => 'the rules and grants, as patterns',
        'push.vapidKey' => 'a public key',
        'schedules.list' => 'the prompts that are sent at intervals',
        'server.health' => 'figures',
        'server.hello' => 'the root, the limits, and snapshots of the sessions resumed',
        'server.info' => 'versions and the root',
        'server.strings' => 'the texts of the interface',
        'session.children' => 'the runs it started, by their names and what they were asked',
        'session.export' => 'the transcript as one text',
        'session.get' => 'the transcript',
        'session.list' => 'titles, directories, and what a search was found in',
        'session.queue' => 'the prompts that wait',
        'session.received' => 'keys only their sender knows',
        'session.shares' => 'the links of the pages published',
        'session.subscribe' => 'the transcript, and the questions that are open',
        'session.unsubscribe' => 'nothing',
        'settings.get' => 'the settings, some of which are paths',
        'settings.schema' => 'their descriptions',
        'shells.list' => 'the command lines of shells in the background',
        'shells.output' => 'what one of them printed',
        'todo.get' => 'the agent\'s list',
        'tool.output' => 'the result of one call',
        'usage.rollup' => 'figures by session',
        'workflow.list' => 'names and descriptions',
        'workflow.runs' => 'runs, with a text made of rows',
        'workflow.status' => 'one run',
        'workflow.steps' => 'the steps of a run, with their calls',
        'workflow.transcript' => 'every call of a step and its result',
        'workspace.list' => 'the directories that are open',
    ];

    /**
     * The read methods that answer with an error here, and which: what they
     * read is not there, or not for a viewer. Said by name, so that one the
     * walk calls wrongly is not taken for one that keeps quiet.
     */
    private const REFUSED = [
        'audio.status' => 'voice_unconfigured',
        'generate.status' => 'job_not_found',
        'media.fetch' => 'media_artifact_not_found',
        'shells.output' => 'shells_unavailable',
        'workflow.status' => 'workflow_not_found',
        'workspace.list' => 'no_gateway',
    ];

    private ProtocolFixture $fixture;

    private WireClient $owner;

    private string $sessionId = '';

    private string $root = '';

    private string $home = '';

    private string $work = '';

    private string $run = '';

    private BackgroundSupervisor $supervisor;

    private ScheduleRegistry $schedules;

    private WorkflowEngine $engine;

    private WorkflowProgressJournal $journal;

    protected function setUp(): void
    {
        $this->home = \sys_get_temp_dir() . '/sight-walk-' . \bin2hex(\random_bytes(6));
        $this->useHomeSandbox($this->home);
        $this->work = $this->home . '/work';
        \mkdir($this->work . '/workflows', 0o700, true);
        \mkdir($this->home . '/.candy-code', 0o700, true);
        \mkdir($this->home . '/memory', 0o700, true);
        $this->run = 'plan-' . \bin2hex(\random_bytes(4)) . '-1';
        $this->supervisor = new BackgroundSupervisor(tempRoot: $this->work);
        $this->engine = new WorkflowEngine(new WorkflowRegistry($this->work . '/workflows'), new AgentWorkerPool(1));
        @\mkdir($this->engine->runRecordDirectory(), 0o700, true);
        $this->journal = WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run);
        $this->schedules = ScheduleRegistry::atPath($this->home . '/schedules.json');
        $this->fixture = ProtocolFixture::new(supervisor: $this->supervisor, workflows: $this->engine, memoryStore: new MemoryStore($this->home . '/memory'), schedules: $this->schedules);
        $this->root = (string) \realpath($this->fixture->root);
        $this->owner = $this->fixture->client('owner');
        $this->sessionId = $this->fixture->session($this->owner);
    }

    protected function tearDown(): void
    {
        WorkflowRunLease::release($this->engine->runRecordDirectory(), $this->run);
        $this->fixture->tearDown();
        foreach ([$this->run, 'walk-parent'] as $scope) {
            ProtocolFixture::removeTree((string) SubAgentTranscriptLog::defaultRoot() . '/' . $scope);
        }
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->home);
    }

    /** @return array<string, array{list<string>|null, string, bool}> */
    public static function readers(): array
    {
        return [
            'a viewer token' => [['read'], 'viewer', false],
            'a token without the approve scope' => [['read', 'write'], 'bearer', true],
        ];
    }

    /**
     * @dataProvider readers
     *
     * @param list<string> $scopes
     */
    public function testNoEventTypeTellsWhatACallNobodyAgreedToHolds(array $scopes, string $principal, bool $readsDirectories): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', $principal, $scopes, 'tok');
        $reader->hello();
        $reader->clear();

        foreach (EventType::all() as $type) {
            $sample = $this->sampleOf($type);
            self::assertNotNull($sample, "say in sampleOf() where {$type} can hold a call, a note or a directory");
            self::assertSame([], $this->invalid($type, $sample), "the sample of {$type}");
            $this->fixture->context->broadcast(EventEnvelope::server($type, $sample));
            $this->fixture->run(0.0);

            $heard = $reader->events($type);
            self::assertCount(1, $heard, $type);
            $data = $heard[0]['data'];
            self::assertNotSame([], $data, "{$type} is listed in ClientSight, so it says something");
            self::assertSame([], $this->invalid($type, $data), "{$type} is still what the schema says");
            $this->assertTells($data, $readsDirectories, $type);
        }
        $all = \json_encode($reader->received(), \JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString(self::SPOKEN, (string) $all, 'the conversation is passed on');
    }

    /** The same through the gateway, whose hosts answer it as the owner. */
    public function testARelayedEventIsCutForEachReaderAsItsOwnServersAre(): void
    {
        [$gateway, $other, $clients] = $this->gateway();
        try {
            $bytes = '';
            $clients['viewer']->toClient->on('data', static function (string $frame) use (&$bytes): void {
                $bytes .= $frame;
            });
            $relay = new \ReflectionMethod(Gateway::class, 'relay');
            foreach (EventType::all() as $type) {
                $sample = $this->sampleOf($type) ?? [];
                $payload = (string) \json_encode(['jsonrpc' => '2.0', 'method' => 'event', 'params' => ['type' => $type, 'data' => (object) $sample]], \JSON_UNESCAPED_SLASHES);
                $relay->invoke($gateway, $other, ['type' => $type], \str_replace($this->root, $other, $payload));
                $this->fixture->run(0.0);
                foreach (['viewer' => false, 'writer' => true] as $who => $readsDirectories) {
                    $heard = $clients[$who]->events($type);
                    self::assertCount(1, $heard, "{$type} to the {$who}");
                    $this->assertTells($heard[0]['data'], $readsDirectories, "{$type} to the {$who}", $other);
                    self::assertSame($readsDirectories ? $other : null, $heard[0]['root'] ?? null);
                }
            }
            self::assertStringContainsString(self::COMMAND, (string) \json_encode($clients['owner']->received()), 'the owner reads all of it');
            self::assertStringContainsString('"arguments":{}', $bytes);
            self::assertStringNotContainsString('"arguments":[]', $bytes, 'an object with nothing in it is still an object');
        } finally {
            $gateway->stop('test over');
        }
    }

    /** Which directories the server has is not learnt from how it refuses. */
    public function testAViewerIsToldTheSameOfARootThatExistsAndOneThatDoesNot(): void
    {
        [$gateway, $other, $clients] = $this->gateway();
        try {
            $refusals = [];
            foreach ([$other, $other . '/none', $this->root . '/../other', '', 7] as $root) {
                $refusals[] = $clients['viewer']->request('session.list', ['root' => $root])['error'];
            }
            self::assertSame('owner_only', $refusals[0]['data']['kind']);
            self::assertSame([$refusals[0]], \array_values(\array_unique($refusals, \SORT_REGULAR)));
            self::assertArrayHasKey('result', $clients['viewer']->request('session.list', ['root' => $this->root]), 'the root it is served from is no news');
            self::assertSame('forbidden', $clients['viewer']->request('fs.listDirs', ['root' => $other, 'path' => ''])['error']['data']['kind']);
            $writing = WireClient::open($gateway, 'gw-writing-viewer', 'viewer', ['read', 'write'], 'tok-vw');
            $writing->hello();
            foreach ([[], ['root' => $other]] as $where) {
                self::assertSame('owner_only', $writing->request('fs.listDirs', $where + ['path' => ''])['error']['data']['kind'], 'nor with a scope that lists directories');
            }
        } finally {
            $gateway->stop('test over');
        }
    }

    /** Every refusal the gateway makes itself is cut in one place, so a new one is as well. */
    public function testTheGatewayHasOneWayToRefuse(): void
    {
        $source = (string) \file_get_contents((string) (new \ReflectionClass(Gateway::class))->getFileName());
        self::assertSame(1, \substr_count($source, 'JsonRpc::error('), 'refuse() is the only one that writes an error');
        self::assertMatchesRegularExpression('/function refuse\([^{]*\{\s*\$this->send\([^;]*JsonRpc::error\([^;]*ClientSight::ofConnection\(\$connection\)->refusal\(/', $source);
    }

    /** A host takes its gateway for the owner, so the gateway says that its client is not. */
    public function testAnAnswerMadeOfRowsIsCutWhenTheGatewaySaysSo(): void
    {
        $this->converse();
        $session = ['sessionId' => $this->sessionId];
        foreach (ClientSight::MADE_OF_ROWS as $method) {
            $this->assertTells($this->owner->call($method, $session + ['withheld' => true]), true, $method);
        }
        self::assertStringContainsString(self::APPROVERS_NOTE, (string) \json_encode($this->owner->call('session.export', $session)));

        [$gateway, $other, $clients] = $this->gateway();
        try {
            $host = new Deferred();
            (new \ReflectionProperty(Gateway::class, 'starting'))->setValue($gateway, [$other => $host->promise()]);
            foreach (['viewer' => true, 'writer' => true, 'owner' => null] as $who => $withheld) {
                $params = (object) $session;
                (new \ReflectionMethod(Gateway::class, 'forward'))->invoke($gateway, $clients[$who]->connection, 7, $other, 'session.export', $params);
                self::assertSame($withheld, $params->withheld ?? null, $who);
            }
            $host->reject(new \RuntimeException("cannot start in {$other}"));
            $this->fixture->run(0.0);
            self::assertStringNotContainsString($other, (string) \json_encode($clients['viewer']->response(7), \JSON_UNESCAPED_SLASHES));
            self::assertStringContainsString($other, (string) \json_encode($clients['writer']->response(7), \JSON_UNESCAPED_SLASHES));
        } finally {
            $gateway->stop('test over');
        }
    }

    /** @return array{Gateway, string, array<string, WireClient>} a gateway, another project's root, and three clients that follow it */
    private function gateway(): array
    {
        $other = $this->fixture->dir . '/other';
        \mkdir($other, 0o700, true);
        $other = (string) \realpath($other);
        $gateway = Gateway::new($this->fixture->dispatcher, ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root), 'test', Loop::get(), $this->fixture->dir . '/run');
        $clients = [
            'owner' => WireClient::open($gateway, 'gw-owner'),
            'viewer' => WireClient::open($gateway, 'gw-viewer', 'viewer', ['read'], 'tok-v'),
            'writer' => WireClient::open($gateway, 'gw-writer', 'bearer', ['read', 'write'], 'tok-w'),
        ];
        $targets = [];
        foreach ($clients as $client) {
            $client->hello();
            $client->clear();
            $targets[$client->connection->id()] = new ConnectionTarget($client->connection, $this->fixture->dispatcher);
        }
        (new \ReflectionProperty(Gateway::class, 'rootClients'))->setValue($gateway, [$other => $targets]);

        return [$gateway, $other, $clients];
    }

    public function testAnEventOfAnUnlistedTypeReachesAReaderEmpty(): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', 'viewer', ['read'], 'tok');
        $reader->hello();
        $this->fixture->context->broadcast(EventEnvelope::server('brand.new', ['secret' => self::COMMAND]));
        $this->fixture->run(0.0);

        self::assertSame([], $reader->events('brand.new')[0]['data']);
        self::assertSame(['secret' => self::COMMAND], $this->owner->events('brand.new')[0]['data']);
    }

    /**
     * @dataProvider readers
     *
     * @param list<string> $scopes
     */
    public function testNoReadMethodTellsWhatACallNobodyAgreedToHolds(array $scopes, string $principal, bool $readsDirectories): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', $principal, $scopes, 'tok');
        $reader->hello();
        $params = $this->converse();

        $read = \array_values(\array_map(static fn (MethodSpec $spec): string => $spec->name, \array_filter(Dispatcher::methods()->all(), static fn (MethodSpec $spec): bool => $spec->scope === Scope::Read)));
        self::assertEqualsCanonicalizing(\array_keys(self::WALKED), $read, 'a read method nobody has described');

        $refused = [];
        foreach (Dispatcher::methods()->all() as $spec) {
            if ($spec->scope !== Scope::Read) {
                continue;
            }
            foreach ($params[$spec->name] ?? [['sessionId' => $this->sessionId]] as $n => $with) {
                // It is said once on a connection.
                $asks = $spec->name === 'server.hello' ? WireClient::open($this->fixture->dispatcher, "hello-{$n}", $principal, $scopes, 'tok') : $reader;
                $answer = $asks->request($spec->name, $with);
                if (isset($answer['error'])) {
                    $refused[$spec->name] = $answer['error']['data']['kind'] ?? $answer['error']['message'];
                }
                $this->assertTells($answer, $readsDirectories, $spec->name . ' ' . \json_encode($with));
            }
        }
        self::assertSame(self::REFUSED, $refused, 'the walk said nothing about one that is not listed');

        $this->assertTells($reader->received(), $readsDirectories, 'what was heard meanwhile');
        self::assertStringContainsString(self::COMMAND, (string) \json_encode($this->owner->call('session.get', ['sessionId' => $this->sessionId])), 'the owner reads it');
        self::assertStringContainsString(self::APPROVERS_NOTE, $this->owner->call('session.export', ['sessionId' => $this->sessionId])['content']);
    }

    public function testNoReadMethodTellsAPinnedViewerOfAnotherSession(): void
    {
        $params = $this->converse();
        $foreign = $this->another();
        // One of its sessions is a sub-agent's of the other session: its row has that one's id, and no more of it.
        $child = $this->fixture->store->createChildSession($foreign['session'], SessionKind::Subagent, 'explore', null, 'p', 'm', self::SPOKEN);
        $params['session.list'][] = ['search' => 'explore', 'nested' => true];
        $params['session.list'][] = ['search' => self::SPOKEN, 'nested' => true];
        $this->fixture->store->createSession('shelved', 'p', 'm', name: self::FOREIGN);
        $this->fixture->store->archive('shelved');
        array_push($params['session.list'], ['find' => self::FOREIGN, 'nested' => true], ['find' => self::FOREIGN, 'archived' => true], ['archived' => true]);
        $pins = [$this->sessionId, $child];
        $asking = [];
        $viewer = function (string $method, bool $greets = true) use (&$asking, $pins): WireClient {
            $asking[] = $client = WireClient::open($this->fixture->dispatcher, $method . '-' . \count($asking), 'viewer', ['read'], 'tok', $pins);
            if ($greets) {
                $client->hello();
            }

            return $client;
        };

        $told = $walked = [];
        foreach (\array_keys(self::WALKED) as $method) {
            $pinned = $viewer($method);
            // The gateway asks a pinned viewer to name its session in every call, a host of its own may be asked without.
            foreach ($params[$method] ?? [[]] as $with) {
                foreach ([$with, ['sessionId' => $this->sessionId] + $with] as $asked) {
                    $asks = $method === ServerMethods::HELLO ? $viewer($method, false) : $pinned;
                    $this->assertTellsNothingOf($method === 'session.list' ? \array_diff_key($foreign, ['session' => 1]) : $foreign, $asks->request($method, $asked), $method . ' ' . \json_encode($asked));
                }
            }
            // An id is not only the `sessionId` of a call: it may stand wherever the schema takes a text.
            foreach ($foreign as $id) {
                foreach ($this->placesFor($method, $id) as $place) {
                    foreach ([$place, $place + ($params[$method][0] ?? []), ['sessionId' => $this->sessionId] + $place + ($params[$method][0] ?? [])] as $asked) {
                        $asks = $method === ServerMethods::HELLO ? $viewer($method, false) : $pinned;
                        $answer = $asks->request($method, $asked);
                        self::assertNotSame('rate_limited', $answer['error']['data']['kind'] ?? null);
                        $this->assertTellsNothingOf(\array_diff($foreign, [$id, $method === 'session.list' ? $foreign['session'] : null]), $answer, $method . ' ' . \json_encode($asked));
                        $walked[$method][\implode(',', \array_keys($place))] = true;
                    }
                }
            }
            // Its session may be in another directory, whose host answers the gateway as the owner.
            if (\preg_match('/^(bg|schedules|server|workspace)\./', $method) === 0) {
                $sight = ClientSight::ofConnection($pinned->connection);
                $gateway = $this->fixture->client("gateway-{$method}");
                foreach ($params[$method] ?? [[]] as $with) {
                    $asked = ['sessionId' => $this->sessionId] + $sight->toldToAHost($method) + $with;
                    $answer = $sight->answer($method, $gateway->request($method, $asked)['result'] ?? null, $this->root);
                    $this->assertTellsNothingOf($method === 'session.list' ? \array_diff_key($foreign, ['session' => 1]) : $foreign, $answer, "{$method}, relayed " . \json_encode($asked));
                }
            }
            $named = $pinned->request($method, ['sessionId' => $foreign['session']] + ($params[$method][0] ?? []));
            self::assertSame($method === 'fs.listDirs' ? 'owner_only' : 'viewer_session_denied', $named['error']['data']['kind'] ?? null, $method);
            foreach ($params[$method] ?? [[]] as $with) {
                $told[$method] = ($told[$method] ?? false) || \str_contains((string) \json_encode($this->owner->request($method, $with)), self::FOREIGN);
            }
        }
        self::assertSame(['bg.list', 'permission.pending', 'schedules.list', 'session.list', 'session.shares', 'usage.rollup'], \array_keys(\array_filter($told)), 'the owner is told, so there was something to keep from the viewer');
        self::assertSame([true, true, true], [$walked[ServerMethods::HELLO]['resume'] ?? null, $walked['client.viewing']['sessionIds'] ?? null, $walked['client.viewing']['foreground'] ?? null], 'the keys of a map, the items of a list, a name of its own');

        // Following a session shows in what is heard later.
        $this->owner->clear();
        $this->fixture->backend->emit(new ToolStarted('later', 'Bash', ['command' => self::FOREIGN]));
        $this->fixture->run(0.08);
        self::assertStringContainsString(self::FOREIGN, (string) \json_encode($this->owner->events(E::TOOL_STARTED)));
        foreach ($asking as $client) {
            $heard = \array_filter($client->received(), static fn (array $frame): bool => !\array_key_exists('id', $frame));
            $this->assertTellsNothingOf($foreign, $heard, 'what was heard meanwhile');
        }
    }

    public function testNoEventTellsAPinnedViewerOfAnotherSession(): void
    {
        $foreign = $this->another();
        $own = $this->background($this->sessionId, 'port it');
        $pinned = WireClient::open($this->fixture->dispatcher, 'pinned', 'viewer', ['read'], 'tok', [$this->sessionId]);
        $pinned->hello();

        $about = [];
        foreach (EventType::all() as $type) {
            foreach ([[$this->sessionId, $own, 1], [$foreign['session'], $foreign['bg'], 0], [$foreign['session'], $foreign['nobodys'], 0]] as [$sessionId, $bgId, $heard]) {
                $sample = $this->sampleOf($type) ?? [];
                $names = \array_intersect_key(['id' => $sessionId, 'sessionId' => $sessionId, 'bgId' => $bgId], $sample);
                if (EventType::scope($type) !== EventType::SCOPE_SERVER) {
                    // Sent to those who follow the session, which nobody follows who may not see it.
                    continue;
                }
                if ($names === []) {
                    $heard = 1;
                }
                $about[$type] = \array_keys($names);
                $pinned->clear();
                $this->fixture->context->broadcast(EventEnvelope::server($type, $names + $sample));
                $this->fixture->run(0.0);
                self::assertCount($heard, $pinned->events($type), "{$type} " . \json_encode($names));
            }
        }
        self::assertSame([[], [], []], [$about[EventType::SERVER_TICK], $about[EventType::SERVER_SHUTDOWN], $about[EventType::SERVER_OVERFLOW]]);
        self::assertCount(3, \array_filter($about, static fn (array $names): bool => $names === []), 'an event about no session is everybody\'s: say so here, or name its session');
        self::assertSame('viewer_session_denied', $pinned->request('session.subscribe', ['sessionId' => $foreign['session']])['error']['data']['kind']);
    }

    public function testACallThatRanIsReadInFull(): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', 'viewer', ['read'], 'tok');
        $reader->hello();
        $reader->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->converse();

        $started = \array_column(\array_column($reader->events('tool.started'), 'data'), null, 'toolCallId');
        self::assertSame([[], true], [$started['ran']['arguments'], $started['ran']['withheld']], 'nobody could know then that it would run');
        $finished = \array_column(\array_column($reader->events('tool.finished'), 'data'), null, 'toolCallId');
        self::assertSame(['command' => 'date'], $finished['ran']['arguments']);
        self::assertSame('Tuesday', $finished['ran']['content']);
        self::assertSame('Permission denied', $finished['refused']['content']);
        self::assertSame('Permission denied', $finished['refused']['denial']['reason']);

        $rows = $reader->call('session.get', ['sessionId' => $this->sessionId])['messages'];
        $results = \array_column(\array_merge(...\array_column($rows, 'toolResults')), null, 'id');
        self::assertSame(['command' => 'date'], $results['ran']['arguments']);
        self::assertSame(['Bash', []], [$results['refused']['description'], $results['refused']['arguments']]);
        self::assertStringContainsString('Tuesday', $reader->call('session.export', ['sessionId' => $this->sessionId, 'format' => 'json'])['content']);
        self::assertSame('Permission denied', $reader->call('tool.output', ['sessionId' => $this->sessionId, 'toolCallId' => 'refused'])['content']);

        $log = \array_column($reader->call('agents.transcript', $this->agent())['items'], 'args', 'callId');
        self::assertSame(['sub-ran' => ['command' => 'pwd'], 'sub-refused' => [], 'sub-waits' => []], $log);
    }

    /** A file written whole is not sent a second time when the call finishes. */
    public function testALongCallIsNotRepeatedWhenItFinishes(): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', 'viewer', ['read'], 'tok');
        $reader->hello();
        $reader->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->turn();
        $long = ['path' => 'a.txt', 'content' => \str_repeat('x', TranscriptProjector::MAX_EVENT_ARGUMENT_BYTES)];
        $this->fixture->backend->emit(new ToolStarted('long', 'Write', $long));
        $this->fixture->backend->emit(new ToolFinished('long', 'Write', new ToolResult('long', 'written')));
        $this->fixture->run(0.05);

        self::assertArrayNotHasKey('arguments', $reader->events('tool.finished')[0]['data']);
        $rows = $reader->call('session.get', ['sessionId' => $this->sessionId])['messages'];
        self::assertSame($long, \array_merge(...\array_column($rows, 'toolResults'))[0]['arguments'], 'the row has it');
    }

    /** What a refusal's data and message say is cut like an answer. */
    public function testARefusalIsCutToo(): void
    {
        $refusal = RpcError::of(ErrorCode::Conflict, "{$this->root}/a.txt and " . self::ELSEWHERE . '/b.json are gone', 'already_resolved', [
            'root' => $this->root,
            'files' => [self::ELSEWHERE . '/b.json'],
            'resolved' => ['reply' => 'reject', 'note' => self::APPROVERS_NOTE],
        ]);
        $viewer = WireClient::open($this->fixture->dispatcher, 'v', 'viewer', ['read'], 'tok');
        $seen = ClientSight::ofConnection($viewer->connection)->refusal($refusal, $this->root);
        self::assertSame('a.txt and …/b.json are gone', $seen->getMessage());
        self::assertSame(['kind' => 'already_resolved', 'files' => ['…/b.json'], 'resolved' => ['reply' => 'reject']], ['kind' => $seen->kind] + \array_diff_key($seen->data, ['kind' => true]));

        $writer = WireClient::open($this->fixture->dispatcher, 'w', 'bearer', ['read', 'write'], 'tok-w');
        $seen = ClientSight::ofConnection($writer->connection)->refusal($refusal, $this->root);
        self::assertSame($refusal->getMessage(), $seen->getMessage());
        self::assertSame(['reply' => 'reject'], $seen->data['resolved']);
        self::assertSame($refusal, ClientSight::ofConnection($this->owner->connection)->refusal($refusal, $this->root));
    }

    /**
     * The params of $method with $id in each place its schema takes a text:
     * as a value, as an item of a list, as a key of a map and as a value in
     * an object.
     *
     * @return list<array<string, mixed>>
     */
    private function placesFor(string $method, string $id): array
    {
        $takesText = static fn (array $node): bool => \in_array('string', (array) ($node['type'] ?? []), true) && !isset($node['enum']) || isset($node['$ref']) || isset($node['oneOf']);
        $places = [];
        foreach ((array) (MethodSchemas::params($method)?->toArray()['properties'] ?? []) as $name => $node) {
            $node = (array) $node;
            $within = \array_filter((array) ($node['properties'] ?? []), static fn (mixed $of): bool => $takesText((array) $of));
            if ($name === 'sessionId') {
                // Refused by the dispatcher, which the walk asks for by itself.
                continue;
            }
            if ($takesText($node)) {
                $places[] = [$name => $id];
            } elseif (isset($node['items']) && $takesText((array) $node['items'])) {
                $places[] = [$name => [$id]];
            } elseif ($within !== []) {
                $places[] = [$name => \array_fill_keys(\array_keys($within), $id)];
            } elseif (\is_array($node['additionalProperties'] ?? null)) {
                $places[] = [$name => [$id => 0]];
            }
        }

        return $places;
    }

    // ── what there is to tell ──────────────────────────────────────────

    private function turn(): void
    {
        $this->owner->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->owner->call('session.send', ['sessionId' => $this->sessionId, 'text' => self::SPOKEN]);
        $this->fixture->run();
    }

    /**
     * A turn with a call that ran, one that was refused with a note, a
     * delegated run, and a question that is open; a background session and a
     * workflow beside it.
     *
     * @return array<string, list<array<string, mixed>>> the parameters each read method is walked with, where the session's id is not enough
     */
    private function converse(): array
    {
        \file_put_contents($this->root . '/a.txt', 'first');
        $git = 'git -C ' . \escapeshellarg($this->root) . ' -c user.name=t -c user.email=t@example.test ';
        \exec("{$git}init --quiet 2>&1 && {$git}add a.txt 2>&1 && {$git}commit --quiet --no-gpg-sign -m first 2>&1");
        \file_put_contents($this->root . '/a.txt', self::SPOKEN);
        \file_put_contents($this->home . '/.candy-code/config.json', '{"includes":["' . self::ELSEWHERE . '/team.json"]}');
        $this->turn();
        $backend = $this->fixture->backend;
        $backend->emit(new ToolStarted('ran', 'Bash', ['command' => 'date']));
        $backend->emit(new ToolFinished('ran', 'Bash', new ToolResult('ran', 'Tuesday')));
        $backend->emit(new ToolStarted('refused', 'Bash', ['command' => self::COMMAND . ' 1']));
        $backend->emit(new ToolFinished('refused', 'Bash', ToolResult::denied('refused', DenialKind::Refused, self::APPROVERS_NOTE)));

        $log = SubAgentTranscriptLog::forRun('walk-parent', 'sub-1');
        $log->user(self::SPOKEN);
        $log->toolCall('sub-ran', 'Bash', ['command' => 'pwd']);
        $log->toolResult('sub-ran', 'Bash', true, 'here');
        $log->toolCall('sub-refused', 'Bash', ['command' => self::COMMAND . ' 2']);
        $log->toolResult('sub-refused', 'Bash', false, DenialKind::Refused->value . ' ' . self::APPROVERS_NOTE);
        $log->toolCall('sub-waits', 'Bash', ['command' => self::COMMAND . ' 3']);
        $backend->emit(new ToolStarted('task', 'Task', ['prompt' => self::COMMAND . ' 4']));
        $backend->emit($this->beat('sub-1', $log->path()));

        $this->background($this->sessionId, 'port it');
        WorkflowRunLease::acquire($this->engine->runRecordDirectory(), $this->run);
        $this->journal->runStarted($this->run, 'release', ['port'], $this->sessionId);
        $this->journal->stage('port', 'running');
        $step = SubAgentTranscriptLog::forRun($this->run, 'step-a');
        $step->user('port');
        $step->toolCall('w1', 'Bash', ['command' => self::COMMAND . ' 5']);
        $this->journal->agentStarted('step-a', 'port', $step->path(), new StepLabel('port', 'docs'));

        $backend->ask('waits', 'Bash', ['command' => self::COMMAND . ' 6']);
        $this->fixture->run(0.08);

        $session = ['sessionId' => $this->sessionId];
        $run = $session + ['runId' => $this->run];
        $steps = $this->owner->call('workflow.steps', $run);
        $job = $session + ['jobId' => 'none'];

        return [
            'session.list' => [[], ['query' => self::COMMAND], ['query' => self::SPOKEN]],
            'session.export' => [$session, $session + ['format' => 'json'], $session + ['format' => 'text', 'limit' => 65536]],
            'session.subscribe' => [$session, $session + ['mode' => 'narration'], $session + ['afterSeq' => 0]],
            'server.hello' => [['protocol' => 1, 'client' => ['name' => 'walk', 'version' => '1'], 'resume' => [$this->sessionId => 0]]],
            'tool.output' => [$session + ['toolCallId' => 'ran'], $session + ['toolCallId' => 'refused']],
            'agents.transcript' => [$this->agent()],
            'workflow.steps' => [$run],
            'workflow.transcript' => [$run + ['stepId' => $steps['items'][0]['stepId']]],
            'workflow.status' => [['workflowId' => 'none']],
            'checkpoints.changes' => [$session + ['messageId' => $this->owner->call('session.get', $session)['messages'][0]['id']]],
            'audio.status' => [$job],
            'generate.status' => [$session + ['jobId' => \str_repeat('0', 16)]],
            'usage.rollup' => [$session + ['scope' => 'session'], ['scope' => 'all']],
            'media.fetch' => [$session + ['artifactId' => 'none.png']],
            'shells.output' => [$session + ['shellId' => 'none']],
            'memory.search' => [['query' => 'port']],
            'fs.search' => [['query' => 'a']],
            'files.read' => [$session + ['path' => 'a.txt']],
            'files.diff' => [$session + ['path' => 'a.txt']],
            'session.received' => [$session + ['keys' => ['k']]],
            'bg.output' => [['bgId' => $this->owner->call('bg.list')['items'][0]['bgId'] ?? '']],
        ];
    }

    /**
     * Another session beside the one of the walk, with a question open, a
     * background run it started and one no session started, each with its
     * question, and schedules.
     *
     * @return array{session: string, bg: string, nobodys: string}
     */
    private function another(): array
    {
        $session = $this->fixture->session($this->owner);
        $this->owner->call('session.rename', ['sessionId' => $session, 'name' => self::FOREIGN]);
        $this->schedules->add(new Schedule('loop-1', 900, self::FOREIGN, persisted: false, sessionId: $session));
        $this->schedules->add(new Schedule('nightly', 900, self::FOREIGN, root: $this->root));

        $this->owner->call('session.subscribe', ['sessionId' => $session]);
        $this->owner->call('session.send', ['sessionId' => $session, 'text' => self::FOREIGN]);
        $this->fixture->run();
        $this->owner->call('session.share', ['sessionId' => $session]);
        $this->fixture->store->appendUsageRecord($session, Usage::new(8, 0.1), self::FOREIGN);
        $this->fixture->backend->ask('their-call', 'Bash', ['command' => self::FOREIGN]);
        $this->fixture->run(0.08);
        self::assertSame([$session], \array_column($this->owner->call('permission.pending', ['sessionId' => $session])['items'], 'sessionId'));

        $foreign = ['session' => $session, 'bg' => $this->background($session, self::FOREIGN), 'nobodys' => $this->background(null, self::FOREIGN)];
        $ipc = [];
        foreach ([$foreign['bg'], $foreign['nobodys']] as $n => $bgId) {
            $ipc[$bgId] = ['bufferPath' => "{$this->work}/{$bgId}" . BackgroundSupervisor::IPC_FILE_BUFFER_SUFFIX, 'socketPath' => '', 'pid' => 0, 'inboxKeyId' => ''];
            \file_put_contents("{$this->work}/{$bgId}.ask", \json_encode([
                'askId' => \str_repeat((string) $n, 16), 'askToken' => \str_repeat('a', 32), 'toolCallId' => 'c', 'tool' => 'Bash', 'arguments' => ['command' => self::FOREIGN],
                'reason' => 'runs it', 'source' => 'gate', 'mode' => 'default', 'options' => ['once', 'reject'], 'requestedAt' => \date('c'),
            ]) . "\n");
        }
        (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))->setValue($this->supervisor, $ipc);

        return $foreign;
    }

    private function background(?string $parent, string $task, string $directory = self::ELSEWHERE . '/tree'): string
    {
        $id = 'sess_20261222000000_' . \bin2hex(\random_bytes(4));
        $this->supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'Port it',
            agent: new Agent(name: 'coder', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: $task,
            workingDirectory: $directory,
            status: BackgroundSessionStatus::Running,
            tags: $parent === null ? [] : [BackgroundSession::PARENT_TAG_PREFIX . $parent],
        ));

        return $id;
    }

    /** @return array<string, string> */
    private function agent(): array
    {
        return ['sessionId' => $this->sessionId, 'agentId' => 'sub-1'];
    }

    private function beat(string $id, string $log): SubAgentActivity
    {
        $beat = SubAgentActivity::fromArray([
            'v' => SubAgentActivity::VERSION, 'op' => SubAgentActivity::OP_STARTED, 'id' => $id, 'name' => 'coder', 'task' => 'port it', 'seq' => 1,
            'tail' => '-> Bash: ' . self::COMMAND . ' 7', 'tokens' => 1, 'cost' => 0.0, 'lines' => 1, 'model' => 'm', 'context' => 1,
            'calls' => [
                ['id' => 'x1', 'label' => 'Bash ' . self::COMMAND . ' 8', 'state' => 'running', 'at' => 1],
                ['id' => 'x2', 'label' => 'Bash date', 'state' => SubAgentActivity::CALL_OK, 'at' => 1],
            ],
            'parentCallId' => 'task', 'parentAgentId' => null, 'description' => 'port it',
            'items' => [['t' => ActivityItem::TOOL_STARTED, 'callId' => 'x1', 'tool' => 'Bash', 'summary' => self::COMMAND . ' 9'], ['t' => ActivityItem::TEXT, 'delta' => self::SPOKEN]],
            'stats' => [], 'outcome' => '', 'error' => null, 'resumeId' => null, 'transcriptLog' => $log, 'parentSessionId' => 'walk-parent',
            'childSessionId' => null, 'askedModel' => null, 'workflowRunId' => null, 'workflowJournal' => self::ELSEWHERE . '/wf/run.jsonl',
        ]);
        self::assertNotNull($beat);

        return $beat;
    }

    /**
     * The data of an event of $type with a call, a note and a directory
     * wherever the server puts one; null for a type nobody has described.
     *
     * @return array<string, mixed>|null
     */
    private function sampleOf(string $type): ?array
    {
        $place = self::ELSEWHERE . '/tree';
        $bg = [
            'bgId' => 'b1', 'name' => 'Port it', 'task' => 'port it', 'status' => 'running', 'agent' => 'coder', 'model' => 'm', 'tags' => [],
            'workingDirectory' => $this->root . '/packages/core', 'createdAt' => '2026-12-22', 'completedAt' => null, 'tokensUsed' => 0, 'costUsd' => 0.0,
            'error' => "cannot start in {$place}/x", 'outputBytes' => 0, 'forkedSessionId' => null, 'adopted' => false,
        ];
        $ask = [
            'askId' => 'a1', 'toolCallId' => 'c1', 'tool' => 'Bash', 'arguments' => ['command' => self::COMMAND], 'reason' => 'runs ' . self::COMMAND,
            'options' => ['once', 'reject'], 'diff' => '+' . self::COMMAND, 'choices' => [self::COMMAND], 'alwaysScope' => ['pattern' => self::COMMAND],
        ];
        $settled = ['askId' => 'a1', 'reply' => 'reject', 'note' => self::APPROVERS_NOTE];

        return match ($type) {
            E::MESSAGE_CREATED => ['messageId' => 'm1', 'role' => 'user', 'content' => self::SPOKEN],
            E::SESSION_STATUS => ['status' => 'busy'],
            E::TURN_STARTED, E::TURN_STOPPING => ['turnId' => 't1'],
            E::TURN_STEP => ['step' => 1, 'maxSteps' => 2],
            E::TURN_STEERED => ['steerId' => 's1'],
            E::TURN_QUEUED => ['queueId' => 'q1', 'text' => self::SPOKEN, 'position' => 1],
            E::TURN_DEQUEUED => ['queueId' => 'q1', 'reason' => 'sent'],
            E::TURN_COMPLETED => ['stopReason' => 'end_turn'],
            E::ASSISTANT_DELTA, E::REASONING_DELTA => ['partId' => 'p1', 'text' => self::SPOKEN, 'offset' => 0],
            EventType::ASSISTANT_NARRATION => ['partId' => 'p1', 'tail' => self::SPOKEN],
            E::ASSISTANT_COMPLETED => ['content' => self::SPOKEN, 'lengthStopped' => false, 'stepsTruncated' => false],
            E::TOOL_STARTED => ['toolCallId' => 'c1', 'name' => 'Bash', 'arguments' => ['command' => self::COMMAND]],
            E::TOOL_FINISHED => [
                'toolCallId' => 'c1', 'name' => 'Bash', 'isError' => true, 'content' => 'Permission denied: ' . self::APPROVERS_NOTE, 'arguments' => ['command' => self::COMMAND],
                'diff' => '+' . self::COMMAND, 'denial' => ['kind' => 'Refused', 'reason' => 'Permission denied: ' . self::APPROVERS_NOTE],
            ],
            // Its call was agreed to before it runs.
            E::TOOL_PROGRESS => ['toolCallId' => 'c1', 'name' => 'Bash', 'seq' => 1, 'tail' => 'x', 'truncated' => false, 'tailBudget' => 1],
            E::TOOL_CLIENT_CALL => ['callId' => 'c1', 'registrationId' => 'r1', 'name' => 'client__x', 'arguments' => ['q' => 1], 'deadlineAt' => 1],
            E::PERMISSION_REQUESTED => $ask,
            EventType::PERMISSION_ASKED => ['sessionId' => 's1'] + $ask,
            E::PERMISSION_RESOLVED => $settled,
            EventType::PERMISSION_SETTLED => ['sessionId' => 's1', 'bgId' => 'b1'] + $settled,
            E::SUBAGENT_STARTED, E::SUBAGENT_PROGRESS, E::SUBAGENT_FINISHED => \array_diff_key($this->beat('sub-1', $this->home . '/agents/sub-1.jsonl')->toArray(), ['askedModel' => true]),
            E::WORKFLOW_PROGRESS => [
                'runId' => 'r1',
                'run' => ['runId' => 'r1', 'name' => 'release', 'status' => 'failed', 'stages' => [['name' => 'port', 'status' => 'failed', 'round' => 1, 'error' => "{$place}/x is gone"]]],
                'steps' => [],
            ],
            E::USAGE_UPDATED => ['step' => 1],
            E::TODO_UPDATED => ['items' => [['content' => 'port it', 'status' => 'pending']]],
            E::SPEND_CAP_BREACHED => ['calls' => 1, 'spent' => 1.0, 'cap' => 1.0],
            E::COMPACTION_COMPLETED => ['kind' => 'llm', 'before' => 2, 'after' => 1],
            E::TRANSCRIPT_REWRITTEN => ['reason' => 'clear'],
            E::PROMPT_SUGGESTED => ['text' => self::SPOKEN, 'generation' => 1],
            E::CONTEXT_CHANGED => ['reason' => 'model'],
            EventType::SESSION_CREATED, EventType::SESSION_UPDATED => ['cwd' => $this->root] + $this->fixture->context->summaryOf($this->sessionId),
            EventType::SESSION_DELETED => ['id' => 's1'],
            BackgroundEvents::STARTED, BackgroundEvents::COMPLETED => $bg,
            BackgroundEvents::STATUS => ['bgId' => 'b1', 'status' => 'running', 'previous' => 'pending'],
            EventType::SERVER_TICK => ['now' => 1, 'turnsRunning' => 0],
            EventType::SERVER_SHUTDOWN => ['reason' => 'stop', 'graceSeconds' => 1.0],
            EventType::SERVER_OVERFLOW => ['dropped' => 1, 'action' => 'resubscribe'],
            default => null,
        };
    }

    // ── how it is judged ───────────────────────────────────────────────

    /** @param array<string, string> $foreign */
    private function assertTellsNothingOf(array $foreign, mixed $told, string $where): void
    {
        $text = (string) \json_encode($told, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        foreach ([self::FOREIGN, ...\array_values($foreign)] as $secret) {
            $at = \strpos($text, $secret);
            self::assertFalse($at, "{$where} tells {$secret}: " . \substr($text, \max(0, (int) $at - 120), 260));
        }
    }

    private function assertTells(mixed $told, bool $readsDirectories, string $where, ?string $root = null): void
    {
        $text = (string) \json_encode($told, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        // The words of a search are the reader's own.
        $hidden = [self::COMMAND, self::APPROVERS_NOTE];
        if (!$readsDirectories) {
            \array_push($hidden, $root ?? $this->root, $this->fixture->root, $this->home, self::ELSEWHERE);
        }
        foreach ($hidden as $secret) {
            $at = \strpos($text, $secret);
            self::assertFalse($at, "{$where} tells {$secret}: " . \substr($text, \max(0, (int) $at - 120), 260));
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function invalid(string $type, array $data): array
    {
        $schema = EventSchemas::data($type) ?? self::fail("no schema for {$type}");
        foreach (['arguments', 'stats'] as $map) {
            // The wire client decodes an empty object as an empty list.
            if (($data[$map] ?? null) === []) {
                $data[$map] = new \stdClass();
            }
        }

        return ProtocolSchema::errors($data, $schema);
    }
}
