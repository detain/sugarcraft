<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What a model is told about writing a workflow outside of the
 * `workflow-authoring` skill: the description of the `Workflow` tool, and what
 * is added to the answer when a plan could not be used.
 *
 * The description goes out with every request, whether or not a workflow is
 * written, so it holds what is needed to decide and to avoid the costly
 * mistakes, and names the rest. The skill explains every key. Whoever did not
 * load it still gets the entry of a key together with the refusal of that key.
 */
final class WorkflowToolGuide
{
    public const SKILL = 'workflow-authoring';

    /**
     * The rules a plan can break without any check noticing before the money is
     * spent. The skill, docs/WORKFLOWS.md and the help of `/workflow` carry the
     * same sentences; AuthoringSkillTest compares them.
     */
    public const RULES = [
        'command' => 'A stage with one right command and nothing to judge is `type: command`. An agent told to run exactly that can skip it, reword it, or report its failure as a success.',
        'first' => 'What must be true before the work starts (rows claimed, a directory made, a branch fetched) is the first stage, never a step to remember before the launch. Booking the results is a stage too, and cleaning up is one with `always: true`, but not what a resume still needs, such as claimed rows.',
        'exit' => 'A command is judged by its exit status alone: a script that did nothing must exit non-zero, or the run counts it as done.',
        'tools' => 'List every command a prompt needs and compare the list with `tools:`. An agent with `Read` and a pattern such as `Bash(git fetch *)` may also run what only reads files of the project (`ls`, `head`, `git grep`). Every other command needs its own pattern, or it is refused while the agent works.',
        'width' => 'Set `maxConcurrent` to the number of items that can really run together. Items that wait for the same lock, or for each other, leave the other lanes idle.',
    ];

    /** A whole plan, short enough to be read each time. It passes the lint with a list of `files` in the context. */
    public const EXAMPLE = <<<'YAML'
        name: review-files
        schemas:
          review:
            type: object
            properties: {clean: {type: boolean}, findings: {type: array, items: {type: string}}}
            required: [clean, findings]
        stages:
          - name: head
            type: command
            command: [git, rev-parse, HEAD]
          - name: files
            type: map
            from: {context: files, key: ""}
            minSuccess: 80%
            steps:
              - name: review
                prompt: "Review {{item}} at commit {{head.output}} for bugs. Report only what you can show, with file:line."
                tools: [Read, Grep, Glob]
                outputSchema: {$ref: review}
              - name: refute
                when: {step: review, pointer: /clean, equals: "false"}
                prompt: "Try to refute each of these findings about {{item}} in the code. List those that hold: {{review.findings}}"
                tools: [Read, Grep, "Bash(git log *)"]
          - name: report
            always: true
            prompt: "The run is {{run.status}}. Sum up what was found, worst first: {{files.output}}"
            tools: []
        result: {stage: report}
        YAML;

    /** The plan the help of `/workflow` shows: the smallest one that has a command and an agent in it. */
    public const SMALL_EXAMPLE = <<<'YAML'
        name: review-diff
        description: "Review the uncommitted changes."
        stages:
          - name: diff
            type: command
            command: [git, diff, HEAD]
          - name: review
            prompt: "Review this change for bugs. Name each as file:line: {{diff.output}}"
            tools: [Read, Grep, Glob]
        YAML;

    /** YAML itself refuses a plan mostly for a text that should have been quoted. */
    private const QUOTING = 'A text needs quotes when it has `: ` or ` #` in it or begins with one of `[ { * & ! % @` or a backtick: `description: "Audit: every step"`. A long text is easiest as a block: `prompt: |`, and the text indented on the lines below.';

    private function __construct() {}

    /**
     * @param int $preview bytes of a stage's output its row carries when a file holds all of it
     */
    public static function description(int $preview): string
    {
        $shapes = [];
        foreach (Workflow::STAGE_TYPES as $type) {
            $shapes[] = "- {$type}: " . WorkflowGrammarGlossary::STAGE_SHAPES[$type];
        }
        $rules = array_map(static fn (string $rule): string => "- {$rule}", array_values(self::RULES));

        return 'Run a plan of sub-agents and commands, written as YAML, and get back what every stage said. '
            . 'Before you write a plan with a map, a loop or more than one stage, load the `' . self::SKILL . '` skill: it explains every key and has patterns to copy and a checklist. '
            . "Send a new plan with `dryRun: true` first: nothing runs, and you get every mistake the check can find, most with the line to write instead.\n\n"
            . 'Use it for work in ordered phases (survey, change, review) or in independent pieces that can run side by side. '
            . "For one delegated job use Task; what takes a few tool calls do yourself.\n\n"
            . "What goes wrong most often:\n" . implode("\n", $rules) . "\n\n"
            . "Stages run in order, and the run ends at the first that fails, except for stages with `optional: true` and `always: true`. The shapes of a stage:\n"
            . implode("\n", $shapes) . "\n"
            . "- another workflow: `uses: <saved name>` with `with: {key: value}`, the only context it sees\n"
            . 'Other keys of a stage: ' . self::names(array_diff(WorkflowRegistry::YAML_STAGE_KEYS, WorkflowGrammarGlossary::SHAPE_STAGE_KEYS)) . '. '
            . 'Keys of a task: ' . self::names(WorkflowRegistry::YAML_TASK_KEYS) . ". A key nobody reads is refused.\n\n"
            . "Example, with `context: {\"files\": [\"src/A.php\", \"src/B.php\"]}`:\n```yaml\n" . self::EXAMPLE . "\n```\n\n"
            . 'An agent knows nothing but its prompt: not this conversation, not the other stages unless a `{{token}}` brings them in. '
            . 'It works under this session\'s permissions with the tools in `tools:` (left out: all of this session\'s, `[]`: none), and never with Task or Workflow. '
            . "A command cannot ask for permission: the session has to allow it already, and the check names the rule that is missing.\n\n"
            . 'The answer is a headline and a JSON block `{status, optionalFailed, runId, carried, budget, announcements, result, stages: [{name, status, error, attempts, tokens, cost, output, capture, …}]}`. '
            . "`output` is cut in the middle past {$preview} bytes; `capture` is the file with all of it. "
            . 'A run mostly goes to the background: the call returns at once and the answer arrives later as a message. '
            . "To go on after a failure, or to change the plan, call again with the corrected plan and `resumeFrom: <runId>`: finished stages that did not change cost nothing.\n\n"
            . 'A run has no token or cost ceiling by default. Set `budget`, `config.maxTokens` or `config.maxCost` only when the user names one ("+500k", "at most $5").';
    }

    /**
     * What to add to the refusal $message of a plan that did not load: the
     * entries of the keys it names, and where the rest is explained.
     */
    public static function afterRefusal(string $message): string
    {
        if (str_contains($message, 'is not valid YAML')) {
            return "\n\n" . self::QUOTING . ' ' . self::nextStep();
        }
        $entries = WorkflowGrammarGlossary::entriesFor($message);

        return ($entries === [] ? '' : "\n\nWhat these keys take:\n" . implode("\n", $entries))
            . "\n\n" . self::nextStep();
    }

    /** What to do with a plan that was refused. */
    public static function nextStep(): string
    {
        return 'Correct the plan and send all of it again, with `dryRun: true` to see every other mistake before anything runs. The `' . self::SKILL . '` skill explains every key, with plans to copy.';
    }

    /** @param array<array-key, string> $keys */
    private static function names(array $keys): string
    {
        return '`' . implode('`, `', $keys) . '`';
    }
}
