<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\ListedNames;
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
        foreach (['/outside/sub', '/project/src/deep', '/project/clean', '/project/sub', '/project/seq'] as $directory) {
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
        symlink('../../outside/secret', $this->root . '/seq/[x]y');
        symlink('../../outside/secret', $this->root . '/seq/b');
    }

    protected function tearDown(): void
    {
        foreach (['/file-out', '/dir-out', '/src/deep/out.php', '/sub/hidden', '/file-in', '/clean/again', '/dangling', '/seq/[x]y', '/seq/b'] as $link) {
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
        yield 'a value in a brace expansion' => ['for f in plain; do cat {$f,clean/a.php}; done', true];
        yield 'braces that expand nothing' => ['cat {plain} clean/{a}.php', true];
        yield 'a clean sequence' => ['cat seq/{c..d}', true];
        yield 'a quoted part beside a live glob' => ['for d in clean src; do cat "${d}"/a*; done', true];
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
        yield 'a file the script of sed names' => ["sed 'r file-out' plain", false];
        yield 'awk' => ["awk '{print}' file-out", false];
        yield 'jq' => ['jq . file-out', false];
        yield 'a brace expansion' => ['cat {plain,file-out}', false];
        yield 'a brace expansion with a brace in it' => ['cat {plain},file-out}', false];
        yield 'a brace expansion with a value in it' => ['for f in file-*; do cat {"$f",plain}; done', false];
        yield 'a value with a comma in a brace expansion' => ['for f in a,b; do cat {$f,plain}; done', false];
        yield 'the middle of a sequence' => ['cat seq/{a..c}', false];
        yield 'a loop over the middle of a sequence' => ['for f in seq/{a..c}; do cat "$f"; done', false];
        yield 'a quoted bracket beside a live glob' => ['cat seq/\[x]*', false];
        yield 'the same in double quotes' => ['cat seq/"[x]"*', false];
        yield 'the same after <' => ['cat < seq/\[x]?', false];
        yield 'the same as a list' => ['for f in seq/\[x]*; do cat "$f"; done', false];
        yield 'a quoted comma beside live braces' => ["cat {plain','x,file-in}", false];
        yield 'a bracket in the value beside a live glob' => ['for f in seq/[[]*; do cat "$f"*; done', false];
        yield 'a glob for a file' => ['cat file-*', false];
        yield 'a glob for a directory' => ['cat dir*/secret', false];
        yield 'a glob in the middle' => ['cat src/*/*.php', false];
        yield 'a loop over names' => ['for f in plain file-out; do cat "$f"; done', false];
        yield 'a name that bash cuts at the newline in it' => ["for f in \$'file-out\\n'; do cat \$f; done", false];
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

    /**
     * Loops over the names a command lists ({@see ListedNames}): unasked, unless one of the names
     * can be a link out of the project, or the lines are no such names.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function listings(): iterable
    {
        $loop = static fn (string $producer, string $body = 'head -3 "$f"', string $read = 'read -r f'): string => "{$producer} | while {$read}; do {$body}; done";

        yield 'the names grep found' => [$loop('grep -l x src/*'), true];
        yield 'grep -L' => [$loop('grep -L x src/*'), true];
        yield 'grep, not saying what it could not read' => [$loop('grep -rl x src 2>/dev/null'), true];
        yield 'grep, which passes links by' => [$loop('grep -rl x .'), true];
        yield 'rg, which does too' => [$loop('rg -l x'), true];
        yield 'rg --files' => [$loop('rg --files sub'), true];
        yield 'find of files only' => [$loop('find . -type f'), true];
        yield 'find of a clean directory' => [$loop('find clean'), true];
        yield 'find of names no link has' => [$loop("find . -name 'a.*'"), true];
        yield 'find, a directory left out' => [$loop("find . -path ./sub -prune -o -name 'a.*' -print"), true];
        yield 'find that does not reach the link' => [$loop('find src -maxdepth 1'), true];
        yield 'ls of a clean directory' => [$loop('ls clean', 'cat "clean/$f"'), true];
        yield 'names passed on' => [$loop("grep -rl x src | grep -v '\.txt$' | sort -u | tail -n +2 | head -5"), true];
        yield 'not quoted' => [$loop('grep -rl x src', 'wc -l $f'), true];
        yield 'after <' => [$loop('grep -rl x src', 'wc -l < "$f"'), true];
        yield 'after cd' => ['cd clean && ' . $loop('ls'), true];
        yield 'in a loop' => ['for d in src clean; do ' . $loop('grep -l x "$d"/*.php') . '; done', true];
        yield 'a longer word' => [$loop('ls clean', 'cat "src/$f"'), true];

        yield 'grep given the link' => [$loop('grep -l x file-out plain'), false];
        yield 'find that lists links' => [$loop('find .'), false];
        yield 'find of a name a link has' => [$loop("find . -name 'file-*'"), false];
        yield 'find of links' => [$loop('find src -type l'), false];
        yield 'find of files, or of anything' => [$loop('find src -type f -o -size +1'), false];
        yield 'find of all but files' => [$loop('find src ! -type f'), false];
        yield 'find with two depths' => [$loop('find src -maxdepth 1 -maxdepth 3'), false];
        yield 'ls' => [$loop('ls'), false];
        yield 'ls of names that are links here' => [$loop('ls src', 'cat "sub/../$f/secret"'), false];
        yield 'a longer word that is a link' => [$loop('ls names', 'cat "sub/$f"'), false];
        yield 'a longer word below a link' => [$loop('ls names', 'cat "$f/secret"'), false];
        yield 'after cd, to the link' => ['cd sub && ' . $loop('ls'), false];
        yield 'the parent directory' => [$loop('ls -a clean'), false];

        yield 'lines of a file' => ['while read -r f; do cat "$f"; done < plain', false];
        yield 'lines of a file, by cat' => [$loop('cat plain'), false];
        yield 'lines grep found' => [$loop('grep -r x src'), false];
        yield 'counts' => [$loop('grep -lc x src/*'), false];
        yield 'a format' => [$loop("find clean -printf '%f'"), false];
        yield 'names cut up' => [$loop('grep -l x src/* | cut -c3-'), false];
        yield 'names cut by tail' => [$loop('grep -l x src/* | tail -c 9'), false];
        yield 'a file in the middle' => [$loop('grep -l x src/* | sort plain'), false];
        yield 'a here-string in the middle' => [$loop('grep -l x src/* | grep / <<< /etc/passwd'), false];
        yield 'another input for the loop' => [$loop('grep -l x src/*') . ' < plain', false];
        yield 'errors among the names' => [$loop('grep -l x src/* 2>&1'), false];
        yield 'words of a name' => [$loop('ls clean', 'cat "$g"', 'read -r f g'), false];
        yield 'a name split at a letter' => [$loop('ls clean', 'cat "$f"', 'IFS=a read -r f'), false];
        yield 'a listing of another place' => [$loop('ls /etc', 'cat "$f"'), false];
        yield 'two listings' => ['ls clean; cat plain | while read -r f; do cat "$f"; done', false];
    }

    #[DataProvider('listings')]
    public function testALoopOverListedNamesAsksOnlyForALinkThatLeadsOut(string $command, bool $allowed): void
    {
        mkdir($this->root . '/names');
        foreach (['hidden', 'dir-out'] as $name) {
            file_put_contents($this->root . '/names/' . $name, '');
        }

        self::assertSame($allowed, ReadOnlyCommands::autoAllows($command, $this->root), $command);
        self::assertTrue(ReadOnlyCommands::planAllows($command), 'plan withholds writes, not visibility');
    }

    /** What `read` makes of a name is what the loop opens: ` ` in front of `/etc` goes away. */
    public function testANameThatReadWouldChangeIsAQuestion(): void
    {
        $loop = static fn (string $read, string $producer = 'rg -l x odd'): string => "{$producer} | while {$read}; do cat \"\$f\"; done";
        foreach (["a\nb" => [], ' lead' => ['IFS= read -r f'], 'trail ' => ['IFS= read -r f'], 'back\\slash' => ['read -r f', 'IFS= read -r f'], 'plain' => ['read f', 'read -r f']] as $name => $fine) {
            mkdir($this->root . '/odd');
            file_put_contents($this->root . '/odd/' . $name, "x\n");
            foreach (['read f', 'read -r f', 'IFS= read -r f'] as $read) {
                // A blank in front only counts where the name starts the line.
                $command = $name === ' lead' ? 'cd odd && ' . $loop($read, 'rg -l x') : $loop($read);
                $allowed = in_array($read, $fine, true) || $name === 'plain';
                self::assertSame($allowed, ReadOnlyCommands::autoAllows($command, $this->root), json_encode($name) . ': ' . $command);
            }
            unlink($this->root . '/odd/' . $name);
            rmdir($this->root . '/odd');
        }
        file_put_contents($this->root . '/clean/-n', '');
        self::assertFalse(ReadOnlyCommands::autoAllows($loop('read -r f', 'ls clean'), $this->root), 'an option to cat');
        self::assertTrue(ReadOnlyCommands::autoAllows($loop('read -r f', 'find clean -type f'), $this->root));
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
        self::assertTrue($covers('ls clean | while read -r f; do cat "clean/$f"; done && make test'));
        self::assertTrue($covers('cd clean && ls | while read -r f; do cat "$f"; done && make test'));
        self::assertFalse($covers('cd sub && ls | while read -r f; do cat "$f"; done && make test'));
        $rules[] = new PermissionRule('Bash(ls *)', PermissionAction::Allow);
        self::assertFalse($covers('ls /etc | while read -r f; do cat "$f"; done && make test'), 'a granted listing is no listing of the project');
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
