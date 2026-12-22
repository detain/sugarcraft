<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\GitIndex;
use SugarCraft\Code\Permissions\ProjectLinks;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;

/**
 * The names git tracks, read without git, and the loops over them that run
 * unasked. The index files are put together here; no git runs.
 */
final class GitIndexTest extends TestCase
{
    use TemporaryDirectoryTrait;

    private string $base = '';

    private string $root = '';

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/index-' . bin2hex(random_bytes(4));
        $this->root = $this->base . '/project';
        mkdir($this->root . '/.git', 0o700, true);
        mkdir($this->root . '/src');
        file_put_contents($this->base . '/secret', "x\n");
        file_put_contents($this->root . '/src/a.php', "x\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/link');
        $this->removeDirectory($this->base);
    }

    /** @param list<string> $names */
    private static function index(array $names, int $version = 2, int $hash = 20, string $extension = ''): string
    {
        $bytes = 'DIRC' . pack('NN', $version, \count($names));
        $before = '';
        foreach ($names as $name) {
            $entry = str_repeat("\x01", 40 + $hash) . pack('n', min(\strlen($name), 0xFFF));
            if ($version === 4) {
                $common = strspn($name ^ $before, "\0");
                $drop = \strlen($before) - $common;
                $entry .= ($drop > 127 ? \chr(0x80 | ($drop >> 7) - 1) : '') . \chr($drop & 0x7F) . substr($name, $common) . "\0";
            } else {
                $entry .= $name;
                $entry .= str_repeat("\0", 8 - \strlen($entry) % 8);
            }
            $bytes .= $entry;
            $before = $name;
        }

        return $bytes . $extension . str_repeat("\x02", $hash);
    }

    /** @return iterable<string, array{string, ?list<string>}> */
    public static function indexes(): iterable
    {
        $names = ['a', 'a b/c', 'src/' . str_repeat('long/', 60) . 'x.php', 'src/a.php', "with\nbreak"];

        yield 'version 2' => [self::index($names), $names];
        yield 'version 3' => [self::index($names, 3), $names];
        yield 'version 4' => [self::index($names, 4), $names];
        yield 'SHA-256' => [self::index($names, 2, 32), $names];
        yield 'an extension that changes nothing' => [self::index($names, extension: 'TREE' . pack('N', 3) . 'abc'), $names];
        yield 'nothing tracked' => [self::index([]), []];
        yield 'one file many times, in a conflict' => [self::index(['a', 'a', 'a']), ['a']];
        yield 'a split index' => [self::index($names, extension: 'link' . pack('N', 3) . 'abc'), null];
        yield 'a sparse index' => [self::index($names, extension: 'sdir' . pack('N', 0)), null];
        yield 'a version nobody knows' => [self::index($names, 5), null];
        yield 'cut off' => [substr(self::index($names), 0, -40), null];
        yield 'cut off after the header' => ['DIRC' . pack('NN', 2, 7), null];
        yield 'something else' => ['x', null];
    }

    /** @param ?list<string> $names */
    #[DataProvider('indexes')]
    public function testTheNamesAreAllReadOrNone(string $bytes, ?array $names): void
    {
        file_put_contents($this->root . '/.git/index', $bytes);

        self::assertSame($names === null ? null : ['top' => $this->root, 'names' => $names], GitIndex::above($this->root . '/src'));
    }

    public function testWithoutARepositoryNothingIsTracked(): void
    {
        self::assertSame(['top' => $this->root, 'names' => []], GitIndex::above($this->root), 'a new one has no index');
        self::assertSame([], GitIndex::above($this->base)['names'] ?? null);
    }

    public function testALoopOverTrackedNamesAsksOnlyForALinkThatLeadsOut(): void
    {
        $asks = function (string $command): bool {
            return !ReadOnlyCommands::autoAllows($command . ' | while read -r f; do head -3 "$f"; done', $this->root);
        };
        file_put_contents($this->root . '/.git/index', self::index(['link', 'src/a.php']));
        $all = ['git ls-files', 'git ls-files -m', 'git diff --name-only', 'git diff --name-only HEAD~2', 'git ls-tree -r --name-only HEAD'];
        foreach ([...$all, 'git ls-files -o --exclude-standard', 'git grep -l x', 'cd src && git ls-files'] as $command) {
            self::assertFalse($asks($command), $command);
        }

        symlink('../secret', $this->root . '/link');
        foreach ([...$all, 'git ls-files -o --exclude-standard', "git ls-files 'l*'"] as $command) {
            self::assertTrue($asks($command), $command);
        }
        foreach (['git ls-files src', "git ls-files '*.php'", 'git diff --name-only -- src', 'git grep -l x', 'cd src && git diff --name-only'] as $command) {
            self::assertFalse($asks($command), $command . ' lists no link that is there');
        }

        unlink($this->root . '/link');
        foreach (['git ls-files -s', 'git ls-files -z', 'git diff', 'git diff --stat', 'git log --name-only', 'git show --name-only', 'git grep x', 'git status -s'] as $command) {
            self::assertTrue($asks($command), $command . ' prints more than names');
        }
        file_put_contents($this->root . '/.git/index', self::index([' /etc/passwd', 'src/a.php']));
        self::assertTrue($asks('git ls-files'), '`read` takes the blank away');
        file_put_contents($this->root . '/.git/index', 'x');
        self::assertTrue($asks('git ls-files'), 'an index that cannot be read');
    }

    /** A search lists no links, so a tree too large to walk is judged by what the repository chose to put in it. */
    public function testInALargeTreeTheTrackedNamesAnswerForASearch(): void
    {
        mkdir($this->root . '/many');
        for ($i = 0; $i < 200; ++$i) {
            touch($this->root . '/many/' . $i);
        }
        // Every spelling of the directory is walked again, and counted.
        $many = '';
        for ($i = 0; $i <= intdiv(ProjectLinks::MAX_ENTRIES, 200); ++$i) {
            $many .= ' many/' . str_repeat('/', $i);
        }
        $asks = fn (string $command, string $word = '"$f"'): bool
            => !ReadOnlyCommands::autoAllows("{$command} | while read -r f; do head -3 {$word}; done", $this->root);

        file_put_contents($this->root . '/.git/index', self::index(['src/a.php']));
        self::assertFalse($asks('grep -rl x' . $many));
        self::assertFalse($asks("find{$many} -type f"));
        self::assertTrue($asks('find' . $many), 'one of them can be a link');
        self::assertTrue($asks('grep -rl x' . $many, '$f'), 'nor was every name searched for a blank');
        self::assertTrue($asks('grep -rl x' . $many, '"src/$f"'));

        file_put_contents($this->root . '/.git/index', self::index(["a\n/etc/passwd"]));
        self::assertTrue($asks('grep -rl x' . $many));
    }
}
