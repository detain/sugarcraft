<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixSpec;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixState;
use SugarCraft\Code\Workflows\ReviewFix\ReviewVerdict;
use SugarCraft\Code\Workflows\ReviewFix\ReviewVerdictSchema;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * The review-fix value types: the engine-owned verdict schema and its
 * superset law, verdict parsing, fingerprints and merging, the declaration
 * and the recorded round state.
 */
final class ReviewVerdictTest extends TestCase
{
    public function testTheBuiltInSchemaIsItsOwnSuperset(): void
    {
        self::assertNull(ReviewVerdictSchema::supersetRefusal(ReviewVerdictSchema::schema()));
    }

    public function testAnExtendedSchemaIsASupersetAndANarrowedOneIsNot(): void
    {
        $extended = ReviewVerdictSchema::schema();
        $extended['properties']['approve'] = ['type' => 'boolean'];
        $extended['properties']['findings']['items']['properties']['fix_hint'] = ['type' => 'string'];
        $extended['properties']['findings']['items']['properties']['severity']['enum'] = ['critical', 'major'];
        self::assertNull(ReviewVerdictSchema::supersetRefusal($extended), 'extra fields and a narrower severity enum are fine');

        $viaRef = ['type' => 'object', 'properties' => ['findings' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/f']], 'summary' => ['type' => 'string']], 'required' => ['findings', 'summary'],
            '$defs' => ['f' => ReviewVerdictSchema::schema()['properties']['findings']['items']]];
        self::assertNull(ReviewVerdictSchema::supersetRefusal($viaRef), 'a local $ref is followed');

        $noSummary = ReviewVerdictSchema::schema();
        $noSummary['required'] = ['findings'];
        self::assertSame('the verdict must still require summary', ReviewVerdictSchema::supersetRefusal($noSummary));

        $retyped = ReviewVerdictSchema::schema();
        $retyped['properties']['findings']['items']['properties']['line'] = ['type' => 'string'];
        self::assertSame('a finding\'s "line" must be of type integer', ReviewVerdictSchema::supersetRefusal($retyped));

        $unranked = ReviewVerdictSchema::schema();
        $unranked['properties']['findings']['items']['properties']['severity']['enum'] = ['blocker'];
        self::assertStringContainsString('must be an enum drawn from critical, major, minor, nit', (string) ReviewVerdictSchema::supersetRefusal($unranked));

        self::assertSame('the verdict must be an object schema with properties', ReviewVerdictSchema::supersetRefusal(['type' => 'object']));
    }

    public function testParseRefusesWhatTheEngineCannotRank(): void
    {
        $verdict = ReviewVerdict::parse('{"findings":[{"severity":"major","title":"t","detail":"d"}],"summary":"s","approve":true}');
        self::assertSame(['critical' => 0, 'major' => 1, 'minor' => 0, 'nit' => 0], $verdict->counts());
        self::assertSame('s', $verdict->summary);

        foreach ([
            'not json' => 'not a JSON object',
            '[]' => 'not a JSON object',
            '{"summary":"s"}' => '"findings" is not a list',
            '{"findings":[{"severity":"blocker","title":"t"}]}' => 'finding #1 has no severity',
            '{"findings":[{"severity":"nit"}]}' => 'finding #1 has no title',
            '{"findings":["x"]}' => 'finding #1 is not an object',
        ] as $json => $why) {
            try {
                ReviewVerdict::parse($json);
                self::fail("{$json} parsed");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testFingerprintsPreferTheIdAndOtherwiseHashWhatAndWhere(): void
    {
        self::assertSame('F-1', ReviewVerdict::fingerprint(['id' => ' F-1 ', 'severity' => 'major', 'title' => 'a']));
        $a = ReviewVerdict::fingerprint(['severity' => 'major', 'file' => 'x.php', 'title' => 'a', 'detail' => 'one wording']);
        $b = ReviewVerdict::fingerprint(['severity' => 'major', 'file' => 'x.php', 'title' => 'a', 'detail' => 'another wording', 'line' => 9]);
        self::assertSame($a, $b, 'detail and line may drift between rounds; the finding is the same');
        self::assertNotSame($a, ReviewVerdict::fingerprint(['severity' => 'minor', 'file' => 'x.php', 'title' => 'a']));
    }

    public function testMergeTagsReviewersAndCountsADuplicateOnceAtItsWorstSeverity(): void
    {
        $merged = ReviewVerdict::merge([
            'static' => ReviewVerdict::parse('{"findings":[{"id":"a","severity":"minor","title":"t","detail":"d"}],"summary":"one"}'),
            'exec' => ReviewVerdict::parse('{"findings":[{"id":"a","severity":"critical","title":"t","detail":"d"},{"id":"b","severity":"nit","title":"u","detail":"d"}],"summary":"two"}'),
        ]);

        self::assertSame([['a', 'critical', 'static'], ['b', 'nit', 'exec']], array_map(static fn (array $f): array => [$f['id'], $f['severity'], $f['reviewer']], $merged->findings));
        self::assertSame("static: one\nexec: two", $merged->summary);
        self::assertSame(['a'], array_column($merged->blocking(['critical', 'major']), 'id'));
        self::assertSame(['b'], array_column($merged->deferred(['critical', 'major']), 'id'));
    }

    public function testTheSpecRefusesWhatNoLoopCanRun(): void
    {
        $task = new WorkflowTask('coder', 'p');
        foreach ([
            [fn () => new ReviewFixSpec([], $task), 'at least one reviewer'],
            [fn () => new ReviewFixSpec([$task], $task, max: 0), '"max" must be at least 1'],
            [fn () => new ReviewFixSpec([$task], $task, stall: 0), '"stall" must be at least 1'],
            [fn () => new ReviewFixSpec([$task], $task, blocking: ['blocker']), '"blocking" must list severities'],
            [fn () => new ReviewFixSpec([$task], $task, onExhausted: 'retry'), '"onExhausted" must be fail or complete'],
            [fn () => new ReviewFixSpec([$task], $task, budgetTokens: 0), '"budget.tokens" must be at least 1'],
            [fn () => ReviewFixSpec::fromStage(['reviewers' => [$task]]), 'needs a fixer task'],
        ] as [$build, $why]) {
            try {
                $build();
                self::fail("built: {$why}");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testTheSpecRoundTripsThroughTheStageArrayAndItsWithersCopy(): void
    {
        $reviewer = new WorkflowTask('reviewer', 'r', name: 'r');
        $fixer = new WorkflowTask('coder', 'f', name: 'fix');
        $spec = new ReviewFixSpec([$reviewer], $fixer, max: 4, stall: 2, budgetTokens: 900);

        $again = ReviewFixSpec::fromStage($spec->toStage());
        self::assertEquals($spec, $again);
        self::assertSame([['reviewer r', $reviewer], ['fixer', $fixer]], ReviewFixSpec::stageTasks($spec->toStage()));

        $changed = $spec->withMax(9)->withStall(null)->withBlocking(['critical'])->withOnExhausted('complete')->withBudgetTokens(null)->withJudge($reviewer);
        self::assertSame([4, 2, ['critical', 'major'], 'fail', 900, null], [$spec->max, $spec->stall, $spec->blocking, $spec->onExhausted, $spec->budgetTokens, $spec->judge], 'the receiver is untouched');
        self::assertSame([9, null, ['critical'], 'complete', null, $reviewer], [$changed->max, $changed->stall, $changed->blocking, $changed->onExhausted, $changed->budgetTokens, $changed->judge]);
        self::assertSame(['judge', $reviewer], ReviewFixSpec::stageTasks($changed->toStage())[1]);
    }

    public function testTheRoundStateRoundTripsAndRefusesAForeignRecord(): void
    {
        $state = (new ReviewFixState())->withSettledRound(
            ['round' => 1, 'counts' => ['major' => 1], 'findings' => [['id' => 'x', 'severity' => 'major', 'title' => 't']], 'fix' => ['status' => 'completed']],
            'fixed',
            ['key' => 'fix', 'output' => '{"sha":"s"}', 'schema' => true],
            12,
            ['x'],
            1,
        );

        self::assertEquals($state, ReviewFixState::fromArray(json_decode((string) json_encode($state->toArray()), true)));
        self::assertSame([['round' => 1, 'counts' => ['major' => 1], 'findingIds' => ['x'], 'fixStatus' => 'completed']], $state->promptHistory());
        self::assertNull(ReviewFixState::fromArray(null));
        self::assertNull(ReviewFixState::fromArray(['rounds' => 0]));
        self::assertNull(ReviewFixState::fromArray(['rounds' => 2] + $state->toArray()), 'a round count that disagrees with its history is not trusted');
        self::assertNull(ReviewFixState::fromArray(['fixRecord' => ['key' => 1]] + $state->toArray()));
    }
}
