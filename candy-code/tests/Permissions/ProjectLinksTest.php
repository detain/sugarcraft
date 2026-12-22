<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ProjectLinks;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;
use SugarCraft\Code\ToolCall;

/**
 * A repository can ship a symbolic link to any place, so a read-only command is
 * judged by where its files really are. Every line here is only judged, none is
 * run.
 */
final class ProjectLinksTest extends TestCase
{
    use TemporaryDirectoryTrait;

    private string $base = '';

    private string $root = '';

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/links-' . bin2hex(random_bytes(4));
        $this->root = $this->base . '/project';
        foreach (['/outside/sub', '/project/src/deep', '/project/clean', '/project/sub'] as $directory) {
            mkdir($this->base . $directory, 0o700, true);
        }
        foreach (['/outside/secret', '/outside/sub/secret', '/project/src/a.php', '/project/clean/a.php', '/project/plain'] as $file) {
            file_put_contents($this->base . $file, "x\n");
        }
        symlink($this->base . '/outside/secret', $this->root . '/file-out');
        symlink('../outside', $this->root . '/dir-out');
        symlink('../../../outside/secret', $this->root . '/src/deep/out.php');
        symlink('../../outside/secret', $this->root . '/sub/hidden');
        symlink('plain', $this->root . '/file-in');
        symlink('../clean', $this->root . '/clean/again');
        symlink('nowhere', $this->root . '/dangling');
    }

    protected function tearDown(): void
    {
        foreach (['/file-out', '/dir-out', '/src/deep/out.php', '/sub/hidden', '/file-in', '/clean/again', '/dangling'] as $link) {
            @unlink($this->root . $link);
        }
        $this->removeDirectory($this->base);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function lines(): iterable
    {
        yield 'a file' => ['cat plain', true];
        yield 'a link inside' => ['cat file-in clean/again/a.php', true];
        yield 'a link to nothing' => ['cat dangling', true];
        yield 'where a link leads' => ['readlink file-out', true];
        yield 'a clean glob' => ['cat clean/*.php', true];
        yield 'a loop over a clean glob' => ['for f in clean/*.php; do head -1 "$f"; done', true];
        yield 'a loop over directories' => ['for d in clean src; do cat "$d/a.php"; done', true];
        yield 'a search that does not follow links' => ['grep -rn x . | head', true];
        yield 'a following search of a clean directory' => ['grep -Rn x clean', true];
        yield 'git, which reads its repository' => ['git log -1 -- file-out', true];

        yield 'a linked file' => ['cat file-out', false];
        yield 'a file in a linked directory' => ['cat dir-out/secret', false];
        yield 'a linked directory' => ['ls dir-out/', false];
        yield 'through a link and back' => ['cat ./dir-out/../outside/secret', false];
        yield 'after <' => ['wc -l < file-out', false];
        yield 'a loop fed by a link' => ['while read -r l; do echo "$l"; done < file-out', false];
        yield 'as the value of an option' => ['grep -f file-out plain', false];
        yield 'attached to an option' => ['diff --from-file=file-out plain', false];
        yield 'dates of a linked file' => ['date -ffile-out', false];
        yield 'sed' => ['sed -n 1p file-out', false];
        yield 'awk' => ["awk '{print}' file-out", false];
        yield 'jq' => ['jq . file-out', false];
        yield 'a brace expansion' => ['cat {plain,file-out}', false];
        yield 'a glob for a file' => ['cat file-*', false];
        yield 'a glob for a directory' => ['cat dir*/secret', false];
        yield 'a glob in the middle' => ['cat src/*/*.php', false];
        yield 'a loop over names' => ['for f in plain file-out; do cat "$f"; done', false];
        yield 'a loop over a glob' => ['for f in src/deep/*; do cat "$f"; done', false];
        yield 'a loop that adds to the name' => ['for d in src/*; do cat "$d/out.php"; done', false];
        yield 'nested loops' => ['for d in src/*; do for f in $d/*; do cat "$f"; done; done', false];
        yield 'after cd' => ['cd sub && cat hidden', false];
        yield 'after cd, by a glob' => ['cd sub && head *', false];
        yield 'a diff outside a repository' => ['git diff --no-index plain dir-out/secret', false];
        yield 'a following search' => ['grep -Rn x src', false];
        yield 'a following search without a directory' => ['grep -R x', false];
        yield 'rg --follow' => ['rg --follow x src', false];
        yield 'find -L' => ['find -L . -name secret', false];
        yield 'ls -LR' => ['ls -LR src', false];
        yield 'diff -r' => ['diff -r clean src', false];
    }

    #[DataProvider('lines')]
    public function testALineRunsUnaskedOnlyWhenNoLinkLeadsItOut(string $command, bool $allowed): void
    {
        self::assertSame($allowed, ReadOnlyCommands::autoAllows($command, $this->root), $command);
        self::assertTrue(ReadOnlyCommands::planAllows($command), 'plan withholds writes, not visibility');
    }

    /** The parts of a chain are judged one by one, but by where the `cd` in front of them led. */
    public function testAPartOfAChainIsJudgedInTheDirectoryTheChainWentTo(): void
    {
        $rules = [new PermissionRule('Bash(make *)', PermissionAction::Allow)];
        $covers = function (string $command) use (&$rules): bool {
            return SessionPermissionMemo::coversBySegments($rules, new ToolCall('Bash', ['command' => $command]), $this->root, true);
        };

        self::assertTrue($covers('cd clean && cat a.php && make test'));
        self::assertFalse($covers('cd sub && cat hidden && make test'));
        $rules[] = new PermissionRule('Bash(cd *)', PermissionAction::Allow);
        self::assertFalse($covers('cd dir-out && cat secret && make test'), 'a granted cd does not make another place the project');
        self::assertTrue($covers('cd dir-out && make test'));
        self::assertFalse($covers('cd sub && for f in *; do cat "$f"; done && make test'));
    }

    public function testMoreFilesThanItLooksAtIsAQuestion(): void
    {
        mkdir($this->root . '/many');
        for ($i = 0; $i <= 200; ++$i) {
            mkdir($this->root . "/many/{$i}");
        }
        // 201 entries, then 201 for each of the 201 matches of `..`-free `*/../*`.
        self::assertNull(ProjectLinks::in($this->root, [])->matches('many/*/../*'));
        self::assertTrue(ProjectLinks::in($this->root, [])->leadOut('many/*/../*'));
        self::assertNotNull(ProjectLinks::in($this->root, [])->matches('many/*'));
        self::assertFalse(ProjectLinks::in($this->root, [])->anyBelow('many'));
        self::assertTrue(ProjectLinks::in($this->root, [])->anyBelow('.'));
    }
}
