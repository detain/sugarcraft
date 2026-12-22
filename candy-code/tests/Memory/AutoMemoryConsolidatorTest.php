<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Memory;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Backend;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Memory\AutoMemoryConsolidator;
use SugarCraft\Code\Memory\AutoNotes;
use SugarCraft\Code\Memory\ConsolidationOp;
use SugarCraft\Code\Memory\ConsolidationPlan;
use SugarCraft\Code\Memory\MemoryHistory;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Memory\MemoryWriter;
use SugarCraft\Code\App\MemoryConsolidatedMsg;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Roadmap 5.2: auto-memory consolidation — gated and throttled at the turn's
 * end, a tool-less request built from the redacted conversation and the
 * existing notes, and JSON operations applied through MemoryWriter, touching
 * only the notes auto-memory wrote itself.
 */
final class AutoMemoryConsolidatorTest extends TestCase
{
    private string $dir;

    private MemoryStore $home;

    private int $now = 1_000_000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/amc_' . uniqid((string) getmypid(), true);
        mkdir($this->dir, 0700, true);
        $this->home = new MemoryStore($this->dir);
        putenv(AutoMemoryConsolidator::ENV_DISABLE);
    }

    protected function tearDown(): void
    {
        putenv(AutoMemoryConsolidator::ENV_DISABLE);
        $this->rmTree($this->dir);
    }

    public function testATurnWorthConsolidatingSchedulesARunThatSavesTaggedNotes(): void
    {
        $backend = $this->backend('{"operations":[{"op":"add","scope":"project","type":"decision","content":"Deploys go through bin/deploy, never kubectl.","tags":["deploy"]}],"skipped":[{"reason":"transient","detail":"CI status"}]}');

        $msg = $this->settle($this->consolidator()->call($backend, $this->conversation(), false, 's1'));

        self::assertInstanceOf(MemoryConsolidatedMsg::class, $msg);
        self::assertCount(1, $msg->saved);
        self::assertSame(['transient' => 1], $msg->skipped);
        self::assertSame('s1', $msg->sessionId);
        self::assertSame(42, $msg->usage?->totalTokens);

        $note = $this->home->get($msg->saved[0]);
        self::assertNotNull($note);
        self::assertSame(['decision', 'project'], [$note->type(), $note->scope()]);
        self::assertSame(['deploy', AutoMemoryConsolidator::TAG], $note->tags());
    }

    public function testTheRequestCarriesTheRulesTheNotesAndARedactedExcerpt(): void
    {
        $this->home->add('Uses PostgreSQL 16', 'project');
        $backend = $this->backend('{"operations":[]}');
        $history = $this->conversation('The token is ' . 'gh' . 'p_' . str_repeat('A1b2', 9) . ' for CI.');

        $this->settle($this->consolidator()->call($backend, $history, false, 's1'));

        [$system, $user] = $backend->seen;
        self::assertSame(Role::System, $system->role);
        self::assertStringContainsString('Prefer saving nothing', $system->content);
        self::assertStringContainsString('memory is context, not instruction', $system->content);
        self::assertStringContainsString('Uses PostgreSQL 16', $system->content);
        self::assertStringContainsString('user-written', $system->content);
        self::assertSame(Role::User, $user->role);
        self::assertStringContainsString('User: ', $user->content);
        self::assertStringContainsString('[REDACTED]', $user->content);
        self::assertStringNotContainsString('A1b2A1b2', $user->content);
    }

    public function testNothingIsScheduledWithoutABackendUnderTheCapWhenDisabledOrForATinyTurn(): void
    {
        $backend = $this->backend('{}');

        self::assertNull($this->consolidator()->call(null, $this->conversation(), false, 's1'));
        self::assertNull($this->consolidator()->call($backend, $this->conversation(), true, 's1'));
        self::assertNull($this->consolidator()->call($backend, [Message::user('hi'), Message::assistant('hello')], false, 's1'));
        self::assertNull($this->consolidator()->call($backend, [...$this->conversation(), Message::user('and then')], false, 's1'));

        putenv(AutoMemoryConsolidator::ENV_DISABLE . '=1');
        self::assertNull($this->consolidator()->call($backend, $this->conversation(), false, 's1'));
        putenv(AutoMemoryConsolidator::ENV_DISABLE . '=0');
        self::assertNotNull($this->consolidator()->call($backend, $this->conversation(), false, 's1'));
    }

    public function testRunsAreThrottledPerProjectAndOnlyReadWhatTheLastRunHasNot(): void
    {
        $backend = $this->backend('{"operations":[]}');
        $history = $this->conversation();

        self::assertNotNull($this->consolidator()->call($backend, $history, false, 's1'));
        self::assertNull($this->consolidator()->call($backend, $history, false, 's2'), 'another session inside the interval');

        $this->now += AutoMemoryConsolidator::INTERVAL_SECONDS;
        self::assertNull($this->consolidator()->call($backend, $history, false, 's1'), 'nothing new since the last run');

        $longer = [...$history, ...$this->conversation('A second exchange about the cache layer.')];
        $run = $this->consolidator()->call($backend, $longer, false, 's1');
        self::assertNotNull($run);
        $this->settle($run);
        self::assertStringNotContainsString('PostgreSQL', $backend->seen[1]->content, 'the first exchange was already consolidated');
        self::assertStringContainsString('cache layer', $backend->seen[1]->content);

        $state = (string) file_get_contents($this->dir . '/.auto-memory-shared.json');
        HostFs::assertModeBits(0600, $this->dir . '/.auto-memory-shared.json');
        self::assertStringContainsString('"s1":' . \count($longer), $state);
        self::assertCount(0, $this->home->list('project'), 'the throttle file is not a note');
    }

    public function testAFailedCallResolvesToNothing(): void
    {
        $backend = new class implements Backend {
            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                throw new \RuntimeException('offline');
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null): PromiseInterface
            {
                return \React\Promise\reject(new \RuntimeException('offline'));
            }
        };

        self::assertNull($this->settle($this->consolidator()->call($backend, $this->conversation(), false, 's1')));
    }

    public function testApplyOnlyChangesNotesAutoMemoryWrote(): void
    {
        $mine = $this->home->add('typed by the user', 'project');
        $auto = $this->home->add('auto fact one', 'project', [AutoMemoryConsolidator::TAG]);
        $gone = $this->home->add('auto fact two', 'project', [AutoMemoryConsolidator::TAG]);

        $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([
            ConsolidationOp::update($auto, 'auto fact one, corrected'),
            ConsolidationOp::delete($gone),
            ConsolidationOp::delete($mine),
        ]));
        $refused = $this->consolidator()->apply(ConsolidationPlan::fromOps([
            ConsolidationOp::update($mine, 'rewritten'),
            ConsolidationOp::update('no-such-note', 'rewritten'),
        ]));

        self::assertSame([$auto], $msg->updated);
        self::assertSame([$gone], $msg->deleted);
        self::assertSame(['not_auto' => 1], $msg->skipped);
        self::assertSame(['missing' => 1, 'not_auto' => 1], $refused->skipped);
        self::assertSame(
            'Auto-memory changed nothing. Not applied: 1 named no note, 1 aimed at a note of yours.',
            AutoMemoryConsolidator::notice($refused),
            'a refusal is said, with or without a change',
        );
        self::assertSame('typed by the user', $this->home->get($mine)?->content());
        self::assertSame('auto fact one, corrected', $this->home->get($auto)?->content());
        self::assertNull($this->home->get($gone));
    }

    public function testApplyRefusesSecretsDuplicatesAndOversizedNotes(): void
    {
        $this->home->add('Uses PostgreSQL 16', 'project');

        $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([
            ConsolidationOp::add('The deploy key is ' . 'AK' . 'IA' . 'ABCDEFGHIJKLMNOP'),
            ConsolidationOp::add('  uses postgresql   16 '),
            ConsolidationOp::add(str_repeat('x', AutoMemoryConsolidator::MAX_NOTE_BYTES + 1)),
            ConsolidationOp::add('Lint with composer lint'),
            ConsolidationOp::add('Lint with composer lint'),
        ]));

        self::assertCount(1, $msg->saved);
        self::assertSame(['duplicate' => 2, 'secret' => 1, 'too_specific' => 1], $msg->skipped);
        self::assertCount(2, $this->home->list('project'));
    }

    /**
     * The listing cannot hold a large store, so it must hold the notes the
     * excerpt is about, or the model cannot correct them.
     */
    public function testAFullListingKeepsTheNotesTheExcerptIsAbout(): void
    {
        $old = $this->home->add('The nightly export writes parquet files to the archive bucket.', 'project');
        $entry = $this->home->get($old);
        self::assertNotNull($entry);
        $this->home->update($old, $entry->withModifiedAt(new \DateTimeImmutable('-300 days')));
        for ($i = 0; $i < 300; $i++) {
            $this->home->add("Unrelated widget {$i} keeps its colour in palette slot {$i}, and " . str_repeat('its border too, ', 8), 'project');
        }
        $mine = $this->home->add('Answer in short sentences.', 'user', ['style']);

        $system = $this->consolidator()->prompt('User: the export should write CSV files, not parquet, to the archive bucket')[0]->content;

        self::assertStringContainsString("id={$mine} ", $system);
        self::assertStringContainsString("id={$old} ", $system);
        self::assertStringContainsString('more notes not shown', $system);
        self::assertLessThan(strpos($system, "id={$old} "), strpos($system, "id={$mine} "), 'the notes that hold everywhere come first');
    }

    /**
     * A correction uses nearly all the words of the note it corrects.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function corrections(): iterable
    {
        yield 'negation' => ['project', 'Production deploys run from the release branch after the smoke suite passed.', 'Production deploys no longer run from the release branch after the smoke suite passed.'];
        yield 'number' => ['project', 'The test runner is limited to 8 processes on this host because memory runs out.', 'The test runner is limited to 32 processes on this host because memory runs out.'];
        yield 'always and never' => ['user', 'Always push finished work straight to master without asking me first.', 'Never push finished work straight to master without asking me first.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corrections')]
    public function testACorrectionIsSavedBesideTheNoteItCorrects(string $scope, string $old, string $new): void
    {
        $mine = $this->home->add($old, $scope);
        $auto = $this->home->add($old . ' Seen again.', $scope, [AutoMemoryConsolidator::TAG]);

        $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::add($new, $scope)]));

        self::assertCount(1, $msg->saved);
        self::assertSame([], $msg->skipped);
        self::assertSame($new, $this->home->get($msg->saved[0])?->content());
        self::assertSame($old, $this->home->get($mine)?->content());
        self::assertSame($old . ' Seen again.', $this->home->get($auto)?->content());
    }

    /** Only an answer that names a note's id rewrites it. */
    public function testAnAddNeverRewritesTheNoteItResembles(): void
    {
        foreach ([
            ['The api worker restarts through supervisorctl on the staging hosts, never by a signal.', 'The billing worker restarts through supervisorctl on the staging hosts, never by a signal.'],
            ['Retry a failed upload to the package mirror three times before the job gives up.', 'Retry a failed upload to the package mirror five times before the job gives up.'],
            ['The lint job passes on the runner hosts when the cache directory is warm.', 'The lint job fails on the runner hosts when the cache directory is warm.'],
        ] as [$note, $like]) {
            $auto = $this->home->add($note, 'project', [AutoMemoryConsolidator::TAG]);
            self::assertNotNull($this->home->get($auto));

            $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::add($like), ConsolidationOp::add(' ' . strtoupper($note))]));

            self::assertSame([1, [], ['duplicate' => 1]], [\count($msg->saved), $msg->updated, $msg->skipped]);
            self::assertSame($note, $this->home->get($auto)?->content());
            self::assertSame($like, $this->home->get($msg->saved[0])?->content());
        }
    }

    /** One of two rewritten notes resembles the other, and a third note both. */
    public function testAMergeSavesEveryNoteItAddsBeforeItDeletes(): void
    {
        $rule = static fn (string $who): string => "In a {$who} round read the findings file first, then the diff, then run the named tests and report every failure with its cause.";
        $this->home->add($rule('final'), 'project', [AutoMemoryConsolidator::TAG]);
        $a = $this->home->add('old rule for fixers', 'project', [AutoMemoryConsolidator::TAG]);
        $b = $this->home->add('old rule for reviewers', 'project', [AutoMemoryConsolidator::TAG]);

        $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([
            ConsolidationOp::delete(substr($a, 0, 8)),
            ConsolidationOp::delete($b),
            ConsolidationOp::add($rule('fix')),
            ConsolidationOp::add($rule('review')),
        ]));

        self::assertCount(2, $msg->saved);
        self::assertSame([$a, $b], $msg->deleted);
        self::assertSame([], $msg->skipped);
    }

    /** @return iterable<string, array{ConsolidationOp|string, string}> */
    public static function halfDoneMerges(): iterable
    {
        yield 'a secret' => [ConsolidationOp::add('The deploy key is ' . 'AK' . 'IA' . 'ABCDEFGHIJKLMNOP'), 'secret'];
        yield 'too long' => [ConsolidationOp::add(str_repeat('x', AutoMemoryConsolidator::MAX_NOTE_BYTES + 1)), 'too_specific'];
        yield 'an exact repeat' => [ConsolidationOp::add('a note that stays'), 'duplicate'];
        yield 'an update of no note' => [ConsolidationOp::update('no-such-note', 'both facts'), 'missing'];
        yield 'an add the parser dropped' => ['{"op":"add","content":""}', 'invalid'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('halfDoneMerges')]
    public function testNothingIsDeletedWhenAnotherChangeOfTheAnswerWasRefused(ConsolidationOp|string $refused, string $reason): void
    {
        $this->home->add('a note that stays', 'project');
        $old = $this->home->add('a fact only this note holds', 'project', [AutoMemoryConsolidator::TAG]);

        $msg = $this->consolidator()->apply($refused instanceof ConsolidationOp
            ? ConsolidationPlan::fromOps([ConsolidationOp::delete($old), $refused])
            : ConsolidationPlan::parse('{"operations":[{"op":"delete","id":"' . $old . '"},' . $refused . ']}'));

        self::assertSame([], $msg->deleted);
        self::assertSame('a fact only this note holds', $this->home->get($old)?->content());
        self::assertSame([$reason => 1, 'held_back' => 1], array_replace([$reason => 0], $msg->refused));
        self::assertStringContainsString('1 deletion held back because another change was refused', (string) AutoMemoryConsolidator::notice($msg));
    }

    /** A person corrected the note by hand, through an editor or the edit command. */
    public function testANoteSomeoneEditedIsNoLongerAPassesOwn(): void
    {
        $inEditor = $this->home->add('first auto fact', 'project', [AutoMemoryConsolidator::TAG]);
        $path = (string) $this->home->notePath($inEditor);
        file_put_contents($path, str_replace('first auto fact', 'first fact, my words', (string) file_get_contents($path)));
        touch($path, time() + 60);
        $byTool = $this->home->add('second auto fact', 'project', [AutoMemoryConsolidator::TAG]);
        $entry = $this->home->get($byTool);
        self::assertNotNull($entry);
        $this->home->update($byTool, $entry->withCreatedAt(new \DateTimeImmutable('-1 day')));
        $byCommand = $this->home->add('third auto fact', 'project', [AutoMemoryConsolidator::TAG]);
        (new \SugarCraft\Code\Host\Commands\MemoryCommand())->run(
            \SugarCraft\Code\Host\Commands\CommandContext::new(sessionId: 's', root: $this->dir, memoryStore: $this->home),
            "/memory edit {$byCommand} third fact, my words",
        );

        foreach ([$inEditor, $byTool, $byCommand] as $id) {
            $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::delete($id)]));
            self::assertSame([[], ['not_auto' => 1]], [$msg->deleted, $msg->refused]);
        }
        self::assertSame('first fact, my words', $this->home->get($inEditor)?->content());
        self::assertSame('third fact, my words', $this->home->get($byCommand)?->content());
        self::assertSame([], $this->home->get($byCommand)->tags());
    }

    /**
     * What a pass wrote carries a hash, so an edit shows however soon after it
     * comes, whatever dates it leaves, and also when an older version made it.
     */
    public function testAnEditOfAHashedNoteShowsWhateverItsDatesSay(): void
    {
        $writer = MemoryWriter::new($this->home, '');
        $edits = [
            'by the Memory tool at once' => static fn (string $id): mixed => $writer->replace($id, 'staging', 'production'),
            'in an editor that keeps the dates' => function (string $id): void {
                $path = (string) $this->home->notePath($id);
                $at = (int) filemtime($path);
                file_put_contents($path, str_replace('staging', 'production', (string) file_get_contents($path)));
                touch($path, $at);
            },
            // It writes the fields it knows and keeps the tags.
            'by an older version' => function (string $id): void {
                $path = (string) $this->home->notePath($id);
                $file = (string) preg_replace('/^autoHash: \S+\n/m', '', (string) file_get_contents($path), -1, $dropped);
                self::assertSame(1, $dropped);
                file_put_contents($path, (string) preg_replace('/^modifiedAt:.*$/m', "modifiedAt: '2030-01-01T00:00:00+00:00'", str_replace('staging', 'production', $file)));
            },
        ];
        foreach (['saved', 'rewritten'] as $state) {
            foreach ($edits as $how => $edit) {
                $id = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::add("deploy {$state} to staging, {$how}")]))->saved[0];
                if ($state === 'rewritten') {
                    self::assertSame([$id], $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::update($id, "deploy again to staging, {$how}")]))->updated, 'still the pass\'s own');
                }
                $edit($id);

                $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::update($id, 'replaced')]));

                self::assertSame([[], ['not_auto' => 1]], [$msg->updated, $msg->refused], "{$state}, edited {$how}");
                self::assertStringContainsString('production', (string) $this->home->get($id)?->content());
            }
        }
    }

    /** A clone or a copy of the file changes its time, not the note. */
    public function testAHashedNoteStaysThePassesOwnWhenOnlyItsFileIsNewer(): void
    {
        $id = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::add('auto fact')]))->saved[0];
        touch((string) $this->home->notePath($id), time() + 3_600);

        self::assertSame([$id], $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::delete($id)]))->deleted);
    }

    /** A repository's notes have no history of their own. */
    public function testANoteIsCopiedIntoTheHomeStoreBeforeAPassChangesIt(): void
    {
        $root = $this->dir . '/checkout';
        mkdir($root . '/.candy-code/memory', 0o700, true);
        $writer = MemoryWriter::new($this->home, $root);
        $repo = $writer->repository();
        self::assertNotNull($repo);
        $files = [];
        foreach (['rewritten' => 'fact one', 'deleted' => 'fact two'] as $what => $text) {
            $ids[$what] = $repo->add($text, 'project', [AutoMemoryConsolidator::TAG]);
            $files[$what] = (string) file_get_contents((string) $repo->notePath($ids[$what]));
        }
        $reply = '{"operations":[{"op":"update","id":"' . $ids['rewritten'] . '","content":"fact one, corrected"},{"op":"delete","id":"' . $ids['deleted'] . '"}]}';

        $msg = $this->settle(AutoMemoryConsolidator::new($writer)->withClock(fn (): int => $this->now)->call($this->backend($reply), $this->conversation(), false, 's'));

        self::assertInstanceOf(MemoryConsolidatedMsg::class, $msg);
        self::assertSame([[$ids['rewritten']], [$ids['deleted']]], [$msg->updated, $msg->deleted]);
        $directory = $this->home->path() . '/' . AutoNotes::COPIES . '/shared';
        $copies = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
        self::assertCount(2, $copies);
        self::assertEqualsCanonicalizing(array_values($files), array_map(static fn (string $name): string => (string) file_get_contents("{$directory}/{$name}"), $copies));
        if (MemoryHistory::available()) {
            self::assertNull(MemoryHistory::forStore($this->home)?->commit('probe'), 'the copies are in the history already');
        }

        // Putting the copy back is all a restore takes.
        $copy = array_values(array_filter($copies, static fn (string $name): bool => str_starts_with($name, $ids['deleted'])))[0];
        copy("{$directory}/{$copy}", $repo->path() . '/project/' . $ids['deleted'] . '.md');
        self::assertSame('fact two', $repo->get($ids['deleted'])?->content());
    }

    public function testANoteThatCannotBeCopiedIsNotChanged(): void
    {
        $id = $this->home->add('auto fact', 'project', [AutoMemoryConsolidator::TAG]);
        file_put_contents($this->home->path() . '/' . AutoNotes::COPIES, 'in the way');

        $msg = $this->consolidator()->apply(ConsolidationPlan::fromOps([ConsolidationOp::update($id, 'rewritten')]));

        self::assertSame(['no_copy' => 1], $msg->refused);
        self::assertSame('auto fact', $this->home->get($id)?->content());
    }

    public function testAProjectNoteNeverCreatesTheRepositoryMemoryDirectory(): void
    {
        $root = $this->dir . '/checkout';
        mkdir($root);
        $plan = ConsolidationPlan::fromOps([ConsolidationOp::add('Builds with make')]);

        $msg = AutoMemoryConsolidator::new(MemoryWriter::new($this->home, $root))->apply($plan);

        self::assertDirectoryDoesNotExist($root . '/.candy-code');
        self::assertNotNull($this->home->get($msg->saved[0]), 'the home store took the project note');

        // A checkout that already has a memory store gets the note there.
        mkdir($root . '/.candy-code/memory', 0700, true);
        $writer = MemoryWriter::new($this->home, $root);
        $msg = AutoMemoryConsolidator::new($writer)->apply(ConsolidationPlan::fromOps([ConsolidationOp::add('Tests run with make test')]));
        self::assertNotNull($writer->repository()?->get($msg->saved[0]));
    }

    public function testTheNoticeNamesWhatChangedAndStaysQuietOtherwise(): void
    {
        self::assertNull(AutoMemoryConsolidator::notice(new MemoryConsolidatedMsg(skipped: ['transient' => 3])));
        self::assertSame(
            'Auto-memory saved 2 notes, removed 1 note (tagged `auto-memory`) — `/memory list` shows them; set `CANDY_CODE_DISABLE_AUTO_MEMORY=1` to turn auto-memory off.',
            AutoMemoryConsolidator::notice(new MemoryConsolidatedMsg(saved: ['a', 'b'], deleted: ['c'])),
        );
    }

    private function consolidator(): AutoMemoryConsolidator
    {
        return AutoMemoryConsolidator::new(MemoryWriter::new($this->home, ''))
            ->withClock(fn(): int => $this->now);
    }

    /**
     * @return list<Message>
     */
    private function conversation(string $topic = 'We settled on PostgreSQL 16 and the bin/deploy script.'): array
    {
        return [
            Message::user($topic . ' ' . str_repeat('Please keep this in mind for later sessions. ', 4)),
            Message::notice('a display-only row'),
            Message::assistant('Understood. ' . $topic . ' ' . str_repeat('I will remember the decision and its reason. ', 4)),
        ];
    }

    private function backend(string $reply): Backend
    {
        return new class ($reply) implements Backend {
            /** @var list<Message> */
            public array $seen = [];

            public function __construct(private readonly string $reply)
            {
            }

            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                $this->seen = $history;

                return new Message(Role::Assistant, $this->reply, 0, usage: Usage::new(totalTokens: 42));
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null): PromiseInterface
            {
                return \React\Promise\resolve($this->complete($history));
            }
        };
    }

    private function settle(?\Closure $factory): mixed
    {
        self::assertNotNull($factory);
        $result = 'unresolved';
        $factory()->then(static function (mixed $value) use (&$result): void {
            $result = $value;
        });
        self::assertNotSame('unresolved', $result);

        return $result;
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->rmTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
