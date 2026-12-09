<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SugarCraft\Releases\RetryPolicy;

/**
 * Typed backoff as a value object: the curve is arithmetic the caller can
 * read, and the only effect is the injected sleeper. Nothing here waits a
 * real second — the sleeper seam is the test's clock, and every pin checks
 * the delay the policy PAID, so a respelled curve or a dropped ceiling goes
 * red instead of quietly rescheduling the fleet.
 */
final class RetryPolicyTest extends TestCase
{
    public function testTheDefaultPolicyIsThreeExponentialStepsFromOneSecond(): void
    {
        $policy = RetryPolicy::new();

        self::assertSame(RetryPolicy::BACKOFF_EXPONENTIAL, $policy->backoff);
        self::assertSame(3, $policy->attempts);
        self::assertSame(1.0, $policy->baseDelaySeconds);
        self::assertSame(30.0, $policy->maximumDelaySeconds);
    }

    public function testNoneGrantsExactlyOneCallAndNeverDelays(): void
    {
        $policy = RetryPolicy::none();

        self::assertSame(1, $policy->attempts);
        self::assertSame(0.0, $policy->delayFor(1));
    }

    public function testTheConstantCurveNeverGrows(): void
    {
        $policy = RetryPolicy::new(RetryPolicy::BACKOFF_CONSTANT)->withBaseDelaySeconds(0.5);

        self::assertSame(0.5, $policy->delayFor(1));
        self::assertSame(0.5, $policy->delayFor(7));
    }

    public function testTheLinearCurveGrowsByTheStepNumber(): void
    {
        $policy = RetryPolicy::new(RetryPolicy::BACKOFF_LINEAR)->withBaseDelaySeconds(1.5);

        self::assertSame(1.5, $policy->delayFor(1));
        self::assertSame(3.0, $policy->delayFor(2));
        self::assertSame(6.0, $policy->delayFor(4));
    }

    public function testTheExponentialCurveDoublesEachStep(): void
    {
        $policy = RetryPolicy::new(RetryPolicy::BACKOFF_EXPONENTIAL);

        self::assertSame(1.0, $policy->delayFor(1));
        self::assertSame(2.0, $policy->delayFor(2));
        self::assertSame(4.0, $policy->delayFor(3));
    }

    public function testEveryCurveSitsUnderTheCeiling(): void
    {
        foreach ([RetryPolicy::BACKOFF_LINEAR, RetryPolicy::BACKOFF_EXPONENTIAL] as $kind) {
            $policy = RetryPolicy::new($kind)->withMaximumDelaySeconds(2.25);
            self::assertSame(2.25, $policy->delayFor(9), $kind);
        }
        self::assertSame(2.25, RetryPolicy::new(RetryPolicy::BACKOFF_CONSTANT)
            ->withBaseDelaySeconds(9.0)->withMaximumDelaySeconds(2.25)->delayFor(1), 'constant clamps to the ceiling like every other curve');
    }

    public function testAttemptNumbersBelowOneFloorToTheFirstStep(): void
    {
        $policy = RetryPolicy::new(RetryPolicy::BACKOFF_EXPONENTIAL);

        self::assertSame(1.0, $policy->delayFor(0));
        self::assertSame(1.0, $policy->delayFor(-5));
    }

    public function testWithersDeriveAndNeverMutate(): void
    {
        $base = RetryPolicy::new();
        $step = $base->withAttempts(5)->withBackoff(RetryPolicy::BACKOFF_LINEAR);

        self::assertSame(3, $base->attempts);
        self::assertNotSame($base, $step);
        self::assertSame(5, $step->attempts);
        self::assertSame(RetryPolicy::BACKOFF_LINEAR, $step->backoff);
        self::assertSame(RetryPolicy::BACKOFF_EXPONENTIAL, $base->backoff);
    }

    public function testAnUnknownBackoffNameIsRefusedAtTheDoor(): void
    {
        $this->expectRefusedPolicy(static fn () => RetryPolicy::new('jitter'));
    }

    public function testZeroAttemptsIsRefusedAtTheDoor(): void
    {
        $this->expectRefusedPolicy(static fn () => RetryPolicy::new()->withAttempts(0));
    }

    public function testANegativeBaseDelayIsRefusedAtTheDoor(): void
    {
        $this->expectRefusedPolicy(static fn () => RetryPolicy::new()->withBaseDelaySeconds(-0.1));
    }

    public function testAnInfiniteCeilingIsRefusedAtTheDoor(): void
    {
        $this->expectRefusedPolicy(static fn () => RetryPolicy::new()->withMaximumDelaySeconds(\INF));
    }

    public function testOnlyTransientServerAnswersAreRetryable(): void
    {
        self::assertTrue(RetryPolicy::retryableStatus(429));
        self::assertTrue(RetryPolicy::retryableStatus(500));
        self::assertTrue(RetryPolicy::retryableStatus(503));
        self::assertFalse(RetryPolicy::retryableStatus(200));
        self::assertFalse(RetryPolicy::retryableStatus(404));
        self::assertFalse(RetryPolicy::retryableStatus(422));
    }

    public function testASuccessfulOperationCostsNoSleep(): void
    {
        $slept = [];
        $value = RetryPolicy::new()->withSleeper($this->collector($slept))
            ->run(static fn () => 'answer');

        self::assertSame('answer', $value);
        self::assertSame([], $slept);
    }

    public function testTheBudgetReissuesUntilTheOperationSucceeds(): void
    {
        $slept = [];
        $told = [];
        $calls = 0;
        $value = RetryPolicy::new()
            ->withSleeper($this->collector($slept))
            ->run(
                static function () use (&$calls): string {
                    $calls++;
                    if ($calls < 3) {
                        throw new \RuntimeException('not yet');
                    }

                    return 'third-time-lucky';
                },
                static fn (\Throwable $t): bool => true,
                $this->recorder($told),
            );

        self::assertSame('third-time-lucky', $value);
        self::assertSame(3, $calls);
        self::assertSame([1.0, 2.0], $slept, 'the exponential steps actually paid through the seam');
        self::assertSame([1, 2], $told);
    }

    public function testTheLastFailureRethrowsWhenTheBudgetDies(): void
    {
        $slept = [];
        $calls = 0;
        try {
            RetryPolicy::new()->withAttempts(2)
                ->withSleeper($this->collector($slept))
                ->run(
                    static function () use (&$calls): void {
                        $calls++;
                        throw new \RuntimeException('attempt ' . $calls);
                    },
                    static fn (\Throwable $t): bool => true,
                );
            self::fail('the budget must rethrow');
        } catch (\RuntimeException $t) {
            self::assertSame('attempt 2', $t->getMessage());
        }
        self::assertSame(2, $calls);
        self::assertSame([1.0], $slept, 'no sleep is paid after the terminal attempt');
    }

    public function testANonRetryableFailureEndsTheRunOnTheSpot(): void
    {
        $calls = 0;
        try {
            RetryPolicy::new()->withSleeper(static function (float $seconds): void {
                throw new \LogicException('must never sleep');
            })->run(static function () use (&$calls): void {
                $calls++;
                throw new \LogicException('terminal shape');
            });
            self::fail('the terminal failure must rethrow');
        } catch (\LogicException $t) {
            self::assertSame('terminal shape', $t->getMessage());
        }
        self::assertSame(1, $calls);
    }

    public function testTheDefaultRuleAcceptsTransferFailures(): void
    {
        $request = self::stubRequest();
        $calls = 0;
        $slept = [];
        try {
            RetryPolicy::new()->withAttempts(2)
                ->withSleeper($this->collector($slept))
                ->run(static function () use (&$calls, $request): void {
                    $calls++;
                    throw new ConnectException('still-stalled', $request);
                });
            self::fail('the exhausted budget must rethrow');
        } catch (TransferException $t) {
            self::assertSame('still-stalled', $t->getMessage());
        }
        self::assertSame(2, $calls, 'a transfer failure is retried under the default rule');
    }

    /** @param list<float> $slept */
    private function collector(array &$slept): \Closure
    {
        return static function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
        };
    }

    /** @param list<int> $told */
    private function recorder(array &$told): \Closure
    {
        return static function (\Throwable $t, int $attempt) use (&$told): void {
            $told[] = $attempt;
        };
    }

    private static function stubRequest(): RequestInterface
    {
        return new \GuzzleHttp\Psr7\Request('GET', 'http://release.invalid/x');
    }

    private function expectRefusedPolicy(\Closure $forge): void
    {
        try {
            $forge();
        } catch (\InvalidArgumentException $t) {
            self::assertNotSame('', $t->getMessage());

            return;
        }
        self::fail('the policy construction was expected to be refused');
    }
}
