<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\RunTranscripts;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Host\SessionRuns;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunLease;

/**
 * What a session started, from its cards, its stored rows and the workflow
 * records together: every run once, the ones still going first.
 */
final class SessionRunsTest extends TestCase
{
    private string $dir;

    private EnhancedSessionStore $store;

    private SessionRuns $runs;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/cc-session-runs-' . \bin2hex(\random_bytes(6));
        foreach (['', '/cards', '/logs', '/workflows'] as $sub) {
            \mkdir($this->dir . $sub, 0o700);
        }
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->store->createSession('s1', 'p', 'm', name: 'the parent');
        $this->runs = SessionRuns::new($this->store, $this->dir . '/workflows', $this->dir . '/cards', $this->dir . '/logs');
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    public function testTheRunsStillGoingComeFirstThenTheNewest(): void
    {
        $this->card('old-running', ['startedAt' => 10]);
        $this->card('old', ['status' => 'complete', 'startedAt' => 20, 'finishedAt' => 25]);
        $this->card('new', ['status' => 'failed', 'startedAt' => 40, 'finishedAt' => 45, 'agent' => 'explore', 'description' => 'Look around', 'childSessionId' => 'c1']);
        $this->card('died', ['startedAt' => 30, 'pid' => 2 ** 22 + 7]);

        $page = $this->runs->page('s1', null, 50, null);

        self::assertSame(['old-running' => 'running', 'new' => 'failed', 'died' => 'lost', 'old' => 'complete'], \array_column($page['items'], 'status', 'runId'));
        self::assertSame([4, 1, null], [$page['total'], $page['running'], $page['nextCursor']]);
        self::assertSame([
            'runId' => 'new', 'kind' => 'subagent', 'agent' => 'explore', 'description' => 'Look around', 'status' => 'failed',
            'startedAt' => 40, 'finishedAt' => 45, 'childSessionId' => 'c1', 'children' => 0, 'transcript' => 'expired',
        ], $page['items'][1]);
    }

    public function testARunIsNamedOnceHoweverManySourcesKnowIt(): void
    {
        $linked = $this->row(SessionKind::Subagent, 'explore', 'Look around (@explore)');
        $this->card('linked', ['status' => 'complete', 'agent' => 'explore', 'description' => 'Look around', 'childSessionId' => $linked, 'startedAt' => 9]);
        // From before a card named its row: matched by the name, however long.
        $long = \str_repeat('a long description ', 20);
        $this->row(SessionKind::Subagent, 'coder', $long . 'end (@coder)');
        $this->card('older', ['status' => 'complete', 'agent' => 'coder', 'description' => $long . 'end', 'startedAt' => 8]);
        $daemon = $this->row(SessionKind::Background, 'coder', 'daemon');
        $this->card('bg', ['status' => 'complete', 'agent' => 'coder', 'description' => 'In the back', 'background' => $daemon, 'inboxSession' => $daemon, 'startedAt' => 7]);
        // No card stands for these two, and the first has a namesake that has one.
        $twin = $this->row(SessionKind::Subagent, 'explore', 'Look around (@explore)');
        $lost = $this->row(SessionKind::Subagent, 'explore', 'Swept (@explore)', 'complete');
        $this->store->forkSession('s1', SessionKind::Branch);

        $page = $this->runs->page('s1', null, 50, null);

        self::assertEqualsCanonicalizing(['linked', 'older', 'bg', $twin, $lost], \array_column($page['items'], 'runId'));
        $byId = \array_column($page['items'], null, 'runId');
        self::assertSame('background', $byId['bg']['kind']);
        self::assertSame(['complete', $lost, 'Swept (@explore)'], [$byId[$lost]['status'], $byId[$lost]['childSessionId'], $byId[$lost]['description']]);
        self::assertSame('lost', $byId[$twin]['status'], 'a row left "running" with no card has nobody working on it');
    }

    public function testARunsOwnRunsAreAskedForByItsId(): void
    {
        $this->card('top');
        $this->card('inner', ['parent' => 'top', 'startedAt' => 2]);
        $this->card('innermost', ['parent' => 'inner', 'startedAt' => 3]);
        $this->card('orphan', ['parent' => 'swept-away', 'startedAt' => 4]);
        $this->row(SessionKind::Subagent, 'explore', 'no card');

        $ids = fn (?string $parent): array => \array_column($this->runs->page('s1', $parent, 50, null)['items'], 'children', 'runId');

        self::assertSame(['orphan' => 0, 'top' => 1], \array_slice($ids(null), 0, 2), 'one whose parent is gone is still reachable');
        self::assertCount(3, $ids(null));
        self::assertSame(['inner' => 1], $ids('top'));
        self::assertSame(['innermost' => 0], $ids('inner'));
        self::assertSame([], $ids('nobody'));
        foreach (['top', 'inner', 'innermost', 'orphan'] as $run) {
            self::assertSame([$run], \array_column($this->runs->one('s1', $run)['items'], 'runId'), 'a link to a run finds it at any depth');
        }
        self::assertSame([], $this->runs->one('s1', 'nobody')['items']);
    }

    public function testAThousandRunsArePagedWithoutLossOrRepeat(): void
    {
        for ($i = 0; $i < 1_000; $i++) {
            $this->card('run' . $i, ['status' => 'complete', 'startedAt' => 1 + \intdiv($i, 3)]);
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->runs->page('s1', null, 200, $cursor);
            $seen = [...$seen, ...\array_column($page['items'], 'runId')];
            $cursor = $page['nextCursor'];
        } while ($cursor !== null && ++$pages < 10);

        self::assertCount(1_000, $seen);
        self::assertCount(1_000, \array_unique($seen));
        self::assertSame('run999', $seen[0]);
        self::assertSame([], $this->runs->page('s1', null, 200, 'no-such-run')['items']);
    }

    public function testARunThatEndsBetweenTwoPagesHidesNoOther(): void
    {
        foreach (['new-a' => 50, 'new-b' => 40, 'new-c' => 30] as $run => $at) {
            $this->card($run, ['status' => 'complete', 'startedAt' => $at]);
        }
        $this->card('going-b', ['startedAt' => 20]);
        $this->card('going-a', ['startedAt' => 10]);
        $this->card('old', ['status' => 'complete', 'startedAt' => 5]);

        $first = $this->runs->page('s1', null, 2, null);
        self::assertSame(['going-b', 'going-a'], \array_column($first['items'], 'runId'));
        $this->card('going-a', ['status' => 'complete', 'startedAt' => 10]);

        $second = $this->runs->page('s1', null, 10, $first['nextCursor']);
        self::assertSame(['new-a', 'new-b', 'new-c', 'going-a', 'old'], \array_column($second['items'], 'runId'), 'what the ended run sank below still comes');
        self::assertNull($second['nextCursor']);
    }

    public function testABrokenCardLosesOnlyItself(): void
    {
        $this->card('good');
        foreach (['torn' => '{"runId": "torn", ', 'liar' => '{"runId":"good","parent":"main","inboxSession":"s1"}', 'list' => '[1,2]'] as $run => $json) {
            \mkdir($this->dir . '/cards/s1/' . $run);
            \file_put_contents($this->dir . '/cards/s1/' . $run . '/card.json', $json);
        }

        self::assertSame(['good'], \array_column($this->runs->page('s1', null, 50, null)['items'], 'runId'));
    }

    public function testAWorkflowIsListedUnderTheSessionThatStartedIt(): void
    {
        $directory = $this->dir . '/workflows';
        $done = WorkflowProgressJournal::forRun($directory, 'plan-0a1b2c3d-1');
        $done->runStarted('plan-0a1b2c3d-1', 'build it', ['one'], 's1');
        $done->agentStarted('a1', 'coder');
        $done->agentSettled('a1', 'coder', 'completed', 1, 0.0);
        $done->runEnded('completed', 1, 0.0);
        $killed = WorkflowProgressJournal::forRun($directory, 'review-0a1b2c3d');
        $killed->runStarted('review-0a1b2c3d', 'review', ['one'], 's1');
        $live = WorkflowProgressJournal::forRun($directory, 'plan-0a1b2c3d-2');
        $live->runStarted('plan-0a1b2c3d-2', 'going', ['one'], 's1');
        WorkflowRunLease::acquire($directory, 'plan-0a1b2c3d-2');
        WorkflowProgressJournal::forRun($directory, 'plan-0a1b2c3d-3')->runStarted('plan-0a1b2c3d-3', 'elsewhere', ['one'], 's2');

        try {
            $page = $this->runs->page('s1', null, 50, null);
            self::assertSame(['total' => 3, 'running' => 1], $this->runs->counts(['s1'])['s1']);
        } finally {
            WorkflowRunLease::release($directory, 'plan-0a1b2c3d-2');
        }

        self::assertSame('plan-0a1b2c3d-2', $page['items'][0]['runId']);
        self::assertSame(1, $page['running']);
        $byId = \array_column($page['items'], null, 'runId');
        self::assertCount(3, $byId);
        self::assertSame(['workflow', 'build it', 'completed', 'none'], [$byId['plan-0a1b2c3d-1']['kind'], $byId['plan-0a1b2c3d-1']['description'], $byId['plan-0a1b2c3d-1']['status'], $byId['plan-0a1b2c3d-1']['transcript']]);
        self::assertSame(['review', 'lost'], [$byId['review-0a1b2c3d']['description'], $byId['review-0a1b2c3d']['status']]);
        self::assertSame('lost', \array_column($this->runs->page('s1', null, 50, null)['items'], 'status', 'runId')['plan-0a1b2c3d-2'], 'its process went without a word');
    }

    public function testAWorkflowThatNeverEndedIsNotReadAgainButAskedWhetherItRuns(): void
    {
        $directory = $this->dir . '/workflows';
        $journal = WorkflowProgressJournal::forRun($directory, 'plan-0a1b2c3d-7');
        $journal->runStarted('plan-0a1b2c3d-7', 'killed', ['one'], 's1');
        $journal->agentStarted('a1', 'coder');
        $file = WorkflowRunCatalog::in($directory)->run('plan-0a1b2c3d-7')->journal;
        \touch($file, $at = \time() - 100);
        $before = $this->runs->page('s1', null, 50, null)['items'][0];
        self::assertSame('lost', $before['status']);

        // Same size, same time: nothing appends without changing both, so this stands for "the journal is as it was".
        $text = (string) \file_get_contents($file);
        $lines = \explode("\n", $text);
        $lines[1] = \str_repeat(' ', \strlen($lines[1]));
        \file_put_contents($file, \implode("\n", $lines));
        \touch($file, $at);
        self::assertSame($before, $this->runs->page('s1', null, 50, null)['items'][0], 'the step it began with is remembered');

        WorkflowRunLease::acquire($directory, 'plan-0a1b2c3d-7');
        try {
            self::assertSame('running', $this->runs->page('s1', null, 50, null)['items'][0]['status']);
        } finally {
            WorkflowRunLease::release($directory, 'plan-0a1b2c3d-7');
        }
    }

    public function testTheCountsOfAWholeList(): void
    {
        $this->store->createSession('s2', 'p', 'm');
        $this->card('a');
        $this->card('b', ['parent' => 'a']);
        $this->card('c', ['status' => 'complete']);
        $this->row(SessionKind::Subagent, 'explore', 'one', parent: 's2');

        self::assertSame(['s1' => ['total' => 3, 'running' => 2], 's2' => ['total' => 1, 'running' => 0], 's3' => ['total' => 0, 'running' => 0]], $this->runs->counts(['s1', 's2', 's3']));

        foreach (['a', 'b', 'c'] as $run) {
            \touch($this->dir . '/cards/s1/' . $run . '/card.json', \time() - 2 * 86_400);
        }
        self::assertSame(['total' => 3, 'running' => 0], $this->runs->counts(['s1'])['s1'], 'nothing changed for a day: no card is read');
    }

    public function testATranscriptIsFoundWhereTheRunWroteIt(): void
    {
        $this->card('here');
        $this->card('bg', ['inboxSession' => 'daemon1', 'background' => 'daemon1', 'startedAt' => 2]);
        $this->card('gone', ['startedAt' => 3]);
        SubAgentTranscriptLog::forRun('s1', 'here', $this->dir . '/logs')->user('x');
        SubAgentTranscriptLog::forRun('daemon1', 'bg', $this->dir . '/logs')->user('x');

        self::assertSame(['gone' => 'expired', 'bg' => 'available', 'here' => 'available'], \array_column($this->runs->page('s1', null, 50, null)['items'], 'transcript', 'runId'));
        self::assertSame($this->dir . '/logs/daemon1/bg.jsonl', RunTranscripts::find('s1', 'bg', $this->runs->card('s1', 'bg'), $this->dir . '/logs'));
        self::assertNull($this->runs->card('s1', 'nobody'));
    }

    /** A card is a file any process of the user can write: it opens nothing but a transcript. */
    public function testACardCannotPointOutOfTheTranscripts(): void
    {
        \mkdir($this->dir . '/secret');
        \file_put_contents($this->dir . '/secret/run.jsonl', "{}\n");
        \file_put_contents($this->dir . '/run.jsonl', "{}\n");
        \mkdir($this->dir . '/logs/linked');
        \symlink($this->dir . '/secret/run.jsonl', $this->dir . '/logs/linked/run.jsonl');

        foreach (['../secret', '..', '.', '/' . $this->dir . '/secret', 'linked'] as $inbox) {
            self::assertNull(RunTranscripts::find('s1', 'run', ['inboxSession' => $inbox], $this->dir . '/logs'), $inbox);
        }
        self::assertNull(RunTranscripts::find('s1', '../secret/run', null, $this->dir . '/logs'));
        foreach (['/secret/run.jsonl', '/logs/../secret/run.jsonl', '/logs/linked/run.jsonl', '/run.jsonl'] as $log) {
            self::assertNull(RunTranscripts::find('s1', 'run', ['inboxSession' => 's1', 'log' => $this->dir . $log], $this->dir . '/logs'), $log);
        }
    }

    /** @param array<string, mixed> $with */
    private function card(string $run, array $with = []): void
    {
        self::assertTrue(AgentRunCards::recordRun('s1', $with + ['runId' => $run, 'agent' => 'coder', 'parent' => AgentRunCards::MAIN, 'inboxSession' => 's1', 'startedAt' => 1, 'pid' => \getmypid()], $this->dir . '/cards'));
    }

    private function row(SessionKind $kind, string $agent, string $name, ?string $status = null, string $parent = 's1'): string
    {
        $id = $this->store->createChildSession($parent, $kind, $agent, null, 'p', 'm', $name);
        if ($status !== null) {
            $this->store->markSubAgentStatus($id, $status);
        }

        return $id;
    }
}
