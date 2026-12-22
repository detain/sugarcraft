<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * One-line glosses for every word of the YAML workflow grammar.
 *
 * They are looked up, not recited: a plan whose key is refused gets that key's
 * entry back with the refusal ({@see entriesFor()}), so a model that wrote the
 * plan from memory can correct it in one step. The description of the
 * `Workflow` tool only names the keys, because it goes out with every request
 * ({@see WorkflowToolGuide}), and the `workflow-authoring` skill teaches them.
 *
 * {@see \SugarCraft\Code\Tests\Tools\WorkflowToolDescriptionDriftTest} holds
 * this file set-equal to the loader's own rosters ({@see Workflow::STAGE_TYPES},
 * {@see WorkflowRegistry::YAML_TASK_KEYS} and the others): a key the loader
 * learns without a gloss here, or a gloss for a key the loader refuses, goes
 * red, and so does a key the skill does not name.
 *
 * Glosses describe what the loader and engine do TODAY, in literal English;
 * patterns and worked examples belong to the skill.
 */
final class WorkflowGrammarGlossary
{
    /** Top-level document keys, keyed by every {@see WorkflowRegistry::YAML_WORKFLOW_KEYS} entry (drift-pinned). */
    public const WORKFLOW_KEYS = [
        'name' => 'the plan\'s name (defaults to "plan" in the tool)',
        'description' => 'one line of intent',
        'stages' => 'the stages in the order they run (required), a list: each entry begins with `- name: …`',
        'config' => '`{timeout: seconds per stage (unset = no budget), maxConcurrent: how many agents of a stage run at once, all items of a map together (unset = min(16, CPUs-2), 0 = no cap), maxAgents: run-wide dispatch ceiling counting retries and loop rounds (default ' . Workflow::DEFAULT_MAX_AGENTS . '), maxTokens: hard run-wide token ceiling, maxCost: hard run-wide USD ceiling (both unset = none; set one only when the user names it), finalTokens: how much of that token ceiling is kept for the agents of stages with `always: true`, all together (default a fifth, ' . ClosingStages::TOKENS . ' at most; half at most when written; no effect without a ceiling), stopOnFirstFailure: true|false (default false) — a parallel stage cancels its remaining agents on the first failure and a map admits no item after its first casualty; a `minSuccess` stage is exempt}`; any other `config:` key, like any unknown top-level key, is refused at load; a dispatch (stage, item, vote, retry, loop round, include) that would start at or past a ceiling does not start: its stage fails "budget exhausted (spent X of Y tokens|USD)" and the run PAUSES, so resume with a raised ceiling continues',
        'schemas' => 'a map of name => object-rooted JSON Schema; any task\'s `outputSchema: {$ref: name}` resolves to it at load',
        'result' => 'what the run answers with, whoever started it: `{stage: verify, pointer: /confirmed}` (a value of that stage\'s JSON answer; without `pointer` the whole answer) or a text with tokens, `"{{report.output}}"`. Default: the output of the last stage. For a `uses:` stage it is that stage\'s answer, so `{{sub.output}}`, `{{sub.sha}}` and `from: {stage: sub, pointer: ...}` read it',
    ];

    /** @var array<string, string> keyed by every {@see Workflow::STAGE_TYPES} entry */
    public const STAGE_TYPES = [
        'stage' => 'the default: one task (task keys on the stage itself) or a `tasks:` list run in order, each later task seeing `{{prevResult}}`',
        'parallel' => '`parallel: true` (or `type: parallel`) with an `agents:` list, or `from:` plus a template `prompt`; every agent runs, then the stage settles',
        'pipeline' => '`type: pipeline` with a nested `stages:` list of steps run in order for one item, each step seeing `{{prevResult}}`',
        'map' => '`type: map` with `from:` and a `steps:` list: every item flows through the steps on its own with NO barrier between steps (item A can be verifying while item B is still being found), up to the stage width of item chains at once; the output is JSON `{"items":[{key, index, status, steps:{name:{status, output, data?, votes?, agents?}}}]}`, pointer-addressable; a failed step drops only its item (without `minSuccess` any dropped item fails the stage). Candy `pipeline` is a sequential chain for ONE item; `map` is the per-item streaming kind',
        'verification' => '`type: verification` with a `task:` map and a `verifier:` map that judges the task\'s output (`{{prevResult}}`); `reject` on the verifier fails the stage, `votes`/`lenses`/`quorum` turn the verifier into a panel judged by quorum, and a line starting `ESCALATE:` stops the run for a human',
        'command' => '`type: command` with a `command:` argv list `[bin, arg…]` run directly — no shell, no model; elements interpolate like prompts. The stage\'s row is its stdout: JSON stays pointer-addressable (`{{<stage>.<pointer>}}`), plain text is `{{<stage>.output}}` verbatim; stdin is empty; a non-zero exit fails the stage, and so does anything the launch permission gate does not ALLOW — the gate checks `Bash("<argv joined by spaces>")`, so scoped `Bash(git *)` rules bind the real command',
        'review-fix' => '`type: review-fix` (a stage or a map step) loops review → fix until clean: each round runs the `reviewers` in parallel, then the `judge` if given, and the ENGINE judges the round from the findings\' severities (never from a model\'s own approve flag); a clean round ends the loop without a fix, otherwise the `fixer` gets the blocking findings and the next round reviews its fix. The result is `{"verdict": clean|exhausted|stalled|budget-item|failed, "clean", "rounds", "findings", "deferred", "history"}`, pointer-addressable (`when: {step: review, pointer: /clean, equals: "true"}`)',
    ];

    /** @var array<string, string> keyed by every registry stage key, in print order */
    public const STAGE_KEYS = [
        'name' => 'unique stage name; later prompts read `{{name.output}}`',
        'type' => 'stage shape: `stage` (default), `parallel`, `pipeline`, `verification`, `map`, `command` or `review-fix`',
        'parallel' => '`true` is the flag spelling of `type: parallel`; never spell both',
        'agents' => 'parallel stage or map step only: the list of task maps (the label is spelled `type:` here, not `agent:`)',
        'tasks' => 'a list of task maps run in order inside one stage; the first failure stops the stage',
        'task' => 'verification only: the task map that does the work',
        'verifier' => 'verification only: the task map that judges it',
        'stages' => 'pipeline only: the nested list of step maps',
        'steps' => 'map only: the per-item chain, in order; each step needs a unique `name` and is a task map, `type: verification` with `task:`/`verifier:`, `type: command` with a `command:` argv list, `type: parallel` with an `agents:` list (they run at once on the item; later steps read each by name, `{{r1.approve}}`, and the row holds `data: {r1: …, r2: …}`; `minSuccess` on it counts its agents), or `type: review-fix` (a per-item review → fix loop; map/pipeline/uses steps and a `from:` on a step are refused); inside an item a step sees `{{prevResult}}` (the previous step of THIS item), `{{<step>.results}}`, `{{<step>.output}}`, `{{<step>.<pointer>}}` and `{{<step>.votes}}` of its earlier steps, and the item tokens; a step `when:` (leaves may spell `step: name`) is judged per item, and a skipped step passes `{{prevResult}}` through',
        'from' => 'parallel or map fan-out over exactly one source, one task per item from a template `prompt`: `{glob: "src/**/*.php"}` (files, `{{path}}`), `{stage: find, pointer: /findings, key: /id}` (an array in a prior stage\'s typed row; `key` dedups and names items, `key: ""` when they are plain strings; `*` stands for every entry of a list, so `/items/*/steps/look/data/findings` after a map and `/*/findings` after a parallel stage are the findings of all of them), `{context: files}` (a run-context list, also with `key`) or, map only, `{queue: plan/board.tsv, take: N, orderBy: file|est_min|priority, satisfies: [done], lockRoot: target, claim: true, cascade: skip, settle: {done: {when, note}, blocked: {note}}}` (a TSV/JSONL plan board under the environment root: its READY rows — pending, prereqs in `satisfies`, locks free — are read once at stage entry, claimed running, and each item\'s row settles done when the item completes (and `settle.done.when` holds on its steps) or blocked when it fails; `{{item.id}}` and the board\'s columns read the row); `{{item}}`, `{{item.<pointer>}}`, `{{index}}` read the item, `chunk: N` caps in-flight width, `batch: N` hands each agent a list of up to N entries as `{{item}}`, `max: N` keeps the first N and lists the dropped rest (ceiling ' . Workflow::FAN_OUT_CEILING . ' items); an empty data list completes with no agents',
        'when' => 'skip the stage unless a clause over an earlier stage\'s output holds: `{stage: s, equals|contains|matches: v}` or `{stage: s, empty: true|false}`, optionally `pointer: /leaf` to judge a schema\'d stage\'s JSON instead of its text, or `{all|any: [leaves]}` (one nesting level); a stage that never ran or a pointer that misses is unsatisfied, and a skip is not a failure. `{stage: run, pointer: /status, equals: failed}` asks how the run went, in a stage with `always: true`',
        'loop' => 'stage, parallel, verification and map stages: `{max: N, until: <when-clause>}` re-runs the stage (seeing `{{round}}` and, from round 2, `{{previous}}`) until the clause holds; hitting `max` completes with the last round. `accumulate: {pointer: /findings, key: /id}` keeps a deduped item set across rounds (`{{seen}}` keys, `{{fresh}}` last round\'s new items) and makes the stage\'s result `{"items":[…],"keys":[…],"rounds":n}` (in a map the pointer reads each item\'s typed answer); `until: {dry: N}` stops after N rounds that added nothing new; `until: {budgetBelow: N}` stops once fewer than N tokens remain under the run\'s token ceiling (without one the loop runs to `max`). For review → fix work use `type: review-fix`, which judges each round itself; `loop:` does not combine with it',
        'capture' => '`true` writes the full output to a file; later prompts get the path plus a 2 KiB preview; `perItem` also writes one file per fan-out item under `<runId>.items/`, listed in the envelope',
        'cache' => '`true` lets a resumed run carry this stage\'s recorded successful result when its declaration is unchanged',
        'uses' => 'run another saved workflow (by name) as this stage\'s body, which answers with that workflow\'s `result:` (without one: a `name: status` line per stage); depth at most ' . WorkflowEngine::MAX_USES_DEPTH . ', no cycles',
        'minSuccess' => 'parallel, map and a parallel step: `N` agents (map: items) or `"NN%"` must succeed (default all); when met the stage completes, lists its casualties and exposes them as `{{stage.failed}}`',
        'announce' => 'a template emitted on the run\'s announcement stream when the stage settles, with its own `{{name.output}}` and pointers in scope (e.g. `"{{find.items/0/id}} first of {{find.rounds}} rounds"`); truncations, `minSuccess` casualties, budget stops and the agent ceiling always announce on their own',
        'optional' => 'any stage, and a step of a map: `true` lets it fail without failing the run. The failure is recorded and announced, everything it would have answered reads as empty and the next stage (or step of the item) runs; a spent budget, the agent ceiling and a cancel still end the run',
        'always' => 'any stage: `true` runs it also when the run ends before it, because a stage failed, the run was cancelled or its budget is spent; `{{run.status}}` and `{{run.error}}` tell it how the run went, and what never ran reads as empty. The run keeps the status it ended with, and a resume runs the stage again once the missing stages are done. Not for a stage that reads a plan board',
        'with' => 'with `uses:` only: context values handed to the included workflow (may interpolate, e.g. `"{{research.output}}"`)',
        'command' => 'a `type: command` stage or map step only: the argv list `[bin, arg…]` run without a shell; a `command` key beside any other shape is refused. Beside it: `cwd`, `timeout` (seconds per attempt; the smaller of it and what the stage has left wins) and `retries` (runs a failed command again; off unless written, so only for a command that is safe to run twice)',
        'cwd' => 'a `type: command` stage or map step only: the directory to run in, inside the project root (symlinks resolved; a path that leads out or does not exist fails the stage); interpolates like the command. The permission gate then judges `cd ./<dir> && <command>`, so a scoped rule must name that line',
        'reviewers' => 'review-fix only: the list of reviewer task maps, run in parallel each round; each answers the engine\'s verdict schema `{findings: [{id?, severity: critical|major|minor|nit, file?, line?, title, detail}], summary}` unless it declares its own `outputSchema`, which must extend it; their prompts see `{{round}}`, `{{history}}` and `{{lastFix}}`',
        'judge' => 'review-fix only, optional: one task map that adjudicates the reviewers\' verdicts (`{{reviews}}`, a JSON map of reviewer name to verdict) and answers a verdict of its own, which then rules the round',
        'fixer' => 'review-fix only: the task map run when a round is not clean; `{{findings}}` is the JSON list of that round\'s blocking findings, and its typed row reads as `{{<fixer>.<pointer>}}` in later rounds',
        'max' => 'review-fix only, optional: the most reviews the loop runs (max 6 = at most 6 reviews and 5 fixes); unset, only `stall`, `budget` and the run\'s ceilings bound it',
        'stall' => 'review-fix only, optional: end the loop when the same set of blocking findings (by `id`, else severity|file|title) recurs N rounds running',
        'blocking' => 'review-fix only: the severities that make a round not clean (default `[critical, major]`); the rest are `deferred`',
        'onExhausted' => 'review-fix only: `fail` (default) fails the step when the loop ends exhausted, stalled or over budget, so a map item becomes a casualty; `complete` records the verdict and moves on',
        'budget' => 'review-fix only: `{tokens: N}`, this loop\'s own token ceiling; past it the loop ends `budget-item` (which follows `onExhausted`)',
    ];

    /** @var array<string, string> keyed by every {@see WorkflowRegistry::YAML_TASK_KEYS} entry */
    public const TASK_KEYS = [
        'agent' => 'display label only (spelled `type:` inside `agents:`; default `coder`)',
        'name' => 'result name, read as `{{name.results}}`; use underscores, a hyphenated name cannot be referenced',
        'prompt' => 'the entire instruction; stage agents do not see this conversation, so make it self-contained',
        'tools' => 'allowed tools, argument-scoped entries allowed (`Bash(git *)`); omitted = this session\'s tools, `[]` = none',
        'retries' => 're-run after a failure or timeout; only on agents that are safe to run twice',
        'outputSchema' => 'a JSON Schema (map, inline JSON string or file path) for a structured answer, read later with `{{stage.<pointer>}}`',
        'isolation' => '`worktree` runs the agent in its own git worktree, never auto-merged',
        'model' => 'run this task on a named model instead of the session\'s (a name the session cannot serve runs on the session\'s model, with one notice per run; `modelAliases` in the user config maps names)',
        'resource' => 'an exclusive host lock name held for the whole stage (one GPU, one display); in a map stage a `{{item.*}}` template resolves to real names per item, so items sharing a name serialize one at a time (a static name still blankets the stage — do not spell a dynamic name the same as a static one in the same map stage)',
        'lockWaitSeconds' => 'seconds to wait for that `resource` lock before the stage fails (default 60)',
        'timeout' => 'this task\'s own seconds (unset: the preset\'s, then the stage budget, then `subagentTimeoutSeconds`, then none); the smaller of it and the stage budget wins',
        'maxTurns' => 'this task\'s step cap (unset: the preset\'s, then `subagentMaxTurns`, then none)',
        'reject' => 'verifier only: a PCRE whose match in the verdict fails the stage',
        'rejectMinOccurrences' => 'verifier only: how many `reject` matches make a rejection (default 1)',
        'stallTimeout' => 'expire a worker that publishes no progress for N seconds',
        'restarts' => 're-dispatch budget for stalled workers, separate from `retries`',
        'input' => '`{from: [stageA, stageB], as: file-list|first|all|results}` joins prior stages into `{{input}}`',
        'votes' => 'verifier only: N independent verifier dispatches run concurrently on the stage budget (default 1); a vote rejects when its output matches `reject` or it fails/times out, an `ESCALATE:` line in any vote stops the run, and `retries` re-runs the whole panel',
        'lenses' => 'verifier only: one lens name per vote (length must equal `votes`), interpolated as `{{lens}}` into that vote\'s prompt',
        'quorum' => 'verifier only: how many votes must NOT reject for the verdict to pass, 1..votes (default the majority, floor(votes/2)+1)',
        'preset' => 'run as the named agent preset (`.candy-code/agents/<name>.md`, the roster `Task` uses): its system prompt, tools, disallowed tools, model, effort, isolation, step cap, timeout and permission mode; this task\'s own keys win; an unknown preset refuses the run before anything is dispatched',
        'effort' => '`low` | `medium` | `high` | `xhigh` | `max`: the reasoning effort the agent asks for (`low` for mechanical stages, high tiers only for the hardest judges); usually leave it unset',
    ];

    /**
     * How each {@see Workflow::STAGE_TYPES} entry is SPELLED, for the
     * description of the `Workflow` tool; drift-pinned set-equal to the roster.
     *
     * @var array<string, string>
     */
    public const STAGE_SHAPES = [
        'stage' => 'a plain task (`prompt`, `tools`, … on the stage) or a `tasks:` list run in order',
        'parallel' => '`parallel: true` with `agents:` or a `from:` fan-out (`{glob}`, `{stage, pointer}` or `{context}`)',
        'pipeline' => '`type: pipeline` with nested `stages:`',
        'map' => '`type: map` with `from:` (also `{queue}`, a plan board) and a per-item `steps:` chain',
        'verification' => '`type: verification` with `task:` + `verifier:`',
        'command' => '`type: command` with a `command:` argv list run directly',
        'review-fix' => '`type: review-fix` with `reviewers:`, an optional `judge:` and a `fixer:`',
    ];

    /**
     * Stage keys that SPELL a shape (or name it) rather than modify one; the
     * description of the `Workflow` tool lists every other one by name.
     */
    public const SHAPE_STAGE_KEYS = ['name', 'type', 'parallel', 'agents', 'tasks', 'task', 'verifier', 'stages', 'steps', 'from', 'uses', 'with', 'command', 'reviewers', 'judge', 'fixer'];

    /** @var array<string, string> interpolation form => what it resolves to */
    public const INTERPOLATION = [
        '{{key}}' => 'a `context` value (arrays and objects render as compact JSON)',
        '{{stage.output}}' => 'a prior stage\'s output (parallel: agent outputs joined by newlines)',
        '{{stage.capture}}' => 'the path of a file with a prior stage\'s whole output, for a `command:` or an agent that reads files; needs no `capture: true`',
        '{{run.id}}' => 'the run\'s ID; `{{run.name}}` is the workflow\'s name, `{{run.dir}}` a directory of the run\'s own where its captures are',
        '{{run.status}}' => 'in a stage with `always: true`: how the run went, `completed`, `failed`, `cancelled` or `paused` (`running` while ordinary stages follow, so write it last); `{{run.error}}` says why',
        '{{name.results}}' => 'one agent\'s output by result name (unnamed: `<stage>`, `<stage>_<n>` in parallel, `<stage>_verifier`)',
        '{{stage.<pointer>}}' => 'an RFC 6901 leaf of a schema\'d stage\'s JSON (`{{find.items/0/id}}`; dots do not nest)',
        '{{prevResult}}' => 'the previous task/step output in a `tasks:` list, pipeline or map item, or the task\'s output inside a verifier',
        '{{input}}' => 'the `input:` join',
        '{{path}}' => 'the current file in a `from: {glob}` fan-out',
        '{{item}}' => 'the current `from:` fan-out or map item (a string verbatim, anything else as JSON); `{{item.<pointer>}}` reads a leaf of it',
        '{{index}}' => 'the 0-based position of the current `from:` fan-out item',
        '{{round}}' => 'the 1-based round inside a `loop:` or a review-fix loop',
        '{{previous}}' => 'the prior round\'s stage output inside a `loop:` (left verbatim in round 1)',
        '{{seen}}' => 'inside a `loop:` with `accumulate`: the JSON list of every dedup key collected so far',
        '{{fresh}}' => 'inside a `loop:` with `accumulate`: the JSON list of the items the previous round added',
        '{{stage.failed}}' => 'the JSON list of a `minSuccess` stage\'s casualties: failed agent names (map: item keys, else `<stage>_<n>`)',
        '{{lens}}' => 'inside a verifier vote: that vote\'s entry of `lenses` (verbatim when the verifier declares no lenses)',
        '{{budget.remaining}}' => 'tokens left under the run\'s token ceiling (`config.maxTokens` or the run\'s budget); verbatim when the run has none',
        '{{stage.votes}}' => 'a verifier panel\'s votes as JSON, `[{lens, rejected, output|data}]` (`data` when the verifier has an outputSchema)',
        '{{findings}}' => 'inside a review-fix fixer: the JSON list of this round\'s blocking findings',
        '{{reviews}}' => 'inside a review-fix judge: the JSON map of reviewer name to its verdict this round',
        '{{history}}' => 'inside a review-fix loop: one compact JSON row per earlier round, `{round, counts, findingIds, fixStatus}`',
        '{{lastFix}}' => 'inside a review-fix loop: the previous round\'s fixer output (empty in round 1)',
    ];

    /** Entries one refusal carries at most: past that the plan needs the skill, not a list. */
    private const ENTRIES = 3;

    /**
     * The entries of the keys $message names, in its order: `"steps"`,
     * `steps:` and `type: map` all name one. A key every plan is full of
     * says nothing about the mistake and is left out.
     *
     * @return list<string>
     */
    public static function entriesFor(string $message): array
    {
        // The list of what is supported names every key there is.
        $message = (string) preg_replace('/supported keys: [\w, ]+/', '', $message);
        preg_match_all('/\btype: (?<type>[a-z-]+)|"(?<quoted>[A-Za-z]+)"|\b(?<bare>[A-Za-z]+):(?=\s|$)|\b(?<when>when) (?=leaf|node|needs|nests|carries|")/', $message, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        // `stages:` is a key of the document and one of a pipeline.
        $ofAStage = preg_match('/\bstage [\'#]/', $message) === 1;
        $entries = [];
        foreach ($found as $match) {
            if (isset(self::STAGE_TYPES[$match['type'] ?? ''])) {
                $entries["type: {$match['type']}"] = "- `type: {$match['type']}`: " . self::STAGE_TYPES[$match['type']];
                continue;
            }
            $key = $match['quoted'] ?? $match['bare'] ?? $match['when'] ?? '';
            $key = \in_array($key, WorkflowRegistry::YAML_CONFIG_KEYS, true) && !isset(self::TASK_KEYS[$key]) ? 'config' : $key;
            $gloss = ($ofAStage ? null : self::WORKFLOW_KEYS[$key] ?? null) ?? self::STAGE_KEYS[$key] ?? self::TASK_KEYS[$key] ?? self::WORKFLOW_KEYS[$key] ?? null;
            if ($gloss !== null && !\in_array($key, ['name', 'type', 'description'], true)) {
                $entries[$key] = "- `{$key}`: {$gloss}";
            }
        }

        return \array_slice(array_values($entries), 0, self::ENTRIES);
    }
}
