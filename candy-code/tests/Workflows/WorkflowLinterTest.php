<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Isolation;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * C5: the static workflow linter.
 *
 * The linter is a read-only consumer of the compiled DTOs: these tests build
 * Workflow/WorkflowTask values directly (public final ctors) and plant each
 * shape the lint legs exist to catch. The clean-plan pin is the vacuity
 * counterweight — every leg must go red when neutered while this stays green.
 */
final class WorkflowLinterTest extends TestCase
{
    private const UNIVERSE = ['Read', 'Edit'];

    public function testCleanPlanLintsWithoutFindings(): void
    {
        $plan = new Workflow('clean', 'clean plan', [
            self::linterStage('gather', [new WorkflowTask('scout', 'gather notes')]),
            self::linterStage('fix', [new WorkflowTask('coder', 'apply {{gather.results}} to {{gather.output}}', ['Read'])]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertFalse($report->hasFindings(), $report->renderFindings());
        self::assertSame(0, $report->exitStatus());
        self::assertSame('clean — no findings', $report->verdictLine());
        self::assertStringContainsString('gather | stage', $report->renderPlanTable());
        self::assertStringContainsString('| none', $report->renderPlanTable(), 'an unset stage budget reads as none');
    }

    public function testAPlanWithNoStagesIsALintErrorNotAWarning(): void
    {
        $report = WorkflowLinter::lint(new Workflow('empty', 'no stages', []), [], self::UNIVERSE);

        self::assertTrue($report->hasErrors(), $report->renderFindings());
        self::assertSame(1, $report->errorCount());
        self::assertSame(0, $report->warningCount());
        self::assertSame(1, $report->exitStatus());
        self::assertStringContainsString('The plan has no stages', $report->renderFindings());
    }

    public function testSeedsSatisfyBareReferencesAndCostTheWarningLeg(): void
    {
        $plan = new Workflow('seeded', 'seeded plan', [
            self::linterStage('act', [new WorkflowTask('coder', 'topic {{subject}}')]),
        ]);

        $seeded = WorkflowLinter::lint($plan, ['subject' => 'lint'], ['Read']);
        self::assertFalse($seeded->hasFindings(), $seeded->renderFindings());

        $unseeded = WorkflowLinter::lint($plan, [], ['Read']);
        self::assertTrue($unseeded->hasFindings());
        self::assertFalse($unseeded->hasErrors(), 'a bare miss stays a warning: the run context may supply it later');
        self::assertStringContainsString('matches no run-context seed and no producer name', $unseeded->renderFindings());
    }

    public function testUnknownResultReferenceIsAnError(): void
    {
        $plan = new Workflow('dangling', 'dangling plan', [
            self::linterStage('act', [new WorkflowTask('coder', 'see {{ghost.results}}')]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString('names no producer in this plan', $report->renderFindings());
    }

    public function testForwardReferenceIsAnError(): void
    {
        $plan = new Workflow('forward', 'forward plan', [
            self::linterStage('first', [new WorkflowTask('coder', 'reads {{second.results}} and {{second.output}}')]),
            self::linterStage('second', [new WorkflowTask('coder', 'writes')]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertSame(2, $report->errorCount(), 'one error per forward leg');
        self::assertStringContainsString('later than this task', $report->renderFindings());
    }

    public function testEveryStageTypeProducesOutputReferences(): void
    {
        // The engine writes `<stage>.output` once every stage settles — a
        // parallel stage's is its agents' outputs joined, a verification
        // stage's the combined task + verdict (wf-impl track A report).
        $plan = new Workflow('parout', 'parallel output plan', [
            ['name' => 'fan', 'type' => 'parallel', 'tasks' => [
                new WorkflowTask('coder', 'one', isolation: Isolation::Worktree, name: 'one'),
                new WorkflowTask('coder', 'two', isolation: Isolation::Worktree, name: 'two'),
            ]],
            ['name' => 'gate', 'type' => 'verification', 'task' => new WorkflowTask('coder', 'do'), 'verifier' => new WorkflowTask('reviewer', 'judge {{prevResult}}')],
            self::linterStage('after', [new WorkflowTask('coder', 'uses {{fan.output}} and {{gate.output}}')]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertFalse($report->hasFindings(), $report->renderFindings());
    }

    public function testAnOutputReferenceToNoStageIsStillAnError(): void
    {
        $plan = new Workflow('ghost', 'ghost plan', [
            self::linterStage('after', [new WorkflowTask('coder', 'uses {{ghost.output}}')]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString('{{ghost.output}} names no stage or pipeline step in this plan', $report->renderFindings());
    }

    public function testDuplicateProducerKeysCollide(): void
    {
        $twin = static fn(): WorkflowTask => new WorkflowTask('coder', 'work', name: 'twin');
        $plan = new Workflow('twins', 'colliding names', [
            self::linterStage('first', [$twin()]),
            self::linterStage('second', [$twin()]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString('Duplicate result key "twin"', $report->renderFindings());
    }

    public function testRejectOutsideTheVerifierSlotAndBadPatterns(): void
    {
        $stray = new WorkflowTask('coder', 'work', reject: 'looks off');
        $plan = new Workflow('rejects', 'reject misuse', [
            self::linterStage('act', [$stray]),
            ['name' => 'checked', 'type' => 'verification',
                'task' => new WorkflowTask('coder', 'work'),
                'verifier' => new WorkflowTask('reviewer', 'check', reject: '[unclosed')],
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);
        $findings = $report->renderFindings();

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString('belongs on the verifier slot', $findings);
        self::assertStringContainsString('does not compile as PCRE', $findings);
    }

    public function testBoundsOnRetriesAndTimeouts(): void
    {
        $plan = new Workflow('bounds', 'bound violations', [
            self::linterStage('act', [
                new WorkflowTask('coder', 'work', retries: -1),
                new WorkflowTask('coder', 'work', retries: 20),
                new WorkflowTask('coder', 'work', timeout: 0),
            ]),
        ], timeout: -5, maxConcurrent: -1);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);
        $findings = $report->renderFindings();

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString('Retries -1 is negative', $findings);
        self::assertStringContainsString('Retries 20 is unusually high', $findings);
        self::assertStringContainsString('Task timeout 0 is not a positive', $findings);
        self::assertStringContainsString('Workflow timeout -5 is not positive', $findings);
        self::assertStringContainsString('maxConcurrent -1 is negative', $findings);
    }

    public function testAnExplicitNoCapWidthWarnsAndAnUnsetOneIsSilent(): void
    {
        $stages = [self::linterStage('act', [new WorkflowTask('coder', 'work', tools: ['Read'])])];

        $nocap = WorkflowLinter::lint(new Workflow('nocap', 'd', $stages, maxConcurrent: 0), [], self::UNIVERSE);
        self::assertFalse($nocap->hasErrors(), $nocap->renderFindings());
        self::assertStringContainsString('warning [workflow] maxConcurrent 0 means no cap', $nocap->renderFindings());

        $unset = WorkflowLinter::lint(new Workflow('unset', 'd', $stages), [], self::UNIVERSE);
        self::assertStringNotContainsString('maxConcurrent', $unset->renderFindings());
    }

    public function testAHandBuiltMaxAgentsOrFromMaxOutOfRangeIsAnError(): void
    {
        $plan = new Workflow('ceil', 'd', [
            ['name' => 'wave', 'type' => 'parallel', 'tasks' => [new WorkflowTask('coder', 'fix {{path}}', tools: ['Read'])], 'from' => ['glob' => 'src/*', 'chunk' => null, 'max' => 5000]],
            ['name' => 'solo', 'type' => 'stage', 'tasks' => [new WorkflowTask('coder', 'x', tools: ['Read'])], 'from' => ['glob' => 'src/*', 'chunk' => null]],
            ['name' => 'board', 'type' => 'parallel', 'tasks' => [new WorkflowTask('coder', 'do {{item.id}}', tools: ['Read'])], 'from' => ['queue' => 'plan/board.tsv', 'chunk' => null]],
        ], maxAgents: 0);

        $findings = WorkflowLinter::lint($plan, [], self::UNIVERSE)->renderFindings();

        self::assertStringContainsString('maxAgents 0 is not positive', $findings);
        self::assertStringContainsString('from.max 5000 is not a whole number from 1 to 4096', $findings);
        self::assertStringContainsString("\"from\" on a 'stage' stage fans nothing out", $findings);
        self::assertStringContainsString('from.queue on a parallel stage is never read', $findings);
    }

    public function testUnsupportedStageTypeAndEmptyToolDeclaration(): void
    {
        $plan = new Workflow('broken', 'broken shapes', [
            ['name' => 'weird', 'type' => 'funnel', 'tasks' => []],
            self::linterStage('act', [new WorkflowTask('coder', 'work', [''])]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);
        $findings = $report->renderFindings();

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString("Stage type 'funnel' not supported", $findings);
        self::assertStringContainsString('A tool declaration is empty', $findings);
    }

    public function testToolNamesCheckAgainstTheSessionUniverse(): void
    {
        $withUnknown = new Workflow('known', 'unknown tool', [
            self::linterStage('act', [new WorkflowTask('coder', 'work', ['Grep'])]),
        ]);

        $strict = WorkflowLinter::lint($withUnknown, [], self::UNIVERSE);
        self::assertTrue($strict->hasErrors());
        self::assertStringContainsString('declares tool "Grep"', $strict->renderFindings());

        // A degraded lint (no engine session => no universe) skips the leg instead of lying.
        $degraded = WorkflowLinter::lint($withUnknown, [], null);
        self::assertFalse($degraded->hasFindings(), $degraded->renderFindings());

        // Malformed spellings are refused by the declaration grammar itself.
        $prefixed = new Workflow('prefixed', 'prefixed pattern', [
            self::linterStage('act', [new WorkflowTask('coder', 'work', ['Bash(git status'])]),
        ]);
        $prefixedReport = WorkflowLinter::lint($prefixed, [], self::UNIVERSE);
        self::assertTrue($prefixedReport->hasErrors());
        self::assertStringContainsString('declares the tool pattern "Bash(git status"', $prefixedReport->renderFindings());
    }

    public function testParallelWriteContentionWarnsUnlessWorktreesIsolate(): void
    {
        $tasks = static fn(?Isolation $isolation): array => [
            new WorkflowTask('coder', 'one', isolation: $isolation),
            new WorkflowTask('coder', 'two', isolation: $isolation),
        ];

        $unguarded = new Workflow('race', 'shared writes', [
            ['name' => 'fan', 'type' => 'parallel', 'tasks' => $tasks(null)],
        ]);
        $warned = WorkflowLinter::lint($unguarded, [], self::UNIVERSE);
        self::assertTrue($warned->hasFindings());
        self::assertFalse($warned->hasErrors(), 'contention is a warning, not a refusal');
        self::assertStringContainsString('2 agents in this parallel stage can write the shared checkout', $warned->renderFindings());

        $isolated = new Workflow('safe', 'worktree fan', [
            ['name' => 'fan', 'type' => 'parallel', 'tasks' => $tasks(Isolation::Worktree)],
        ]);
        self::assertFalse(WorkflowLinter::lint($isolated, [], self::UNIVERSE)->hasFindings());
    }

    /**
     * C6 (wf-impl): only agents that can WRITE count — silence (the session's
     * tools) or a Write-class / uncatalogued tool. Read-only panels and
     * `tools: []` agents never drew a real clash.
     */
    public function testOnlyAgentsThatCanWriteDrawTheContentionWarning(): void
    {
        $stage = static fn (array $tasks): Workflow => new Workflow('w', 'd', [['name' => 'fan', 'type' => 'parallel', 'tasks' => $tasks]]);
        $lint = static fn (array $tasks): string => WorkflowLinter::lint($stage($tasks), [], self::UNIVERSE)->renderFindings();
        $task = static fn (array $tools, ?Isolation $isolation = null): WorkflowTask => new WorkflowTask('coder', 'p', $tools, isolation: $isolation, toolsSet: true);

        self::assertStringNotContainsString('shared checkout', $lint([$task(['Read', 'Grep']), $task(['Read', 'Glob']), $task(['WebFetch'])]), 'read-only judges');
        self::assertStringNotContainsString('shared checkout', $lint([$task([]), $task([])]), 'tools: [] grants nothing');
        self::assertStringNotContainsString('shared checkout', $lint([$task(['Edit']), $task(['Read'])]), 'one writer cannot clash with itself');
        self::assertStringNotContainsString('shared checkout', $lint([$task(['Edit']), $task(['Edit'], Isolation::Worktree)]), 'the other writer has its own tree');

        self::assertStringContainsString('2 agents in this parallel stage can write', $lint([$task(['Read', 'Edit']), $task(['Bash(git *)']), $task(['Write'], Isolation::Worktree)]));
        self::assertStringContainsString('2 agents in this parallel stage can write', $lint([new WorkflowTask('coder', 'p'), $task(['mcp__x__y'])]), 'silence and an uncatalogued name both count');
    }

    public function testAPatternThatOnlyReadsIsNoWriter(): void
    {
        $lint = static fn (string $tool): string => WorkflowLinter::lint(new Workflow('w', 'd', [['name' => 'fan', 'type' => 'parallel', 'tasks' => array_fill(0, 2, new WorkflowTask('finder', 'p', ['Read', $tool]))]]), [], self::UNIVERSE)->renderFindings();

        foreach (['Bash(git log *)', 'Bash(git diff *)', 'Bash(git show *)', 'Bash(ls *)'] as $reads) {
            self::assertStringNotContainsString('shared checkout', $lint($reads), $reads);
        }
        foreach (['Bash', 'Bash(git *)', 'Bash(git commit *)', 'Bash(sed *)', 'Bash(*)'] as $writes) {
            self::assertStringContainsString('shared checkout', $lint($writes), $writes);
        }
    }

    public function testRetriesOfATaskThatEditsFilesWarn(): void
    {
        $warns = static function (?array $tools, mixed ...$more): bool {
            $plan = new Workflow('w', 'd', [self::linterStage('act', [new WorkflowTask('coder', 'p', $tools ?? [], ...['retries' => 1, 'toolsSet' => $tools !== null, ...$more])])]);

            return str_contains(WorkflowLinter::lint($plan, [], self::UNIVERSE)->renderFindings(), 'has retries and can change files');
        };

        self::assertTrue($warns(['Read', 'Edit']));
        self::assertTrue($warns(['Read', 'Bash']));
        self::assertTrue($warns(null), 'the tools of the session');
        self::assertFalse($warns(['Read', 'Edit'], retries: 0));
        self::assertFalse($warns(['Read', 'Edit'], isolation: Isolation::Worktree), 'each attempt has its own tree');
        self::assertFalse($warns(['Read', 'Grep']));
        self::assertFalse($warns(['Read', 'Bash(vendor/bin/phpunit *)']), 'a test runner is safe to run twice');
        self::assertFalse($warns([]), 'no tools at all');
        self::assertFalse($warns(null, preset: 'reviewer'), 'the tools of a preset are not known here');
    }

    // ---- C11: the include-compose (uses: chain) leg -----------------------

    public function testSelfIncludeCyclesAndNamesTheChain(): void
    {
        $plan = new Workflow('a', 'self-including', [
            self::linterStage('body', [], ['uses' => 'a']),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE, self::includeResolver(['a' => $plan]));

        self::assertTrue($report->hasErrors());
        self::assertStringContainsString('uses-chain cycles: a -> a', $report->renderFindings());
    }

    public function testTwoHopCycleCarriesTheFullChain(): void
    {
        $inner = new Workflow('b', 'includes back', [
            self::linterStage('bounce', [], ['uses' => 'a']),
        ]);
        $outer = new Workflow('a', 'includes out', [
            self::linterStage('call', [], ['uses' => 'b']),
        ]);

        $report = WorkflowLinter::lint(
            $outer,
            [],
            self::UNIVERSE,
            self::includeResolver(['a' => $outer, 'b' => $inner]),
        );

        self::assertSame(1, $report->errorCount());
        self::assertStringContainsString('uses-chain cycles: a -> b -> a', $report->renderFindings());
    }

    public function testDepthThreeChainLintsClean(): void
    {
        $c = new Workflow('c', 'leaf', [self::linterStage('work', [new WorkflowTask('coder', 'write')])]);
        $b = new Workflow('b', 'mid', [self::linterStage('down', [], ['uses' => 'c'])]);
        $a = new Workflow('a', 'top', [self::linterStage('deep', [], ['uses' => 'b'])]);

        $report = WorkflowLinter::lint(
            $a,
            [],
            self::UNIVERSE,
            self::includeResolver(['a' => $a, 'b' => $b, 'c' => $c]),
        );

        self::assertFalse($report->hasFindings(), $report->renderFindings());
    }

    public function testFourthNodeReportsTooDeepAndSpellsTheChain(): void
    {
        $d = new Workflow('d', 'fourth', [self::linterStage('work', [new WorkflowTask('coder', 'write')])]);
        $c = new Workflow('c', 'third', [self::linterStage('deeper', [], ['uses' => 'd'])]);
        $b = new Workflow('b', 'second', [self::linterStage('down', [], ['uses' => 'c'])]);
        $a = new Workflow('a', 'top', [self::linterStage('deep', [], ['uses' => 'b'])]);

        $report = WorkflowLinter::lint(
            $a,
            [],
            self::UNIVERSE,
            self::includeResolver(['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d]),
        );

        self::assertSame(1, $report->errorCount(), 'the walk refuses at the offending edge once');
        self::assertStringContainsString('uses-chain too deep: a -> b -> c -> d', $report->renderFindings());
    }

    public function testAnIncludeEdgeTheResolverHasNoVerdictOnStaysSilent(): void
    {
        $plan = new Workflow('a', 'ghost edge', [
            self::linterStage('call', [], ['uses' => 'ghost']),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE, self::includeResolver([]));

        self::assertFalse($report->hasFindings(), 'a null answer is no verdict from here');
    }

    /** A name no tier holds is the error the run would meet at that stage; the loader's message names the tiers searched. */
    public function testAnIncludeNoTierHoldsIsALintError(): void
    {
        $plan = new Workflow('a', 'ghost edge', [
            self::linterStage('call', [], ['uses' => 'ghost']),
        ]);
        $resolver = static function (string $name): ?Workflow {
            throw new WorkflowLoadException("Workflow '{$name}' not found at /p/.candy-code/workflows/{$name}.yaml, /h/.candy-code/workflows/{$name}.yaml");
        };

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE, $resolver);

        self::assertSame(1, $report->errorCount());
        self::assertStringContainsString("[call] uses: ghost cannot be loaded: Workflow 'ghost' not found at /p/.candy-code/workflows/ghost.yaml, /h/.candy-code/workflows/ghost.yaml", $report->renderFindings());
    }

    /** As a count, a stage with every tool of the session and one with none both read 0. */
    public function testTheTableTellsAllToolsFromNoTools(): void
    {
        $workflow = (new WorkflowRegistry(sys_get_temp_dir()))->fromYamlString(<<<'YAML'
            name: t
            stages:
              - {name: all, prompt: p}
              - {name: bare, prompt: p, tools: []}
              - {name: two, prompt: p, tools: [Read, Grep]}
              - {name: mix, tasks: [{prompt: p}, {prompt: q, tools: [Read]}]}
              - {name: run, type: command, command: [ls]}
            YAML);

        preg_match_all('/^(all|bare|two|mix|run) *\|[^|]*\|[^|]*\| *([^|]*?) *\|/m', WorkflowLinter::lint($workflow)->renderPlanTable(), $cells);
        self::assertSame(['all' => 'session', 'bare' => 'none', 'two' => '2', 'mix' => 'session + 1', 'run' => '—'], array_combine($cells[1], $cells[2]));
    }

    /** One warning per unservable name, every asking step listed, and the plan table shows the substitution. */
    public function testAnUnservableModelIsOneWarningAndTheTableShowsWhatRuns(): void
    {
        $plan = new Workflow('m', 'models', [
            self::linterStage('a', [new WorkflowTask('coder', 'one', name: 'r1s', model: 'sonnet', preset: 'reviewer')]),
            self::linterStage('b', [new WorkflowTask('coder', 'two', name: 'r2s', model: 'Sonnet')]),
            self::linterStage('c', [new WorkflowTask('coder', 'three', model: 'served/x')]),
        ]);
        $probe = static fn (string $asked): ?array => match (strtolower($asked)) {
            'sonnet' => ['runsOn' => 'qwen', 'why' => 'a Claude Code tier name no sglang model answers to'],
            default => null,
        };

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE, null, null, $probe);

        self::assertSame(0, $report->errorCount(), $report->renderFindings());
        self::assertSame(1, $report->warningCount(), $report->renderFindings());
        self::assertStringContainsString('model "sonnet" (preset reviewer; asked by a/r1s, b/r2s), a Claude Code tier name no sglang model answers to; at run time these agents run on "qwen"', $report->renderFindings());
        $table = $report->renderPlanTable();
        self::assertStringContainsString('reviewer:r1s', $table, 'a preset names what the step runs as');
        self::assertStringContainsString('sonnet → qwen', $table);
        self::assertStringContainsString('served/x', $table);
    }

    public function testAModelThatIsNotAnIdIsALintError(): void
    {
        $plan = new Workflow('m', 'models', [
            self::linterStage('a', [new WorkflowTask('coder', 'one', model: 'two words')]),
        ]);

        $report = WorkflowLinter::lint($plan, [], self::UNIVERSE);

        self::assertSame(1, $report->errorCount());
        self::assertStringContainsString('model "two words" is not a model id', $report->renderFindings());
    }

    public function testWithoutAResolverTheIncludeLegIsSkippedEntirely(): void
    {
        // Legacy shape: a pre-C11 three-arg caller must get its pre-C11
        // verdict even on a cyclic plan — the leg does not exist without a
        // registry view. This is the byte-compatibility pin for the other
        // (unwired) lint entry points.
        $plan = new Workflow('a', 'self-including', [
            self::linterStage('body', [], ['uses' => 'a']),
        ]);

        self::assertFalse(WorkflowLinter::lint($plan, [], self::UNIVERSE)->hasFindings());
    }

    /**
     * @param array<string, Workflow> $byName
     */
    private static function includeResolver(array $byName): callable
    {
        return static fn (string $name): ?Workflow => $byName[$name] ?? null;
    }

    /**
     * @param list<WorkflowTask> $tasks
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public function testAReviewFixLoopLintsItsSlotsTokensAndBounds(): void
    {
        $schema = \SugarCraft\Code\Workflows\ReviewFix\ReviewVerdictSchema::schema();
        $reviewer = new WorkflowTask('reviewer', 'review r{{round}} {{history}} {{lastFix}}', ['Read'], name: 'r', outputSchema: $schema);
        $fixer = new WorkflowTask('coder', 'fix {{findings}}', ['Edit'], name: 'fix');
        $clean = WorkflowLinter::lint(new Workflow('rf', 'd', [
            ['name' => 'loop', 'type' => 'review-fix', 'reviewers' => [$reviewer], 'fixer' => $fixer, 'max' => 6, 'blocking' => ['critical', 'major'], 'onExhausted' => 'fail'],
        ]), [], self::UNIVERSE);
        self::assertFalse($clean->hasFindings(), $clean->renderFindings());
        self::assertStringContainsString('review-fix max 6', $clean->renderPlanTable());
        self::assertStringContainsString('reviewer:r, coder:fix', $clean->renderPlanTable());

        $noisy = WorkflowLinter::lint(new Workflow('rf', 'd', [
            ['name' => 'loop', 'type' => 'review-fix', 'reviewers' => [new WorkflowTask('reviewer', 'review', ['Edit'], name: 'r', outputSchema: $schema), new WorkflowTask('reviewer', 'other', ['Read'], name: 'own', outputSchema: ['type' => 'object'])],
                'fixer' => new WorkflowTask('coder', 'fix', ['Read'], retries: 2, name: 'fix'), 'stall' => 3, 'max' => 3, 'blocking' => ['critical'], 'onExhausted' => 'fail'],
            ['name' => 'loose', 'type' => 'review-fix', 'reviewers' => [$reviewer], 'fixer' => $fixer, 'blocking' => ['critical'], 'onExhausted' => 'fail'],
            self::linterStage('outside', [new WorkflowTask('coder', 'act on {{findings}} and {{reviews}}', ['Read'])]),
        ]), [], self::UNIVERSE)->renderFindings();
        self::assertStringContainsString('reviewer r can write the checkout', $noisy);
        self::assertStringContainsString("reviewer own's outputSchema is not a review verdict", $noisy);
        self::assertStringContainsString('the fixer cannot write the checkout', $noisy);
        self::assertStringContainsString('the fixer has retries', $noisy);
        self::assertStringContainsString('stall 3 is not below max 3', $noisy);
        self::assertStringContainsString('warning [loose] unbounded: only maxAgents (1000) stops this loop. Bound it with max: or stall:.', $noisy);
        self::assertStringContainsString('error [outside] {{findings}} is set only inside a type: review-fix loop', $noisy);
        self::assertStringContainsString('{{reviews}} is set only inside a type: review-fix loop', $noisy);
    }

    public function testAReviewFixMapStepLintsLikeTheStage(): void
    {
        $schema = \SugarCraft\Code\Workflows\ReviewFix\ReviewVerdictSchema::schema();
        $report = WorkflowLinter::lint(new Workflow('rfm', 'd', [
            ['name' => 'drive', 'type' => 'map', 'from' => ['context' => 'xs'], 'steps' => [
                ['name' => 'impl', 'type' => 'stage', 'tasks' => [new WorkflowTask('coder', 'do {{item}}', ['Edit'], name: 'impl')]],
                ['name' => 'review', 'type' => 'review-fix',
                    'reviewers' => [new WorkflowTask('reviewer', 'r{{round}} {{item}} {{fix.results}} {{impl.results}}', ['Read'], name: 'r', outputSchema: $schema)],
                    'judge' => new WorkflowTask('judge', 'j {{reviews}}', [], name: 'adj', outputSchema: $schema, toolsSet: true),
                    'fixer' => new WorkflowTask('coder', 'fix {{findings}}', ['Edit'], name: 'fix'), 'stall' => 2, 'blocking' => ['critical'], 'onExhausted' => 'fail'],
                ['name' => 'report', 'type' => 'stage', 'tasks' => [new WorkflowTask('w', 'clean? {{review.output}}', ['Read'], name: 'report')]],
            ]],
        ]), ['xs' => ['a']], self::UNIVERSE);

        self::assertFalse($report->hasErrors(), $report->renderFindings());
        self::assertStringNotContainsString('{{findings}}', $report->renderFindings());
        self::assertStringContainsString('drive/review', $report->renderPlanTable());
        self::assertStringContainsString('reviewer:r, judge:adj, coder:fix', $report->renderPlanTable());
    }

    private static function linterStage(string $name, array $tasks, array $extra = []): array
    {
        return ['name' => $name, 'type' => 'stage', 'tasks' => $tasks] + $extra;
    }
}
