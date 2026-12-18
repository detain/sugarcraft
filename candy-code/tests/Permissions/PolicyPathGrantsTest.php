<?php
declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PolicyPathGrants;

/**
 * The session store behind the two policy answers: what a file entry covers,
 * what a directory entry covers, and where the boundary between them bites.
 */
final class PolicyPathGrantsTest extends TestCase
{
    public function testAFileGrantCoversExactlyItsPath(): void
    {
        $grants = PolicyPathGrants::new()->withFile('/w/repo/.candy-code/workflows/deploy.php');

        self::assertTrue($grants->covers('/w/repo/.candy-code/workflows/deploy.php'));
        self::assertFalse($grants->covers('/w/repo/.candy-code/workflows/other.php'));
        self::assertFalse($grants->covers('/w/repo/.candy-code/agents/deploy.php'));
        self::assertFalse($grants->coveredByDirectory('/w/repo/.candy-code/workflows'));
    }

    public function testADirectoryGrantCoversTheRootAndAnythingBelowIt(): void
    {
        $grants = PolicyPathGrants::new()->withDir('/w/repo/.candy-code/workflows');

        self::assertTrue($grants->covers('/w/repo/.candy-code/workflows'));
        self::assertTrue($grants->covers('/w/repo/.candy-code/workflows/deploy.php'));
        self::assertTrue($grants->covers('/w/repo/.candy-code/workflows/nested/deep/x.php'));
        self::assertTrue($grants->coveredByDirectory('/w/repo/.candy-code/workflows'));
        self::assertTrue($grants->coveredByDirectory('/w/repo/.candy-code/workflows/nested'));
    }

    public function testTheBoundaryIsTheSeparatorNotTheSpelling(): void
    {
        $grants = PolicyPathGrants::new()->withDir('/w/repo/.candy-code/workflows');

        // SIBLING names that merely start with the granted spelling stay outside.
        self::assertFalse($grants->covers('/w/repo/.candy-code/workflows2/deploy.php'));
        self::assertFalse($grants->covers('/w/repo/.candy-code/workflows-old/deploy.php'));
        self::assertFalse($grants->covers('/w/repo/.candy-code/workflowx/deploy.php'));
        self::assertFalse($grants->coveredByDirectory('/w/repo/.candy-code/workflows2'));
    }

    public function testTheRootDirectoryGrantCoversEverything(): void
    {
        $grants = PolicyPathGrants::new()->withDir('/');

        self::assertTrue($grants->covers('/anything/at/all'));
        self::assertTrue($grants->coveredByDirectory('/anything/at/all'));
    }

    public function testAnsweringTwiceIsAnIdentity(): void
    {
        $grants = PolicyPathGrants::new()->withFile('/w/x')->withDir('/w/d');

        self::assertSame($grants, $grants->withFile('/w/x'));
        self::assertSame($grants, $grants->withDir('/w/d'));
        self::assertNotSame($grants, $grants->withFile('/w/y'));
    }

    public function testOnlyCanonicalAbsolutePathsMayBeStored(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PolicyPathGrants::new()->withFile('/w/repo/../repo/.candy-code/workflows/x.php');
    }

    public function testWithoutDropsOneGrantAndRefusesForeignNumbers(): void
    {
        $grants = PolicyPathGrants::new()->withFile('/w/a')->withDir('/w/b')->withFile('/w/c');

        $kept = $grants->without(0);
        self::assertFalse($kept->covers('/w/a'));
        self::assertTrue($kept->covers('/w/b'));
        self::assertTrue($kept->covers('/w/b/x'));
        self::assertTrue($kept->covers('/w/c'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no policy grant number 9.');

        $kept->without(9);
    }

    public function testAnEmptyStoreCoversNothing(): void
    {
        $grants = PolicyPathGrants::new();

        self::assertTrue($grants->isEmpty());
        self::assertFalse($grants->covers('/w/anything'));
        self::assertFalse($grants->coveredByDirectory('/w/anything'));
    }

    public function testRelativeAndEmptyPathsNeverCover(): void
    {
        $grants = PolicyPathGrants::new()->withDir('/w/repo/.candy-code/workflows');

        self::assertFalse($grants->covers(''));
        self::assertFalse($grants->covers('.candy-code/workflows/x.php'));
        self::assertFalse($grants->coveredByDirectory(''));
        self::assertFalse($grants->coveredByDirectory('.candy-code/workflows'));
    }

    public function testAFileAnswerWithNoFilesRecordsNothingAndNeverADirectory(): void
    {
        $globOnly = ['files' => [], 'dirs' => ['/p/.candy-code/agents']];

        self::assertTrue(PolicyPathGrants::new()->withSubjects($globOnly, 'file')->isEmpty(), 'a file answer never falls through to the directory');
        self::assertTrue(PolicyPathGrants::new()->withSubjects($globOnly, '')->isEmpty(), 'nor does an answer with no scope word');
        self::assertTrue(PolicyPathGrants::new()->withSubjects($globOnly, 'dir')->covers('/p/.candy-code/agents/x.md'), 'only the explicit dir answer records the root');

        $mixed = ['files' => ['/p/.candy-code/skills/a.md'], 'dirs' => ['/p/.candy-code/skills', '/p/.candy-code/agents']];
        $file = PolicyPathGrants::new()->withSubjects($mixed, 'file');
        self::assertSame([['kind' => 'file', 'path' => '/p/.candy-code/skills/a.md']], $file->entries());
    }

    public function testAFileGrantNeverCoversAPathThatHasBecomeADirectory(): void
    {
        $path = \sys_get_temp_dir() . '/ppg-dir-' . \getmypid() . '/.candy-code/agents';
        @\mkdir(\dirname($path), 0777, true);
        try {
            // Answered as a file while nothing was there...
            $grants = PolicyPathGrants::new()->withFile($path);
            self::assertTrue($grants->covers($path));

            // ...it covers nothing once a mkdir has made it a directory, and
            // a file answer naming a directory records nothing at all.
            \mkdir($path);
            self::assertFalse($grants->covers($path), 'a file grant does not answer for a directory');
            self::assertTrue(PolicyPathGrants::new()->withSubjects(['files' => [$path], 'dirs' => []], 'file')->isEmpty());
            self::assertTrue(PolicyPathGrants::new()->withDir($path)->covers($path), 'a directory grant still does');
        } finally {
            @\rmdir($path);
            @\rmdir(\dirname($path));
            @\rmdir(\dirname($path, 2));
        }
    }

}
