# Background work

candy-code runs work in the background in two different ways. They use different
machinery and answer to different commands, so check which one you need:

| | Background **shells** | Background **sessions** |
|---|---|---|
| What it is | One shell command, running detached while the agent carries on | A separate candy-code process that runs a task to completion |
| Started by | The model, with `Bash` and `run_in_background: true` | You, with `/bg <task>` |
| Read or stop with | `ShellOutput`, `ShellSend`, `ShellStop` (model); `/shells`, `/tasks` (you) | `/bg stop <id>`; `/tasks` lists them |
| Lives until | Its command exits, the 30-minute lifetime wall, or the launch ends | The task finishes or you stop it |
| Ownership | Rows are tagged with the session that started them | Tracked by the background supervisor |

`PtyRun` is neither. It drives a terminal program in the foreground, step by step,
and returns when its script ends. It is covered in the tool catalog, not on this page.

## Background shells

### Start one

The model starts a shell by calling `Bash` with `run_in_background: true`. The call
returns at once with a `shell_id` such as `sh-1a2b3c4d`, and the command keeps running.

```text
Bash(command: "npm run dev", run_in_background: true, lifetime_seconds: 3600)
  -> shell_id sh-1a2b3c4d
```

- `lifetime_seconds` sets how long the shell may live before it and its whole process
  group are killed. The default is 1800 (30 minutes). The value is clamped to 60–21600
  seconds. A shell cannot outlive its wall. To keep one longer, restart it with a
  larger value.
- Add `interactive: true` to start a live terminal (80×24) that can be typed into.
  The model then drives it with `ShellSend`.
- Each launch tracks at most 64 shell rows, settled ones included. A `run_in_background`
  call beyond that is refused with the cap in its error text. The cap counts table
  rows, not live processes, so a settled shell still uses a slot for this launch.

### Read, type, stop

| Tool | Slash form | What it does |
|---|---|---|
| `ShellOutput` | `/shells output <id> [cursor]` | Returns the output written since `cursor`. Each answer ends with a `[cursor: <stdout>.<stderr>]` token. Pass that token back to read only the new bytes |
| `ShellSend` | `/shells send <id> <keys…>` | Types keys into an interactive shell. The keys use the same grammar as `PtyRun` (`<Enter>`, `<C-c>`, `<Up>`, `\xHH`). The decoded bytes are capped at 4096 |
| `ShellStop` | `/shells stop <id>` | Stops the shell. It sends TERM to the process group, waits 2 seconds, then sends KILL |
| — | `/shells` or `/shells list` | Lists the shells this session can see |
| — | `/tasks`, `/tasks tail <id>`, `/tasks stop <id>` | One list of background shells, background sessions and sub-agent runs. `tail` and `stop` work on shells only |

Reads are bounded. One `ShellOutput` returns 64 KiB by default and at most 256 KiB
(`max_bytes` tunes this within that range). When a fresh read finds more output than
the budget, it returns the newest bytes and says how many older bytes it skipped.
Once you thread a cursor, the read is pagination. Every byte is delivered, in order,
across as many calls as it takes.

Output goes to files, not pipes. Each shell's stdout and stderr are capped at 64 MiB
per stream. When a stream reaches the cap, its recorder is stopped. The shell's exit
code then reads 153 when the writer itself carried the signal, and `ShellOutput`
reports `output limit exceeded` from the size of the file either way.

### When a shell ends

In the terminal UI, the session that started a shell is told when the shell ends,
so the model does not have to sleep or poll for it. On the first background poll
(every 2 seconds) after the shell exits with no turn running, two things happen:

- A notice row appears in the transcript, such as
  `Background shell sh-1a2b3c4d ('Run the test suite') exited with code 0.`
  A shell killed at its lifetime wall, or one whose exit code could not be read,
  says so instead.
- The model gets a message with the exit code, the last 1500 bytes of stdout and
  stderr, each stream's full size, and the `ShellOutput` call that reads the rest.
  The message starts a turn. Shells that end on the same poll share one message,
  and so does a background session that settles on that poll.

A shell that ends while a turn is running is announced after that turn ends. A
turn usually runs in a forked process, and the shells it started or stopped reach the
launch's shell table only when it settles, so announcing earlier could report a
shell the model stopped itself as an exit.

A shell stopped with `ShellStop`, `/shells stop` or `/tasks stop` is not announced,
because whoever stopped it already knows. That holds even when the
turn that stopped it was cancelled or crashed before it finished, because a stop also
leaves a `<id>.stopped` marker beside the shell's output files. Only the session that started a shell is
told about it; a shell started before any session was bound is never announced.

The announcement needs the terminal UI's background poll. A headless run (`-p`),
`serve`, and sub-agent sessions have no poll, so nothing is announced there, and
`Bash` does not promise it. A shell started in a parked tab is announced when that
tab is in the foreground again. Under the spend cap the message waits in the queue
like any other queued prompt.

### Who can see a shell

A shell is tagged with the session that started it. Reads and stops from another
session get the same answer as an unknown id, so one session cannot list or stop
another's shells. Shells started before any session was bound are visible to every
session. `/shells` and `/tasks` show your session's shells and the untagged ones.

### Where the files live

Shell output is written to `~/.candy-code/shells/<session>/`. The directory is
created with mode 0700, and each file is 0600. Each shell has an `<id>.exit` file,
written last, which marks the shell as settled. Files for shells the launch no
longer tracks are removed once they have been unchanged for 24 hours.

### When the launch ends

When candy-code exits, every shell that is still running is killed with its process
group. This is the guarantee in `BackgroundShellRegistry::teardown()`. It does not
depend on the parent process staying alive: the wrapper runs the command under
`timeout -s KILL` where the host supports it, so the kernel enforces the lifetime
even after a hard kill of candy-code itself.

A sub-agent or workflow agent that runs in its own process takes its shells with it:
they are killed when that agent finishes, times out or is cancelled, because nobody
could read or stop them afterwards. Shells the launch itself started are not affected.

If candy-code dies without running that teardown, a later launch cleans up after it.
It does so once the dead launch's directory has been quiet for an hour, before it
deletes the files. On Linux it then kills the processes recorded there, but only those
whose own environment names that directory, whose start time fits the record, and that
are still in the shell's session. While any process forked from the dead launch is still
running, nothing in its directory is touched. Other systems delete only the files.

A shell started where a process group cannot be created (no `setsid`, and no
`ext-posix` with `ext-pcntl`, or on Windows) is recorded as not grouped. A stop then
signals only the wrapper's own process, and the stop answer says so. Child processes
the command started can outlive it on those hosts.

## Background sessions

`/bg <task>` hands a task to the background supervisor. The task runs in its own
candy-code process, and the prompt comes back to you immediately. The answer,
which is either a session id or the reason none could be started, arrives as a
separate line when the process is up.

```text
/bg run the test suite and summarize the failures
/bg stop <session-id>
```

- `/bg stop` takes exactly one token that the supervisor knows, or one shaped like its
  ids. Anything else after `/bg` is read as a task. A bare `/bg stop` prints usage and
  the ids that are active.
- Workflow runs dispatched by the `Workflow` tool share this daemon. The
  `workflow.background` setting decides whether a call that names no `background`
  runs here; the call's own argument outranks the setting. `/workflow run` of a
  YAML workflow follows it too, and its `--wait` outranks it. A dispatched run keeps
  its resume id, and the `Subagents` tool lists it (with its stage progress),
  waits on it and cancels it back to a resumable stop — from any turn, because
  it reads the daemon's session index rather than one process's memory.
- Stopping a dispatched workflow run is a pause, not a silent death: `/bg stop`,
  `Subagents` cancel and `/workflow pause <runId>` all leave a
  `[session:task:stopped]` line in the session tail naming the run and the
  `resumeFrom` id that continues it, and the processes the run's worker started
  (forked stage agents, their commands) are stopped with it. A run that a token
  budget paused settles the same way, stopped and resumable. While the run is
  live, the launching session also sees it in the agent strip, the `wf` status
  chip and the `Workflow runs:` group of `/tasks`, with the stage it is on, and
  can open it to read and message its steps ([`AGENTS.md`](AGENTS.md#a-workflow-run));
  that progress comes from the run's journal, read in bounded slices on the
  background poll, never while painting.
- A dispatched workflow run's summary names its full report,
  `<workflows dir>/.running/<runId>.report.md`. The run has no wall-clock bound
  of its own; each stage agent is held to its stage's timeout.
- A call of a background session that needs approval is put to you by the terminal
  or the server that started it, with the answers it would have in the turn. What you
  allowed for the session answers the calls it covers in its background runs in the
  same directory, and an "always" given to one holds for the others too. With no
  terminal or server open to answer in time the call is refused, so set your
  permission rules before you leave a run alone.
- A background session, a `/bg` task as well as a workflow run or a background `Task`,
  reads the settings of the launch that started it: the file `--config` named (its
  provider, permission mode and rules, not those of `~/.candy-code/config.json`), and
  `--restricted`, `--safe-mode`, `--incognito`, `--model`, `--max-cost` and `--max-turns`
  when they were given; an agent or a run that names a model of its own keeps that one.
  A file that is gone by then ends the session before anything runs. Work handed over by the session, a workflow
  run, its resume or a `Task`, starts in the mode the session is in at that moment,
  however it was launched; on a server, never in a wider one than the server admitted
  it with
  ([`PERMISSIONS.md`](PERMISSIONS.md#a-sub-agents-mode)).
- `/fork` shares the spawn path, and `/bg` has no argument-less form. An empty `/bg`
  prints usage. It does not background the live conversation.
- While it works, a `/bg` or `/fork` session is in the agent strip as `bg` or
  `fork`. Its Agent View shows its tool calls and replies, and what you type there
  reaches it at its next step ([`AGENTS.md`](AGENTS.md#background-runs)).
- The supervisor keeps each session's socket, buffer and secret token in a per-process
  directory under the system temporary directory, created 0700. Its heartbeats mark a
  session that has stopped responding as stalled.
- A session that ends (completed, failed, stopped or timed out) stays in the Agents
  pane and the other agents lists for `agentListLingerSeconds` (10 s by default), then
  leaves them; it no longer counts toward the status bar's background figure.
- A timed-out session has ended, like a completed one. `/tasks` lists it as ended,
  with its final status, until the supervisor drops it; the `Subagents` tool lists it
  as settled. Neither lists it as running, and a bare `/bg stop` never offers it.
- Once its result has been handed to the agent, an ended session stays in memory for an
  hour, so `bg.list` and `bg.output` can still read it (and `/tasks` still lists a
  timed-out one), then the supervisor drops it. Past 64 such sessions the oldest go
  first, though never one an agents list still shows inside its linger. A result
  still waiting, such as one held for `bg.inject`, keeps its session until it is
  handed over.

## Related

- [TROUBLESHOOTING.md](TROUBLESHOOTING.md): a shell that will not start, or one that
  reports `output limit exceeded`.
- [PERMISSIONS.md](PERMISSIONS.md): the rules a background session runs under.
- [GC.md](GC.md): reclaiming disk from sessions, separate from the shell files above.
- [ENVIRONMENT.md](ENVIRONMENT.md): `CANDY_CODE_BACKGROUND` sets the terminal colour
  background. It has nothing to do with background work.
