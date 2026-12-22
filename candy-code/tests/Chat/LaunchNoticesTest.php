<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Commands\NoticesCommand;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Support\LaunchWarningSummary;
use SugarCraft\Code\Role;

/**
 * F1's seam, at the Chat end: the launch warnings a session has to be able to
 * READ, rather than the ones it merely printed before the alternate screen
 * opened over them.
 *
 * WHY THE TRANSCRIPT AND NOT A BANNER. {@see Renderer} already wraps, scrolls
 * and paints {@see Role::System} rows at every width — the `/compact` report and
 * the background-session status notices are the same shape — so the rendered
 * assertion below is not testing a new surface, it is testing that the notice
 * was handed to the surface that already works. The evidence that a USER can see
 * it is a captured pty launch, not this file; see
 * {@see \SugarCraft\Code\Tests\Cli\BootstrapToolAndPermissionSettingsTest}'s F1
 * block for what a unit test can and cannot claim here.
 */
final class LaunchNoticesTest extends TestCase
{
    public function testANoticeBecomesOneSummarySystemRowAtTheEndOfTheTranscript(): void
    {
        $chat = (new Chat(history: [Message::user('hello')]))
            ->withLaunchNotices(['settings.json (disabledTools) left you Bash']);

        self::assertCount(2, $chat->history);
        self::assertSame(Role::User, $chat->history[0]->role);
        self::assertSame(Role::System, $chat->history[1]->role);
        self::assertTrue($chat->history[1]->uiOnly, 'a launch row is for the user, never the model');
        self::assertSame('1 startup warning — /notices shows it in full', $chat->history[1]->content);
    }

    /**
     * Several warnings are ONE row that counts them and names the command that
     * lists them whole — the wall of rows ahead of the first prompt is what a
     * user scrolls past.
     */
    public function testSeveralWarningsCollapseIntoOneSummaryRow(): void
    {
        $chat = (new Chat())->withLaunchNotices(['first', 'second', 'third']);

        self::assertSame(
            ['3 startup warnings — /notices for details'],
            array_map(static fn ($m): string => $m->content, $chat->history),
        );
    }

    /**
     * The launch seeds the transcript twice (chat(), then the app shell's
     * delta): the second pass raises the first pass's count in place rather
     * than adding a second summary.
     */
    public function testASecondPassRaisesTheCountInPlace(): void
    {
        $chat = (new Chat(history: [Message::user('hello')]))
            ->withLaunchNotices(['first'])
            ->withLaunchNotices(['second', 'third']);

        self::assertSame(
            ['hello', '3 startup warnings — /notices for details'],
            array_map(static fn ($m): string => $m->content, $chat->history),
        );
    }

    /**
     * A resumed session holds the row of the launch before. It is left as it
     * was stored and this launch adds its own, counting its own warnings; the
     * transcript shows the newest one only.
     */
    public function testAResumedSessionsOldSummaryIsNeitherRaisedNorShown(): void
    {
        $stored = Message::notice('9 startup warnings — /notices for details')->withIdentity('m_s1_1', 1);
        $chat = (new Chat(history: [$stored, Message::user('hello')->withIdentity('m_s1_2', 2)]))
            ->withLaunchNotices(['first'])
            ->withLaunchNotices(['second', 'third']);

        self::assertSame($stored, $chat->history[0]);
        self::assertSame(
            ['9 startup warnings — /notices for details', 'hello', '3 startup warnings — /notices for details'],
            array_map(static fn ($m): string => $m->content, $chat->history),
        );
        $view = Renderer::renderView($chat)->body;
        self::assertStringContainsString('3 startup warnings', $view);
        self::assertStringNotContainsString('9 startup warnings', $view);
    }

    /**
     * A summary row can arrive while the older one is already on screen: the
     * blocks kept from the frame before must give it up, as a full repaint
     * would.
     */
    public function testANewSummaryTakesThePaintedOlderOneOffTheScreen(): void
    {
        $stored = Message::notice('9 startup warnings — /notices for details')->withIdentity('m_s1_1', 1);
        $before = new Chat(history: [$stored, Message::user('hello'), Message::assistant('hi')]);
        self::assertStringContainsString('9 startup warnings', Renderer::renderView($before)->body);

        self::assertStringNotContainsString('9 startup warnings', Renderer::renderView($before->withLaunchNotices(['first', 'second']))->body);
    }

    /** The sentences are looked up at the first notice of a pass, not at each of thousands. */
    public function testOnePassOverAHistoryLooksTheSentencesUpOnce(): void
    {
        $isSummary = LaunchWarningSummary::recognizer();
        self::assertFalse($isSummary(Message::user('3 startup warnings — /notices for details')));
        self::assertFalse($isSummary(Message::notice('3 startup warnings — /notices for details, and more')));

        $answers = \SugarCraft\Code\Lang::inLocale('de', static fn (): array => [
            $isSummary(Message::notice('3 startup warnings — /notices for details')),
            LaunchWarningSummary::recognizer()(Message::notice('3 startup warnings — /notices for details')),
            LaunchWarningSummary::recognizer()(Message::notice(LaunchWarningSummary::summaryText(1))),
            LaunchWarningSummary::recognizer()(Message::notice(LaunchWarningSummary::summaryText(12))),
        ]);
        self::assertSame([true, false, true, true], $answers);
    }

    /** The shelf's "and N more" row stands for N warnings in the count. */
    public function testTheOverflowRowCountsAsTheWarningsItStandsFor(): void
    {
        $chat = (new Chat())->withLaunchNotices([
            'first',
            '…and 5 more launch warnings this transcript could not fit; the full list is on stderr',
        ]);

        self::assertSame('6 startup warnings — /notices for details', $chat->history[0]->content);
    }

    /**
     * A warning that blocks the user — the provider could not start, so every
     * reply would come from the offline echo — keeps its own row, whole, after
     * the summary of the rest.
     */
    public function testABlockingErrorStillShowsInFull(): void
    {
        $error = 'provider "openai" is unavailable (missing key); using the offline echo backend';
        $chat = (new Chat())->withLaunchNotices(['first', $error, 'second'], [$error]);

        self::assertSame(
            ['2 startup warnings — /notices for details', $error],
            array_map(static fn ($m): string => $m->content, $chat->history),
        );
    }

    /**
     * THE SAME INSTANCE for the common launch, which is the one with nothing to
     * report. A clone would be indistinguishable in behaviour and would make
     * `$chat` a different object for no reason — and it is the identity, not the
     * emptiness, that says the seam is inert when unused.
     */
    public function testALaunchWithNoNoticesGetsBackTheSameChat(): void
    {
        $chat = new Chat();

        self::assertSame($chat, $chat->withLaunchNotices([]));
    }

    /**
     * A blank notice is DROPPED rather than rendered, and it is worth pinning
     * because the failure it prevents is silent: an empty
     * {@see Message::system()} paints as a bare `system:` label with nothing
     * under it, which reads as a bug in the transcript rather than as a warning
     * nobody wrote.
     */
    public function testABlankNoticeIsDroppedRatherThanRenderedEmpty(): void
    {
        $chat = new Chat();

        self::assertSame($chat, $chat->withLaunchNotices(['', '   ', "\n"]));
    }

    /**
     * …and the end of it: the sentence reaches the RENDERED frame, not just the
     * history array. This is the closest a unit test gets to F1's requirement,
     * and it is still one step short of it — see the class doc-block.
     */
    public function testTheNoticeReachesTheRenderedFrame(): void
    {
        $chat = (new Chat())
            ->withLaunchNotices(['project settings disabled 10 of the 11 tools — leaving: Bash', 'second'])
            ->withSize(100, 30);

        $body = Renderer::renderView($chat)->body;
        self::assertStringContainsString('2 startup warnings — /notices for details', $body);
        self::assertStringNotContainsString('leaving: Bash', $body, 'the details live in /notices');
    }

    /**
     * The shelf remembers which seated rows were recorded as blocking, and that
     * list is what keeps them whole in the transcript; a reset forgets it with
     * the rows it marks.
     */
    public function testTheShelfHandsTheBlockingRowsThrough(): void
    {
        LaunchNotices::reset();
        try {
            LaunchNotices::record('skill file x.md is unreadable', 10);
            LaunchNotices::record('provider \'openai\' unavailable (no key); falling back to echo', 10, blocking: true);
            self::assertSame(['provider \'openai\' unavailable (no key); falling back to echo'], LaunchNotices::blockingRows());

            $chat = (new Chat())->withLaunchNotices(LaunchNotices::rows(), LaunchNotices::blockingRows());
            self::assertSame(
                ['1 startup warning — /notices shows it in full', 'provider \'openai\' unavailable (no key); falling back to echo'],
                array_map(static fn ($m): string => $m->content, $chat->history),
            );

            LaunchNotices::reset();
            self::assertSame([], LaunchNotices::blockingRows());
        } finally {
            LaunchNotices::reset();
        }
    }

    /**
     * The details view: `/notices` lists every launch warning in full, the
     * ones the transcript only counted included.
     */
    public function testNoticesListsEveryWarningTheSummaryCounted(): void
    {
        $notices = ['project settings disabled 10 of the 11 tools — leaving: Bash', 'skill file x.md is unreadable', 'hook file refused'];
        $chat = (new Chat())->withLaunchNotices($notices);
        self::assertCount(1, $chat->history);

        $report = NoticesCommand::compose($notices, [], []);
        self::assertStringContainsString('Launch notices (3):', $report);
        foreach ($notices as $i => $notice) {
            self::assertStringContainsString(\sprintf('  %d. %s', $i + 1, $notice), $report);
        }
    }
}
