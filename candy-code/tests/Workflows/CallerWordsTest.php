<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\CallerWords;
use SugarCraft\Code\Workflows\CommandData;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/** Which command of a saved workflow is its caller's: {@see CallPlanLimitsTest} runs them. */
final class CallerWordsTest extends TestCase
{
    /** @return iterable<string, array{0: list<string>}> */
    public static function mayRunTheValue(): iterable
    {
        foreach ([
            ['{{x}}'], ['{{ x.path }}', 'a'], ['./{{x}}.sh'], ['sh', '{{x}}'], ['/bin/bash', '-c', 'make {{x/target}}'],
            ['bash', '-o', 'pipefail', '-c', '{{x}}'], ['bash', '-euo', 'pipefail', '-c', '{{x}}'], ['bash', '--rcfile', 'x', '-c', '{{x}}'],
            ['sh', '+x', '-c', '{{x}}'], ['sh', '-c', 'make "$1"', 'sh', '{{x}}'], ['sh', '-c', 'eval "$1"', 'sh', '{{x}}'], ['sh', '-s', '{{x}}'],
            ['php', '-d', 'a=1', '-r', '{{x}}'], ['php', '-d', '{{x}}', 'run.php'], ['php', '-c', 'ini', '-r', '{{x}}'], ['php', '-r', 'x();', '{{x}}'],
            ['python3', '-m', 'timeit', '{{x}}'], ['python3', '-ic', '{{x}}'], ['node', '-r', 'x', '-e', '{{x}}'], ['node', 'inspect', '{{x}}'],
            ['ruby', '-r', 'json', '-e', '{{x}}'], ['perl', '-ne', '{{x}}'], ['awk', '-v', 'a=1', '{{x}}'], ['sed', '-e', '{{x}}'],
            ['env', '-u', 'HOME', 'A=1', '{{x}}'], ['env', '{{x}}', 'make'], ['env', 'A=1', 'make', '{{x}}'], ['env', 'sh', 'run.sh', '{{x}}'],
            ['timeout', '5', 'sh', '-c', '{{x}}'], ['timeout', '--signal', 'KILL', '60', 'sh', '-c', '{{x}}'], ['timeout', '5', 'git', 'show', '{{x}}'],
            ['flock', 'f', 'sh', '-c', '{{x}}'], ['xargs', '-a', 'f', 'sh', '-c', '{{x}}'], ['busybox', 'sh', '-c', '{{x}}'], ['/bin/busybox', 'sh', 'a.sh', '{{x}}'],
            ['strace', 'sh', '-c', '{{x}}'], ['unshare', 'sh', '-c', '{{x}}'], ['chroot', '/', 'sh', '-c', '{{x}}'], ['docker', 'exec', 'c', 'sh', '-c', '{{x}}'],
            ['su', '-c', '{{x}}'], ['script', '-qc', '{{x}}'], ['watch', '{{x}}'], ['ssh', 'host', '{{x}}'], ['make', '{{x}}'], ['npx', '{{x}}'],
            ['git', '-c', '{{x}}', 'log'], ['git', 'log', '{{x}}'], ['find', '.', '-exec', '{{x}}', ';'], ['find', '{{x}}', '-name', 'a'],
            ['sort', '{{x}}'], ['uniq', 'a', '{{x}}'], ['../../bin/tool', '{{x}}'], ['/usr/bin/tool', '{{x}}'], ['./busybox', 'sh', '{{x}}'], ['tool', '{{x}}'],
            // A script that is told to run what follows, or by the word itself.
            ['python3', 'bin/manage.py', 'shell', '-c', '{{x}}'], ['bin/runner', '-e', '{{x}}'], ['bin/rails', 'runner', '{{x}}'], ['bin/tool', '--run', '{{x}}'],
            ['./artisan', 'tinker', '--execute={{x}}'], ['./artisan', '--execute={{x}}'], ['bin/tool', '-c{{x}}'], ['bin/tool', '--eval', 'a', '{{x}}'], ['bin/tool', '--eval=a', '{{x}}'],
            ['node_modules/.bin/tsx', '-e', '{{x}}'], ['node_modules/.bin/tsx', '-p', '{{x}}'], ['node_modules/.bin/npx', '{{x}}'], ['node_modules/.bin/npm', 'exec', '{{x}}'],
            ['vendor/bin/drush', 'php:eval', '{{x}}'], ['vendor/bin/drush', 'php:{{y}}', '-r', '{{x}}'], ['vendor/bin/composer', 'exec', '{{x}}'], ['vendor/bin/composer', 'run', '--', '{{x}}'],
            ['sh', './deploy.sh', '-c', '{{x}}'], ['php', '-d', 'a=1', 'run.php', '-r', '{{x}}'], ['./wrap.sh', 'bash', '-lc', '{{x}}'], ['./wrap.sh', 'Exec {{x}}'],
            // A program of the system's or of somebody's home, however it is written.
            ['/usr//bin/find', '.', '-maxdepth', '0', '-exec', '{{x}}', 'made', ';'], ['/usr/lib/git-core/git', '-c', '{{x}}', 'x'], ['/usr/lib/git-core/git', '{{x}}'],
            ['//usr/bin/npx', '{{x}}'], ['/./usr/bin/npx', '{{x}}'], ['/bin/../usr/bin/npx', '{{x}}'], ['/opt/homebrew/bin/npx', '{{x}}'], ['/opt/homebrew/bin/tool', '{{x}}'],
            ['/snap/bin/docker', 'run', '{{x}}'], ['/snap/bin/docker', '{{x}}'], ['~/.nvm/versions/node/v20/bin/npm', 'exec', '{{x}}'], ['~/bin/tool', '{{x}}'],
            ['node', '/usr/lib/node_modules/npm/bin/npx-cli.js', '{{x}}'], ['sh', '../run.sh', '{{x}}'],
        ] as $argv) {
            yield implode(' ', $argv) => [$argv];
        }
    }

    /** @param list<string> $argv */
    #[DataProvider('mayRunTheValue')]
    public function testAValueThatMayBeRunIsTheCallersCommand(array $argv): void
    {
        $words = $this->words("  - {name: go, prompt: p}\n");

        self::assertTrue($words->command($argv, 'go'));
        self::assertTrue($words->command($argv, 'go', null, __DIR__));
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function takeTheValueAsData(): iterable
    {
        foreach ([
            ['php', 'run.php', '{{x}}'], ['php', '-d', 'a=1', 'run.php', '-v', '{{x}}'], ['sh', './deploy.sh', '--to', '{{x}}'], ['bash', '-euo', 'pipefail', 'a.sh', '{{x}}'],
            ['/usr/bin/python3', '-u', 'tools/a.py', '--in={{x}}'], ['node', 'a.js', '{{x}}'], ['./deploy.sh', '{{x}}'], ['tools/board', 'add', '{{x}}'],
            ['python3', 'bin/manage.py', 'migrate', '{{x}}'], ['./artisan', '--env={{x}}'], ['bin/tool', '--running', '{{x}}', '-c', 'a'], ['./tool', 'the run {{x}}'],
            ['/usr//bin/cat', '{{x}}'], ['/bin/./grep', '-e', '{{x}}'], ['grep', '-r', '{{x}}'],
            ['cat', '{{x}}'], ['/usr/bin/wc', '-w', '{{x}}'], ['jq', '-r', '{{x}}', 'a.json'],
            ['sh', '-c', '{{xy}}'], ['sh', '-c', '{{find.output}}'], ['make', 'x'],
        ] as $argv) {
            yield implode(' ', $argv) => [$argv];
        }
    }

    /** @param list<string> $argv */
    #[DataProvider('takeTheValueAsData')]
    public function testAValueThatIsOnlyDataIsNot(array $argv): void
    {
        $words = $this->words("  - {name: go, prompt: p}\n");

        self::assertFalse($words->command($argv, 'go'));
        self::assertFalse($words->command($argv, 'go', null, __DIR__, array_map(static fn (string $word): string => str_replace('{{x}}', 'touch made', $word), $argv)));
    }

    /** What a word is filled with can be the option that makes code of itself or of the next. */
    public function testAValueThatTellsTheScriptToRunSomething(): void
    {
        $words = $this->words("  - {name: go, prompt: p}\n");
        $held = static fn (array $argv, array $filled): bool => $words->command($argv, 'go', null, __DIR__, $filled);

        self::assertTrue($held(['./tool', '{{x}}', '{{x.b}}'], ['./tool', '-e', 'touch made']));
        self::assertTrue($held(['./tool', '{{x}}', '{{x.b}}'], ['./tool', 'runner', 'touch made']));
        self::assertTrue($held(['./tool', '{{x}}'], ['./tool', '--eval=touch made']));
        self::assertTrue($held(['./tool', '{{x}}'], ['./tool', '-etouch made']));
        self::assertTrue($held(['./tool', 'add', '--{{x}}', '{{x.b}}'], ['./tool', 'add', '--exec', 'touch made']));
        self::assertFalse($held(['./tool', '{{x}}'], ['./tool', 'run']));
        self::assertFalse($held(['./tool', 'add', '{{x}}', '{{x.b}}'], ['./tool', 'add', 'run', 'the tests']));
        self::assertFalse($held(['./tool', '{{x}}', '{{x.b}}'], ['./tool', 'live', '1.2']));
    }

    /** A script is one of the project's files, wherever the path to it leads. */
    public function testAScriptIsBelowTheProjectRoot(): void
    {
        $base = sys_get_temp_dir() . '/candy-caller-words-' . bin2hex(random_bytes(6));
        mkdir($base . '/root/sub', 0o700, true);
        touch($base . '/root/tool');
        touch($base . '/find');
        symlink($base . '/find', $base . '/root/away');
        symlink($base . '/root/tool', $base . '/root/sub/near');
        symlink($base . '/root', $base . '/other');
        try {
            $words = $this->words("  - {name: go, prompt: p}\n");
            $data = static fn (string $script, ?string $cwd = null): array => [
                !$words->command([$script, '{{x}}'], 'go', $cwd, $base . '/root'),
                !$words->command(['sh', $script, '{{x}}'], 'go', $cwd, $base . '/root'),
            ];

            foreach ([['./tool'], [$base . '/root/tool'], [$base . '/other/tool'], [$base . '/root/sub/../tool'], ['./sub/near'], ['./to-come.sh'], [$base . '/root/to/come.sh'], ['../tool', 'sub'], ['./near', 'sub']] as $own) {
                self::assertSame([true, true], $data(...$own), implode(' in ', $own));
            }
            foreach ([['./away'], [$base . '/root/away'], [$base . '/find'], ['../find'], ['../../find', 'sub'], [$base . '/root/../find'], [$base . '/rooted/tool']] as $foreign) {
                self::assertSame([false, false], $data(...$foreign), implode(' in ', $foreign));
            }
        } finally {
            foreach (['/other', '/root/sub/near', '/root/away', '/find', '/root/tool'] as $file) {
                unlink($base . $file);
            }
            foreach (['/root/sub', '/root', ''] as $directory) {
                rmdir($base . $directory);
            }
        }
    }

    public function testWhereTheDataOfACommandBegins(): void
    {
        self::assertNull(CommandData::from([]));
        self::assertNull(CommandData::from(['git', 'log']));
        self::assertNull(CommandData::from(['php']));
        self::assertNull(CommandData::from(['bash', '-o']));
        self::assertSame(1, CommandData::from(['cat', 'a']));
        self::assertSame(4, CommandData::from(['bash', '-eo', 'pipefail', 'a.sh', 'b']));
        self::assertTrue(CommandData::anywhere('/bin/ls'));
        self::assertFalse(CommandData::anywhere('./ls'));
    }

    /** Who names the directory names the script that is found in it. */
    public function testADirectoryOfTheCallers(): void
    {
        $words = $this->words("  - {name: go, prompt: p}\n");

        self::assertTrue($words->command(['sh', './a.sh'], 'go', '{{x}}'));
        self::assertTrue($words->command(['make'], 'go', 'libs/{{x}}'));
        self::assertFalse($words->command(['ls', '-l'], 'go', '{{x}}'));
        self::assertFalse($words->command(['make'], 'go', 'libs'));
    }

    public function testAnItemIsTheCallersOnlyInTheStageThatWorksThroughHisList(): void
    {
        $words = $this->words("  - {name: his, type: parallel, from: {context: x}, prompt: 'p {{item}}'}\n"
            . "  - {name: files, type: parallel, from: {glob: '{{x}}/*.php'}, prompt: 'p {{path}}'}\n"
            . "  - {name: own, type: parallel, from: {context: y}, prompt: 'p {{item}}'}\n");

        self::assertTrue($words->fill('{{item.do}}', 'his'));
        self::assertTrue($words->fill('{{path}}', 'files'));
        self::assertFalse($words->fill('{{item.do}}', 'own'));
        self::assertTrue($words->areAll("{{item}}\n- {{x}}.", 'his'));
        self::assertFalse($words->areAll('Do {{item}}', 'his'));
        self::assertFalse($words->areAll('...', 'his'));
    }

    public function testWhatAnIncludedWorkflowIsHanded(): void
    {
        self::assertSame(['a', 'c'], $this->words("  - {name: go, prompt: p}\n")->handedOn(['a' => 'v{{x}}', 'b' => '{{y}}', 'c' => '{{x.d}}', 'd' => 1], 'go'));
    }

    private function words(string $stages): CallerWords
    {
        return CallerWords::in((new WorkflowRegistry(sys_get_temp_dir()))->fromYamlString("name: plan\nstages:\n" . $stages, 'plan'), ['x']);
    }
}
