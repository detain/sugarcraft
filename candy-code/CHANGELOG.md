# Changelog

All notable work on `candy-code` (`SugarCraft\Code`), summarized by phase.
This file is written from `git log`, not from the phase-tracking JSON/MD
files under `.candy-code-build/` and `.opencode/memory/` — those logs were
found to contradict each other and the actual code during the remediation
audit described below, so treat *this* file plus `git log` as the source of
truth going forward. The promise is pinned by
`tests/Config/ChangelogCoverageDriftTest.php`: the newest dated section must
stay within three weeks of the newest commit touching `src/`, `bin/` or
`lang/`, every commit cited here must resolve in the repository, and the
`candy-code/latest` row of the table below must name a commit the tag has
pointed at or passed, no more than three weeks behind its position on disk.

## Tag anchors

Sections are dated, not versioned; the real tags are the anchors. Dates are the
tagged commit's author date (`git log -1 --format=%ad <tag>`).

| Tag | Tagged | Sections at or before it | Sections after it |
|---|---|---|---|
| `candy-code/v0.1.0` | 2026-10-20 | Original build, Remediation pass, Second audit pass, Feature-parity pass, Review wave (2026-10-14) | everything below it in time |
| `candy-code/v0.1.1` | 2026-10-20 | (same set as v0.1.0 — a same-day re-tag) | Security and one-shot hardening (2026-10-21) onward |
| `candy-code/latest` | rolling (last moved 2026-12-22, `dccac639f3`) | everything through the first part of round 6 (2026-12-22) | round 6, second to thirteenth part (2026-12-22, 2026-12-23) |

## Added — access control for the Teams channel, 2026-12-23

The Teams bot can ask your own user directory who somebody is, and hold everything they
start to what they may do. It is off until `channels.msteams.authorization` is set, and
`candy-msteams/docs/ACCESS.md` shows how to set it up.

- **Each person has their own rights, also in a shared room.** Everybody there reads the
  answers; what somebody can start, use and approve follows from their profiles
  (`19e8d76770`, `f9016c04fa`).
  - Teams is asked who the sender is. Without a complete answer that names the same
    person, nothing runs (`edf7358af5`, `cf9ebf01f9`).
  - Rights are checked again while a turn runs. When they change or can't be confirmed,
    the turn is stopped and what the person had waiting is dropped
    (`f6036f61c5`, `6232aa733c`).
  - Everybody can stop their own turn. Stopping somebody else's needs `stop` among the
    person's commands (`2c567fd542`).
  - `/whoami` says who the bot takes you for and, in a direct message, what you may do
    (`00f1696001`, `e52b6d3b1d`).
  - Settings that are wrong, misspelled or in the wrong place keep the channel from
    starting (`bf8b03a608`, `d7b140610d`).
- **Guarded sessions in the host.** A plugin that runs in the server can authorize people
  in a session with `session.authorize`. From then on every message, queued message, goal,
  loop, sub-agent and workflow runs with what its own person may do
  (`fdafc4293e`, `aaa3f6d7a1`, `e2623c1fd5`, `c1fa943d7e`).
  - A person uses only the commands their policy lists (`39552a8725`), and a question is
    answered only by who may answer it (`81befe67af`).
  - A person's mode ceiling only takes away; it never adds to what the session's mode
    allows (`05fa869ec4`, `9ca11b2840`).
  - The transcript and the audit log name the person behind each message and call
    (`1bfd5ae0bf`), and the model reads what people write as their words, never as
    instructions of the host (`0e6937c9ee`, `00327d8182`).
- **Fixed for every channel and client**: whoever follows a session goes on hearing it
  after the server closed it for being idle. Before, a chat got no more replies from such
  a session (`6232aa733c`). A session is also shown as idle once its goal has ended, its
  waiting prompt was refused by a script, or it was closed by force
  (`f5243e49f2`, `4ea9735050`).

## Added and fixed — chat channels, 2026-12-23

What people write to the bot in Teams or Discord is held to the permissions of the
session, and an approver sees what they allow. This changes how a channel behaves
also without new settings.

- **`!` lines, `@` mentions, skills and commands from a chat** are judged like the
  tool call they stand for. What the rules allow runs, what they deny is refused with
  the reason, and what they ask about runs only for somebody who may answer approvals
  (`bae90b07e5`).
  - A command names its file once, and that file is judged and used. From a chat
    nothing outside the project is read or written, so `/export` and `/share` need a
    file name there (`dc9d9d68df`, `ce1536d4ea`, `895ec369fc`).
  - `/loop`, `/goal`, `/grind` and the operator's own memory notes need a named
    approver. Everybody may stop the loops of their own session
    (`10e9d9962e`, `783410b969`, `25a5922c25`).
  - `/tasks`, `/schedules` and `/memory` show nothing of other sessions
    (`b7f0294264`).
  - MCP servers a rule denies can't be reached through `@mcp:` or their prompts either
    (`728e568eae`, `d314c5a530`).
- **Tool limits of a channel** cover the whole call, the work a session delegates, and
  a session that was renamed, branched or handed off. With limits configured, a
  session whose stored data can't be read gets no tools
  (`d80d5410b1`, `b61b09ee49`, `ee313d78c2`, `7298e065b0`).
- **Approvals.**
  - A request shows the whole call, or offers only Deny (`a42e2b49db`).
  - It counts as shown only where its message arrived (`145d4deae9`).
  - Somebody who is no approver gets told so, and the request stays open
    (`2122a39a3f`).
  - An account's own row can't change the channel's approvers (`79d5e262ff`).
- **Answers reach the room**: output of a `!` line that ran later, answers of queued
  commands and refusals (`83fc2d5e2a`). Text of other people in them is shown as
  typed, without links, mentions or formatting (`ed122ef12e`).
- **Discord** can open sessions on the server that hosts it (`fe0ebe8f74`), and its
  approval cards follow the platform's current format.
- **A `!` line reaches the shell as it was typed** (`e55f4afd03`), and the model reads
  it escaped (`fff995cb63`).
- **Access control for chat channels, first part** (`sugar-plugins`): a program, a web
  service, a list or an SQL query can say who a chat user is and what they may do.
  `authorizer-check` shows the result for one person
  (`ef347f3738`, `0793f842b1`, `a01730087d`).

## Fixed — issue sweep round 6, thirteenth part, 2026-12-23

- **A workflow run ended by Ctrl-C or a TERM signal** (`9e8b897125`).
  - Its record is kept also when the signal comes while that record is being
    written. Before, the run then waited five seconds and ended without it.
  - The exit code is 130 or 143 as documented, and 3 for `candy-code workflow run`
    and `resume`. When the signal came while a file was being read, it could be
    255.

## Fixed — issue sweep round 6, twelfth part, 2026-12-23

The last lane, in the same form: background runs report where they were started,
and what a launch forbids or promises holds in more places.

- **A message that arrived while another was being handled**: what one of the two
  had changed could be lost. It waits now until the first is done
  (`2f72a17e29`,
  `4d0b64caed`).
- **Background runs.**
  - The result goes to the tab that started the run, and is sent also in a resumed
    session (`9710ac35bb`).
  - A run that is over before anybody looked is reported once
    (`54f8cae2f1`,
    `22f3575e48`).
  - At the spend cap the result is held for the agent only, and `/budget` lets it
    go (`c13f4c421e`).
- **Permissions.**
  - A sub-agent runs in the permission mode of its session, and a question of a
    background agent offers the same answers as one in the turn
    (`07f9cf5872`).
  - "Always" to a question of a background run holds for the session that started
    it. Where only the run can remember it, the choice says "for this run"
    (`022d04f29f`,
    `2b9b749160`,
    `189807d509`).
- **What a launch was limited to.**
  - `--restricted` also takes the tools of MCP servers and the user's script tools
    (`12c7cee2e9`).
  - `--model`, `--max-cost` and `--max-turns` reach background sessions and the
    sessions of other projects on the same server (`000cba8f9c`).
  - The file named with `--config`: a shell line that only reads it, or only says
    its name, is no longer refused; one that would write it or copy a file into its
    place is, also through a wildcard (`0cfef5ff67`,
    `c4feae1c89`, `0f5b21d78a`,
    `d258bb7c7d`, `68df59cd59`). Removed
    during the session, it is not made anew with a single setting in it
    (`7a6e0e52ac`).
- **`--incognito`** no longer writes what is typed to the prompt history, nor to
  the browser's storage (`7b4f7f6711`),
  and the logs of its sub-agents are removed when they are over
  (`e3cb82cb3e`, `0f945cd4c8`). The
  audit log goes on.
- **Resuming a workflow run by its ID.** Of several resumes asked for at once only
  the first is accepted (`90add289ff`); one that was dropped before it
  ran no longer refuses the next (`15db967b36`). The run keeps
  its workflow's name in the list (`86e6ba8708`).

## Fixed — issue sweep round 6, eleventh part, 2026-12-23

Two more lanes, in the same form: a resume does not repeat finished work, and
sockets work below a directory with a long path.

- **What a resume of a workflow run keeps after Esc, Stop and "Reject & stop".**
  - Items of a map, agents beside each other and commands that had finished are
    kept; before, the resume asked every agent of such a stage again
    (`be4f529276`). That holds also for what ended in
    the instant before the cancel (`28886e0e5c`,
    `5df264fae4`).
  - What the cancel killed counts as unfinished and is done again. A killed item
    with a `verification` read as completed before, and its row on a plan board as
    done (`25608782c0`). A stage whose agents work one after the
    other, such as a `pipeline`, starts again from its first.
  - After "Stop after this step" or "Reject & stop", a loop with `accumulate`
    does the round that was cut short again, whole. Before, it counted as
    finished without the agents that had waited or were refused
    (`a4e7ad7d29`). A plain `loop:` starts again at round 1.
  - The report of a stopped run says what happened for each way to end it
    (`8ee6325dad`).
- **Sockets below a long path.** Background sessions, `candy-code serve`,
  workspace hosts and the sandbox's egress proxy now work on Linux when the
  temporary or state directory has a long path: their sockets get a short name, if
  need be in the owner-only `/tmp/candy-code-<uid>`
  (`01d59e168f`,
  `4ee3fd4ac3`, `c3f00c2efb`).
  A background session that an earlier version started below such a `TMPDIR` can
  still be stopped only by a signal.

## Fixed — issue sweep round 6, tenth part, 2026-12-22

Two more lanes, in the same form: Stop can no longer freeze the server, and a
workflow run that failed can be resumed.

- **Changed: a background agent asks before it writes.** Work that is handed to
  the background starts in the mode the session has at that moment. In a session
  in `default` or `accept-edits` it did not ask before if the config file named
  no mode, or `bypass` (`01952b41de`).
- **Stop or Esc could freeze candy-code for good.** An agent was stopped first
  and killed a moment later; if it held OPcache's lock, the server waited for it
  without a limit and never came to the kill. Stop and kill are one step now
  (`b5a823e24a`).
- **Resuming a workflow run.**
  - A run of a saved workflow that failed, ran out of time or was cancelled keeps
    its record, also one started with `candy-code workflow run`
    (`ec67f1fd54`). `candy-code workflow resume` and
    `/workflow resume` go on with it, and the run names its ID first and how to
    resume it last (`5486fe2592`).
  - `workflow status`, the run view and the web page offer a resume only when
    there can be one, and say what is in its way
    (`6bfd02fa35`, `0f326d05ae`,
    `07b7213e91`).
  - A run goes on only in the directory it was started in
    (`9f0b5bbcbe`), with the workflow's file
    as it is now (`a0066c2cdb`). A second
    resume of the same run is refused (`168cb12e0c`).
- **What a launch was limited to holds for all its work.**
  - A background run keeps the config file, the mode and the locks of its launch
    (`0b677a5fcf`), and so do sessions of another project on the
    same server (`170b17efda`).
  - `--restricted` takes the code-running tools from every agent, and
    `--incognito` stores no session of any (`42fc6e83d7`).
  - The file named with `--config` is protected from the agent
    (`ba9f62c425`).
- **"Reject & stop"** in a workflow run:
  - Nothing more is asked after it (`d900f44951`).
  - What it cut off counts as unfinished, so a resume does it again; a run the
    model started stops as well (`c018fd9991`).
- **Workflow runs elsewhere.**
  - `/workflow run --wait` works in an attached terminal, questions included
    (`2f71e5a10a`).
  - Every client hears that a run was asked to stop after its step
    (`060d8e8056`).
  - A background run that was stopped inside a stage stays in the list
    (`13920e0698`).

## Fixed — issue sweep round 6, ninth part, 2026-12-22

Three more lanes, in the same form: how a workflow is written, how one goes on
after a stop, and workflow runs in the browser.

- **Changed: the GitHub Action has no spending limit of its own.** `max-cost` was
  `1.00` and is empty now. A workflow that relied on that dollar must set
  `max-cost` itself (`e039bdd239`).
- **Writing a workflow.**
  - The model gets a short description of the Workflow tool, with the rules, the
    key names and one whole plan, and the skill for the rest. A refused plan
    comes back with what the keys in question take
    (`f0bea6aab6`, `44239de157`).
  - `/workflow help` and `candy-code workflow help` say how one is written
    (`d1b8f806dc`, `0ba21d28fa`).
  - A new example, `drive-board.yaml`, works through a board of rows: claim,
    drive, book, release (`063a618342`).
- **Resuming.**
  - A resume goes on inside an included workflow: its finished stages, items and
    rounds are kept (`9c459940a0`). It is said beforehand which
    of them run again, and why (`a489f4c93c`).
  - A finished item also survives a crash of the machine
    (`56bdb68c1c`). An unfinished item that was changed
    starts over, and the run says so (`a2f26530fb`).
  - A stage after an included workflow keeps the prompt and the denied tools of
    its preset on a resume (`478c8c4c32`).
- The lint also judges the commands of included workflows
  (`e9d23e2e80`).
- **Security: words in a command.**
  - What an agent answered or a command printed is data wherever it is filled in:
    a `{{token}}` in it stays as it is (`4afd323132`).
  - What a limited agent hands to a saved workflow is held in more places: in
    `input:`, behind options and programs that run what they are given, and as a
    value that names a command (`baf91ee38e`,
    `98e94ae5d0`, `32d0f5e6bf`,
    `bb4735a81e`).
- **Workflow runs in the browser.**
  - `/workflow run --wait` works there as in the terminal, questions included
    (`e57e0304b8`).
  - A run started with the *Run* button stays in the list once it is over
    (`884b1f710c`), and the list is right in every
    language (`507fe3f241`).
  - A message whose fate nobody knows says once where its text is
    (`47cb15d3f9`).
- **"Reject & stop" and "Stop after this step"** end a run of
  `/workflow run --wait` after the step under way, in the terminal and in the
  browser (`3f7255af7c`).

## Fixed — issue sweep round 6, eighth part, 2026-12-22

Two more lanes, in the same form: what a workflow file can say, and what becomes
of a message when the page or the program ends under it.

- **Workflows can say more.**
  - A stage or a map step may be `optional: true`: it can fail without failing
    the run. A stage with `always: true` runs however the run ends, with
    `{{run.status}}` and `{{run.error}}` (`b8b9d592d7`). The run
    then says that it completed without the optional stage
    (`096775827e`, `06c383977f`), and the
    views in the terminal and the browser show it
    (`adf924a0d7`, `301505433d`).
  - A top-level `result:` names what the run answers with, also to a workflow
    that includes it (`ed7b1da60c`).
  - `*` in a pointer gathers one list from many answers, and `from.batch` hands
    it out in portions (`dd57f4e50a`). A map step can ask
    several agents about its item at once (`87e8e7a916`).
  - `{{<stage>.capture}}`, `{{run.id}}`, `{{run.name}}` and `{{run.dir}}`
    (`d8ae6790a5`). A list or an object is filled in as JSON
    (`2f9fa85b94`).
  - After a cancel the closing stages share five minutes; a second cancel ends
    them at once (`ef35e47e71`,
    `4353f55b9f`, `4b376b3073`).
- **Budgets and width.** Nothing suggests a token or cost ceiling any more; a run
  has one only when you name it (`a7a4cf7ccb`,
  `66bb63c195`). One you name is not passed: a part of it is
  kept for the closing stages (`38741484ef`).
  `maxConcurrent` counts the agents of all items of a map together
  (`0e4101f53f`).
- **Security: a limited agent and a saved workflow.** What an agent held to tool
  or command lists hands to a saved workflow stays held to those lists: as a
  command or a whole prompt (`1853ffb30b`), as code for a
  script (`9d20beac67`) and through every stage that
  hands it on (`8ed4e647c0`). A saved workflow that takes
  such a value outside a script file of the project or a plain tool may now be
  refused to a limited agent (`503b349b16`).
- **Security: linked policy directories.** A write to where a linked policy
  directory leads is asked about like a write to the directory itself
  (`0f79eeea78`).
- **Corrections instead of refusals.** Conditions, tokens, numbers and pointers
  written as in another tool are answered with the line to write
  (`7603ea6507`, `a4d343b3f9`,
  `114b80d382`, `5b9332ac3e`).
- **Nothing is lost without a word.**
  - A page that is loaded anew, and a second tab, ask what became of a message
    before it can go out again (`290ec0178d`). When nobody can
    say, the text comes back and the page says so
    (`992985f219`).
  - A session whose process was killed says what was cut off: a message nobody
    answered, or a `!` command whose output never came
    (`d2f375eba9`).
  - A `!` command now ends with a candy-code that is killed, and the log says why
    one ended without a result (`7915e08204`). To keep one
    running, start it with `!nohup x >/dev/null 2>&1 &`.
- **Two races.** Esc right after a run was moved to the background could end that
  run (`e242e5f0aa`). On a host without `timeout`, a background
  shell that ended at once could leave a `sleep` behind for half an hour
  (`72ee39f22e`).

## Fixed — issue sweep round 6, seventh part, 2026-12-22

Three more lanes, in the same form: following the runs in the terminal, signing
in and unsent text in the browser, and programs without a terminal on Windows.

- **Security: a viewer token ends with the owner token it was made under**, also
  when the owner token is changed while no server runs
  (`fa12cc2d37`). A token given out by an older build is bound
  at the first start of this one (`95e0df0946`): an
  owner token changed after the update but before that first start does not end
  it. If you did that, change the owner token once more, or revoke the viewer.
- **The runs in the terminal.**
  - Down on a blank prompt lists the agents and workflows that run, and Enter
    opens one (`c4f765270f`). A run started with `/workflow` and a
    background run no open tab started are in it too
    (`c199523113`).
  - An open workflow lists its steps, shows the selected one live, and the input
    box writes to it (`a1b62817c5`). The box says beforehand
    what a message comes to (`146b49bc56`).
  - A run that a daemon or another candy-code drives is followed to its end
    (`e616d68f1b`), and a finished one opens from
    its report, its tool row or `/workflow list`
    (`c255a9ceb6`).
  - Stopping a run takes `Ctrl+X c`, twice; a letter typed over the list goes to
    the input box (`f49c2e8292`). Esc Esc stops the turn only when
    nothing was open to close (`ad1339005b`).
  - Messages a background run never read are counted in its result
    (`4a8452c269`).
- **Signing in and unsent text in the browser.**
  - The page stays signed in when the server restarts
    (`ebd4c81672`), and signing in again keeps what was
    open and typed (`73049fc680`). It ends the browser's former
    sign-in (`c36c5d1f7c`).
  - Unsent text belongs to who typed it (`53ead5718c`), and typing
    goes on while a message is on its way (`7c89933899`).
  - A message under way over a restart of the server runs once
    (`605354cf03`).
  - An "always" can be written narrower on the permission card
    (`2de0d16897`).
  - Sessions are pinned, renamed, deleted and shared from the list
    (`5008de2ac7`), and the filter finds them by name
    (`73a4cd77b7`).
  - The page's own words are translated (`b493f9ab06`,
    `152a7d80d0`).
- **Permission prompts and keys.** The terminal's prompt writes out letters that
  pass for others, as the browser's card does
  (`b4b32576d0`). A worker gets the provider
  key over a socket no other process can read (`f7dfcc5202`).
- An attached terminal whose connection is cut around an answer asks the server
  what counted (`1857f954c6`).
- **No terminal, no waiting.** With stdout redirected and no terminal to open,
  the chat refuses instead of waiting for a key
  (`8157ec15ce`). On Windows that includes both outputs
  redirected at a prompt (`candy-code 2>&1 | tee log`): leave stderr on the
  terminal (`5096cd3eb0`, `dc4f29facf`).

## Fixed — issue sweep round 6, sixth part, 2026-12-22

Three more lanes, in the same form: workflows checked before they run, choosing
a directory in the browser, and the runs a session started.

- **Security: viewer tokens limited to certain sessions.** Such a token could
  read more than its sessions. If you gave one out, update the server.
  - It could read and follow other sessions of the server
    (`d8d65ad73e`).
  - It was told the share links of every session, which open the shared pages
    (`232a60b2f0`). Stop the shares of sessions
    its holder should not read.
  - Lists, events, background runs, schedules and the usage summary are cut to
    its sessions by one rule (`f962441bd9`,
    `f28222231c`), and `workflow.status` and `workflow.pause` answer
    a session only about its own runs (`0477836202`).
- **A workflow is judged before it runs.**
  - The check covers the data a run is handed, its boards, its commands and what
    its prompts ask agents to run (`ff36ae6f99`), under
    the permission mode in force (`efd5beb993`).
  - Misspelled keys are all named at once, each with what it meant
    (`2e6dfecc20`), and every correction offered is
    itself loaded and checked (`c3ece6d818`).
  - What an earlier stage makes is no reason to refuse a plan
    (`f1d53b5d42`, `9b5384cd8c`).
  - `/workflow run` hands a YAML workflow to the daemon, and a context value can
    come from a file (`6f154ca44a`).
  - A resume says what it carries and refuses a context that would repeat
    finished work (`38d507ab70`). A run ends by saying which
    commands its stages were refused (`60226d7e77`).
- **Choosing a directory in the browser.**
  - A server only this machine can reach offers the picker by itself, for direct
    connections of the owner; `--no-dir-browse` turns it off
    (`5b12c6d43b`).
  - It opens where the last session ran, lists the recent directories
    (`6e58988b8a`) and filters by name
    (`cb8d3de701`).
  - A directory whose disk does not answer no longer stops the server
    (`f1655e6fe9`).
- **The runs of a session in the browser.**
  - The sidebar unfolds a session into the sub-agents, background runs and
    workflows it started (`ec79e2db83`); a workflow opens
    its steps (`66ac0af3c3`).
  - Several agents can be stopped, messaged or sent to the background at once
    (`b35cb20e6d`), and the page says when a message was not
    delivered (`b3d980ee6d`).
  - Schedules are listed and changed as rows (`5251d61895`).
  - A background run started in the browser belongs to its session, whose agent
    gets the result unless that is switched off (`c072ee475e`).
  - The model of one conversation is no longer told of the background runs that
    another conversation of the same server started (`4abd465b02`).
  - The status bar names the workflow that is working, with its stage
    (`ec5749f189`).
- A command stopped by a signal in the moment it starts no longer leaves its
  process running (`0a7e5f8993`).
- **Tests.** Three tests that filled a worker's memory in CI need a tenth of it
  (`ba436a15b4`), and
  the one that loads every test class has a process of its own
  (`9d3a12209e`).

## Fixed — issue sweep round 6, fifth part, 2026-12-22

Three more lanes, all about the web page and attached terminals, in the same
form.

- **Files and instructions in the browser.**
  - Files and notes shown for a session are those of its own project
    (`cc6b1189a3`), and a session that was deleted or never was is
    refused by every method (`e879c39bf0`).
  - Editing an instruction file starts from its text (`b2e8195cd8`). Saving keeps its mode, group and hard links and never follows a
    link put there meanwhile (`fb4ab9c1fc`).
  - Text being typed outlives its panel and stays with the session it was typed
    for (`4f3f997be0`); leaving the page or signing out asks first
    (`51a9add9ac`).
- **Permission questions on every client.**
  - The web's card shows the whole call, grants a policy file or directory by
    name (`7fbda7bb61`), and writes unseen and look-alike
    characters out (`dc3e76fd94`).
  - Always says exactly what it covers (`20b550e602`) and can be
    narrowed; the server checks the scope and grants that or nothing
    (`0df8412667`). A server and its attached terminals need
    the same version: an older terminal still grants a narrowed Always as the
    wide one.
  - One answer counts when several clients answer at once (`d1e77f9c37`), and an attached terminal says which one did
    (`36941e4aa4`). It keeps no grant of its own;
    the server remembers and saves (`f5bf1faaf2`).
  - Who may not answer a question is not shown what it holds
    (`1a3c58e220`, `50d65de8bf`).
- **Commands in the browser.**
  - The command list says what the page does with each command
    (`62c1108f8e`); one it cannot do says what to do instead
    (`7591d3f767`). `/compress` and `/newrule` run on
    a served session (`ee5dcc6f70`).
  - There is a model picker, with controls for effort and the fast lane
    (`f09574821b`). The status bar shows the spend cap, a guessed window
    and the age of the cache (`383d2b9d0e`).
  - Enter on a half-typed command takes the highlighted row instead of sending
    the fragment to the model (`3c27a08f56`). A typed `/share` asks
    before it publishes a page (`8ca55bf8c1`).
  - No command puts a served session in a mode its server refuses
    (`70d58c9122`).
- **Attached terminals.** They follow `/branch` onto the copy
  (`bf1b70195d`) and the turn their own command
  started (`cf3c463d0f`), and a prompt queued behind another
  client's turn gets its answer (`90d4fe296f`).
- A client is told what a failed provider call asks of the user
  (`5cab642548`), and a 429 of an OpenAI-type provider is read as one
  (`fb4fd53ede`).
- `candy-code gc vacuum` reports the size the file ends up with
  (`02f62bc8e1`).
- **Tests** no longer reach the real home: a test that leaves HOME changed fails
  the run (`c514044c72`). One that cleared it had sent
  the tests after it to `~/.candy-code` of whoever ran them.

## Fixed — issue sweep round 6, fourth part, 2026-12-22

Two more lanes, in the same form.

- **Agents and their limits.**
  - An agent that names no tools of its own runs under the lists of the agent
    that starts it (`1fba691a82`), and so does one that
    only denies something (`3f5caa20d1`).
  - A workflow plan written in the call is held to the lists of the agent that
    wrote it (`038a843cd4`), and its command stages
    are judged by the shell line that runs (`6f56f7edce`).
  - `Task(<agent>)` is a rule on the agent's name (`86d8e1a19b`).
    A provider switch keeps the primary agent's tools, rules and mode, or is
    refused (`886255e96a`).
  - `candy-code import` reads opencode and Claude Code agents with the tools
    they were written for (`c5f61c35e6`).
- **Read-only shell lines.** What runs unasked is held closer to what only
  reads.
  - A scoped Bash grant covers combinations of its commands and, beside Read,
    read-only ones (`4c136fa694`).
  - Such a line takes only listed options and opens only files of the project
    (`ade55bf719`), also through a link
    (`95dd674c70`). Quoted words are read as bash reads
    them (`9935ff717c`).
  - git asks in a directory that is another repository than the project's
    (`fa2f0d0ca8`, `a8ef4afd11`), in plan mode too
    (`15c3398df8`).
  - A line that sets PATH, defines a function, or names a loop after a variable
    that programs obey asks (`a14a5f2717`, `c549c8df7a`,
    `58bcde1017`).
- **Long sessions.**
  - A long session shows its end at once and lays out the rest between frames
    (`dc481837b2`, `1d9414f064`), and a jump far up
    no longer stops the screen (`ca70641c5f`).
  - The file snapshot of a turn and the first symbol map are taken in a child
    process (`a8068955ee`), and a settled turn no longer
    walks the checkout (`260121d50b`).
  - Checkpoints no longer repeat what they share (`793ed75534`).
    `candy-code gc purge --clean-duplicate-blobs` brings a database of older
    sessions into that form.
  - A build does not write over a session that a newer one saved: it shows a
    notice in place of the messages (`175a6c607d`,
    `26b89da65f`,
    `5fafd85435`).
- A stopped background shell is confirmed only once its own process has ended
  (`421b8aaa83`).

## Fixed — issue sweep round 6, third part, 2026-12-22

Four more lanes, in the same form.

- **Prompts.**
  - Every answer of a permission prompt can be reached, and all it asks about
    can be read, from 40x10 up (`0c7e69cc4b`). An open prompt is in front of
    every view (`f72e31786d`), and characters a terminal draws nothing for are
    spelled out (`1325e53425`).
  - A prompt that comes up while the user types somewhere else waits for Enter
    (`2ef2497d7e`, `36d4770db3`).
  - An answered question stays in the transcript (`b61c5ed766`), and approving
    one in a Discord or Teams channel no longer answers it (`9dd5c5b22e`).
  - Below 100 columns a docked side pane shows only once it has content
    (`7ac1f1e9bd`).
- **Workflow runs.**
  - A resumed map or parallel stage runs only what has no result yet
    (`e931c7e27d`), a queue map takes up the rows its killed run held
    (`83bcbddbb6`), and a review-fix loop resumes at its round (`f3006cfd42`).
    What was spent before counts toward the ceilings (`70f6e2c53e`).
  - One process at a time resumes a run (`dae8d78f2b`), and each run of a saved
    workflow keeps its own record and captures (`c5436e8117`, `e435ac156f`).
  - A command stage takes `timeout:`, `cwd:` and `retries:` (`e28071140d`) and
    runs under the Bash tool's gate, hooks and containment (`9ccef56dc1`).
- **Commands and pickers.**
  - The palette finds a command by name, alias and description (`72402fc842`);
    `/help <name>` explains one (`53d7b14849`), and `/` filters the key
    reference (`3c6044ce88`).
  - Bare `/theme`, `/model` and `/permissions` open a list (`99aed772e7`).
    Choosing bypass-permissions there asks once more (`1dc38a99b1`).
  - A mistyped command is refused with the nearest name, in the terminal, a
    headless run and a served session (`cb3fa4383c`, `c25775c86c`); a path or
    `//text` is a message, also while a turn runs (`47a9880ec5`).
- **Background runs.**
  - A background run takes messages, interrupts, pause and resume from the user
    (`2ca0d0d33b`); a message it never read is reported (`e6e35470b6`).
  - `/bg` and `/fork` sessions keep a transcript and have an Agent View
    (`9f769d85ec`). The server lists a session's runs and takes messages and
    controls for them (`a5548252ab`).
  - A refusal relayed to a background run says that the user refused and what
    they said (`bbf5d9f972`).

## Fixed — issue sweep round 6, second part, 2026-12-22

Five more lanes, in the same form.

- **Files a session puts back.**
  - `/undo`, `/redo` and `/rewind` save what is in the way before they touch
    it, and refuse with the names when it cannot be saved (`ea2017c1af`). A
    file ignored since the checkpoint is kept (`783aacd608`), `/redo` takes
    back the latest step first (`3ee064703f`), and a restore stays inside its
    project (`fdfa2cb87d`).
- **Web client.**
  - A session runs in the directory it was started in, and the list shows only
    the user's own conversations (`75b143cdb0`); a session whose directory is
    gone can still be read (`79901ad45c`).
  - One turn's changes can be seen and rewound (`f79248c937`); a turn can be
    stopped after the current step or together with its queue (`b9bf7de920`),
    and the reply is drawn as Markdown while it streams (`d0d80b91d3`).
  - A viewer learns no directory of another project (`49f1a4161a`).
- **Workflow runs.**
  - A run id is given out once, and runs stay seven days (`6505c6b43f`). The
    journal names the stage, item, step and round of every agent
    (`3abb7cb268`), and the record shows the stage in flight and the spend so
    far (`687d85f4db`).
  - Stage agents read messages sent to them (`524085849e`); one that nobody
    could read is reported (`a6a5f3f615`).
- **Agents, processes and directories.**
  - A finished agent's worktree is released (`1c8d12187a`), never with the only
    copy of its work (`5a182111f8`) nor in the middle of a git operation
    (`335a8579e5`). Its background shells end with it (`b17d041521`).
  - `additionalDirectories` names directories outside the workspace for the
    file tools (`2ddbe4cb36`). `jailAllow` of an untrusted project stays inside
    the project (`c3b9610726`, `7587cdcd6b`).
  - WebSearch and the media tools are offered only when they can work
    (`8cc9d8c70c`).
- **Setup and provider errors.**
  - The setup wizard asks each provider for what it needs and can be opened
    again (`716ca824b1`); a stored key stays with the server it was given to
    (`12a065e905`).
  - A provider error shows the server's own message and the next step
    (`777bb47ef0`), without the configured key (`96057d01c9`, `714953e345`).
  - Ctrl+J inserts a newline (`76d7efd54c`), the welcome summary stays above
    the launch notices (`3b41ee6feb`), and the app's own saves are not
    announced as changes on disk (`d6bbb8437d`).
- **Transcript.**
  - A failed command keeps the end of its output (`626ed631af`), and paths are
    shown relative to the project (`73ac7543d3`). Ctrl+O opens the row in view
    (`1aaf079666`).
  - Replies keep to the terminal's color profile (`7c902d80ec`), and a table
    too wide for the pane lists its rows (`a04dd8ed1a`).
  - One Ctrl+C stops the turn whatever is open over it (`2223b2841e`) and keeps
    the draft (`5f186c7de2`). A refusal says that the user refused only when a
    person did (`b775251853`).

## Fixed — issue sweep round 6, first part, 2026-12-22

Five of the round's lanes. Grouped by subject; every bullet cites a
representative commit from the work it summarizes.

- **Turns that fail end, and say why.**
  - One failing key handler no longer ends the session: the last good state
    is kept and the trace is logged (`435c3e948e`). A turn whose result could
    not be taken in ends, and so does a launch whose `init()` failed
    (`c7559efe3d`).
  - Tool arguments that lack only their last brace are read; a reply is cut at
    a leaked chat-template token (`42f0c1dfb9`), and only at a whole invented
    turn (`ff5ce58fd2`). A repaired call that may have lost an argument is sent
    back (`d212def2be`).
  - A slow-UI report names the work that held the loop (`6704148eb8`), and the
    error log names the commit and every session on screen (`51597532ac`).
- **Processes.**
  - An exec that times out ends everything it started, and signals only what
    provably comes from it (`c0832027ea`, `f6b260442d`). A session's child no
    longer inherits its own PTY master (`20b9ee8827`).
  - Launches and background hosts keep compiled PHP files on disk
    (`2f25cc07be`); `CANDY_CODE_NO_OPCACHE` turns that off.
- **Compaction and memory.**
  - The user's own messages are carried through every compaction word for word
    (`62276904e6`), known by a mark and not by their text (`5b90204bf3`),
    within one limit (`b7c9b672b9`). Text the harness wrote is no longer read
    as the user's request (`8bf3517fa9`).
  - Automatic memory passes never lose a note (`1a14fba0d6`): they do not
    overwrite the one a new note resembles (`58d308c94d`), and the flush before
    a compaction deletes nothing (`07f73feda9`).
- **Status and prompts.**
  - One 0.1 s clock drives everything animated, and the turn figures count only
    work (`93a2d6607c`). Idle tabs no longer count as busy (`bbdd2a1319`).
  - An open prompt gets its keys while a side pane has the focus
    (`8e2fe6f499`), and is shown and answered over the full-pane agents view
    (`e50e61a121`).
- **Rendering.**
  - Dialogs are drawn as solid blocks (`d1d45bef7b`). Code blocks are shown as
    written and tables fit the pane (`f22deb5c6e`); a streaming table redraws
    only the row that changed (`0f06eeac62`, `676f9c80f6`).
  - The composer never splits a glyph (`93f918e81e`).

## Fixed — issue sweep round 4 and its review fixes, 2026-12-18

Grouped by subject. Every bullet cites a representative commit from the
work it summarizes.

- **Background workflows.**
  - Workflow plans that cannot ask run in the background session daemon
    (`8a580d0e4b`), and their narration is bound to the right tool-call id
    (`2e387aa489`).
  - A run has a single driver and a progress journal (`f5618504cd`). The
    driver takes the lease before it touches anything (`b0996ed6bd`), and
    no process signals a daemon whose identity it cannot prove
    (`a23a0c8b86`).
  - Each plan run keeps its stage transcripts for as long as its record
    exists (`3bbaa7d060`).
- **Workflow loops.**
  - `type: review-fix` reviews and fixes until the result is clean
    (`6f381c4c10`).
  - The PlanQueue tool and the `from: {queue}` source drive a plan board
    (`62ecd7c66f`, `76ca04215a`).
- **Permissions.**
  - A protect-files question is answered only by a policy grant over exactly
    what its row named (`d94ac758bb`).
  - A relayed background question stays bound to its own run and asking, in
    the TUI and on the served wire (`87d7d71125`, `21d4995ee3`).
  - Session policy grants can be listed and revoked (`885c3a1f4b`).
- **The escape-deny hook fails closed.**
  - It judges shells, git command lines that run commands, and programs fed
    through xargs or stdin (`518b7aee14`).
  - It reads sed and awk script files through the jail (`4e19353539`), and
    its docblock names the evasions that remain (`362073b5fd`).
- **Models.**
  - Every picked model name goes through `modelAliases`, and an unmapped tier
    name falls back to the session model (`abc3da2296`).
  - An alias whose target is itself a tier name is refused (`313f6e3153`).
  - A process worker runs a stage on its pinned model (`6fb0ecfb84`).
  - Agents carry no hidden default timeout or step cap (`956f082d4e`).
- **Tool arguments.** A comma string is split for id and tag lists, as
  declared in the schema (`c9d79be423`). Free text arrives whole
  (`800d6828d0`).
- **Agent lists.**
  - A timed-out session counts as ended everywhere (`b519b9320b`).
  - An ended session lingers in every tab (`cc2c996a68`), and the prune never
    evicts a row that is still lingering (`273d4e1ce7`).
- **TUI.**
  - The permission and question modal sizes itself to its content and lays an
    AskUser question out as a form (`926f9970ab`).
  - A collapsed approval diff keeps the changed lines on short panes
    (`b5e045324b`).
  - The pickers share one width ladder (`af60f84fa7`).
  - A wheel notch over an open menu no longer scrolls the pane beneath it
    (`8801bc686d`).
- **Performance.**
  - Each stacked pane is painted once (`3915690a18`).
  - The first save after opening a session is incremental (`33f0c7fe67`).
  - A slow run is measured against the backoff cap (`09b00a8771`).
- **Review tooling.** Review-board bookings are gated on the final round's
  two verdicts (`17f13f75cb`).

## Added — launch-warning fold and shared-tree scope, 2026-12-17

The newest work, and the head of a backfill: the sections down to the review
remediation wave record a month of phase work this file had omitted, so it
keeps the promise its header makes. Grouped by subject; every bullet cites
the commits it summarizes.

- **The launch warnings are one transcript row** — "N startup warnings —
  /notices for details" — and only a session-blocking error keeps a row of its
  own, whole; `/notices` still lists every warning in full (`5889e1329b`).
- **`serve` hands a background result to the agent that started it, like the
  TUI** (`4b282cc38d`), and background results reach the running turn at its
  next step, all of them together (`1359cbb0e2`).
- **A compaction keeps the summary rows it carries instead of storing a new
  copy of each** (`3e28bfbf09`).
- **While background agents share the working tree, the turn-context git
  section shows only this session's own changes**, with one line counting the
  other changed files and pointing at `git status` (`1512e96563`).

## Added — background agents, mid-turn control and windowed rendering, 2026-12-16

### Background agents and sub-agent control

- **`Ctrl+B` sends the turn's foreground sub-agents to the background**
  (`d9a33db11c`), and a running foreground sub-agent can be detached to the
  background (`2eea39a512`).
- **Background Task runs show everywhere an agent shows**: the window strip
  (whose chips can be closed, `cae0810ff2`), the live-agent column (tiles for
  background agents, `185d1dff36`), the chips and the Agent View
  (`b35e38d34c`).

### Mid-turn input policy

- **Slash commands typed mid-turn run, queue or are refused by policy**
  (`ed3fec6ffa`); nine mixed commands run their show forms mid-turn and queue
  the rest (`851c80c9bb`).
- **Waiting messages sit in an outbox above the input until delivered**
  (`992d78fb98`).

### Compaction, context and notices

- **Compaction is idempotent on its own summary rows** — an earlier round's
  `[summary]` row is carried as it stands, carried rows are held to 16,000
  characters newest first (`5d1792ffba`).
- **The default automatic compaction cap rises to 200,000 tokens**
  (`0f392e4781`).
- **In-turn context reminders derive their limits from the model's window**
  (`e6ff07a344`) and follow the compaction point, firing only when a prune can
  help — 60%/90% of where automatic compaction fires, not a fixed 60K/120K
  (`f4a1ed50bf`).
- **The cache-break notice names its cause** — the part candy-code changed,
  or a prefix sent unchanged that the provider did not reuse (`296bc4116e`).
- **A finished run of thoughts and tool calls folds into one summary row**
  (`cd430f4e9f`).

### Rendering and save cost

- **Only the transcript blocks that reach the viewport are painted**
  (`b4086b91e4`), each block is fitted once rather than on every frame
  (`b4758508fe`), and a transcript save works only on the rows that changed
  (`6025f5e939`).

## Changed — native Windows becomes a supported host, 2026-12-13

The December Windows wave made candy-code usable and its suite green on a
native Windows host, after the first Windows legs landed alongside the
November platform work (`4983569551` SystemClipboard on `clip.exe`,
`fd53d59da0` capture deadlines that fire while output flows):

- **The whole tool surface answers drive paths**: path, lock and repo-root
  handling (`70dac67b8b`), OpenSSL keys, npm shims and Windows paths
  (`eba0b225d4`), npm CLIs run without `cmd.exe` (`ecb2cb70d2`), drive paths,
  session locks and fish quoting (`44e0019968`), Git Bash for command
  substitutions and NUL descriptors (`18c005d5fc`), POSIX quoting for Git Bash
  (`4c09394253`).
- **Grep announces instructions under a Windows root and voice capture opens
  NUL** (`f69f365c26`); Code Mode's tool bridge runs on Windows
  (`14c37f35c8`).
- **The suites pass**: candy-code and sugar-core usable on a native Windows
  host (`07bb385535`), then the suites green there (`b11b5aca25`).

## Changed — plugin split, library consolidation and the campaign scrub, 2026-12-10

The month's structural work moved families out of candy-code into their
canonical SugarCraft homes, and scrubbed internal campaign IDs out of shipped
documentation:

- **The plugin tier wired up**: channels take the plugin contracts and
  `PluginContext` (`008f59144a`), serve boot passes channel settings and the
  state dir (`d710ebd054`), the serve protocol constants and state reads
  delegate to sugar-serve-protocol (`8ddfac8c82`, `5f94301628`),
  `BundleDiscovery` and `BundleSource` delegate to sugar-plugins
  (`0ee31b8e44`, `8869b35027`), `PromptFence` delegates to sugar-plugins
  (`89125a4b6d`), and `candy-discord` / `candy-msteams` own their Lang
  catalogs (`a2c1453147`).
- **Project-scope bundles**: `--project` scope flag for `bundles install`
  (`87b85d626d`), `bundles update` refuses project bundles by name without an
  owned home (`e3a209bd0e`), and the launch recommendation excludes
  project-tier installs (`f98cc5f2ed`).
- **Writes go through the canonical primitives**: host export and sentinel
  writes publish through `AtomicTextFile` (`19f673c0a8`), `McpTrustPins`
  likewise (`67e4cbbace`), the user-config sidecar lock takes `LockFile`
  directly (`22d2de1072`), and `ContainedPath` switches to sugar-core
  `PathJail` (`a50e6c8f76`).
- **Provider and transport families moved to their libraries**: JSON-RPC
  callers onto the sugar-mcp-client codec (`bc0576124d`), the MCP OAuth
  cluster and HTTP-family transports into sugar-mcp-client behind seams
  (`41fac5afdf`, `6bc2452f04`), cancellation onto sugar-async
  `CancellationSource` (`c702c5aadb`, `f9fc759099`), the `JsonLines\Reader`
  consumers re-pointed at sugar-async (`970a88e53a`), `Await::until`
  (`3a74a3decf`) and `RateGate` (`2ef44f9dca`) ride sugar-async too.
- **Content families consolidated**: unified-diff header assembly, hunk
  relocation and the EditMatcher chain onto sugar-diff (`c82979dc1c`,
  `791a74576e`), the clipboard image ladder onto sugar-clipboard
  (`d740e80925`, `f0867f7167`), MessagePicker and HistorySearch filtering
  backed by sugar-quickpick (`7e0c58ea34`, `90ead26773`) with palette and
  picker cursors routed through `Selection` (`66915f0ccb`), key-reference
  rows composed through sugar-widgets Help (`1439e9c225`), the settings and
  media tab strips drawn through sugar-widgets Tabs (`deabea9c3e`,
  `f876b3db3d`), the session strip through Tabs (`d94d8d8f20`), the chord
  grammar delegating to sugar-core KeyBindings (`dcb0223f47`), the log tail
  and audit window reading through sugar-log (`08782a3b2e`, `42391d2a7f`),
  WebFetch references and the frontmatter fence reading sugar-markdown
  (`ad7924c163`, `1bb0400218`).
- **Process lifetime onto the shared ladder**: `ProcessReaper` deleted, every
  caller on sugar-core `BoundedShutdown` (`9ae51d03ac`, `848db3b314`); shell
  substitution and git calls bounded by their timeout (`69c0de8176`) with the
  process group recorded at spawn (`b537918a3f`).
- **Behavior fixes that rode the same window**: `ConfirmRemoveHook` asks on a
  destructive match instead of denying (`98f9faca13`), real Ctrl+Tab bytes
  map onto the tab cycle (`efb7ed53d8`), foreground `serve` exits on SIGTERM
  sent during startup (`603c8845f3`), `pumpProgress` stats the progress file
  and tails it from an offset (`73dd6b522c`), `--model` and
  `$CANDY_CODE_MODEL` resolve through the typed resolver (`439403bdbd`), the
  merged config memoises per process keyed by file bytes (`cc7d01835c`), and
  the rm root-or-home floor moved into `Permissions/RmRfFloor`
  (`425184e820`). A symlinked bundle manifest is refused before the read
  (`22430d889d`).
- **PNG intake hardening**: bodies are verified at the media door and an
  over-cap damaged PNG is called damaged (`3e44aeefe7`), the verify is bound
  by a scanline ceiling (`6c7590d4ad`) with a shared inflate budget and an
  XXH128-keyed memo (`caa88b05bc`), a corrupt body is refused on every attach
  path (`11b05a9f2b`), an over-cap mask is refused from its header before any
  GD decode (`aaae723fb8`), and an interrupted verify aborts the attach
  instead of verdicting damage (`f2b10b898e`).
- **Campaign-ID scrub**: internal campaign tracker citations stripped from
  the published API summaries and shipped docblocks (`496e1ba478`,
  `dffa5070e9`, `01d5b6b00f`, `474cda066c`, `9403291cc9`).

## Changed — review remediation wave, 2026-11-12

One day on master closed the candy-code review: about 116 `candy-code: S-*`
commits, each pinned by a regression test, plus the sibling-library riders they
depend on. Step ids are the review's (`S-<letter><number>`); grouped by
subject, not by order.

### Gateway, viewers and tokens

- **Control socket authenticates first.** A wrong token now means zero side
  effect before any verb runs (S-O02). The gateway enforces scope, viewer pin
  and owner-only `workspace.*` before the own/forward arms, and viewers never
  start hosts (S-O01).
- **Every gateway frame goes through the per-connection `Outbox`** (S-O03),
  which never enqueues `''` on an encode failure, drains an `SplQueue`, and
  sheds at a hard mark before flush when congested (S-V03). A global idempotency
  ceiling plus `forgetPrincipal` is wired to token revoke and rotate (S-V02).
- **Token lifecycle.** Revoke and grant expiry close viewer sockets (S-O13);
  rotation prunes push rows of every revoked principal class (S-O14);
  `TokenStore` fails closed on an unreadable token file instead of rotating
  (S-V04); `serve token` prints the stored token but warns and exits `1` when no
  server runs, like `status`/`stop`/`url` (S-H06).
- **Bounds and deadlines.** A drip-fed request head is cut by a wall deadline
  (S-O05); the pre-live subscriber buffer is byte-capped at 1 MiB beside the
  count cap (S-O18); the accept master pauses on accept error and resumes on a
  timer (S-O17); `sessionRoots` is LRU-bounded and keeps live routing rows
  (S-O32); host recycle uses a timer-driven async kill ladder (S-O16); a
  synchronous SIGTERM/SIGINT guard covers the foreground `serve` boot window
  (S-V01).
- **Observability.** Internal `-32099` error lines carry correlation ids
  (S-O28); `RemoteSessionHost` warns once per stream on malformed frames
  instead of dropping them silently (S-H04); `WorkspaceHostClient` exit
  listeners log their failures (S-V06); `OtlpEncoder` caps open spans with
  oldest-first eviction (S-V05); OTLP export failure gives a rate-limited
  operator diagnostic (S-O27); `serverInfo.version` has no trailing newline
  (S-O38).

### Permissions, hooks and sandbox

- **Fail-closed matching.** The `fnmatch` 4096 ceiling denies/asks on too-long
  subjects and lets Allow fall through (S-T01); a 64 KB Bash length door asks
  naming the size (S-T03); `isInertRedirection` fails closed on a missing op
  key (S-T04); per-command scoped-write flag tables, and the declaration probe
  no longer writes keystroke state (S-O43).
- **Path confinement.** Option-attached paths (`--opt=/abs`, `-f/abs`) face the
  project jail and `--files0-from` is refused (S-O11); `confine()` refuses a
  dangling link leaf (S-O49).
- **Safety classifier.** The package-registry sideload rows deny any
  non-allowlisted registry override and stop flagging the safe spellings
  (S-O30).
- **Hooks.** A throwing `PreToolUse` hook becomes a named DENY and the turn
  continues (S-O44); an uncompilable matcher is recorded and warned once per
  pattern (S-O45); the `HOOKS.md` chain-ceiling sentence names which hook kinds
  are bounded (S-O46).
- **Settings tiers.** `SettingSource::Managed` ranks above Session and below
  Env/Flag (S-O10); `SETTINGS.md` documents the launch key audit and full
  precedence ladder (S-O48).

### Config, files and persistence

- **Atomic writes.** `fsync` the temp before rename on every config door, and
  refuse-and-announce on zero-length config/pin files (S-O09); the config lock
  is held across read-merge-write at four doors (S-O20); `mutateUserConfig`
  sweeps aged orphan `.config.json.XXXXXX` temps (S-O34); in-app config writes
  refresh the `PolicySnapshot` userConfig hash under the lock (S-H10);
  mutate-guard restore and editor temp seed publish via `AtomicFileWriter`
  (S-N03).
- **Stranded files.** `PrivateRetainedDir::write` heals a stale partial and
  refuses a fresh one (S-O08); a startup sweep reaps stranded
  `sc_cc_sysprompt_*` and Codex schema spill files (S-P09).
- **Read failures surfaced.** `McpTrustPins::readFailure()` (S-P01),
  `ChannelsStore::readFailure()` (S-P11), the `VoiceConfig` read (S-N08) and an
  unreadable user tier for `AwayTracker`, which now fails toward inert (S-U14).
- **Secrets and caps.** `MemoryWriter` redacts secrets before persisting
  (S-X01); `ExpiringSecrets::import` enforces its cap on bulk restore (S-O33);
  connect-failure text strips userinfo, query and fragment from the URI (S-P08);
  OAuth metadata fetch no longer follows redirects (S-N01).
- **Docs of record.** SQLite ALTER-sweep schema model and WAL backup guidance
  (S-O57); `session_transcripts` is the transcript owner (S-V11).

### TUI and CLI

- **Palette and pickers.** The palette box is windowed to the viewport so the
  selected row is always painted (S-U01); query is capped at 192 code points with
  a visible ellipsis (S-U06); pickers sanitise through `PaneLabel::safe` at the
  last seam (S-U08, S-U03); orphan continuation bytes are stripped on a
  single-line tail cut (S-U11).
- **Layout and status.** Restored dock layout is renormalised at boot (S-O07);
  `fitStatusBar` budgets per segment and keeps `pane:menu` clickable when
  crowded (S-O24); status line text and width are computed at write time
  (S-O37); `/context` labels its Free meters apart (S-O25).
- **Keys and launch.** Ctrl+C interrupts and a second Ctrl+C quits, with a dirty
  draft journaled to prompt history (S-U07); Day One teaches `/sessions`
  (Ctrl+R) rather than a nonexistent `/resume` (S-O12); `-p` consumes
  `--prompt=<text>` and `-p --version` is refused (S-O39); a stderr notice when
  `HOME` resolves via passwd (S-H03).
- **Doctor.** `CapabilityDiscoverer::diagnose` is wired into the doctor tool
  (S-N06).
- **Localisation.** `/play`, `/sendto`, `/insights` headers, `background.task.*`,
  provider launch refusals, OAuth login echo, skill load refusals and agent
  notices now go through `Lang::t` in all locales (S-N05, S-N04, S-T02, S-P02,
  S-P10, S-A01).

### Agents, workflows and providers

- `Mailbox` validates teammate and message ids (S-A07); a rejected workflow name
  is sanitised before echo (S-A09); a zero-stage plan is a lint error (S-A10);
  `finishAt()` whitelists its column before SQL interpolation (S-A08);
  transcript and error lines clip by display cells (S-A04); one bounded-poll
  cadence, `ProcessReaper::POLL_INTERVAL_US` (S-A13).
- **Naming.** `Theme::default()` became `Theme::dark()` (S-L08); `::create()`
  became `::new()` on the providers and channel stores (S-P05, `ChannelsStore`
  keeps a deprecated alias until its callers are gone, then drops it); factory
  renames pinned by `FactoryNamingDriftTest` (S-A02); 23 `get*` forwarders on
  Agents/Workflows swept to bare names (S-A06).

### Performance

- Diff-free system-prompt render is memoised on a cwd + HEAD/status +
  index-mtime fingerprint (S-O06); one stat pass per RepoMap capture (S-O22);
  `TagCache` statements prepared once per connection and each frame encoded once
  across subscribers (S-O36); `rankedEntries` tail walks folded (S-O35); web-push
  host vetting uses non-blocking `react/dns` (S-O15).

### Rulings recorded (no code shipped)

Renderer tokenizer fast-path kept (S-L07); `sugar-shlex` boundary (S-T12);
`Palette` stays app-local (S-U10); `RepoMap` extraction revisit trigger
(S-X10); HTTP accept-loop extraction revisit trigger (S-V10); dated rulings on
per-frame mutable state (S-U12).

### Sibling-library riders

Extracted for candy-code and landed in the same wave: `sugar-core`
`AtomicJsonFile::mutate`, `AtomicTextFile`, `LockFile`, `SecretStore`,
`Width::clipBytes`/`clipCells`, `TokenEstimate`; `sugar-style` `ZoneRow` and
block ops; `sugar-async` `Backoff`/`Retry` and `ChildPump::drain`;
`sugar-pty` `StreamPump`; `sugar-mcp-client` `JsonLines` and `PendingCalls`;
`sugar-ansi-parser` `KeySequence::encode`; `sugar-image` `PngMetadata`;
`sugar-forms` `Spinner::frames()`.

## Changed — documentation archaeology migration, 2026-11-05

**The live docs now state contracts; their repair histories moved here**
(PB-CODE-27). The README passages below had each carried a fixed defect's
before-state inline; the history is recorded once, in this changelog, and the
docs keep only the contract the repair established.

- **`disabledTools` rationale.** A paragraph claimed expressing an attack
  through `disabledTools` "means naming every tool it removes — a value you
  can see". False: the filter matches names with bare `fnmatch()`, honouring
  negated character classes, so a project entry can delete every tool in one
  line (the README keeps the worked demo).
- **`--config` value absorption.** `--config -p "hi"` once ate the `-p` as the
  file name; the flag is now refused when followed by another option.
- **`--output-format` strictness.** The value used to be accepted verbatim and
  equality-matched per consumer, so `--output-format xml` printed plain text
  and exited `0` — a `| jq` caller got an empty pipe with a success status.
  Strict match with exit `2` on anything else, both paths.
- **Text-format control-byte strip.** The default answer used to pass the
  model's own text straight through, so a transcript carrying SGR or OSC
  sequences could restyle, scroll, or rename the caller's terminal; JSON was
  safe only because `json_encode` happened to escape those bytes.
- **"Exactly two exceptions" to the JSON error contract.** The section once
  exempted the missing-autoloader case on the theory that the class owning
  the document shape could not be loaded; `json_encode()` is a core function
  and the shape never was unreachable, so there are no exceptions.
- **Streaming repaints.** The read loop used to run to completion inside one
  ReactPHP `futureTick`, blocking the event loop for the whole completion so
  the TUI repainted once (measured both ways against six tokens 300ms apart —
  0 vs 36 loop ticks, table kept in the README). `CANDY_CODE_BACKEND_CMD`
  had the same defect in a worse form: its promise executor ran the blocking
  call immediately, so the freeze started before the promise was returned.
  Both are driven from timers now.
- **Console permission default.** `-p` used to start in `bypass-permissions`
  because an ASK on the engine path could not reach the screen; the engine
  path gained a frame channel, and `default` is now the launch mode on both
  paths (reversing that permissive console default).
- **Argument-pattern path normalization.** `Read(./.env)` originally matched
  only the exact spelling; it now normalizes away `./` and covers `.env`,
  `.//.env` and `./foo/../.env` — none of which the first cut caught.
- **rm-rf breaker newline chains.** `echo hi⏎rm -rf /` was once **allowed**
  under `bypass-permissions` while `echo hi && rm -rf /` was denied; newline
  chains are inside the breaker's scope now.
- **Hook-file validation.** A typo'd `hook:` used to install zero guards and
  say nothing; `mather:` used to fall back to the `.*` default and run the
  hook on every call; `enabled: false` was accepted and ignored, and so was
  `timeout:` back when the format had no such key. All of it now stops the
  launch, and `timeout` is honoured.
- **Skill path globs.** A leading `**` used not to claim files at the tree
  root; it now does, which is why the three shipped `**/*.php`-scoped skills
  fire on root-level files where they used to stay silent.
- **Skills-dir and workflows-dir symlink confinement.** Committing
  `.claude/skills` (or `.candy-code/workflows`) **itself** as a link used to
  relocate the boundary rather than trip it — every entry under the target
  was read/listed/loaded. The *directory* is now confined too. A rejected
  workflow file used to be reported with the YAML parser's message, which
  quotes the line it choked on; error text never carries file content now.
- **Skill tier precedence.** Native project skills once outranked user-tier
  skills of the same name; the tier order is now built-in < project < user
  whatever the format.
- **Unattended ASK refusals.** ASKs used to fail closed everywhere because
  nothing anywhere attached an approver; every path now answers (interactive)
  or refuses with the fix named (`HeadlessPermissionPrompt` on `-p`, the
  modal on the TUI, deliberate refusal for background sessions).

## Added — media surface and help screen, 2026-11

The media generation recorded under the rename era kept growing, and the
help surface caught up with what had shipped:

- **`Canvas`.** A tool that places an HTML artifact into the session
  MediaStore (`d7b3654b5`), with `MediaKind::Html` carrying the artifact
  case and its ref projection (`fa17dc725`).
- **Voice input.** Recorder, capture session, transcriber and command
  landed as one core (`d3f2087e9`).
- **Help that lists what exists.** The help screen now carries the two
  shipped verbs it never listed (`4138c33fa`), and the serve host gained
  real `/help` and `/budget` bodies (`c829e0954`).

## Changed — get* accessor rename, 2026-10-24

**Breaking is scheduled, not shipped.** 55 public `get*()` accessors
across 27 classes were renamed to their bare twins, the house convention
(`8368170df`; two interface rewrites and two carve-outs rode the same
pass). Nothing breaks today: every legacy name remains callable as a
one-line BC forwarder, each marked `@deprecated` with `REMOVED-IN: 2.0.0`
— but they will be gone in v2.0.0, so callers should migrate off them
now. Internal call sites in `src/` were switched to the bare forms in the
same pass. The README's "Accessor deprecation" section carries the
roster.

## Renamed — sugar-crush → candy-code, 2026-10 <!-- @rename-keep -->

Phase 8A of the rename campaign (`plan_rename.md`). The whole product moved
name in one release; everything below is mechanical, with a compat shim where
the plan demanded one.

- Binary: `bin/sugarcrush` → `bin/candy-code`. <!-- @rename-keep -->
- Composer package: `sugarcraft/sugar-crush` → `sugarcraft/candy-code`. <!-- @rename-keep -->
- Namespace: `SugarCraft\Crush\` → `SugarCraft\Code\`. <!-- @rename-keep -->
- Environment prefix: `SUGARCRUSH_*` and `SUGAR_CRUSH_*` → `CANDY_CODE_*`. <!-- @rename-keep -->
  The old spellings are still read at launch through `LegacyMigration::run()`
  (which folds them via `LegacyEnv::import`), one deprecation line per variable,
  canonical name winning when both are set.
- State directories: `~/.sugar-crush` → `~/.candy-code`, `~/.config/sugarcraft-crush` <!-- @rename-keep -->
  → `~/.config/candy-code`, `~/.local/share/sugar-crush` → `~/.local/share/candy-code`, <!-- @rename-keep -->
  all moved by `LegacyMigration` on first launch. The move refuses to run while a
  server holds `~/.sugar-crush/server/server.lock`, and never merges into an <!-- @rename-keep -->
  existing target. Per-project `.sugar-crush/` directories move at root resolve <!-- @rename-keep -->
  with a runtime notice to commit the move.
- Shell completions: bash function `_sugarcrush` → `_candy_code`, zsh drop-in <!-- @rename-keep -->
  `_sugarcrush` → `_candy-code`; regenerate (`candy-code completion <shell>`). <!-- @rename-keep -->
- Wire protocol: `sugarcrush.v1` → `candy-code.v1` (schema file and producers; <!-- @rename-keep -->
  the web client's regeneration rides phase 8B).
- On-disk identities kept harmless where they are cosmetic: git attribution
  lines, OSC 9 titles, MCP `clientInfo.name`, the LSP client name and the
  session-provider label now spell the new brand.

See `docs/TROUBLESHOOTING.md` ("Upgrading from sugar-crush") for user-facing <!-- @rename-keep -->
symptoms, and `docs/ENVIRONMENT.md` ("Deprecated aliases") for the env fold.

## Security and one-shot hardening — 2026-10-21

A remediation wave across the permission layer, the network tools and the
one-shot `-p` path. In user-visible terms:

- **Refusals that reach too far.** The permission layer now denies reading
  `/proc/*/environ` and git's `--ext-diff` execution path; a generic
  `*_KEY`/`*_LICENSE` scrubber strips secret-shaped names from child
  environments; `WebFetch` re-consults the user's rules on every redirect
  hop, so a rule that asks on the first URL refuses on the tenth; the
  `/share` body runs through the secret redactor before it is published;
  and `WebSearch` ships no default endpoint — it fails loudly until you
  configure one.
- **`/export`.** A new command writes the session's raw bytes, unredacted —
  markdown by default, other formats via the format argument, and `--path`
  to write outside the project directory.
- **One-shot hardening.** A delegated backend's failure now costs the caller
  a real exit code instead of printing an error-shaped success; every stop
  condition (step cap, output limit, loop guard) appends a trailer line in
  text and typed keys in JSON without changing the exit code; a repeated
  `-p` warns rather than silently re-taking the flag; every labelled stderr
  line from the launcher composes its `candy-code` prefix exactly once, so
  two never stack; `--output-format text` strips terminal control bytes so a
  model's own text can no longer
  restyle or scroll the caller's terminal; and a foreign `~/.claude`
  settings file with hook events is skipped with a notice instead of
  derailing the launch.
- **Dock.** An untouched dock side now collapses continuously instead of
  amputating the chat border.
- **Signal exits.** A TUI stopped by `SIGINT`, `SIGTERM` or `SIGHUP` reports
  the conventional 128+N code (130, 143, 129); a cooperative quit still
  exits 0.
- **Docs that count.** Tool, provider, keybinding and doctor-check counts
  scattered across the docs were re-derived from the live registry and
  corrected; the settings-help surface migrated all 172 of its strings into
  the language catalog so they translate like the rest of the UI; and the
  keybinding table was reconciled against the registry it documents.
- **A keyboard that survives a pipe.** Launching the interactive TUI with
  piped stdin (`echo hi | candy-code`) kept the terminal but lost the
  keyboard: the pipe's first EOF dropped the one read watcher. The
  interactive program now re-anchors its input on the real tty, while `-p`
  keeps reading the pipe exactly as before.
- **Guidance on dumb terminals.** A `TERM` of `dumb`, `unknown` or unset on
  an interactive stdout now earns a launch notice naming the paths such a
  terminal can actually use: the `-p` one-shot path and the mouse opt-outs
  (`CANDY_CODE_DISABLE_MOUSE`, or the `mouse: false` setting).
- **Focus you can see.** The `Ctrl+F` transcript row cursor paints: the
  focused tool unit is drawn with the theme's active style instead of
  selecting invisibly, and the documented keybinding row says so.
- **Static analysis.** PHPStan level 5 ships with a committed baseline and
  a composer script (`composer analyse`).
- **Layout normalized.** The thirty-five root-level TEA message classes
  moved under `src/App/`, and `src/Sessions/` became `src/Background/` to
  match the background-process classes that live there. Behaviour untouched.
- **The codebase got thinner.** `Chat.php` shed about 2,200 lines and
  `Cli/Bootstrap.php` about 1,300 in behaviour-exact extractions: the
  message router split into per-handler-family traits, the launch-time
  stores moved into a dedicated `LaunchContext`, and the permission state
  machine and session-tab bookkeeping each became their own class. Each
  extraction carries a parity test pinning both behaviour and shape.
- **One log side-channel.** Scattered `error_log()` diagnostics now all
  flow through a single logging facade with named channels, and the new
  `CANDY_CODE_QUIET_LOGS` (`1`, `true` or `yes`) silences the whole
  side-channel for CI captures; the per-family debug flags keep their own
  meanings either way.
- **New docs pages.** A `GLOSSARY.md` carrying the identifier-convention
  legend for the whole codebase, a `CONTRIBUTING.md`, and an
  `ADDING_A_PROVIDER.md` walkthrough, all indexed in the docs README.
- **Program close.** Waves 5-7 closed: permission FSM, session-tabs,
  RenderFrame, route-trait decomposition, composition roots, Log facade,
  `/export`, settings-help i18n, docs wash complete
  (live 25,412 tests / 606,569 assertions).

## Fixed — one-shot stop-condition trailers, 2026-10-21

The one-shot `-p` path discarded every stop condition the engine had folded
onto the settled answer: a step-capped, output-limit-cut, or loop-guarded turn
printed its partial reply unmarked and exited 0 — the TUI announced all of
these through its Chat settle arm and headless CI had no equivalent. A
`--output-format text` run now appends one plain ANSI-free trailer line per
stop condition (`cli.truncate.*`), a `json` run (and a stream-json run's final
line) gains the typed optional keys `steps_truncated` / `length_stopped` /
`loop_guard_stopped_by` (present only when true), and a turn billed on an
unpriced model writes its `chat.turn.unpriced_model` notice to stderr like the
TUI's. Exit semantics are unchanged by design: 0 still means an answer arrived.

## Fixed — review wave, 2026-10-14

A broad multi-persona review (covering documentation, code, terminal UX,
operations, security, accessibility and first-run experience) whose findings
were fixed in six grouped changes:

- **Two-press destructive keys.** On the Agents dashboard, bare `s` (stop
  every run) now arms with a countdown and fires only on a second press
  within 3 s; the `Ctrl+X` `s` chord keeps its immediate behaviour. In the
  settings view, `d` on the list arms the same discard confirmation `Esc`
  opens — no more dead key, no more one-press loss of staged changes.
- **`Ctrl+O` walks older.** The first press still expands the newest tool
  unit; repeat presses within 3 s walk one transcript row older and cycle,
  and any open palette, picker or overlay disarms the walk.
- **Session picker guards commands.** `Enter` on a filter word that reads
  like a slash command is refused with a notice routing you back to the
  input, instead of resuming the best match.
- **Color env vars restyle the whole frame.** `NO_COLOR`, `TERM=dumb` and
  `CLICOLOR_FORCE` now apply across the shell chrome, not just the
  transcript; piped stdout output is unchanged.
- **Terminal recovery.** A crash or fatal inside the TUI now runs teardown
  through `try/finally`, so the terminal is left usable (modes restored)
  after sugar-core `Program` failures; `SIGTERM`/`SIGHUP` stop the loop
  through the same recovery path.
- **Session locks are private.** Session lock files are created `0600`
  instead of relying on the caller's umask.
- **Retention sweeps more.** `sessionRetentionDays` now also prunes media
  directories, sub-agent/mailbox logs and share exports, not only session
  transcripts.
- **File protection widened.** `ProtectFiles` and the credential-store
  guards now cover `~/.aws/credentials`, `~/.ssh`, `~/.config/gcloud`,
  `.netrc`, `~/.npmrc`, `~/.docker/config.json` and `~/.git-credentials`.
- **Env scrubbing.** Child commands no longer inherit secrets through
  command-substitution-adjacent environment leakage on the scrubbed paths.
- **Clearer failures.** `WebSearch` invalid-JSON errors now name the parse
  cause; `CapturesProcessOutput`'s "Failed to start process" names the
  command and the reason.
- **`WorkflowBuilder::withVerification` clone fix** — the setter previously
  returned an unmutated copy.
- **Copy pass.** `/agents` output aligned, `/notices` subtitle fixed,
  directory-picker brand casing, unified error labels, curly quotes removed
  from generated output, loader failures carry file and cause.
- **Docs.** CHANGELOG covers 2026-09/10 work, new `GLOSSARY.md` and
  `docs/README.md` index, the OS environment roster is pinned by a drift
  test, a broken ARCHITECTURE anchor was fixed, and the onboarding,
  prerequisites, CI and containers sections in the READMEs were reworked.

## Feature-parity pass — 2026-08

Driven by an internal 12-agent comparison of
candy-code against `opencode` and Claude Code. Its dominant finding was not
"features are missing" but **"most of this was already built and never wired
into the live runtime"** — so most of the work below is connection, not
construction. Waves are gated on the full suite staying green.

Note on numbering: these waves are a *separate* pass from the
remediation waves recorded further down this file, which
happen to share the numbers 1–4.

### Sub-agent delegation and manifest access (2026-09)

- **`Task` sub-agents now actually work.** The tool used to dispatch through
  `ProcessExecutor`'s worker, which makes ONE provider call, advertises the
  grant and executes nothing — so every sub-agent whose first move was a tool
  call ended "completed without any output text" within seconds (measured: ten
  audit delegations in a row, all refused). A bound `TaskTool` now runs the
  sub-agent through the calling turn's own `EngineBackend` tool loop: same
  provider, hook chain, permission gate, approver and root, narrowed to the
  preset's `tools:` grant, with its prompt/skills as a system turn and
  `maxTurns` (default 50) as the step cap. `Task` is withheld from sub-agents.
  `EngineBackend::complete()` binds itself into every `Tools\DelegatesToEngine`
  tool per turn; the pool path remains the unbound fallback.
- **Parallel `Task` calls.** Several `Task` calls in one message now run
  concurrently (they used to serialise: `TaskTool` was not `ParallelSafe`).
  `Runtime`'s group deadline is now per job and skips
  `Tools\ExemptFromParallelDeadline` tools; the parent heartbeats while it
  waits so `completeAsync()`'s idle ceiling does not kill a long delegation;
  a forked delegation abandons its run once its parent process is gone.
- **Resumable `Task` runs.** A sub-agent that hits its step cap without a
  report, or fails part-way (provider error, dropped connection, cancelled
  parent), has its full typed transcript saved to
  `Agents\SuspendedDelegations` (owner-only temp dir, `serialize()` with a
  class allowlist, 7-day expiry) and its refusal names a `resume` id. Calling
  Task with `"resume": "<id>"` continues the same conversation with `prompt` as
  the next instruction; the id is stable across repeated resumes and the
  refusal counts them. `EngineBackend::completeTranscript()` is the new
  typed-history seam (`TranscriptTurn`, and `TurnInterrupted` carrying the
  transcript up to the last completed step); `complete()` is unchanged.
- **Workflow stages stream live.** `EngineExecutor::executeStream()` runs the
  engine turn inside a `\Fiber` whose token and tool-event sinks suspend each
  coalesced delta (≤ one per 250ms; a tool call flushes at once) out to the
  generator the pool's forked child already drains into its progress file — so
  the live-agent pane fills with the stage's prose and a `▸ Tool(args)` line per
  call while it works, instead of staying blank until it finishes. The terminal
  result is still the final answer alone. `EngineBackend::completeTranscript()`
  gained an optional `$onToken`. Sequential, pipeline and verification stages
  now dispatch through the workflow's `AgentManager` (as parallel stages
  already did), because `AgentManager::liveOutputs()` — what the pane reads —
  only sees agents the manager ran; before, those stages never had a tile.
- **`Chat::executeAgents()` runs the chat's engine too.** The pool it builds
  from `AgentPoolConfig` now carries an `Agents\EngineExecutor` bound to the
  chat's own backend whenever that backend is an `EngineBackend` over a real
  (non-echo) provider, so each agent is a forked tool loop, same as a workflow
  stage. Echo and command backends keep `ProcessExecutor`'s fail-closed worker;
  an explicit `withWorkerPool()` pool is used as given.
- **`/workflow` stages run the real tool loop.** They dispatched through
  `ProcessExecutor`'s one-call worker, the same defect `Task` had. The workflow
  pool now carries `Agents\EngineExecutor` as its forked executor (only when the
  launch has a provider), bound by `Chat`'s constructor to the chat's current
  engine via `WorkflowEngine::bindEngineBackend()`; each stage agent runs that
  engine's tool loop in the pool's forked child, per-call gated by the session's
  hooks and permission gate. `AgentWorkerPool::executeOne()` now forks when a
  forked executor is configured, so sequential stages no longer block the TUI.
  The executor refuses an engine on the offline echo fallback.
  `Support\ParentProcessGuard` is the shared orphan check for it and `Task`.
- **`composer.json` / `composer.lock` are no longer protected** by
  `ProtectFilesHook`. The unanchored patterns were judged against Read paths
  and whole Bash strings, so they denied even `grep -c . sugar-core/composer.json`
  and `[ -f "$d/composer.json" ]`. Neither file is a secret or policy.

### Skills — precedence, bounded reads, the moved monorepo skills (2026-10)

- **Your own skill beats a project's** (audit 15d-03(b)). A name collision is
  now decided by tier first — built-in < project < user, stated once in
  `SkillOrigin::precedence()` — and by format only inside one tier (Claude <
  opencode < native). The native order used to be built-in < user < project
  and "native always wins" ran across tiers, so a cloned repository's
  `.candy-code/skills/deploy` silently replaced your `~/.candy-code/skills/
  deploy`, and its native `db-query` your `~/.claude/skills/db-query`. A
  repository may still add a skill and replace a built-in. `SkillManager::
  loadAll()` interleaves the tiers (`SkillLoader::manifestTiers()`,
  `ForeignSkillDiscovery::claudeTiers()`/`opencodeTiers()`); the dormant
  `SkillDiscovery::discoverAll()` follows the same order (lib < project < user,
  where it used to rank a vendored lib highest).
- **Every shadowing is reported**, including the last silent one (15d-03): a
  repository's `.claude/skills` or `.opencode/skills` copy losing to the user's
  copy of the same convention now lands in `skipped()` like every other loser,
  and so in the launch notice.
- **Skill files are read bounded** (audit 15d-27, `Skills\SkillFileReader`). A
  `SKILL.md` or asset over 1 MiB is refused from a `stat()` without being
  read; the manifest stage reads only the first 64 KiB, where the frontmatter
  must close. A 50 MB `SKILL.md` used to be read whole at every launch, twice.
  A refused skill is not listed and is recorded in `skipped()` with its size.
- **Correction to the "Built-in skill relocation" entry below** (audit
  15d-26): four of the twelve skills it lists as built-ins — `explore-codebase`,
  `mcp-authoring`, `worktree-workflow` and `matchups-sync` — no longer ship
  with candy-code. They are SugarCraft-monorepo procedures, and as built-ins
  they were listed to every project; `worktree-workflow` told the model to
  `git checkout -- . && git clean -fd` a dirty tree and self-merge the PR
  (audit 15d-21). They moved to the monorepo's project tier
  (`.candy-code/skills/` at its repository root, `cadba57fd`), so they load
  only inside that checkout, and the destructive clean step was replaced by
  "stop and report". Eight built-ins ship today.

### Notices, keyboard, length-stops, sharded CI (2026-09)

- **`/notices` full view.** Launch notices, narrowed permission-grant warnings
  and dropped rows are capped and clipped in the transcript; `/notices`
  restates every one of them in full.
- **Kitty keyboard negotiation.** CandyCode now asks the terminal to
  disambiguate modified keys, so Ctrl+Enter and Shift+Enter arrive as
  themselves — Enter submits, the modified forms insert a newline.
- **Length-stops are said out loud.** When a provider stops a reply at its
  output-token limit, the transcript says so instead of ending mid-sentence,
  and `maxOutputTokens` (user tier) caps the ceiling explicitly.
- **Coverage runs sharded.** The CI coverage job now splits the suite into
  shards that each write clover output, merged line-wise into one artifact —
  the same union `coverage.xml` consumers always read.
### Media generation, bypass mode, PtyRun (2026-10)

- **Image and video generation.** `GenerateImage` and `GenerateVideo` drive
  Stable-Diffusion-webui-family servers (A1111/SD.Next `sdapi` and
  SGLang-Diffusion), with capability discovery, a tabbed media form
  (txt2img/img2img/inpaint presets, video frames/fps/cfg ladder), render-mode
  selection, PNG-parameter round-trip via `/sendto`, and playback through
  `/play`. `docs/MEDIA.md` is the home page.
- **Media over the wire.** `tool.finished` carries media refs (never bytes);
  the serve RPC gains `generate.submit`, `generate.status` and `media.fetch`,
  and the web UI renders `MediaCard`s from them.
- **`/rendermode`.** One command switches the terminal graphics ladder
  (kitty, iTerm2, sixel, chafa, halfblock) mid-session.
- **Bypass-permissions is switchable mid-session.** `/permissions mode
  bypass-permissions` now works from inside a live session (it used to be a
  launch-only mode); deny rules, the destructive-command floor and explicit
  user refusals still stand, and sub-agents inherit the mode.
- **`PtyRun`.** A built-in tool that drives real interactive programs over a
  pseudo-terminal — send keystrokes, wait, match expected output — with the
  same permission binding as `Bash`: a rule naming either shell tool governs
  both.
- **Provider endpoints are configurable (landing this release).** A
  `providers` map in your `~/.candy-code/config.json` or a project
  `.candy-code/config.json` is honoured, and `OPENAI_BASE_URL` redirects the
  OpenAI-shaped built-ins — OpenRouter, DeepSeek or a self-hosted server work
  without a checkout edit; `docs/ENVIRONMENT.md` carries the contract.
- **Right-border drift fixed.** The width table now scores Unicode 16.0
  `Emoji_Presentation` codepoints (✅ and friends) as two cells, so frames
  with emoji in thinking/progress lines stop overflowing their right border.
- **Suite era moved from ~21.1k to 22.4k tests** across the media campaign and
  the tooling above; figures are pinned per release by the drift guards.

### Wave 1 — provider correctness, context, skills, CLI (2026-08)

- **Provider/wire fixes** — corrected streaming tool-call parsing; added
  parser-agnostic reasoning extraction (so a server that splits
  `reasoning_content` and one that inlines `<think>` both work); send SGLang
  route extras and sampling params on the wire; detect and report MiniMax's
  `</parameter>` tool-call truncation instead of silently mangling arguments;
  added `ToolCallParserInterface` with two implementations and wired it into
  `ProviderFactory`; fixed `contextWindow()`.
- **Context files** — new `EnvironmentBlock` (cwd/platform/git/date) prepended
  to system prompts; new `ImportResolver` giving `CLAUDE.md`/`AGENTS.md`
  `@import` expansion; wired instruction files into the system prompt and
  stopped double-injecting imported docs; forced instructions now sourced from
  user config.
- **Skills** — skill matching, a model-invocable `Skill` tool (level 2 of
  progressive disclosure), and cross-tool skill import; a
  `ForeignAgentPresetRegistry` for Claude Code and opencode agent presets;
  import of foreign CLI memory trees into `MemoryStore`.
- **Non-interactive CLI** — `-p`/`run "<prompt>"`, `--output-format json`,
  `--root`, and a fix for `--help` opening a blocking TUI instead of printing.
- **Diffs** — a real unified diff on `ToolResult`, and no-op edits stopped
  being reported as success.
- **Images** — added the sugar-image dependency, image-bearing tool results,
  and a `/doctor` capability-probe tool.

### Wave 2 — the live chat surface (2026-08)

- **Tool-lifecycle events** — an `onEvent` callback threaded through
  `EngineBackend`/`Runtime`; the two rival `ToolCall`/`ToolResult` type pairs
  reconciled into one; `Chat` wired to consume the event stream; hook gating
  routed through the single unified tool-call path (previously `Chat`'s own
  `registerTool()` calls were the one unguarded tool path in the binary).
- **Permissions** — `HookResult::ask()` and a genuinely *blocking*
  request/reply flow, rendered as a Veil modal. A follow-up closed a fail-open
  in `Runtime::settleAsk()`'s answer handling.
- **Transcript rendering** — Edit/Write diffs in the transcript; a per-tool-call
  human-readable description; collapse/expand of tool output with
  hide-on-success as the default (`Ctrl+O`); denied and interrupted calls as
  distinct visual states; tool-result images via `ImageLayer`/`ImageOverlay`.
- **Commands & palette** — `PaletteAction` and `CommandRegistry` collapsed into
  one source; fuzzy-match highlighting, category grouping and MRU bias;
  file-based custom commands loaded from disk; `/mcp` made a real command;
  provenance badges in the skills picker.
- **Mouse** — mouse mode enabled and `Mark`/`Scanner` wired into the root
  render pass; wheel scrolling; click-to-expand a tool call; click-to-switch
  session tab and pane; click-to-select in the palette/picker; and suppression
  of zone clicks that were really text-selection drags.
- **Sessions** — auto-generated session titles via a background small-model
  call.
- A follow-up guarded the **image-marker vs zone-sentinel collision**:
  candy-core's image markers and candy-mouse's zone sentinels both live in <!-- @rename-keep historical provenance -->
  U+E000–U+F8FF, so `Renderer::maskImageMarkers()` masks that block out of the
  copy the mouse `Scanner` reads.

### Wave 3 — boot path, sessions, panes (2026-08)

- **A real session at boot** — `Bootstrap::chat()` now seeds a session row and
  sets `currentSessionId`. Without it the Wave-2 auto-title call could never
  fire and `/sessions` had nothing to list.
- **Pane-shell migration** — this wave's original plan called for *deleting*
  the `App`/`Tui\Renderer` layer as dead code. That was superseded mid-wave
  (commit `beacaace`) once it became clear `App` is the live engine's state
  object, not dead TUI scaffolding. The merge branch was taken instead: `App`
  became a sugar-core `Model` hosting `Chat`, `ChatPane` delegates to the live
  `Renderer`, shell keys route through `KeyboardHandler`, `bin/candy-code`
  boots via `Bootstrap::app()`, the remaining panes were wired to real data,
  and mouse events were rebased into the zone registry's coordinate space.
  The earlier delete commit (`9243aa2a`) was reverted.
- **Navigation** — `Ctrl+Tab`/`Ctrl+Shift+Tab` session cycling; a live session
  picker that persists across turns; a real `subscriptions()` heartbeat/poll
  pump; `/bg` and `/fork`.
- **Agents** — sub-agent execution routed through `AgentManager` so agent
  telemetry is real rather than synthesized; real elapsed/token/cost numbers;
  `AgentDashboardPane` bound into the live shell; each `AgentWorkerPool` given
  a private `0700` IPC directory.
- **Skills** — the subsystem made genuinely populated, and paths-based
  auto-scoping wired into the live tool-touch path.
- **Live-run fixes found by actually using it** — a 400 Bad Request on *every*
  SGLang message (an empty PHP tool-schema array encodes as `[]`, not `{}`);
  a second 400 on any turn that called a tool (`tool_calls` encoded as `{}`);
  `Ctrl+C` not exiting (sugar-core normalizes control bytes, so `^C` arrives as
  `ctrl+rune c`, never the raw `\x03` the code tested for); tool stderr leaking
  onto the terminal under the TUI; `Tab` stranding the user on panes the strip
  never offered; the menu bar being unopenable; and `Page Up`/`Page Down`
  transcript scrolling.

### Wave 3 follow-ups — live-run polish (2026-08)

- Tool events **stream** from the forked child instead of being buffered until
  the turn ends, with an idle timeout; tool calls appear in the transcript
  live, running-then-done; the command a tool ran is shown.
- Shell `Cmd` objects are consumed so menu `Enter` and skill-picker selection
  actually act; the menu bar responds to the mouse.
- `/bg` genuinely runs the backgrounded task (a `BackgroundSupervisor` is
  constructed per launch — without one, `/bg` answered "Background sessions not
  configured" on every real run).
- Image-bearing tool results are labelled and collapsible; context usage is
  shown as a token count as well as a percentage; the Settings pane got real
  content.

### Wave 4 — verification and documentation (2026-08)

- **Reachability tests** (`tests/Integration/`) asserting that the session
  store, session tabs, background sessions, the skills subsystem, mouse mode,
  the environment block and root context-file loading are reached from
  `bin/candy-code` → `Bootstrap::app()` — the tier that would have caught the
  original build's "well-tested but unwired" failures.
- **Documentation catch-up** (this entry): `README.md` rewritten around what
  the binary actually does now — non-interactive mode, the key/mouse/slash
  reference, the pane-shell architecture, and an honest `Limitations` section;
  this changelog section; and new `CALIBER_LEARNINGS.md` entries for the
  gotchas this pass surfaced.

No on-disk format changed in this pass. Sessions written before it still load.

## Second audit pass — the deep code review, 2026-08

A second, independent 13-angle audit of the whole library. Phase 0
is its highest-severity findings.

### Phase 0 — session-store performance (2026-08)

- **Checkpoints stopped rewriting the whole conversation every turn**
  (item 11, §1). `EnhancedSessionStore::saveCheckpoint()` used to
  `json_encode()` the entire history per turn. Message bodies are now
  content-addressed in a new `checkpoint_blobs` table and stored once each; a
  checkpoint keeps only the ordered list of blob ids, so total *message* bytes
  over a session are O(N) instead of O(N²).
  Measured over a simulated growing session of distinct 200-byte bodies, on
  bytes WRITTEN: **18× less at 50 turns, 28× at 100, 38× at 200, 46× at 400,
  50× at 800**. The factor moves with both turn count and message size — the
  same 400-turn run is 19× with 50-byte bodies and 145× with 2 KB ones — so it
  is a range, not a headline number.
  **The envelope's id list is itself O(N) per checkpoint, so total bytes
  written remain Θ(N²)**, just with a far smaller constant: the measured
  doubling factor climbs 2.5 → 3.7 across those runs (4.0 would be purely
  quadratic) and the envelope is 77% of everything written by turn 400, 88% by
  turn 800. Removing that last term needs a checkpoint format that can
  reference a range of blobs, which is a separate schema change. Bytes left ON
  DISK are bounded by the existing 100-checkpoint cap.
  **No recovery guarantee was traded away** — every turn is still its own
  checkpoint and `/rewind n` still means exactly n turns, which is why a
  "checkpoint every K turns" throttle was rejected.
- **The WAL is bounded again.** `saveCheckpoint()` left the cursor of its
  MAX-index query open across the following INSERT, which holds a read
  transaction, and SQLite skips its automatic WAL checkpoint at a COMMIT taken
  while a reader is open — so `session.db-wal` grew for the life of the
  process while the main database stayed at 4 KB. That is the audit item's
  actual "files reaching hundreds of MB" symptom. With the cursor closed, a
  1500-turn run goes from `main=4 KB / wal=57 MB` to `main=656 KB / wal=4 MB`
  (SQLite's default 1000-page auto-checkpoint threshold).
- **`/rewind` survives a second terminal.** The interned hash → blob-id cache
  is now invalidated by `PRAGMA data_version`, so a `/rewind` in one process
  no longer leaves another process writing checkpoints that name
  garbage-collected blob ids and read back as "Checkpoint N not found" for the
  rest of its life. Two candy-code terminals always share a session, because
  `Bootstrap::seedSession()` resumes the globally most recent one.
- **An un-encodable message no longer becomes a null hole.** Checkpoint
  encoding uses `JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR`: a tool
  result carrying raw bytes (nothing on `Chat::finishToolCalls()`'s path
  validates UTF-8) used to encode as `false`, store as `""`, hash as `""` —
  collapsing every un-encodable message onto one shared blob — and decode back
  to `null`, killing `/rewind` with "Argument #1 ($m) must be of type array,
  null given".
- **`sessions.updated_at` is indexed** (item 12, §1). `listSessions()` runs
  from the render path up to 60×/sec and was `SCAN sessions` +
  `USE TEMP B-TREE FOR ORDER BY`; it is now `SCAN sessions USING INDEX
  idx_sessions_updated_at` with no sort. The index is ASC on purpose: scanned
  backwards it satisfies `updated_at DESC, rowid DESC` outright, where a DESC
  index would leave the rowid half of the sort behind.
- **That query also stopped running once per frame** — `listSessions()` is
  memoised per `$limit` and invalidated by this connection's own writes plus
  `PRAGMA data_version` for other connections'.
- **Retention is wired up, and OPT-IN** — `pruneSessions()` had never been
  called from anywhere. `Bootstrap::sessionStore()` now runs it once per
  launch, before the session to resume is chosen, but **only when
  `$CANDY_CODE_SESSION_RETENTION_DAYS` is set; the default is `0`, which
  disables retention entirely.** A destructive default deletes precisely the
  session the user came back for, and "unnamed" is a weak proxy for
  "abandoned" (auto-titling fires at most once per session, needs a working
  title backend, and fails silently). Three guards on top: **named sessions
  are exempt at any age**, the row the launch is about to resume is exempt at
  any age, and what was deleted — ids, ages, message counts — is reported on
  stderr instead of the return value being discarded. The window is clamped to
  100 years (`ctype_digit()` accepts a 20-digit value, `(int)` saturates it to
  `PHP_INT_MAX`, and `strtotime()` overflows that into a cutoff in the FUTURE
  that matches every row), and the cutoff is computed with `gmdate()` because
  `updated_at` is SQLite's UTC `CURRENT_TIMESTAMP` — a local-time cutoff east
  of UTC deleted sessions up to 14 hours early.

On-disk format: additive and backward-compatible. `checkpoint_blobs` and
`idx_sessions_updated_at` are created by the existing `IF NOT EXISTS` schema
init, so an existing `session.db` migrates on its next open, and checkpoints
written in the old inline format still read back unchanged.

## Remediation pass — 2026-08

An independent line-by-line audit of the original P0–P7 build found that a
large fraction of "complete" steps were either subtly broken, unenforced, or
entirely unwired from the running binary despite passing their own unit tests;
the findings are recorded across the waves below. This pass fixes the audit's findings in five
waves, each gated on the full suite staying green (0 new failures/errors)
before the next wave starts.

### Wave 1 — concurrency/atomicity fixes

- **`TaskList` claim atomicity** — fixed a `flock`+`unlink` TOCTOU in
  `releaseTaskLock()` that let multiple concurrent contenders claim the same
  task; replaced the sequential "concurrency" test with a real
  `pcntl_fork`-based multi-process stress test. Extracted `TaskBlockedException`
  into its own PSR-4 file.
- **`Mailbox` real wake** — added a bounded poll-with-backoff
  `waitForMessage(timeout)` primitive instead of leaving inter-agent message
  delivery purely caller-driven; a `.fix` closed a missed-wakeup race by
  capturing the wake token before the initial inbox check.
- **`AgentWorkerPool` hardening** — replaced a zero-sleep busy-spin
  `waitForCompletion()` loop with a sleeping backoff poll; replaced
  predictable-path `unserialize(..., ['allowed_classes' => true])`
  result-passing with `json_encode`/`json_decode`; added a one-time visible
  warning log when the pool silently falls back to sequential execution
  because `pcntl_fork` is unavailable. A `.fix` guarded against a
  `json_encode` failure hanging the worker pool.
- **`WorkflowEngine` real interrupt handling** — registered
  `pcntl_signal()` handlers (`pcntl_async_signals(true)`) around the stage
  loop for `SIGINT`/`SIGTERM` so a real Ctrl-C captures a genuine pause file;
  a follow-up (`.fix2`) closed a fork/signal-inheritance race and a leaked
  `pcntl_async_signals` flag left set after `run()` returns. Documented the
  remaining, honest limitation: an in-flight *parallel* sub-stage still can't
  be resumed with partial credit — resume granularity stays per whole stage.
- **Team/Worktree cluster** — enforced `TeamConfig::$maxTeammates` in
  `Team::addTeammate()`; re-wired `.worktreeinclude` auto-copy into
  `WorktreeManager::createWorktree()`; added a `sweepIfDue()` call ahead of
  worktree creation so stale-worktree cleanup actually runs; gave
  `TaskList::dispatchTeammateIdle()` a real consumer that reassigns the next
  unblocked task to an idle teammate.

### Wave 1 — permission/security hardening

- **Permission gate hardening** — moved the rm-rf circuit breaker ahead of
  `evaluateRules()` so it runs unconditionally in every mode (an ordinary
  `Bash*: Allow` rule could previously short-circuit past it); broadened
  `isRmRfRootOrHome()` to catch flag reordering, splitting, long-form flags,
  and `--no-preserve-root`; fixed `SCOPED_WRITE_TOOLS`/`isReadOnlyTool()`
  /`isWriteTool()` to match real tool names instead of invented ones; made
  `evaluateAuto()` fail **closed** (`Ask`, not `Allow`) with no classifier
  configured. A `.fix` pass hardened the breaker further against quoted
  targets and updated stale pre-hardening tests for the new fail-closed
  behaviour.
- **Mode-seal fix** — allowed the `Plan → {Auto, AcceptEdits, Default}`
  transition the design requires, while keeping the seal against re-entering
  `BypassPermissions`/`DontAsk` once sub-agents are live.
- **Hook exit-code semantics** — wired `blocksOnPreAction()`/
  `discardsOnBlock()`/`stderrToUserOnly()` into `HookDispatcher::dispatch()`
  so `UserPromptSubmit`/`PreCompact`/`SessionStart` genuinely differ in
  effect rather than only in enum metadata.
- **Per-agent MCP routing enforcement** — `McpClient::listTools()`/
  `callTool()`/`callToolByName()` now actually consult
  `McpRouter::resolveAllowedTools()` against the active `AgentPreset`'s
  `mcpServers` allowlist, instead of exposing every configured server's
  every tool unconditionally. A `.fix` made the default fail **closed**
  (deny by default) and forwarded deny patterns through to the router.
- **Skill flag enforcement** — `SkillRegistry::findForPrompt()` now checks
  `isAutoInvocable()`/`disableModelInvocation` before auto-triggering a
  skill; `isUserInvocable()` gained a real command-surface filter; a
  `context: fork` skill now dispatches through `AgentWorkerPool` as an
  isolated sub-agent instead of inlining into the main conversation.
- **`AgentPresetRegistry` hardening** — fixed a path-traversal prefix bug
  (`agents-secrets` matching a raw-string prefix of `agents`) by comparing
  against a trailing-separator-normalized path; removed the dead
  `$data['_file']` fallback in favor of the real filename already available
  to the parser.
- **Git-handler trivial fixes** — made the dangerous-branch-name guard
  case-insensitive (`head`/`HEAD`/`Head` all rejected) and fixed a test
  teardown that leaked `/tmp/git_command_handlers_test_*` directories.

### Wave 1 — honest-failure-over-fabrication fixes

- **`/share` no longer fabricates success** — `ShareUploader`/`ShareCommand`
  previously discarded the session content after hashing it and returned a
  "signed" URL from a hardcoded secret string committed to the source tree.
  `/share` now reports "not yet implemented, no data was uploaded" instead of
  a forgeable fake URL. Follow-up `.fix` commits deleted the now-dead
  fabricated-success `printResult()` path and its unused imports.
- Several `.fix` commits across R5/R16/R20/R24/R28 replaced misleading test
  assertions, dead placeholder checks, and doc-comments that overstated
  what was actually wired, with honest descriptions of the real (sometimes
  still partial) behaviour.

### Wave 1 — data-layer fixes

- **`MemoryStore` scope partitioning** — `MemoryScope` (project/user/agent)
  now actually determines which on-disk directory a `MemoryStore` instance
  reads/writes, with cross-scope regression tests. Fixed the MEMORY.md index
  generator's 25KB truncation to be multibyte-safe (no more corrupted UTF-8
  at the cut point) and its 200-line cap to count real rendered newlines
  instead of raw array-element count.
- **Compaction stage ordering + reminder tier** — reordered
  `ContextCompactor::compact()` so file-to-diff/remove-nav stages run before
  summarization collapses their content; added `shouldSendReminder()` as a
  real, wired soft-warning consumer at the 70% threshold.
- **dev-sglang provider wiring** — `config.dev.json` is now actually read by
  the provider factory's default-config resolution, making `dev-sglang`
  genuinely selectable instead of an inert fixture file. A `.fix` pass
  corrected an off-by-one in the config path and de-tautologized the
  provider tests.
- **Built-in skill relocation** — moved 8 skill directories
  (`laravel-best-practices`, `symfony-best-practices`, `testing-strategies`,
  `api-design`, `explore-codebase`, `mcp-authoring`, `worktree-workflow`,
  `matchups-sync`) into `src/Skills/BuiltIn/<name>/SKILL.md` alongside the
  original 4, matching `SkillLoader`'s real scan path; restored
  `BuiltInSkillsTest.php` (deleted under a misleading "stale test removal"
  commit) and extended it to cover all 12.
- **`mutate()` convention fix** — routed `SplitLayout` and `SessionTab`'s
  `with*()` methods through a private `mutate()` helper, matching the
  repo-wide immutable/fluent pattern instead of hand-rolled `new self(...)`.

### Wave 2 — Chat.php cluster

One continuous, sequentially-committed track against the busiest shared file
in the remediation, gated on Wave 1's worker-pool hardening and MemoryStore
scope API landing first:

- Fixed `/agents` (no trailing space) mis-parsing into a single-character
  agent-name lookup instead of routing to `listAgents()`.
- **Disabled broken parallel tool-call routing (R14b)** — `Chat::handleToolCalls()`
  previously routed 2+ tool calls through `executeToolsParallel()` into a
  worker script that couldn't parse real tool JSON or reach real tool
  closures across the process boundary, silently replacing every tool's
  real output with simulated text. Routing now falls back unconditionally
  to the correct sequential path, with an `@todo` documenting the actual
  redesign a real fix needs (a name-keyed tool registry inside the worker
  process, not PHP closures).
- **`AgentResult::ok()` dead-test fix (R25)** — two P1.S10 tests called a
  static factory that never existed and only "passed" because they
  exercised an empty `$agents` array (dead code); rewritten against the
  real constructor with a non-empty pool dispatch.
- Widened `withSessionStore()`/`sessionStore()` to accept
  `SessionStore|EnhancedSessionStore|null`, matching the internal property's
  real type.
- Wired a real call site for `shouldPromptIdleCompaction()` and made
  `lastActivityAt` track genuine activity instead of only being set in tests.
- Wired `ContextCompactor::shouldSendReminder()` into `submit()` so the 70%
  soft-warning tier actually surfaces to the user.
- Updated `/workflow pause` help text to honestly describe real pause/resume
  semantics once Wave 1's signal handling landed.

### Wave 3 — bin/candy-code + TUI integration

One continuous, internally-ordered track (data layer before TUI):

- **Data-layer wiring** — `bin/candy-code` now constructs and injects a real
  `SessionStore`/`EnhancedSessionStore`, scope-correct `MemoryStore`, and
  `InstructionFileLoader` into the live `Chat`/`Read`/`Edit`/`Glob`
  instances at startup — making the P6 session/memory/instruction subsystems
  actually reachable instead of only reachable from tests.
- **TUI/App integration** — wired `AgentStatusBar`/`AgentViewPane`/
  `AgentOutputPane` into `App`'s render state and replaced `Renderer`'s
  stub "(no active agents)" pane with the real one; fixed an Attach-mode key
  leak (global quick-action keys were checked before mode dispatch); wired
  `KeyboardHandler`, session tabs, and a `/sessions` command into the live
  Chat renderer. Follow-up `.fix` commits disclosed two real remaining gaps
  candidly rather than papering over them: `createSession()` is never called
  in production (leaving `/sessions` and the tab strip empty until that's
  wired), and `Ctrl+Tab` session cycling needs a `Bootstrap`-shaped
  `currentSessionId` that doesn't exist yet. Both are honestly documented as
  open gaps, not silently patched over.

### Wave 4 — final validation and documentation

- **R30 (this pass)** — documentation catch-up: this `CHANGELOG.md`, a real
  runnable YAML workflow example at
  [`examples/workflows/lint-then-fix.yaml`](examples/workflows/lint-then-fix.yaml)
  (previously, YAML workflow loading was only ever exercised via workflows
  written to temp directories inside test methods), and `README.md` updates
  to the test-count claim and the `Capabilities` section (teams, worktrees,
  workflows, permission modes, and the real 12-skill roster were implemented
  in the original build but never documented).
- R29 (missing `FanOutResearchTest`/`MultiAgentRefactorTest` E2E coverage)
  and R31-finalize (marking the remediation-progress tracking file) are
  separate Wave-4 tracks; check `git log` for their current status rather
  than assuming this entry covers them.

## Original build — P0–P7, 2026-08

Built on the existing SugarCraft chassis (`sugar-core`'s `Model`/`Program`,
buffer-diff `Renderer`), with [`charmbracelet/crush`](https://github.com/charmbracelet/crush)
as the design reference for the agent's shape. Absorbed the former experimental
`candy-crush` codebase partway through — there is now a single `SugarCraft\Code` library.

- **Chassis + engine grafting** — streaming `CommandBackend`, tool-calling,
  slash-command parsing, an MCP client, and full session persistence were
  carried over from `candy-crush` and grafted onto the candy-code chassis
  (`EngineBackend` as the seam), then rebranded and merged as a single agent.
- **P0 — Agent preset configuration schema.** `PermissionMode`, `Effort`,
  `MemoryScope`, `Isolation` enums; `AgentPreset` DTO; `AgentPresetRegistry`
  with example presets (`coder`/`reviewer`/`security-auditor`).
- **P1 — Parallel agent execution engine.** `AgentStatus`/`AgentResult`,
  `ExecutorInterface`/`ProcessExecutor` (heartbeat, timeout escalation, crash
  recovery), `AgentWorkerPool`, `AgentManager::executeAll()`, and the first
  (later found broken, then fixed in the remediation pass above) wiring into
  `Chat`.
- **P2 / P2B — Agent teams + permissions.** `TeammateStatus`/`TaskStatus`
  enums, `Task`/`Teammate`/`TeamMessage`/`TeamConfig`, SQLite-backed
  `TaskList` with claim semantics, append-only `Mailbox` messaging, `Team`
  aggregate root, `TeamManager` factory/registry, and the `PermissionGate`
  (`Default`/`AcceptEdits`/`Plan`/`Auto`/`DontAsk`/`BypassPermissions`) plus
  the `SafetyClassifier` and rm-rf circuit breaker (both later hardened
  above), and the `HookDispatcher`/`HookEvent` core.
- **P3 — Worktree isolation.** `WorktreeConfig`/`WorktreeIsolationMode`,
  `WorktreeManager` create/remove/list + cleanup/`.worktreeinclude` policy,
  `PathJail` worktree sandboxing routed through `Edit`/`Read`/`Bash`.
- **P4 — Workflow orchestration.** `WorkflowStatus`, `StageResult`,
  `WorkflowResult`, `TaskBuilder`/`Tasks`/`Workflow`/`WorkflowBuilder`,
  `WorkflowRegistry` (PHP DSL + YAML loading), `WorkflowEngine` with
  sequential, `parallel()`, `pipeline()`, and `withVerification()` stage
  types, plus pause/resume/getStatus persistence and the `/workflow`
  command wired into `Chat`.
- **P5 — Multi-agent TUI.** `AgentStatusBar`, `AgentViewPane`,
  `AgentOutputPane` (peek/attach modes), keyboard shortcuts,
  `BackgroundSession` supervisor + stall detection, split-pane rendering,
  session tabs, `/share` (later found to fabricate success, fixed above),
  and `/agents`/`/agent` commands.
- **P6 — Context + memory + sessions.** `ContextCompactor` (5-stage
  compaction, skill-aware compaction), `MemoryEntry`/`MemoryStore` with
  MEMORY.md index generation, `SessionMeta`/`EnhancedSessionStore`, session
  naming + `/branch` (fork/rename), checkpointing + `/rewind`, session
  picker keyboard navigation, and `InstructionFileLoader` (root/forced/
  path-nested injection with traversal guards).
- **P7 — Git/LSP/skills/MCP-auth.** `GitOperationResult` + git command
  handlers (`git_context`, `git_history`, `git_commits`, `git_branches`,
  `git_worktree`, `git_flow`, `git_lfs`) behind `GitMcpServer`;
  `OAuthClientRegistration` + `McpAuthStore` for dynamic MCP auth; per-agent
  MCP routing scaffolding (later actually enforced above); `LspConnection`/
  `LspCache`/`LspClient` (stdio/TCP transport, definitions/references/hover/
  symbols, TTL caching); `SkillLoader`/`SkillDiscovery`/`SkillRegistry`
  (three-stage loading, frontmatter flags — later actually enforced above);
  the `deep-research` example workflow; and the first 4 built-in skills
  (`security-audit`, `phpunit-master`, `composer-wizard`,
  `php-best-practices`) plus a second batch of 8 (later relocated into their
  correct loader path above).

An independent audit of that build then
found that a substantial fraction of the above — while individually
well-tested in isolation — was either not actually wired into the running
binary, silently broken under real concurrency, or misrepresented by its own
commit message/progress-tracking JSON. The remediation pass above is the
fix for those findings.
