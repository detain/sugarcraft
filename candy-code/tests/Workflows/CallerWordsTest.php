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
        ] as $argv) {
            yield implode(' ', $argv) => [$argv];
        }
    }

    /** @param list<string> $argv */
    #[DataProvider('mayRunTheValue')]
    public function testAValueThatMayBeRunIsTheCallersCommand(array $argv): void
    {
        self::assertTrue($this->words("  - {name: go, prompt: p}\n")->command($argv, 'go'));
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function takeTheValueAsData(): iterable
    {
        foreach ([
            ['php', 'run.php', '{{x}}'], ['php', '-d', 'a=1', 'run.php', '-r', '{{x}}'], ['sh', './deploy.sh', '-c', '{{x}}'], ['bash', '-euo', 'pipefail', 'a.sh', '{{x}}'],
            ['/usr/bin/python3', '-u', 'tools/a.py', '--in={{x}}'], ['node', 'a.js', '{{x}}'], ['./deploy.sh', '{{x}}'], ['tools/board', 'add', '{{x}}'],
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
        self::assertFalse($this->words("  - {name: go, prompt: p}\n")->command($argv, 'go'));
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
