<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\ScopedBashGrant;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\WorkflowToolGuide;
use Symfony\Component\Yaml\Yaml;

/**
 * The mistakes that wasted real runs, each as the plan that made it: which
 * check says so before anything is paid for, and which rule would have kept
 * the author from it. A mistake no check can see is listed as such, so that
 * its rule is not cut from the texts as a repetition of a warning.
 *
 * Not in the list, because no plan can make them: a board without a command to
 * hold a row back, and a script that cannot write into a directory that is not
 * there when it is called before the launch. Both are for the script to mend.
 */
final class WorkflowMistakesTest extends TestCase
{
    use DrivesPlansTrait;

    private const ROWS = ['run' => 'r1', 'rows' => [['id' => 'a'], ['id' => 'b']]];

    private const FAN_OUT = "  - {name: drive, type: map, from: {context: rows, key: /id}, steps: [{name: work, prompt: 'Do {{item.id}}', tools: [Read]}]}\n";

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: ?string, 3: string, 4: string}> the stages, their context, what the lint answers (null: nothing), the rule and what it has to say */
    public static function mistakes(): iterable
    {
        yield 'the rows have to be claimed before the launch, and nothing checks it' => [
            self::FAN_OUT . "  - {name: book, type: command, command: [php, tools/board.php, book, --run, '{{run}}', --from, '{{drive.capture}}']}\n",
            self::ROWS,
            '[book] board.php is told of {{run}} only here, when the agents since "drive" are paid for.',
            'first',
            'is the first stage, never a step to remember before the launch',
        ];
        yield 'an agent is asked to run one command' => [
            self::FAN_OUT . "  - name: sweep\n    tools: [Bash]\n    prompt: 'You decide nothing. Run exactly: php tools/board.php sweep and answer with its stdout verbatim.'\n",
            self::ROWS,
            '- {"name":"sweep","type":"command","command":["php","tools/board.php","sweep"]}',
            'command',
            'one right command and nothing to judge is `type: command`',
        ];
        yield 'a prompt asks for a command that is not granted' => [
            "  - {name: audit, prompt: 'Run `git fetch -q origin master`, then report who calls foo().', tools: [Read, 'Bash(git show *)']}\n",
            [],
            'git fetch',
            'tools',
            'List every command a prompt needs',
        ];
        yield 'an agent needs a command its prompt does not name' => [
            "  - {name: audit, prompt: 'Find who calls foo() and whether its tests pass.', tools: [Read, 'Bash(git show *)']}\n",
            [],
            null,
            'tools',
            'Every other command needs its own pattern',
        ];
        yield 'more lanes than items that can run together' => [
            self::FAN_OUT,
            self::ROWS,
            '[drive] 2 item(s) for 15 lanes',
            'width',
            'the number of items that can really run together',
        ];
        yield 'rows that wait for one lock' => [
            self::FAN_OUT,
            ['rows' => array_map(static fn (int $i): array => ['id' => "r{$i}", 'lock' => 'src/'], range(1, 15))],
            null,
            'width',
            'wait for the same lock',
        ];
        yield 'a script that did nothing and exits 0' => [
            "  - {name: book, type: command, command: [php, tools/board.php, book]}\n",
            [],
            null,
            'exit',
            'did nothing must exit non-zero',
        ];
    }

    /** @param array<string, mixed> $context */
    #[DataProvider('mistakes')]
    public function testTheLintOrARuleSaysSo(string $stages, array $context, ?string $said, string $rule, string $says): void
    {
        mkdir($this->root . '/tools');
        file_put_contents($this->root . '/tools/board.php', '<?php');
        $findings = implode("\n", $this->lint("config: {maxConcurrent: 15}\nstages:\n{$stages}", $context));

        if ($said === null) {
            self::assertSame('', $findings, 'a check sees it now: say so here');
        } else {
            self::assertStringContainsString($said, $findings);
        }
        self::assertStringContainsString($says, WorkflowToolGuide::RULES[$rule]);
    }

    /** The grant the skill recommends for reading a repository covers what such agents were refused. */
    public function testTheGrantOfTheSkillCoversAnAudit(): void
    {
        $skill = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Skills/BuiltIn/workflow-authoring/SKILL.md');
        self::assertSame(1, preg_match('/`tools: (\[Read, Grep, Glob, "Bash.*?\])`/', $skill, $grant));

        $prompt = 'Run `git fetch -q origin master`, then `git grep -n foo origin/master`, `git ls-tree -r origin/master`, `git rev-parse origin/master`, `git show origin/master:a.php | head -50`, `git log -3 origin/master`, `grep -n foo a.php` and `sed -n 1,20p a.php`.';
        $plan = static fn (string $tools): string => "stages:\n  - {name: audit, prompt: '{$prompt}', tools: {$tools}}\n";

        self::assertSame([], $this->lint($plan($grant[1])));
        // Without Read the patterns are all there is.
        self::assertStringContainsString('does not grant Read', implode("\n", $this->lint($plan('["Bash(git fetch *)"]'))));

        preg_match_all('/`([^`]+)`/', $prompt, $commands);
        $scope = ScopedBashGrant::from(Yaml::parse($grant[1]), []);
        foreach ($commands[1] as $command) {
            self::assertTrue($scope?->covers($command, $this->root), $command);
        }
    }
}
