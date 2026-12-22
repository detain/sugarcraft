<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;

/** A list asked for every few seconds opens the files of a run only when they changed. */
final class WorkflowRunCatalogTest extends TestCase
{
    private const PLAN_RUN = 'plan-0a1b2c3d-1';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/cc-run-catalog-' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    public function testARunIsReadAgainOnlyWhenOneOfItsFilesChanged(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->dir, self::PLAN_RUN);
        $journal->runStarted(self::PLAN_RUN, 'first', ['one'], 's1');
        $first = WorkflowRunCatalog::in($this->dir)->run(self::PLAN_RUN);
        self::assertSame(['first', 's1'], [$first->name, $first->session]);
        self::assertNotSame($first, WorkflowRunCatalog::in($this->dir)->run(self::PLAN_RUN), 'too young to be told from a second write');

        $this->settle();
        $kept = WorkflowRunCatalog::in($this->dir)->run(self::PLAN_RUN);
        self::assertSame($kept, WorkflowRunCatalog::in($this->dir . '/')->runs()[0]);

        $journal->runEnded('completed', 1, 0.0);
        $ended = WorkflowRunCatalog::in($this->dir)->run(self::PLAN_RUN);
        self::assertNotSame($kept, $ended);
        self::assertSame('first', $ended->name);
    }

    /** Wait until the files' change times, which nothing can set, are behind the clock by enough to be trusted. */
    private function settle(): void
    {
        $file = WorkflowRunCatalog::in($this->dir)->run(self::PLAN_RUN)->journal;
        for ($i = 0; $i < 60; $i++) {
            \clearstatcache(true, $file);
            if ((int) \filectime($file) < \time() - 1) {
                return;
            }
            \usleep(100_000);
        }
        self::fail('the clock does not move');
    }
}
