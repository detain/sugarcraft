<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows\ReviewFix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixLoop;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixSpec;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixState;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * The loop on its own, through the closures the engine hands it: what each
 * round reads, what it records, and every way it stops, with no engine,
 * registry or pool in the way.
 */
final class ReviewFixLoopTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    /** @var list<array<array-key, mixed>> the context each review wave saw */
    private array $reviewContexts = [];

    /** @var list<string> */
    private array $reviews = [];

    /** @var list<ReviewFixState> */
    private array $rounds = [];

    private string $fixStatus = 'completed';

    public function testAResumedLoopRestoresTheFixRowAndContinuesAtTheNextRound(): void
    {
        $this->reviews = [ReviewFixHarness::verdict([])];
        $record = ['key' => 'fix', 'output' => '{"sha":"s2"}', 'schema' => true];
        $state = (new ReviewFixState())
            ->withSettledRound(['round' => 1, 'counts' => [], 'findings' => [['id' => 'x']], 'tokens' => 5], 'one', $record, 5, ['x'], 1)
            ->withSettledRound(['round' => 2, 'counts' => [], 'findings' => [['id' => 'y']], 'tokens' => 5], 'two', $record, 10, ['y'], 1);

        $result = $this->loop()->run('loop', self::spec(), ['keep' => 'me'], $state);

        self::assertTrue($result['completed']);
        self::assertSame(['restore fix', 'review'], $this->calls, 'the recorded fix row is put back before round 3 reviews');
        self::assertSame(3, $this->reviewContexts[0]['round']);
        self::assertSame('two', $this->reviewContexts[0]['lastFix']);
        self::assertSame('{"sha":"s2"}', $this->reviewContexts[0]['restored']);
        self::assertSame('me', $this->reviewContexts[0]['keep']);
        self::assertSame([1, 2, 3], array_column($result['document']['history'], 'round'));
        self::assertSame(11, $result['document']['tokens'], 'the recorded tokens carry, plus this round\'s review');
    }

    public function testEverySettledFixRoundIsReportedWithTheStateSoFar(): void
    {
        $this->reviews = [ReviewFixHarness::verdict([['major', 'a']]), ReviewFixHarness::verdict([['critical', 'b']]), ReviewFixHarness::verdict([['nit', 'c']])];

        $result = $this->loop()->run('loop', self::spec(), []);

        self::assertSame('clean', $result['verdict']);
        self::assertSame(['c'], array_column($result['document']['deferred'], 'id'), 'a nit does not block; it is deferred');
        self::assertSame([1, 2], array_map(static fn (ReviewFixState $s): int => $s->rounds, $this->rounds), 'the clean round settles the loop, not a fix');
        self::assertSame(['a'], $this->rounds[0]->fingerprints);
        self::assertSame('{"sha":"fix-1"}', $this->rounds[0]->fixRecord['output'] ?? null);
        self::assertSame(['completed'], array_unique(array_column(array_column($this->rounds[1]->history, 'fix'), 'status')));
        self::assertSame(['sha' => 'fix-2'], $this->rounds[1]->history[1]['fix']['data'] ?? null, 'a schema\'d fixer row is kept as data');
    }

    public function testAFailedFixerFailsTheLoopAndRecordsTheRound(): void
    {
        $this->reviews = [ReviewFixHarness::verdict([['major', 'a']])];
        $this->fixStatus = 'failed';

        $result = $this->loop()->run('loop', self::spec(), []);

        self::assertFalse($result['completed']);
        self::assertSame('failed', $result['verdict']);
        self::assertStringStartsWith("review-fix 'loop' round 1: the fixer ", (string) $result['error']);
        self::assertSame('failed', $result['document']['history'][0]['fix']['status']);
        self::assertSame(['a'], array_column($result['document']['findings'], 'id'), 'the findings the fix did not settle stay open');
        self::assertSame([], $this->rounds, 'a failed round is not a settled one');
    }

    public function testACancelledReviewerAndAStopRequestEndTheLoopBeforeAnotherDispatch(): void
    {
        $cancelled = new ReviewFixLoop(
            reviewWave: static fn (array $tasks): array => [['a', null]],
            dispatch: fn () => self::fail('nothing is dispatched after a cancelled review'),
            restoreFix: static fn (array $context): array => $context,
        );
        self::assertSame("review-fix 'loop' round 1: reviewer 'a' was cancelled before it answered", $cancelled->run('loop', self::spec(), [])['error']);

        $stopped = new ReviewFixLoop(
            reviewWave: fn () => self::fail('a stop request is honored before the reviewers run'),
            dispatch: fn () => self::fail('nothing is dispatched'),
            restoreFix: static fn (array $context): array => $context,
            shouldStop: static fn (): string => 'the run was paused',
        );
        self::assertSame("review-fix 'loop' stopped before round 1: the run was paused", $stopped->run('loop', self::spec(), [])['error']);
    }

    public function testAReviewerSomebodyStoppedIsNotStartedAgain(): void
    {
        $waves = 0;
        $loop = new ReviewFixLoop(
            reviewWave: static function () use (&$waves): array {
                ++$waves;

                return [['a', new AgentResult(agentId: 'a', status: AgentStatus::Stopped)]];
            },
            dispatch: fn () => self::fail('nothing is dispatched after a stopped review'),
            restoreFix: static fn (array $context): array => $context,
        );

        $outcome = $loop->run('loop', self::spec(), []);

        self::assertSame(1, $waves);
        self::assertStringContainsString("reviewer 'a' was stopped", (string) $outcome['error']);
    }

    public function testAFailedReviewerIsAskedOnceMoreAndTheOthersAreKept(): void
    {
        $waves = [];
        $failures = 1;
        $loop = new ReviewFixLoop(
            reviewWave: static function (array $tasks) use (&$waves, &$failures): array {
                $names = array_map(static fn (WorkflowTask $t): string => (string) $t->name, $tasks);
                $waves[] = $names;

                return array_map(static function (string $name) use (&$failures): array {
                    $failed = $name === 'b' && $failures-- > 0;

                    return [$name, self::agentResult($failed ? '' : ReviewFixHarness::verdict([]), $failed ? AgentStatus::Failed : AgentStatus::Completed)];
                }, array_values($names));
            },
            dispatch: fn () => self::fail('a clean round runs no fixer'),
            restoreFix: static fn (array $context): array => $context,
        );
        $spec = new ReviewFixSpec([new WorkflowTask('reviewer', 'a', name: 'a'), new WorkflowTask('reviewer', 'b', name: 'b')], new WorkflowTask('coder', 'fix', name: 'fix'), max: 5);

        $result = $loop->run('loop', $spec, []);
        self::assertSame('clean', $result['verdict'], (string) $result['error']);
        self::assertSame([['a', 'b'], [1 => 'b']], $waves, 'asked again as the second reviewer it is');
        self::assertSame(3, $result['document']['tokens'], 'both attempts are counted');

        $waves = [];
        $failures = 2;
        self::assertSame("review-fix 'loop' round 1: reviewer 'b' failed: broke", $loop->run('loop', $spec, [])['error']);
        self::assertSame([['a', 'b'], [1 => 'b']], $waves, 'once, not until it answers');
    }

    private function loop(): ReviewFixLoop
    {
        return new ReviewFixLoop(
            reviewWave: function (array $tasks, array $context): array {
                $this->calls[] = 'review';
                $this->reviewContexts[] = $context;
                $output = count($this->reviews) > 1 ? array_shift($this->reviews) : $this->reviews[0];

                return [['r', self::agentResult($output, AgentStatus::Completed)]];
            },
            dispatch: function (WorkflowTask $task, array $context, string $fallback): array {
                $this->calls[] = 'fix';
                $n = count(array_filter($this->calls, static fn (string $c): bool => $c === 'fix'));
                $output = '{"sha":"fix-' . $n . '"}';

                return [
                    self::agentResult($output, AgentStatus::from($this->fixStatus)),
                    $context,
                    ['key' => 'fix', 'output' => $output, 'schema' => true],
                ];
            },
            restoreFix: function (array $context, array $row): array {
                $this->calls[] = 'restore ' . $row['key'];

                return ['restored' => $row['output']] + $context;
            },
            onRound: function (ReviewFixState $state): void {
                $this->rounds[] = $state;
            },
        );
    }

    private static function spec(): ReviewFixSpec
    {
        return new ReviewFixSpec([new WorkflowTask('reviewer', 'review', name: 'r')], new WorkflowTask('coder', 'fix', name: 'fix'), max: 5);
    }

    private static function agentResult(string $output, AgentStatus $status): AgentResult
    {
        return new AgentResult(
            agentId: 'x',
            status: $status,
            output: $output,
            tokensUsed: 1,
            error: $status === AgentStatus::Completed ? null : new \RuntimeException('broke'),
        );
    }
}
