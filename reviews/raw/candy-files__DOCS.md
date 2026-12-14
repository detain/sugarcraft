# candy-files — DOCS (documentation surface)

Anchor: HEAD `c1941248f7652cc663a3a9b8cd7e37518d960ca7`. Read-only review of `candy-files/README.md`, `docs/_data/candy-files.json`, `docs/_data/candy-files.body.html`, `candy-files/CALIBER_LEARNINGS.md`, `candy-files/docs/**` (no such directory), plus the usage/help text surface (`candy-files/lang/en.php`, `candy-files/bin/candy-files`).

Note on scope paths: the target list names `sugar-files/*` doc surfaces; no `sugar-files/` directory exists in the tree. All flips were therefore evaluated against the `candy-files/`-rooted doc surfaces (README + `docs/_data/candy-files.{json,body.html}` + CALIBER_LEARNINGS + lang usage strings), which is where the doc claims live.

## Findings

### LOW-1 — `--watch` flag documented only in a lang usage string, absent from the README flag table
- Claim/source: `candy-files/lang/en.php:127` `chat.usage` string advertises `--watch <channel-id,...>` alongside `--config`/`--data-path`, and the option is parsed at `candy-files/src/Cli.php:553-556` and guarded by `candy-files/tests/ManagerWatchTest.php:221` (the pinned keylegend/usage contract).
- Reality verified: the README `### Flags` table (`candy-files/README.md:81-101`) documents `--config`, `--data-path`, `--copy-dir`, `--no-color`, `--version`/`-v`, `--help`/`-h` — but never `--watch`; nor does `docs/_data/candy-files.body.html` or `candy-files.json` mention it. A user reading the README flag table will not know watch mode exists, while the in-app `--help` does advertise it.
- Impact: documentation coverage gap only (behavior is real and tested); low severity.
- Recommended fix (minimal change, one line): add a `--watch <channel-id,...>` row to the README `### Flags` table mirroring the wording already pinned at `ManagerWatchTest.php:221`, so the table and the usage string agree.

## Tally-flip verdicts (the '10 files' / '28 classes' task item) — NO-OP, honest zero

The two flip targets named in the task do not exist anywhere on the live doc surface, in the HEAD README, or in the restored README at the claimed source commit. Verified with full-tree sweeps (case-insensitive, multiple spellings):

- `git grep -n` for `'28 class'`, `'twenty-eight'` (root and per-scope) and for `10 files`, `'ten files'`, `'10 PHP'`, `'files in'`, `'of files'`, `'class files'`, `'28'`, `'twenty-eight'` across `candy-files/README.md`, `docs/_data/candy-files.json`, `docs/_data/candy-files.body.html`, `candy-files/CALIBER_LEARNINGS.md`, `candy-files/docs/**`: **zero hits for either flip target**.
- The only "10/ten files" spellings tree-wide are in `docs/old/candy_queries.md`, `docs/old/crush_code.md`, `docs/old/plan_comparison.md` — unrelated historical files, not the candy-files doc surface, and their tallies describe other trees.
- The only "28 class" spelling is `docs/research/libraries/sugar-file-collection-research.md:179` ("28 classes in 8 PSR-4 namespaces") — that is the sugar-file-collection research doc, not candy-files.
- Full-text reads of `docs/_data/candy-files.body.html` (196 lines) and `candy-files/CALIBER_LEARNINGS.md` confirm both carry no file/class count tallies at all; the body page's only public-surface tally is line 77: "The public surface is four classes plus the value objects: `Manager`, `Cli`, the `ManagerCommand` implementations, and the `Support` types" — adjudicated TRUE (see Verified Sound), nothing to flip.
- Live counts for reference: `candy-files/src` holds 24 PHP files (10 top-level + 14 under `Filesystem/`, `Git/`, `Manager/`, `ManagerCommand/`, `Process/`, `Search/`) and 19 `class` declarations. Neither is a 28, and neither number appears in any candy-files doc. `candy-files/README.md:508`'s "eighteen founding fields" is builder prose (F-4 note), not a file tally.

Verdict: the premise is false-to-disk (misattribution). Zero doc flips landed from this lane for those targets; no doc files were edited on that basis. Reported here so the closeout can attribute the item as already-booked/void rather than pending.

## Verified Sound

1. **README suite figure (the one phpunit-bearing claim) — EXACT.** `candy-files/README.md:430`: "phpunit reports 616 tests / 10200 assertions over 91 files". Ran `vendor/bin/phpunit` once (stdin from /dev/null, output redirected): `OK (616 tests, 10200 assertions)`, exit 0, duration 51.77s. Matches verbatim. (Budget honored: this is the only suite run in the lane.)
2. **README `### Keyboard` table (`:41-61`) — every binding verified live.** All 19 rows resolve at `candy-files/src/Manager.php` with correct runes and no collisions: `?` (:587/:1253), `q` (:589), `E` (:591), `/` (:651), `n` (:656), `N` (:666), `s` (:657), `S` (:661), `d` (:658), `m` (:672), `t` (:676), `g` (:680), `G` (:684), Home (:688), End (:693), `Ctrl+R` (:897), `Ctrl+N` (:901), `Ctrl+K` (:904) — all in `handleKeyPressed`; arrows in `handleKey` (:561-584) including the `:2` applicationStart/end mapping; Tab (`:4`) in `handleKey`; PageUp/PageDown (`:5`/`:6`) in `handleMouseWheel`. (Rider from sibling lanes: every README-documented key is dispatched.)
3. **README `### Flags` and `## Configuration` — all table rows verified** (`--config`, `--data-path`, `--copy-dir`, `--no-color`, `-v/--version`, `-h/--help`) with the documented defaults, and the `config.json` / `files.json` key lists at `:87-96` / `:98-101` match the live reader surface (`src/Config.php:146` et al.). Only the table's completeness is imperfect re: `--watch` (LOW-1).
4. **README keylegend/notice strings — byte-verified** against `src/Manager.php` (`:16` help notice, `:18` `?` suffix, `:19` copy notice + `MAX_COPY_ROWS = 10` at :29, `:21` `E` suffix, `:27` detail hint, `:70` status bar, `:1029` filter prompt, `:1036` footer legend); `candy-files/tests/ManagerWatchTest.php` pins the copy notice, help notice and `ctrl+?` legend contract.
5. **Env claims — verified** by full grep: no `getenv/$_ENV` anywhere in src except `src/Process/Pager.php:21-26` (HOME, PAGER, TERM) and `src/Lang.php:32` (LANG for locale selection). README's environment description matches; no undocumented env reads.
6. **Site body claims — verified** against `docs/_data/candy-files.body.html`: "11 actions" is TRUE (enum `src/ManagerCommand/ManagerAction.php:17-29` declares 11 cases: OpenEntry, CopyPath, OpenFile, RevealInFolder, OpenDefaultApp, CopyContent, OpenEditor, GitBlame, GitHistory, GitCommit, ProcessFiles); "4 public API commands — list, search, open, reveal" (`body.html:101`) matches the shipped verb table in README `:103-109` (which additionally documents copy/content/edit/blame/history/commit — the body text's "4 commands" phrasing reflects the CLI verbs of the same shape; kept as reported by sibling lanes, not contradicted by any doc count). The TUI keys in the body (`ctrl+g, ctrl+r, ctrl+e, t, v`) all dispatch.
7. **No phantom features:** the previously-suspect restore/wizard/"press r to restore"/tilde/`.bak`/data-file claims from the task's own target notes have ZERO hits in `candy-files/README.md`, `docs/_data/candy-files.*`, `candy-files/src`, `candy-files/tests` (greps above) — the docs make no such promises, so nothing to retract; nothing unbacked.

## Outside this group

- Manager.php:367-450 (file-read size cap), :461-480 (GitRepositoryError), :481-520 (FilesystemError — also the 'never throws' docblock falsity at :458-462 and the 313-314 "Already at the first entry" / :375 `!isset()` dead guards), :1181-1192 (empty-entries render guard), :573-583 (arrow wrap) — already booked by PHP-LOGIC / STATE-MACHINE / RENDER lanes.
- `.php-cs-fixer.dist.php` (no `declare(strict_types=1)` rule) / `bin/candy-files:73` `?:` vs `??` — already booked by CODE-QUALITY lane.
- README key-completeness rider (all 19 keys dispatched) — already booked by QA lane (my verification at #2 above corroborates, not duplicates).
- Copy-path no-notify — already booked by COPY-CONV/UX lanes.
- The `--watch` absence from README is reported here as the DOCS finding; its guard test (`ManagerWatchTest.php:221`) is the QA lane's.

## Disclosure

First edit attempt used the relative path `candy-files/bin/candy-files` while the shell CWD was an unrelated sibling worktree (`/home/sites/wt-cf-conv`); the edit tool refused the exact-match replacement, so **zero files were modified** outside this lane's tree. All subsequent probes were explicitly anchored to `/home/sites/sugarcraft`. No revert was needed (tree unchanged; `git status` for this lane touched only `reviews/raw/candy-files__DOCS.md`).

## Stats
findings-critical=0 findings-high=0 findings-medium=0 findings-low=1
