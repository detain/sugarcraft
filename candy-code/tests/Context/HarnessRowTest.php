<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Backend\SocketSteerInbox;
use SugarCraft\Code\Context\Compaction\StateSummaryTemplate;
use SugarCraft\Code\Context\Compaction\UserPrompts;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Context\HarnessRow;
use SugarCraft\Code\Context\MemoryRecallBlock;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Memory\AutoMemoryConsolidator;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Memory\MemoryWriter;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tests\Support\HarnessRows;

/**
 * One answer to "did the user write this row?", from the record on the row
 * where there is one and from its shape where there is not.
 */
final class HarnessRowTest extends TestCase
{
    /** @return iterable<string, array{Message}> */
    public static function harnessRows(): iterable
    {
        foreach (HarnessRows::all() as $name => $row) {
            yield $name => [$row];
        }
    }

    #[DataProvider('harnessRows')]
    public function testARowTheHarnessMadeIsNeverAPrompt(Message $row): void
    {
        $this->assertTrue(HarnessRow::is($row));
        $this->assertFalse(HarnessRow::isPrompt($row));
        $this->assertNull(HarnessRow::promptText($row));
    }

    #[DataProvider('harnessRows')]
    public function testARowSavedBeforeTheOriginWasRecordedIsJudgedByItsShape(Message $row): void
    {
        $this->assertTrue(HarnessRow::is($row->withOrigin(null)));
    }

    /**
     * The readers that need the user's words, over one conversation: a prompt,
     * its answer, then the row the harness wrote, and an answer to that.
     */
    #[DataProvider('harnessRows')]
    public function testNoReaderTakesTheRowForTheUsersRequest(Message $row): void
    {
        $history = [
            Message::user('Port the router to the new API'),
            Message::assistant('Ported.'),
            $row,
            Message::assistant('Noted, going on.'),
        ];

        $state = StateSummaryTemplate::fromHistory($history);
        $this->assertSame('Port the router to the new API', $state->section('Goal'));
        $this->assertSame('Port the router to the new API', $state->section('Latest unresolved user request'));

        $query = MemoryRecallBlock::queryFrom($history);
        $this->assertStringStartsWith('Port the router to the new API', $query);
        foreach (['turn-context', 'Background', 'Stats:', 'active-subagents', 'todo', 'message from'] as $wording) {
            $this->assertStringNotContainsString($wording, $query, 'at most what a notice is about');
        }

        $this->assertSame(['Port the router to the new API'], array_column(UserPrompts::fromRows($history)->toArray()['entries'], 'text'));

        // Everything condensed: what a summariser is told about each exchange.
        $exchanges = (new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(1)))
            ->exchangesToSummarize(CompactionService::compactionWire([...$history, Message::user('next'), Message::assistant('done')]));
        $notice = HarnessRow::isNotice($row);
        $this->assertSame($notice ? 2 : 1, \count($exchanges), 'turn state starts no exchange');
        foreach ([CompactionService::cacheReusingSummaryInstruction($exchanges, []), CompactionService::renderExchangesForSummary($exchanges)] as $request) {
            $this->assertSame(1, substr_count($request, "\nUser: "));
            $this->assertStringContainsString("### Exchange 1\nUser: Port the router", $request);
            $this->assertSame($notice, str_contains($request, "### Exchange 2\nNotice: "));
        }

        $excerpt = AutoMemoryConsolidator::new(MemoryWriter::new(static fn (): ?MemoryStore => null, ''))
            ->excerpt([...$history, Message::assistant(str_repeat('The router now lives in src/Http. ', 40))]);
        $this->assertSame(1, substr_count((string) $excerpt, 'User: '));
    }

    /** Turn state sits between a prompt and its reply; the two are still one exchange. */
    public function testTurnStateBesideAPromptLeavesTheExchangeWhole(): void
    {
        $history = [
            Message::user('Fix the parser'),
            HarnessRows::all()['turn context'],
            Message::assistant('Fixed.'),
            Message::user('next'),
            Message::assistant('done'),
        ];

        $exchanges = (new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(1)))
            ->exchangesToSummarize(CompactionService::compactionWire($history));

        $this->assertSame([['Fix the parser', 'Fixed.']], array_map(static fn (array $e): array => [$e['user'], $e['assistant']], $exchanges));
        $this->assertStringContainsString('- 2 exchanges recorded', StateSummaryTemplate::fromHistory($history)->section('Progress'));
    }

    /** The user ran it, so the compaction keeps its line; turn state says nothing later. */
    public function testAShellCommandTheUserRanKeepsALineThroughACompaction(): void
    {
        $history = [
            Message::user('Fix the parser'),
            HarnessRows::all()['a shell line the user ran'],
            Message::assistant('Fixed.'),
            HarnessRows::all()['a shell line the user ran'],
            HarnessRows::all()['turn context'],
            Message::user('next'),
            Message::assistant('done'),
        ];

        $folded = array_values(array_filter(
            array_column((new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(1)))->compact(CompactionService::compactionWire($history)), 'content'),
            static fn (string $row): bool => str_starts_with($row, '[summary] Earlier exchange summaries folded: '),
        ));

        $this->assertCount(1, $folded);
        $this->assertStringContainsString('folded: 3.', $folded[0], 'the exchange and both commands');
        $this->assertStringContainsString('- [2x] [The user ran a shell command: git status] Exit code: 0', $folded[0]);
        $this->assertStringNotContainsString('turn-context', $folded[0]);
    }

    /** A turn started by a finished run recalls on the last prompt and on what the run was. */
    public function testANoticeAddsItsSubjectToTheRecallQuery(): void
    {
        $prompt = Message::user('Audit the fleet');
        $notice = Message::user(HarnessRows::sessionEnd('router-audit', 'Audit the router'))->withOrigin(RowOrigin::Notice);
        $midTurn = Message::user(BackgroundResultInbox::PREFIX . HarnessRows::sessionEnd('docs-pass', 'Refresh the docs'))->withOrigin(RowOrigin::Notice);

        $this->assertSame("Audit the fleet\nrouter-audit\nAudit the router", MemoryRecallBlock::queryFrom([$prompt, $notice]));
        $this->assertSame("Audit the fleet\nrouter-audit\nAudit the router", MemoryRecallBlock::queryFrom([$prompt, $notice, $midTurn]), 'a delivery into a running turn changes nothing');
        $this->assertSame('and now?', MemoryRecallBlock::queryFrom([$prompt, $notice, Message::user('and now?')]));
        $long = MemoryRecallBlock::queryFrom([Message::user(str_repeat('x', 9_000)), $notice]);
        $this->assertLessThanOrEqual(MemoryRecallBlock::MAX_QUERY_BYTES, \strlen($long));
        $this->assertStringEndsWith("\nrouter-audit\nAudit the router", $long);
    }

    /** The copy the model reads of a prompt cut to fit the window is still the user's. */
    public function testAPromptCutToFitTheWindowIsStillThePrompt(): void
    {
        $history = [Message::user('HUGE ' . str_repeat('x', 800_000)), Message::assistant('ok')];
        $rescued = CompactionService::new()->intraExchangeTruncation(
            new ContextCompactor(CompactorConfig::new()),
            CompactionService::compactionWire($history),
            $history,
            100_000,
            static fn (array $rows): int => 0,
        );

        $this->assertNotNull($rescued);
        $visible = Message::agentVisible($rescued['history'] ?? $rescued[0]);
        $this->assertFalse($visible[0]->userVisible);
        $this->assertTrue(HarnessRow::isPrompt($visible[0]));
    }

    public function testTheRecordWinsOverTheText(): void
    {
        $pasted = HarnessRows::sessionEnd();
        $this->assertTrue(HarnessRow::is(Message::user($pasted)), 'unrecorded, the shape decides');
        $this->assertTrue(HarnessRow::isPrompt(Message::user($pasted)->withOrigin(RowOrigin::Person)), 'a user can paste a notice');
        $this->assertTrue(HarnessRow::is(Message::user('go on')->withOrigin(RowOrigin::Harness)));
    }

    public function testAMidTurnSteerIsAPromptHoweverItIsHeld(): void
    {
        $steer = SocketSteerInbox::PREFIX . 'use the other branch';
        $hidden = Message::user($steer)->withUserVisible(false);

        $this->assertSame('use the other branch', HarnessRow::promptText($hidden));
        $this->assertSame('use the other branch', HarnessRow::promptText(new UserMessage($steer)));
        $this->assertTrue(HarnessRow::isNotice(new UserMessage(SocketSteerInbox::PREFIX . HarnessRows::sessionEnd())), 'a served host steers its results in');
        foreach ([HarnessRows::sessionEnd() . "\n\n" . HarnessRows::sessionEnd('other'), HarnessRows::sessionEnd() . "\n\nplease merge it"] as $unsure) {
            $this->assertTrue(HarnessRow::isNotice(new UserMessage(SocketSteerInbox::PREFIX . $unsure)), 'saved without a record, a report is never read as the user\'s words');
            $this->assertTrue(HarnessRow::isPrompt(new UserMessage(SocketSteerInbox::PREFIX . $unsure, [], RowOrigin::Person)));
        }
    }

    public function testAPromptNamesWhatWasAttachedToIt(): void
    {
        $row = Message::user('look at this')->attachFile('/srv/app/routes.php', '<?php');

        $this->assertSame("look at this\n[Attached: /srv/app/routes.php]", HarnessRow::promptText($row));
    }

    public function testARowTheModelNeverReadsIsNeither(): void
    {
        $echo = Message::user('/help')->withUiOnly();
        $this->assertNull(HarnessRow::originOf($echo));
        $this->assertNull(HarnessRow::originOf(Message::assistant('done')));
    }

    public function testTheRecordSurvivesTheSavedTranscriptAndEveryCopy(): void
    {
        $row = Message::user('x')->withOrigin(RowOrigin::Notice);
        $this->assertSame(RowOrigin::Notice, Message::fromArray(json_decode((string) json_encode($row), true))->origin);
        $this->assertArrayNotHasKey('origin', Message::user('x')->jsonSerialize(), 'an unrecorded row keeps its stored shape');
        $this->assertArrayNotHasKey('origin', $row->toWire(), 'never sent to a provider');

        $typed = UserMessage::notice('x');
        $this->assertSame(RowOrigin::Notice, $typed->withContent('y')->origin());
        $this->assertSame(RowOrigin::Notice, $typed->withAttachment(new Attachment('/a', AttachmentType::File))->origin());
        $this->assertSame((new UserMessage('x'))->toArray(), $typed->toArray(), 'the origin never reaches the wire');
    }

    /** The record is all that tells the carried messages from a reply that quotes them. */
    public function testTheMarkOfCarriedMessagesReachesTheEnginesRow(): void
    {
        $text = (string) UserPrompts::fromRows([Message::user('never push')])->carryRow();
        $backend = \SugarCraft\Code\Backend\EngineBackend::new(new \SugarCraft\Code\Tests\Support\ScriptedProvider([]), 'm');
        $typed = (new \ReflectionMethod($backend, 'toTypedMessages'))->invoke($backend, [
            Message::assistant($text)->withUserVisible(false)->withOrigin(RowOrigin::Carried),
            Message::assistant($text)->withUserVisible(false),
            Message::user('go on'),
        ]);

        $this->assertSame([true, false, false], array_map(UserPrompts::isCarryRow(...), $typed));
        $copy = $typed[0]->withToolCalls([]);
        $this->assertTrue(UserPrompts::isCarryRow($copy));
        $this->assertFalse(UserPrompts::isCarryRow($copy->withOrigin(null)));
        $this->assertArrayNotHasKey('origin', $copy->toArray(), 'a provider is not sent it');
    }

    public function testTheSubmissionDoorRecordsWhoWrote(): void
    {
        $door = static fn (string $text, bool $typed): ?RowOrigin => TurnController::new()->userTurnMessage($text, $typed, sys_get_temp_dir(), null, null)[0]->origin;

        $this->assertSame(RowOrigin::Person, $door(HarnessRows::shellEnd(), true), 'typed or pasted by the user');
        $this->assertSame(RowOrigin::Notice, $door(HarnessRows::shellEnd(), false));
        $this->assertSame(RowOrigin::Notice, $door(HarnessRows::sessionEnd(), false));
        $this->assertSame(RowOrigin::Notice, TurnController::new()->userTurnMessage('Keep going.', false, sys_get_temp_dir(), null, null, notice: true)[0]->origin, 'a caller that says so, whatever the text');
        $this->assertSame(RowOrigin::Person, $door('Review the diff and report.', false), 'a command\'s expansion is what the user asked for');
    }

    public function testANoticeNamesTheWorkItReports(): void
    {
        $subject = HarnessRow::noticeSubject(BackgroundResultInbox::PREFIX . HarnessRows::sessionEnd('router-audit', 'Audit the router') . "\n\n" . HarnessRows::sessionEnd('router-audit', 'Audit the router'));

        $this->assertSame("router-audit\nAudit the router", $subject);
        $this->assertSame('', HarnessRow::noticeSubject('nothing here'));
        $this->assertSame('watch the suite', HarnessRow::noticeSubject(HarnessRows::shellEnd('watch the suite')));
    }
}
