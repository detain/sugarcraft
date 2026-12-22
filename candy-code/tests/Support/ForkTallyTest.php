<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\ForkTally;

/** @see ForkTally */
final class ForkTallyTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
    }

    public function testTheParentReadsWhatItsForksAdded(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required to fork');
        }
        $tally = ForkTally::new();
        self::assertSame(0, $tally->count());
        self::assertFalse($tally->inFork());

        foreach ([1, 2] as $adds) {
            $pid = $this->forkTracked();
            if ($pid === 0) {
                for ($i = 0; $i < $adds && $tally->inFork(); $i++) {
                    $tally->add();
                }
                ForkedChild::exitNow(0);
            }
            pcntl_waitpid($pid, $status);
        }
        $tally->add();

        self::assertSame(4, $tally->count());
    }
}
