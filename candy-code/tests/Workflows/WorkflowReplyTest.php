<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Methods\WorkflowMethods;
use SugarCraft\Code\Workflows\StageResult;
use SugarCraft\Code\Workflows\WorkflowReply;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Core\I18n\T;

/** The runs of a transcript are the same ones in whatever language `/workflow` answered. */
final class WorkflowReplyTest extends TestCase
{
    private string $locale;

    protected function setUp(): void
    {
        $this->locale = T::locale();
    }

    protected function tearDown(): void
    {
        T::setLocale($this->locale);
    }

    /** @return iterable<string, array{0: string}> */
    public static function locales(): iterable
    {
        foreach (glob(\dirname(__DIR__, 2) . '/lang/*.php') ?: [] as $file) {
            yield basename($file, '.php') => [basename($file, '.php')];
        }
    }

    #[DataProvider('locales')]
    public function testARunIsListedByItsCodesInEveryLanguage(string $locale): void
    {
        T::setLocale($locale);
        $history = [];
        $expected = [];
        foreach ([[WorkflowStatus::Completed, 0], [WorkflowStatus::Completed, 1], [WorkflowStatus::Completed, 2], [WorkflowStatus::Paused, 0], [WorkflowStatus::Cancelled, 0], [WorkflowStatus::Failed, 0]] as [$status, $without]) {
            foreach ([false, true] as $resumed) {
                $id = 'ship-0000000' . \count($history);
                $history[] = Message::assistant(WorkflowCommand::describeWorkflowResult('ship', self::ended($id, $status, $without), $resumed))->withUiOnly();
                $expected[] = ['ship', $status->value, $id, $without ?: null];
            }
        }

        self::assertSame($expected, array_map(
            static fn (array $run): array => [$run['name'], $run['status'], $run['workflowId'], $run['optionalFailed'] ?? null],
            WorkflowMethods::transcriptRuns($history),
        ));
    }

    /** A script may call its workflow anything that fits on a line. */
    #[DataProvider('locales')]
    public function testANameWithAnApostropheIsReadWhole(string $locale): void
    {
        T::setLocale($locale);
        foreach (["Bob's ship", "'ship'", "it's 'now' or never"] as $name) {
            $text = WorkflowCommand::describeWorkflowResult($name, self::ended('ship-00000001', WorkflowStatus::Completed, 1), true);
            $reply = WorkflowReply::read($text, true);

            self::assertSame([$name, 'completed', 'ship-00000001', 1], [$reply?->name, $reply?->status, $reply?->runId, $reply?->optionalFailed]);
        }
    }

    /** @return iterable<string, array{0: string, 1: ?array{0: string, 1: string, 2: ?string, 3: int}}> */
    public static function texts(): iterable
    {
        yield 'a heading and no more' => ["**Workflow 'ship' completed**", ['ship', 'completed', null, 0]];
        yield 'resumed' => ["**Workflow 'ship' resumed and completed, 2 optional stages failed**\n\nID: `wf-1`", ['ship', 'completed', 'wf-1', 2]];
        yield 'a name with an apostrophe' => ["**Workflow 'Bob's ship' completed**\n\nID: `wf-1`", ["Bob's ship", 'completed', 'wf-1', 0]];
        yield 'a word that is no code' => ["**Workflow 'ship' abgeschlossen**\n\nID: `wf-1`\nStatus: ?", ['ship', 'abgeschlossen', 'wf-1', 0]];
        yield 'the status of a run' => ['Workflow `ship-00000001` status: **completed**', null];
        yield 'other bold text' => ["**The 'ship' is done**\n\nSee `ship.md`\nand it is completed.", null];
        yield 'nothing' => ['', null];
    }

    /** @param ?array{0: string, 1: string, 2: ?string, 3: int} $read */
    #[DataProvider('texts')]
    public function testARowFromBeforeIsStillReadAndNothingElseIsTakenForOne(string $text, ?array $read): void
    {
        $reply = WorkflowReply::read($text, true);

        self::assertSame($read, $reply === null ? null : [$reply->name, $reply->status, $reply->runId, $reply->optionalFailed]);
    }

    /** What a model or a user writes is no reply of a command, whatever it looks like. */
    public function testAnAnswerThatLooksLikeAReplyIsNoRun(): void
    {
        $text = "**Task 'migrate' finished**\n\nBranch: `feature/x`\nStatus: completed";

        self::assertSame([], WorkflowMethods::transcriptRuns([Message::user($text), Message::assistant($text)]));
        self::assertCount(1, WorkflowMethods::transcriptRuns([Message::assistant($text)->withUiOnly()]));
        self::assertCount(1, WorkflowMethods::transcriptRuns([Message::assistant("**Workflow 'ship' completed**\n\nID: `wf-1`")]), 'as in a transcript from before');
    }

    private static function ended(string $id, WorkflowStatus $status, int $without): WorkflowResult
    {
        $stages = [];
        for ($i = 0; $i < $without; $i++) {
            $stages[] = new StageResult('lint' . $i, WorkflowStatus::Failed, error: 'it broke', tolerated: true);
        }
        if ($status === WorkflowStatus::Failed) {
            $stages[] = new StageResult('work', $status, error: 'it broke');
        }

        return new WorkflowResult($id, $status, $stages);
    }
}
