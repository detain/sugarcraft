<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowGrammarGlossary;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * wf-impl P0-1: the `Workflow` tool's description is the model's ONLY view of
 * the grammar, so it is generated from the loader's own rosters and pinned
 * here. A key the loader learns without a gloss — or a gloss for a key the
 * loader refuses — goes red, in the style of ReadmeRosterDriftTest.
 */
final class WorkflowToolDescriptionDriftTest extends TestCase
{
    public function testEveryStageTypeHasAGlossAndNoGlossNamesAnUnknownType(): void
    {
        $this->assertEqualsCanonicalizing(Workflow::STAGE_TYPES, array_keys(WorkflowGrammarGlossary::STAGE_TYPES));
    }

    public function testEveryTaskKeyHasAGlossAndNoGlossNamesAnUnknownKey(): void
    {
        $this->assertEqualsCanonicalizing(WorkflowRegistry::YAML_TASK_KEYS, array_keys(WorkflowGrammarGlossary::TASK_KEYS));
    }

    public function testEveryStageKeyHasAGlossAndNoGlossNamesAnUnknownKey(): void
    {
        $this->assertEqualsCanonicalizing(self::registryStageKeys(), array_keys(WorkflowGrammarGlossary::STAGE_KEYS));
    }

    public function testNoGlossIsBlank(): void
    {
        foreach ([WorkflowGrammarGlossary::STAGE_TYPES, WorkflowGrammarGlossary::STAGE_KEYS, WorkflowGrammarGlossary::TASK_KEYS, WorkflowGrammarGlossary::INTERPOLATION] as $roster) {
            foreach ($roster as $key => $gloss) {
                $this->assertNotSame('', trim($gloss), "gloss for {$key}");
            }
        }
    }

    public function testTheDescriptionCarriesEveryTypeAndKeyWithItsGloss(): void
    {
        $description = (new WorkflowTool())->description();

        foreach (Workflow::STAGE_TYPES as $type) {
            $this->assertStringContainsString("- `{$type}`: " . WorkflowGrammarGlossary::STAGE_TYPES[$type], $description);
        }
        foreach (self::registryStageKeys() as $key) {
            $this->assertStringContainsString("- `{$key}`: " . WorkflowGrammarGlossary::STAGE_KEYS[$key], $description);
        }
        foreach (WorkflowRegistry::YAML_TASK_KEYS as $key) {
            $this->assertStringContainsString("- `{$key}`: " . WorkflowGrammarGlossary::TASK_KEYS[$key], $description);
        }
        foreach (array_keys(WorkflowGrammarGlossary::INTERPOLATION) as $form) {
            $this->assertStringContainsString("`{$form}`", $description);
        }
    }

    public function testATaskKeyWithoutAGlossStillReachesTheModelBare(): void
    {
        // The generator walks the LOADER's roster, so a new key is never
        // invisible to the model even before its gloss lands.
        $grammar = WorkflowGrammarGlossary::grammar(['name', 'brandNewKey']);

        $this->assertStringContainsString("- `brandNewKey`\n", $grammar);
    }

    public function testTheDescriptionEndsByPointingAtTheSkill(): void
    {
        $this->assertStringEndsWith(
            'Load the `workflow-authoring` skill before authoring a non-trivial plan.',
            (new WorkflowTool())->description(),
        );
    }

    /** C6: the top-level gloss and the loader's document roster are one set. */
    public function testEveryTopLevelKeyHasAGlossAndNoGlossNamesAnUnknownKey(): void
    {
        $this->assertEqualsCanonicalizing(WorkflowRegistry::YAML_WORKFLOW_KEYS, array_keys(WorkflowGrammarGlossary::WORKFLOW_KEYS));
    }

    /** C6: every `config:` key the loader reads is glossed and named in the plan schema. */
    public function testEveryConfigKeyIsGlossedAndInThePlanSchema(): void
    {
        $plan = (new WorkflowTool())->inputSchema()['properties']['plan']['description'];
        foreach (WorkflowRegistry::YAML_CONFIG_KEYS as $key) {
            $this->assertStringContainsString($key . ':', WorkflowGrammarGlossary::WORKFLOW_KEYS['config'], "config.{$key} has no gloss");
            $this->assertStringContainsString($key, $plan);
        }
    }

    public function testThePlanSchemaDescriptionNamesEveryStageShape(): void
    {
        $plan = (new WorkflowTool())->inputSchema()['properties']['plan']['description'];

        foreach (['tasks:', 'parallel: true', 'agents:', 'from:', 'type: pipeline', 'type: verification', 'task:', 'verifier:', 'uses:', 'when', 'loop', 'capture'] as $shape) {
            $this->assertStringContainsString($shape, $plan);
        }
    }

    /**
     * E1/C5: the plan schema is generated from the rosters too — every stage
     * type has a shape spelling, and every modifier stage key and task key
     * the loader knows is named.
     */
    public function testThePlanSchemaDescriptionIsGeneratedFromTheRosters(): void
    {
        $this->assertEqualsCanonicalizing(Workflow::STAGE_TYPES, array_keys(WorkflowGrammarGlossary::STAGE_SHAPES));
        $this->assertSame([], array_diff(WorkflowGrammarGlossary::SHAPE_STAGE_KEYS, self::registryStageKeys()), 'a shape key the loader does not know');

        $plan = (new WorkflowTool())->inputSchema()['properties']['plan']['description'];
        foreach (['type: map', 'steps:', 'minSuccess', 'announce'] as $shape) {
            $this->assertStringContainsString($shape, $plan);
        }
        foreach (array_diff(self::registryStageKeys(), WorkflowGrammarGlossary::SHAPE_STAGE_KEYS) as $modifier) {
            $this->assertStringContainsString('`' . $modifier . '`', $plan);
        }
        foreach (WorkflowRegistry::YAML_TASK_KEYS as $key) {
            $this->assertStringContainsString('`' . $key . '`', $plan);
        }
    }

    public function testBudgetAndResumeFromAreInTheInputSchema(): void
    {
        $schema = (new WorkflowTool())->inputSchema();

        $this->assertSame('integer', $schema['properties']['budget']['type']);
        $this->assertSame(1, $schema['properties']['budget']['minimum']);
        $this->assertSame('string', $schema['properties']['resumeFrom']['type']);
    }

    /** A model that is shown a ceiling sets one, and its user did not ask for that. */
    public function testNothingAModelReadsSuggestsACeilingTheUserDidNotName(): void
    {
        $skill = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Skills/BuiltIn/workflow-authoring/SKILL.md');
        preg_match_all('/^```\w*\n(.*?)^```/ms', $skill, $blocks);
        $this->assertGreaterThan(5, \count($blocks[1]));
        foreach ($blocks[1] as $block) {
            $this->assertDoesNotMatchRegularExpression('/\b(?:maxTokens|maxCost|"budget")\s*:\s*\d/', $block);
        }
        $this->assertStringContainsString('a run has no token or cost ceiling by default', $skill);

        $tool = new WorkflowTool();
        $this->assertStringContainsString('A run has no token or cost ceiling by default.', $tool->description());
        $this->assertStringContainsString('only when the user names a limit', $tool->inputSchema()['properties']['budget']['description']);
    }

    public function testDryRunIsInTheInputSchema(): void
    {
        $schema = (new WorkflowTool())->inputSchema();

        $this->assertSame('boolean', $schema['properties']['dryRun']['type']);
        // `plan` is no longer schema-required: it and `workflow` are
        // alternatives, and exactly-one is enforced in execute() where the
        // refusal can be a readable message instead of a validator error.
        $this->assertSame([], $schema['required']);
    }

    public function testTheSavedNameAndContextFileInputsAreInTheSchema(): void
    {
        $schema = (new WorkflowTool())->inputSchema();

        $this->assertSame('string', $schema['properties']['workflow']['type']);
        $this->assertSame('string', $schema['properties']['contextFile']['type']);
    }

    /** @return list<string> the registry's private stage-key roster */
    private static function registryStageKeys(): array
    {
        $value = (new \ReflectionClassConstant(WorkflowRegistry::class, 'YAML_STAGE_KEYS'))->getValue();
        self::assertIsArray($value);

        return $value;
    }
}
