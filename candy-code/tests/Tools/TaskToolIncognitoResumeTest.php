<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\UnkeptRuns;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\RunsOutsideAnyRepoTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;

/**
 * An incognito session may resume a run of a session that is kept. Nothing of
 * it is left behind there: neither in the log of that run, nor in what the
 * kept session resumes the run from.
 */
final class TaskToolIncognitoResumeTest extends TestCase
{
    use RunsOutsideAnyRepoTrait;

    private const DAEMON_ID = 'sess_20261223010101_cafe0009';

    private string $base;
    private SuspendedDelegations $store;
    private ScriptedProvider $provider;

    protected function setUp(): void
    {
        $this->enterDirectoryOutsideAnyRepo();
        $this->base = sys_get_temp_dir() . '/sc_task_incognito_' . bin2hex(random_bytes(6));
        $this->store = new SuspendedDelegations($this->base . '/store');
        mkdir($this->base . '/store', 0o700, true);
        $this->provider = new ScriptedProvider([
            new CompleteResponse(content: 'the kept report'),
            new CompleteResponse(content: 'the incognito report'),
            new CompleteResponse(content: 'the next report'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->leaveDirectoryOutsideAnyRepo();
        foreach ([...glob($this->base . '/store/*') ?: [], ...glob($this->base . '/logs/*/*') ?: []] as $file) {
            unlink($file);
        }
        foreach ([...glob($this->base . '/logs/*') ?: [], $this->base . '/logs', $this->base . '/store', $this->base] as $directory) {
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function resumers(): iterable
    {
        yield 'in the session' => ['incog-1'];
        yield 'in the daemon of a background run' => [self::DAEMON_ID];
    }

    #[DataProvider('resumers')]
    public function testItGoesOnInACopyOfItsOwn(string $session): void
    {
        $first = $this->delegate('kept-1', []);
        $kept = $this->logs('kept-1')[0];
        $before = (string) file_get_contents($kept);
        UnkeptRuns::inherit('incog-1', self::DAEMON_ID);

        $second = $this->delegate($session, ['resume' => $first, 'prompt' => 'a secret question']);

        self::assertSame($before, file_get_contents($kept), 'nothing is written there');
        self::assertSame([$kept], $this->logs('kept-1'));
        [$own] = $this->logs($session);
        self::assertStringStartsWith($before, (string) file_get_contents($own), 'its view shows the run from its start');
        self::assertStringContainsString('a secret question', (string) file_get_contents($own));
        self::assertTrue(UnkeptRuns::isUnkeptLog($own));

        self::assertNotSame($first, $second);
        self::assertStringNotContainsString('a secret question', serialize($this->store->load($first)), 'the kept session resumes its own run');

        $third = $this->delegate($session, ['resume' => $second, 'prompt' => 'another question']);
        self::assertSame($second, $third, 'from now on it is a run of its own');
        self::assertSame([$own], $this->logs($session));
        self::assertStringContainsString('another question', (string) file_get_contents($own));
    }

    /** What an incognito session began it goes on with, and so does its background run. */
    public function testItsOwnRunKeepsItsLog(): void
    {
        UnkeptRuns::inherit('incog-1', self::DAEMON_ID);
        $first = $this->delegate('incog-1', []);
        [$log] = $this->logs('incog-1');

        self::assertSame($first, $this->delegate(self::DAEMON_ID, ['resume' => $first, 'prompt' => 'go on']));
        self::assertSame([], $this->logs(self::DAEMON_ID));
        self::assertStringContainsString('go on', (string) file_get_contents($log));
    }

    public function testASessionThatIsKeptGoesOnWithTheSameLog(): void
    {
        $first = $this->delegate('kept-1', []);
        [$log] = $this->logs('kept-1');

        self::assertSame($first, $this->delegate('kept-2', ['resume' => $first, 'prompt' => 'go on']));
        self::assertSame([], $this->logs('kept-2'));
        self::assertStringContainsString('go on', (string) file_get_contents($log));
    }

    /**
     * Run the agent for $session.
     *
     * @param array<string, string> $call
     *
     * @return string the id it can be resumed by
     */
    private function delegate(string $session, array $call): string
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [], toolUniverse: []);
        $manager->register(RosterAgent::named('coder', []));
        $result = (new TaskTool($manager, suspended: $this->store))
            ->withEngine(EngineBackend::new($this->provider, 'm')->withoutHooks()->withTools([])->withSessionId($session))
            ->withTranscriptRoot($this->base . '/logs')
            ->execute($call + ['description' => 'Look', 'prompt' => 'look at it', 'agent' => 'coder']);
        self::assertFalse($result->isError(), $result->content());
        self::assertSame(1, preg_match('/"resume": "([0-9a-f]{16})"/', $result->content(), $m), $result->content());

        return $m[1];
    }

    /** @return list<string> */
    private function logs(string $session): array
    {
        return glob(SubAgentTranscriptLog::directoryFor($session, $this->base . '/logs') . '/*.jsonl') ?: [];
    }
}
