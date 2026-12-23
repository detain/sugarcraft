---
name: workflow-authoring
description: "Reference for writing a workflow plan (YAML for the Workflow tool or a saved workflow file): the rules that keep a run from being wasted, stage shapes, keys, interpolation, fan-out, verifier panels, resume, and plans to copy. Load it before you write a plan with a map, a loop or more than one stage; loading it does not justify running one."
user-invocable: true
disable-model-invocation: false
paths:
  - "*workflows/*.yaml"
  - "*workflows/*.yml"
---

# Workflow authoring

A workflow spreads work across many sub-agents. Use one to be **comprehensive** (split the work
and cover it in parallel), to be **confident** (get independent, adversarial checks before you
commit to an answer), or to work at a **scale** one context can't hold (migrations, audits, broad
sweeps). The plan is where you write that structure down: what fans out, what verifies, and what
synthesizes.

## 1. Should this be a workflow at all?

| Situation | Use |
|---|---|
| A few tool calls, or a lookup whose target you know | Do it yourself |
| One self-contained delegated job | `Task` |
| Ordered phases (survey → change → review), independent pieces to fan out, or claims that need independent verification | `Workflow` |
| A repeatable procedure the user will re-run | Save it as `.candy-code/workflows/<name>.yaml` and use `/workflow run` |

`Workflow` is a write-class tool: it asks under `default` and is denied under `plan` and
`dont-ask`. A workflow spends many agents' worth of tokens, so match its size to the request:

- "find any bugs" → a few finders and a single verifier.
- "thoroughly audit" or "be comprehensive" → a larger finder pool, a 3–5 vote panel, a synthesis.

**Hybrid is usually right.** Scout inline first (Glob the files, Grep the call sites, read the
diff) so the work list is real, then hand the list to a workflow. For big jobs chain several
single-purpose workflows across turns, and read each result before choosing the next:

| Workflow | Shape |
|---|---|
| **Understand** | Parallel readers over subsystems → a structured map |
| **Design** | A judge panel over N approaches → a scored synthesis |
| **Review** | Find (loop until dry) → per-finding panel verify → report |
| **Research** | Multi-modal sweep → completeness critic → second round |
| **Migrate** | Scout sites → transform each in a worktree → verify → report |

Worked versions of these ship in candy-code's `examples/workflows/`
(`review-changes`, `judge-panel`, `research`, `migrate`, `fix-wave`, `review-loop`, `drive-board`).

### Choose the type of every stage first

Most workflows that waste a run break one of these five rules. No check can find all of it for
you, so go through them for each stage before you write its prompt:

1. A stage with one right command and nothing to judge is `type: command`. An agent told to run
   exactly that can skip it, reword it, or report its failure as a success.
2. What must be true before the work starts (rows claimed, a directory made, a branch fetched) is
   the first stage, never a step to remember before the launch. Booking the results is a stage
   too, and cleaning up is one with `always: true`, but not what a resume still needs, such as
   claimed rows.
3. A command is judged by its exit status alone: a script that did nothing must exit non-zero, or
   the run counts it as done.
4. List every command a prompt needs and compare the list with `tools:`. An agent with `Read` and
   a pattern such as `Bash(git fetch *)` may also run what only reads files of the project (`ls`,
   `head`, `git grep`). Every other command needs its own pattern, or it is refused while the
   agent works.
5. Set `maxConcurrent` to the number of items that can really run together. Items that wait for
   the same lock, or for each other, leave the other lanes idle.

How to keep them:

- **Rule 1.** The words of a command can come from the run: `{{drive.capture}}` is the path of a
  file with everything the stage `drive` said, `{{claim.rows}}` a member of a JSON answer,
  `{{run.id}}` the run. So "find the path in the text above and run the script with it" needs no
  agent. A command cannot ask for permission: when the session does not allow it already, the
  check names the rule to add (`Bash(php tools/board.php *)`), and the user has to add it.
- **Rule 2.** Let the claiming command print its rows as JSON and fan out over them:
  `from: {stage: claim, pointer: /rows, key: /id}`. Then nobody has to hand the run a list that was
  made elsewhere, and no agent starts on a row the run does not own. "The rows of run X are
  already claimed" in a description is a run that is lost as soon as somebody forgets it. When the
  claim has to stay outside, make the first stage a command that fails unless it was done.
  Give rows back in an ordinary last stage. With `always: true` it would run after a failure too, and
  the resume, which does not claim again, would work on rows it no longer owns.
- **Rule 3.** Read the script before you use it. `book` must fail when it booked no row, `claim`
  when it claimed none; when the script is the user's and does not do so, say it to them.
- **Rule 4.** An agent that is to write workflows itself needs `Skill` beside `Workflow` in its
  `tools:`, or it cannot load this page. To audit a git repository, `tools: [Read, Grep, Glob, "Bash(git fetch *)"]` is enough:
  the fetch has its pattern, and `git log`, `git show x:a.php | head -50`, `git ls-tree` or
  `sed -n 1,20p a.php` only read. Without the pattern the agent has no shell at all, and without
  `Read` it has the patterns and nothing else. This holds in every permission mode but `dont-ask`,
  where the session needs a rule for each command as well, and not at all when the user switched off
  `permissions.autoAllowReadOnly`. In a pipe each command is judged by itself. A test
  runner, a script, `git worktree` and files outside the project need patterns. When three calls or
  more of a stage were refused, the run says so at its end, with the patterns to add.
- **Rule 5.** Count what is ready before the launch. With 40 rows and one lock per package, five
  packages are five lanes, whatever `maxConcurrent` says; split the locks or start a smaller wave.

## 2. The ways to run a plan

**Workflow tool.** You pass the YAML inline:

```json
{"plan": "<yaml>", "context": {"files": ["src/A.php", "src/B.php"], "spec": "docs/brief.md"},
 "dryRun": false, "resumeFrom": "plan-1a2b3c4d-1"}
```

- `context` values may be any JSON: strings, numbers, booleans, **arrays and objects**. Pass a
  real list, never a CSV string or stringified JSON — a list feeds `from: {context: key}`, and a
  `{{key}}` holding an array or object renders as compact JSON. Keys must not start with `@`.
- **The plan is linted before anything runs.** Lint errors refuse the call with nothing
  dispatched; warnings ride the result. `dryRun: true` lints and returns the expanded stage
  table without dispatching — use it whenever a plan has more than a few stages or a big fan-out.
- `workflow: "<name or path>"` runs a saved file instead of `plan`, so its text is not sent again;
  `contextFile: "<path>"` reads the context from a JSON or YAML file of the project (keys given in
  `context` win). Both are the way to go for a long plan or a long list.
- A run goes to the background when none of its agents could have to ask the user something: the
  call returns at once with the `runId`, and the answer arrives later as a message, so do not wait or
  poll. `background: false` keeps it in this turn. The answer to the launch lists what the check
  warns of. Read it: that is the last moment at which a mistake costs nothing.
- `budget` is an optional token ceiling for this call. A run has none by default: pass one only when
  the user names it ("+500k"). The tighter of it and `config.maxTokens` wins, and a dispatch at or
  past it pauses the run (resume with a larger `budget`).
- The result is a headline, any lint warnings, one line per failed stage, then a JSON block
  `{status, optionalFailed, runId, carried, budget, announcements, result?, resultFile?, stages:[{name, status, error, attempts, tokens, cost, carried?, data?|output?, capture?, dispatch?}]}`.
  - `result` is what the plan's `result:` names; a long one is cut and `resultFile` holds all of it.
  - `output` is what the stage said, cut in the middle past 2 KiB, and `capture` is the file with
    all of it: every stage gets one after the run. Read the file before you conclude anything from
    a cut output. Later stages are not affected: they read the whole text unless the stage itself
    declares `capture: true`.
  - `data` stands in place of `output`, whole, only when that file could not be written and every
    task of the stage has an `outputSchema`.
  - `dispatch` (parallel stages) says which agents forked and which ran inline, and why.
  - `announcements` holds your `announce:` lines plus every truncation, `minSuccess` casualty,
    budget stop and agent-ceiling stop; they also stream live while the run works.
- Every run returns a `runId` (`plan-<sha8>-<n>`). `resumeFrom: <runId>` resumes it with the
  (possibly edited) plan: the longest prefix of stages that settled and whose declaration is
  unchanged is **carried** at zero cost; the first changed, failed or unsettled stage and every
  stage after it run live. Omit `context` to reuse the run's own; one that changes a key a
  finished stage read is refused with the keys and stages named, unless you add `restart: true`.
  `resumeFrom` alone runs the stored plan again, or, when the run is of a saved workflow, that
  workflow's file as it is now; `dryRun: true` beside it says what would be carried. To iterate, edit the plan (the launch message names a `plan.yaml` to copy) and resume
  from the same `runId`. `/workflow status|resume <runId>` reach the same record.
- A run of a saved workflow always goes on with the workflow's file as it is now, so edit that
  file first if the run failed on it, then pass the ID as `resumeFrom` alone. `/workflow run`
  gives a run to the background under a `plan-…` ID; one from a shell or with `--wait` has an ID
  like `deploy-1a2b3c4d` and goes on in this turn only.

**Saved files.**

- Project tier `.candy-code/workflows/*.yaml` (YAML only; it shadows the user tier). User tier
  `~/.candy-code/workflows/*.yaml|*.php`. A saved file needs `name:`; keep it equal to the file stem.
- `/workflow run <name> key=val key2="two words" files:='["a.php","b.php"]'` (lints first,
  refuses on errors),
  `/workflow lint <name|file>`, `/workflow pause|resume|status <runId|name>`, `/workflow list`.
- Headless: `candy-code workflow run <name> --param k=v --param 'files:=["a.php"]' --format json`, then
  `candy-code workflow status|resume <runId|name>`. Exit codes: 0 completed · 1 failed or refused (lint
  errors included) · 2 usage · 3 escalated, or paused by a signal.
- On both command lines `key=value` is a **string** and `key:=<json>` is a typed value (a list,
  object, number, boolean or null). A plan that fans out over a list (`from: {context: files}`)
  needs `files:='["src/A.php","src/B.php"]'` (single-quote the JSON so its own quotes survive);
  a plain `files=…` is a string and the stage fails with "… which is a string, not an array".
  Malformed JSON is refused naming the key, before anything runs. `files:=@docs/files.json`
  reads the JSON from a file inside the project.
- `/workflow run` of a YAML workflow goes to the background daemon and answers with its run ID;
  `--wait` keeps it in the turn.

## 3. Plan skeleton

```yaml
name: review-changes          # optional in the tool (defaults to "plan"); required in saved files
description: >                # optional
  Find bugs in the diff, verify each adversarially, summarise.
config:                       # optional
  maxConcurrent: 8            # width; unset = min(16, CPUs-2); 0 = no cap (lint warns)
  timeout: 1800               # seconds PER STAGE (default: none), shared by that stage's agents
  maxAgents: 300              # run-wide dispatch ceiling (default 1000); retries, rounds, votes count
                              # maxTokens / maxCost: hard token / USD ceilings, none by default; only when
                              # the user names one. A dispatch at or past one PAUSES the run
                              # finalTokens: part of such a ceiling kept for `always:` stages (default a fifth, 100,000 at most)
  stopOnFirstFailure: false   # true: a parallel/map stage stops at its first casualty (minSuccess stages exempt)
schemas:                      # optional; named JSON Schemas, used as outputSchema: {$ref: findings}
  findings:
    type: object
    properties:
      findings:
        type: array
        items:
          type: object
          properties: {id: {type: string}, file: {type: string}, line: {type: integer}, claim: {type: string}, scenario: {type: string}}
          required: [id, file, line, claim, scenario]
    required: [findings]
  verdict:
    type: object
    properties: {holds: {type: boolean}, evidence: {type: string}}
    required: [holds, evidence]
stages:                       # a LIST; names unique, [a-zA-Z_][a-zA-Z0-9_]* to be referenceable
  - name: find
    prompt: "List bugs in {{scope}}."
    tools: [Read, Grep]
    outputSchema: {$ref: findings}
```

- A schema needs `type: object` at its root, `required` must be a subset of `properties`, and
  `{$ref: name}` must be the only key in that `outputSchema`. An unknown `$ref` is a load error.
- Give each finding a stable `id` (e.g. `<file>:<line>:<slug>`), so `key: /id` really merges
  duplicates.
- **The loader refuses, never coerces.** An unknown key (top-level, `config:`, stage or task), a
  wrong type, a duplicate name, a broken regex or a misplaced key fails the load naming
  every offending key, what it probably meant and the supported keys, and nothing is spent. A typo such as `config: {maxToken: …}`
  is a load error, not a silent "no ceiling". The top level takes only `name`, `description`,
  `config`, `schemas`, `stages`, `result`; `config:` only `timeout`, `maxConcurrent`, `maxAgents`,
  `maxTokens`, `maxCost`, `finalTokens`, `stopOnFirstFailure` (a real boolean: `'yes'` or `1` is refused).

## 4. Stage shapes

| Shape | Spelling | Runs |
|---|---|---|
| plain | task keys on the stage | one task |
| task list | `tasks: [ {...}, {...} ]` | tasks **in order**; each later task sees `{{prevResult}}`; the first failure stops the stage |
| parallel (static) | `parallel: true` + `agents: [ {type, name, prompt, …} ]` | concurrently; **barrier** at the end |
| parallel (fan-out) | `parallel: true` + `from:` + a stage-level template `prompt` | one agent per item, concurrently; barrier |
| **map** | `type: map` + `from:` + `steps: [...]` | each item flows through `steps` **independently, with no barrier** |
| pipeline | `type: pipeline` + `stages: [...]` | sequential steps for **one** item (not the per-item kind; that is `map`) |
| verification | `type: verification` + `task:` + `verifier:` | the task, then a verifier (or a vote panel) judges it |
| command | `type: command` + `command: [bin, arg…]` | one argv list run directly — no shell, no model, no booking; optional `timeout:`, `cwd:`, `retries:` |
| **review-fix** | `type: review-fix` + `reviewers: [...]` + `fixer: {...}` (+ `judge:`) | review, then fix only if unclean, until a round raises nothing blocking (§8) |
| include | `uses: <workflow>` + `with: {k: "{{x.output}}"}` | another saved workflow as this stage's body (depth ≤ 3, no cycles) |

- `uses:` loads `<project>/.candy-code/workflows/<name>.yaml`, then `~/.candy-code/workflows/<name>.yaml`
  or `<name>.php` (the user tier also runs PHP workflows; the project tier is YAML only);
  a name in neither is a lint error. The included run sees **only** its `with:` values, not this
  plan's context. A value may be a list or a map, and one that is a single token hands on what it
  names (`rows: "{{find.items}}"` is the list itself). What comes back is the
  `result:` that workflow declares at its top level (`result: {stage: verify, pointer: /confirmed}` or
  a text): `{{sub.output}}`, `{{sub.sha}}`, `from: {stage: sub, pointer: ""}`. Without one only
  `name: status` lines come back.
- `dryRun` resolves presets: the table's Agents/Tools/Model columns show what each step will
  really run as, and a model the provider cannot serve shows as `asked → session model` with a
  warning (the run goes ahead on the session's model; map the name under `modelAliases`).
- In a parallel `agents:` entry the label is spelled `type:`; `agent:` there is refused.
- A **map step** is a task map (task keys plus `when:`), `type: verification` with
  `task:`/`verifier:`, `type: command` with a `command:` list run per item, `type: review-fix`
  (one loop per item, each converging at its own round), or `type: parallel` with `agents:`: several
  agents on one item at once. The next step waits for all of them and reads each by its name
  (`{{r1.results}}`, `{{r1.ok}}`, `when: {step: r1, …}`); `minSuccess:` lets some fail. Map,
  pipeline and `uses:` steps are refused, as are `loop`, `capture`, `from` and the like on a step.
  Every step, and every agent of a parallel one, needs a unique `name`.
- A command's `cwd:` is a directory inside the project root (`cwd: "libs/{{item.id}}"`); the
  permission gate then judges `cd ./libs/<id> && <command>`. A failed command runs again only if
  you write `retries:`. Write it for a clone, a download or a test run; never for a push, a
  commit, a message or anything else that must not happen twice.
- The first failing step **drops that item**; the other items carry on. A skipped step
  (`when:`) passes `{{prevResult}}` through unchanged.
- A map's output (and its typed row) is one JSON document:
  `{"items":[{"key", "index", "status", "steps":{"<step>":{"status", "output", "data"?, "votes"?, "error"?}}, "error"?}], "matched"?, "dropped"?}`.

### Use `map` by default. Use a barrier only when you need it.

A barrier (a `parallel` stage feeding the next stage) is justified only when the next stage needs
**cross-item context from all items**: dedup or merge across the whole set before expensive
work, an early exit when the total is zero, or a prompt that compares against the other items
(judges scoring all designs). "I need to reshape first" and "the stages are conceptually
separate" are not reasons: do that per item inside `map` steps or with a step `when:`.

With barriers, wall-clock is the sum of each stage's slowest agent; with `map` it is the slowest
single item's chain. Width counts **item chains**, and a vote panel inside a step runs its votes
together, so agents in flight can reach width × votes.

## 5. Task keys

These go on a plain stage, a `tasks:` entry, an `agents:` entry, a map or pipeline step, or a
verification `task:`/`verifier:`.

| Key | Meaning |
|---|---|
| `name` | Result name, read as `{{name.results}}`. Use underscores: a hyphenated name is recorded but can't be referenced |
| `agent` (`type` in `agents:`) | Display **label only** (default `coder`); it loads nothing |
| `preset` | Run as an agent preset from the session's roster (built-ins `coder`, `reviewer`, `debugger`, `architect`, `tester`, `devops`, plus `.candy-code/agents/*.md`): its system prompt, tools, `disallowedTools`, model, effort, isolation and `maxTurns`. The task's own keys win (its `tools` whenever written, so `tools: []` runs the preset with none). The preset's permission mode applies only if **stricter** than the session's. Preset `skills` are not carried. An unknown name is a lint error, so the run is refused before anything is dispatched |
| `prompt` | The **entire** instruction; must be self-contained (§9) |
| `tools` | Allowed tools, argument-scoping allowed: `[Read, Grep, "Bash(git diff *)", "Bash(vendor/bin/phpunit *)"]` (`"Bash(git *)"` also allows a commit). **Omitted means the session's tools; `[]` means no tools at all** (a schema'd agent still answers through StructuredOutput; any other call is refused). An explicit `[]` also overrides a preset's tools. Give read-only stages an explicit narrow list such as `[Read]`, and a pure judge that reads only its prompt `[]`. `Task` and `Workflow` are always withheld |
| `outputSchema` | A JSON Schema (inline map, a `{…}` string, a file path, or `{$ref: name}`). **Enforced**: the agent must end with a `StructuredOutput` call whose arguments validate; a mismatch is sent back for correction; ending without it gets one re-prompt, then the agent fails. Enforced keywords: `type`, `properties`, `required`, `additionalProperties`, `items`, `enum`, `oneOf`, `$ref` into `$defs`, `maxItems`, `maxLength`, `minimum`, `maximum` (not `minItems`, `minLength`, `pattern`, `const`, `anyOf`, `allOf`, `format`). The output is the validated compact JSON, and the stage records a typed row |
| `model` | Run this task on a named model. One the session cannot serve runs on the session's model, with a notice. Usually leave it unset |
| `effort` | `low` · `medium` · `high` · `xhigh` · `max`. `low` for mechanical stages (collect, format, summarise); high tiers only for the hardest judges. Usually leave it unset |
| `isolation` | `worktree`: its own fresh git worktree and branch (under `.candy-code/worktrees/`). Kept if dirty, **never auto-merged**; fails if the directory isn't a checkout. Every isolated task gets a NEW tree; no later step can enter an earlier one, so the agent that edits the tree must also run its checks there |
| `timeout` | This task's own seconds; the smaller of it and the stage budget wins |
| `maxTurns` | This task's step cap. Unset: the preset's, then the user's setting, then none |
| `retries` | Re-run after `failed`/`timed_out`. **Only on agents that are safe to run twice** (readers, judges), never on one that edits files outside a worktree of its own; the lint does not check this |
| `stallTimeout` / `restarts` | Expire a worker silent for N s; `restarts` is its own re-dispatch budget, separate from `retries` |
| `resource` / `lockWaitSeconds` | Exclusive host lock (GPU, display, benchmark) held for the whole stage; contention waits (default 60 s), then fails loudly |
| `input` | `{from: [stageA, stageB], as: file-list\|first\|all\|results}` joins prior stages into `{{input}}` (§9) |
| `reject` / `rejectMinOccurrences` | **Verifier only.** A PCRE marking the verifier's output as a rejection |
| `votes` / `lenses` / `quorum` | **Verifier only.** §7 |

`when:` is also legal on a map step (§8).

## 6. Stage keys

| Key | Meaning |
|---|---|
| `name` | Unique; `{{name.output}}` |
| `parallel` / `type` | Shape (§4). Don't spell both |
| `from` | Fan-out source for `parallel` or `map`, exactly one of: `glob: "src/**/*.php"` (relative to the project root; `{{path}}`); `stage: find` + `pointer: /items` (an array in a prior stage's typed row) + optional `key: /id` (dedup, and names each item `<stage>_<key>`); `context: files` (a run-context list; with `key: ""` for a list of plain strings, or its items have no name in the map's answer and `{{stage.failed}}` says only `<stage>_2`); `queue: plan/board.tsv` (**map only**: a plan board's ready rows, claimed at stage entry and settled done/blocked per item, §11). Plus `chunk: N` (width ceiling), `batch: N` (each agent gets a list of up to N entries as `{{item}}`; not with `queue`) and `max: N` (keep the first N, **record** the dropped rest). Over 4096 items is refused. An empty data list or ready set completes with no agents; an empty glob fails |
| `steps` | `map` only: the per-item chain |
| `minSuccess` | `parallel`/`map` only: `N` or `"NN%"` of agents (map: items) must succeed; default all. A percentage rounds **up** (80% of 4 is 4). Never 0. When met the stage completes and lists its casualties as `{{stage.failed}}` |
| `when` | Skip the stage unless the clause holds (§8) |
| `loop` | Re-run until a clause holds (§8) |
| `capture` | `true` writes the full output to a file; downstream prompts get the path plus a 2 KiB preview (typed rows and pointers are unaffected). Use it on any stage whose output is large or feeds several prompts |
| `cache` | On a saved run's resume, carry a successful recorded row whose declaration hash is unchanged |
| `announce` | A template emitted when the stage settles, e.g. `"{{find.rounds}} rounds"`. Truncations, `minSuccess` casualties, budget stops and the agent ceiling always announce on their own |
| `uses` / `with` | Include another workflow |
| `optional` | `true`: the run goes on when the stage (or this map step) fails. It stays `failed` in the report, which says `completed, 1 optional stage failed`; what it would have said reads as empty |
| `always` | `true`: also runs when the run ended before it: a failed stage, a cancel (five minutes for all such stages together) or a spent ceiling. Not when a background run is stopped (that pauses it) or Esc Esc kills the turn of a `background: false` call: then at the resume. `{{run.status}}` and `{{run.error}}` say how. Put it last; a resume runs it again, so it must be safe to repeat, and must not undo what an earlier stage did (claimed rows), which the resume does not do again |

`from: {stage: X}` reads the typed row stored under `X`'s **stage name**, which exists for a
single-task schema'd stage, a command that prints a JSON object or list (`/rows`), an `accumulate`
loop (`/items`), a map (`/items`) and a `uses:` stage whose workflow has a `result:`. A parallel stage
stands for the list of its agents' answers (`/*/findings`). In a `from:` or `result:` pointer a
segment `*` stands for every entry, and the lists it finds are joined:
`from: {stage: each, pointer: /items/*/steps/look/data/*/findings}`.

## 7. Verification: a verdict, a panel, or a question

```yaml
- name: check_fix
  type: verification
  task:
    prompt: "Apply the fix described in {{plan.fix}} to {{plan.file}}."
    tools: [Read, Edit]
  verifier:
    prompt: >
      Using the {{lens}} lens, try to REFUTE that this change is correct and complete:
      {{prevResult}}. Default to REJECT if you are not sure. If the requirement itself is
      ambiguous, start a line with "ESCALATE: <question>".
    tools: [Read, Grep, "Bash(vendor/bin/phpunit *)"]
    reject: '/\bREJECT\b/'
    votes: 3
    lenses: [correctness, regression-risk, does-it-reproduce]
    quorum: 2            # passes if >= 2 votes do NOT reject (default: majority)
    retries: 1           # re-runs the whole panel after a missed quorum; the task is not re-run
```

- `votes` dispatches N independent verifiers concurrently; `lenses` must list exactly one lens per
  vote, and `{{lens}}` differs per vote. Use diverse lenses when a claim can fail in more than one
  way; identical refuters when you only need redundancy.
- A vote **rejects** when its output matches `reject`, **or when it fails or times out** — a vote
  that could not attest counts against the quorum. A panel without `reject:` only loses votes to
  failures (lint warns).
- A line starting `ESCALATE:` in **any** vote stops the run for a person. It outranks `reject`
  and a met quorum, and burns **no** retries; the question survives in the stage output, and
  resume re-runs the stage after the human acts.
- Without `votes`, a single verifier's `retries` re-asks a fresh verifier against the same task
  output (a second opinion); the task is not re-run.
- `reject:`, `votes`, `lenses` and `quorum` anywhere but a verifier slot are refused before
  anything is dispatched. The votes are readable afterwards as `{{stage.votes}}`.
- **In a map, a rejected verification drops the item.** If refutation is the expected outcome for
  many items, make the task decide (`holds: true|false`) and let the panel check that decision,
  so a refuted claim still completes; otherwise every refuted item counts against `minSuccess`.

## 8. Control flow: `when`, `loop`, accumulate-until-dry

The condition grammar is closed: no code and no arithmetic.

```yaml
# alternatives — a stage carries exactly one `when:`
when: {stage: review, pointer: /verdict, equals: NEEDS_FIX}   # leaf: one op
# when: {stage: tests,  contains: "FAILURES!"}
# when: {stage: find,   pointer: /items, empty: false}
# when: {stage: check,  pointer: /ok, equals: "true"}          # non-string leaves compare as text: quote it
# when: {any: [ {stage: a, equals: "yes"}, {all: [ {stage: b, contains: GO}, {stage: c, matches: '/^PASS/'} ]} ]}
```

- Leaf ops: `equals` · `contains` · `matches` (PCRE, checked at load) · `empty: true|false`
  (exact: whitespace is content). `all`/`any` nest one level.
- `pointer:` reads an RFC 6901 leaf of a schema'd stage's typed row; it never falls back to text.
- A stage that never ran, a misspelled stage, a missing typed row or a pointer that misses is
  **unsatisfied**, so the guarded stage *skips*. A skip is recorded, is not a failure, and writes
  no `name.output`.
- On a map step the leaf may spell `step: <name>` to read an earlier step of the same item.

```yaml
- name: fix_tests
  prompt: "Round {{round}}. Previous attempt: {{previous}}. Make the suite green."
  tools: [Read, Edit, "Bash(vendor/bin/phpunit *)"]
  loop:
    max: 4
    until: {stage: fix_tests, contains: "OK ("}
```

`loop:` attaches to plain, parallel, verification and map stages (not pipeline or `uses:`). A
loop that hits `max` with the clause unmet **completes** with the last round: it means "try up to
N times", so judge the result downstream. `{{previous}}` exists from round 2.

**Loop-until-dry with dedup** — for discovery of unknown size (bugs, edge cases, drift):

```yaml
- name: find
  parallel: true
  agents:
    - {type: finder, name: f_logic,    prompt: "Find logic bugs in {{scope}}. Skip these known ids: {{seen}}", tools: [Read, Grep], outputSchema: {$ref: findings}}
    - {type: finder, name: f_security, prompt: "Find security bugs in {{scope}}. Skip: {{seen}}",            tools: [Read, Grep], outputSchema: {$ref: findings}}
  loop:
    max: 6
    accumulate: {pointer: /findings, key: /id}   # engine dedups against everything SEEN
    until: {dry: 2}                              # stop after 2 rounds that add nothing new
```

- The stage's result (output and typed row) is `{"items":[…], "keys":[…], "rounds":n}`, so
  downstream reads **`/items`**, not `/findings`: `from: {stage: find, pointer: /items, key: /id}`.
- `{{seen}}` is the JSON list of keys so far (`[]` in round 1); `{{fresh}}` the items the previous
  round added. Dedup is against *seen*, not *confirmed*, or rejected items come back every round.
- Every agent must be schema'd and its `pointer` must hold an array. `{dry: N}` requires
  `accumulate` and should be below `max`.
- Loop-until-budget: `until: {budgetBelow: 50000}`. Only for a run whose user named a token
  ceiling (`config.maxTokens` or the tool's `budget`); otherwise the loop runs to `max`.
- A looped fan-out replays round 1's item list, except a queue map, which takes the rows ready as
  each round starts; resume re-runs a loop from round 1, but goes on after the last
  settled round of an `accumulate` loop and in the round a queue map was in.

**Review and fix until clean** — `type: review-fix`, never `loop:` over a review/fix task list:

```yaml
- name: review
  type: review-fix
  max: 6                        # at most 6 reviews and 5 fixes
  stall: 2                      # stop if the same blocking findings recur 2 rounds running
  blocking: [critical, major]   # the default; minor and nit are deferred
  onExhausted: fail             # the default; complete records the verdict and moves on
  reviewers:
    - {name: static, tools: [Read, Grep, Glob], prompt: "Round {{round}}. Review X. Already fixed: {{history}}"}
    - {name: exec, tools: [Read, "Bash(vendor/bin/phpunit *)"], prompt: "Round {{round}}. Run the tests for X."}
  fixer: {name: fix, tools: [Read, Edit], prompt: "Fix ONLY these: {{findings}}"}
```

- Each round runs the reviewers in parallel (then the optional `judge:`, which reads `{{reviews}}`
  and whose verdict rules). The **engine** calls the round clean when no finding's severity is in
  `blocking`. A clean round never runs the fixer, and the last fix is always reviewed.
- Leave the reviewers' `outputSchema` off: they answer the engine's verdict schema
  (`findings[{id?, severity, file?, line?, title, detail}]`, `summary`). Your own must extend it.
- Tokens: `{{round}}`, `{{history}}`, `{{lastFix}}` everywhere in the loop; `{{reviews}}` in the
  judge; `{{findings}}` (the blocking ones) in the fixer.
- The result is `{verdict: clean|exhausted|stalled|budget-item|failed, clean, rounds, findings,
  deferred, history, tokens}`; read it with `pointer: /clean`. An unclean end fails the step
  under `onExhausted: fail`, so in a map the item becomes a casualty. `budget: {tokens: N}` caps
  one loop, again only when the user names a limit. Resume continues at the next round with its history.

## 9. Interpolation and writing prompts

| Form | Resolves to |
|---|---|
| `{{key}}` | A run-context value (arrays/objects as compact JSON; booleans/null stay verbatim) |
| `{{stage.output}}` | A prior stage's output: parallel = agent outputs joined by newlines; map/accumulate = its JSON document; captured = path + preview |
| `{{name.results}}` | One agent's output by result name. Unnamed: `<stage>` · `<stage>_<n>` (parallel, 1-based) · `<stage>_verifier` · panel votes `<stage>_verifier_<k>` |
| `{{stage.<pointer>}}` | A leaf of a schema'd row: `{{find.items/0/id}}`. Dots don't nest; use `/` |
| `{{item}}`, `{{item.<pointer>}}`, `{{index}}` | The current fan-out/map item (strings verbatim, else JSON); `{{index}}` is 0-based. `{{path}}` on a glob |
| `{{prevResult}}` | The previous task/step in a `tasks:`/pipeline/map chain; the task's output inside a verifier |
| `{{input}}` | The `input:` join. `as: all` = labelled `=== name ===` blocks; `results` = JSON keyed by stage (`{{input.find/items}}`); `first`; `file-list`. Prior stages only; a skipped source is just absent |
| `{{round}}`, `{{previous}}`, `{{seen}}`, `{{fresh}}` | Inside `loop:` |
| `{{lens}}` | Inside a panel vote |
| `{{stage.failed}}`, `{{stage.votes}}` | A `minSuccess` stage's casualties; a panel's last-round votes (JSON) |
| `{{stage.capture}}` | The path of the file with a stage's whole output, also of an `optional:` stage that failed; needs no `capture:` key |
| `{{run.status}}`, `{{run.error}}`, `{{run.id}}`, `{{run.name}}`, `{{run.dir}}` | The run itself. The status is `running` while ordinary stages follow, then `completed`, `failed`, `cancelled` or `paused`; `{{run.dir}}` is a directory of its own for files |
| `{{budget.remaining}}` | Tokens left under the run's token ceiling (verbatim without one) |

- An **unresolved token is left verbatim**, not blanked. Lint warns; read the warnings.
- Stage agents **don't see this conversation**. Every prompt carries its own goal, scope, file
  paths, output contract and stopping rule. Repo instruction files still load, so name the
  *specific* rule a stage needs instead of pasting them.
- Don't paste large outputs into many prompts: `capture: true` on the producer, and consumers
  read `{{input}}` or the capture path with `Read`. That keeps prompts small and cache-stable.
- Put long job prose in a **spec file** every agent reads, and pass only its path.
- For hand-offs, use `outputSchema` plus pointers; don't ask the next agent to re-parse prose.

## 10. Safety, cost and failure semantics

- **Width.** Default `min(16, CPUs-2)` agents (map: item chains) in flight per stage. A fan-out
  over 4096 items is refused; narrow it or set `max:`. A `max:` cut is recorded and announced.
  **Never cap silently**: if you sample or take the top N, say what was dropped.
- **Bounds.** Loops and fan-outs are bounded by `max:`, `maxAgents` (default 1000 dispatches) and
  `minSuccess`, not by money: a run has no token or cost ceiling by default. Set `maxTokens`,
  `maxCost` or the tool's `budget` only when the user names one ("+500k", "at most $5"). A dispatch (or
  retry) that would start at or past a ceiling doesn't start: the run **pauses**, and resuming
  under a raised ceiling (or a bigger tool `budget`) continues it. One in-flight wave can
  overshoot by its own cost.
- **Fail-fast across stages.** The run stops at the first stage that fails, unless it is
  `optional: true`; stages with `always: true` still run. Inside a fan-out or
  map, `minSuccess` tolerates casualties instead of losing 199 good results to one timeout.
- **Writers.** Parallel writers need disjoint files (a `from:` with `key:` dedups the list) *or*
  `isolation: worktree`. Isolated trees are never merged automatically: plan a report that names
  the branches to merge.
- **Retries** re-run from scratch on a tree the failed attempt may have changed. Idempotent
  agents only.
- **Permissions** are checked on declarations before anything runs; a `Deny` refuses the whole
  run. Scope `Bash` (`"Bash(git log *)"`); every call is then held to the declaration.
- **Tool-path parallelism.** On the Workflow tool, a parallel-stage agent (or a map step agent)
  runs in a forked child only when none of its tools could ask permission under the session's
  mode and rules (read-only tools, or tools the session allows outright). Anything that might ask
  runs inline, one at a time, so the question reaches the user. Read-only fan-outs are cheap in
  wall-clock; writing ones are not. The `dispatch` row says what happened.

## 11. Quality patterns (compose freely)

**Adversarial verify.** N independent skeptics are told to *refute*; the claim survives only with
a quorum. `votes` + `quorum` + `reject`; default skeptics to "reject if uncertain".

**Perspective-diverse verify.** `lenses:` (correctness, security, perf, reproduction) catch
failure modes identical voters miss.

**Scout → loop-until-dry → per-item verify → report** (the main shape):

```yaml
name: review-diff
schemas:
  findings:
    type: object
    properties:
      findings:
        type: array
        items:
          type: object
          properties: {id: {type: string}, file: {type: string}, line: {type: integer}, claim: {type: string}, scenario: {type: string}}
          required: [id, file, line, claim, scenario]
    required: [findings]
  verdict:
    type: object
    properties: {holds: {type: boolean}, evidence: {type: string}}
    required: [holds, evidence]
stages:
  - name: find
    parallel: true
    agents:
      - {type: finder, name: f_correct, prompt: "List correctness bugs introduced by `git diff {{base}}...HEAD`, one per real defect, with file, line, claim and a concrete failure scenario; id = <file>:<line>:<slug>. Skip known ids: {{seen}}", tools: [Read, Grep, "Bash(git diff *)", "Bash(git log *)"], outputSchema: {$ref: findings}}
      - {type: finder, name: f_edge,    prompt: "Same diff; edge cases only (empty, null, unicode, concurrency, resume). Same contract. Skip: {{seen}}", tools: [Read, Grep, "Bash(git diff *)", "Bash(git log *)"], outputSchema: {$ref: findings}}
    loop: {max: 4, accumulate: {pointer: /findings, key: /id}, until: {dry: 2}}
    capture: true
  - name: verify
    type: map
    from: {stage: find, pointer: /items, key: /id, max: 150}
    minSuccess: 50%
    steps:
      - name: check
        type: verification
        task:
          prompt: "Decide whether this finding holds, with quoted evidence: {{item}}"
          tools: [Read, Grep, "Bash(git diff *)", "Bash(git log *)"]
          outputSchema: {$ref: verdict}
        verifier:
          prompt: "Via the {{lens}} lens, prove this verdict WRONG: {{prevResult}} (finding: {{item.claim}} at {{item.file}}:{{item.line}}). End with REJECT: <why> or UPHOLD."
          tools: [Read, Grep, "Bash(git diff *)", "Bash(git log *)"]
          reject: '/^REJECT\b/m'
          votes: 3
          lenses: [correctness, reachability, reproduction]
          quorum: 2
  - name: report
    effort: low
    input: {from: [verify], as: results}
    prompt: "Items with status completed carry an upheld verdict in steps.check.data. Table the confirmed bugs (holds=true), most severe first: file:line, claim, scenario. {{input}}"
    tools: [Read]
```

**Several reviewers per item, and a report in any case** (`parallel` step, `optional`, `*`, `always`, `result`):

```yaml
name: review-files
schemas:
  findings:
    type: object
    properties: {findings: {type: array, items: {type: object}}}
    required: [findings]
stages:
  - {name: tests, type: command, command: [vendor/bin/phpunit], optional: true}
  - name: each
    type: map
    from: {glob: "src/**/*.php"}
    minSuccess: 80%
    steps:
      - name: look
        type: parallel
        agents:
          - {name: bugs, prompt: "List the bugs in {{path}}.", tools: [Read, Grep], outputSchema: {$ref: findings}}
          - {name: security, prompt: "List the security problems in {{path}}.", tools: [Read, Grep], outputSchema: {$ref: findings}}
  - name: check
    type: parallel
    from: {stage: each, pointer: "/items/*/steps/look/data/*/findings", batch: 10}
    prompt: "Check these findings in the code and list those that hold: {{item}}"
    tools: [Read, Grep]
    outputSchema: {$ref: findings}
  - name: report
    always: true
    prompt: "The run {{run.status}} {{run.error}}. Report the findings: {{check.output}}. The test log is {{tests.capture}}."
    tools: [Read]
result: {stage: report}
```

**Judge panel** (wide solution space). Designers get *distinct angles*; judges each see all the
designs (the barrier is justified: they compare across items):

```yaml
- name: designs
  parallel: true
  agents:
    - {type: designer, name: d_mvp,  prompt: "Design {{goal}} MVP-first. Constraints: {{spec}}", tools: [Read, Grep], outputSchema: {$ref: design}}
    - {type: designer, name: d_risk, prompt: "Design {{goal}} risk-first. Constraints: {{spec}}", tools: [Read, Grep], outputSchema: {$ref: design}}
    - {type: designer, name: d_user, prompt: "Design {{goal}} user-first. Constraints: {{spec}}", tools: [Read, Grep], outputSchema: {$ref: design}}
- name: judge                       # barrier justified: judges compare ALL designs
  parallel: true
  agents:
    - {type: judge, name: j1, prompt: "Score each design 1-10 on correctness, cost, risk: {{input}}", input: {from: [designs], as: all}, tools: [Read], outputSchema: {$ref: scores}}
    - {type: judge, name: j2, prompt: "Score independently, weighting risk: {{input}}",              input: {from: [designs], as: all}, tools: [Read], outputSchema: {$ref: scores}}
- name: synthesize
  input: {from: [designs, judge], as: all}
  prompt: "Take the top-scored design and graft the best ideas from the runners-up. {{input}}"
  tools: [Read]
```

**Multi-modal sweep + completeness critic.** Readers search *different ways*: by file tree
(`Glob`), by content (`Grep`), by history (`"Bash(git log *)"`) and by docs. A critic returns a
schema'd `gaps` list (empty = complete). A second round runs
`when: {stage: critic, pointer: /gaps, empty: false}` and fans out
`from: {stage: critic, pointer: /gaps, key: /id}` with a template prompt over `{{item.*}}`.

**Migrate.** Scout (a schema'd list of sites) → `map` per site: a `transform` step with
`isolation: worktree` that edits **and** runs the suite in its own tree
(`"Bash(composer install *)"`, `"Bash(vendor/bin/phpunit *)"` — a fresh worktree has no
`vendor/`), then a verification step whose skeptic reads the kept tree → a report naming the
branches to merge. In a monorepo, run the touched package's suite, not the root's.

**Claim, drive, book, clean up** (the user's own board and script). Nothing here is done by hand
before the launch and no agent presses a button. When the run ends well, the rows nobody finished are
free again. When it fails it keeps its rows, and `resumeFrom` finishes and books them:

```yaml
name: drive-board
schemas:
  work:
    type: object
    properties: {landed: {type: boolean}, notes: {type: string}}
    required: [landed, notes]
  verdict:
    type: object
    properties: {approve: {type: boolean}, findings: {type: string}}
    required: [approve, findings]
config: {maxConcurrent: 1}            # one checkout: raise it when the rows touch different files
stages:
  - name: claim                       # prints {"rows": [{"id": …, "task": …}]}, fails when there are none
    type: command
    command: [php, tools/board.php, claim, --run, "{{run.id}}", --take, "15"]
  - name: drive
    type: map
    from: {stage: claim, pointer: /rows, key: /id}
    minSuccess: 1                     # a row whose agent fails does not stop the others
    steps:
      - name: work
        prompt: "Do {{item.task}} (row {{item.id}}). landed is true only when its tests pass."
        tools: [Read, Grep, Glob, Edit, "Bash(vendor/bin/phpunit *)"]
        outputSchema: {$ref: work}
      - name: review
        when: {step: work, pointer: /landed, equals: "true"}
        prompt: "Review the change for {{item.task}}: {{work.notes}} Try to show that it is wrong."
        tools: [Read, Grep, Glob, "Bash(git diff *)", "Bash(git log *)"]
        outputSchema: {$ref: verdict}
  - name: book                        # fails when it booked no row
    type: command
    command: [php, tools/board.php, book, --run, "{{run.id}}", --from, "{{drive.capture}}"]
  - name: release                     # what is left goes back; not `always`, a failed run needs its rows
    type: command                     # (given up for good? run this command yourself with its run ID)
    command: [php, tools/board.php, release, --run, "{{run.id}}"]
result: {stage: book}
```

**Drive a plan board without a script.** When the work already lives in a TSV/JSONL plan board (rows with `id`,
`prereqs`, `locks`, `status`), a `map` with `from: {queue: plan/board.tsv, take: 4}` runs the
board's ready rows: pending, prereqs done, locks free. The rows are claimed `running` at stage
entry, and each item's row is settled `done` or `blocked` as it finishes.
`settle: {done: {when: <step clause>, note: "…"}}` keeps a completed item whose review step says
"not clean" off `done`. Each pass is a snapshot: a row that becomes ready mid-stage waits for the
next one. To drain the board, loop the stage until a round claims nothing:
`loop: {max: 20, until: {stage: rows, pointer: /items, empty: true}}`, where `rows` is the
stage's own name. Without the `until:` the empty rounds run on to `max`. The `PlanQueue` tool reads and
settles the same board from a session.

**Implement, then review-fix.** For each unit of work: a map whose steps are an `impl` step (a
schema'd `{landed, sha}` answer) and a `type: review-fix` step guarded by
`when: {step: impl, pointer: /landed, equals: "true"}`. Read-only reviewers through different
lenses, a fixer that edits, `max:` and `stall:` set. With a plan board, add
`settle: {done: {when: {step: review, pointer: /clean, equals: "true"}}}` so only a clean item
settles `done`.

These aren't the only shapes: tournaments and staged escalation (`effort: low` first, re-run
only failures at `high` behind a `when:`) compose from the same keys.

## 12. Before you call the tool — checklist

1. Did you scout first, so the work list is real and not guessed?
2. Is every prompt self-contained (goal, scope, paths, output contract, when to stop)?
3. Does every hand-off use `outputSchema` + pointers instead of prose re-parsing?
4. Are barriers only where cross-item context is needed, with `map` everywhere else?
5. Is every claim that matters verified by ≥2 independent votes or lenses?
6. Is every stage with one right command a `type: command`? Is everything that must be true
   before the work a stage at the start, and does each script exit non-zero when it did nothing?
7. Do writers have disjoint files or worktrees? Are retries only on idempotent agents and commands?
8. Did you read each prompt again and compare the commands it needs with `tools:`? Is `Bash`
   argument-scoped, and does every agent have an explicit, minimal list?
9. Is `maxConcurrent` what can really run together? Are `max:` and `minSuccess` set, and is every
   cap announced? Is there a token or cost ceiling only if the user named one?
10. Are names `snake_case` so `{{name.results}}` resolves? Do fan-outs read `/items` after an
   accumulate loop?
11. Does every review-fix loop have `max:` or `stall:`, read-only reviewers and a fixer that can
    write?
12. Did you run it with `dryRun: true` and correct every warning, or know why it may stay?

## 13. Resume and debugging

- Tool runs: call the tool again with the edited plan and `resumeFrom: <runId>` (omit `context`
  to reuse the run's own). The settled, unchanged prefix is carried; the rest runs live, and the
  result's totals and `budget` count only this call's spend. `config.maxTokens`, `maxCost` and
  `maxAgents` count every call of the run ID, also a completed one's: raise them if they stop a resume.
- Saved runs: `/workflow pause|resume|status <runId|name>` (headless `candy-code workflow
  resume <id>`) go on with a run that was paused or killed, that failed or was cancelled, by the
  same rule: fix the file, then resume. Use the run ID, which the run names first and last; a name
  means the newest paused or killed run of this directory, or its last run if that one failed. A
  run goes on only in the directory it was started in. A budget pause
  resumes under a raised ceiling. A stage that was interrupted runs again from its start, except:
  - a parallel stage re-runs only the agents that did not complete;
  - a map keeps its settled items and continues each unfinished one at the first step that did
    not complete or whose declaration changed; an unfinished item that was itself changed starts
    over, and the run says which (`started over` on its row);
  - a `uses:` stage goes on inside the workflow it includes, at any depth, with the same rules
    there: finished stages, items and rounds are not repeated;
  - a review-fix loop continues at its next round with `{{history}}` intact;
  - a looped stage starts over at round 1, unless it uses `accumulate` or is a queue map: those
    continue in the round they were in.
- A `when:` skip stays skipped. `cache: true` additionally carries an unchanged stage's recorded result.
- Capture files live under `<workflowsPath>/.running/<runId>.stages/<n>-<stage>.txt` and outlive
  the run. Before concluding a stage "returned nothing", **read its capture file**.
- Common load errors: a text with `: ` in it that is not in quotes (`description: Audit: all of it`) ·
  `capture: {perItem: true}` (write `capture: perItem`) · a `stages:` map instead of a list · `agent:` inside `agents:` (use
  `type:`) · `prompt:` beside `tasks:` · `reject:`/`votes:` outside a verifier · `loop:` on a
  pipeline or beside `uses:` · `{dry: N}` without `accumulate` · `input.from` or `from.stage`
  naming a later stage · `minSuccess` on a plain stage · a quoted boolean (`capture: "true"`,
  `stopOnFirstFailure: 'yes'`) · `equals: true` unquoted · an unknown top-level or `config:` key.
- The shared-checkout lint warning fires when two or more agents of one parallel stage can
  write (tools omitted, or a write-class tool such as `Edit`/`Write`/`Bash`) outside
  `isolation: worktree`. Read-only and `tools: []` agents never trigger it, and neither do
  patterns that only read (`Bash(git diff *)`). It does not look at a map, whose items run beside
  each other too: there `maxConcurrent: 1`, disjoint files or a worktree is up to you.

## 14. Anti-patterns

- A linear five-stage plan where every stage pastes `{{everything.output}}`. Use `capture` +
  `input`.
- A single reviewer whose "APPROVE" gates a merge. Use a panel.
- Hand-written shards splitting a CSV by position. Use `from: {context: files}` with a real list,
  or `from: {stage, pointer}`.
- Barrier → reshape → barrier. Use `map`.
- `retries` on a fixer that edits files.
- "Claim the rows before you start this" in a description. Make it the first stage.
- An agent with `[Bash]` told to run one command and repeat what it prints. That is a command stage.
- Leaving `tools:` out on a judge "because it only reads": that is the session's full set. Grant
  `[Read]`, or `[]` when everything it needs is in its prompt.
- An unbounded `from: {glob: "**/*"}` with no `max`/`chunk`, or `maxConcurrent: 0`.
- Asking a stage to "remember what we discussed". It can't see the conversation.
- `model:` or `effort: max` everywhere "to be safe". Inherit unless you have a reason.
