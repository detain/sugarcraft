<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * C6 (wf-impl): the rider law at the document's own level. An unknown
 * top-level key and an unknown `config:` key are refused at load, naming the
 * key and the supported set — `config: {maxToken: 50000}` used to load as a
 * run with no token ceiling at all. Also `config.stopOnFirstFailure`, the
 * PHP builder's switch spelled in YAML (strict boolean, default false), and
 * the refusal that lists every unknown key of a file at once
 * ({@see \SugarCraft\Code\Workflows\WorkflowKeyAudit}).
 */
final class WorkflowTopLevelKeyRosterTest extends TestCase
{
    private const STAGES = "stages:\n  - name: one\n    prompt: p\n";

    public function testAnUnknownTopLevelKeyIsRefusedNamingItAndTheSupportedSet(): void
    {
        $this->assertRefused("name: r\nmaxTokens: 5\n" . self::STAGES, 'unknown top-level key "maxTokens" (it belongs under the top-level config:); supported keys: name, description, config, schemas, stages, result');
    }

    public function testAnUnknownConfigKeyIsRefusedNamingItAndTheSupportedSet(): void
    {
        $this->assertRefused(
            "name: r\nconfig: {maxToken: 50000}\n" . self::STAGES,
            '"config" has unknown key "maxToken" (did you mean "maxTokens"?); supported keys: timeout, maxConcurrent, maxAgents, maxTokens, maxCost, finalTokens, stopOnFirstFailure',
        );
    }

    public function testEveryRosterKeyLoads(): void
    {
        $workflow = $this->registry()->fromYamlString(
            "name: r\ndescription: d\nschemas: {s: {type: object}}\n"
            . "config: {timeout: 60, maxConcurrent: 2, maxAgents: 9, maxTokens: 100, maxCost: 1.5, stopOnFirstFailure: true}\n"
            . self::STAGES,
        );

        self::assertSame(60, $workflow->timeout);
        self::assertSame(2, $workflow->maxConcurrent);
        self::assertSame(9, $workflow->maxAgents);
        self::assertSame(100, $workflow->maxTokens);
        self::assertSame(1.5, $workflow->maxCost);
        self::assertTrue($workflow->stopOnFirstFailure);
    }

    public function testStopOnFirstFailureDefaultsToFalseAndTakesAnExplicitFalse(): void
    {
        self::assertFalse($this->registry()->fromYamlString("name: r\n" . self::STAGES)->stopOnFirstFailure);
        self::assertFalse($this->registry()->fromYamlString("name: r\nconfig: {stopOnFirstFailure: false}\n" . self::STAGES)->stopOnFirstFailure);
    }

    /** @return array<string, array{string}> */
    public static function nonBooleans(): array
    {
        return [
            'quoted yes' => ["'yes'"],
            'one' => ['1'],
            'quoted true' => ["'true'"],
            'null' => ['~'],
        ];
    }

    #[DataProvider('nonBooleans')]
    public function testStopOnFirstFailureIsAStrictBoolean(string $value): void
    {
        $this->assertRefused(
            "name: r\nconfig:\n  stopOnFirstFailure: {$value}\n" . self::STAGES,
            '"config.stopOnFirstFailure" must be a boolean (true or false, unquoted)',
        );
    }

    public function testTheRostersAreWhatTheLoaderReads(): void
    {
        // Every roster key the parser does not read would be a key that
        // loads and does nothing — the bug class this roster closes.
        $source = (string) file_get_contents((new \ReflectionClass(WorkflowRegistry::class))->getFileName());
        foreach (WorkflowRegistry::YAML_CONFIG_KEYS as $key) {
            self::assertStringContainsString("array_key_exists('{$key}', \$data['config'])", $source, "config.{$key} is on the roster but never read");
        }
        foreach (WorkflowRegistry::YAML_WORKFLOW_KEYS as $key) {
            self::assertMatchesRegularExpression("/\\\$data\\['{$key}'\\]|'{$key}', \\\$data|\\\$data, '{$key}'/", $source, "{$key} is on the roster but never read");
        }
    }

    /** The author is often a model, which resends the whole plan for each correction. */
    public function testEveryUnknownKeyIsInOneRefusalEachWithWhatItMeant(): void
    {
        $plan = <<<'YAML'
            name: r
            stage: []
            stages:
              - {name: a, prompt: p, tolls: [Read]}
              - {name: b, tasks: [{prompt: p, retrys: 2, capture: true}, {type: coder, prompt: q}]}
              - {name: c, type: command, comand: [ls], steps: []}
              - {name: d, prompt: p, reviewers: [], quorom: 2}
              - name: e
                type: map
                from: {context: xs, kay: /id}
                steps:
                  - {name: s, type: command, command: [ls], reviewers: []}
                  - {name: t, prompt: p, maxTokens: 5}
              - {name: f, parallel: true, agents: [{agent: coder, prompt: p}]}
            YAML;
        try {
            $this->registry()->fromYamlString($plan);
            self::fail('the document must not load quietly');
        } catch (WorkflowLoadException $error) {
            $lines = explode("\n", $error->getMessage());
        }

        self::assertSame('Workflow file (plan) has 13 keys that are not read where they stand:', array_shift($lines));
        self::assertSame([
            '- has unknown top-level key "stage" (did you mean "stages"?); supported keys: name, description, config, schemas, stages, result',
            '- stage \'a\' has unknown key "tolls" (did you mean "tools"?)',
            '- stage \'b\' task #1 has unknown keys "retrys" (did you mean "retries"?), "capture" (it belongs on the stage)',
            '- stage \'b\' task #2 has unknown key "type" (did you mean "agent"?)',
            '- stage \'c\' has unknown key "comand" (did you mean "command"?)',
            '- stage \'d\' has unknown key "quorom" (did you mean "quorum"?)',
            '- stage \'e\' "from" has unknown key "kay" (did you mean "key"?)',
            '- stage \'e\' step #1 has unknown key "reviewers" (only a type: review-fix stage or step reads it)',
            '- stage \'e\' step #2 has unknown key "maxTokens" (it belongs under the top-level config:)',
            '- stage \'f\' agent #1 has unknown key "agent" (did you mean "type"?)',
        ], array_map(static fn (string $line, int $i): string => $i === 0 ? $line : explode('; supported keys', $line)[0], $lines, array_keys($lines)));
        self::assertStringEndsWith('; supported keys: name, type, when, announce, optional, always, command, timeout, cwd, retries; it also carries "steps", which only a type: map stage reads (delete it; this stage runs its one command and nothing else)', $lines[4]);
        self::assertStringContainsString('it also carries "reviewers", which only a type: review-fix stage or step reads (delete it, or write the whole loop: ', $lines[5]);
        self::assertStringNotContainsString('reviewers, ', $lines[1], 'a plain stage is not offered the keys of another type');
    }

    /** @return iterable<string, array{string, string}> a stage with a key of another shape, the stage to write */
    public static function misplaced(): iterable
    {
        yield 'a command without its type' => ['{name: a, command: "make test", timeout: 5}', '`- {"name":"a","type":"command","command":["make","test"],"timeout":5}`'];
        yield 'a command beside a prompt' => ['{name: a, command: [make], cwd: libs, prompt: p}', '`- {"name":"a","type":"command","command":["make"],"cwd":"libs"}` and leave the agent with its prompt: in a stage of its own'];
        yield 'a directory for an agent' => ['{name: a, prompt: p, cwd: libs}', 'delete it and name the directory in the prompt, or let a command run there: `- {"name":"a","type":"command","command":["<program>"],"cwd":"libs"}`'];
        yield 'a loop key' => ['{name: a, prompt: p, reviewers: []}', 'delete it, or write the whole loop: `- {"name":"a","type":"review-fix",'];
        yield 'an agent in a command' => ['{name: a, type: command, command: [make], prompt: p}', 'or move the agent to a stage of its own: `- {"name":"a_agent","prompt":"<what it is to do>"}`'];
        yield 'agents in a step' => ['{name: a, type: map, from: {context: xs}, steps: [{name: s, prompt: p, parallel: true}]}', 'list the agents that are to run at once: `- {"name":"s","type":"parallel","agents":[{"name":"<agent>","prompt":"<what it is to do>"}]}`'];
    }

    #[DataProvider('misplaced')]
    public function testAKeyOfAnotherShapeIsAnsweredWithTheStageToWrite(string $stage, string $right): void
    {
        $this->assertRefused("name: r\nstages:\n  - {$stage}\n", $right);
        preg_match('/`- (\{.*?\})`/', $right . '"}],"fixer":{"prompt":"p"}}`', $line);
        if (json_decode($line[1] ?? '', true) !== null) {
            self::assertCount(1, $this->registry()->fromYamlString("name: r\nstages:\n  - {$line[1]}\n")->stages);
        }
    }

    /** @return iterable<string, array{string, string}> a plan with a key or type of another shape, what the refusal says of it */
    public static function advised(): iterable
    {
        $plan = static fn (string $stage): string => "name: r\nstages:\n  - {$stage}\n";
        yield 'a list of items' => [$plan('{name: a, prompt: p, from: {context: xs}}'), 'write `type: parallel` beside it'];
        yield 'steps alone' => [$plan('{name: a, steps: [{name: s, prompt: p}]}'), 'write `type: map` and `from: {context: <key that holds the items>}` beside it'];
        yield 'a command of a map' => [$plan('{name: a, type: map, from: {context: xs}, steps: [{name: s, prompt: p}], command: [make]}'), 'make it one of the steps: `- {"name":"command","type":"command","command":["make"]}`'];
        yield 'steps without a map' => [$plan('{name: a, from: {context: xs}, steps: [{name: s, prompt: p}]}'), 'write `type: map` beside it'];
        yield 'one agent has no others' => [$plan('{name: a, prompt: p, minSuccess: 1}'), 'delete it, for there is one agent here'];
        yield 'a loop without its type' => [$plan('{name: a, reviewers: [{name: x, prompt: p}], fixer: {prompt: p}}'), 'write `type: review-fix` and a limit such as `max: 5` beside it'];
        yield 'capture of a command' => [$plan('{name: a, type: command, command: [make], capture: true}'), 'delete it; `{{a.output}}` is what the command printed'];
        yield 'cache of a command' => [$plan('{name: a, type: command, command: [make], cache: true}'), 'is reached); delete it'];
        yield 'capture of a step' => [$plan('{name: a, type: map, from: {context: xs}, steps: [{name: s, prompt: p, capture: true}]}'), 'move it up to the stage, beside steps:'];
        yield 'a workflow in a step' => [$plan('{name: a, type: map, from: {context: xs}, steps: [{name: s, uses: x}]}'), 'give it a stage of its own'];
        yield 'a command as a line' => [$plan('{name: a, type: command, command: "make test | tail"}'), 'write `command: ["bash","-c","make test | tail"]`'];
        yield 'agent_type' => [$plan('{name: a, prompt: p, agent_type: coder}'), '"agent_type" (did you mean "agent"?)'];
        yield 'agent_type of a lane' => [$plan('{name: a, type: parallel, agents: [{agent_type: coder, prompt: p}]}'), '"agent_type" (did you mean "type"?)'];
        yield 'steps of a document' => ["name: r\nsteps: []\nstages: [{name: a, prompt: p}]\n", '"steps" (did you mean "stages"?)'];
        yield 'instructions' => [$plan('{name: a, instructions: p}'), '"instructions" (did you mean "prompt"?)'];
        yield 'needs' => [$plan('{name: a, prompt: p, needs: [b]}'), '"needs" (delete it: stages run in the order they are written'];
        yield 'dependsOn' => [$plan('{name: a, prompt: p, dependsOn: b}'), '"dependsOn" (delete it: stages run in the order they are written'];
        yield 'context of a workflow' => [$plan('{name: a, uses: x, context: {b: 1}}'), '"context" (did you mean "with"?)'];
        yield 'items' => [$plan('{name: a, prompt: p, items: [1]}'), '"items" (one agent per item is `type: parallel` with `from: {context: <key>}`'];
        yield 'items of a map' => [$plan('{name: a, type: map, items: [1], steps: [{name: s, prompt: p}]}'), '"items" (did you mean "from"?)'];
        yield 'run of a command' => [$plan('{name: a, type: command, run: make}'), '"run" (did you mean "command"?)'];
        yield 'run alone' => [$plan('{name: a, run: make}'), '"run" (a stage that runs a command has `type: command`'];
        yield 'maxRounds' => [$plan('{name: a, type: review-fix, reviewers: [], fixer: {prompt: p}, maxRounds: 3}'), '"maxRounds" (did you mean "max"?)'];
        yield 'type: foreach' => [$plan('{name: a, type: foreach, prompt: p}'), 'One agent per item is `type: parallel` with from:'];
        yield 'type: shell' => [$plan('{name: a, type: shell, prompt: p}'), 'A command is `type: command`'];
    }

    /** What other tools call it, and what its place reads ({@see \SugarCraft\Code\Workflows\WorkflowKeyRemedy}). */
    #[DataProvider('advised')]
    public function testAKeyOfAnotherToolIsAnsweredWithOurs(string $plan, string $says): void
    {
        $this->assertRefused($plan, $says);
    }

    private function assertRefused(string $yaml, string $needle): void
    {
        try {
            $this->registry()->fromYamlString($yaml);
            self::fail('the document must not load quietly');
        } catch (WorkflowLoadException $error) {
            self::assertStringContainsString($needle, $error->getMessage());
        }
    }

    private function registry(): WorkflowRegistry
    {
        return new WorkflowRegistry(sys_get_temp_dir() . '/wf-top-level-roster-unused');
    }
}
