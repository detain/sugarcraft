<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/** The skill a model reads before it writes a workflow: its plans load and lint, and it names what there is to write. */
final class AuthoringSkillTest extends TestCase
{
    use DrivesPlansTrait;

    /** The whole plans of the skill, by name. @return array<string, string> */
    private static function wholePlans(): array
    {
        preg_match_all('/^```yaml\n(name: ([\w-]+).*?)^```/ms', self::skill(), $found);

        return array_combine($found[2], $found[1]);
    }

    private static function skill(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Skills/BuiltIn/workflow-authoring/SKILL.md');
    }

    public function testEveryWholePlanPassesTheLint(): void
    {
        mkdir($this->root . '/vendor/bin', 0o700, true);
        file_put_contents($this->root . '/vendor/bin/phpunit', "#!/bin/sh\n");
        chmod($this->root . '/vendor/bin/phpunit', 0o700);
        $plans = self::wholePlans();
        self::assertSame(['review-changes', 'review-diff', 'review-files'], array_keys($plans));
        foreach ($plans as $name => $plan) {
            $findings = $this->lint($plan, ['scope' => 'src', 'base' => 'main']);
            self::assertSame([], array_values(array_filter($findings, static fn (string $finding): bool => str_starts_with($finding, 'error'))), $name);
        }
        self::assertSame([], $this->lint($plans['review-files']), 'the example for the keys below is clean');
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
