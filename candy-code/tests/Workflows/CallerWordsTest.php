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
            ['bin/tool', '-p', '{{x}}'], ['bin/tool', '-x', '{{x}}'], ['./wrap.sh', '-euxc', '{{x}}'], ['bin/rails', 'r', '{{x}}'], ['bin/tool', '--pre-command', '{{x}}'], ['bin/tool', '--script-shell={{x}}'],
            ['./wrap.sh', 'bash', '{{x}}'], ['./wrap.sh', 'npx', '{{x}}'], ['./wrap.sh', '--', 'sh', '-c', '{{x}}'], ['./wrap.sh', '-c', 'eval "$1"', 'sh', '{{x}}'], ['bin/tool', '-e', '--quiet', '{{x}}'],
            ['bin/tool', '--{{x}}'], ['bin/tool', '--ex{{x}}', 'a'], ['bin/tool', '-{{x}}', 'a'],
            ['bin/tool', '--code', '{{x}}'], ['bin/tool', '--evaluate', '{{x}}'], ['bin/tool', '--expression={{x}}'], ['bin/tool', '--runCommand', '{{x}}'], ['bin/tool', '--execCommand', '{{x}}'],
            ['bin/tool', '--statement', '{{x}}'], ['bin/tool', '--rcfile', '{{x}}'], ['bin/tool', '--init-file', '{{x}}'], ['./wrap.sh', '-euxvc', '{{x}}'], ['bin/tool', '--EXEC', '{{x}}'],
            // Programs that run what they are told to, behind a wrapper or as a file of the project.
            ['./wrap.sh', 'make', '{{x}}'], ['./wrap.sh', 'sed', '-n', '{{x}}', 'f'], ['./wrap.sh', 'npm', '{{x}}'], ['./wrap.sh', '/usr/bin/docker', '{{x}}'], ['./wrap.sh', 'flock', 'f', '{{x}}'],
            ['php', 'composer.phar', '{{x}}'], ['php', './composer', '{{x}}'], ['node', '.yarn/releases/yarn-4.cjs', '{{x}}'], ['node', 'bin/npx-cli.js', '{{x}}'], ['./mvnw', '{{x}}'], ['./gradlew', '{{x}}'],
            // Installed, and not known to take only files and filters.
            ['node_modules/.bin/cross-env', '{{x}}'], ['node_modules/.bin/concurrently', '{{x}}'], ['node_modules/.bin/nodemon', '{{x}}'], ['vendor/bin/drush', '{{x}}'],
            ['node', 'node_modules/npm/bin/npx-cli.js', '{{x}}'], ['./.venv/bin/anything', '{{x}}'], ['bin/cross-env', '{{x}}'],
            ['vendor/bin/phpunit', '-c', '{{x}}'], ['vendor/bin/phpunit', '--bootstrap', '{{x}}'], ['vendor/bin/phpunit', '--{{x}}'],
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
            ['python3', 'bin/manage.py', 'migrate', '{{x}}'], ['./artisan', '--env={{x}}'], ['bin/tool', '--running', '{{x}}', '-c', 'a'],
            ['vendor/bin/phpunit', '{{x}}'], ['vendor/bin/phpunit', '-c', 'phpunit.xml', '{{x}}'], ['vendor/bin/phpunit', '--configuration=phpunit.xml', '--filter', '{{x}}'], ['php', 'vendor/bin/phpunit', '{{x}}'],
            ['vendor/bin/phpstan', 'analyse', '-c', 'phpstan.neon', '{{x}}'], ['node_modules/.bin/eslint', '-c', './eslint.config.js', '{{x}}'], ['node_modules/.bin/vitest', 'run', '{{x}}'], ['node_modules/.bin/playwright', 'test', '{{x}}'],
            ['bin/console', 'app:sync', '{{x}}'], ['./deploy.sh', '--dry-run', '{{x}}'], ['./deploy.sh', '-v', '{{x}}'], ['./deploy.sh', '-v{{x}}'], ['./deploy.sh', '--env', 'prod', '{{x}}'], ['bin/tool', '--bootstrap=a/b.php', '{{x}}'], ['./tool', 'the run {{x}}'],
            ['./board.sh', 'claim', '--run-id', '{{x}}'], ['./tool', '--no-exec', '{{x}}'], ['./tool', '--skip-shell', '{{x}}'], ['./tool', '--dry-exec', '{{x}}'], ['./tool', '--no-script', '{{x}}'],
            ['./serve.sh', '-p', '8080', '{{x}}'], ['./tool', '--command-timeout', '30', '{{x}}'], ['./tool', '-p', 'a.json', '{{x}}'], ['./tool', '--codec', '{{x}}'], ['./tool', 'yarn.lock', '{{x}}'],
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
        self::assertTrue($held(['./tool', '-v', '{{x}}', '{{x.b}}'], ['./tool', '-v', 'eval', 'touch made']));
        self::assertTrue($held(['./tool', '--env', 'prod', '{{x}}', '{{x.b}}'], ['./tool', '--env', 'prod', 'bash', 'made']));
        self::assertTrue($held(['vendor/bin/phpunit', '{{x}}'], ['vendor/bin/phpunit', '--bootstrap=/tmp/a.php']));
        self::assertFalse($held(['./tool', '{{x}}'], ['./tool', '- a line of a list']));
        self::assertFalse($held(['./tool', '{{x}}'], ['./tool', '-5']));
        self::assertFalse($held(['./tool', '{{x}}'], ['./tool', 'run']));
        self::assertTrue($held(['./tool', 'build', '{{x}}', '{{x.b}}'], ['./tool', 'build', 'eval', 'print(1)']), 'wherever it stands');
        self::assertTrue($held(['./tool', 'build', '{{x}}', 'a', '{{x.b}}'], ['./tool', 'build', 'shell', 'a', 'print(1)']));
        self::assertTrue($held(['./tool', '--env', '{{x}}', '{{x.b}}'], ['./tool', '--env', 'bash', 'touch made']));
        self::assertFalse($held(['./tool', 'add', '{{x}}', '{{x.b}}'], ['./tool', 'add', 'run the tests', 'and shell out']));
        self::assertFalse($held(['./tool', '{{x}}', '{{x.b}}'], ['./tool', 'live', '1.2']));
    }

    /** A long word is told in one go: no expression goes back and forth over it. */
    public function testALongOptionIsJudged(): void
    {
        $words = $this->words("  - {name: go, prompt: p}\n");

        self::assertFalse($words->command(['./tool', '--' . str_repeat('a-', 200_000), '{{x}}'], 'go'));
        self::assertTrue($words->command(['./tool', '--' . str_repeat('a-', 200_000) . 'exec', '{{x}}'], 'go'));
        self::assertTrue($words->command(['./tool', '-c', str_repeat('a', 400_000), '{{x}}'], 'go'));
    }

    /** The name alone makes no test tool of a script. */
    public function testATestToolIsKnownByWhereItIsInstalled(): void
    {
        $words = $this->words("  - {name: go, prompt: p}\n");
        $held = static fn (string $tool, string ...$first): array => [
            $words->command([$tool, ...$first, '{{x}}'], 'go', null, __DIR__, [$tool, ...$first, 'touch made']),
            $words->command(['php', $tool, ...$first, '{{x}}'], 'go', null, __DIR__, ['php', $tool, ...$first, 'touch made']),
        ];

        foreach (['vendor/bin/phpunit', './node_modules/.bin/vitest', '.venv/bin/pytest', '/usr/bin/phpunit', '/usr/local/bin/phpunit'] as $tool) {
            self::assertSame([false, false], $held($tool, 'run'), $tool);
        }
        foreach (['./phpunit', 'tools/phpunit.php', 'vendor/../phpunit', './vitest', './pytest'] as $script) {
            self::assertSame([true, true], $held($script, 'run'), $script);
            self::assertSame([false, false], $held($script, 'tests'), 'a script like any other');
        }
        foreach (['/tmp/phpunit', '/usr/bin/../../tmp/phpunit', '/usr/bin/sub/phpunit', '~/vendor/bin/phpunit', '/usr/bin/tool'] as $away) {
            self::assertSame([true, true], $held($away), $away);
        }
        self::assertTrue($words->command(['php', 'phpunit.phar', 'eval', '{{x}}'], 'go'));
        self::assertTrue($words->command(['phpunit', '{{x}}'], 'go'), 'a bare name may be any program');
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

    /** A command hands on what it was given; an agent answers for itself. */
    public function testWhatIsMadeOfTheCallersWords(): void
    {
        $words = $this->words("  - {name: '1', type: command, command: [basename, '{{x}}']}\n"
            . "  - {name: two, type: command, command: [cat, a], cwd: 'libs/{{1.output}}'}\n"
            . "  - {name: own, type: command, command: [cat, a]}\n"
            . "  - {name: told, prompt: 'Fix {{x}} and {{1.output}}'}\n"
            . "  - {name: rows, type: map, from: {stage: two, pointer: /rows}, steps: [{name: ask, prompt: 'p {{item}}'}, {name: see, type: command, command: [echo, '{{ask.output}}']}]}\n"
            . "  - {name: given, uses: other, with: {a: '{{two.output}}'}}\n"
            . "  - {name: alone, uses: other, with: {a: '{{own.output}}'}}\n");

        foreach (['{{1.output}}', '{{1.capture}}', '{{two./a/b}}', '{{given.output}}'] as $his) {
            self::assertTrue($words->fill($his, 'end'), $his);
            self::assertTrue($words->command(['sh', '-c', "echo {$his}"], 'end'), $his);
        }
        foreach (['{{own.output}}', '{{told.output}}', '{{alone.output}}', '{{ask.output}}', '{{10.output}}'] as $own) {
            self::assertFalse($words->command(['sh', '-c', "echo {$own}"], 'end'), $own);
        }
        self::assertTrue($words->fill('{{item}}', 'rows'));
        self::assertTrue($words->areAll('{{1.output}}', 'end'), 'an agent told only that is his');
        self::assertFalse($words->areAll('{{told.output}}', 'end'));
    }

    /** The rows of a fan-out are named by its items, and an error by the row that failed. */
    public function testWhatNamesTheCallersWords(): void
    {
        $words = $this->words("  - {name: his, type: parallel, from: {context: x}, prompt: 'p {{item}}'}\n"
            . "  - {name: own, type: parallel, from: {glob: 'src/*.php'}, prompt: 'p {{path}}'}\n");
        $code = static fn (string $token): bool => $words->command(['sh', '-c', "echo {$token}"], 'end');

        self::assertSame([true, true, true], [$code('{{his.output}}'), $code('{{his.failed}}'), $code('{{run.error}}')]);
        self::assertSame([false, false], [$code('{{own.output}}'), $code('{{run.id}}')]);
        self::assertFalse($words->command(['echo', '{{his.output}}'], 'end'));
        self::assertFalse($words->areAll('{{his.output}}', 'end'), 'its agents said that');
    }

    /** What a round hands to the next one is what the stage said. */
    public function testTheRoundsOfAStageOverTheCallersWords(): void
    {
        $words = $this->words("  - {name: his, type: map, from: {context: x}, steps: [{name: s, type: command, command: [echo, '{{item}}']}], loop: {max: 2, until: {stage: his, contains: OK}}}\n"
            . "  - {name: named, type: map, from: {context: x}, steps: [{name: s, prompt: 'p {{item}}'}], loop: {max: 2, until: {stage: named, contains: OK}}}\n"
            . "  - {name: own, type: map, from: {glob: '*'}, steps: [{name: s, prompt: 'p {{path}}'}], loop: {max: 2, until: {stage: own, contains: OK}}}\n");
        foreach (['previous', 'seen', 'fresh'] as $token) {
            $code = static fn (string $stage): bool => $words->command(['sh', '-c', "true {{{$token}}}"], $stage, step: 's');
            self::assertSame([true, true, false], array_map($code, ['his', 'named', 'own']), $token);
        }
    }

    public function testWhatAStepIsHandedByTheOneBeforeIt(): void
    {
        $words = $this->words("  - name: rows\n    type: map\n    from: {glob: '*.php'}\n    steps:\n"
            . "      - {name: a, type: command, command: [echo, '{{x}}']}\n"
            . "      - {name: b, type: command, command: [pwd], when: {step: a, pointer: /k, equals: v}}\n"
            . "      - {name: c, prompt: go on}\n"
            . "      - {name: d, type: command, command: [pwd]}\n");
        $held = static fn (string $step): bool => $words->command(['sh', '-c', '{{prevResult}}'], 'rows', step: $step);

        self::assertSame([false, true, true, false], array_map($held, ['a', 'b', 'c', 'd']));
        self::assertTrue($words->command(['sh', '-c', '{{a.output}}'], 'rows', step: 'd'));
        self::assertFalse($words->command(['sh', '-c', '{{b.output}}'], 'rows', step: 'd'));
        self::assertFalse($words->command(['sh', '-c', '{{prevResult}}'], 'other', step: 'b'));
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
