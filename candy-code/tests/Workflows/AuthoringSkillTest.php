<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowGrammarGlossary;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowToolGuide;

/** The skill a model reads before it writes a workflow: its plans load and lint, and it names what there is to write. */
final class AuthoringSkillTest extends TestCase
{
    use DrivesPlansTrait;

    /** The values the examples of the docs are run with. */
    private const CONTEXT = ['rows' => [['id' => 'r1', 'title' => 'one']], 'steps' => [['id' => 'r1', 'title' => 'one']], 'files' => ['src/A.php']];

    private const SKILL = __DIR__ . '/../../src/Skills/BuiltIn/workflow-authoring/SKILL.md';

    private const WORKFLOW_DOCS = __DIR__ . '/../../docs/WORKFLOWS.md';

    private const SHIPPED_PLANS = __DIR__ . '/../../examples/workflows';

    /** The whole plans of the skill, by name. @return array<string, string> */
    private static function wholePlans(): array
    {
        preg_match_all('/^```yaml\n(name: ([\w-]+).*?)^```/ms', self::skill(), $found);

        return array_combine($found[2], $found[1]);
    }

    private static function skill(): string
    {
        return (string) file_get_contents(self::SKILL);
    }

    /** What a session that asks before it runs commands has allowed for the examples. */
    private function allowTheExamples(): void
    {
        foreach (['vendor/bin/phpunit' => "#!/bin/sh\n", 'tools/board.php' => (string) file_get_contents(self::SHIPPED_PLANS . '/tools/board.php')] as $file => $content) {
            mkdir(\dirname("{$this->root}/{$file}"), 0o700, true);
            file_put_contents("{$this->root}/{$file}", $content);
            chmod("{$this->root}/{$file}", 0o700);
        }
        $this->gate = new PermissionGate(PermissionMode::Default, [
            new PermissionRule('Bash(vendor/bin/phpunit)', PermissionAction::Allow),
            new PermissionRule('Bash(php tools/board.php *)', PermissionAction::Allow),
            new PermissionRule('Bash(make *)', PermissionAction::Allow),
        ], new SafetyClassifier());
    }

    public function testEveryWholePlanPassesTheLint(): void
    {
        $this->allowTheExamples();
        $plans = self::wholePlans();
        self::assertSame(['review-changes', 'review-diff', 'review-files', 'drive-board'], array_keys($plans));
        foreach ($plans as $name => $plan) {
            $findings = $this->lint($plan, ['scope' => 'src', 'base' => 'main']);
            self::assertSame([], array_values(array_filter($findings, static fn (string $finding): bool => str_starts_with($finding, 'error'))), $name);
        }
        self::assertSame([], $this->lint($plans['review-files']), 'the example for the keys below is clean');
        self::assertSame([], $this->lint($plans['drive-board']), 'the example for the rules is clean');
        self::assertSame([], $this->lint(WorkflowToolGuide::EXAMPLE, ['files' => ['src/A.php', 'src/B.php']]), 'the example in the description of the tool is clean');
        self::assertStringContainsString("```yaml\n" . WorkflowToolGuide::EXAMPLE . "\n```", WorkflowToolGuide::description(1));
        self::assertSame([], $this->lint((string) file_get_contents(self::SHIPPED_PLANS . '/drive-board.yaml')), 'the shipped example for the rules is clean');
    }

    /**
     * What the skill and docs/WORKFLOWS.md show can be copied: every example
     * passes the lint, a part of a plan with stand-ins for the stages it reads.
     */
    #[TestWith([self::SKILL, 9])]
    #[TestWith([self::WORKFLOW_DOCS, 20])]
    public function testEveryExamplePassesTheLint(string $file, int $atLeast): void
    {
        $this->allowTheExamples();
        mkdir($this->root . '/plan');
        file_put_contents($this->root . '/plan/board.tsv', "id\tstatus\tprereqs\ttarget\ttitle\nr1\tpending\t\tsrc\tone\n");
        file_put_contents($this->root . '/workflows/author-draft.yaml', "name: author-draft\nstages:\n  - {name: draft, prompt: 'Write from {{notes}}'}\n");
        $docs = (string) file_get_contents($file);
        preg_match_all('/^( *)```yaml\n(.*?)^ *```/ms', $docs, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        self::assertGreaterThan($atLeast, \count($found));

        $wrong = [];
        foreach ($found as [, , [$block, $at]]) {
            if (str_starts_with($block, 'hooks:')) {
                continue;
            }
            try {
                $findings = array_filter($this->lint(self::completed($block), self::CONTEXT), static fn (string $finding): bool => str_starts_with($finding, 'error'));
            } catch (WorkflowLoadException $e) {
                $findings = [$e->getMessage()];
            }
            if ($findings !== []) {
                $wrong['line ' . (substr_count($docs, "\n", 0, $at) + 1)] = $findings;
            }
        }
        self::assertSame([], $wrong);
    }

    /** The part $yaml of a plan as a whole plan. */
    private static function completed(string $yaml): string
    {
        $yaml = (string) preg_replace('/^' . str_repeat(' ', strspn($yaml, ' ')) . '/m', '', $yaml);
        $yaml = (string) preg_replace('/\A(?:#.*\n)+/', '', $yaml);
        $yaml = match (true) {
            str_starts_with($yaml, 'when:') => "- name: guarded\n  prompt: go\n" . preg_replace('/^/m', '  ', $yaml),
            str_starts_with($yaml, 'steps:') => "- name: each\n  type: map\n  from: {context: rows}\n" . preg_replace('/^/m', '  ', $yaml),
            default => $yaml,
        };
        [$head, $stages] = str_starts_with($yaml, '- ') ? ['', $yaml] : [...(array) preg_split('/^stages:.*\n/m', $yaml, 2), ''];

        preg_match_all('/\bstage: (\w+)/', $stages, $read);
        $before = '';
        foreach (array_unique($read[1]) as $name) {
            if (preg_match("/name: {$name}\\b/", $stages) !== 1) {
                $before .= "- {name: {$name}, prompt: go}\n";
            }
        }
        $indent = strspn($stages, ' ');
        if ($head === '') {
            preg_match_all('/\$ref: (\w+)/', $stages, $schemas);
            foreach (array_unique($schemas[1]) as $i => $name) {
                $head .= ($i === 0 ? "schemas:\n" : '') . "  {$name}: {type: object}\n";
            }
        }

        return $head . "stages:\n" . preg_replace('/^(?=.)/m', str_repeat(' ', $indent), $before) . $stages;
    }

    /** One text in four places: whoever reads one of them gets the same rules. */
    public function testTheRulesAreTheSameEverywhere(): void
    {
        $plain = static fn (string $text): string => (string) preg_replace('/\s+/', ' ', $text);
        $docs = $plain((string) file_get_contents(self::WORKFLOW_DOCS));
        foreach (array_values(WorkflowToolGuide::RULES) as $i => $rule) {
            self::assertStringContainsString(' ' . ($i + 1) . '. ' . $rule . ' ', $plain(self::skill()), 'the skill');
            self::assertStringContainsString(' ' . ($i + 1) . '. ' . $rule . ' ', $docs, 'docs/WORKFLOWS.md');
        }
        $english = require \dirname(__DIR__, 2) . '/lang/en.php';
        foreach (WorkflowToolGuide::RULES as $name => $rule) {
            self::assertSame($rule, $english["host.workflow.rule.{$name}"] ?? null, 'the help of /workflow');
        }
    }

    public function testTheSkillKnowsEveryFormTheGlossaryExplains(): void
    {
        foreach (array_keys(WorkflowGrammarGlossary::INTERPOLATION) as $form) {
            self::assertStringContainsString("{$form}`", self::skill());
        }
        foreach (Workflow::STAGE_TYPES as $type) {
            self::assertSame(1, preg_match("/^\\| .*{$type}/m", self::skill()), "the skill has no row for {$type}");
        }
        foreach ((new WorkflowTool())->inputSchema()['properties'] as $input => $_) {
            self::assertSame(1, preg_match("/[`\"]{$input}[`\":]/", self::skill()), "the skill does not name the input {$input}");
        }
    }

    /** The shipped example with the script it ships with: what is open is claimed, booked and never left behind. */
    public function testTheBoardExampleRuns(): void
    {
        $this->allowTheExamples();
        $plan = (string) file_get_contents(self::SHIPPED_PLANS . '/drive-board.yaml');
        mkdir($this->root . '/plan');
        $board = $this->root . '/plan/board.json';
        $rows = static fn (string ...$status): string => (string) json_encode(array_map(static fn (int $i, string $s): array => ['id' => "r{$i}", 'task' => "task {$i}", 'status' => $s], array_keys($status), $status));
        $status = static fn (): array => array_column(json_decode((string) file_get_contents($board), true), 'status', 'id');

        file_put_contents($board, $rows('done', 'pending', 'pending', 'pending'));
        $this->answers = [
            'Do this and nothing else: task 1' => '{"landed":true,"notes":"a.php:1"}',
            'Do this and nothing else: task 2' => '{"landed":true,"notes":"b.php:1"}',
            'Do this and nothing else: task 3' => AgentStatus::Failed,
            'Review what was done for "task 1"' => '{"approve":true,"findings":""}',
            'Review what was done for "task 2"' => '{"approve":false,"findings":"wrong"}',
        ];
        $result = $this->runPlan($plan);
        self::assertSame(['claim' => 'completed', 'drive' => 'completed', 'book' => 'completed', 'release' => 'completed'], self::statuses($result));
        self::assertSame(['r0' => 'done', 'r1' => 'done', 'r2' => 'review', 'r3' => 'pending'], $status());
        self::assertSame(['r1', 'r2'], array_column($result->result->value['rows'], 'id'));

        // Nothing landed: the run fails and keeps its rows for a resume.
        file_put_contents($board, $rows('pending'));
        $this->answers = ['Do this' => '{"landed":false,"notes":"blocked"}'];
        self::assertSame(['claim' => 'completed', 'drive' => 'completed', 'book' => 'failed'], self::statuses($this->runPlan($plan)));
        self::assertSame(['r0' => 'running'], $status());

        // Nothing to claim: no agent is asked.
        file_put_contents($board, $rows('done'));
        $asked = \count($this->prompts());
        self::assertSame(['claim' => 'failed'], self::statuses($this->runPlan($plan)));
        self::assertCount($asked, $this->prompts());
    }

    /** In the example every request carries: the report can say which file a reviewer failed on. */
    public function testTheExampleOfTheToolNamesItsItems(): void
    {
        $this->answers = ['Review src/A.php' => '{"clean":true,"findings":[]}', 'Review src/B.php' => AgentStatus::Failed, 'Review src/C.php' => '{"clean":true,"findings":[]}'];
        $this->runPlan(strtr(WorkflowToolGuide::EXAMPLE, ['minSuccess: 80%' => 'minSuccess: 1', '[git, rev-parse, HEAD]' => '[echo, abc]']), ['files' => ['src/A.php', 'src/B.php', 'src/C.php']]);

        $prompts = $this->prompts();
        self::assertStringContainsString('{"key":"src/B.php","index":1,"status":"failed"', end($prompts));
    }

    /** The rules send whoever saw a run fail to a resume, so the plans they show have to survive one. */
    public function testAResumeOfABoardPlanBooksEveryRow(): void
    {
        $this->allowTheExamples();
        mkdir($this->root . '/plan');
        $board = $this->root . '/plan/board.json';
        foreach (['the example' => (string) file_get_contents(self::SHIPPED_PLANS . '/drive-board.yaml'), 'the skill' => self::wholePlans()['drive-board']] as $where => $plan) {
            file_put_contents($board, '[{"id":"a","task":"one","status":"pending"},{"id":"b","task":"two","status":"pending"}]');
            $this->answers = ['Do ' => AgentStatus::Failed];
            $failed = $this->runPlan($plan);
            self::assertSame(['claim' => 'completed', 'drive' => 'failed'], self::statuses($failed), $where);

            $this->answers = ['Do ' => '{"landed":true,"notes":"a.php:1"}', 'Review ' => '{"approve":true,"findings":""}'];
            $resumed = $this->resumePlan($failed->workflowId);
            self::assertSame(['claim' => 'completed', 'drive' => 'completed', 'book' => 'completed', 'release' => 'completed'], self::statuses($resumed), $where);
            self::assertSame(['a' => 'done', 'b' => 'done'], array_column(json_decode((string) file_get_contents($board), true), 'status', 'id'), $where);
        }
    }

    public function testTheKeysAStageAndARunCanCarryAreInIt(): void
    {
        $skill = self::skill();
        foreach ([...WorkflowRegistry::YAML_WORKFLOW_KEYS, ...WorkflowRegistry::YAML_CONFIG_KEYS, ...WorkflowRegistry::YAML_STAGE_KEYS, ...array_diff(WorkflowRegistry::YAML_FROM_KEYS, WorkflowBuilder::QUEUE_ONLY_KEYS), ...WorkflowRegistry::YAML_TASK_KEYS] as $key) {
            self::assertSame(1, preg_match('/[`{ ]' . $key . '[`:]/', $skill), "the skill does not name {$key}");
        }
        foreach (['`type: parallel` with `agents:`', 'segment `*`', '`{{stage.capture}}`', '`{{run.status}}`', '`{{run.error}}`', '`{{run.dir}}`'] as $key) {
            self::assertStringContainsString($key, $skill);
        }
        $example = self::wholePlans()['review-files'];
        foreach (['optional: true', 'always: true', 'type: parallel', 'batch: 10', '/data/*/', '.capture}}', '{{run.status}}', "\nresult: "] as $used) {
            self::assertStringContainsString($used, $example);
        }
    }
}
