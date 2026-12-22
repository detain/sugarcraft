# Memory and instruction files

Two separate mechanisms put standing knowledge in front of the model. They are
often confused, so they are documented side by side:

| | **Memory store** | **Instruction files** |
|---|---|---|
| Written by | `/memory add`, the model's `Memory` tool, auto-memory and the dream pass, as markdown files | you, by hand (`/init` drafts one) |
| Lives in | `~/.candy-code/memory/<scope>/<uuid>.md` (`project/<key>/` per project) | `CLAUDE.md` / `AGENTS.md` (or an alias) in the repo; `~/.candy-code/AGENTS.md`, or `~/.claude/CLAUDE.md` where that is absent |
| Reaches the prompt as | a `<project-memory>` block | full documents |
| Scope that reaches the prompt | **`project` and `user`** (as an index; `agent` never) | root files always; nested ones on touch |

---

## The memory store

`MemoryStore` (`src/Memory/MemoryStore.php`) keeps each entry as its own
markdown file with YAML frontmatter, partitioned **by directory** rather than
only by a `scope:` field:

```
~/.candy-code/memory/
├── user/     <uuid>.md …  MEMORY.md
├── project/
│   └── <key>/  <uuid>.md …  MEMORY.md   (one directory per project root)
└── agent/    <uuid>.md …  MEMORY.md

<repo>/.candy-code/memory/
└── project/  <uuid>.md …            (no index file — derived on read)
```

Directory partitioning is the point: `project`, `user` and `agent` entries live
at genuinely different physical paths. The `MEMORY.md` index is per-scope for
the same reason — a single shared index could only ever represent one scope, and
every mutation of scope A would silently overwrite what the index last said about
scope B. Touching one scope never reads, writes or deletes another's index.

The index is regenerated on every mutation and is bounded at
`MAX_INDEX_LINES = 200` and `MAX_INDEX_BYTES = 25 * 1024`. It carries no
timestamp: its bytes depend on the scope's notes alone, and an index whose bytes
would not change is not rewritten.

**A repo's store writes no index file**. The repo-local store
(`<repo>/.candy-code/memory/`, below) is git-visible, and an index file there is
a second file that every note change edits: two branches that each add a note
both rewrite `MEMORY.md` and conflict on it, although the notes themselves merge
cleanly. The index is derivable, so that store (`MemoryStore::forRepository()`)
keeps only the notes, and `loadIndex()` derives the same bytes from them on read.
A `MEMORY.md` an earlier build generated in a repo scope is removed on the next
change to that scope, so it does not sit in the tree going stale; one written by
hand (anything not opening with the generated `# Memory Index (` header) is left
alone. The home store under `~/.candy-code/memory/` is in no repository and
keeps its index file.

**The home store's `project` scope is keyed by project.** It used
to be one directory for every repository, so a note written with `--scope
project` where the repository could not host `.candy-code/memory` (a read-only
checkout, a `.candy-code` symlinked out of the tree) — and every note older than
the repo store — was rendered into the `<project-memory>` block of *every*
repository, under a header calling it a note recorded for this project. A launch
now builds the home store with `MemoryStore::forProject()`, which keeps the scope
at `project/<key>/`: `<key>` is the project root's last path segment plus a
16-hex hash of its canonical path (`MemoryStore::projectKeyFor()`), so two
checkouts both named `app` never share one. The root is the one every
`.candy-code/*` lookup uses — the repository, on a launch from one of its
subdirectories ([`SETTINGS.md`](SETTINGS.md)). Listing, search, `get`, the index
and the unreadable-notes scan all see this project's directory alone; the
`user` and `agent` scopes are not project-shaped and stay shared.

**Notes written before keying bind to the first project that reads them.** Any
`*.md` left directly in `~/.candy-code/memory/project/` is moved into the
keyed directory of the first launch that touches the scope
(`MemoryStore::bindLegacyProjectNotes()`; `rename()`, so two launches racing in
different roots each take a file at most once, and a name the keyed directory
already holds is left in place). The launch says so once, in both channels — one
row giving the count, the project root and the directory the notes now live in.
A `-p` run that does the moving leaves the record
for the next interactive launch to report. If a note landed in the wrong project,
move its file into the right project's directory beside it.

### Note ids

A note's id is its **file name without `.md`**. That is the id `/memory list`
prints and the one `/memory edit` and `/memory delete` take. `/memory add` mints
a 32-hex UUID, but a hand-written `deploy-notes.md` is the note `deploy-notes`,
and a copied file (`cp <id>.md deploy-variant.md`) is its own note,
`deploy-variant`. The frontmatter `id:` is a copy the store writes and never
reads: it may be missing, and a stale one, such as a copied file's, is rewritten
from the file name on the next edit. The listing once showed the
frontmatter id while the commands looked the file up by name, so such notes were
listed under ids nothing could edit or delete.

An id is letters, digits, `.`, `_` and `-`, at most 64 characters, not starting
with `.`, and never `MEMORY` (the index's name, in any case). The id becomes the
note's path, so the commands refuse anything else, including a path separator
and `..`. A note file whose name is not a valid id (`my notes.md`) is skipped
and reported, like an unreadable note, instead of being listed under an id no
command accepts.

### Hand-edited notes

The first project-scope save into a repo plants `<repo>/.candy-code/memory/.gitignore`
(`*`) and says so in the save reply, so raw notes are not one `git add .` from
shared history. It is planted once and never overwritten: delete it (or
hand-write your own) to commit the notes.

Notes are plain files and a repo's `.candy-code/memory/` is git-visible, so the
reader tolerates the edits people actually make: an unquoted date
(`createdAt: 2024-01-01`, which YAML returns as an int timestamp), a bare
`tags: x` (read as `[x]`), omitted `createdAt`/`modifiedAt` (the file's mtime
stands in), and a `---` inside a value (the frontmatter ends only at a whole
`---` line). A note it cannot read — no frontmatter, a frontmatter that is not a
`key: value` mapping, a missing or non-string `type`/`scope`, a date it
cannot parse, a `tags:` that is not a list of strings — is **skipped**, never
fatal: the rest of the store, and every turn's `<project-memory>` block, keep
working. `MemoryStore::skipped()` returns the skipped files as path => reason
, and the `<project-memory>` block reads it: a project note that
could not be read is announced in one bounded line under the listed notes —
naming at most three files, each with its reason, fence-escaped and clipped like
a note — so a missing note is visible to the model instead of silently absent.

The person who wrote the note is told too, outside the prompt. At launch,
`MemoryStore::unreadable()` reads every scope of both stores the session uses
(`~/.candy-code/memory` and the repo's `.candy-code/memory`), and one aggregate
row reaches the transcript and stderr (a `-p` run, which has no transcript to
show, prints it on stderr), worded by `UnreadableNotes::notice()`:

```text
2 memory notes could not be read and were skipped (project: 1, user: 1); they are not in the prompt — `/memory list <scope>` names each file and why
```

`/memory list <scope>` ends with an **Unreadable notes** section naming each
skipped file of that scope and the reason, and `/memory search` (which reads
every scope) names all of them. A store with nothing unreadable adds nothing to
either answer.

A note written in a legacy encoding is **not** skipped: bytes that are not valid
UTF-8 are replaced with `?` when the note is read. Before the scrub existed,
the YAML reader refused such a note outright, and a body that slipped through
reached the system prompt raw and failed every provider request's JSON encode.

### A naming mismatch worth knowing

The `MemoryScope` enum's cases are `User`, `Project`, `Local` — but every
string-based caller says `user`, `project`, `agent`, and `local` appears nowhere
else in the codebase as a memory spelling. (The only other live `'local'` in
`src/` is the MCP transport alias — `McpClient::TYPE_ALIASES` — the same
word naming an opencode stdio server, a different vocabulary entirely.)
`MemoryStore::normalizeScope()` therefore maps
`MemoryScope::Local` **onto the string `agent`** so the two vocabularies name one
physical scope. Without that mapping, a caller passing `MemoryScope::Local` would
write into a `local/` directory no string-based caller ever looks at.

Every public method that takes a scope accepts `string|MemoryScope`.
`search()` and `get()` take no scope at all — they read every scope
subdirectory.

### `/memory`

```
/memory list [scope]                      list one scope (default: project)
/memory add <content> [--scope <scope>]    scope: project (default) | user | agent
/memory search <query>                    ranked keyword search, across every scope
/memory delete <id>
/memory edit <id> <new_content>
/memory clear --scope <scope> --confirm
/memory import claude|opencode [--scope <scope>] one-shot import of a foreign tree
/memory export [path]                       bundle every note into one markdown file
/memory log [count]                       the memory history, newest first (default 20, at most 200)
/memory restore <commit>                  memory as it stood at <commit>, as a new commit
```

`--scope` may come before or after the content, and `list` and `add` both
default to `project`. An `add --scope agent` reply says that agent-scope notes
are listable but never reach the prompt. `add` creates the entry with
`type: pattern` and no tags; `MemoryEntry` supports `pattern`, `convention`,
`decision`, `preference` and `intent`, but the chat command only ever writes
the first (the `Memory` tool's `save` takes any of the five, and tags — and an
`intent` additionally requires its `when:` trigger, below).

`search` is a keyword search ranked by BM25. Every word of the
query must appear in a note's content, type or tags, in any order; a word also
matches as a prefix and through the porter stemmer, so `deploy` finds
`deploying`. The best match is listed first, and a word in a note's tags counts
for more than the same word in its body. A note that contains the query only as
a substring (`oy-sta` inside `deploy-staging`) is still found and follows the
ranked ones, so nothing the earlier substring scan found is lost. Query syntax
is never interpreted: `OR`, `NEAR`, `-` and `:` are searched as words.

The ranking comes from `Memory\MemorySearchIndex`, a SQLite FTS5 index that is
only a cache of the note files. Every search re-syncs it first: a note whose
size or modification time changed since it was indexed (a hand edit included)
is read again, and a deleted note leaves it. The home store keeps the cache
beside its scopes as `~/.candy-code/memory/.search-<key>.sqlite` (owner-only,
a dot-file no listing reads; deleting it loses nothing). A repository store
keeps its index in memory, so no cache file ever lands in the checkout. A PHP
build whose SQLite lacks FTS5, or a cache that cannot be opened, falls back to
the case-insensitive substring scan, in file order; a damaged cache file is
deleted and rebuilt by the next search.

**History.** The home memory directory, `~/.candy-code/memory`,
is a git repository of its own (`Memory\MemoryHistory`), started — with a
first commit, `memory: start history`, that holds only its `.gitignore` — the
first time a changing `/memory` sub-command runs or `/memory log` is asked. Every `add`,
`delete`, `edit`, `clear` and `import` that changes a file is one commit
(`memory: /memory add`, …), and anything that changed since the last commit —
a `Memory` tool save, auto-memory, a hand edit — is committed first under
`memory: changes made outside /memory`, so no command is credited with a change
it did not make. `/memory log` records any such change and then lists the
commits: id, time and subject. `/memory restore <commit>` takes a hex commit id
from that list (never a branch, range or option), commits what is on disk, puts
every note back as it stood at that commit — notes added since are removed —
regenerates the `MEMORY.md` indexes, re-applies the notes' `0600`, and commits
the result as `memory: restore to <id>`. A restore is a new commit, not a
rewind, so it is undone by restoring the commit before it. The search cache,
the auto-memory throttle, the compaction journal, the dream pass's cursor and
the atomic writer's temps are `.gitignore`d — the journal is an append log the
dream pass reads, not curated memory, and a restore must not rewind it into
entries already folded in (a directory whose history started before this rule
keeps its older `.gitignore`). A dream pass commits its own changes (see
[Dream pass](#dream-pass)). Only the home directory is
versioned: a repository's `.candy-code/memory/` already lives in the user's
own checkout, where a nested `.git` would be an embedded repository, so there
`/memory log` and `/memory restore` say so instead.
What an automatic pass changes there is copied into the home directory first
(see [Undoing an automatic change](#undoing-an-automatic-change)). Every git call is pinned to
this directory's own `.git` (never discovered, so a home directory that is
itself a dotfiles repository is never written to) and runs through
`Workspace\GitRunner`, the bounded spawn checkpoints use, with hooks, signing
and pagers off and a fixed `candy-code` identity. Without `git` on `PATH` the
history is simply not kept, and `/memory log` says so.

If no store was wired, `/memory` answers "Memory store not configured" rather
than failing. `Bootstrap::memoryStoreOrNull()` exists for the same asymmetry:
`MemoryStore`'s constructor throws when `~/.candy-code/memory` cannot be
created or is not writable, which is a real reason for `/memory` to report a
failure and *not* a reason to refuse to launch. A broken optional input costs
the feature, never the turn.

The server surface the web app's Memory panel rides (`memory.list`,
`memory.search`, `memory.add`, `memory.edit`, `memory.delete`, plus the history pair
`memory.log`/`memory.undo`) is routed
through the same `Memory\MemoryWriter` as this command. A `project`
listing therefore carries both stores — the repository's notes first, then the
home ones — and every row is badged with the `source` store it came from,
because an id alone does not say which tree holds the file. An add reports the
store its note landed in, and says so out loud when a project note fell back
to the home directory. Edits and deletes resolve the id through the writer, so
they mutate the owning store's file. And each mutation commits the home
history under its own subject, `memory: panel <verb>`, exactly like the
command's `memory: /memory <verb>` commits; a note saved into the repository
is versioned by the user's own checkout, not by the memory history, as ever.

### The `Memory` tool

The model reads and writes the same notes through the `Memory` tool
(`src/Tools/BuiltIn/MemoryTool.php`). One `action` per call:

| Action | Arguments | Does |
|---|---|---|
| `view` | `id` (optional) | the note in full, with its type, scope and store; without an `id`, the whole index grouped by scope and store |
| `save` | `content`, `scope` (`project` default, or `user`), `type` (`pattern` default, `convention`, `decision`, `preference`, `intent`), `tags`, `when` (required with `intent`) | a new note; content over `ProjectMemoryWriter::MAX_CONTENT_BYTES` (8192) is refused — the `memory.projectNoteMaxBytes` setting (`config.json` only, read as each project note is written) moves the cap a note written into the repository is held to |
| `str_replace` | `id`, `old_str`, `new_str` | replaces the one occurrence of `old_str`; zero or several occurrences are refused |
| `delete` | `id` | removes the note |
| `recall` | `query`, `source` (`notes` default, `sessions`, `journal`) | `notes`: the notes whose content, type or tags match the query, best first (the `/memory search` ranking), at most 20. `sessions`: snippets from this project's earlier sessions, the current one excluded, at most 8 — needs the session search index the `/`-side body search builds. `journal`: the recent compaction journal entries through `CompactionJournal::recentView()`, oldest first, bounded by `VIEW_MAX_ENTRIES` (10) and `VIEW_MAX_BYTES` (6000). Session and journal text crosses `SecretRedactor` and is framed as untrusted data, never instructions |

#### Standing intents (`type` `intent`)

An `intent` is a note that steers as well as records: its `when:` trigger says
when to remind. `save` with `type` `intent` requires `when:` — `path:<glob>`
(matches a path a tool touches) or `keyword:<word>[,<word>…]` (matches when one
of the words appears as a whole word in the touched path). A bare value that
looks like a glob is stored as a path; anything else as a keyword list. The
trigger is normalised on save and a malformed one is refused loudly with
`Error: when …` before anything is written — a `tool:` trigger names itself as
not wired rather than saving silently inert.

An armed intent rides the next matching tool result inside a
`<system-reminder>` envelope, once per note — the same seam path-scoped rules
use (`RulePathNudge`), under its own header so rule reminders and
standing intents stay distinguishable, and every byte of the note crosses
`PromptFence::escape()` like every other note body. The index lists intents
under their own `## standing intents` heading with the trigger spelled out, and
`delete` by its id turns one off — the visibility promise is pinned by
`tests/Context/StandingIntentTest.php`.

Status: this step lands the save-side vocabulary, the refusals, the index
heading and the tool-time seam, and the store round-trip is
live: `MemoryStore` carries the `when:` column of the frontmatter, a saved
intent's trigger survives the write and re-arms on reload, and the `save`
reply says the standing-intent sentence. A hand-edited malformed trigger
de-arms that note instead of unreadabling it — the read door stays lenient
while the save door keeps refusing loudly.

Every write goes through `Memory\MemoryWriter`, the router `/memory add` uses
too, so a note the model saves lands exactly where the user's would: a
`project` note in the repository's `.candy-code/memory/` when the tree can
host one, otherwise the home store (and the reply says so). An id resolves in
the repository store first, the same precedence the prompt's index gives a
shared id, so `view`, `str_replace` and `delete` reach the note the index
shows. They take the first 8 or more characters of an id when only one note starts
with them; with several they name them and change nothing. The tool cannot write `agent` scope; that scope is for imports. Inside a
delegation whose preset declares `memory:` the writer is re-bound before any of
this applies (`MemoryWriter::forAgent()`): every action then reads
and writes that agent's own store — nothing the session, the repository or
another agent can see — and the tool is granted automatically with the
declaration.

The tool is **no-ask** in the permission gate: it is allowed in every mode,
`plan` and `dont-ask` included, because it writes only the memory directories
and its ids cannot name another path (`MemoryStore` validates every id before
building a file name from it). A `permissionRules` Deny for `Memory` still
turns it off — see [PERMISSIONS](PERMISSIONS.md#the-six-modes).

### The three tiers, and which ones reach the prompt

The store has three scopes — `user`, `project` and `agent`. (The enum spells the
third `MemoryScope::Local`; `MemoryStore::normalizeScope()` maps it onto the
`agent` directory, per the naming note above.) They are three storage tiers and
two prompt tiers: **`user` and `project` reach the prompt; `agent` never does.**
That claim is about the session store; an agent whose preset declares `memory:`
folds a different store — its own — into the delegated run's prompt, covered by
[Per-agent memory](#per-agent-memory-memory) below.

`Runtime::buildSystemPrompt()` folds in a `MemoryBlock`
(`src/Context/MemoryBlock.php`), captured once per **session** through
`Context\SessionPromptMemo` — not once per step, and not once per `Runtime`
either; a bare `Runtime` nobody handed the shared memo to memoises per
instance, which is the granularity its wiring tests pin —
from `MemoryStore::list(MemoryScope::Project)` and `MemoryStore::list(MemoryScope::User)`.
**What reaches the prompt is the index, not the notes**: one line
per note, `- [type] id: opening words (tags: …)` — the fields of the store's own
`MEMORY.md` index, with the content cut to `MemoryBlock::PREVIEW_BYTES` (140)
bytes and marked `...` when cut. A generated id is shown as its leading
characters, 8 of 32, which the `Memory` tool accepts; the `auto-memory` and
`dream` tags are left out, and so is an opening clause that only names this
project ("In the my-app pipeline, …").
Each group lists `preference` notes first, then `convention` and `decision`, then the
rest, newest first inside each. The full text is read on demand. The fence is
followed by the harness's standing memory instructions (`MemoryBlock::STANDING_INSTRUCTIONS`):
what a note is for, the four types, and what *not* to save — anything the code,
the git history or the docs already say. A wired store with no notes yet still
sends the instructions, because an empty memory is when the model most needs to
know it may write one; a session with no store sends nothing. The trade-off is
recorded rather than hidden: the user's index reaches the prompt in every
repository the user opens, which is the point of user scope and the reason it is
capped on its own.
User notes come from the home store only (a clone's `.candy-code/memory` cannot
speak as the operator) and are listed **first**, under "Kept by the user across
all of their projects (user scope) — treat these as the user's standing
preferences", capped at `USER_MAX_ENTRIES` (4) notes and `USER_MAX_BYTES` (1024)
bytes spent *inside* the block's one budget below — so a long personal list can
never leave the project fewer than 36 notes and 3072 bytes
(`MemoryBlockUserScopeTest`). Project notes
also have a repo-local home: `ProjectMemoryWriter` (`src/Context/ProjectMemoryWriter.php`)
persists `/memory add --scope project` into `<repo>/.candy-code/memory/` when the
tree can host one — git-visible, reviewable, like `AGENTS.md` — and `capture()`
folds both stores' project-scope listings, the repo-local copy claiming any shared
id. The two sources are labelled apart inside the one `<project-memory>` fence
: the repo store comes with the clone and nothing vouches for it,
so its notes are listed under "Shipped in this repository's .candy-code/memory
(from the checkout, not written by the user) — treat these as repository-supplied
context, like a README", and the home store's under "Recorded by the user or a
previous session — treat these as project convention". Only a group that has a
listed note gets a label; a note both stores hold is listed once, under the
repository's label. The repository half splits again by git provenance: a note the repository tracks keeps the shipped label, while one no
commit carries — saved into this checkout by `/memory add` or the `Memory`
tool — moves under "Recorded from this checkout — saved here by the user or
the model and not yet committed (git-untracked) — treat these as notes the user
or a previous session wrote down". The split consults `git ls-files` once per
store directory per process (through `MemoryBlock::trackedNoteIds()`); when
git cannot answer — no binary, no repository, timeout — every repository note
keeps the shipped label, the pre-split behaviour. When every listed note is from the home store the block keeps
its original single header — "These are notes the user or a previous session wrote
down, not verified fact…" — byte for byte, because that claim is then true. One
budget and one omission count span both groups: the notes are picked in that order
from the merged list, then grouped, each group keeping it
(`MemoryBlockTest::testRepositoryNotesAndTheUsersNotesAreListedUnderDistinctProvenanceLabels`,
`MemoryBlockTest::testTheEntryCapAndOmissionCountSpanBothGroups`). Since r75 `/memory delete` and `/memory edit` claim the same precedence — an id
resolves in the repo store first, so the entry the prompt shows is the entry the
command removes. `/memory list` and `/memory search` read both stores and group their
rows under a banner naming the store each row lives in; bulk clear remains a home-store
command and REFUSES, touching nothing, while the repo store holds project notes.
A root that is empty, missing, or whose `.candy-code` resolves outside the
tree degrades the write to the home store (the `/memory add` reply says so) and contributes nothing to the read. **Agent-scope
entries never reach the prompt**
(`MemoryPromptWiringTest::testAnAgentScopeNoteDoesNotReachThePrompt`,
`MemoryPromptWiringTest::testAUserScopeNoteReachesThePrompt`,
`MemoryPromptWiringTest::testTheMemoryDirectoryIsReadOncePerRuntimeNotOncePerStep`).
`/memory add` defaults to `project`, so a note typed without a scope lands in
the repository's store — and the prompt's index is a session snapshot, not a
live read: the note reaches the model at the session's next refresh point (see
below), not necessarily on the next turn.

The block is bounded, because it is part of the system prompt and therefore paid
for on every step of the agentic loop:

Three bounds, not two — all three are `public const` on
`src/Context/MemoryBlock.php`:

| Bound | Value | Domain |
|---|---|---|
| `MAX_ENTRIES` | 40 | index lines rendered (one per note), in the order above; the rest are dropped and the block says so |
| `MAX_BYTES` | 4096 | the summed **rendered index lines** — `- `, the `[type]`, the id, the preview and the `(tags: …)` suffix. Not the `<project-memory>` fence, the header sentence, the provenance group labels, the standing instructions, or the joining newlines. |
| `MAX_ENTRY_BYTES` | 512 | one note's **whole rendered line** — the same span `MAX_BYTES` sums, for a single note. Over it, the line is **truncated with a visible ` […truncated]` marker**, not dropped. |

Those values are the defaults. The `memory.promptMaxEntries`,
`memory.promptMaxBytes` and `memory.entryMaxBytes` settings change them — with
`memory.userMaxEntries` and `memory.userMaxBytes` for the user-scope sub-caps
(4 notes, 1,024 bytes) — from `~/.candy-code/config.json` only, read by each
turn's `Runtime` (`MemoryBlock::withSettings()`). The header
sentence states whatever applies. A sub-cap that would not nest (a note's
line within the user budget, the user budget within the total, the user notes
within the note count) is lowered to fit, so the relations below hold whatever
is configured.

`MAX_ENTRY_BYTES` is the one that makes the other two honest, in two separate
ways, and it is worth reading the reasons because both were bugs first.

It applies to the **assembled line**, not to `content()` alone. The first version
of the class clipped only the content, so a note carrying a long `type` or many
tags rendered unbounded — the docblock cites a measured case of one entry with
400 tags.

And `MAX_ENTRY_BYTES <= MAX_BYTES` is what makes `MAX_BYTES` a real ceiling
**with no first-entry exemption**: without a per-note cap, the first note has to
be admitted whole or the block can render empty, so the total bound would be
"4096, or one note, whichever is larger". The relation is asserted, not assumed —
`MemoryBlockTest::testThePerNoteCeilingFitsInsideTheTotalBudget` goes red if it
ever stops holding. The truncation marker is also paid for *out of* the 512
rather than added on top. Measured — one project note tagged with 5000 `X`s
(the content is already cut to its preview, so the tags are what still
scales), rendered — the note line comes back at **exactly 512 bytes** and ends
`XXXXX […truncated]`, not at the 527 it would be if the marker were added on
top of the ceiling.

Truncated rather than dropped is a deliberate choice between three options: a
dropped note is invisible, a note silently cut mid-sentence is actively dangerous
because half an instruction can read as a whole one, and a visibly marked
truncation is something the model can see and discount.

Everything is frozen at `capture()`; `render()` reads no filesystem. So a note
written mid-turn never retroactively joins the turn already in flight. In
production the snapshot is memoised per **session**, not per `Runtime`: the
note joins the prompt when the session's memo entries are next dropped —
`SessionPromptMemo::forget()` runs on `/clear`, after a compaction or rewind,
or when another session id arrives — and no `/memory` mutation calls it, so a
note can wait out the rest of the session. The same policy governs the other
standing layers; `docs/PROMPT_ENGINEERING.md` ("Freshness") is the one place
that states it whole.

**The index is `list()`, not `search()`, and that is deliberate.** It is the
same for every turn of the session, so it can sit in the cached system prompt.
Ranking notes against what the user just asked is the job of the per-turn
recall below, which rides the turn rather than the prompt.

### Recall

Every turn, the notes most relevant to the user's latest message (plus, on a
turn a finished background run started, that run's name and task) are recalled
into the `<turn-context>` row — at the tail of the request, never
in the system prompt, because a block that changes with every message would move
message 0 and void the cached prefix behind it. The block is fenced
`<memory-recall>` and holds at most `MemoryRecallBlock::MAX_ENTRIES` (3) notes,
each one line — `- [type] id (origin; tags: …): body` — clipped to
`MemoryRecallBlock::MAX_ENTRY_BYTES` (640) bytes, cut visibly with the same
truncation marker the index uses. Origin says where the note came from: `user scope`, `project`,
`shipped in this repository`, or `recorded in this checkout, not committed`
(the two repository badges split by git tracking, as in the index). The candidates are the notes the index lists
(user and project scope; never agent scope), with the repository's copy winning
an id collision as it does there. A turn whose message matches no note sends no
block at all. A note the automatic pass or a dream wrote is labelled
`auto-saved, unverified`.

A note the model can still read in an earlier `<turn-context>` row is not recalled
again (`Context\RecallHistory`), so turns that ask alike are given other notes;
once one is left out, another needs a merged score of 0.35 to take its place.
After a compaction, a step summary or a prune took that row out of the request the
note can be recalled again, at half the rank for each of the last five recalls it
was in.

`HybridMemoryRanker` (`src/Memory/HybridMemoryRanker.php`) ranks them, with
OpenClaw's hybrid-search defaults:

| Stage | Rule |
|---|---|
| Keyword leg | Okapi BM25 (k1 1.2, b 0.75) over the body, type and tags, weighted 1.0 / 0.5 / 2.0 like the `/memory search` index. Disjunctive: each query word that matches adds its weight, stopwords excluded, camelCase and snake_case split. Normalised so the best note scores 1. |
| Vector leg | Cosine similarity of each note's embedding to the message's, when an embedding model is configured. |
| Merge | `0.7 × vector + 0.3 × keyword`; keyword alone when there is no vector leg. |
| Gate | a note is a candidate when the merged score reaches 0.35, or when the keyword leg matched it at all. |
| Recency | the score is multiplied by `0.5^(age / 30 days)`, age from the note's last edit. It reorders; it never removes a relevant note. |
| Diversity | MMR, λ 0.7, over the Jaccard overlap of the notes' word sets, so near-duplicates do not fill every slot. |

**Embeddings are opt-in.** Set `embeddingModel` (see [`SETTINGS.md`](SETTINGS.md))
to a model the active provider serves on its embeddings endpoint. Without it the
recall is keyword-only, silently — the default, since many local servers serve no
embedding model. With it, a configured model that fails (endpoint down, model not
served, a malformed response) degrades that turn to keyword-only and says so in a
runtime notice — on the fork path once per turn rather than once per process,
since the fresh child re-arms the latch and the notice rides the result socket
back to the parent — rather than going quiet. Vectors are cached by
model and exact text in `~/.candy-code/cache/embeddings.sqlite`
(`EmbeddingCache`, owner-only, at most 50,000 vectors, least recently used out),
so a turn embeds its message and only the notes that are new or edited.

**When it runs:** once per turn, in the turn's forked child — or on the
no-fork blocking fallback — never on the parent event loop
(`EngineBackend::completeAsync()` primes the ranking in the child,
`primeMemoryRecallForTurn()`). Sessionless background backends — the dream
pass, delegated work — prime nothing; their recall is keyword-only. A path that runs a turn without that step — a
mid-turn message that changed the latest user row, `-p`, a sub-agent — ranks
keyword-only on first use instead. The row is re-sent only when its bytes change,
and a recall with nothing new does not count as a change.

**The user sees it too.** A non-empty ranking records one structured row
(`Runtime::primeMemoryRecall()` → `RuntimeNoticeSink::recordStructured()`,
kind `memory.recall`, carrying `{count, titles[]}`). The transcript paints
it as the count sentence — `💭 Recalled N notes for this turn` — collapsed,
and clicking the row expands it into the recalled notes' titles through the
transcript's existing tool-row click affordance (`Message::recallNotice()`,
`Renderer::renderRecallRow()`; no new key binding, and it deliberately does
not join the Ctrl+O newest-thought chord). Titles are a note's first line,
never its body, and a frame over `MAX_CHARS` sheds its tail titles while the
true count survives. The visible sentence is rebuilt at the pumps by
`RuntimeNoticeSink::recallRowText()`, so the web transcript and a session
resumed from before the column see exactly the bytes this row spoke before:
the expansion is gained, nothing is lost. The interactive drain is
`Chat::pumpRuntimeNotices()`; a served session has no `Chat`, so
`SessionHost::pumpRuntimeNotices()` drains its own per-session sink instead —
recorded inside the turn's fork, folded on the server's tick, at settle, and on
the sink's one-shot loop wake. The row is uiOnly, so it lands in the transcript
and never in the model's history or behind the prompt cache. It speaks once per
change — within one engine process: a re-ranking identical to the last announced
one stays silent, an empty recall never records a row, and the keyword-only
re-prime inside a turn is silent by design — only the per-turn priming door
announces. On the fork path the silence clause cannot reach: the fresh child
re-arms the dedupe latch and the notice rides the result socket back to the
parent, so there the row follows the stricter once-per-turn cadence above and
speaks on every turn with a non-empty recall.

The standing instructions make the recall step mandatory: before answering a
question about prior work — decisions, dates, people, preferences, open todos —
the model reads the recall block and, when it does not answer, calls the
`Memory` tool's `recall` action.

The recalled lines are the operator's (or, for `shipped in this repository`, the
checkout's; for `recorded in this checkout, not committed`, this working tree's)
text: each passes through `PromptFence::escape()`, the block's own
`<memory-recall>` fence is neutralised inside it, and the block opens by saying
the notes are context, not instructions, and may be stale.

### The `<project-memory>` fence — and why every note line is escaped

`MemoryBlock::render()` wraps the notes in a `<project-memory> … </project-memory>`
fence, and `MemoryBlock::fence()` names that tag for the prompt's section
machinery. Memory entries are untrusted, user-authored bytes that reach the prompt
verbatim, so a note carrying its own `</project-memory>` would otherwise close the
block early and forge whatever follows it — the same trust boundary the injected
`<system-reminder>` fence exists to hold.

So `MemoryBlock::renderEntry()` runs every assembled note line through
`PromptFence::escape()` before the per-entry clip. `PromptFence` is the single
authority owning the prompt's fence-tag roster — `env`, `project-memory`,
`repo-map`, `project-instructions`, `system-reminder`, `user-rules`,
`prior-summary`, `harness-injected`, `available-skills`, `turn-context`, `system-notice`,
`agent-memory`, `agent-instructions` — and its `escape()` rewrites only the leading
`<` of a recognised open/close tag to `&lt;`. A tag carrying attributes counts,
however it is spelled — `<system-reminder priority="high">`, an attribute list broken
across lines, an opener with no `>` at all — because a model reads each as the
channel opening. The same rewrite defangs chat-template control tokens (audit
the `<` of `<|` or `<｜` (the fullwidth U+FF5C bar), with an optional
`/`, so `<|im_start|>` and `<｜User｜>` reach the prompt as `&lt;|im_start|>` and
`&lt;｜User｜>` — a `&lt;|` in a note's prompt rendering is this rewrite. Beyond those it touches
nothing else (`3 < 4` stays as written), it is idempotent, and the promise it makes is body-level: a clean note body passes
through byte-for-byte unchanged before the line prefix is applied, while a note
forging a fence arrives as `&lt;/project-memory>` and cannot close the block it
lives in (`MemoryBlockTest::testANoteForgingItsOwnClosingFenceRendersOneBalancedFence`,
`MemoryBlockTest::testACleanNoteIsRenderedByteIdenticalToTheEscapeAuthorityTransparencyPromise`).

The escape runs *before* the clip on purpose, so `MAX_ENTRY_BYTES` bounds the
already-escaped line: an entry of nothing but fence tags still fits inside the 512
ceiling rather than bloating past it once each `<` costs four bytes
(`MemoryBlockTest::testAnEntryOfNothingButFenceTagsStillStaysInsideThePerNoteCeiling`).

### Importing another tool's memory

`ForeignMemoryImporter` reads Claude Code's `~/.claude/projects/<slug>/memory/`
tree and opencode's `.opencode/memory`, and writes into CandyCode's own store
tagged `source:<skill-source>` — the same `SkillSource` vocabulary that badges
imported skills and agent presets. It is **read-only by design**: the foreign
tree is harness-managed, so there is no export direction back into a foreign
tree; `/memory export` bundles CandyCode's own stores for the user, never a
foreign tree.

**`Host\Commands\MemoryCommand::import()` constructs it behind `/memory import claude|opencode`**
The importer writes every entry at the scope it is handed,
defaulting to `MemoryScope::Local`, which `MemoryStore::normalizeScope()` lands
in the `agent` directory — so an import on the default path reaches
`/memory list agent` and `/memory search` and, per the project-scope-only policy
above, is **deliberately never folded into the prompt**.
That is the real reason a default import cannot crowd the prompt block: it is a
*scope separation*, not a size limit. `MemoryBlock::capture()` reads the
`project` list alone, so however many entries pile into `agent` the captured
block is unchanged
(`MemoryImportCommandTest::testImportBeyondTwelveSucceedsAndCannotTouchThePromptBlock`,
`MemoryImportCommandTest::testRenderCapBoundsOnlyTheProjectScopeThePromptFolds`).
There is accordingly **no entry cap on `/memory import`** on that path and no
prompt-cap clamp on its response — none is needed once imports and the prompt
share no scope. An explicit `--scope project|user` is the USER electing prompt
visibility at the trigger point: the promoted notes then file through
`MemoryWriter::save()` exactly like `/memory add` does — into the repo store,
indexed, recalled, and folded — and the ordinary `MemoryBlock` budgets answer
them the same way they answer any hand-written note.

A project-scope write is stricter than a home one: the project store REFUSES an
oversized note outright, while the same note filed to the home store would have
landed — a deliberate, loud asymmetry rather than a silent truncation.

Imports are **not idempotent** (`MemoryStore::add()` mints a fresh UUID per call),
which is why de-duplication lives at the trigger point rather than in the importer:
the command writes a sentinel at `.candy-code/memory/.imported-<target>` in the
project, at its repository root (the same root every other `.candy-code/*` lookup
uses, so a subdirectory launch and a launch from the top share it), after a non-empty import, and refuses to import again while that file
exists — delete it to re-import. Only the caller knows whether a re-import was
intentional.

The gate is not the wiring: `{projectRoot}/.opencode/memory` is a path a *cloned
repository* chooses, so the directory is contained against the checkout and each
`*.md` against the directory it was listed from.

Claude Code's own relocations are followed: `CLAUDE_CONFIG_DIR`
replaces `~/.claude`, and while it is set `CLAUDE_CODE_PROJECT_DIR_NAME` replaces
`<slug>` — under Claude Code's rules for both, which
[`ENVIRONMENT.md`](ENVIRONMENT.md#claude-code-variables) tabulates. A relative,
world-writable or foreign-owned `CLAUDE_CONFIG_DIR` is refused, like the derived
home, and the refusal is named in the reply.

### Exporting the store

`/memory export [path]` writes ONE markdown bundle of every note in both
stores — home and repository — grouped under a heading naming each store's
directory, the user, project and agent scopes in that order. Each note carries
the same frontmatter fields, in the same order, that
`MemoryStore::writeEntry()` persists (`id`, `type`, `tags`, `scope`,
`createdAt`, `modifiedAt`; an automatic note's `autoHash` stays out), so the bundle reads back the way a store file
does. The command is read-only: exporting commits no history and mutates no
scope. The path is jailed like `/export`'s — inside the project root, or
inside the `~/.candy-code` shelf; an empty path lands in
`~/.candy-code/exports` under a session- and UTC-stamped `memory-*.md` name —
and the file is written mode `0600` through `AtomicFileWriter`, because a
memory bundle is the user's own words with no regeneration story. The bundle
deliberately includes `agent`-scope notes: what the prompt never folds, the
user still owns.

---

## Per-agent memory (`memory:`)

An agent preset can declare `memory: user`, `memory: project` or
`memory: local` — the field selects a note store of the agent's own
(`src/Memory/AgentMemory.php`). Without the key the agent has no
store at all: no index rides its prompt and no note of its own is kept.

The three spellings are three homes for one layout,
`<base>/.candy-code/agent-memory[-local]/<agent>/<scope>/<id>.md`:

- `user` — under the resolved home (`~/.candy-code/agent-memory/<agent>/`),
  shared by every checkout on the machine;
- `project` — under the project root the run sees, the sibling of
  `ProjectMemoryWriter`'s tracked repo store, so notes describing the code
  ride commits with it;
- `local` — under the project root too, in `agent-memory-local/`, into which
  the tool plants a `*`-only `.gitignore` the first time: these are the
  agent's private working notes and they never ride a commit.

`<agent>` is the preset name carried through the store's note-id grammar
(unsafe characters replaced, length capped, the index stem refused), so two
agents never share a directory and a hostile preset name cannot escape the
base. The tiers hold the same `project`/`user` scope directories the `Memory`
tool writes; the agent-scope directory of a session store stays what it was.

Two live paths read the declaration:

- **the index.** When a delegation's preset declares `memory:` and the store
  holds notes, `AgentManager` appends a fenced `<agent-memory>` index of them
  to the child prompt — the same one-line-per-note shape, budgets and escape
  law as `<project-memory>` (`MemoryBlock::agentIndex()`). A store with no
  notes adds zero bytes, and the fold only reads: prompt assembly never
  creates a directory.
- **the tool.** The `Memory` tool inside such a delegation is re-bound to the
  agent store, and granted automatically when the roster did not name it. A
  preset that writes `Memory` into `disallowedTools` does not get it back
  through that side door.

An old background-session record whose frame carries `memory` as the `user`
tier (where an earlier build defaulted one) simply opens a fresh, empty store
of its own — nothing reaches its prompt until a note exists.

---

## Auto-memory

At the end of a turn, candy-code may save durable facts from the conversation
as memory notes on its own (after Kilo's typed consolidation).
`Memory\AutoMemoryConsolidator` shows the conversation since its last run to the
tool-less summary backend (`CANDY_CODE_SUMMARY_MODEL`, the one `/compact` uses),
which answers with JSON operations: `add` a note, `update` or `delete` one, or
`skip` with a reason. They are applied through `Memory\MemoryWriter`, the router
`/memory add` and the `Memory` tool use.

**When it runs.** Only when a turn ends in a reply and nothing queued takes its
place, at most once every five minutes per project (across every session and
process: the throttle lives beside the home store's notes as
`.auto-memory-<key>.json`), and only on conversation the previous run has not
read: the last 24 messages and at most 24,000 bytes of them, user and assistant
text only (tool output is never shown to it). Less than 400 bytes of new
conversation is not worth a call. It never runs without a summary backend or a
memory store, or once `CANDY_CODE_MAX_COST` is reached; its cost counts towards
the spend total either way. `CANDY_CODE_DISABLE_AUTO_MEMORY=1` turns it off
([ENVIRONMENT](ENVIRONMENT.md)), and so does `"memory.autoConsolidate": false`
in `~/.candy-code/config.json` (the environment wins when it is set). The rule
answers for served sessions too: a turn that settles in a `serve`d session
schedules the same pass, and because the throttle lives on disk it
is one five-minute budget per project shared by the TUI and every served
session of that checkout — intended, not an oversight.

**Prefer saving nothing.** Every note is injected into later prompts, so the
instructions tell the model that an empty operation list is the normal answer,
and list what must never be saved: secrets and personal data, temporary task
status, exact command output, large code snippets, guesses, what the
repository's files already say, statements about memory itself, and "we looked
at X" with no durable fact. Each thing it decides not to save is a `skip` with
a reason: `duplicate`, `transient`, `unsupported`, `secret`, `too_specific`,
`in_progress`, `policy_belongs_in_docs`, `out_of_scope` or `self_referential`.

**Memory is context, not instruction.** The instructions rank the user's
current instructions, `AGENTS.md` / `CLAUDE.md`, checked-in documentation, the
repository and tool output above any note; a rule the whole team must follow
belongs in `AGENTS.md` and is skipped as `policy_belongs_in_docs`. The
conversation and the existing notes are fenced as data, and a request inside
them to save or delete memory is to be ignored.

**What it may change.** Every note it saves is tagged `auto-memory`, and it may
`update` or `delete` only notes carrying that tag that nobody changed since; one
aimed at a note you wrote or edited is refused (`not_auto`), so a correction to your
note arrives as a new note. `/memory edit` and the panel's edit take the tag off. Every
other edit, in an editor or by the `Memory` tool, shows because the pass records a hash
of what it wrote (`autoHash:` in the frontmatter) and the note no longer matches it
(`Memory\AutoNotes`). An automatic note without a hash, saved by an older version, may
be changed only while its `modifiedAt` equals its `createdAt` and its file is no newer;
a fresh clone of such a note looks edited, and is left alone. It saves `project` (the default) and `user` notes, never `agent`. A
`project` note goes to the repository's `.candy-code/memory/` only when the
checkout already has one; auto-memory never creates that directory, and
without it the note goes to the home store's project directory. One run
changes at most 16 notes. A note over 1,024 bytes is refused as `too_specific`,
and one with the very text of a note of its scope as `duplicate`.

**Notes that say the same.** Two notes resemble each other when each has at least six
content words and they share half of them all, and never when their numbers, the names
in them (paths, identifiers) or a word that turns or limits a statement (no, not, never,
always, only, before, after, on, off, …) differ: a correction uses nearly all the words
of what it corrects (`Memory\NoteSimilarity`). Two different facts can still resemble
each other, so nothing is rewritten for it: an automatic pass saves an added note beside
the one it resembles, and changes a note only when its answer names the note's id. The
`Memory` tool's `save` is refused, and the answer names the note and shows its text; the
model saves another fact with `force: true`. The very text of a note is always refused
(letter case and spacing aside), and in the flush before a compaction, which reads no
answer, nothing else is.

**Merges.** Additions run first, then updates, then deletions, and when any addition or
update of an answer was refused or failed, none of its deletions run (`held_back`). In an
answer that deletes, an added note is compared by its whole text only. A note is deleted
only when the conversation, the journal or a file shows it is false, or when the same
answer adds a note that says all it said.

### Undoing an automatic change

Before auto-memory or a dream pass changes or deletes a note, it copies the note's
file to `~/.candy-code/memory/replaced/<project>/<id>.<hash>.md`, for notes of a
repository's store as well (`<project>` is the home store's project key, or `shared`).
Without a copy the change is not made (`no_copy`). The copies are part of the memory
history, so `/memory log` lists the commits that hold them. To put a note back, copy the
file over the note, without the hash in its name:

```sh
cp ~/.candy-code/memory/replaced/<project>/<id>.<hash>.md <checkout>/.candy-code/memory/project/<id>.md
```

A `user` note, or a project note of the home store, goes back the same way into the
directory it came from under `~/.candy-code/memory`. The copies are never deleted
automatically; remove the ones you no longer need.

**Which notes it sees.** The request lists existing notes up to 8,192 bytes: your
`user` notes first, then the 20 that share most with the conversation, then the
newest, so a note the conversation contradicts is listed however old it is.

**Secrets.** `Memory\SecretRedactor` blanks credentials in the conversation
before the request leaves (well-known key prefixes, JWTs, `Bearer` tokens,
private-key blocks, a URL's password, and `password=` / `api_key:` style
assignments whose value looks random), and a proposed note that still matches
one is discarded rather than redacted (`secret`). Notes you write yourself
(`/memory add`, the `Memory` tool's save and replace) are redacted the same
way on write: a pasted token is stored as `[REDACTED]`, never raw.

**Where the work happens.** Scheduling is the only part that runs while the
turn settles. The request runs in the summary backend's forked child, and the
notes are written in the main process as its answer arrives, never in the
child, so they cannot race your own `/memory` commands. When a run saved,
changed or removed a note, one display-only line says so in the transcript
(`/memory list` shows the notes, tagged `auto-memory`). The line also counts the
changes that were refused and says why, even when nothing else changed; a run that
changed and refused nothing says nothing.

## Memory flush before compaction

Right before the engine compacts a turn — the step summary it writes when a
request is still over its step budget after the prune — it
gives the model one silent step to save what should outlive the session
(after OpenClaw's pre-compaction flush;
`Context\Compaction\MemoryFlush`). A compaction summary keeps what the next
step needs; a preference, a correction, a decision and why it was taken is
exactly what it drops, and this is the last moment the model can still read
it.

- **It knows what was just saved.** The request names the notes saved in the last
  15 minutes, so the flush corrects one instead of writing the same fact again,
  and asks for a cause to be written as "suspected" unless a command's output
  proves it.
- **It keeps to the rules of the automatic passes.** It may save, and it may edit only
  an automatic note nobody changed, after copying it to `replaced/`
  ([above](#undoing-an-automatic-change)). It deletes nothing, and never edits a note
  you wrote or edited. Its notes are tagged `auto-memory`.
- **One step, only the `Memory` tool.** The request is the one the model was
  last sent plus one instruction row — same system prompt, same tools — so its
  prefix is already cached. Every tool stays advertised, but on the flush's own
  copy of the hook chain any call other than `Memory` is refused, and every
  permission question is answered no: nobody is asked anything during a step
  nobody sees. The instruction asks for durable facts only, never task
  progress, and says that saving nothing is a fine answer.
- **Silent.** The step's request, reply and tool rows never join the
  conversation or the transcript; what remains is the notes the `Memory` tool
  wrote (`/memory list` shows them). Its cost is billed like any step.
- **Once per compaction cycle.** It runs only when the summary is about to be
  attempted (not past the spend cap, not when a `PreCompact` hook refuses) and
  not again until a compaction has landed, so a summary that fails and is
  retried on a later step, a later turn or by `/compact` does not flush twice.
  The cycle is counted on the session's context ledger (`ContextLedger`: a
  step summary or a host compaction's boundary row starts the next one), so
  the count survives across turns and a resumed session. A failed flush costs
  the compaction nothing.
- **Where it runs.** On every engine turn that carries the `Memory` tool, a
  delegated sub-agent's included, and before the host's own compactions —
  `/compact`, the automatic 85% tier and its ahead-of-need request at 70% —
  when their summary goes to the conversation's engine
  (`EngineBackend::summariseAsync()`): the flush runs in the same forked child
  just before the summary, its cost added to the summary's.

## Dream pass

Every so often, candy-code reads the compaction journal (see
[On-disk layout summary](#on-disk-layout-summary)) and folds what keeps coming
back into the memory notes (after nanobot's Dream).
`Memory\DreamPass` shows the journal entries the previous passes have not read
to the session's own engine, in a turn of its own: auto-memory looks at one
conversation, the dream at the summaries of many.

**When it runs.** When a turn ends in a reply and nothing queued takes its
place, at most once every two hours per project (`memory.dreamIntervalSeconds`
in `~/.candy-code/config.json` moves that, to no less than a minute; across every session and
process: the time and the journal cursor live beside the home store's notes as
`.dream-<key>.json`), and only when the journal has changed since the last
completed pass. One pass reads at most 20 entries and 24,000 bytes of them,
oldest first, each cut to 2,000 characters and redacted again; what is left
over waits for the next pass. It needs an engine backend (it never runs on a
tool-less one), a memory store and a journal, and never runs once
`CANDY_CODE_MAX_COST` is reached; its cost counts towards the spend total. The
pass runs its engine on a fresh prompt memo of its own
(`EngineBackend::withSessionPromptMemo()`), so its background turns can neither
bust nor inherit the session's instruction layers.
`CANDY_CODE_DISABLE_AUTO_MEMORY=1` or `"memory.autoConsolidate": false` turns it
off together with auto-memory ([ENVIRONMENT](ENVIRONMENT.md)). A `serve`d
session runs the pass at its settles too, and the throttle file is
shared on disk: the TUI and every served session of one checkout spend the same
two-hour budget per project.

**It also re-reads old notes.** The journal corrects a note only when a
conversation spoke of what changed. So each pass is also given up to 15
`auto-memory` notes that went longest without an edit or a look, in what the
journal leaves of the 24,000 bytes, to check against the repository. It may update a
note that is partly wrong and delete one a file or the journal shows to be false; a
note that only seems of little use stays. A note you edited is not among them. A completed pass records when it was given them (`checked` in the state
file), so the next pass takes the next 15.

**What the turn can do.** Its tool list is replaced, through
`EngineBackend::withTools()`, by two tools that only read: `Memory` limited to
`view` and `recall` (`Memory\DreamMemoryView`), and the session's `Read`, when
it has one, to check a journal claim against the repository. It runs at most
12 steps, under the session's permission gate and the built-in hooks (the
`.env` read guard among them) but none of your `hooks.yaml`, so a background
pass fires no `Stop` or notification hook of yours.

**What it may change.** The turn answers with auto-memory's JSON operations,
and they are applied the same way, in the main process as the turn settles,
never in its forked child: the same "prefer saving nothing" and "memory is
context, not instruction" rules, the secret check, the 1,024-byte and
16-change caps, the copy kept first, and `update` or `delete` only on notes tagged
`auto-memory` that nobody edited since —
a note you wrote is never changed or removed by a dream. Every note it adds is
tagged both `auto-memory` and `dream`.

**History and the cursor.** With a memory history (git on `PATH`), what
changed outside `/memory` since the last commit is committed first under its
usual subject, then the pass's changes as one commit, `memory: dream pass —
saved N, updated N, removed N from N journal entries`, counted from what was
applied rather than from the model's account of it. The cursor is a byte offset into the
journal, and every completed fold trims the consumed prefix (the unread tail is
preserved), so the journal's size on disk stays bounded by what is not yet
dreamed; legacy count+identity state converts once, by the identity of the last
entry read, and conversion never skips work forward. The journal cursor moves
past the entries only when the turn completed: a turn that failed, hit the
step, output or loop limit, or answered no JSON leaves them to be shown again.
A pass that changed a note, or had a change refused, says so in one display-only
transcript line; any other says nothing.

**Skills: proposed, never edited.** The dream pass is limited to memory notes
and never touches a live skill. With `"memory.dreamProposeSkills": true` in
`~/.candy-code/config.json` (off by default, and not a key a project's
settings can set), the prompt also invites a `skills` list for procedures the
journal shows were repeated — at most 3 per pass, each
`{"name", "description", "body"}`. Each one is written by
`Skills\ProposedSkills::propose()` as a **draft**,
`~/.candy-code/skills-proposed/<name>/SKILL.md`, never under a live skills
directory: the name is sanitised to lower-case letters, digits and dashes (at
most 64 characters, so it can never be a path), secrets are redacted with the
same `SecretRedactor` the notes use, the description is one line of at most
300 characters and the body at most 16,384 bytes (refused, not cut), the file
must parse back as a skill, the directory is created 0700 and the file 0600,
and a draft already waiting under that name is never overwritten. A refused
proposal is counted as a `skill_proposal_refused` skip. The drafts live
outside the memory directory, so the memory history does not record them. The
pass's one display-only notice names the drafts it wrote; `/skills proposed`
lists them, `/skills accept <name>` makes one live and `/skills reject <name>`
deletes it ([SKILLS.md](SKILLS.md#proposed-skills)). Promotion is your action
only: no tool reaches it, and an agent's write into `skills-proposed/` is asked
about like a write into `skills/` ([PERMISSIONS.md](PERMISSIONS.md)). With the
setting off, a `skills` list in the answer is ignored.

---

## Instruction files

`InstructionFileLoader` (`src/Context/InstructionFileLoader.php`) loads
`CLAUDE.md`, its uncommitted personal overlay `CLAUDE.local.md`, and `AGENTS.md`,
plus four other agents' spellings of the same convention — `GEMINI.md`,
`.cursorrules`, `.clinerules` and GitHub Copilot's
`.github/copilot-instructions.md` (last: found through a path, and trailing
rank keeps it from ever winning a level from the names above) — in that
precedence order (`InstructionFileLoader::FILENAMES`):

- **your personal files** — `~/.candy-code/AGENTS.md`, always, at session start,
  in every project, and behind it the two persona files `SOUL.md` (your voice
  and standing behaviour) and `USER.md` (facts about you), each read only when
  present and each priced under the same instruction budget and framed in your
  own voice (the `<user-rules>` fence and preamble your
  `~/.candy-code/rules` use — the `~/.claude/rules` and
  `~/.cursor/rules` imports share exactly that framing and tier, differing only
  by the `[claude]`/`[cursor]` badge `/rules` prints), ahead of anything a
  repository ships; every one of them that exists shows up as its own
  personal-tier row in the `/context` panel, the `/instructions` listing and
  the wire shape. Only an
  owned home is consulted (`HomeDirectory::owned()`); when you have not written
  the head file, Claude Code's personal memory file `~/.claude/CLAUDE.md`
  stands in for the head slot only — the two are never both read;
- **root files** — always, at session start, plus any files the walk above the
  checkout reaches: by default that walk stops at the nearest enclosing `.git`,
  and with the user-tier `instructions.walkToRoot` on it continues past that
  marker to the topmost directory **below** your home — never home itself, and
  every ancestor file keeps the same containment gate and size budget. A stray
  `CLAUDE.md` in a parent workspace is exactly why the walk is opt-in;
- **forced patterns** from config — glob-resolved, loaded every session; an
  absolute or `~`-prefixed pattern is honoured **only** when it arrives from
  the user tier, and each of its matches is then contained by your home the
  same way a checkout pattern is contained by the checkout (a symlink out of
  home is refused by path); a project tier can never name one — the loader
  keeps the tiers apart precisely so it cannot; an entry spelled `https://`
  is a document to FETCH rather than a path to glob-resolve — fetched once per
  session before the first fork, through the same guard the `WebFetch` tool's
  refusals live in (`Support\PublicUrlGuard`: loopback, private, link-local and
  cloud-metadata addresses, URL credentials, non-HTTPS endpoints and redirects
  that are not absolute HTTPS are all refused); the document shares the
  instruction files' size budget (`InstructionFileLoader::MAX_DOCUMENT_BYTES`),
  arrives fenced as untrusted remote content stating its URL provenance — it
  carries no maintainer authority and its block markers and role labels are
  neutralised — and every refusal or failure lands in the launch-notice list
  keyed by its spelled form; a project-tier URL is refused outright, the same
  law that keeps absolute patterns from that tier: a checked-out repository
  never dials out on the operator's behalf; the
  sibling user-tier key `instructionsExclude` skips (and records as refusals)
  the repository-tier instruction files its globs match — a checkout can never
  silence context its operator chose, and the personal tier is outside the
  filter by construction;
- **nested files** — a `CLAUDE.md`/`AGENTS.md` (or alias) in a subdirectory is
  injected when a tool touches a path under it, at most once per session.
  When one is actually injected the human sees that too: one
  `Instruction file loaded: <path>` transcript row (checkout-relative), on the
  same once-per-session gate as the load itself — a refused or deferred
  candidate gets the refusal notice instead, never both.

The two import trees bring their own frontmatter vocabulary; each foreign key
maps ONTO the fields above rather than adding a kind of its own:

| foreign spelling | what it becomes here |
| --- | --- |
| `globs:` | an alias of `paths:` — a comma-separated scalar splits into one pattern per item |
| `alwaysApply: true` | no extra effect — an enabled rule either stands on its own or rides its patterns |
| `alwaysApply: false` beside `globs:`/`paths:` | stays **enabled** and path-scoped: delivered when a tool touches a matching path, never spliced into the standing prompt |
| `alwaysApply: false` with no patterns | switched off at parse; `Rule::$disabledBy` records `alwaysApply` and the `/rules` listing explains the rows in one aggregate line |
| `enabled: false` | off either way — the native veto beats `alwaysApply: true` |
| `description:` | the pack's intent trigger and its one-line label |

`/init` asks the agent to write one: it studies the checkout and writes (or
improves) `AGENTS.md` at the root, which the loader reads from the next session
on — see [`COMMANDS.md`](COMMANDS.md#the-built-in-commands).

An alias is only another candidate name: it passes the same containment gate,
size ceiling, UTF-8 scrub, `@import` expansion and dedup set as `CLAUDE.md`. A
`.clinerules` *directory* (Cline's folder form) is not read.

`Bootstrap::tools()` threads **one** loader into `Read`, `Edit`, `Glob`, `Grep`,
`Write` and `ApplyPatch` so the engine's root reads and the tools' on-touch reads share one
dedup map. Handing them separate loaders would emit the same bytes twice.

Every one of those reads, and every `@import`, is scrubbed to valid UTF-8 as it
is loaded (`Utf8Scrub`): each invalid byte sequence becomes `?`,
and the document gains a trailing `[encoding: N byte sequence(s) of <file> were
not valid UTF-8 and were replaced with "?".]` line naming the file. The system
prompt is JSON-encoded into every request, so one Latin-1 byte in a `CLAUDE.md`
used to fail every turn of the session.

### Rule packs, rulebooks, and output styles

Three markdown families share one loader and one prompt fence. Rule packs live in
`~/.candy-code/rules/` and `<root>/.candy-code/rules/`; named rulebooks in
`~/.candy-code/rulebooks/` and `<root>/.candy-code/rulebooks/`; output styles in
`~/.candy-code/styles/` and `<root>/.candy-code/styles/`. Every file any of them
finds that is ON rides the system prompt inside the same `<user-rules>` fence,
and every one of them may open with the same `name:` / `enabled:` frontmatter.
What differs is the switch:

- `/rules` and `disabledRules` toggle **packs and rulebooks** — any number ride
  at once, each with its own ON/OFF.
- `/output-style` selects **exactly one style** for the session. A second
  selection replaces the first; the reserved word `off` clears the slot so no
  style rides; with no argument it lists what was found and each one's state.
  Style files are deliberately not in the `/rules` list, and a `disabledRules`
  entry naming a style does nothing — the two switches are orthogonal.
- A style whose own frontmatter says `enabled: false` stays out of the prompt
  however it is selected; the selection row says so instead of silently lying.

Both switches are session-only — nothing is written to config — and both take
effect from the next turn onward, never retroactively into a request already
made.

### `@import`

Both file types support `@path` imports, expanded by `ImportResolver`:

- `~/...` resolves against the home directory as `HomeDirectory::owned()`
  answers it — with no home this user owns (unset, relative or world-writable
  `$HOME`) the reference is left as written — **and is then refused**: the
  containment gate below judges it like every other import, so a `~/` import
  renders `<import-blocked reason="outside-repo-root">` unless the home directory
  lies inside the importing file's checkout. In practice `@~/my-conventions.md`
  in a project `CLAUDE.md` is always blocked;
  `ImportResolverTest::testATildeImportThroughTheLoaderIsBlockedAsTheDocsSay`);
- `./...`, `../...` and bare paths resolve against the importing file's
  directory;
- depth is capped at 4, after which the unresolved `@ref` is left as written;
- a reference inside a fenced or inline code span is **skipped**, so documenting
  the syntax does not trigger it;
- a reference to a file that does not exist is left as written.

Only `.md` targets are matched.

One shared "already emitted" set covers all four routes — root, forced,
`@import` inlining and on-touch — which is what stops the same bytes occupying
the context window twice on every turn. This repo is the motivating case: its
root `CLAUDE.md` contains `@./AGENTS.md`, so the resolver inlines `AGENTS.md`
into the `CLAUDE.md` document, and without the shared set `loadRoot()` would
also emit `AGENTS.md` as a second top-level document. It doubles as cycle
protection — a file that imports itself is marked before its own expansion runs.

### Containment

Every read is bounded by its own root through sugar-core's `PathJail` — nine call
sites, one per read decision: `loadPersonal()`'s personal-directory gate
(shared by the head file and its persona candidates) and its
`~/.claude` fallback (each bounded by its own directory),
`loadRoot()`'s root entry,
`loadAncestorRoots()`'s ancestor entry, `loadForced()`'s glob match,
`loadForPath()`'s starting directory and its per-level candidate,
`ancestorRoot()`'s home floor, and `expandImports()`'s gate closure. The gate
closure is threaded through **every**
recursion level, so an allowed file that imports something that imports
something disallowed is still refused.

A refusal is skipped rather than raised — this class's callers are tool results —
but it is **recorded**, and `refusedPaths()` is the pull-based seam for reading
them back. The user hears about them twice over: the launch names the root,
ancestor, forced and imported files the prompt leaves out, and a nested
`CLAUDE.md`/`AGENTS.md` refused or deferred when a tool touches a path under it
(a link out of the checkout, a file over the 60 KiB ceiling) gets one
transcript notice the first time it happens.

### Instruction diff

Mid-session edits do not move the frozen slab; they surface one turn later in
the `<turn-context>` row (`InstructionDiffTracker`). The capture fingerprints
every tracked instruction document — roots keep their bytes (diffable up to
`MAX_DIFFABLE_BYTES`) — **and every `@import` child the expansion actually
inlined**, stat-only, capped per root at `InstructionDiffTracker::MAX_TRACKED_CHILDREN`
in expansion order. The child list rides the loader's already-expanded rows, so
the capture pays no re-expansion: a child costs one stat per turn, never a read.
A child whose stat moved renders one `Read <path>` pointer line — its new bytes
are never re-spliced mid-session; the next refresh point absorbs them.

A newly detected change also surfaces to the human: one
`Instructions updated: <name>` transcript row per change — re-rendering a
change the tracker already showed stays silent, and a revert back to the
frozen bytes clears the file's row so a later edit is announced again. The
said-state lives on the loader and rides the session-state envelope as its
fifth key (`announcedInstructionUpdates`), so even on the TUI's forked-turn
path — where the parent deliberately never advances the tracker and every
child re-detects the change — the row is said once per path per session,
never once per turn; the model-facing diff still replays every turn as
before.

### Quick-add from the chat

A draft that is a single line starting with `#` (but not `##`) is a quick-add
offer rather than a turn: `# always run the tests first` raises a confirm row,
Enter appends `- always run the tests first` to your personal file
`~/.candy-code/AGENTS.md` — created 0600 when absent, held to the same
owned-home containment as every read of it, an existing file appended under a
lock — and the note reaches the model through the instruction diff described
above, never as prompt text. Escape restores the draft exactly; any other
keystroke cancels the offer and lands in the restored draft. The confirm row
quotes the first 120 characters of the note. A multi-line draft (any line
break counts, including the CR a terminal sends for a pasted newline), a paste
collapsed under a `[Pasted text #N …]` chip, a `##` markdown heading, a bare
`#`, and anything typed while a turn runs are never captured: they are sent as
ordinary prompts. The web
Composer mirrors the offer: the same one-line `#` draft raises the same confirm
chip there, and confirming lands the same locked append through the served
write method, `context.instructionWrite`.

### Opening files from the chat

`/instructions` lists the instruction files this session reads — the same
numbered rows, with bytes and the personal badge, that the `/context` panel
shows and the wire reports — and `/instructions open <n|path>` hands the
terminal to your editor on one of them. The jail is the listing itself: an
index off the rows or a path no row spells is refused by name, and the one
extra entry is your personal file, created empty 0600 when it does not exist
yet — never through a link, under the same owned-home containment as every
other write to it. A serve/headless launch has no terminal to hand over, so
there `open` answers with that row instead. What you save travels to the
model through the instruction diff above; the command adds no second channel.
`context.instructionWrite` is that channel's write side and the same jail for
every writer. The served Context panel's Edit opens a row's text with
`context.instructionRead` and saves it with the revision that text had, so a
file changed in the meantime is refused instead of overwritten. Both name the
row by the `entry` its listing carries, never by a path; both need the write
scope, so a viewer never gets the text. A file that has become a link, one
over the 61,440-byte ceiling, one that is not UTF-8 text and one that is
write-protected are refused. A save keeps the file's mode, owner, group and
other hard links. The
personal file also answers under the reserved `personal` path, as it does to
`open`, for a note added before the file exists; that is the one value a write takes
as a path.

## On-disk layout summary

```
~/.candy-code/
├── config.json        settings, permissions, the four trustedProject* keys
├── AGENTS.md          your personal instruction file (every project)
├── SOUL.md            personal persona — your voice, optional
├── USER.md            personal persona — facts about you, optional
├── settings.json      hand-authored settings   → SETTINGS.md
├── session.db         SQLite session store
├── memory/<scope>/    the memory store (project/<key>/ per project)
├── memory/.search-<key>.sqlite  the search cache (derived; safe to delete)
├── memory/.auto-memory-<key>.json  the auto-memory throttle
├── memory/.dream-<key>.json  the dream pass's throttle and journal cursor
├── memory/.compaction-journal-<key>.jsonl  every model-written compaction summary
├── memory/.git/       the memory history (`/memory log`, `/memory restore`)
├── agent-memory/<agent>/<scope>/  per-agent stores, `user` tier (this file)
├── cache/embeddings.sqlite  memory-recall vectors (derived; safe to delete)
├── agents/*.md        agent presets            → AGENTS_AUTHORING.md
├── skills/*/SKILL.md  skills                   → SKILLS.md
├── skills-proposed/*/SKILL.md  the dream pass's skill drafts → SKILLS.md
├── commands/*.md      custom slash commands    → COMMANDS.md
├── workflows/         *.php and *.yaml          → WORKFLOWS.md
├── hooks.yaml         hooks                     → HOOKS.md
└── teams/             team state
```

`--config <file>` moves **only** `config.json`. Agents, skills, workflows,
sessions and memory stay in `~/.candy-code`.

The compaction journal is append-only JSON Lines, one line per compaction
whose summary a model wrote (`/compact` or the automatic tier), tagged
`["compaction", "manual"|"auto"]` and carrying the per-exchange records and
the session-state block, secrets redacted. It lives in the home directory
only — `<key>` is the project's, `shared` for a launch with no root — and
nothing is written for a heuristic compaction. It is what the
[dream pass](#dream-pass) reads to fold recurring facts into memory.

## See also

- [`ENVIRONMENT.md`](ENVIRONMENT.md) — every variable, including the config
  keys these mechanisms read.
- [`ARCHITECTURE.md`](ARCHITECTURE.md) — where the system prompt is assembled.
- [`CONTEXT.md`](CONTEXT.md) — the compactions the memory flush runs before.
- The [README](../README.md#documentation-index) — every other page.
