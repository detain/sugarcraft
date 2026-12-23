<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/** The log a sub-agent of an incognito session is watched by goes when the run is over, however it ended. */
final class IncognitoRunLogsTest extends TestCase
{
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testItIsReadToItsEndAndThenRemoved(bool $incognito, bool $cancelled): void
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry());
        $fixture = ProtocolFixture::new(agentManager: $manager);
        $log = null;
        try {
            $client = $fixture->client();
            $sessionId = $fixture->session($client, ['ephemeral' => $incognito]);
            $client->call('session.subscribe', ['sessionId' => $sessionId]);
            $fixture->run();
            $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'delegate it']);
            $log = SubAgentTranscriptLog::forRun($sessionId, 'run_1');
            $log->user('fix it');
            $beat = static fn (string $op, string $outcome = ''): SubAgentActivity => new SubAgentActivity($op, 'run_1', 'coder', 'fix it', 1, '', parentCallId: 'c1', outcome: $outcome, transcriptLog: $log->path(), parentSessionId: $sessionId);
            $fixture->backend->emit($beat(SubAgentActivity::OP_STARTED));
            $fixture->run();
            self::assertFalse($manager->unkeptRuns()->waiting());
            if ($cancelled) {
                $client->call('session.cancel', ['sessionId' => $sessionId]);
            } else {
                $fixture->backend->emit($beat(SubAgentActivity::OP_FINISHED, SubAgentActivity::OUTCOME_COMPLETE));
            }
            $fixture->run();

            $read = $client->call('agents.transcript', ['sessionId' => $sessionId, 'agentId' => 'run_1']);
            self::assertNotSame([], $read['items'] ?? [], 'a client reads the end of it after it was told');
            self::assertSame($incognito, $manager->unkeptRuns()->waiting());
            $manager->unkeptRuns()->drop();
            self::assertSame(!$incognito, is_file($log->path()));
        } finally {
            $fixture->tearDown();
            if ($log !== null && is_file($log->path())) {
                unlink($log->path());
                rmdir(\dirname($log->path()));
            }
        }
    }
}
