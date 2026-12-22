<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowGrammarGlossary;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowToolGuide;

/**
 * What a model is told of the grammar without the skill: the description of
 * the `Workflow` tool, short because every request carries it, and the entries
 * that come back with a refused plan. Both are made from the loader's own
 * rosters. A key the loader learns without a gloss, or a gloss for a key the
 * loader refuses, goes red, in the style of ReadmeRosterDriftTest.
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

    /** It is sent with every request, so what grows here is paid for by everybody. */
    public function testTheDescriptionIsShortAndBeginsWithWhereTheRestIs(): void
    {
        $tool = new WorkflowTool();
        $this->assertLessThan(5200, \strlen($tool->description()));
        $this->assertLessThan(2700, \strlen((string) json_encode($tool->inputSchema())));

        $start = substr($tool->description(), 0, 500);
        $this->assertStringContainsString('load the `workflow-authoring` skill', $start);
        $this->assertStringContainsString('`dryRun: true` first', $start);
    }

    public function testTheDescriptionNamesEveryShapeAndEveryKey(): void
    {
        $this->assertEqualsCanonicalizing(Workflow::STAGE_TYPES, array_keys(WorkflowGrammarGlossary::STAGE_SHAPES));
        $this->assertSame([], array_diff(WorkflowGrammarGlossary::SHAPE_STAGE_KEYS, self::registryStageKeys()), 'a shape key the loader does not know');

        $description = (new WorkflowTool())->description();
        foreach (WorkflowGrammarGlossary::STAGE_SHAPES as $type => $shape) {
            $this->assertStringContainsString("- {$type}: {$shape}\n", $description);
        }
        foreach (array_diff([...self::registryStageKeys(), ...WorkflowRegistry::YAML_TASK_KEYS], WorkflowGrammarGlossary::SHAPE_STAGE_KEYS) as $key) {
            $this->assertStringContainsString("`{$key}`", $description);
        }
        foreach (WorkflowToolGuide::RULES as $rule) {
            $this->assertStringContainsString("- {$rule}\n", $description);
        }
    }

    /** A model that never opened the skill corrects the plan from the refusal. */
    public function testARefusedPlanComesBackWithTheEntriesOfItsKeys(): void
    {
        $refusal = static function (string $plan): string {
            try {
                (new WorkflowRegistry(sys_get_temp_dir()))->fromYamlString($plan);
            } catch (WorkflowLoadException $e) {
                return WorkflowToolGuide::afterRefusal($e->getMessage());
            }
            self::fail("it loads: {$plan}");
        };
        $entry = static fn (string $key, array $glosses): string => "- `{$key}`: {$glosses[$key]}\n";
        $stage = "stages:\n  - name: a\n    prompt: hi\n";

        foreach ([
            [$stage . "    capture: {perItem: true}\n", ['capture'], WorkflowGrammarGlossary::STAGE_KEYS],
            ["stages:\n  - name: a\n    instructions: hi\n", ['prompt'], WorkflowGrammarGlossary::TASK_KEYS],
            ["config: {maxAgent: 5}\n" . $stage, ['config'], WorkflowGrammarGlossary::WORKFLOW_KEYS],
            ["stages:\n  a: {prompt: hi}\n", ['stages'], WorkflowGrammarGlossary::WORKFLOW_KEYS],
            ["stages:\n  - {name: a, type: pipeline}\n", ['stages'], WorkflowGrammarGlossary::STAGE_KEYS],
            [$stage . "  - {name: b, prompt: hi, when: {stage: a, is: 'true'}}\n", ['when'], WorkflowGrammarGlossary::STAGE_KEYS],
            ["stages:\n  - {name: a, type: map, steps: []}\n", ['from'], WorkflowGrammarGlossary::STAGE_KEYS],
        ] as [$plan, $keys, $glosses]) {
            foreach ($keys as $key) {
                $this->assertStringContainsString($entry($key, $glosses), $refusal($plan), $plan);
            }
            $this->assertStringContainsString('`workflow-authoring` skill', $refusal($plan));
        }
        // The list of supported keys is no list of mistakes.
        $this->assertStringNotContainsString('- `retries`', $refusal("stages:\n  - {name: a, prompt: hi, colour: red}\n"));
        $this->assertStringContainsString('`description: "Audit: every step"`', $refusal("description: Audit: every step\n" . $stage));
    }

    /** C6: the top-level gloss and the loader's document roster are one set. */
    public function testEveryTopLevelKeyHasAGlossAndNoGlossNamesAnUnknownKey(): void
    {
        $this->assertEqualsCanonicalizing(WorkflowRegistry::YAML_WORKFLOW_KEYS, array_keys(WorkflowGrammarGlossary::WORKFLOW_KEYS));
    }

    /** C6: every `config:` key the loader reads is glossed. */
    public function testEveryConfigKeyIsGlossed(): void
    {
        foreach (WorkflowRegistry::YAML_CONFIG_KEYS as $key) {
            $this->assertStringContainsString($key . ':', WorkflowGrammarGlossary::WORKFLOW_KEYS['config'], "config.{$key} has no gloss");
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
