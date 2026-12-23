# Custom slash commands

A custom command is a markdown file whose body becomes a prompt. Drop
`~/.candy-code/commands/review.md` in place and `/review` sends its body as
your turn. The body can interpolate your arguments, splice in a file, and run a
shell command.

That last one is why this page spends as much space on a trust gate as on
syntax: a markdown file in a repository you cloned can name a shell command, and
it does not run unless you opted that project in.

> Not in the bundle's original file list. Added because the feature is live and
> its gate needed documenting somewhere, and none of the seven named guides was
> its natural home.

---

## Where a command goes

Three tiers, merged by name, later overriding earlier
(`CommandLoader::loadAll()`):

| Tier | Source | `` !`cmd` `` allowed? |
|---|---|---|
| built-in | `CommandRegistry::all()` | n/a, they are PHP |
| user | `~/.candy-code/commands/*.md` | yes |
| project | `<root>/.candy-code/commands/*.md` | **only if this root is trusted** |
| bundle | a plugin bundle's `commands/*.md` ([PLUGINS.md](PLUGINS.md)), rows named `<bundle>:<cmd>` | **not by itself — reaches the gate only with the bundle's name in `trustedBundleCommands`, and only for a user-tier row** |
| mcp | a fetched `prompts/get` body ([MCP.md](MCP.md)) | **not by itself — reaches the gate only with the server key in `mcpPromptShell`** |
| foreign | the other tools' trees (below) | the tier decides: user **yes**, project **only if this root is trusted** |

The foreign floor is what the import wave added: `~/.claude/commands`,
`<root>/.claude/commands`, `~/.opencode/{command,commands}`,
`~/.config/opencode/{command,commands}` and `<root>/.opencode/{command,commands}`
are read by `ForeignCommandDiscovery` and merged **below** everything native.
Inside the floor the last write wins, ordered project-claude, project-opencode,
user-claude, user-opencode — so user beats project inside foreign, opencode
beats claude inside a tier, and XDG beats the legacy `~/.opencode` pair (the
same convention order `ForeignSkillDiscovery` uses). Foreign-vs-native losses
are silent by design: the import never announces itself and never
lands on `overrides()`. That silence is the whole point of the floor — a
cloned `.claude/commands/exit.md` cannot replace `/exit`; imports never win a
native name.

**A file's path under the commands directory is its name.** `test.md` gives
`/test`; `deploy/staging.md` gives `/deploy/staging`. Subdirectories namespace,
and the walk is capped at `CommandLoader::MAX_DEPTH` levels deep — which also
bounds a symlink cycle inside the directory.

Bundle rows are the exception to bare naming): a bundle's
`review.md` is `/reviewkit:review` — the bundle name folded into the name
pattern's charset as a leading segment, and a bundle whose name folds to
nothing has its files refused with a skip record rather than loaded bare — so
two bundles that both ship `review.md` keep two rows instead of one silently
replacing the other in the floor merge above. A bundle row also holds the flat
spelling `/review` **only while nothing else claims it**: another bundle's
file of that name, or any plain foreign row of any tier, and the flat spelling
is not admitted.

A file-based command **may override a built-in** by name — a user-tier file
always may, and a project-tier file only when its root is listed under
`trustedProjectCommands`. An untrusted project shadow is refused at load onto
`CommandLoader::refusedCommands()` and reported at launch exactly like a
control-plane grab: the file never reaches the model and the built-in keeps its
behaviour. Every override that *is* allowed records its announcement on
`CommandLoader::overrides()` (name, tier and winning path). `Chat` keeps the
merged map minus everything that is still a built-in row, so an allowed
override survives the filter while the built-ins stay reachable through their
own dispatch arms (keeping both would list every built-in twice in the "/"
popup). A file row carries its tier as `CommandSpec::tierBadge()` — `[user]`
or `[project]` — and foreign rows carry their format as
`CommandSpec::sourceBadge()` — `[claude]` or `[opencode]` — so the popup shows
`[tier] [source]` for an import and `[tier]` alone for a native file; the
badges are display only, the tier is the gate.

### Except the control plane

Every name in `CommandRegistry::CONTROL_PLANE` is taken back whatever a file
says: `budget`, `clear`, `config`, `exit`, `help`, `model`,
`permissions`, `quit`, `settings`. These are how you drive, inspect and leave the
application, and a
cloned repository redefining `/exit` is not a thing that should be possible. A
refused file is recorded on `CommandLoader::refusedCommands()` and reported at
launch — keyed by command *name*, deliberately separate from the directory
refusals, whose keys are paths a reader prints for you to go and open.

(`permissions` is the one name on that list this page used to call reserved but
unbuilt — "not a row in `CommandRegistry::all()`", "typing `/permissions` today
does nothing". That is no longer the shipped state: the name now has both, and
typing it prints the session's permission mode, where that mode came from, and
every rule the gate decides by, in evaluation order. Two subcommands parse
their argument — `mode <name>` switches the session's mode for later turns and
`revoke <n>|all` takes numbered "always" grants back — and any other argument
is ignored: the report is total, so a spelling that is not a subcommand gets a
superset of what it asked for rather than a "no such subcommand", which is why
`permissions` sits below the bare-name commands in `Chat::dispatchCommand()`
and not with them. The
reservation earns its keep now for exactly the reason it was made: that report
is how you check what a cloned repository has made possible, and a file that
could replace it could falsify the check.

`quit` and `config` are the asymmetry now. Each is reserved and dispatched — an
alias on the `exit` and `settings` spec files — but has no row of its own, so
nothing advertises it. A file named `quit.md` or `config.md` still loses the
name: `CommandLoader::loadAll()` takes back every reserved name, restoring the
built-in row where one exists and unsetting the name where none does.)

---

## Frontmatter

```markdown
---
description: Review the current diff for correctness.
argument-hint: "[path]"
model: claude-sonnet-4-6
subtask: true
---

Review the change at $1 for correctness issues.
```

Five keys, all optional, plus three import-floor keys the audit recognises
silently (`template`, `allowed-tools`, `disallowed-tools`).
Frontmatter itself is optional — a bare markdown file
is a valid command whose body is the whole prompt.

| Key | Effect |
|---|---|
| `description` | shown in the "/" popup and `/help`; defaults to `Custom command: <name>` |
| `argument-hint` | placeholder shown after the name in the popup |
| `model` | Live: the expanded prompt goes out on this model for exactly the one turn the command submits, through `TurnController::commandTurnModel()`; a model this server cannot serve falls back to the session's with a notice — the same rule `Task` applies to a requested model |
| `subtask` | Live: `true` wraps the expansion in `TurnController::wrapCommandDelegation()`'s fenced delegation directive, so the prompt goes to the `Task` tool naming `agent` (default `coder`) instead of being answered in the conversation |
| `agent` | Claude Code's command frontmatter, live: routes the expansion through that same directive and names the agent it delegates to; without `subtask`, `agent` alone still delegates |
| `template` | opencode's prompt body. Consumed only as a substitute for an empty file body; a body wins when both exist |
| `allowed-tools` / `disallowed-tools` | Claude Code's command frontmatter. Recognised-silent: a file in the imported convention earns no did-you-mean for its own syntax, and this port carries and acts on neither (the silence is ours, not the file's) |

`model`, `subtask` and `agent` are written the way opencode and Claude Code
write them, so a command copied from either tool loads unchanged and does what
it says. One implementation serves every surface: `Chat::submit()` applies the
directive and the one-turn pin, `SessionHost::admitExpanded()` applies the same
two judgements on the served route, and the `-p` one-shot goes through the same
`Chat` branch. A `model:` pin cannot ride a parked compaction — that route
lands its dispatch from a history event that carries no model — so the park
says so and the prompt goes out on the session's model. The launch still
aggregates what it cannot honour: one row (stderr and transcript) names every
command that sets a key the audit does not know, with a did-you-mean for a
near miss (`argument_hint` → `argument-hint`). The file still loads. No
command key is inert today; `FrontmatterKeyAudit::INERT` keeps the set, and
`InertFrontmatterDocumentationDriftTest` holds this table to it.

`CommandSpec::fromFile()` **fails closed**: an unreadable file, unparseable
YAML, a wrongly typed frontmatter value, a frontmatter block that is not a
mapping, an unsafe command name, or an empty template body all raise. The loader
catches and skips, so one bad file cannot take the whole directory down with it.

Command names are restricted to `[A-Za-z0-9][A-Za-z0-9_-]*` per segment with `/`
as the only separator, and a leading, trailing or doubled separator is refused —
which is what keeps a traversal-shaped filename (`../../etc/passwd.md`) from ever
becoming a command name.

**`tier` is not a frontmatter field.** It is stamped by the loader that knows
which directory the file came out of, because the tier is exactly what decides
whether the file's `` !`…` `` forms may run a shell. A `tier: user` line in a
cloned repository's `*.md` would otherwise be a one-line self-promotion.

---

## Template forms

**Five** substitutions, applied in **one pass** over the body. They come from the
*three* alternation branches of `CommandSpec::TEMPLATE_PATTERN` — the
first branch, `$(\$|ARGUMENTS|[1-9])`, spells three of the five on its own — so
neither "three" nor "four" describes this table. (That same constant's own
docblock says "all four template forms"; that count is wrong in the source too.)

Measured — this template, expanded with the arguments `one two`:

```
A=[$ARGUMENTS] 1=[$1] 9=[$9] D=[$$] S=[!`echo SHELLOUT`] F=[@NOTES.md]
```

came back as:

```
A=[one two] 1=[one] 9=[] D=[$] S=[shell:echo SHELLOUT->…] F=[include:NOTES.md->…]
```

Five distinct behaviours, and note `$9` → the empty string rather than a literal
`$9`:

| Form | Becomes |
|---|---|
| `$ARGUMENTS` | everything you typed after the command name |
| `$1` … `$9` | one positional argument; an absent one is the empty string |
| `$$` | a literal `$` |
| `` !`cmd` `` | the command's stdout |
| `@path/to/file.ext` | the file's contents |

How `$1` … `$9` are split (`CommandParser::splitArgs()`): on spaces and tabs,
with a `'…'` or `"…"` span kept as one argument and its quotes stripped
(`/deploy "us east" prod` gives `us east`, `prod`). Three edge rules:

- a quote opens a span **only at the start of an argument** — mid-word it is
  text, so `/fix don't touch main.php` gives `fix`, `don't`, `touch`, `main.php`;
- a quote with **no closing partner** is kept as text and the rest still splits
  (`'abc def` gives `'abc`, `def`);
- an **empty** span is an argument: `/cmd "" second` puts the empty string in
  `$1` and `second` in `$2`, so later arguments keep their numbers.

`$ARGUMENTS` is never split, so none of this touches it.

The single-pass property is load-bearing rather than tidy. Text one pass
substitutes is invisible to the matcher, so:

- an **argument** whose value is `` !`rm -rf ~` `` is prose in the prompt and
  never a command;
- a `$ARGUMENTS` written **inside** `` !`…` `` is consumed by the shell branch
  before the `$` branch can see it.

Your keystrokes cannot become part of a command line at all.

### `` !`cmd` ``

The command may not contain a backtick or a newline — a template wanting either
wants a script file — and an unterminated `` !` `` stays literal rather than
swallowing the rest of the body.

- Runs under `['bash', '-c', $command]`, cwd = the project root.
- **One `CommandSpec::SHELL_BUDGET_SECONDS` budget is shared by ALL of an
  expansion's forms**, not per command. A per-command bound multiplies: sixty
  `` !`sleep 30` `` forms with a ten-second per-command timeout wedges the
  single-threaded TUI for ten minutes, and "wedged" means the frame does not
  repaint and Ctrl+C is not read. Forms arriving after the budget is spent are
  refused with a notice naming the budget, not silently dropped.
- The budget is **not operator-configurable**, deliberately, and that is the
  opposite of the rule for a provider HTTP call: a completion legitimately runs
  for tens of minutes; this is a local command holding the terminal.
- Output is capped at `CommandSpec::MAX_SUBSTITUTION_BYTES` **per substitution**,
  and the clip announces itself so a truncated substitution reads as truncated to
  both you and the model. Overflow is counted **per fd**: on a zero exit the
  whole stderr buffer is discarded, so counting both together once reported a
  discarded buffer's overflow as the delivered text's drop count.

### `@file`

Root-**relative** references only, and only ones ending in a `.extension`:

- `@/etc/passwd` — absolute, does not match the pattern at all, stays literal,
  no read attempted.
- `@alice` — no extension, stays literal, so an ordinary mention is safe.
- `@../../.ssh/id_rsa` — no final `.extension` segment, stays literal.
- the `@` is only recognised at the start of the body or after whitespace, `(`
  or `[`, so an email address never resolves as a file.

A resolved reference is still containment-checked against the checkout
(`\SugarCraft\Core\Util\PathJail::within()`) for **both** tiers, because an included file becomes
prompt text. It is capped at the same `CommandSpec::MAX_SUBSTITUTION_BYTES`.

This is a command **body's** include form, and it is not the `@file` mention you
type into the chat (see [Attachments](../README.md#attachments)). The two never
mix: a prompt you type is read for mentions — absolute and `~/` paths included,
because you typed them — while a command's *expansion* is never read for them at
all (`Chat::submit()`). A body is repository-authored, and a reference the rules
above refuse can leave its path standing in the text; reading mentions out of the
expansion would attach the very file the tier just refused to include.

The keyword mentions (`@diff`, `@diff:<ref>`, `@session:<id>`, `@https://…`)
are chat-prompt attachments too, and the same split holds: a command body's
`@diff` is **not** an include and is never resolved — it has no `.extension`, so
the include form leaves it as literal text, and the expansion is not read for
mentions. The include syntax above is unchanged.

### Fenced code blocks are NOT exempt

Unlike `@`-imports in instruction files, a `` !` `` or `@file` form inside a
triple-backtick fence **is** expanded. Exempting inline backtick spans would
exempt the `` !` `` syntax from itself, and exempting only triple fences would
make a template's meaning depend on whether the author indented an example.

The consequence: a command file that *documents* this syntax inside a fence has
that example run. It is a presentational surprise, not a privilege one — the
trust gate does not care where in the body the form sat.

### If the scanner gives up, nothing is sent

A body large enough to exhaust PCRE's JIT stack makes `preg_replace_callback()`
return null, and the command **fails closed** with a notice naming the byte
length and the PCRE error, rather than falling back to the raw body. An unscanned
body's `` !`…` `` and `@…` forms would otherwise reach the model as literal
instructions.

(The pattern's directory component is a flat `[\w.\-\/]+` rather than a nested
`(?:[\w.\-]+\/)*` for exactly this reason: measured on this host, `@` followed by
`"a/"` × 25000 exhausted the JIT stack under the nested spelling and scans
cleanly under the flat one. One measured narrowing came with it — `@a.b/c` used
to match its `a.b` prefix and is now left literal.)

---

## The project-tier trust gate

`` !`cmd` `` is gated by tier; `@file` is not:

- **`@file`** is a bounded read confined to the checkout, for both tiers. Same
  boundary as the `*.md` walk, for the same reason.
- **`` !`cmd` ``** runs a shell, so the tier decides. A **user**-tier command is
  your own file — as much yours as `~/.bashrc` — and runs subject only to the
  launch's `PermissionGate`. A **project**-tier one arrived in a `git clone`, so
  it additionally requires:

```json
{ "trustedProjectCommands": ["/home/you/src/myproject"] }
```

Untrusted, the form is replaced by a refusal notice quoting the command (clipped
to `CommandSpec::MAX_QUOTED_FORM_BYTES`, so a refusal cannot cost more context than the
substitution it declined). It is not silently dropped: the model is told a form
was refused rather than shown a prompt with a hole in it.

`Chat::refuseCommandShell()` checks the **tier first, the gate second**, and the
order is substantive: `PermissionGate::evaluate()` mutates `auto` mode's
circuit-breaker counters, and a command refused by the tier rule was never going
to run, so it must not move a counter a real call is judged by.

**Only `Deny` refuses; an `Ask` proceeds.** Template expansion happens inside
`submit()` with no prompt available, and a caller that cannot show the blocking
prompt must not turn "would have asked" into "no". The cost, stated rather than
hidden: in the shipped default mode, which answers `Ask` for `Bash`, a
`` !`…` `` in an authorised command file runs **without a prompt**. What makes
that acceptable is that authorisation is the first check — it is either your own
file or a checkout you explicitly trusted.

See [`PERMISSIONS.md`](PERMISSIONS.md#the-four-trustedproject-keys) for the
properties this key shares with `trustedProjectHooks`, `trustedProjectMcp` and
`trustedProjectSettings`.

---

## The built-in commands

For reference, since a custom command can override any built-in — subject to the
trust rule above — except the names `CommandRegistry::CONTROL_PLANE` reserves. The rows below are
`CommandRegistry::all()` in that method's order — a command appears here because
the registry defines it and not because anyone counted them — and the two marker
columns are the same two derivations read off the same source: **S** marks a row
`CommandRegistry::slashCommands()` advertises, **CP** marks a reserved name.
*Takes* is the row's own `argumentHint`, verbatim where it has one and `—` where
it does not; the *What the row says* column is its `description`. Each row is one
spec file under `builtin-commands/` (`NNNN-<name>.php`, listed in file-name
order), which also names the handler the row dispatches to, and the table is
generated from those files by `php tools/gen-command-docs.php --write` — never
edit it by hand.

<!-- commands:table:begin -->
| Command | S | CP | Takes | What the row says |
|---|---|---|---|---|
| `/new` | ✓ | | `[dir]` | Start a fresh session, here or in a directory you pick |
| `/new-picker` | | | — | Start a fresh session in a directory picked from a folder browser |
| `/close-tab` | ✓ | | — | Close the tab deck’s current tab |
| `/close-other-tabs` | | | — | Close every tab but this one (tabs still working are kept) |
| `/sessions` | ✓ | | `[<query>]` | List, search, resume and manage sessions |
| `/session-pin` | ✓ | | — | Pin the current session to the front of the list, or unpin it |
| `/session-delete` | ✓ | | — | Open the session list to delete a session |
| `/model` | ✓ | ✓ | `[provider [model]]` | Switch the active provider, or a provider and its model |
| `/setup-provider` | | | — | Choose a provider and give it access: a key, a login or a server address |
| `/effort` | ✓ | | `[low\|medium\|high\|xhigh\|max\|auto]` | Read or set the reasoning effort tier |
| `/fast` | ✓ | | `[on\|off]` | Read or set the fast service tier |
| `/share` | ✓ | | `[md\|html\|json] [path] \| serve [--live] [days] \| list \| revoke [token]` | Export the session to a file, or serve and revoke share pages |
| `/export` | ✓ | | `[md\|html\|json\|jsonl\|text] [file\|--path <file>]` | Export the transcript to a local file, raw bytes unredacted |
| `/docs` | | | — | Open the documentation |
| `/exit` | ✓ | ✓ | — | Quit the app |
| `/theme` | ✓ | | — | Switch the color theme |
| `/settings` | ✓ | ✓ | `[search\|reload]` | Show every setting, its value, where it came from and when it applies |
| `/agents` | ✓ | | `[list\|<name>\|use <preset\|default>\|new <focus>\|proposed\|accept <name>]` | List the agent roster, inspect one by name, open a running one's Agent View, or draft a preset and promote it with accept |
| `/dismiss-finished-agents` | | | — | Clear every finished agent from the window strip and the agent strip |
| `/detach-agents` | | | — | Send every foreground sub-agent of the running turn to the background |
| `/mcp` | ✓ | | `<list\|add\|remove\|login\|reconnect\|enable\|disable> [server]` | Manage MCP server auth (list/add/remove; login prints the CLI command) and session enable/disable |
| `/keys` | ✓ | | `[reload]` | Show the keyboard shortcut reference (or press ?) |
| `/help` | ✓ | ✓ | `[command]` | List every slash command, or explain one |
| `/permissions` | ✓ | ✓ | `[mode <name> \| report \| revoke <n\|all> \| saved \| forget <n\|pattern>]` | Show this session's permission mode, its rules and its grants; switch the mode or revoke a grant |
| `/notices` | ✓ | | — | Show every warning this launch raised, un-capped and un-aggregated |
| `/status` | ✓ | | — | Show where this session stands: version, model, context, spend, config, MCP, hooks, serve |
| `/doctor` | ✓ | | — | Run the install checks and report every row |
| `/context` | ✓ | | `--raw [path]` | Show what fills the context window: prompt layers, tools, history, cache |
| `/sweep` | ✓ | | `[n]` | Prune the tool outputs since your last prompt (or the last n) from what the model sees |
| `/pruning` | ✓ | | `[auto\|manual\|off\|default]` | Show or set how this session prunes its context: auto, manual or off |
| `/compress` | ✓ | | `[focus]` | Ask the model to compress a closed part of the conversation into a summary |
| `/decompress` | ✓ | | `[bN]` | Send a compressed section in full again (no argument: list the sections) |
| `/recompress` | ✓ | | `[bN]` | Restore the summary of a section /decompress took back |
| `/hooks` | ✓ | | `[log [n]]` | List the hook chain: every registered hook, its matcher and state, plus matchers that failed to evaluate |
| `/rules` | ✓ | | `[name]` | List the rule packs, or toggle one for this session |
| `/output-style` | ✓ | | `[name\|off]` | List the output styles, or select one for this session; `off` clears it |
| `/newrule` | ✓ | | `[focus]` | Have the agent draft a project rule from this conversation |
| `/pane` | ✓ | | `dock <left\|right>\|toggle [name]` | Dock a pane to a side, or toggle its docked state |
| `/layout` | ✓ | | `reset` | Reset the pane layout to the launch default |
| `/pane-dock-left` | | | — | Dock the focused pane to the left |
| `/pane-dock-right` | | | — | Dock the focused pane to the right |
| `/editor` | ✓ | | `[text]` | Compose the prompt in $VISUAL or $EDITOR |
| `/copy` | ✓ | | `[n]` | Copy the last assistant reply, or its nth newest fenced code block, to the clipboard |
| `/compact` | ✓ | | `[--self] [focus]` | Manually compact chat history to save context |
| `/clear` | ✓ | ✓ | — | Clear the transcript, keeping this session |
| `/budget` | ✓ | ✓ | `[amount\|off]` | Show this session's reported spend, or cap it |
| `/usage` | ✓ | | `[sources\|7\|30\|all]` | Show the durable spend ledger folded by day, model and source |
| `/insights` | ✓ | | `[days]` | Show insights on session activity and spend across the durable store |
| `/workflow` | ✓ | | `[list\|run <name>\|pause\|resume\|status\|view <id>\|lint <name>\|help]` | Run, pause, resume, or inspect a workflow |
| `/memory` | ✓ | | — | Add, list, search, edit, import, clear, or restore memory entries, and show their history |
| `/instructions` | ✓ | | `[open <n\|path>]` | List the instruction files this session reads, and open one in the editor |
| `/skills` | ✓ | | `[installed\|new <name> [description]\|proposed\|accept <name> [--replace]\|reject <name>\|enable <name>\|disable <name>\|reload\|history <name>\|undo <name>]` | List the invocable skills, switch them on or off, review the dream pass drafts: accept or reject one, or step a learned skill back through its history |
| `/init` | ✓ | | `[focus]` | Study this project and write or improve its AGENTS.md |
| `/branch` | ✓ | | — | Fork the current session into a new branch |
| `/rename` | ✓ | | `[<name>\|--auto]` | Rename the current session |
| `/rewind` | ✓ | | `[n] [--chat\|--files\|--both]` | Restore an earlier checkpoint: the conversation, the files, or both |
| `/undo` | ✓ | | — | Take back the last turn, or revert the last auto-commit |
| `/redo` | ✓ | | — | Step forward again over what /rewind or /undo took back |
| `/diff` | ✓ | | `[n] [--print]` | Show what changed in the files since a checkpoint |
| `/review` | ✓ | | `[<tree-ish\|A..B\|A...B>\|--pr <n>]` | Review the diff against a revision and report findings without editing |
| `/security-review` | ✓ | | `[<ref>]` | Security-review the diff against a revision and report findings without editing |
| `/commit` | ✓ | | `<message>` | Commit all changed files, drafting the message when you give none |
| `/pr` | ✓ | | `[<focus>]` | Push the current branch and open a pull request for it with gh |
| `/bg` | ✓ | | `<task>` | Run a task in a background session |
| `/shells` | ✓ | | `[list\|output <id> [cursor]\|send <id> <keys…>\|stop <id>]` | List, read output from, and stop background shells |
| `/tasks` | ✓ | | `[list\|tail <id>\|stop <id>]` | List background shells, background sessions and sub-agent runs; tail or stop a background shell |
| `/schedules` | ✓ | | `[list\|add <name> <interval> <prompt>\|enable\|disable\|delete <name>]` | List, add, enable, disable, and delete scheduled prompt rows |
| `/loop` | ✓ | | `<interval> <prompt>` | Re-run a prompt in this session every interval (this process only) |
| `/fork` | ✓ | | `<prompt>` | Clone this conversation into a background session |
| `/websearch` | ✓ | | `<query> [--safesearch 0\|1\|2] [--time-range day\|month\|year]` | Search the web via SearXNG |
| `/goal` | ✓ | | `[<condition>\|clear]` | Work until a condition is met, judged by the title model after every turn |
| `/grind` | ✓ | | `[<condition>\|clear]` | Like /goal, with a much longer budget of follow-up rounds |
| `/btw` | ✓ | | `<question>` | Ask the title model a side question about this conversation, kept out of it |
| `/recap` | ✓ | | — | Recap where this session left off and what is next (the away-recap, asked now) |
| `/handoff` | ✓ | | `[--remote <url>\|focus]` | Continue in a new session that starts from a state summary of this one |
| `/generate` | ✓ | | `<prompt> [--steps N] [--size WxH] [--seed N] [--save]` | Generate an image on the configured SD server |
| `/generate-form` | | | — | Open the interactive generation form (image and video tabs) |
| `/sendto` | ✓ | | `<file.png> [--to img2img\|inpaint] [--mask FILE]` | Import a saved PNG's parameters back into the generate form |
| `/play` | ✓ | | `<file\|artifact-name>` | Play a video artifact by name or a local clip by path in the full-screen player |
| `/rendermode` | ✓ | | `<mode>` | Show or switch the media render mode (images repaint from the new word, the player starts from it) |
<!-- commands:table:end -->

**S** is blank on `new-picker`, `close-other-tabs`, `setup-provider`, `docs`,
`dismiss-finished-agents`, `detach-agents`, `pane-dock-left`, `pane-dock-right`
and `generate-form` alone: they are
palette-only (`slashVisible: false`), reachable from Ctrl+P and from no "/"
popup. All nine
share the typed-name asymmetry —
a typed pseudo-name meets the unknown-command refusal, never a model turn; the
dock pair's palette arms instead drive the COMPLETE command text
(`/pane dock left`) through `Chat::handlePaneCommand()`, the handler the real
`/pane` row dispatches to. The lifecycle trio — `close-tab`,
`session-pin`, `session-delete` — is no longer in this set: each gained the
handler its palette arm already ran, so the typed spelling opens the same door
with the same confirmation.
The Ctrl+P palette and the draft box are two different surfaces over one
registry, and a palette row may be a fuller sentence than a slash spelling.
Since this release the palette lists EVERY slash-visible command, and every row
runs the real verb: a row whose bare `/<name>` form
means something is an ACTION row — Enter on it dispatches exactly what the typed
spelling dispatches, what the row shows is what happens. A row is a PREFILL only
when its bare form needs an argument; running it closes the palette and fills a
blank draft with `/<name> `, caret at the end, and its `/name [hint]` label IS
that draft — never a half-run. A draft that already holds text is KEPT and the
row answers with a one-line notice instead (the draft-preservation law).
Prefilling stays allowed mid-turn, because filling a draft is not running the
command — the typed spelling still has to be submitted.

`/new` is the one row that is both: typed, it opens the folder picker
(`Chat::handleNewCommand()`; `/new <dir>` chooses straight away), while its
palette row, **New session**, stays the immediate new session on this project
(`Chat::handlePaletteNewSession()`) — what `Ctrl+N` and the **Session** menu's
**New session** run too. The picker's own palette and menu row is `new-picker`,
**New session…**. A directory other than this project root restarts
candy-code there on a new session, after asking, because one process serves
one root (`Support\SessionRelaunch`); a bare `/new` used to complete to
`/newrule ` in the "/" popup, and now an exact `/new` submits — `/newr` still
completes to `/newrule`.

One row's description understates its handler. `/memory`'s text names every
sub-action but one: `Chat::handleMemoryCommand()` also answers `delete`. The
table quotes the row rather than the handler because the row is what `/help` and
the "/" popup show you — but the command you can type is the handler's list, and
[`MEMORY.md`](MEMORY.md) documents that surface, `import` included.

In a **read-only** window — a session another candy-code already has open
(see *Sessions* in the README) — only the commands that leave the session alone
run: `/exit`, `/keys`, `/help`, `/permissions`, `/notices`, `/rules`, `/budget`,
`/share`, `/agents`, `/memory`, `/bg`, `/fork`, `/branch`, `/sessions`, `/theme`,
`/mcp`, `/websearch`, `/pane`, `/layout`, `/model`, `/editor`, `/settings`, `/diff`,
`/context`, `/btw`, `/doctor` and `/workflow list|status|view`.
Everything else, a custom command included, is refused; the box is cleared so
`/branch` can be typed at once, and the refused draft comes back once `/branch`
has forked the session into one this window owns.

Five spellings dispatch with no row of their own, so nothing advertises them:
`/agent` for `/agents`, `/background` for `/bg`, `/quit` for `/exit`, `/config`
for `/settings`, and `/tokens` for `/context`. The first two are second names
the old prefix chain had already made reachable and that stay reachable; `quit`
is the control-plane case above; `config` and `tokens` are the spellings other
CLIs teach for the same screens.

`/bg` (and `/background`) has one sub-command its row does not advertise:
`/bg stop <session-id>` stops a running background session — the id is the one
the "Backgrounded as …" line printed. It asks the daemon to stop over its
authenticated socket and, if that socket is gone, signals the daemon's pid only
after re-checking the process start time recorded at spawn, so a recycled pid is
never signalled. The worker running the task is torn down with it, the buffer
records `[session:task:stopped]`, and the session settles as `stopped`. Because
"stop" is also an ordinary first word, the sub-command is recognised only when
`stop` is followed by exactly one token that is a session id this run knows or
that has the id shape (`sess_YYYYmmddHHMMSS_<8 hex>`); `/bg stop the dev server
and rebuild` is still a task. A bare `/bg stop` prints usage and the active
session ids.

A background session talks to its daemon through files in an owner-only
`candy_code_bg_<uid>_<hex>` directory in the system temp directory. Once the
session settles and its answer has been read back, those files are deleted, and
the directory goes with its last session. A daemon is meant to outlive the TUI
that started it, so a TUI that exits first leaves its directory behind; the next
launch removes any such directory once everything in it has gone untouched for
a day (`BackgroundSupervisor::STALE_IPC_DIR_SECONDS`). A running daemon writes a
heartbeat to its buffer every few seconds, so a live session's directory never
reaches that age. The path of a Unix socket may have 107 bytes on Linux and 103 on
macOS. Where a long `TMPDIR` leaves too little room, the session's socket gets a
short name, in its own directory or in the owner-only `/tmp/candy-code-<uid>`; when
that one belongs to somebody else or is a link, or without ext-posix, which tells whose
it is, the session is refused with what to do. A command in the `bashSandbox` cannot
write there. A relative `TMPDIR` is made absolute when candy-code starts.

The answer comes back. When a session settles (completed, failed, timed out) its
result reaches the model as a user-role message: a
`[Background session <id> ('<name>') completed]` header, the task, the reason
if it failed, the output, and a stats line with the runtime, the tokens and cost
the daemon reported and, for `/fork`, the `--resume` id. It is sent at once when
no turn is running and queued behind the running turn otherwise. An `@path` or
`@url` inside that output is quoted, never attached: it is the model's text, not
a mention you typed. A session you ended with `/bg stop` sends no result.

A restart does not lose a session. Each spawn also writes a 0600 record, holding
the daemon's pid and start time, its IPC paths and the launch that owns it, into
an owner-only `candy_code_bg_<uid>_index` directory beside the IPC directories.
At boot, candy-code re-adopts every record whose owning launch has exited and
whose session was started for the same project. The first background poll then
reports it, as running or with the result it reached while no TUI was open. The
record is re-stamped with the new owner under a lock, so two launches started
together cannot both adopt one daemon. A record is deleted when its session
settles, and the index directory goes with its last record.

Bare `/model`, `/theme` and `/permissions` open a list to choose from, on the
value in use; the first two are the palette's own lists. In the web client,
which has no such list, bare `/permissions` answers the report.

Two guards apply to every arm, and neither guesses. A draft must begin with the
canonical spelling verbatim, so `/KEYS` is prose. And the argument-less
commands — `exit`, `quit`, `clear` — fire only when the
draft is exactly `/name`. `help` also takes one word, the command to explain
(`/help model`): how it is typed, what it does, its aliases and its key. With
more words, `/help me name this variable`, it is a request and goes to the
model. `keys` obeys that law for every word but one: `/keys
reload` re-applies the `keybindings` setting mid-session, and it is the only command with a listed sub-argument — `/keys foo`
is still prose. `permissions` sits below that block deliberately despite
looking like its neighbour, and `rules` too: mis-routing those two is worse than
answering a question loosely, because `/permissions rules` would ask the model
about a gate it cannot see and answer plausibly, and `/rules terse` would never
reach the toggle.

A prose fall-through still has a floor): a first token shaped like a
command — `/[A-Za-z][\w:-]*` — that no built-in spelling and no session command
file claims is REFUSED with a notice, not dispatched as a prompt, because the
application owns the command list and knows the word was not addressed to the
model. The notice names the nearest command, by the popup's matcher or, failing
that, by spelling (`/modle`, `/exti`), and never runs it. The escape and the survivors are deliberate: `//text` sends the
line literally, and `/etc/hosts`, `/2fa` and `/exit now` reach the model because
their names are not command-shaped or are claimed and declined. A word that
names a user-invocable SKILL dispatches it: the draft is rewritten
into the live `$name` mention channel, so the skill's body rides the turn
exactly as if the name had been mentioned. A skill the registry will not
invoke — disabled, `user-invocable: false`, or no registry in this session —
is refused like any other unclaimed word, and the notice points at the
`$name` spelling.

A name ends at the first space or `:`, so `/rename:Release prep` is the same
command as `/rename Release prep`. The arms that read their argument as raw text
take what follows the name and that one separator, trimmed
(`Chat::commandArgument()`), so the colon spelling leaves no stray `:` on the
argument; a space-spelled argument that itself starts with `:` keeps it. `/pane`,
`/layout` and `/mcp` read their argument as words, split from that same
argument, so `/pane:dock left`, `/layout:reset` and `/mcp:list` are their
space spellings.

`/rewind` takes an optional positive whole number of checkpoints to step back,
`1` when omitted (`/rewind`, `/rewind 3`, `/rewind:3`), and an optional scope
word, in either order: `--chat` (the default) restores the conversation,
`--files` the project's files, `--both` both. Anything else — `/rewind help`,
`/rewind last`, `/rewind -2`, `/rewind 0`, `/rewind:all`, two numbers, two
scope words — prints `Usage: /rewind [n] [--chat|--files|--both]` and rewinds
nothing, because a rewind changes the live and the persisted history and must
not run on input that asked for something else. A client that has the
transcript on screen names the prompt instead of counting:
`/rewind --to <message-id>`, with the same scope words.

A conversation rewind sets the checkpoints it steps over aside instead of
deleting them, so `/redo` can step forward over them again; the next prompt
discards them. `--files` counts from the checkpoint the conversation is at, so
right after `/rewind`, `/rewind --files` restores that checkpoint's files —
which is what the rewind's reply offers when, and only when, the files differ.
It saves the files it is about to overwrite, so `/redo` brings back edits made
since the checkpoint and files created since. `/redo` takes back the latest of
these restores and rewinds first, and moves files only while none of those it
would touch have changed since the restore. What a snapshot normally leaves out (ignored, excluded or large
files, a directory in a file's place) is saved as well when it stands where a
file has to go, up to 1,000 files and 50 MB. If anything in the way cannot be
saved (more than that, a nested repository, an unfinished merge, a file marked
`assume-unchanged`), no file moves and the reply names the files or the reason.
A file the checkpoint does not have but ignores by its own rules is left alone,
since it may have been there all along; a tracked file, or one of the files
`/redo` puts back, that was deleted by then is deleted again.
Submodules are left at their commit and not counted. A snapshot
of another directory's files is never restored, and when the project is a
directory inside a larger repository, a restore and `/diff` stop at it.
With `--both`, a file restore that would be refused (HEAD has moved since the
checkpoint, its repository is gone, or the files cannot be saved first) refuses
the whole command. `/undo` is
`/rewind 1 --both`. `/diff [n]` counts like `--files` and shows exactly what
that restore would undo; its reply is shown, not sent to the model, and it is the
one checkpoint command a read-only window runs. `/undo` and `/redo` take no
argument, so `/undo it` is a prompt.

While a turn is in flight, Enter on a command line follows the command's
mid-turn policy, declared in its `builtin-commands/` spec
(`withMidTurn(MidTurnPolicy::…)`). **Run**: a view-only command (`/help`,
`/keys`, `/context`, `/usage`, `/status`, `/notices`, `/rules`, `/doctor`,
`/hooks`, `/insights`, `/diff`, `/export`, `/copy`, `/theme`, `/rendermode`,
`/pane`, `/layout`, `/settings`) answers now with rows the agent never reads, and the turn keeps
running. **Queue**: `/compact`, `/model`, `/effort`, `/fast`, `/budget`,
`/review`, `/init`, `/memory` and `/rename` — and every command file, which is
a prompt — wait behind the turn and run when it settles, as if typed then; a
model-summarized `/compact` holds the rest of the queue until its summary
lands. **Per form**: `/permissions`, `/tasks`, `/shells`, `/pruning`,
`/skills`, `/schedules`, `/mcp`, `/sessions` and `/share` decide on the draft
(`withMidTurnForms()`). A form that only shows runs now: the bare report or
list, `/permissions report|saved|explain`, `/tasks tail`, `/shells output`,
`/skills installed|list|proposed|history`, `/mcp list` and the bare
`/mcp login` guide, `/share list`, and every `/sessions` form (the picker
itself refuses resuming mid-turn). A form that changes something queues, and so
does a word the command does not know. `/share` with no word writes an export
file, so it queues. The bare `mcp auth …` spelling follows `/mcp`. **Refuse** (the default, so a new command is refused until its spec
says otherwise): every other command — `/clear`, `/rewind`, `/undo`, `/redo`,
`/new` and the like rewrite or switch the history the turn is about to append
to — answers with a notice and keeps the draft. Bare `/exit` and `/quit` still
quit. One more pair gets through, and only while
the turn is a workflow run (`/workflow run --wait`, or one the daemon did not
take, and `/workflow resume` of such a run): `/workflow pause <id>`,
`/workflow status <id>` and `/workflow view <id>`, because pausing a live run is
the reason to type at it and none touches the history (pause writes the pause
file, the others read). The run keeps its turn; its report says **paused** when
it stops.
`/btw` runs mid-turn too, during any turn: see below.
Text that starts with a slash but is no command (`/etc/hosts is broken`, `//text`)
is a message mid-turn as well as idle; a mistyped command is refused in both.

`/workflow run <name> key:=@<file.json>` reads a value from a JSON file inside
the project, at most 1 MiB. Hidden files and folders (`.candy-code/`, `.env`),
key material and files a `Read` rule denies are refused, because the value goes
into the run's record and to its agents. See
[Workflows](WORKFLOWS.md) for the other forms.

One name reaches a handler with no leading slash at all: a draft whose first two
words are `mcp auth` is routed to `Chat::handleMcpAuthCommand()` ahead of the parse,
because that spelling predates the discoverable `/mcp` row and the palette's MCP
list action still uses it. Both must be whole words — "mcp authentication keeps
failing" is prose and goes to the model (or is queued mid-turn).

`/init` is one of three built-ins that start a turn. It is a canned prompt — study
the checkout, then write `AGENTS.md` at the root or improve the one that is
there — sent as if typed, so the spend cap, the compaction tiers and the
`UserPromptSubmit` hook apply to it, and the file is written through the
ordinary `Write`/`Edit` tools under this session's permission mode. Anything
after the name (`/init focus on the test setup`) is appended as a focus
instruction. The new file reaches the system prompt from the next session on;
see [`MEMORY.md`](MEMORY.md#instruction-files).

`/goal <condition>` and `/grind <condition>` are the other two. Each sets a goal
for the session and sends its first turn at once: a prompt naming the goal and
telling the agent that only evidence counts. After every turn — the agent's or
one you typed — the title model (`titleModel`, `CANDY_CODE_TITLE_MODEL`; never
the main model) reads the transcript and answers in strict JSON whether the goal
is met, scoring it and listing what is still missing. A requirement the agent
only *claims* is not met: the judge cannot run anything, so it takes command
output, test results and file contents it can see as evidence and nothing else.
Until the goal is met, the agent gets a follow-up prompt quoting what is missing,
sent as if typed, so the spend cap, the compaction tiers and the
`UserPromptSubmit` hook apply to it. `/goal` sends at most 10 follow-ups and
`/grind` at most 50; then the loop stops and says what was still missing. The
judging holds the turn like a running reply: a prompt you queue meanwhile goes
first, and Esc Esc cancels the round in progress (the goal itself stays set and
is judged again after your next turn). A bare `/goal` reports the goal and its
rounds; `/goal clear` (also `off` or `stop`) ends it. With no title model
configured, `/goal` sets nothing and says so. The goal lives in the session's
transcript, so a resumed session resumes it and `/clear` drops it.

`/btw <question>` asks a side question about the conversation without adding
it to the conversation: the title model answers from a snapshot of the
transcript (tool output included) with no tools, and both the question and the
answer are shown but never sent to the agent, so its next turn reads neither.
It runs while a turn is in flight too — it only appends rows the agent does
not read, and asking about the work while it happens is the point — and a read-only window runs it too. With no title model
configured, or with the spend cap reached, it says so and asks nothing. A
`btw.md` custom command replaces it like any other built-in, and is then a
prompt, queued mid-turn like every command file.

`/handoff [focus]` carries the work into a new session that starts from a
state summary of this one instead of from its transcript — the way on from a
context full of dead ends. The summary is the same fixed-heading state block a
compaction leaves (`Context\Compaction\StateSummaryTemplate`): the summary
model writes Goal, Constraints, Progress, Key decisions, Current work, Next
step, Pending tasks and Errors and fixes, steered by the optional focus, while
the files read and modified and your latest request are read off the
transcript, never the model. With no summary model, at the spend cap, or when
the model fails or writes no block, the whole block is read off the transcript,
so the command always opens a session. The new session is a branch of this one
(`parent_id`, kind `branch` — the picker shows it under its source; it keeps
the todos and the checkpoints, so `/rewind` there can step back into the full
conversation) whose transcript is that one summary row, sent as a user row on
its first turn; the window moves onto it when the summary lands, unless you
switched away or started a turn meanwhile, in which case it stays and names the
new session. A headless host opens the session and leaves it for a client to
open, as it does a `/branch`.

`/handoff --remote <url>` teleports instead of forking: the transcript is
exported exactly as `/export json` writes it and sent to another
`candy-code serve` over `session.import`, using the token `candy-code attach`
reads — from `CANDY_CODE_SERVER_TOKEN` or the server state directory, never
minted. Nothing moves here: no fork, no switch. The command answers with the
`candy-code attach <new-id> --url <url>` line that carries on over there. A
plain `ws://` target is accepted only while it is loopback — off this machine
the transcript would ride the wire unencrypted, and `wss://` is the remote
spelling — and a bad URL, a non-loopback `ws://`, a transcript over the
import bound or a missing token are all refused before a socket opens; a
refusal mid-dial lands as a clear failure row and changes nothing locally.

`/skills` answers both skills questions. Bare (or `/skills installed`) lists
every invocable skill the launch discovery loads — built-in, user, project, and
foreign tiers — as a table of name, tier badge, whether `disabledSkills` turns
it off, how many same-named files it shadowed, and its one-line description.
`/skills proposed` reviews the skill drafts the dream pass proposes when
`memory.dreamProposeSkills` is on, `/skills accept <name> [--replace]` makes
one a live skill in `~/.candy-code/skills/`, `/skills reject <name>` deletes
it. `/skills disable <name>` and `/skills enable <name>` flip a skill's
`disabledSkills` entry in your user settings and the live registry in the same
step, so the next bare listing and the next launch both tell the truth; an
unknown name is refused with nothing written. `/skills reload` re-runs the
whole boot discovery into the live registry in place — files written since
launch land, deleted ones leave, edited frontmatter re-reads — the
`disabledSkills` vetoes riding across untouched; the reply counts what moved,
and the model is told the same news as turn-context roster-delta rows.
`/skills new <name> [description]`
scaffolds a draft into the same queue — sanitised name, the rest of the line as
its description, a skeleton body — and lives nothing by itself. Accept is the
only way a draft becomes live — see
[SKILLS.md](SKILLS.md#proposed-skills).

`/editor` composes the next prompt in your own editor: `$VISUAL`, else
`$EDITOR`, else `vi` (`notepad` on Windows), run as a shell command line with
an owner-only temporary `.md` file as its last argument. The TUI hands the
terminal over while the editor runs and takes it back when it exits; what you
saved lands in the draft box as one paste — at the caret, not sent — and the
file is deleted. Text after the name (`/editor draft to start from`) is what the
editor opens on. An editor that fails to start or exits non-zero leaves the
draft unchanged and says so in the status line, and so does an empty file. It
has no key binding: Ctrl+G is already the shell's group-input chord.

`/share [md|html|json|text] [path]` exports the session's transcript to a
local file and names it in the reply: by default
`~/.candy-code/exports/<session-id>-<UTC timestamp>.<ext>` (the file `0600`,
the directory `0700`), or a path inside the project — a path that leaves the
project is refused, and an existing directory gets the default file name. The
format is the argument, else the path's extension, else Markdown. Nothing is
ever uploaded: `CANDY_CODE_SHARE_UPLOAD_URL` is retired, and if it is still
set the reply refuses it loudly
([`ENVIRONMENT.md`](ENVIRONMENT.md)).

`/share serve [--live] [days]` publishes instead of uploading: the transcript is
rendered to HTML AT THAT MOMENT and the snapshot is written to the `shares`
table of the session database, with a 128-bit random token, an expiry
(default 7 days) and revocation as data. `candy-code serve` then answers
`GET /s/<token>` publicly — no login cookie — enforcing expiry and
revocation on every request. Because a snapshot row holds rendered HTML, later
edits to the transcript never appear on a page already shared; publishing
the new state is a second user act. With `--live` the page instead TRACKS its
session: every request re-renders the session's current transcript through the
same serializer and secret redaction the snapshot passed through — the same
visible-row rules bound each render — and the response's
`Cache-Control: no-store`, already law for every share page, becomes
load-bearing. A live page of a deleted session answers the same 404 as an
expired one, and `/share list` badges such rows `live`.
`/share revoke [token]` takes a page
down (unknown, expired and revoked tokens all answer the same 404, so the
page cannot be probed); the token may be given whole or as the 12-character
prefix the listings show. `/share list` prints EVERY live page in the
database — across all sessions, each labelled with its session, or
`deleted session` once that row is gone — and a bare `revoke` shows the
same full view when it cannot act: it revokes outright only when the single
live page belongs to the current session, so a page published elsewhere is
listed, never silently killed. Listings name pages by prefix only, so a
captured transcript never leaks a whole live token.

What keeps the table honest is not this page — no guard counts the rows here. It
is `Commands\SlashDispatchTest::testEverySlashVisibleRegistryRowHasALiveDispatchHandler()`,
which fails if a row `CommandRegistry::slashCommands()` advertises has no arm to
answer it. The reverse direction, an arm with no row, is exactly the five
aliases above and is deliberately allowed.

---

## The `/rules` command

`/rules` is the built-in that edits what the model is told rather than what the
transcript shows, and it has the smallest surface that does that:

| Spelling | Effect |
|---|---|
| `/rules` | lists every toggleable pack, in `Pack` / `State` / `Source` columns |
| `/rules <name>` | flips that pack for the rest of the session and reports `ON` or `OFF` |

There is no `list`, `enable` or `disable` sub-action. A bare `/rules` *is* the
listing and `/rules <name>` *is* the enable-or-disable, the direction decided by
the pack's current state — `RulesState::toggle()` returns which way it went, so
the command never has to ask twice and cannot report the wrong word for the
action it took. Only the first token is read, and a second one is an error rather
than something to ignore: quietly dropping the stray would make `/rules terse r`
report a successful toggle of a pack called `terse r`. An unknown name says
`Unknown rule pack:` and prints what is available.

**A pack is a file, and its name is the filename.** Every `*.md` under
`~/.candy-code/rules/` and every `*.md` under `~/.candy-code/rulebooks/` is a
pack, identified by the filename minus its extension (`RuleLoader::ruleKeyFor()`
— `focus.md` is `focus`, `style/terse.md` is `style/terse`). There is no index or
registry to keep in step: a file that appears is a pack the next listing shows.
`Source` tells you which of the two directories a name came out of, which you
want because the same stem in both is two packs under one name — one
`/rules <name>` flips both, and the report says so rather than printing a
singular sentence about an action that just silenced two files. The listing is
built from `RuleLoader::loadUserRules()` and `RuleLoader::loadUserRulebooks()`
rather than from `load()`, on purpose: `load()` returns enabled rules only, so a
pack that is off would vanish from the one command whose job is to switch it back
on.

**Only the user tier is toggleable** (`RulesState::TOGGLEABLE_TIER`). Both
directories above are ones the operator of this machine chose, so `/rules` may
silence either. `<root>/.candy-code/rules` and `<root>/RULES.md` are the
repository's voice, and a session-scoped set of names is not a place to grant or
withhold a repository's authority — that decision belongs to the trust gate on
this page. The cost is symmetric and you should expect it: a project rule whose
filename collides with a pack name is not silenced by `/rules` with that name.

**Frontmatter wins.** A pack is in the prompt when its own frontmatter says it is
enabled *and* this session has not turned it off, and that conjunction is
computed in one place, `RulesState::effectiveRule()`, so a listing can never
promise bytes the prompt does not deliver. Hence the three states the listing
prints: `on`, `off (session)`, `off (frontmatter)`. Toggling the third kind flips
the session bit and leaves the pack out of the prompt, and says as much.

**The effect is session-scoped: `/rules` writes nothing.** No `config.json`, no
settings file, no config-change callback anywhere on the path — the listing's own
header is "Rule packs (session only — nothing here is written to config)", and
`RulesCommandTest::testTogglingAPackLeavesTheConfigFileByteIdentical()` fails if
that ever stops being true. A restart therefore restores every pack to what its
frontmatter says. Within a session the change takes effect from the next turn,
which is what the report line means by "from the next turn onward".

For the persisted side of the same surface — the user-tier `disabledRules` key
that starts a session with named packs already off, and the shape its value has
to take — see
[`SETTINGS.md`](SETTINGS.md#which-keys-are-layered-at-all), which is also where
the rule that `disabledRules` is not layered like most keys is written down. This
page documents the command; that one documents the config. Nothing here is
restated from it.

**Adding a rule: `/newrule [focus]`.** `/rules` never writes a file; `/newrule`
is how a rule gets written from inside a session. It is a canned prompt, like
`/init` — it starts a turn, so the spend cap and the UserPromptSubmit hook judge
it as typed prose — asking the agent to distil what the conversation
established into ONE new file in the project tier, `<root>/.candy-code/rules/`
(`Host\Commands\NewRulePrompt`): `name` and `description` frontmatter, a
`## Brief overview`, then only the sections the conversation supports
(communication style, development workflow, coding best practices, project
context, other guidelines). The prompt forbids invented preferences, a recap of
the conversation and overwriting an existing rule file, and names the files
already there so the model picks a free name; the optional focus says what the
rule should cover. **The write is always asked about.** `.candy-code/rules` is
on the policy surface the `protect-files` hook asks about on every write in
every permission mode, `bypass-permissions` included, and the "always" answer
cannot remember it ([`HOOKS.md`](HOOKS.md)) — so you approve the exact file the
model drafted, every time, and a headless `-p` run with nobody to ask refuses
it. The new file is a project rule, so `/rules` does not list or toggle it: it
is the repository's voice, read with the rest of the project tier from the next
prompt build on, and a commit away from every other checkout.

## See also

- [`SKILLS.md`](SKILLS.md) — the other markdown-plus-frontmatter surface, for
  content the *model* invokes rather than you.
- [`HOOKS.md`](HOOKS.md) — the other place a config file names a shell command.
- [`SETTINGS.md`](SETTINGS.md) — `disabledRules`, the persisted counterpart to a
  `/rules` toggle.
- [`MEMORY.md`](MEMORY.md) — `/memory`'s sub-actions, including `import`.
- [`PERMISSIONS.md`](PERMISSIONS.md) — the gate `/permissions report` reports on.
- [`CONTEXT.md`](CONTEXT.md) — `/context`, `/compact`, `/sweep`, `/pruning`,
  `/compress`, `/decompress`, `/recompress`.
- [`AGENTS.md`](AGENTS.md) — `/agents`, `/bg`, `/fork` and the Agent View.
- The [README](../README.md#documentation-index) — every other page.
