<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\LoopDeadline;
use SugarCraft\Code\Support\ForkedWork;

/**
 * One child of {@see DirectoryReads::each()}, asking about one directory after
 * another, and the watch that notices when it gets no further.
 *
 * DELIBERATELY MUTABLE: the live record of one process.
 *
 * @internal
 */
final class DirectoryRound
{
    private readonly CancellationSource $stop;

    private ?LoopDeadline $watch = null;

    /** @var int|null answers so far, or null before the child has begun */
    private ?int $heard = null;

    private bool $over = false;

    /** @var PromiseInterface<mixed> settles when the child is gone */
    private PromiseInterface $gone;

    private function __construct()
    {
        $this->stop = new CancellationSource();
    }

    /**
     * @param \Closure(\Closure(mixed): void): void $work reports null once it has begun, then each answer
     * @param \Closure(array{int, mixed}): void $onAnswer
     * @param \Closure(): void $onDone the child asked all it had to
     * @param \Closure(PromiseInterface<mixed>): void $onStall it waits for a directory that does not
     *        answer; given a promise that settles when it is gone
     */
    public static function start(\Closure $work, \Closure $onAnswer, \Closure $onDone, \Closure $onStall): self
    {
        $round = new self();
        $round->gone = ForkedWork::run($work, $round->stop, progress: static function (mixed $report) use ($round, $onAnswer): void {
            if ($round->over) {
                return;
            }
            $round->heard = $report === null ? 0 : (int) $round->heard + 1;
            if (\is_array($report)) {
                $onAnswer($report);
            }
        });
        $round->watch($onStall);
        $finished = static function () use ($round, $onDone): void {
            if (!$round->over) {
                $round->end();
                $onDone();
            }
        };
        $round->gone->then($finished, $finished);

        return $round;
    }

    /** @return PromiseInterface<mixed> settles when the child is gone, however it ended */
    public function gone(): PromiseInterface
    {
        return $this->gone->catch(static fn (): mixed => null);
    }

    /** Nobody waits for this child any more. */
    public function end(): void
    {
        $this->over = true;
        $this->watch?->disarm();
        $this->stop->cancel();
    }

    /**
     * Look again after {@see DirectoryReads::STALL_SECONDS} whether an answer
     * came. A child that has not begun yet is the machine's fault, not a
     * directory's, and gets more time.
     */
    private function watch(\Closure $onStall): void
    {
        $before = $this->heard;
        $this->watch = LoopDeadline::arm(Loop::get(), DirectoryReads::STALL_SECONDS, function () use ($onStall, $before): void {
            if ($this->over) {
                return;
            }
            if ($this->heard === null || $this->heard !== $before) {
                $this->watch($onStall);

                return;
            }
            $this->end();
            $onStall($this->gone());
        });
    }
}
