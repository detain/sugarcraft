<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\CallerWords;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/** Which command of a saved workflow is its caller's: {@see CallPlanLimitsTest} runs them. */
final class CallerWordsTest extends TestCase
{
    /** @return iterable<string, array{0: list<string>, 1: bool}> */
    public static function commands(): iterable
    {
        foreach ([
            ['{{x}}'], ['{{ x.path }}', 'a'], ['./{{x}}.sh'], ['sh', '{{x}}'], ['/bin/bash', '-c', 'make {{x/target}}'],
            ['bash', '-o', 'pipefail', '-c', '{{x}}'], ['php', '-d', 'a=1', '-r', '{{x}}'], ['php', '-d', '{{x}}', 'run.php'],
            ['env', '-u', 'HOME', 'A=1', '{{x}}'], ['timeout', '5', 'sh', '-c', '{{x}}'], ['env', '{{x}}', 'make'],
            ['ssh', 'host', '{{x}}'], ['find', '.', '-exec', '{{x}}', ';'], ['awk', '-v', 'a=1', '{{x}}'],
        ] as $argv) {
            yield implode(' ', $argv) => [$argv, true];
        }
        foreach ([
            ['git', 'log', '{{x}}'], ['sh', '-c', 'make "$1"', 'sh', '{{x}}'], ['php', 'run.php', '{{x}}'],
            ['env', 'A=1', 'make', '{{x}}'], ['timeout', '5', 'git', 'show', '{{x}}'], ['find', '{{x}}', '-name', 'a'],
            ['sh', '-c', '{{xy}}'], ['sh', '-c', '{{find.output}}'], ['make', 'x'],
        ] as $argv) {
            yield implode(' ', $argv) => [$argv, false];
        }
    }

    /** @param list<string> $argv */
    #[DataProvider('commands')]
    public function testTheProgramAndTheCodeAreNotData(array $argv, bool $callers): void
    {
        self::assertSame($callers, $this->words("  - {name: go, prompt: p}\n")->command($argv, 'go'));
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
