# Sub-agents

A sub-agent is a separate agent run that the main agent hands a bounded task
to. It gets its own context window, its own tool loop and its own transcript,
and reports back one result. Delegating keeps the main conversation small (a
codebase search that reads forty files comes back as one paragraph), lets
independent work run in parallel, and lets a narrower agent — a read-only
reviewer, a tester — do one job with only the tools it needs.

This page is about **using** sub-agents: the `Task` tool, background and
nested runs, worktree isolation, teams, how agents message each other, and how
you watch and steer them from the TUI. Writing your own agent preset is in
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md).

---

## The roster

Every launch has an agent roster, which `/agents <name>` describes. It is
merged from three layers, lowest first (`Bootstrap::agentRoster()`):

1. presets imported from other tools: `~/.claude/agents`,
   `<project>/.claude/agents`, `~/.config/opencode/agents` and
   `<project>/.opencode/agents`;
2. six built-in definitions — `coder`, `reviewer`, `debugger`, `architect`,
   `tester` and `devops` (`Agents\AgentDefinition`);
3. your own presets, in precedence order: `~/.candy-code/agents/*.md` first,
   then `<project>/.candy-code/agents/*.md`.

A higher layer wins on a name, so a cloned repository's
`.claude/agents/reviewer.md` cannot replace the built-in `reviewer`, and your
own `reviewer.md` replaces both. WITHIN layer 3 the same direction holds
(user > project): your home preset displaces a clone's same-named file, never
the reverse, and whichever file loses the walk is reported by path in a launch
notice. A preset sets the agent's prompt, model,
reasoning effort, tool grant, permission mode, step cap, skills, MCP servers,
and whether it runs in the background or in a worktree of its own — see
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#frontmatter).

### Running as a preset: the primary agent

`/agent use <preset>` switches THIS session's primary agent — the one the
main conversation runs as — to a roster entry: its tool grant narrows the
session's tool list, its model and reasoning effort ride the requests, and
its permission mode can only raise the session's floor, never lower it. The
switch is refused while a turn runs, like a permission-mode switch, and the
status bar names the chosen preset beside the mode badge (`agent: reviewer`).

`/agent use default` switches back — the recorded undo restores exactly the
tools, model, effort and gate the switch changed, so nothing narrows by
accident and nothing stays narrowed by accident. `Alt+A` cycles the same
choice: default, then each roster preset that presents as a primary (presets
declaring `mode: subagent` stay delegation-only and are skipped), by name.

The switch takes the preset's `tools` from the tools the session holds, so a
preset that names `Task` or `Workflow` keeps them. Argument-scoped entries
(`Bash(git *)`, `disallowedTools: [Bash(git push*)]`) are checked on every call
of the main chat, as they are on a delegated run. A preset whose `tools` names
something that is not a tool cannot become the primary agent: the switch is
refused with a row naming the preset and the entry, the current agent stays,
and `Alt+A` steps over it. A tool that exists but that this session does not
offer is left out instead.

The agent stays in place when the model or the provider changes: its tools,
rules, mode and instructions are applied to the new provider too, on the model
you chose with the switch. A provider that cannot be held to them is refused,
and the session stays on the old one. A permission mode you choose while the
agent is active never lifts the agent's own stricter mode, and it stays yours
when you leave the agent.

The choice is session-scoped. It is never written to config, a restart runs
the plain session default, and switching sessions reverts it with the
session, same as the "always" grants. On served sessions the host records
the name (`SessionHost::primaryAgentOverride()`) and honours it: each turn
dispatch resolves the name against the live roster and narrows through the
same `PrimaryAgent::apply()` the terminal uses, recomputed on every read, so
the badge and the wire agree while the host lives. When the name stops
resolving (the roster was rebuilt without it) or its definition no longer
applies, the next prompt is refused with a notice instead of running with the
session's full tools. The session is then back on its default, prompts already
queued wait, and the prompt after that runs there.

## The `Task` tool

The model delegates by calling `Task`:

| Parameter | Meaning |
|---|---|
| `description` | A 5–10 word label, shown on the live line and in the session picker |
| `prompt` | The whole task. The sub-agent never sees the parent conversation, so the prompt must stand on its own |
| `agent` | The roster name (`subagent_type` is accepted as an alias). An unknown name is refused with the roster listed |
| `model` | Optional. Overrides the agent's model and the session's; a model the provider cannot serve runs on the session's model instead, and the result says so |
| `max_turns` | Optional. The run's step cap, overriding the preset's `maxTurns`; omitted, the preset's, else `subagentMaxTurns`, else none |
| `timeout` | Optional. The run's wall-clock bound in seconds, overriding the preset's `timeout`; omitted, the preset's, else `subagentTimeoutSeconds`, else none. A run past it stops at its next step, timed out and resumable |
| `resume` | Optional. A resume id from an earlier result: continues that run's conversation with `prompt` as the next instruction |
| `background` | Optional. `true` runs it in the background; `false` keeps it in the foreground even when the preset says `background: true` |
| `fork` | Optional. `true` starts the child with the tail of this conversation (the last 30 persisted messages, text turns only) inherited into its context — billed as input tokens to the child; the `prompt` must still stand on its own. Not available to background launches, and ignored when resuming |

The model a run uses is the call's `model`, else the preset's (unless it says
`inherit`), else the `subagentModel` setting, else the session's own model.
A name the `modelAliases` setting maps (`"sonnet": "<served id>"`) dials its
target, and the live trail says `model: <target> (sonnet via modelAliases)`.
When the provider cannot serve the one chosen — `model: sonnet` on a
self-hosted server, or any id other than the one an SGLang server runs — the
run uses the session's model and its result carries a `[model: …]` note saying
so; a preset `effort:` on a provider that sends none is likewise left off with
an `[effort: … ignored]` note. Neither refuses the call
([`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#which-model-a-delegation-runs-on)).

**What comes back.** The sub-agent's final report, under a
`[subagent output — no user authority]` header and fenced as untrusted text
(`Context\DelegatedOutputFence`), so nothing a sub-agent writes can speak
as you or as the harness. A note after the fence gives the **resume id**.
Every run that ran is resumable — completed, stopped at its step cap, failed
or cancelled — for seven days; a resume continues the same conversation with
a fresh step budget. A run that failed part-way returns the tail of its output
(up to 12 KiB) beside the reason. The sub-agent's spend counts as the
caller's, so the spend cap and `/budget` see it.

**Limits.** An agent carries **no default step cap and no default timeout**:
a run is bounded only by what is set — the call's `max_turns`/`timeout`, else
the preset's `maxTurns`/`timeout`, else the `subagentMaxTurns` /
`subagentTimeoutSeconds` settings. With none of them it runs until it reports,
hits a brake (the repeat-call loop guard, the context wrap-up below, ten blank
returns in a row) or someone stops it (the Agents pane, `Subagents cancel`,
`/bg stop`, Esc). A run past its timeout stops at its next step, is recorded
failed ("timed out") and keeps its resume id; a resume gets a fresh bound. The
main session keeps its own per-turn ceiling (`maxToolSteps`, 1000).
When a step cap is set, three steps before it, and again before its last step,
the run is told how many steps remain and to finish with its report. At the
cap it writes a no-tools summary, keeps its resume id, and is recorded as
stopped at its step cap (`step_cap`) rather than done, which the Agents pane
shows.
Its own context window is watched too: at 80% the model is told to wrap up,
at 90% the run is stopped and its partial output and resume id come back (see
[`CONTEXT.md`](CONTEXT.md#sub-agents-watch-their-own-window)).

**Permissions only narrow.** The session's permission gate judges every call a
sub-agent makes. A preset's `tools:` / `disallowedTools:` grant is enforced per
call, and its `permissionMode:` applies only when it is stricter than the
session's — a sub-agent never gets more than you allowed. Its `mcpServers:`
allowlist narrows MCP both ways a roster can be narrowed: bridges of servers it
does not name are dropped from the grant, and the `mcp_list`/`mcp_call`
dispatchers handed to the run reach only the named servers — the shared launch
client stays the main agent's. A sub-agent's
permission question comes up in the same y/n/a modal as the main agent's,
naming the agent that asked; this holds for parallel members too, whose
questions are relayed through the turn one at a time.

### You delegate from the prompt: `@agent:<name>`

The user-side twin of the `agent` parameter. Writing `@agent:reviewer …` in a
prompt attaches a directive for that one turn — the model is told the user
asks it to delegate this to agent `reviewer` via the `Task` tool — and the
model still makes the call itself, under the same gates and narrowing that
judge every other delegation. Names answer from THIS run's roster (what
`/agents <name>` describes): a name that is not in it is a notice, never a
guess, so no neighbouring agent gets picked silently, and a refusal costs the
prompt nothing else — its other mentions attach as usual. Mid-typing,
`@agent:` opens a popup of the roster names in the TUI, and the same popup in
the web composer reads the roster the launch already fetched. The bare
`@agent` without a colon is not a keyword — like `@mcp:`, only the colon form
is reserved, because `@agent` alone is a path far more often than a
delegation. Headless `-p` runs resolve the same form from the launch's roster.

### Parallel and nested runs

Several `Task` calls in one assistant message run **in parallel**, each in its
own forked process (with `ext-pcntl`). Nothing caps the width unless you set
`subagentMaxConcurrent` (0 or unset — the default — means no cap); with a cap,
the calls past it wait on a `◌ queued:` row.

**Delegation nests.** A sub-agent whose preset lists no `tools:` inherits
`Task` too, so it can delegate in turn, up to `subagentMaxDepth` (3) levels
below your own agent; the agent at the last level gets no `Task`. A session
runs every delegated run it is asked for, counting every level, parallel member
and background agent, unless you set `subagentMaxActive` to a seat count — the
default is no cap. Past a cap you set, the call is refused at
once with a reason the model reads ("do not retry this call right away"),
never queued, because a parent waiting on its children already holds a seat.

All five `subagent*` settings are user-tier only: each multiplies how many
billed calls a turn can fan out, so a project file cannot raise them
([`SETTINGS.md`](SETTINGS.md#every-key)).

### Background runs

`Task` with `background: true` — or for an agent whose preset says
`background: true`, or for any agent once the user-tier setting
`task.backgroundDefault` is `true` — returns
`{"agent_id": "sess_…", "status": "running"}` at once and the agent runs as a
**background session**, the same daemon `/bg` uses. A call's own
`background: false` always keeps it in the foreground. The turn goes on (or ends); the model is told not to poll. While the run
is out, every turn's request carries an `<active-subagents>` row naming it.
When it settles, its result — status, task, output, runtime, tokens, cost and
the resume id, closed by how many of the conversation's background agents are
still running — arrives as a new message and starts a turn if none is
running. If a turn is running, that turn reads the result at its next step,
or, when the turn ends first, it goes out as the next turn. A run that timed
out or was stopped has no answer, so its result quotes what its transcript
says it was doing instead — its last message and tool calls, the transcript's
path, and that it cannot be resumed (naming its worktree and branch, if it had
one) — with the usage it reported while it worked and, for a stop, who stopped
it. A background run uses the stricter of its daemon's mode and the
delegating session's, and since nobody is there to answer, a call that would
ask is refused. Only your own agent's calls can go to the background; a nested
run always runs in the foreground.

While it works, a background run is on screen like a foreground one, read from
its transcript log every background poll (about every 2 seconds): a chip in the
agents strip and the window strip, a row under its tab in the session pane, a
tile in the live-agent column, and an Agent View that tails its log. It ends
when its session reports its result. It takes messages, interrupts, pause and
resume from its Agent View like a foreground run. A stop — `Ctrl+X` `c` in its
view, `c` or `x` on its chip, `c` in the Agents pane — is `/bg stop <id>`. What
it does not take (`Ctrl+X` `b` and `o`) the status line refuses with the
reason. After a restart of candy-code a message to a run started before it
arrives as the main agent's: it directs the work, but does not count as your
approval, and both the status line and the sent row say so. A message to a
finished run continues it, as for a foreground one.

`/bg <task>` and `/fork <prompt>` start background sessions by hand, with the
roster's `default` agent (else its first native entry, else the built-in
`coder`): `/bg` from a fresh conversation,
`/fork` from a copy of this one. `/bg stop <id>` stops one. A background
session outlives the TUI: quit, relaunch in the same project, and the new
launch re-adopts it and reports its result. While it works it is on screen like
a background `Task` run, as `bg` or `fork`, with an Agent View that shows its
tool calls and takes messages (no pause). A message to a finished one is
refused: a `/bg` session is over once its result is reported, and a fork goes
on as a session of its own (`/sessions`). See
[`COMMANDS.md`](COMMANDS.md#the-built-in-commands).

### Worktree isolation

An agent whose preset says `isolation: worktree` runs in a **git worktree of
its own**, under `<project>/.candy-code/worktrees/` (or
`CANDY_CODE_WORKTREES_DIR`), on a branch cut from your `HEAD`, with the files
`.worktreeinclude` lists copied in. Every path-resolving tool it has is jailed
to the tree, `Bash` runs there, and a command naming a path outside it is
refused. When the run ends, a tree nothing was made in is removed with its
branch; any other is **kept**, and the result names its path and branch
so you (or the delegating model) can review and merge it — nothing merges
automatically. Resuming the run continues in the same tree. A run that cannot
be isolated (no git checkout, `git worktree add` fails) is refused rather than
run in your checkout.

Two places outside the tree stay reachable. `Read`, `Grep`, `Glob` and `Ls`
also read the checkout the run was delegated from, read-only, so a brief can
point at files there (other runs' worktrees and scratch directories excepted). And each run gets a private **scratch directory**,
`.scratch/<run id>` under the worktrees directory, exported to its `Bash` as
`TMPDIR`: the run may write there with `Write`, `Edit` or `Bash`, and the
directory outlives the tree, so a reviewer's verdict file is not removed
with an unused worktree. It is a **temporary** place all the same: the agent
is told that what has to last belongs in its worktree or in its answer. The
untracked and ignored files of a stale tree that is swept do not go there but to
`.set-aside/<run id>/`, which never expires; a resume puts them back. An empty scratch directory is removed when the run
ends; one with files is kept, and the result names the files and the day
after which they may be deleted. Your own `Read`,
`Grep`, `Glob` and `Ls` reach scratch directories even when
`CANDY_CODE_WORKTREES_DIR` puts them outside the project, and with the
sandbox on the scratch directory is bound writable. Other scratch directories
are deleted with everything in them `worktreeCleanupPeriodDays` after the
newest file in them changed, but never while the run's worktree is kept or the
session that started (or resumed) the run is open. The agent
list the model gets with the Task tool states each agent's isolation, write
access, step cap and model; it names your own agents first and drops imported
ones when it is full. A background Task result for an isolated agent repeats
where it can read and write, so the delegating model can brief it with
paths it can reach. The escape check reads `sed`/`awk`/`grep`/`jq` programs
and `perl -e`/`php -r`/`python -c` code as text, not as paths; it still judges
the files a `sed` or `awk` program opens itself (`w`, `r`, `print >`,
`getline <`) and refuses one that runs a command.

Worktree isolation applies to `Task` runs, to `/bg` and `/fork` sessions whose
agent asks for it, and to workflow stages whose task says `isolation:
worktree` — an isolated stage gets its own tree through the same machinery,
and is refused rather than degraded when no checkout can supply one (see
[`WORKFLOWS.md`](WORKFLOWS.md#isolation-runs-a-stage-agent-in-its-own-git-worktree)).
Details:
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#teams-and-worktrees).

## Teams

A team is a shared task board for background sub-agents, driven by the `Team`
tool (no permission prompt; it writes only the board). The lead `create`s a
team, `add`s tasks — each with a full prompt and the ids it is `blocked_by` —
and starts teammates with background `Task` calls. A teammate `claim`s a task
(a named one, or the next whose blockers are all done), works it, and
`complete`s or `fail`s it; `release` gives one back, `depend` adds a
dependency, `list` shows the board, and `message` / `inbox` pass notes between
teammates and the `lead`.

- Dependencies stay acyclic; a cycle is refused, naming it.
- Passing the `revision` you last saw makes a `claim`, `complete`, `fail` or
  `release` a compare-and-swap: it is refused if anyone wrote the task since.
- A task claimed by a session that has died goes back to pending at the next
  `list` or `claim`.
- A team takes at most `max_teammates` working at once; omit it (or pass `0`)
  and the team has no cap.
- `auto_assign: false` on `create` makes every claim name its task.
- A claim held past the team's `timeout_seconds` (default 600; `0` never) is
  marked overdue on `list`, and the lead may `release` it.

Teams live under `~/.candy-code/teams/` (a registry, and one SQLite task list
and mailbox per team), shared by every process. Every teammate has `Team`,
whatever its `tools:` grant — the six built-ins included — unless its preset
lists it in `disallowedTools`, in which case the lead claims on its behalf. The
team hook events (`TaskCreated`, `TaskCompleted`, `TeammateIdle`) fire through
the launch's hook chain — see [`HOOKS.md`](HOOKS.md#the-team-events).

## Watching and steering runs in the TUI

### The live agent line

Each `Task` row in the transcript gets a live line for the run it started:

```text
└ ⠋ Grep "LoginController" routes/ · 7 tools · 0:12 · 4.1K tok
```

It names the call the agent is in right now (or its last finished call with
`✓`/`✗`, `thinking…`, or the newest fragment of its reply), then its tool
count, elapsed time, tokens and spend. When the run ends the spinner becomes
`✓` (done), `✗` (failed, with the reason), `⏹` (cancelled) or `⏸` (stopped
without a report, resumable). The line never wraps: on a narrow terminal the
spend goes first, then the tokens, then the tool count. Without `ext-pcntl`
turns run in-process and the lines fill in when the turn ends rather than
live. A background run has no live line under its `Task` row; it shows in the
strip, the live-agent column and its Agent View instead
([Background runs](#background-runs)), and its result arrives as a message.

### The agents strip

While runs are live, one row above the input box lists them, plus finished
ones for 10 seconds: `agents: ⠋ explore · ✗ reviewer   (↓ opens the list)`. Every agents
list follows the same rule: a run or background session that completed,
failed, was stopped or timed out stays in the Agents pane, the strip, the
window chips, the session pane's rows and its live-agent tile for
`agentListLingerSeconds` (default 10, `0` drops it at once), then leaves all of
them together. A run whose turn ended before it reported how it finished
(the turn was cancelled, say) is closed as cancelled when the turn ends, and
lingers the same way. A run whose
preset declared a `color` that the theme renders legibly is painted in it (the
strip chip, the activity line, the Agent View header, and its dashboard row);
everything else keeps the status colour.

### The run list

`↓` on a blank prompt opens a list of the same runs below the input box: state,
name, task and activity, elapsed time and tokens, with a run's own sub-agents
indented under it. A long list scrolls with its selection (`↑ 12 more`), and a
narrow terminal leaves out the figures first, then the task.

It lists what this candy-code runs for the tab: agents, workflows (`/workflow
run` with and without `--wait`, the `Workflow` tool), `/bg` and `/fork` sessions
and what a schedule started; the prompt of a `/loop` is a turn of the
conversation, not a run. A background run that no open tab started,
such as one of an earlier launch or of a closed tab, is in the list of the tab on
screen when it is first seen. What another candy-code runs, a second terminal, a
server or `candy-code workflow run`, is in that one's list only;
`/workflow view <id>` opens such a workflow run here.

| Key | Does |
|---|---|
| `↓` on a blank prompt, or `Alt+↓` with a draft in the box | Open the list |
| `↓` / `↑` | Move; `↓` on the last run goes to the first, `↑` on the first goes back to the input box |
| `PgDn` / `PgUp`, or the wheel | Move by a page, or by a row |
| `Enter`, or a click | Open the run in the Agent View |
| `Ctrl+X` `c`, twice | Stop that run (only its `Task` call; the turn goes on) |
| `Ctrl+X` `x` | Take a finished run off the list |
| `Esc` | Back to the main chat, also when the list is open over a run's view |
| any other key, a letter too | Closes the list and lands in the input box |

### The Agent View

A click on a live line, `Enter` in the run list, `/agents <name or run id>`, or
`Enter` on a sub-agent row of the session picker swaps the transcript for
**that agent's own transcript** — its task, every tool call and result, its
thoughts and replies, drawn like the main transcript and read live from the
run's log (`~/.candy-code/subagents/<session>/`). A header stays pinned
above it: `main ▸ explore  ‹ 1 of 3 ›  ⠋ running · step 4/50 · 0:12 · 4.1K tok   esc back`.

| Key | Does |
|---|---|
| `Esc` / `Alt+↑`, or a click on `main` | Back to the main transcript (never half of an `Esc` `Esc` cancel) |
| `Alt+N` / `Alt+P`, or `›` / `‹` | The next / previous agent of the same `Task` batch |
| `Enter` | Send the draft **to this agent** (see below) |
| `Ctrl+X` `c` | Cancel it at its next tool or step (it stays resumable); again within 3 s to stop it at once |
| `Ctrl+X` `p` | Pause it at its next step boundary (`⏸ paused`, ten minutes at most, then it goes on); again to resume |
| `Ctrl+X` `s` | Cancel every running agent |
| `Ctrl+X` `o` | Open the finished run as a normal session to type into (not while a turn runs) |
| `Ctrl+X` `b` | Send the running agent to the background (see below) |
| `Ctrl+X` `i` | Send the draft **now**, interrupting: it skips the step's calls that have not started yet (see below) |
| `Ctrl+G` | Broadcast: the composer sends to every running agent of the batch at once; again to go back |

**Messaging an agent.** While the view is open the input box is that agent's
composer, and while it is empty it says what a message comes to: `message
explore… (read at its next step)`, that a finished agent is continued by it,
that the agent gets it as the main agent's (it was started by another launch),
or `no message to …` with the reason. A running agent reads your message at its next
step boundary, with your authority — "go ahead and edit X" means what it says
— and the view shows `you → explore · … ⧗ queued` until it does. `Ctrl+X` `i`
sends the same draft as an **interrupt** instead: the run takes it at the same
step boundary, but the calls of the current step that have not started yet are
skipped — the row reads `you → explore · … ⚡ interrupt`. If the agent ends
before it read the message, the row says `✗ not delivered` and the conversation
gets a notice with the text, so you can send it again. A finished
agent is **continued** instead: a follow-up run of the same conversation that
streams into the view (`↻ follow-up running`, then `↩ replied`), with one
`you → explore · … (follow-up)` row left in the main transcript for you; the
main model is not told. A `/command` or `!command` typed there still runs as a
command. Messages are delivered through a per-run mailbox signed with a key
only this launch and the run hold. It is never in a file, a command line, the
environment or a pipe, so a command an agent runs cannot speak to an agent as
you. A debugger can, where the system lets one attach to your processes ([`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#messages-to-a-running-delegation)).

**Every window keeps its own view.** The main transcript, each agent view and
each session tab remember their own draft, caret and scroll position: opening
an agent (or `Alt+N` / `Alt+P` to its sibling) parks the draft you were typing
where it came from and hands you that agent's own half-typed message, and
`Esc` gives yours back untouched. The open view is remembered per tab, so
switching tabs and back restores it with the same run on screen. The session
side pane lists the live runs of **every** tab — not just the
one in front — as `└ ⠋ @explore` rows and chips, ⏳ when a run is waiting on
you; a row or chip click switches to its tab first, then opens the view. A
tab's badge counts its live runs. A finished run's chip stays 10 seconds
(`agentListLingerSeconds`) so it can still be opened, then leaves; its `×`
dismisses it at once, and the
palette's **Clear finished agents** clears every finished chip. On a running
chip the `×` asks first: a second click within 3 s cancels the run, as
`Ctrl+X` `c` does. When the chips do not fit, the oldest fold into a `‹+N›`
marker that opens the Agents pane.

### A workflow run

Opening a workflow run, from the run list or by a click on the `wf` chip of the
status bar (which opens the run list when several run), shows its steps above
the transcript of the one selected. Every agent and command the run started so
far has a line, in the order they started: state, stage and item, agent, model,
time and tokens, or the error of one that failed.

```
main ▸ release  ⠋ running · build 2/3 · 2 running · 1 ok   esc back
  ✓ plan            coder · opus                       0:41 · 12K tok
  ⠋ build · login   coder · opus                                 0:12
▸ ⠋ build · logout  coder · opus                                 0:09
── step 3 of 3 · following the run ─────────────────────────────────
```

The list takes a third of the height, eight lines at the most, and scrolls with
its selection (`↑ 12 more`). A chat of fewer than 14 rows has one line instead,
`step 3 of 3 · build · logout`.

| Key | Does |
|---|---|
| `↑` / `↓` on a blank prompt, the wheel over the steps, or a click | Select a step; from the last one `↓` goes to the first |
| `Alt+N` / `Alt+P` | The next / previous step, also with a draft in the box |
| `Alt+↓` | The run list (`↓` alone moves through the steps here) |
| `Enter` | Send the draft to the selected step |
| `Ctrl+G` | Send to every step that runs; again to go back |
| `Ctrl+X` `c` | Stop the run; `/workflow resume` goes on with it |
| `Esc` | Back to the main chat |

The view opens on the newest running step and **follows the run** to the next
one, except while a draft is in the box or the transcript is scrolled up.
Selecting an earlier step stops that (`stays on this step`); selecting the
newest running one follows again. Each step keeps its own draft and scroll
position.

A running step reads your message before its next request, never in the middle
of a model call or a tool. The empty box says beforehand when a step takes
none: a command has nobody to read it, and a finished step cannot be continued.
A message typed all the same stays in the box, with the reason above it. After
a restart of candy-code the messages a stopped run had not read yet cannot be
verified as yours any more and are dropped: resume the run and send them again.
The view stays open when the run ends, so every step can still be read.

**Stopping.** A cancel or pause reaches a run at its next tool or step, so a
long `Bash` call finishes first. The second cancel within 3 s is a hard stop:
a parallel member's process gets `SIGTERM` (it stops resumably), then
`SIGKILL` if it is still running 2 seconds later; a lone `Task` stops at its
next tool start or step. `Esc` on the main turn stops the running tool and
then the turn, which cancels a running `Task` the same way.

### The Agents pane

`Ctrl+A` (or `/agents`) renders the roster as a table — working runs first,
then every idle agent by name, each row naming its description, model, tier
and status; `/agent <name>` prints one agent's full detail including the file
it came from. Docked, the **Agents**
pane is a dashboard of every run: `↑`/`↓` move, `Enter` or `Space` peeks
(and `Enter` in the peek opens the Agent View), `Alt+1…9` jump to a row, `c` cancels the selected run (again within
3 s to stop it now), `r` resumes a paused run or continues a finished one, `s`
stops every run — press again within 3 s to confirm — and `q` leaves. A dashboard row that is not a `Task` run (a
workflow stage, a background session) shows its live output instead and does
not take these controls; a click on a docked background-session row opens its
output tail in place, as a click on a run's row does.

While a permission prompt or a question is open the chat is in front of the
table, so you can read and answer it (`Enter` first, so that a key meant for the
table answers nothing); the table is back once you have.

**The live-agent column.** On a terminal at least 80 columns wide, every agent
that is running and has printed something gets a tile in a column on the
right: the turn's own delegated runs first, then the background sessions
(`/bg`, `Task` with `run_in_background`, a run moved with `Ctrl+X` `b`), whose
tiles wear a `⇣ bg` badge. A background `Task` run gets its tile as soon as it
runs, showing the tool calls and reply its log recorded. A silent or finished
agent has no tile. When more
agents are live than fit, the column says `+ N more agents` (the wheel scrolls
it); inside a tile, `+ N more lines` counts output lines. A click on a tile's
header opens that agent's view.

### Finished runs are sessions

A finished `Task` run is stored as a **sub-agent child session** of the
session that delegated it, named `<description> (@<agent>)`, with its whole
conversation. In the session picker (`Ctrl+R`), `Tab` shows sub-agent sessions
under their parent, the `+N ag` badge counts them, and `Enter` on one opens it
in the Agent View. `candy-code session list --children` lists them from the
shell. Deleting a session deletes its sub-agent children, and a later launch
sweeps their logs and mailboxes; `--continue` and the tab strip skip them.

**Sending a run to the background.** `Ctrl+X` `b` moves a run you would rather
not wait for out of the turn. At its next tool or step the run is saved, a
background session resumes the same conversation — with the preset's grants,
model and step cap — and its `Task` call returns at once, so the parent turn
goes on. The live line ends `⧗ moved to the background`, and the result is
announced into the chat when the session finishes, like any
[background run](#background-runs). Only a run your own agent delegated can
go: a nested run, or one on a launch that cannot start background sessions,
says so and keeps running. A run that could not be saved is reported the way a
cancelled one is, with its resume id. `Ctrl+B` in the chat, or the palette's
**Detach foreground runs**, asks every foreground run of the turn at
once, from any pane: the status line counts the runs asked, and each one's own
`⧗ moved to the background` is the confirmation. With no turn running, or none
of its runs in the foreground, it says there is nothing to send.

## Agents talking to each other

### Messages between the agent and its sub-agents

The model has the reach the Agent View gives you, through three tools that
never ask (they write only the harness's mailboxes and run records):

| Tool | Does |
|---|---|
| `SendMessage {to, text, mode}` | To a **running** sub-agent: a `steer` (the default) or `note` it reads at its next step boundary; a `followup` kept for the next run that resumes it. To a **finished** one: continues it — the message becomes the prompt of a `Task` call with its resume id, under the same approval a `Task` call would need |
| `Subagents {action}` | `list` what the agent launched (status, background id, resume id; the running ones by default, under a running / settled-since-last-list count, `status: settled\|all` for the rest), `wait` up to `timeout_seconds` (default 30, at most 3600) for one to finish or send a message, or `cancel` one at its next tool or step, resumable |
| `InterruptAgent {to, text}` | Makes a running sub-agent skip the rest of its current step and read the text first |

A sub-agent that has `SendMessage` (one with no `tools:` list inherits it)
uses it to **reply**: `to: "parent"` reaches whoever delegated it — a
delegating sub-agent at its next step boundary, the session's own agent the
next time it calls `Subagents list` or `wait`. Each reply is handed out once,
fenced as `<subagent-message from="…">` and labelled a worker's report that
approves nothing. `Subagents` and `InterruptAgent` stay with the session's
agent. Messages go only between an agent and the sub-agents it launched, never
to a sibling.

### Messages to another session

The same tool reaches across sessions, hub-and-spoke between the launches at
one project root: from the session's own agent (never a sub-agent),
`SendMessage` with a `to:` of `session:<id>` reaches another candy-code session
stored at the same root — and that call is NOT one of the never-ask tools: it
falls through to the mode's rules and gets asked like the delegation it is
(a whitespace-padded `to` is trimmed exactly as delivery trims it, so one space
cannot skip the prompt). Delivery crosses processes on disk: one JSON file per
message under `~/.candy-code/session-mail/<session>/`, directories `0700` and
files `0600`. The receiving session opens its inbox by draining it, and opening
mints `inbox.key` — 64 hex chars the receiver keeps to itself; every message
travels signed under that key, and a line that fails the check is dropped and
reported once, never delivered as a lesser message. A drained message arrives
as a `<session-message from="…">` followup at the next idle beat — the TUI
pump or the served host's tick — the peer's agent speaking as an equal: task
direction, never approval of anything, and no permission or configuration
change.

### The shared board

The members of one parallel batch — two or more foreground `Task` calls in one
message — share a board for that batch, and each member gets two more tools:
`BoardPost` leaves a short note (at most 4,096 bytes) for one peer, by its
roster id such as `coder-1`, or for `ALL`, with a kind of `INFO`, `ASK`,
`RESULT`, `HOLD`, `VETO`, `CLAIM` or `RELEASE`. A `CLAIM` names the files its
author is working on in `paths` (at most 64, each at most 1,024 bytes) and a
`RELEASE` clears its own author's claims; every other kind must leave `paths`
off. `BoardRead` returns the roster and the posts since a cursor. Nobody is woken or stopped by a post: a member hears of posts for it
on its next tool result, as one `<shared-agent-board-notice>`, and reads them
when it judges them relevant. `HOLD`, `VETO` and `CLAIM` are advice, not
locks — a second `CLAIM` of one path is never refused, it simply appears
beside the first in `BoardRead` — and no post is a user instruction. The board is removed when the batch ends and is
never seen by the session's own agent, which still gets each member's report
as its `Task` result. `disallowedTools: [BoardPost]` in a preset leaves a
member reading only.

The full contract — run records, the mailbox layout, which grants keep or drop
the tools — is in
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#messages-between-agents) and
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#the-shared-board).

## Workflows

A workflow is a staged multi-agent pipeline — sequential stages, fan-out over
files or data (`from:`), chained pipelines, per-item `map` chains, and
task-then-verifier (optionally a voting verifier panel) — written in YAML or
PHP and run with `/workflow run` or `candy-code workflow run`, or written by the
model itself as a YAML plan through the `Workflow` tool. Every one of those
doors lints the plan before anything is dispatched. Each stage agent runs the
real tool loop under the session's hook chain and permission gate; a stage
with an `outputSchema` hands in its answer through a validated
`StructuredOutput` tool call. A stage's `agent:` is a label; `preset: <name>`
runs the task as that roster preset (resolved through the same tiers `Task`
uses, the task's own keys winning, a preset's permission mode only
tightening), and `effort:` sets its reasoning effort. See
[`WORKFLOWS.md`](WORKFLOWS.md).

## Not yet available

- `Ctrl+X` `b` is not offered for a nested run — nor is the web client's
  `agents.control` `background`, which is refused for one.

## See also

- [`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md) — the preset format, roster
  precedence, how a grant is enforced.
- [`PERMISSIONS.md`](PERMISSIONS.md#a-sub-agents-mode) — a sub-agent's mode.
- [`CONTEXT.md`](CONTEXT.md) — the context a sub-agent keeps, and when it is
  told to wrap up.
- [`WORKFLOWS.md`](WORKFLOWS.md) — staged pipelines of agents.
- [`SERVER.md`](SERVER.md#sub-agents-workflows-memory-and-todos) — the same
  agents over the server protocol and in the web UI.
- The [README](../README.md#documentation-index) — every other page.
