<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools\BuiltIn;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Context\Pruning\BackgroundResultRow;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\ContextProjector;
use SugarCraft\Code\Context\Pruning\LedgerDelta;
use SugarCraft\Code\Context\Pruning\PrunedOutputPlaceholder;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\Pruning\PruneEntry;
use SugarCraft\Code\Context\Pruning\PruneKind;
use SugarCraft\Code\Context\Pruning\PruneReason;
use SugarCraft\Code\Context\Pruning\PruningMode;
use SugarCraft\Code\Context\Pruning\RefTag;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\BuiltIn\Prune;
use SugarCraft\Code\Tools\BuiltIn\Recall;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\MutatesContextLedger;
use SugarCraft\Code\Tools\ParallelSafe;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Roadmap 3.B-3: the model's `Prune` resolves each target by the ref the
 * model read, writes one {@see PruneEntry} by the model per output it may
 * prune, skips — and names — every target it may not, and fails only when
 * nothing applied.
 */
final class PruneToolTest extends TestCase
{
    private ContextLedger $ledger;

    /** @var list<LedgerDelta> */
    private array $applied = [];

    protected function setUp(): void
    {
        $this->ledger = ContextLedger::new()->withDefaultMode(PruningMode::Auto);
        $this->applied = [];
    }

    public function testItIsACatalogBuiltNoAskToolThatMutatesTheLedgerAndNeverRunsConcurrently(): void
    {
        $this->assertSame(ToolPermissionClass::NoAsk, ToolCatalog::permissionOf('Prune'));
        $this->assertContains('Prune', array_map(static fn ($e): string => $e->name, ToolCatalog::built()));
        $this->assertInstanceOf(MutatesContextLedger::class, Prune::new());
        $this->assertNotInstanceOf(ParallelSafe::class, Prune::new(), 'the ledger lives in the turn\'s own process');

        $schema = Prune::new()->inputSchema();
        $this->assertSame(['targets', 'reason'], $schema['required']);
        $this->assertSame(['noise', 'superseded', 'done'], $schema['properties']['reason']['enum']);
        $this->assertSame(['ref'], $schema['properties']['targets']['items']['required']);
    }

    public function testAnUnboundToolRefusesEveryCall(): void
    {
        $result = Prune::new()->execute(['targets' => [['ref' => 'r1']], 'reason' => 'done']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('not available in this run', $result->content());
    }

    public function testItPrunesAndDistillsByRefAndTheProjectionShowsBoth(): void
    {
        $result = $this->bound()->execute([
            'reason' => 'done',
            'targets' => [
                ['ref' => 'r2'],
                ['ref' => '<ctx-ref r="3"/>', 'distillation' => 'b.php: class B { f(): int }'],
            ],
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertMatchesRegularExpression('/^Pruned 2 outputs \(~[\d.]+K? tokens\): Read ×2; files: code ×2\. Distilled: r3\.$/u', $result->content());

        $this->assertCount(1, $this->applied, 'one delta per call');
        $first = $this->ledger->prune('c1');
        $this->assertNotNull($first);
        $this->assertSame(PruneKind::Output, $first->kind);
        $this->assertSame(PruneAuthor::Model, $first->by);
        $this->assertSame(PruneReason::Done, $first->reason);
        $this->assertGreaterThan(0, $first->tokens);
        $second = $this->ledger->prune('c2');
        $this->assertSame(PruneKind::Distilled, $second?->kind);
        $this->assertSame('b.php: class B { f(): int }', $second->distillation);

        $sent = [];
        foreach (ContextProjector::new()->withRefTags()->project(self::rows(), $this->ledger)->messages as $message) {
            if ($message instanceof ToolResultMessage) {
                $sent[$message->toolCallId()] = $message->content();
            }
        }
        $this->assertSame(RefTag::appendTo(PrunedOutputPlaceholder::for('Read', ['file_path' => 'a.php'], 2, self::toolOutput('a')), 2), $sent['c1']);
        $this->assertSame(
            RefTag::appendTo(PrunedOutputPlaceholder::distilled('Read', ['file_path' => 'b.php'], 'b.php: class B { f(): int }', 3, self::toolOutput('b')), 3),
            $sent['c2'],
        );
        $this->assertSame(RefTag::appendTo(self::toolOutput('t'), 4), $sent['c3'], 'a protected output stays as it was');
    }

    public function testEveryTargetItMayNotPruneIsSkippedByName(): void
    {
        $this->ledger = $this->ledger->withPrune(new PruneEntry('c1', PruneKind::Output, PruneReason::Aged, PruneAuthor::Strategy, 10));

        $result = $this->bound()->execute([
            'reason' => 'noise',
            'targets' => [
                ['ref' => 'r2'],
                ['ref' => 'r3', 'distillation' => str_repeat('x', 5000)],
                ['ref' => 'r4'],
                ['ref' => 'r9'],
                ['ref' => 'banana'],
                ['ref' => 'r5'],
                ['ref' => 'r5'],
                ['ref' => 'r1'],
            ],
        ]);

        $this->assertFalse($result->isError(), 'r5 still applied');
        $this->assertStringStartsWith('Pruned 1 output (~', $result->content());
        foreach ([
            'r2 (already pruned)',
            'r3 (the distillation is no shorter than the output)',
            'r4 (protected: Task)',
            'r9 (no tool result you have read has this ref)',
            '"banana" (not a ref)',
            'r5 (named twice)',
            'r1 (a prompt, not a tool result)',
        ] as $reason) {
            $this->assertStringContainsString($reason, $result->content());
        }
        $this->assertSame(['c1', 'c4'], array_keys($this->ledger->prunes));
    }

    public function testACallWhereNothingAppliedFailsAndAppliesNothing(): void
    {
        $result = $this->bound()->execute(['reason' => 'done', 'targets' => [['ref' => 'r4'], ['ref' => 'r6']]]);

        $this->assertTrue($result->isError());
        $this->assertStringStartsWith('Error: nothing was pruned. Skipped: r4 (protected: Task); r6 (too small to be worth a placeholder).', $result->content());
        $this->assertSame([], $this->applied);
    }

    public function testMalformedArgumentsAreRefused(): void
    {
        $this->assertStringContainsString('reason must be one of noise, superseded, done', $this->bound()->execute(['targets' => [['ref' => 'r2']], 'reason' => 'aged'])->content());
        $this->assertStringContainsString('targets must be a non-empty list', $this->bound()->execute(['targets' => [], 'reason' => 'done'])->content());
        $this->assertStringContainsString('targets must be a non-empty list', $this->bound()->execute(['targets' => ['a' => ['ref' => 'r2']], 'reason' => 'done'])->content());
        $this->assertSame([], $this->applied);
    }

    public function testASessionThatDoesNotLetTheModelPruneRefuses(): void
    {
        $this->ledger = $this->ledger->withMode(PruningMode::Manual);

        $result = $this->bound()->execute(['reason' => 'done', 'targets' => [['ref' => 'r2']]]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('context pruning is `manual` for this session', $result->content());
        $this->assertSame([], $this->applied);
    }

    public function testALedgerOutOfReachIsAFailureNotASilentNoOp(): void
    {
        $tool = Prune::new()->withLedger(fn (): array => [$this->ledger, self::rows()], static fn (LedgerDelta $delta): ?ContextLedger => null);

        $result = $tool->execute(['reason' => 'done', 'targets' => [['ref' => 'r2']]]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('could not be reached', $result->content());
    }

    /**
     * A background-result row is harness output, not the user's word: it is
     * distilled like a tool output, reads as its placeholder, survives the
     * ledger's sync, and a prompt beside it is still refused.
     */
    public function testABackgroundResultRowIsDistilledLikeAnOutputAndAPromptStillIsNot(): void
    {
        $report = BackgroundResultInbox::content("[Background session sess_1 ('port the lexer (@coder)') completed]\nTask: port the lexer\nOutput:\n"
            . str_repeat('the lexer is ported and every test passes ', 60) . "\nStats: runtime 4m");
        $rows = [new UserMessage('look around'), new UserMessage($report), new UserMessage('continue')];

        $result = $this->bound($rows)->execute([
            'reason' => 'done',
            'targets' => [['ref' => 'r1'], ['ref' => 'r2', 'distillation' => 'sess_1: lexer ported, tests green']],
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringContainsString(BackgroundResultRow::TOOL . ' ×1', $result->content());
        $this->assertStringContainsString('r1 (a prompt, not a tool result)', $result->content());
        $key = ContextLedger::rowKeys($rows)[1];
        $this->assertSame(PruneKind::Distilled, $this->ledger->prune($key)?->kind);
        $this->assertTrue($this->ledger->syncAgainst([], [])->isPruned($key), 'the sync keeps a user-row prune');

        $sent = ContextProjector::new()->withRefTags()->project($rows, $this->ledger)->messages;
        $this->assertSame(
            RefTag::appendTo(PrunedOutputPlaceholder::distilled(BackgroundResultRow::TOOL, ['description' => 'sess_1 completed'], 'sess_1: lexer ported, tests green', 2, $report), 2),
            $sent[1]->content(),
        );
        $this->assertSame(RefTag::appendTo('look around', 1), $sent[0]->content(), 'the prompt is sent as typed');
        $this->assertTrue(BackgroundResultRow::isOne(RefTag::appendTo($report, 2)), 'a ref tag does not hide it');
        $this->assertFalse(BackgroundResultRow::isOne('[Background session is what I asked about]'));
        $this->assertSame([], BackgroundResultRow::arguments('no header here'));
        $this->assertStringContainsString('can be pruned or distilled like an output', Prune::new()->description());

        $recalled = Recall::new()->withLedger(fn (): array => [$this->ledger, $rows], static fn (LedgerDelta $d): ?ContextLedger => null)->execute(['ref' => 'r2']);
        $this->assertFalse($recalled->isError(), $recalled->content());
        $this->assertSame("[r2 — recalled: the background result you pruned, word for word]\n" . $report, $recalled->content());
    }

    /**
     * Detection is structural: a row is background result only when EVERY
     * block is one whole announcement the harness wrote. A prompt that pastes
     * a real report and then asks a question — however genuine the header —
     * stays the user's word, and `Prune` refuses it by name.
     */
    public function testAWholeRowOfCompleteAnnouncementsIsPrunableAndAPromptQuotingOneIsNot(): void
    {
        $done = "[Background session sess_2 ('check the flaky test (@qa)') completed]\nTask: check the flaky test\nOutput:\nall three legs are green\nStats: runtime 3m";
        $this->assertTrue(BackgroundResultRow::isOne($done), 'one whole announcement is the harness row');
        $this->assertTrue(BackgroundResultRow::isOne(BackgroundResultInbox::content($done)), 'the inbox prefix rides along');

        $running = "[Background session sess_3 ('rebuild the site (@coder)') completed]\nTask: rebuild the site\nOutput: (none)\nStats: runtime 1m\nBackground agents still running for this conversation: 2.";
        $this->assertTrue(BackgroundResultRow::isOne(BackgroundResultInbox::content($running)), 'the live count closes the block too');
        $this->assertTrue(BackgroundResultRow::isOne(BackgroundResultInbox::content($done . "\n\n" . $running)), 'joined blocks all complete');

        $quoted = $done . "\n\nseconded — can you check it too?";
        $this->assertFalse(BackgroundResultRow::isOne($quoted), 'the owner question after a real report makes it a prompt');
        $this->assertFalse(BackgroundResultRow::isOne(BackgroundResultInbox::content($quoted)), 'nor does the inbox prefix launder it');
        $this->assertFalse(BackgroundResultRow::isOne($done . "\nseconded"), 'even one glued line after the stats makes it a prompt');

        $bareHeader = "[Background session sess_4 ('x') completed]\nI am asking about the background session above";
        $this->assertFalse(BackgroundResultRow::isOne($bareHeader), 'a header with no task echo or stats is a prompt');
        $this->assertFalse(BackgroundResultRow::isOne(BackgroundResultInbox::content('')), 'the prefix alone is nothing');

        $rows = [new UserMessage('look around'), new UserMessage($quoted), new UserMessage('continue')];
        $result = $this->bound($rows)->execute(['reason' => 'done', 'targets' => [['ref' => 'r2', 'distillation' => 'sess_2: flaky test checked']]]);
        $this->assertTrue($result->isError(), 'nothing applies when the only target was a prompt');
        $this->assertStringContainsString('r2 (a prompt, not a tool result)', $result->content());
        $this->assertSame([], $this->applied);
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** @param list<TypedMessage>|null $rows */
    private function bound(?array $rows = null): Prune
    {
        $rows ??= self::rows();
        $tool = Prune::new()->withLedger(
            fn (): array => [$this->ledger, $rows],
            function (LedgerDelta $delta): ContextLedger {
                $this->applied[] = $delta;

                return $this->ledger = $this->ledger->apply($delta);
            },
        );
        $this->assertInstanceOf(Prune::class, $tool);

        return $tool;
    }

    private static function toolOutput(string $seed): string
    {
        return str_repeat($seed . ' line of output ', 60);
    }

    /**
     * Four results the model has read: two Reads, a Task (protected), and a
     * Grep too small for a placeholder to save anything, and a fourth Read.
     *
     * @return list<TypedMessage>
     */
    private static function rows(): array
    {
        return [
            new UserMessage('look around'),
            new AssistantMessage('', [
                new ToolCall('c1', 'Read', ['file_path' => 'a.php']),
                new ToolCall('c2', 'Read', ['file_path' => 'b.php']),
                new ToolCall('c3', 'Task', ['description' => 'explore']),
                new ToolCall('c4', 'Read', ['file_path' => 'c.php']),
                new ToolCall('c5', 'Grep', ['pattern' => 'x']),
            ]),
            new ToolResultMessage('c1', self::toolOutput('a')),
            new ToolResultMessage('c2', self::toolOutput('b')),
            new ToolResultMessage('c3', self::toolOutput('t')),
            new ToolResultMessage('c4', self::toolOutput('c')),
            new ToolResultMessage('c5', 'x'),
        ];
    }
}
