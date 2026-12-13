# SugarCraft remaining work: concurrency schedule (for an opencode session, up to 15 agents)

Written 2026-12-08 (evening) from read-only inspection. Base: `origin/master` = `58355da66c` (fetched while writing; the
newest commit is an automated VHS regen on top of `c5ddae4912`, MENU-TOP-2).

Sources read: `prompt_kit/handoff/OPENCODE-HANDOFF.md` (sections 3 to 8), `reviews/UPSTREAM-PLAN.md` (top status lines,
phases 0 to 6, sections 6, 10 and 11), `reviews/UPSTREAM-SCHEDULE.tsv` (232 rows), `plan_doc.md`,
`reviews/P4-13-phlix-console-spec.md`, the newest blocks of the Claude scratchpad `STATE.md`, and `git log origin/master`.

Legend for the Status column:

- **OPEN**: not landed, no evidence of work on master.
- **VERIFY**: probably done or moot. Check first (the read-only VERIFY-PACK step in wave 2 settles all of them in one pass), and only then run it.
- **IN-FLIGHT**: running now in another session. Do not start it again.
- **BLOCKED-WIN**: needs a Windows host. There is none here.
- **EXT-phlix**: work in `/home/sites/phlix/phlix-console-client` (its own git repo). The owner authorized direct-to-master there on 2026-11-20.

Sizes: S is about one schedule unit, M is two, L is three or more (from the `dur` column of UPSTREAM-SCHEDULE.tsv,
adjusted where the code shows the real scope).

## Update 2026-12-09 (read before wave 1)

Master is `727ab309b5`. IMG-PORT-g3 has landed (with an APNG cap and the PNG full-decode verifier), so every BO-image prerequisite is met. CIF-9's async half has landed and is verified on CI Windows, so the CIF-9 row in E2 is DONE. The other E2 Windows items stay. Add two small steps to wave 1 in the sugar-image lane: PNG-KEY-FIX and a review-only pass of PNG-DECODE-CHECK. Both are described in the top note of OPENCODE-HANDOFF.md. The CI-red sweep is done: sugar-core, vterm, vcr, mail, ssh-launcher and candy-code PHPStan are all green. The only remaining reds are the deferred figure drift and the skeleton-lib coverage jobs.

> Dated 2026-12-11 (DOCS-1, PLAN-REVERIFY-1211 re-derivation at chain-78 `5d553e9e64`): (a) IMG-PORT-g3 landing is now stamped with receipts — the g3 branch was adopted onto master's first-parent chain (lane-side merges `c9838be7b1`/`f48b92ffa0`/`7d9524c803`), `sugar-image/src/PngPixels.php` exists at the anchor, and the review-fix chain includes this very note's own stamp `727ab309b5`; the item-2 "unit lacking landing row" gap is closed by this sentence. (b) CIF-9 "verified on CI Windows" is FALSE-to-receipt: the code landed (`a8c30d10d7` sync fix, `e7b170aee4` async port, `32dfdd7761` signal-each-MSYS-process, `d6fb82b8ec` ci windows-smoke legs — all ancestors of chain-78) but those commits' own messages say "unverified on Windows", and no in-repo CI receipt exists at the anchor (grep of `.github` receipts and the plan turns up none). Downgrade: the CIF-9 row in E2 is VERIFY-EXTERNAL, not DONE — do not assert CI truth from this document.


---

## Owner decisions, 2026-12-08 (final; do not re-ask)

The owner's rule is to pick whatever gives the best libraries and apps, and the owner wants Windows support. That settles every gate in R7:

- **Phase 6 build-out lists: APPROVED.** All 42 BO steps may start once their prerequisites land. VERIFY-PACK no longer asks about them.
- **D13 candy-top Windows: option A, finish Windows support.**
  - Build each collector with its Windows source.
  - Remove the "unsupported" notice only when that collector works.
  - Add the candy-top Windows CI job in P4-4, through the merge lane.
- **D20: WAL with synchronous=NORMAL**, as answered on 2026-12-08. The "stays FULL" line in plan section 10 is superseded.
- **Windows items are no longer report-only.**
  - ci.yml already runs windows-latest jobs (around lines 693 and 940), so Windows verification happens there.
  - Each Windows step (P1-5d, CIF-9 async tree-kill from `tmp/cif-9-windows-tree-kill`, CG-WIN-1, WindowsBashSmokeTest, the ChildPumpTest poll arm, the P1-8 ConPty items, candy-top D13):
    - lands only after a clean review;
    - then waits for the master Windows jobs;
    - fixes any red in a follow-up step.
  - Extend the CI Windows matrix where a step's tests are not covered yet; that edit goes through the merge lane.
  - E2 becomes "WIN-VERIFY via CI", not "report only".
- **Removals that break outside consumers go ahead** (no backward compatibility):
  - the sugar-dashboard aliases and forwarders (C1);
  - the forms and widgets façade aliases (P2-6);
  - the quickpick setters (P2-10).
- **Fix the outside consumers in the same wave:**
  - phlix `CommandPalette` moves to the new quickpick API inside the next phlix lock-bump step.
  - `webhooks.interserver.net` and `php-dup-finder` (both under /home/sites) each get a small step in their own repo that moves their call sites to the canonical names. It lands before or together with the removal, after the same review loop. Their CI must be green.

## 0. What changed since the handoff file was written (read this first)

- **Landed since the handoff:** CC5-ARGV-4 `5c8bfdbf3d`, MENU-CC-2 `e5c112d561`, E-DIFF-p1-1 `ee9dffdc78` (old branch deleted locally and on origin), MENU-TOP-1 `6ce791d192` (MainMenu), MENU-TOP-2 `c5ddae4912` (OptionsMenu), PD2A-PORT-tests `9346674226`, root lock refresh `579df4abc1`, and the flake fixes `d43640fd49`, `3834048f20`, `c701bef77f` and `ca1f8f093f`. The candy-top menu track is **closed**: SignalMenu, ReniceMenu, HelpMenu and MenuDraw are not menus and stay as they are (STATE.md, 2026-12-08 late).
- **In flight right now:** `IMG-PORT-g3`, branch `tmp/img-port-g3`, worktree `/home/sites/sugarcraft/wt-img-port-g3`. It touches `sugar-image/src/{ApngDecoder,ImageSource,Mosaic,PngPixels}.php`, `candy-code/src/{Attachments/FileMentions,Media/MaskIngest,Protocol/Methods/TurnMethods}.php`, `Tui/MediaForm/Sections/ImageSection.php`, `candy-code/lang/*.php` (12 locales) and `candy-code/COMPARISON.md`. The scratchpad worktree `wt-rv-g3-image-png` and the branch `backup/rv-g3-image-png-prev` are kept until it lands. *(dated 2026-12-11 DOCS-1: this in-flight mark is stale — IMG-PORT-g3 LANDED; see the 2026-12-09 update note above for landing receipts; scratch worktree/branch are E3-cleanup candidates, not live lanes.)*
- **opencode is running a phlix CI sweep right now** (process tree under `/tmp/opencode/phlix-ci-sweep-1208/`). Before you start the phlix lane (P4-13-0), confirm that sweep is finished or has pushed, then fetch phlix's origin first.
- **Wrong claim in plan_doc.md line 1:** it says the late libraries' "APIs now exist". They do not. `sugar-clipboard`, `sugar-codec`, `sugar-jwt` and `sugar-ws-rpc` on master hold only `src/.gitkeep` and `tests/PsrAutoloadTest.php` (the D9 skeletons). So the doc item "late libraries' docs" (DOC-LATE-*) waits for the NL-* library steps. So does every consumer that needs those libraries: RemoteSessionHost onto ws-rpc, clipboard, P4-8, P4-10d, P4-11 and phlix Workerman. *(dated 2026-12-11 DOCS-1: superseded for three of the four skeletons — live src counts at chain-78: sugar-ws-rpc/src 28 files (NL-wsrpc landed ac66bc33c0), sugar-clipboard/src 11 files (NL-clipboard c7d31b084f, CC5-CLIP chain-37), sugar-codec/src 2 files (FlatYaml + BlockListYaml, NL-codec chain-43); only sugar-jwt/src is still 0 (NL-jwt genuinely OPEN). The "hold only src/.gitkeep" sentence was true in 2026-12-08 and is kept visible as history.)*
- **D25 file-watch primitive has no step.** Section 10 of the plan takes the D25 recommendation by default ("A: new primitive in sugar-async"). No sugar-* lib has one (only `candy-mdview/src/FileWatcher.php` polls). P4-3d, P4-6a, P4-7 and P4-9d need it. **Added as ASYNC-FW** (library first).

---

## 1. Remaining steps

Counts: **142 steps outside the build-outs, plus 42 build-out (BO-*) steps, so 184 in all.** Separately, 1 step is in
flight. Of the 142: 6 rows are VERIFY (usually closed with a record line, no code); B1, B3 and B5 are checked inside
VERIFY-PACK; and 2 are BLOCKED-WIN (P1-5d and E2).

### 1a. Phase 0 leftovers

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| A4 (+B2) | Remove the NUL keepalive written into the child's stdin. `withKeepalive` throws under `HostSshdTransport`. B2 (does the NUL reach a raw TUI) is reproduced in a scratch harness first. | lib:sugar-ssh-server: `src/Middleware/Keepalive.php`, `src/Server.php`, `src/Transport/*`. candy-code has no keepalive site (grep), so the cc-5 lane in the TSV is not needed. | none | S | CLOSED-BY-P1-7c-ssh 2026-12-10: beat moved onto session output channel (pick 48c6a2e2f8); B2 pre-edit scratch harness proved old NUL landed on raw child stdin (00 bytes, empty stdout); serve() throws on non-KeepaliveArming transports; DocSurfaceTruthTest arms flipped in-step |
| C1 | sugar-dashboard: remove 88 `get*` forwarders and 15 `class_alias` shims. Tests move to canonical names. | lib:sugar-dashboard | Caller grep across the monorepo **and /home/sites** (`webhooks.interserver.net` imports Dashboard Layout, StatusBar and Foundation; see plan 9b) | M | OPEN (101 `@deprecated` and 10 alias files still on master) *(dated 2026-12-11 DOCS-1: this status cell was false-to-disk — C1 is DONE on master at merge `43532940ee` (ancestor of chain-78); the forwarder delta 227->139 (-88) matches the row's own "88 `get*` forwarders" scope exactly (RG12 proof, re-verified by re-derivation at the anchor). Live counts at chain-78 differ from the stale "101/10" numerals because the removal already ran: `@deprecated` markers now total 54 and the `function get[A-Z]` form sums 121 across sugar-dashboard/src (the remaining 139 forwarders are the documented keep-surface); note the :628 redo-lane record already carries the honest DONE note. History kept visible per flip-law.)* |
| VERIFY-PACK | One **read-only** agent settles every VERIFY row: B1 (Panes, after P2-4 `063b1fbd71`), B3 (Kitty ids, after P1-13 GraphicsFrameSession), B5 (Alt+V, after CC3-voice `76a6cf01c`), P1-8c-ssh, P1-15-CLOSE, P3-5c-bundles, P4-10a, CC2-TABS (session strip, MenuBar pane tabs), CC5-REST, and BO approval status. Output: a verdict table in the scratchpad. | none (writes nothing in the repo) | none | S | OPEN |

### 1b. Phase 1 leftovers

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| P1-7c-cc1 | candy-code `Backend/CancellationToken.php` replaced by sugar-async `CancellationSource` and its token. | **36 src files**: `Backend/*` (11), `Backend.php`, `Host/*` (11, SessionHost, TurnController, TurnRunner, CompactionService), `Chat.php`, `Chat/Handlers/{HandlesKeys,HandlesPointer,HandlesRunControl,HandlesSessionSurface,HandlesTurnCompletion}.php`, `App/{BackendToolEventsMsg,BangShellResultMsg}.php`, `Commands/BangShell.php`, `Permissions/PermissionPrompt.php`, `Protocol/Methods/MediaMethods.php`, `Workflows/WorkflowEngine*.php`; **145 test files**. Holds cc-1, cc-5 (Host) and **cc-2h** (Chat hot spots). | P1-7 (done `052c068150`) | L | LANDED 2026-12-10 d2fbc80abc..cf0e53e163 |
| P1-7c-scriptui | `candy-scriptui/src/Runtime/TimeoutGuard.php` onto CancellationSource | app:candy-scriptui | P1-7 | S | LANDED 2026-12-09 076d78da23 (chain-22, 3 picks) |
| P1-7c-sql | `candy-sql/src/Admin/{CancellableQuery,QueryTimeout,QueryCancelledException}.php` | app:candy-sql | P1-7 | S | LANDED 2026-12-10 55664a3a2b (chain-21, 5 picks) |
| P1-7c-ssh | `sugar-ssh-server/src/Context.php` replaced *(dated 2026-12-11 DOCS-1: "replaced" is false-to-disk — folded in place, file retained: `sugar-ssh-server/src/Context.php` exists at chain-78 and e5f8c8c698 "fold Context cancellation onto the sugar-async CancellationSource (P1-7c)" edits it in place, 38 lines touched)* | lib:sugar-ssh-server | P1-7, A4 (same lane) | S | DONE 2026-12-10: picks 48c6a2e2f8+e5f8c8c698+1d692245c7 (lane dd2aad148dd..aa67b56ea1, patch-ids SAME x3); r1 APPROVE 0-0-0-1 (REVIEW-aa67b56e.md) |
| P1-8c-ssh | InProcessTransport teardown on sugar-pty TerminationPolicy | lib:sugar-ssh-server | P1-7c-ssh (same lane) | S | CLOSED-BY-DECISION 2026-12-11 (SSH-FOLD probe verdict): TerminationPolicy fold DECLINED with evidence — 5 pinned divergences (final PosixChild type-lock vs interface pins; uniform group/pid reach cannot express pinned pid-SIGHUP-to-group-SIGKILL-to-direct mix; group-empty probe flips pinned honest boundary; 1.0s+1.0s vs pinned 0.2s-no-confirm; policy lacks the $pid>0 018-sentry) — minimal widening = re-implementing the ladder in sugar-pty = prohibited shape. Ladder KEPT hand-rolled (functionally sound + hazard-gated); G1 audit sugar-video-precedent claim was false-to-disk (zero non-pty consumers); sugar-pty ergonomics noted as optional backlog. |
| P1-8-REST | sugar-pty: MultiPump tick leftover bytes counted (needs a new public API); ReactPump EOF race (recorded pre-existing red `ReactPumpTest` exit -1). The Windows ConPty items are left out (BLOCKED-WIN, go to WIN-CHECK). | lib:sugar-pty (PTY-heavy suite) | none | M | DONE 2026-12-10 (2 picks landed 7d50ee0903-batch era, additive MultiPump byte-API: 1ad9a95cf9->7a3dbd9623 readBytes and droppedBytes accounting, d92e2a64db->7c89e34aa3 API-reference regen; sugar-pty full 1095/4112/23S EXACT rc0, cc Pty/Terminal 1895/135398/1S rc0; NIT-1 README:640 dropped-bytes wording to DOC-J) |
| P1-15-CLOSE | Remove the `InfocmpBinary::runBounded()` usleep loop once the last sync caller (sugar-image `Mosaic` probe) is gone. Plan P1-15 "criterion 1 open". | lib:sugar-colorprofile | IMG-PORT-g3 landed | S | VERIFY |
| P1-5d | Delete static `ChildPump::drain()`. Note: `sugar-async/src/AsyncOps.php:692` still calls it internally, so the step must move that caller too. | lib:sugar-async | Windows runtime check | S | BLOCKED-WIN (end lane E2) |

Not remaining in phase 1 (closed by record): P1-5c-top, -scriptui, -gitserver and -dashboard (VOID); P1-6c-forms
(SKIPPED); P1-6c-cc4 (VOID); P1-11c-bundles (SATISFIED); P1-11c-cc1, -vcr and -codetime (ACCEPTED EXCEPTIONS).
The phlix rows P1-4c, P1-6c, P1-11c, P1-12c and P1-13c-phlix are folded into the P4-13 phases (section 1g).

### 1c. Phase 2 leftovers

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| P2-11L | sugar-readline owns `LineBuffer` and the editing modes (D7). `stty` moves to `Util\Tty`; the idle usleep ladder moves to `stream_select`. | lib:sugar-readline | none | M | Status: DONE on master at d6c7c9cbfd1e6fb0af697d710e67ac4de4c02d37 (landed 2026-12-09 by P2-11L lander) |
| P2-9 | sugar-focus `FocusRing` as the single primitive. `FocusTrap` wired into sugar-overlay modals or deleted. Click-to-focus glue. | lib:sugar-focus, lib:sugar-overlay | none | M | Status: DONE on master at 69c583eb5dad26d4371d10163122dc356a525157 (landed 2026-12-09 by lander); chain-60C honest-zero re-verification 2026-12-10: click-to-focus verb FocusRing::focusHit at sugar-focus/src/FocusRing.php:388, behaviorally pinned tests/FocusRingTest.php:185-194, landed via ebb02f8070 inside merge 69c583eb5d — no new commit owed |
| P2-5 | sugar-navstack typed frames; immutable `Breadcrumb`; keys | lib:sugar-navstack | none (P1-2 done) | M | DONE 2026-12-10 *(SHAs added dated 2026-12-11 DOCS-1: picks dd4a98230f "Breadcrumb typed-state value objects (Frame + BreadcrumbSettings)" / 068ef5146e "frame, settings, and focus-key test pins" / cffd8e9de7 "navstack README typed-state docs + regenerated site pages" / b9806b4648 "r1-fix deprecation tags and with*-first doc pass" — all ancestors of chain-78)* |
| P2-7a | sugar-table TEA `update`, `TableKeyMap`, mouse, sort | lib:sugar-table | none (P2-1 done) | M | Status: DONE on master at 34f899693f5d16c4bc78976b304c9ddf7df89314 (landed 2026-12-09 by P2-7a lander) |
| P2-11 | sugar-datepicker mouse day selection, keymap help | lib:sugar-datepicker | P2-11 LANDED b0618e75ee->55493b06b7 (4 picks: src/tests/docs-regen/README; datepicker full OK 527/2353; CC2-PANES+CC2-POINTER halted this chain) | L | LANDED *(dated 2026-12-11 DOCS-1: status was still OPEN but the 4 master picks are all chain-78 ancestors — d0c027836b "mouse day selection + keymap data (P2-11 src)" / d82d694ba0 "pin mouse click day selection + keymap surface (P2-11 tests)" / 100390a987 "regenerate API docs (P2-11)" / 55493b06b7 "document mouse day selection + keymap (P2-11 docs)"; b0618e75ee is a pre-weld lane tip kept only as provenance, not an ancestor; mouse click day-selection lives in src/Model.php)* |
| P2-10 | sugar-quickpick setters removed, mouse rows, narrowing. The `FileHistory` merge **also edits sugar-readline**. | lib:sugar-quickpick, lib:sugar-readline | P2-11L | M | DONE *(SHAs added dated 2026-12-11 DOCS-1: picks 666287ade0 "remove the deprecated setter family" / 8a32ab4908 "narrow incrementally when the filter prefix extends" / 066a9417f6 "mouse row zone-id contract" / 2cc84f34ac "FileHistory - merge the containment, bounded-read and short-write laws into the readline survivors" — all ancestors of chain-78)* |
| P2-6 | sugar-forms typed update, `FormResult`, multi-select, groups, `LineBuffer` via readline, validators, `FormKeyMap`; **alias surface deleted, including the sugar-widgets façade aliases** | lib:sugar-forms, lib:sugar-widgets | P2-11L, P2-9; caller grep of `php-dup-finder` and `webhooks` (plan 9b) | L | CLOSED-at-98d3eeaf70 2026-12-10 (chain-60A P2-6-LEGS weld: FormResult VO additive; six legs CLOSED-BY per lane probes; readline composer-cycle seam STANDS owner-gated; validators off-contract x7 STANDS); history 2026-12-10 PARTIAL: sugar-widgets facade surface deleted (chain-21 a08b0c963e, 2 picks); FormKeyMap rename landed 2026-12-12 via P2-6R salvage lane (owner ruling: land-via-review; reviewer APPROVE 0 0 1 1 measured 2824T/7626A zero-delta) | P2-6R rename leg CLOSED-at-chain-61 de8b8ab28e (re-carried by welder-65 2026-12-11: the earlier booking rode the phantom chain-63 and never landed; the rename itself is on origin ancestry via the chain-61 carrier row).
| P2-7b | sugar-widgets `Table` (`src/Table/*`) merged into sugar-table, then removed | lib:sugar-widgets, lib:sugar-table | P2-7a, P2-6 (sugar-widgets lane) | M | CLOSED-at-c043839a56 2026-12-10 (chain-60G P2-7b weld: 18daf60ff8->c043839a56 plain pick, patch-id SAME 56c645667b, 47 files 22D/25M widgets-only *(precised dated 2026-12-11 DOCS-1: file split is 43 under `sugar-widgets/` + 4 `docs/` paths — MATCHUPS.md plus three `sugar-widgets` site fragments — so "widgets-only" understates the docs footprint slightly; the src claim is exactly right)*; sugar-table src untouched by design — canonical home already on master via P2-7a 34f899693f). ERRATUM 2026-12-10 (60G R3, reviewer MINOR-2): the weld body's 'strict public-method superset' claim is FALSE by name (15/50 shared; 34 absent tree-wide) — supersession holds behaviorally, consumers=0, TEA contract present |
| CC2-TABS | candy-code `Tui/SessionTabs.php`, `Tui/Window/WindowStrip.php`, the session strip and the MenuBar pane tabs onto sugar-widgets Tabs (the P2-2 consumers that are left; FormTabs, SettingsTabStrip, candy-files and candy-sql are done) | cc-2l (cc-2h if the session strip lives in `Tui/Renderer.php`) | VERIFY-PACK | M | VERIFY |
| DISC-GIT-1 | candy-git armed confirm onto sugar-widgets Confirm/Disclosure (a handoff item 4 consumer) | app:candy-git | none | S | DONE 2026-12-10 (chain-39 picks 961f3c5ff8/c493b82c6b/f31156d346/008a1fd8d0/f044e4200a, full branch aa52bd4ba2..ecbf9987d9 incl 2 keep-adopted DISC-GIT-1b objects disclosed by reviewer+finisher; all arms routed onto frozen sugar-widgets Confirm, answerArm mismatch-leg App.php:1386 sole exception disclosed+pinned *(historical cite, annotated dated 2026-12-11 DOCS-1: true at weld time — at chain-78 the `answerArm` symbol appears zero times under candy-code/src and the mismatch-leg line has shifted; preserved as dated record, do not use :1386 as a live locator)*, withHint(false) truth-restore; r1 APPROVE 0-0-0-1 (REVIEW-ecbf9987.md); gates candy-git 791/27913/3S EXACT + Confirm|AppTest|ConflictMarker 177/704) |

### 1d. Phase 3

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| P3-1 | sugar-vterm alt screen, DEC mode table, DCS, `Sgr::applyParams`, perf ranks 75 to 77 | lib:sugar-vterm | none | L | DONE 2026-12-09 at 2b2de1fc0d8b7796317fd8d60ac6d94ee53227db (P3-1 lander) *(dated normalize 2026-12-13 PLAN-AUDIT-1213 G3-F2: the cell carried a contradictory dual stamp — a leading OPEN plus a mid-row 'Status: DONE on master at 2b2de1fc0d…' line; disk+ledger resolve DONE; cell normalized to the dated form, the erratum-style row preserved as annotation, history not rewritten)*
| P3-1c-codeshot | codeshot SGR and colour tables onto vterm | app:candy-codeshot | P3-1 | S | LANDED 2026-12-10 dfdc168e07 (chain-23, 3 picks) |
| P3-1c-pty | sugar-pty `Output/*` merged into vterm `Sgr`, then removed | lib:sugar-pty | P3-1, P1-8-REST (same lane) | S | DONE 2026-12-10 (chain-35 picks b1c8d09ad9/db138ec999; Output SGR copies retired onto vterm Sgr canonical, r1 APPROVE 0C/0M/0m/1n) |
| P3-1c-vcr | vcr alt screen via vterm | app:candy-vcr | P3-1 | S | DONE 2026-12-10 (chain-35 picks ae7215729e/c2fdd8c9d7/aa0c1aa1fa/197bf61ddf; option-(a) widened scope: vterm emit-side AltScreen catalog + vcr derive, r1 APPROVE 0C/0M/1m) |
| P3-2 | sugar-animation `GifEncoder` with frame differencing; renderer allocations | lib:sugar-animation | none | L | LANDED 2026-12-10 6ce28d1936 (chain-21, 7 picks) |
| P3-2c-gifview | gifview on GifEncoder, watch interval | app:candy-gifview | P3-2 | S | DONE on master at 84feca50f9 (landed 2026-12-09, chain-29; picks 77caf4195d,0dac19bda8,84feca50f9 from lane range 3ade451638..07a02064c0; verdict /tmp/opencode/P3-2c-gifview/REVIEW-07a02064.md APPROVE 0 0 0 0) |
| P3-2c-vcr | vcr `PhpGifEncoder` replaced | app:candy-vcr | P3-2, P3-1c-vcr | S | CLOSED-BY-EXISTING 2026-12-11 (VCR-GIF probe verdict): PhpGifEncoder already delegates to SugarCraft\Animation\GifEncoder since cfa4f38514 (+ pin relocation 30e16b0491, 26T/4831A delegation pins green); zero replacement work remained. |
| P3-3 | sugar-video `renderDirect` via `GraphicsFrameSession`, `frameAtCmd`, async decoder | lib:sugar-video | none (P1-13 done) | M | DONE 2026-12-10 (renderDirect leg CLOSED-BY 12497deff4; async decoder and frameAtCmd legs landed; docj report-only README and MATCHUPS rows stand uncured) |
| P3-4 | sugar-diff Myers, `DiffPainter`, `Patch`, `EditMatcher` | lib:sugar-diff | none | L | DONE on master at 661a4bb4ba (landed 2026-12-09). Erratum 2026-12-10 (chain-21, adjudicated): `Intraline` is NOT-A-STEP — sugar-diff/README.md:150 records no Intraline surface and /tmp/opencode/P3-4/REVIEW-65fd786a.md:37 judged it not a separate deliverable; dropped from this row's scope. EditMatcher leg landed 2026-12-10 as P3-4b (791a74576e, chain-21, sub-step of this row). DiffPainter consumer legs stay open: see P3-4c-cc1 (:124) and P3-4c-cc2 (:125). *(dated 2026-12-11 DOCS-1: `DiffPainter` is a PHANTOM symbol — sugar-diff/src has no DiffPainter.php at chain-78, and the P3-4c-cc2 weld subject a799dcc582 itself names it the "DiffPainter phantom"; the consumer legs are folded: P3-4c-cc1 landed as c82979dc1c and P3-4c-cc2 is CLOSED-at-a799dcc582, so no open DiffPainter leg remains. The name-cell `DiffPainter` token is kept as historical scope prose per the flip-law, not erased.)* |
| P3-4c-cc1 | candy-code `Tools/Concerns/BuildsUnifiedDiff.php`, `Tools/Edit/*Matcher.php`, `PatchParser` | cc-1 (Tools) | P3-4 | M | LANDED *(dated 2026-12-11 DOCS-1: c82979dc1c "P3-4c-cc1: fold unified-diff header assembly, hunk relocation and dialect regexes onto sugar-diff" is an ancestor of chain-78. Content proof: `BuildsUnifiedDiff.php` imports `SugarCraft\Diff\{Diff,DiffOptions,Reader\UnifiedScan}`; `Tools/Edit/` no longer contains any `*Matcher.php` (only PatchParser/PatchHunk/PatchOperation/PatchAction/EditFailureHints remain). **CRITICAL: this row is ALREADY ON MASTER — never fund it as code work again.**)* |
| P3-4c-cc2 | candy-code `Tui/Renderer.php` diff rows, `Tui/DiffGutter.php` onto DiffPainter | **cc-2h** | P3-4, CC2-CHAT | M | CLOSED-at-a799dcc582 (welded 2026-12-10, chain-60D): fold shipped — ScanRowKind::isContentRow gate via DiffGutter::rowKinds onto UnifiedScan, 4 pins + zero-byte-divergence pin (lane 432bb98389, r2 APPROVE 0-0-0-1; prior 'DiffPainter landing deferred' chain-21 note stands — the fold rode the P3-4c-git precedent, sugar-diff src untouched). Twin adjudication 2026-12-10: competing painter branch tmp/cc2 (44618439d9) PERMANENTLY UNWELDABLE — object unrecoverable, refs and forensics gone, its verdict struck false-to-disk (UnifiedScan names no DiffPainter consumer) |
| P3-4c-git | candy-git `DiffViewer`, `Renderer` diff, `Patch` | app:candy-git | P3-4, DISC-GIT-1 | M | DONE 2026-12-10 (4 picks landed on the chain-42 batch off 7d50ee0903: 311dee9b02->b4199f9ca4 hunk scan onto UnifiedScan grammar, 65ca8b522b->99273b47a7 currentHunkPatch assembly onto the sugar-diff Patch, ccd6064abc->5fe82946a0 diff pane painted from the library scan, 557784b3cb->d664db3e9c untracked new-file patch through the library writer; patch-ids SAME x4, all-candy-git pathset, sugar-diff src untouched; candy-git full 801 tests/27947 assertions/3S EXACT rc0, sugar-diff 327/3345 UNMOVED, cc Diff-Patch-Edit window 1668/30131 with its single failure being the tolerated GlobDialect carry (quoted verbatim, not cured); reviewer MINOR-1 unpinned binary-label absence and 3 NITs queued as fast-follows, no weld-side code added; P4-6a unblocked) |
| P3-5c-bundles | bundles `Support/Log.php` on sugar-log. `candy-discord/src/Support/Log.php` has no file-read call (grep), so it is probably not applicable, like the five consumers the owner dropped. | bundles | VERIFY-PACK | S | VERIFY |
| SL-API-1 | owner answer I: Logger `setTimeFormat`, `setPrefix`, `setOutput`, `setErrorStream` and `setPartsOrder` removed (`sugar-log/src/Logger.php:585-724`). Callers move to `with*()`. All callers are inside sugar-log (grep). | lib:sugar-log | none | S | DONE 2026-12-10 (SL-API-1 LANDED chain-36 2026-12-10 — r1 APPROVE 0C/0M/0m/1n; chain-36 pick b030559f2e; five Logger in-place setters removed, callers to with*()) |
| SL-ROT-1 | owner answer H: size rotation on write (keep N), and `LogReader`, `LogTailWindow` and `LogViewer` follow across rename and truncate and read into `.1` | lib:sugar-log | SL-API-1 (same file `Logger.php`) | M | LANDED 2026-12-10 3cc8531e7cf0a670ac9b35fb48ee9d187cf196ab *(carrier precision dated 2026-12-11 DOCS-1, per RG12 MINOR-3: code carrier is 9746d70068 "sugar-log: Rotator - size rotation policy with keep-N generations (SL-ROT-1)" (lang x16 + src); 3cc8531e7c is the DOCS carrier (README + docs/_data/sugar-log.api.html + docs/lib/sugar-log.html, +73/-2 — no Rotator code in it). Both chain-78 ancestors.)* |
| SL-ROT-2 | consumer: candy-code `Hooks/BuiltIn/AuditHook.php` (own `audit.log.1` roll, `:618`), `Diagnostics/TuiErrorLog.php` (own `.1` rename, `:252`), and the `.1` fill in `Hooks/BuiltIn/AuditLogReader.php` move onto sugar-log rotation; `docs/HOOKS.md` | cc-4 (Hooks, Diagnostics) | SL-ROT-1 | M | OPEN |
| P3-6 | sugar-metrics `HttpExposition`, incremental Prometheus, packed StatsD | lib:sugar-metrics | none | M | LANDED 2026-12-09 28e5d5f5fb48c82ce0941c98a21d7beb86abfe95 |
| P3-6c-gitserver | git-server `Stats` on sugar-metrics | app:candy-git-server | P3-6 | S | DONE 2026-12-10 *(SHAs added dated 2026-12-11 DOCS-1: picks 2b028a201c "serve Prometheus metrics from the stats server" + cbeb8460c2 "put Stats on sugar-metrics (Prometheus plane)", chain-37 handoff 44ff1558ae "chain-37 handoff — CC5-CLIP, P2-5, P3-6c-gitserver landed onto master" — all chain-78 ancestors)* |
| P3-7pre-cc4 | dedupe candy-code `MCP/HttpMcpServer.php` and `MCP/SseMcpServer.php` (shared base or trait inside candy-code) | cc-4 (MCP) | none | M | Status: DONE on master at 8ec5e9c41e6c23bcc8538bba777ca76b95409301 (landed 2026-12-09 by P3-7pre-cc4 lander) |
| P3-7 | sugar-mcp-client HTTP, SSE and OAuth transports, `McpTool` annotations, `list_changed`, `StdioMcpServer::new()`. `ExchangeLock` and `Protocol/JsonRpc` already exist there. | lib:sugar-mcp-client | P3-7pre-cc4, P3-10 (P3-10 moves `JsonLines\Reader` out of sugar-mcp-client) | L | DONE 2026-12-10 - S1-S3 landed 2026-12-09 (picks a7faf62c0b/18f67b213f/5e2152c968 — dated 2026-12-11 DOCS-1: that trio are PRE-WELD LANE TIPS (objects exist, NOT chain-78 ancestors); the landed master picks are 68e8818c5c (S1) / 2345aff29e (S2) / a0fccb4c4c (S3), chain-26 handoff 0dc809f7c4 with tsv rider 99cde11a30, all chain-78 ancestors — cite those); S4-S7 landed 2026-12-10 chain-28 (picks 41fac5afdf/6bc2452f04/bed0a3fba0/2d6252c963 + tsv/Bootstrap riders — all four chain-78 ancestors, subjects P3-7b S4 / P3-7 S5 / P3-7 S6 / P3-7 S7) |
| P3-7c-cc4 | candy-code `MCP/*` (45 files — dated 2026-12-11 DOCS-1: live count at chain-78 is 20 files under candy-code/src/MCP/ via find -type f; the weld-era scope prose is kept visible; row remains OPEN as future work), `LSP/LspExchangeLock.php`, `Session/SessionLock.php`, `Protocol/JsonRpc.php` onto sugar-mcp-client; `docs/MCP.md` | cc-4, cc-5 (Session) | P3-7, K-FIX, D20 | L | OPEN |
| P3-8 | owner answer C: sugar-releases `ReleaseProvider`, `RetryPolicy`, streamed hash, `PharVersion`. Includes the parity diff of the two self-update engines. | lib:sugar-releases | none | M | Status: DONE on master at ac1a23f630e870bd6ecdc8920f631f62f541d409 (landed 2026-12-09 by P3-8 lander) |
| P3-8c-top | `candy-top/src/Cli/SelfUpdate.php` (949 lines) deleted onto sugar-releases. Keep the sidecar, detached-signature and rollback cases. `Support/Version.php` moves to PharVersion. | app:candy-top | P3-8 | M | OPEN |
| P3-8c-cc5 | `candy-code/src/Cli/SelfUpdate.php` forwarders deleted; `Cli/HelpPageReflow.php` (287 lines) deleted; `Cli/Help.php` renders via sugar-cli `HelpText::fromSpec`; `tests/Cli/HelpTest.php`; docs | cc-5 (Cli) | P3-8 | M | OPEN |
| P3-8c-tetris / -minesweeper / -flappy / -gifview / -image | five `Support/Version.php` copies onto `PharVersion` (5 steps) | one app lane each | P3-8 | S each | DONE 2026-12-10 (five legs: gifview chain-30 9cbcc94c17/888401d3a0; minesweeper chain-31 671cfea5a1/dca41605d5; tetris chain-31 b79fd81afd/46df873f4d; image chain-32 9b676bf522/80e9e9d366/fce9f03c37; flappy chain-32 cbca91ad75/cffdbbb6ad; reviews {gifview/msw/tetris r1 clean, image r2 APPROVE 0-0-0-1, flappy fresh-r1 APPROVE 0-0-0-0}) |
| P3-9 | sugar-ignore `Glob::matches`, `IgnoreWalker`, verdict memo | lib:sugar-ignore | none | M | LANDED 2026-12-09 2c8ebab094f76397ec68ab073946a190de55cadf |
| P3-9c-cc1 | candy-code `Tools/BuiltIn/{Glob,Grep}.php`, `Tools/IgnoreRules.php` | cc-1 (Tools) | P3-9 | S | LANDED *(dated 2026-12-11 DOCS-1: 9625cf42b0 "candy-code: S-T06 - Tools\IgnoreRules becomes an adapter over sugar-ignore (G-10=A)" is a chain-78 ancestor. Content proof: `candy-code/src/Tools/IgnoreRules.php:7` `use SugarCraft\Ignore\IgnoreRules as LibIgnoreRules` (+ docblock 'handling of undecidable (hostile, too-costly) rules - lives in sugar-ignore' :26, engine ??= :90/:254); Glob.php:12/:50/:443 and Grep.php:16/:265 consume the adapter. **CRITICAL: this row is ALREADY ON MASTER — never fund it as code work again.**)* |
| P3-9c-cc4 | candy-code `Context/RuleLoader.php` | cc-4 | P3-9 | S | OPEN |
| P3-9c-codetime | `Ignore/SugarTrackIgnore.php` deleted | app:candy-codetime | P3-9 | S | LANDED 2026-12-11 chain-45 tip=80cf4c8557a55834cf0a8bd7379220c41813ced3 |
| P3-10 | `SseReader` and the JSON-lines reader in sugar-async (moved out of sugar-mcp-client) | lib:sugar-async, lib:sugar-mcp-client | none | M | LANDED 2026-12-09 651de638ed (chain-22, 8 picks) |
| P3-10c-cc3 | candy-code `Providers/{CustomProvider,SglangProvider,SseData}.php`, `Providers/Concerns/{OpenAiResponsesWire,AnthropicMessagesWire}.php` | cc-3 | P3-10, CC3-REST (same lane) | M | 🟢 CLOSED 2026-12-12 (chain-56) — 1 plain pick e4afd5d92c->79084824ee (patch-id SAME, no -x); row names exactly the 5-file SseData-dedupe seat set and the fold landed it: AnthropicMessagesWire:2400 str_starts_with('data:') — the sole hand-rolled remnant in candy-code/src at base — now shares the one SseData::value reader, at tip only SseData.php's own prefix check remains; CRITICAL-1 frame bounds byte-intact; memo-VO rider = honest-zero erratum per r1 Charge-2 PASS (builder RIGHT: git grep AgentCacheVo at base zero hits — no memo-VO WIP ever existed on disk; owner-ask reported unfunded-by-disk, nothing keep-adopted); gates: SseDataNoSpace|SseDecodeFrameBound EXACT 12T/1083A rc0 + Providers window EXACT 1664T/6367A/1S rc0; r1 REVIEW-e4afd5d9 APPROVE 0 0 0 1; NIT (report-only): OpenAiResponsesWire.php:1070 stale sugar-mcp-client provenance comment — fold-fix in a later docs-touching leg |
| ASYNC-FW (new, from D25) | file-watch primitive in sugar-async (stat or inotify with backoff) | lib:sugar-async | P3-10 (same lane) | M | DONE |
| P3-11 | sugar-charts absorbs the dashboard chart family, `BrailleGrid`, the Sparkline family | lib:sugar-charts | none (C2 done) | L | LANDED 2026-12-09 3194a3533f224dc0aa6259aa96e71af705a3dc08 |
| P3-11c-dash | dashboard delegates charts | lib:sugar-dashboard | P3-11, C1 | S | 🟡 OPEN-PARTIAL 2026-12-12 (chain-55) — dash2 3 plain picks landed 9ef6c067e6+020cc067bc+4044dd2bef onto bcd323af18 (r1 REVIEW-b7d373dd APPROVE 0 0 0 2): charts final-ten get* forwarders retired; all 64 dash src/Plot classes converted IN PLACE to pure class_alias shims (leaf==target 64/64 census, Foundation SRC ZERO-DIFF, fusion shims deliberately excluded citing GAP-2 owner ruling 56775333c4 — 13-name roster stays FoundationIdentityFusionTest-owned); regen pure (-1984 mirror lines, zero added); composer untouched (517360de6e superseded honored); 5 halt lines: rows 1-2 copyGrids-through-alias structural cure + resetPreviousFrame deletion CLOSED-at-9c040e4576+fddde92d1d (60B, BC-disclosed); row 3 SizedItemContractTest population floor CLOSED-at-a7fb9a7c3d (60B, floor re-pin 180->157 owner-ruled); rows 4-5 CLOSED-at-c086671db5+9e89bb974f 2026-12-10 (chain-60C batch-1c DASH-C, r1 APPROVE 0-0-1-1: README rows re-homed + shim-table; ds 'Plot' leg GREEN (60B-cited dash-full red gone, 2F→1F); meter.gif demo cell restored in-step by rider 9e89bb974f; remaining leg = census floor 329<350 README-invariant src-scan — QUOTED never cured, guard's hard-coded 350 floor = OWNER ruling item; sugar-colorprofile require-without-import probe row likewise DOC-J) halt-4 RESOLVED+CLOSED 2026-12-10 (chain-60K weld; owner ruling (a) re-materialize FUNDED+LANDED at this weld; r1 APPROVE 0-0-1-1): P4-era fusion reversal (DASH-REMAT): 27 real src types re-materialized under sugar-dashboard/src/Plot (census 329->356 >= 350 floor, guard untouched); Foundation/enums/traits + 8 externally-consumed names stay aliases by BC ruling; tests/RematerializationTest.php pins identity+behavior; weld-gate truth: dash suite RC=0 6411T/25388A/0F/5D EXACT, ReadmeNamespaceRoster targeted OK 29T/32A guard byte-untouched. |
| P3-11c-sql / -top / -codetime | MetricsColumn, candy-top Ipmi/Cpu charts, and codetime sparkline onto sugar-charts (3 steps) | one app lane each | P3-11, plus each app's earlier step | S each | 🟢 CLOSED 2026-12-12 (chain-56, all three legs) — sql leg landed chain-55 (2 plain picks 1c4b77ee66+5943628aac onto chain-55 stack; r1 REVIEW-ff596eea APPROVE 0 0 0 2: MetricsColumn + StatusGraphCell imports swapped onto canonical SugarCraft\Charts\Plot\Chart\{Gauge,AreaChart} — real canonical homes, not dash aliases; + ServerStatusChartsCanonicalTest fail-closed census guard; sql suite EXACT 2398/50263/3S rc0, 3S honest floor UNMOVED); -codetime CLOSED-BY-COVERAGE (P3-11c-codetime honest-zero — Renderer.php Sparkline import already canonical since 51d16988f0, gates green on master); -top leg landed chain-56 (3 plain picks af2f903c89->700f2d37a5 + 0fd66c44cc->e486c897b8 + 615214c2bb->9d76fc9ccf; r1 REVIEW-615214c2 APPROVE 0 0 0 1: all 17 candy-dashboard Plot copy imports across candy-top moved to canonical sugar-charts (census guard PlotImportCensusTest fail-closed BOTH directions + 4-file dated FoundationAliasRoster = P3-12 alias window); Ipmi PowerHistory rebuilt on canonical DualSampleGraph engine, 4 IpmiView call-site signatures preserved, PowerHistoryChartTest 174L new + 5 goldens colour-only geometry-intact; api-fragment + site regen c3 pure 2 files +4/-4; top suite rc0 2512T/1S EXACT vs claimed (+12T exact decomposition, A rides host-live envelope 145092-145108); NIT-1 'arc gauge counterpart' wording erratum = DOC-J rider, zero repo churn); sql-r1 guidance 'row never fully CLOSED until -top lands' — NOW SATISFIED | DOC-J 2026-12-12 dated notes: (codetime) Sparkline import canonical since a6156fdbbd (candy-codetime rename from sugar-tick; verified ancestor) — the 51d16988f0 cite in this row fails cat-file at the DOC-J anchor, do not cite; ▓ overlay = CT-S31 d3991fe7cf deliberate app view-composition, not chart code (P3-11c-codetime REPORT §2); (top NIT-1) c2 body phrase 'no arc gauge counterpart' false-as-written — GaugeChart/GaugeCircle ARE arc-based; accurate claim: no canonical braille semicircular counterpart carrying the window/average/fill layer semantics; immutable commit body unamended per carrier law (REVIEW-615214c2.md:24); (sql NIT-1) guard zero-Dashboard\Plot leg is SEAT_FILES-scoped, widen only at a future fusion seat clearing out-of-seat imports (REVIEW-ff596eea.md:20); (sql NIT-2) REPORT 'dead objects' wording corrected — f13967a240 never existed as a git object (phantom-class token; sole plan-adjacent occurrence is landed ledger row 78, left intact per never-rewrite law), 2632eda239 is the real superseded intermediate; dated addendum appended to P3-11c-sql REPORT (REVIEW-ff596eea.md:21) |
| P3-12 | sugar-dashboard retire and delegate (tables, markdown, diff, log, toast, modal, tree, palette, charts); façades kept; `JustifyContent` tests move | lib:sugar-dashboard | C1, P3-11c-dash, P3-4, P2-7a | L | LEG2b-DATED-PARTIAL 2026-12-11 (chain-51) — six LEG2b picks landed: palette FUSED (chain-48) + toast CLOSED-BY-DELEGATION + JustifyContent CLOSED-IN-PLACE + withElapsed/resetPreviousFrame/copyGrids/gridFullCopies retired with the 4 non-get holdover roster pins; tables/diff/markdown/modal/tree KEPT-REAL — markdown CLOSED-BY-CONSUMER struck FALSE-TO-DISK per REVIEW-c05a81d5 MAJOR-1 (the re-cut adopted the old reviewer's wrong verified-claim; salvage-adoption hazard), DOC-J must not propagate the false attribution; row stays OPEN for deeper retirement legs DASH-REMAT LOOP CLOSED 2026-12-10 (chain-60K rider; owner Batch-C ruling 5): deeper-retirement reconsideration UNBLOCKED now the DASH-REMAT loop has closed at this weld — funding ask parked for Batch-E; row remains OPEN pending Batch-E disposition. |
| P3-13a | sugar-fuzzy SmithWaterman buffers and traceback | lib:sugar-fuzzy | none | M | Status: DONE on master at 634df8fdf2d52d22ca5ba2c8599a74b06744007d (landed 2026-12-09 by P3-13a lander) |
| P3-13b | sugar-gallery `PagedPosterGrid`, `SparseWindow`, injected cache, alias families | lib:sugar-gallery | none | M | DONE *(SHAs added dated 2026-12-11 DOCS-1: chain-40 handoff 88496aeb84 "P3-13b: land sugar-gallery typed surfaces (chain-40 handoff)"; content picks 0099b495b1/177ae97e8b/864f6e244d/3ffc0cb4ca — all five chain-78 ancestors)* |

### 1e. New libraries and their docs (D9)

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| NL-wsrpc | JSON-RPC over WebSocket client in `sugar-ws-rpc/src` | lib:sugar-ws-rpc. If it adds a third-party dependency, the root `composer.json` and `composer.lock` change: merge lane. | none (P1-5 done) | L | LANDED 2026-12-09 ac66bc33c03fdc5495df4929efbce9f994e9f72b |
| NL-codec | flat YAML codec (best of candy-kv `YamlDialect.php` and candy-ssh-launcher `Config.php:289-560`) | lib:sugar-codec | none | M | LANDED 2026-12-11 chain-43 tip bf4d4b14ed |
| NL-jwt | RS256 verify and JWKS (from candy-msteams `Jwt.php` and `Jwk.php`, and `scripts/channel-bridge/src/Teams/JwtValidator.php`) | lib:sugar-jwt | none | M | OPEN |
| NL-clipboard | clipboard and OSC 52. Decide the relation to `sugar-core/src/Util/Clipboard/Clipboard.php` and `candy-git-server/src/Clipboard/Osc52.php` in the brief. | lib:sugar-clipboard | none | S | LANDED 2026-12-10 c7d31b084fbcb2943debbb013baaa54f46d99eaa |
| DOC-LATE-wsrpc / -codec / -jwt / -clipboard | doc plan item 2: depth pass to the section 5.3 bar (4 steps) | `docs/_data/<slug>.{json,body.html}`, regenerated `docs/lib/<slug>.html`, `docs/js/search-index.json` | the matching NL step | S each | LANDED (three of four) dated 2026-12-13 (PLAN-AUDIT-1213 G7-F3 — cell stale-OPEN vs landed disk): wsrpc DONE (carrier 4533940b3f 'docs, quickstart example, learnings'; _data set + generated page + icon + tile + search-index + codecov flag/component + PROJECT_NAMES all live), codec DONE (carrier bf4d4b14ed, chain-43 row; api.html present), clipboard DONE (carrier c7d31b084f — 'document the OSC 52 library; enable API reference and site pages'; 6,706-byte body embedded verbatim); jwt PARTIAL/honest-OPEN — skeleton doc set present and truthful, depth pass blocked on the unlanded NL-jwt prerequisite (all cited carriers verified ancestors of a0dfdbd69e) |

### 1f. Phase 4 apps and bundles

| ID | Scope | Lanes | Prereqs (still open) | Size | Status |
|---|---|---|---|---|---|
| P4-1 | candy-scriptui on forms multi-select, sugar-cli, Help, PharVersion | app:candy-scriptui | P2-6, P1-7c-scriptui, P3-8 | M | OPEN |
| P4-2 | candy-mail send off the loop via ChildRun (D11 A), argv to sugar-cli, `ComposeModel::with` | app:candy-mail | none | M | DONE 2026-12-10 (argv-to-sugar-cli leg kept as documented seam: sugar-cli UsageError cannot express the localized hint, repeatable-list, dash-tail or CM-15 parse-time validation through consumption-only use; future sugar-cli feature candidate; reviewer MINOR-1) |
| P4-3a | tetris keymap file, packed board, help from bindings | app:candy-tetris | P3-8c-tetris | S | DONE 2026-12-10 (keymap+help-from-bindings legs landed 10428ba10-era, chain-20 rebase of TET-LOCALES wave; packed-board residual landed P4-3a-res chain-35 picks 5d5abb3080/82be81dc8d, r1 APPROVE 0C/0M) |
| P4-3b | minesweeper keymap, `CustomForm` onto forms, wrap | app:candy-minesweeper | P2-6, P3-8c-minesweeper | M | LANDED (all three legs) 2026-12-10 chain-60F weld of tmp/P4-3b C1-C3 (picks 34af289b35→55d0819676→089fa5427e as master 2fa996dc2a→2af53637fc→5d9e68c9bb): wrap folded onto Width::wrapWords (5 sites, goldens zero-move); Keymap table + keys.json overrides via core KeyBindings doors (config.problem mint WITHDRAWN in-lane — core keys.* owns refusal vocabulary); CustomForm digit fields backed by sugar-forms Pattern (NumberField rejected; deeper Forms\Model migration = follow-up seam row). Supersedes 60C CLOSED-BY-EXISTING partial wording (2575bc6522 remains the n/c picker's provenance, never the override-table leg); e64ba0b5b PHANTOM disclosure stands; autoWireMode owner-question row UNCHANGED — still open *(flipped dated 2026-12-11 DOCS-1 per owner BOARD-2 ruling (a) close-as-covered: the autoWireMode question is CLOSED-BY — the owner closed it as covered; no code work owed; row retired from the open-ask list)* |
| P4-3c | flappy keymap, wrap | app:candy-flappy | P3-8c-flappy | S | DONE 2026-12-10 (P4-3c LANDED chain-36 2026-12-10 — r1 APPROVE 0C/0M/1m/2n; chain-36 picks 2f4ad7badc/51f4a206cb/667f547161; flappy keymap table with user overrides, notices fold through Width::wrapWords) |
| P4-3d | gifview argv, watch interval on ASYNC-FW | app:candy-gifview | P3-2c-gifview, P3-8c-gifview, ASYNC-FW | S | DONE 2026-12-10 (chain-33 picks 806cbb49d7/2073186ac5/bfc2e68c83/8d86a931c8; r1 APPROVE 0C/0M/2m/2n) |
| P4-3e | candy-image argv, viewport, decode off the loop | app:candy-image | P3-8c-image | S | DONE 2026-12-10 (P4-3e LANDED chain-36 2026-12-10 — r1 APPROVE 0C/0M/0m/1n; chain-36 picks 115ae5a3c4/e482d093d9/68a08bd3cd/63a70df598; argv, viewport, decode off the loop) |
| P4-3f | candy-starter async and subscription example | app:candy-starter | none | S | DONE 2026-12-10 |
| P4-4 | candy-top remainder: off-loop collectors, P1-16 diff hook, unwired options (D6), PlaceholderPanel, tables, KeyBindings HelpMenu, ClickCapture, sysctl and cpuinfo caching. **The Windows CI job edits `ci.yml`** (merge lane). The D13 wording conflicts (section 6 recommends B, the P4-4 text says "finish"); SETTLED: option A, finish (owner 2026-12-08). | app:candy-top | P3-8c-top, P3-11c-top, P2-7a | L | OPEN — narrowed 2026-12-13 (PLAN-AUDIT-1213 G9-F2, UNDER-claim flip): legs PROVED LIVE at chain-91 — PlaceholderPanel wired into production panel construction (`candy-top/src/Panel/Panels.php:101-104`, cpu/mem/net/proc each `PlaceholderPanel::new(...)` fake-vs-CollectorSource arm), ClickCapture live in the App dispatch loop (`candy-top/src/App.php:1460` owner-gets-it-alone routing; implemented CtrPanel.php:69/GpuPanel.php:66/MemPanel.php:43), sysctl boot-time leg bounded (App.php:515-540 `queryBootTime()` constant argv through LiveProbe, 2 s read deadline + SIGKILL overrun, reaped inside run(); `Collect/ContainerEngine.php:43` FreeBSD host-facts), Windows CI legs shipped (ci.yml windows_matrix + :785 names candy-top). GENUINELY OPEN remainder: the P1-16 diff hook (zero candy-top hits at the anchor) + the D6-options / tables / KeyBindings-HelpMenu items (never individually adjudicated) |
| P4-5 | candy-sql `QueryResult`, async DML count, tx pinning (D26), ResultTable on sugar-table, focus, reports and export | app:candy-sql | P1-7c-sql, P3-11c-sql, P2-7a, P2-9 | L | CLOSED-at-dc6d240257+00423acfc2 2026-12-10 (chain-60C batch-1c: QueryResult VO + async DML count shipped, r1 APPROVE 0-0-0-0, gate 2411T/50424A rc0/3S EXACT; tx pinning (D26) FULFILLED-at-49ca0d6869 2026-12-11 (chain-60L: async :tx connection pinning landed via review-closed pick of 623aa6ac3d — bound params refused mid-pin, option-A interpretation; r1 APPROVE 0-0-0-1, gate 2425T/50528A/3S rc0 EXACT) / ResultTable/focus/reports/export legs = separate board rows, owner-fund); ResultTable-on-sugar-table FULFILLED-at-7623c88316 2026-12-10 (chain-60Q: grid adopted as SOLE product via sugar-table Table buildGrid per P4-8 YAML-sole precedent — separator row + 3-cell gutters + per-cell \e[0;7m cursor + library-composed single style runs, re-goldened red-then-green with style-fidelity vacuity pin; renderPlain export byte-unchanged; r1 APPROVE 0-0-0-1, gate 2412T/50431A/3S rc0 at tip e717ebc01f, merge probe at 90c0591793 + patch 2426T/50535A/3S EXACT) / reports leg CLOSED-COVERED (cite: ReportResult.php:15, ReportRunner.php:59/:117, ReportsPage.php:618, CsvExporter.php:150/:174/:202, SqlExporter.php:60/:73/:115; CITE-ERRATUM dated 2026-12-10: builder prose claimed safeLimit/export.page_size-1000 — false-to-disk, real = const EXPORT_PAGE_SIZE=500 SqlExporter.php:26, code unaffected per r1-MINOR-1) / export GUARD landed-at-98c9b4c5d86b chain-60S 2026-12-10 (doExport top-guard, status.export_nothing x16, race pin ExportNeedsLiveResultTest) |
| P4-6a | candy-git ChildRun refresh, UndoStack, FocusRing, sugar-diff, mouse (D23), refresh on ASYNC-FW | app:candy-git | P3-4c-git, P2-9, ASYNC-FW | L | LEG2-CONT2-LANDED 2026-12-11 chain-48 (L3 per-pane async ChildRun refresh: Process::launchRead, Git::*Promise, App::refreshAsync generation-guarded, UndoStack::seeded + HistoryManager engine; reviewer-truth gate 833T/28036A/0F/0E/3S at 749c8f96ca, reviewer CONT2-r1 APPROVE 0-0-0-3); row OPEN — L5+L6 LANDED 2026-12-11 chain-52 (first-5 landed at chain-49; row history label said chain-48): PaneRing FocusRing + mouse D23 click-to-select; reviewer CONT2-r2 APPROVE 0-0-0-0, weld-truth gate 852T/28180A/3S at 177cfc3143c47285397634ac75da68d793b26ce2; L7 CONFIRMED closed-by/dormant per lane REPORT proofs — Confirm CLOSED-BY DISC-GIT-1 App.php:22/:128, widgets Window NOT-APPLICABLE, sugar-diff CLOSED-BY chain-42 d664db3e9c; D25 file-watch SEAM-ONLY row — PollingWatcher landed=ASYNC-FW, consumption future); remaining seat none — close at owner discretion. CLOSED-AS-COVERED 2026-12-10 (chain-60K rider; owner Batch-C ruling 1): P4-6a row closed as covered — D25 PollingWatcher consumption funded LIVE as P4-9d (MDWATCH lane in flight). |
| P4-6b | candy-git-server transports (D15 flipped to finish), config keys, WorkerFork, auth ledger per-peer files (D20 ledger half) | app:candy-git-server | P3-6c-gitserver | L | CLOSED 2026-12-10 chain-60H weld: S1 serve --ssh ForceCommand dispatcher LANDED (pick 8fe18143df as master da8a80ff51) + docs cure LANDED (pick ba4a020b39 as master c1747abd80, patch-id SAME; README SSH flips + CALIBER + body.html + gen-docs regen, r2 MAJOR-1 cured); :147 32->31 forward-pin rode the S1 pick, ChildLifetimesToolTest green-at-31 on master; prior chain-60F: S2 config keys LANDED (pick 43cff0f693 as master 44730419fc) + S4 per-peer auth ledger LANDED (pick fd38c1be6a as master 408eaec5e2, D20 ledger half); WorkerFork leg CLOSED-BY-EXISTING at ancestor 2b5324c51a; embedded sugar-ssh-server consolidation NOT taken (TUI program unbuilt, seam reported, no dep bump) |
| P4-7 | candy-files copy off the loop, pane relist, UndoStack, FilePicker convergence (D27), subscriptions on ASYNC-FW | app:candy-files | ASYNC-FW, P2-6 | L | CLOSED-PARTIAL 2026-12-11 (P4-7-RESIDUAL f298e84460 -> weld chain-71: copy-off-loop CF-44 + UndoStack + pane relist verified-landed; ASYNC-FW leg LANDED as opt-in --watch that reloads the OPEN CF-03 VIEWER FILE when it moves (default OFF, fixed-key refresh byte-identical); D27 FilePicker convergence remains separately tracked at :898). D27 CLOSED 2026-12-11 (D27-BUILD tmp/D27-BUILD bbb163bad4, picked chain-72): definition FOUND untracked reviews/UPSTREAM-PLAN.md:1269 ratified :1337 option-A + recursive-total-on-demand — landed exactly: Ctrl+D reports recursive total of selected directory (DIR token stays, listing unchanged), Tab inside Ctrl+O Open prompt opens embedded sugar-forms FilePicker (browse-half converged, zero candy-files browse math); RESIDUAL honestly declared: :898 full dual-pane-tree replacement on FilePicker = SEPARATE funded scope (owner define-or-defer row) |
| P4-8 | candy-kv argv, YAML onto sugar-codec, encryption via `Util/SecretStore`, stdin | app:candy-kv | NL-codec | M | CLOSED-at-263566516a (60B; argv CLOSED-BY mail-precedent; YAML sole product; encryption arm CLOSED-at-3a01c70935 2026-12-11 (chain-60L: KVENC1 ValueCipher envelope over SecretStore keys, off-default; loud encrypt verb with --dry-run/--yes; PersistingWriterCensusTest guards writers through the codec seam; i18n x16; r1 APPROVE 0-0-0-3, gate 701T/5450A rc0 EXACT); stdin arm stays OPEN residual) |
| P4-9a | candy-vcr GIF, directives, tile cache | app:candy-vcr | P3-2c-vcr | M | LANDED 2026-12-11 chain-44 tip=7295517dd385a3d6760b6adb2c3e94ffc6a2e05b |
| P4-9b | candy-codeshot PNG parity, argv | app:candy-codeshot | P3-1c-codeshot | M | LANDED 2026-12-13 dated record (PLAN-AUDIT-1213 G8-F5, inverse doc-truth: cell stayed OPEN while disk proved shipped; no P4-9b ledger row — landing rides cs-* subjects, misattribution class): PNG-parity + input-safety + truth-sweep surfaces carried by 7668740ab1 (cs-15: full seven-cause exit-2 heredoc restored in all 15 non-en locales + LangParityTest content-completeness guard, +16T/+271A), 6b08aec743 (cs-32: --highlight token validation + digit caps), 901d825748 (cs-08: input+geometry ceilings on the SVG path), 211e628e4b (cs-33: README truth sweep certifying absent PNG setters, bad-font exit 2, lone-dash stdin alias; OptionsRosterTest caught a ghost flag during it) — all four verified ancestors of a0dfdbd69e. argv-to-sugar-cli leg remains a DOCUMENTED SEAM (sugar-cli UsageError cannot express localized hint/repeatable list/dash-tail/CM-15 validation; mail-precedent DECLINED — honest deferral, not a false landing) |
| P4-9c | candy-codetime stall fix, milestones, argv | app:candy-codetime | P3-9c-codetime, P3-11c-codetime | M | 🟢 CLOSED-BY-COVERAGE 2026-12-10 (honest-zero, P4-9c REPORT) — stall-fix seat covered: CT-S63 f1b8f334fa bounded Store::append door (5s polled LOCK_EX\|LOCK_NB, APPEND_LOCK_TIMEOUT_MS=5000) + CT-S57 068f119bac throw-arm pins + CT-S58 488cb0a454 sleep-ordered fork race + CT-S36 DrainPipes trait; milestones = Step 10.19 SHIPPED (VO src/Milestone.php, CT-S08 017155e456 sqlite-create notice x16, N-11 189cfd622b read-path time clamp, CT-S50 fd814488b9 usage-positional truth x16); argv leg DECLINED per corrected mail-precedent (candy-mail bin still hand-rolls argv at :24; sugar-cli cannot express x16 localized usage) — residual stands; gate codetime 436T/8577A/0F rc0 honest floor |
| P4-9d | candy-mdview search, TOC, watch on ASYNC-FW, keys | app:candy-mdview | ASYNC-FW | M | 🟢 CLOSED-at-60N 2026-12-10 (MDWATCH r2 APPROVE 0 0 0 0) — mdview watch-on-async CLOSED: withPollingWatch consumes sugar-async PollingWatcher MANUAL-MODE (tick per ReloadTickMsg, bounded ladder drives re-arm, [dev,ino,mtime,size] fingerprint), --adaptive-watch CLI arm default-off, fixed pump byte-identical; quit disposes via stop() |
| P4-9e | candy-ansi-inspect bulk print, `C0C1.php` deleted | app:candy-ansi-inspect | none | S | 🟢 CLOSED-at-60O 2026-12-10 (ANSI-BULK r1 APPROVE 0 0 0 1) — SHIPPED (bulk print under ==> path <== headers, fail-closed whole-run gate, --json {file,segments} grouping, --show-offsets per-source restart; C0C1.php deleted, consumers moved to sugar-ansi-parser Codec\ControlNames after 64-byte identity probe; PROTECTION lifted by owner for this build only); gate ansi-inspect 415T/2471A rc0 EXACT (chain-60O: picks d183a50254->738ac583b1, 820db6f775->b878cf55f3, patch-ids SAME) |
| P4-10a | ServeBridge wire constants and URL logic onto sugar-serve-protocol (the 2026-11-19 survey says partly done) | bundles | VERIFY-PACK | S | LANDED *(constants/URL leg; dated 2026-12-11 DOCS-1 re-derivation at chain-78: sugar-serve-protocol/src/Protocol.php carries the 5 public wire constants; src/Url/WebsocketUrl.php exists; candy-code/src/Cli/Attach.php consumes WebsocketUrl; candy-code/tests/Protocol/ConstantsPinTest.php pins the constants — VERIFY-PACK leg for this row settled)* |
| P4-10c | bundle `Support/*` dedupe into sugar-plugins | bundles, lib:sugar-plugins | P4-10a | M | 🟢 CLOSED-at-60X 2026-12-10, DATED-UPDATE 9-of-9 2026-12-11 [SM-UNIFY]: 9/9 discord/msteams Support pairs deduped into sugar-plugins machinery with bundle-side alias/door delegations (C1 Log/Keys/QueueGate/TextSafety, C4 EndpointResolver/MessageChunker, C7 ChannelsStore/PairingEngine); SessionMap unified into sugar-plugins SqliteSessionStore [SM-UNIFY] 2026-12-11 (former KEPT-bundle-side owner-migration Batch-H ask RESOLVED: SCHEMA_VERSION 1->2 handled by additive presence-keyed migration in the shared ledger, both bundles now delegate); 26 mirror-test files trim owed to closeout; int-key livePending + CommonMark-fence cures disclosed-in-body; EACCES ancestor asymmetry kept byte-identical behind engine flag. |
| P4-10d | ServeBridge onto sugar-ws-rpc; JWT and JWK onto sugar-jwt | bundles, `scripts/channel-bridge` | NL-wsrpc, NL-jwt, P4-10c | M | OPEN |
| P4-10e | delete `scripts/channel-bridge/` | bundles, possibly `.github/workflows/*` | P4-10d | S | OPEN |
| P4-11 | candy-ssh-launcher picker on quickpick (D12), YAML onto sugar-codec, argv, Tty | app:candy-ssh-launcher | P2-10, NL-codec | M | CLOSED-at-60R 2026-12-10 (SSHLPICKER r1 APPROVE 0 0 0 1) — P4-11 board legs, owner Batch-D funded both: PICKER-D12 (selection surface now runs the sugar-quickpick QuickPick model — filter/rank/cursor/selection on one immutable model, host keeps pinned byte chrome + decoder/signals, QuickPick::view() deliberately unused per the declined renderer rewrite; MAX_FILTER_LENGTH 256 now bounds filter — README dated) + ARGV (duplicate value flags --config/--ssh and glued =value on valueless --list/--from-ssh-config exit 2 naming flag/token; help/version win-before-fail in every glued form; keys cli.duplicate_arg/cli.unexpected_value x16 w/ ar isolates); Chain-60J base 2c60f000c0 → picks argv 2f04d310c0, picker a4d3a945b1 (patch-ids SAME); Lib 533/3504/1S → 538/3591/1S (+5T/+87A; picker zero-delta — PickerChromeTest unedited+green BC proof); trio/tsv ZERO launcher-side duty. Prior partial stands: CLOSED-at-6657cdaa69+af3d6cbf42 2026-12-10 (chain-60C batch-1c: YAML onto sugar-codec BlockListYaml + Tty leg, r1 APPROVE 0-0-0-1, gate 533T/3505A rc0/1S after refresh-deps stale-vendor cure; tsv MINT rider c86fbc2f4c, ci TSV-PIN files=2162→2163 drift QUOTED-tolerated); Review SSHLPICKER-r1 APPROVE 0-0-0-1 |

candy-code remainders of P4-12 (CC-1 and its closure are landed). Lane notes are in section 2.

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| CC2-PANES | `Tui/SplitLayout.php`, `Tui/PaneDragController.php` (stack-divider no-op), `Tui/Components/{PaneFrame,AgentSplitColumn}.php` onto sugar-panels; `Tui/MultiplexerSplitPane.php` real tmux and iTerm2 splits (D17 finish) | cc-2l | none | L | OPEN |
| CC2-KEYS | `Chat/Handlers/HandlesKeys.php` (54 comparisons) onto KeyBindings; `Commands/KeyBindingRegistry.php` generated; `docs/KEYBINDINGS.md` (KeyBindingDriftTest) | cc-2h | P1-7c-cc1 | L | LANDED 2026-12-10 e8725513fc19370d5701c6baedd91f1bb5d7e198 |
| CC2-POINTER | `Chat/Handlers/HandlesPointer.php` and `Tui/TextSelection.php` onto sugar-mouse typed ids and `SelectionRange` | cc-2h | CC2-KEYS | M | LANDED 2026-12-10 a73cb0f7e2 (chain-21) |
| CC2-CHAT | Chat collapse via Disclosure and folds (`Chat.php:8338-8345`, `:8585`, `Renderer.php:5157, 6089-6120`); legacy `cycleSessionTab` deleted; `renderKeyHelp` onto Help; menu tree memo (rank 45); named vim registers and `V` alias (D6) | cc-2h | CC2-POINTER | M | DONE *(seat-cite erratum dated 2026-12-13 PLAN-AUDIT-1213 G11-F3: the in-scope cites `Chat.php:8338-8345`/`:8585`/`Renderer.php:5157, 6089-6120` are stale-by-drift at chain-91 — those lines now hold unrelated code; live seats verified at the anchor: shared fold law `Chat.php:8177 expandedByDefault()` delegating to `Renderer::outputExpandedByDefault($id)` (behavioral + structural pins RecallNoticeRowTest:218/:221/:242), `renderKeyHelp` at `candy-code/src/Renderer.php:8180` registry-derived from `KeyBindingRegistry::live()`, menu-tree memo `Tui/Menu/ShellMenu.php` MEMO_MAX=16 :168-270; cycleSessionTab deletion proven (zero defs); substance landed — citation refresh only, history not rewritten)* |
| CC2-FORMS | `Tui/MediaForm/*`, `Tui/Settings/SettingsEditor.php`, `Tui/FirstRunWizard/*` onto sugar-forms; `Tui/ComposerVim.php` onto TextArea and VimMotions | cc-2l | P2-6, CC4-VALID | L | CLOSED-BY-EXISTING at 49b00b1b42 2026-12-10 (chain-60G; CC2-FORMS lane delta zero — every named surface already rides master; do not reopen. NIT: row word `VimMotions` matches no lib symbol — the Vim layer lives at sugar-forms/src/Vim/) |
| CC2-PICKERS | `Tui/SessionPicker.php`, `Tui/HistorySearch.php`, `Tui/MessagePicker/*` onto sugar-quickpick (D29). DirectoryPicker keeps its tree. | cc-2l | P2-10, CC2-FORMS | M | CLOSED 2026-12-10 chain-60I weld (5 picks 052a4fb93e→fee34a606a require bump, 3b05b27d86→b1b218c7fd parity pins, 6e0e40f184→90ead26773 HistorySearch, d835d2f3cd→7e0c58ea34 MessagePicker, 343268e182→9202d9615b arch-roster cure; patch-id SAME 5/5; durations MINT 381bd7fc31). SessionPicker: KEEP by carve-out per the DirectoryPicker precedent named in this row's own sentence — 1559-LOC tree + byte-frozen goldens + zones/fetch/rename/delete shape; adjudicated ALLOWED-per-disclosure by REVIEW CC2-PICKERS APPROVE 0 0 0 2. Pair bump +13T/+28A BANKED for the FINAL drift pass: ReadmeSuiteFigureDriftTest was already red at pre-weld 3fcb7bd505 (pinned 33,923 vs live enumeration 33,927 — +4 cross-chain staleness), the lane delta reproduces exactly (live 33,927→33,940), pair HALTED per ceiling-silence. |
| CC2-MOUSE | mouse for the modal components (D23): DirectoryPicker, MessagePicker, HistorySearch, TrustDialog, FirstRunWizard, DiffReview, VideoPlayer | cc-2h (and the leaf files above) | P3-4c-cc2, CC2-PICKERS | M | CC2-MOUSE LANDED 2026-12-10 chain-60T (picks from tmp/CC2-MOUSE2 2dfc7360b8, base 102ecea442): 5 surfaces WIRED — DirectoryPicker+HistorySearch Chat-side pattern A, MessagePicker+DiffReview+VideoPlayer shell pattern B (validated-own-zones-only capture, foreign-swallow pins + negative control); wheels: dir/diff CLOSED-BY, hist+msg NEW KeyMsg parity, video inert-by-design (W5.4), click types player own 0-9 digit (sugar-video :1143-1152 parity-by-construction); 2 surfaces DECLINED-WITH-CITES — TrustDialog (y/n/a/Esc cursor-only, click could only mean GRANT: trust-gate hazard per family C-1 law; no cursor key exists), FirstRunWizard (sugar-forms RadioPills spans = lib domain per :201 honest-zero precedent 49b00b1b42). 86 pins, 16/16 mutations, lang-zero across +2993. Review CC2-MOUSE2-r1 APPROVE 0 0 0 1. |
| CC3-REST | `Providers/ToolCallParser/EnvelopeHoldBack.php` (D6), image-gen families, embeddings capability, Vertex PaLM check, LiteLLM index (rank 11), `ProviderFactory` on `Config\Interpolate`, ModelMetadata cache | cc-3 | none | M | LANDED 2026-12-11 chain-47 (S6 ProviderFactory env pass migrated onto Config\Interpolate + 2 pins; S3 embeddings-contract docblocks; docs regen) — S1/S2/S4/S5/S7 seats COVERED-BY-PRIOR per REVIEW-3849fd13 row-fidelity (S2 image-gen clients + S4 PaLM live-serving-status remain owner seams; rank-50 holdback report-only); row scope closed except owner-seam tails |
| CC4-VALID | `Config/Settings/Validator/*` (12 classes) onto the sugar-forms validators | cc-4 (Config) | P2-6 | M | LANDED (chain label corrected dated 2026-12-13 PLAN-AUDIT-1213 G11-F2 — the cell said chain-50; the ledger row CC4-VALID-v2 books the landing at chain-54, master fdffd110d6, verified ancestor of a0dfdbd69e, patch-id SAME x5; the cited tmp/CC4-VALID-v2f @58e05170c2 is the lane tip — real object, not an ancestor, expected): 4 settings validators delegate their string-shape probes onto the sugar-forms validator layer — AbsolutePathValidator + ExecutableValidator (shape leg only; FS legs in-seat) + KeyBindingsValidator onto Pattern, GlobListValidator onto Required — with two-sided structural+behavioral pins (FormsValidatorDelegationTest, 26T/50A provider-expanded runs over 14 declared methods; consistent per G11); ValidationResult/ValidatorState era docs current; r1 MAJOR-1 cured in f1 commit; off-contract x7 seam STANDS for the P2-6 ruling (Enum/Range/SpendCap/ThemeName/SandboxScope/Url/ThresholdOrder). |
| CC4-REST | lexers collapsed (`Permissions/ShellWords`, `ShellCompound`, `PermissionGate`; check what CC4-3 `0a0901cd7f` already did); `Cli/LaunchContext.php:2309` `CANDY_CODE_MODEL` typed read; `Hooks/BuiltIn/AutoTestHook.php` async heartbeat (rank 42); `Attachments/MentionIndex.php` prewarm (rank 43); `@` popup on WorkspaceWalk | cc-4, plus one cc-5 line | none | M | LANDED 2026-12-11 chain-53 (S4 MentionIndex prewarm at turn end + S5 @ popup on WorkspaceWalk + f1 fs.search showHidden decoupling + generators-only docs regen) — S1/S2/S3 (lexers Permissions/ShellWords/ShellCompound/PermissionGate, LaunchContext.php:2309 CANDY_CODE_MODEL typed read, AutoTestHook async heartbeat) UNSTARTED *(seat erratum + heartbeat disambiguation dated 2026-12-13 PLAN-AUDIT-1213 G11-F3/F7: the bare `getenv('CANDY_CODE_MODEL')` now sits at `Cli/LaunchContext.php:2055` at chain-91 — :2309 is stale-by-drift, typed read still unlanded; AutoTestHook.php:52/:118 carry PRE-EXISTING sync heartbeat plumbing (introduced e6567b98c0, untouched by the four chain-53 picks) which must NOT be misread as the rank-42 async heartbeat — that leg is genuinely unstarted)* |
| CC5-WSRPC | `Host/RemoteSessionHost.php:198-270` onto sugar-ws-rpc; `docs/SERVER.md` | cc-5 (Host) | NL-wsrpc, P1-7c-cc1 | M | CLOSED-at-6ebaabce93+d16c537753 2026-12-10 (chain-60E CC5-WSRPC weld: FrameMachine carried into sugar-ws-rpc src/Transport over an already-handshaked react stream, RemoteSessionHost folds onto it, docs/SERVER.md; r1 APPROVE 0-0-0-1, gates wsrpc 286T/68497A rc0 + cc window 3370T/28403A rc0 EXACT on master; NIT-1 folded at weld 23f16170ea docblock onMessage optionality; OWNER-GATE DISCLOSED: ratchet/rfc6455 ^0.4 requires virtual psr/http-factory-implementation with NO provider in the manifest — clean composer resolution FAILS (rc2, reproduced twice); lane gates ran on a healed vendor (builder cp -a + autoload patch, their REPORT 'local-only heals'); CI composer legs for sugar-ws-rpc/candy-code will hit this — manifest repair is an owner ruling, never self-taken here) — ws-rpc provider-gap CLOSED at chain-60J: guzzlehttp/psr7 ^2.0 require lands the psr/http-factory-implementation provider (r1 provides-math verified); clean CI resolution = proving ground |
| CC5-CLIP | `Support/ClipboardImage.php` and the clipboard paths onto sugar-clipboard | cc-5 | NL-clipboard | S | CLOSED-at-60V 2026-12-11 (image-half LANDED: Paste::plan owns the ladder law, ClipboardImage collapsed onto it, argv byte-identity proven, retirement+delegation+matrix pins; text-half already landed Chain::plan copy-only; tmux/Windows absences documented deliberately; gen-api regen weld rider; +3T/+46A cc-window banked) |
| CC5-REST | `Host/Commands/BackgroundCommand.php` and `ShellsCommand.php:236-242` off the loop; SessionHost save debounce (`DebouncedTranscriptWriter` already exists in `Chat.php`, so this is probably done) | cc-5 | VERIFY-PACK | S | VERIFY |

### 1g. phlix lane (EXT-phlix, one lane, strictly serial)

The D1 gate is met: 26 sugar v0.1.0 tags were pushed at `4cabd4070f` and the split-repo sync run 46314977401
succeeded. phlix-console-client pins every sugarcraft package to `dev-master` (297 lock lines). **Each phase that needs a
library that landed after the last sync needs a split-repo sync first** (`sync-sugarcraft.yml`, after master CI is green;
that is an outward-facing action, so follow the owner's rule), and then a scoped `composer update sugarcraft/<libs>` in
phlix.

| ID | Scope (spec `reviews/P4-13-phlix-console-spec.md`, items 1 to 23) | Lib prereqs | Size |
|---|---|---|---|
| P4-13-0 | lock bump to the published libs; run phlix-console-client's own suite; record any red by exact name | none | S-M |
| P4-13-1 | stores onto AsyncCache plus MediaStore byte budget (spec 1; P1-6c-phlix); Config and TokenStore storage (P1-11c-phlix) | none | M |
| P4-13-2 | media: Capabilities and MosaicFactory on `Detect::fromEnv`/`Mosaic::fromEnv` (spec 8; P1-13c-phlix), PosterLoader `sniffMime` (P1-4c-phlix), synopsis via `Renderer::cached` (P1-12c-phlix) | IMG-PORT-g3 | M |
| P4-13-3 | widgets: Viewport (spec 4), PendingAction to Confirm (spec 5, the Disclosure consumer), menus to Menu (spec 6), Toast (spec 10), breadcrumbs (spec 3) | P2-5 | L |
| P4-13-4 | screen router on `RootModelWithScreenStack`; keys on KeyBindings, KeyReference i18n (spec 11, 14) | none | L |
| P4-13-5 | forms `Form::result` (spec 12); QuickPick setters (spec 13; P2-10 deletes them, see risk R6) | P2-6, P2-10 | M |
| P4-13-6 | paged poster grid (spec 2), audio clock and scrub preview (spec 9; P3-3c-phlix), trickplay (spec 7) | P3-13b, P3-3 | L |
| P4-13-7 | mouse (spec 15, D23) | none | M |
| P4-13-8 | SyncPlay, Workerman adapter onto sugar-ws-rpc, downloads (spec 16 to 18) | NL-wsrpc | L |
| P4-13-9 | admin screens (D21), playlists and genre (D6), i18n (spec 19 to 21) | none | L |
| P4-13-10 | final lock bump (spec 23) | all of the above | S |
| P5-1 | phlix Msg/Cmd `request` refactor (D10) | P4-13-10 | L |

### 1h. Owner-answer steps (2026-12-08), doc plan and phase 5

| ID | Scope | Lanes / key files | Prereqs | Size | Status |
|---|---|---|---|---|---|
| D20 | `candy-code/src/Session/EnhancedSessionStore.php`: `PRAGMA journal_mode=WAL` and `synchronous=NORMAL` on open, with a test for each; document the -wal/-shm files and the network-filesystem caveat in the matching `candy-code/docs/*.md` | cc-5 (Session) | none | S | LANDED 2026-12-09 7d830f9150 (chain-22, 5 picks) |
| K-FIX | `candy-code/tests/LSP/LspConnectionForkSafetyTest.php`: replace the wall-clock wait with a deterministic event or loop-tick wait | cc-4 (LSP tests) | none | S | LANDED 2026-12-10 b1e2296b88 (chain-21, 3 picks; verdicts KFIXFF/K-FIX_F_FIX naming live tips) |
| F-FIX | `candy-code/tests/Host/Commands/ShellsCommandTest.php`: relay-attach poll raised to 500 ticks (about 5 s), keep `drainLoop()`. Product `RELAY_ATTACH_BUDGET_MS` stays 2000. | cc-5 (tests) | none | S | LANDED *(dated 2026-12-11 DOCS-1: pick 4d48c5552d is a chain-78 ancestor. Content proof at anchor: candy-code/tests/Host/Commands/ShellsCommandTest.php:52 `private const RELAY_ATTACH_POLL_TICKS = 500` (+ doc 'about 5 s'); product ShellSend.php:106 `public const RELAY_ATTACH_BUDGET_MS = 2_000` untouched as specified)* |
| G | record in `reviews/UPSTREAM-PLAN.md` that the CC5-1 thunk starts one tick later by design. No code. | orchestrator only (plan file) | none | XS | DONE dated 2026-12-13 (PLAN-AUDIT-1213 G13-F7 coverage flip): the record is ON DISK — `reviews/UPSTREAM-PLAN.md` owner-answers line "G one-tick deferral in CC5-1 accepted as intended" (:12-era block) + status line "CC5-1 async-await LANDED 35b7dc6b1b (one-tick thunk deferral, declined for redirect)" — 35b7dc6b1b verified ancestor of a0dfdbd69e; CAVEAT: that file is UNTRACKED orchestrator working-set (zero git permanence — PLAN-AUDIT-1213 G12-F1 class); substance satisfied, durability gap recorded |
| DOC-J | `docs/MATCHUPS.md:218`, `docs/index.html:284`, `PROJECT_NAMES.md:370`, the lede and the "Not ported" row in `docs/_data/sugar-cli.body.html`, then `php tools/gen-docs.php` | **merge lane** (root hot spots) | none | S | OPEN |
| PD-TRACKER-forms / -animation / -vterm | scrub SF-NN, C-SEC-x.y, E-NN, round-NN and TOOL-N from source PHPDoc, per library. A rough grep of `*/src` finds 145 hits in sugar-forms, 50 in sugar-animation and 3 in sugar-vterm (broad pattern, so treat these as upper bounds) *(re-derived dated 2026-12-11 DOCS-1 at chain-78 with the same families: live counts 146 / 50 / 4 — bounds understated; scrub work remains OPEN)*. Then `gen-api-reference.php <slug>`. | the lib lane | that lib's last code step (P2-6, P3-2, P3-1) | S-M each | OPEN |
| PD-TRACKER-cc | the same scrub in candy-code (about 649 rough hits across many files) | **candy-code exclusive** (touches files of every cc lane) | every candy-code step | L | OPEN |
| PD-TRACKER-guard | widen `INTERNAL_REFERENCE` (`tools/gen-api-reference.php:177`) to refuse those families; regenerate every `docs/_data/*.api.html`; `tools/gen-docs.php` | **merge lane, exclusive** (rewrites every fragment) | all PD-TRACKER scrubs | M | OPEN |
| DEPTH-FINAL | PD-fix-depth-table-final: re-score `docs/DEPTH-SCORES.md` | merge lane | DOC-LATE-*, the build-outs | S | OPEN |
| P5-2 | sugar-vterm CSI engine consolidation | lib:sugar-vterm | P3-1, PD-TRACKER-vterm | L | LANDED-BY-DISK dated 2026-12-13 (PLAN-AUDIT-1213 G13-F7): the shared engine RUNS the CSI path at chain-91 — `sugar-vterm/src/Terminal.php:7-8` imports `SugarCraft\AnsiParser\Parser\Parser` + `HandlerAdapter`, docblock :18 names sugar-ansi-parser's Parser, src/Parser/* are handler impls of the AnsiParser interfaces, composer.json:33 requires sugarcraft/sugar-ansi-parser; only 2 rough-pattern residue hits remain (Handler/ScreenHandler.php constant spellings, not a state machine). RECORD GAP: zero ledger carrier rows book the step (G14 probe) — disk-beats-cell applies to the substance; the §1i prereq cell stays unlanded-as-record until a carrier row lands |
| P5-3 | sugar-ssh-server in-process channel handlers (D14), SftpStub, 11 placeholder translations | lib:sugar-ssh-server | A4, P1-7c-ssh, P1-8c-ssh | L | OPEN |
| P5-4 | candy-git interactive rebase execution | app:candy-git | P4-6a | L | OPEN *(annotated 2026-12-13 PLAN-AUDIT-1213 G13-F7: candy-git/src/InteractiveRebase.php EXISTS and is wired (App.php:152,348,561,819,1370,2850) but is, per its own honest docblock (:8,:22), a READ-ONLY preview list — 'action cycling (execution deferred)'; execution, the step's subject, is unshipped; the cell makes no false landed-claim, note added so readers don't mistake the preview for the step)* |
| P5-5 | `Cli/LaunchContext.php` 53 statics injected (D22) | cc-5 and cc-2h (candy-code wide) | every CC2-* and CC5-* step | L | P5-5 endgame in flight — strictly serial L1→L4. L1 (family-A launch-override shelf, 14 props) LANDED-at-60W. L2 (family-B 15 pid-memo props → NEW src/Cli/ServiceMemoShelf.php injected holder; fork-safety per-site audit documented, DelegatesTest 11-B-rows-out + 15-row-holder-arm-in +1433-wiring-census by design) CLOSED-at-60Y 2026-12-11 with r1 APPROVE 0 0 0 2 (two report-only NITs; lane carrier-trailer wording corrected at weld). L3 (family-D trust-policy shelf 14 props + trustDialogAsked E-latch :3000 → NEW src/Cli/TrustPolicyLedger.php injected holder; fork-safety live-probed both directions, E-latch guard→census→ARM→build order byte-preserved) CLOSED-at-62 2026-12-12 with r1 APPROVE 0 0 1 3 (MINOR-1 'Static because' docblock cured as weld rider-B; three report-only NITs; bank +6T/+36A final-pass). L4 CLOSED-at-96c55c65e6 2026-12-11: family-C 9 stores → SkipAnnounceLedger behind one slot; vestigial removal EMPTY-SET verified (all 19 doors >=1 production caller — Bootstrap 25 sites + SkillsHostCommand:598); bin seam FINAL CALL = dated deferral, lazy mint end-state; trio bank rides final drift pass only (L2 +6T/+34A + L3 +6T/+36A pending; L4 +2T/+18A unbanked). bin lazy-mint disclosed (no root install yet).|
| P5-6 | sugar-testing virtual clock, shared dispatch reducer, bounded frame capture | lib:sugar-testing | none (C8 done) | M | 🟢 CLOSED-at-60P 2026-12-10 (TESTING-VC r1 APPROVE 0 0 0 1) — VirtualClock+withVirtualClock armed-tick scheduling, DispatchReducer/DispatchFold canonical fold, withFrameCap keep-newest-N + TestResult::droppedFrames; sugar-testing 431T/1278A/0F/0E/2S; consumer migrations deliberately future rows (chain-60P: picks 2f6e537702→4d1b97e45c, 7ea2e973f4→4184df3211, 794062d03a→46c74936e7, bf9738e30f→738f303a64, patch-ids SAME) |
| P5-7 | sugar-dashboard input model (D6) | lib:sugar-dashboard | P3-12 | L | P5-7 LANDED 2026-12-10 chain-60U (owner ruling :252 'P5-7 sugar-dashboard input-model (D6) = FUND NOW'; picks from tmp/DASH-INPUT 21178df8bf, base c2244c09e3): honest scope — KeyMsg decode + display-canon + KeyMap bridge + intent-only InputModel/InputAction + hint/help/status rendering LANDED; KeyRegistry DORMANT per :105; mouse routed P4-6/P4-12/P4-13 (honest residual); gen-api rider carried at weld. +32T/+96A lib-local (dash 6443T/25484A/5D standing floor). Review DASH-INPUT-r1 NEEDS-FIX 0 1 0 0 (sole MAJOR gen-api = welder rider, cured at weld; no product change). |

### 1i. Phase 6 build-outs (42 steps, all L, lane = lib:<slug>)

Gate: plan section "Phase 6" says the build-out lists are approved by the owner before work starts. The 2026-12-08
direction ("best libraries and apps") may count as that approval. **VERIFY-PACK asks for the record, or the
orchestrator asks once.** Each BO step starts after the last owner step on its lib:

| Prereq | BO steps |
|---|---|
| none left | ansi-parser [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], cellbuffer [**L8: STALE-CLOSED-BY-RECORD 2026-12-13** — see line note], constraints, style, flexbox [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], input [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], markdown, toast [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], treelist [**L8: STALE-CLAIM CORRECTED 2026-12-13 — FLIP WITHHELD, see line note**], mouse, cli, spring (probably a no-op: "none beyond alias removal") [**L8: STALE-CLOSED-BY-RECORD 2026-12-13** — see line note] *(record-flips dated 2026-12-13 PLAN-AUDIT-1213/BO-L8, anchor chain-92 5cc9a2612e, all surfaces disk-verified at anchor; evidence — ansi-parser `src/Codec/ControlNames.php` (added 19edc748cd, 2026-11-17) + `src/Parser/BulkPrintHandler.php` live; flexbox `src/Flex/Justify.php` (added 38c641f328, 2026-11-17) + `Wrap.php` + `Align.php` live with the distribution switches present; input `src/EscapeDecoder.php` + `EscapeDecoderOptions.php` (option type added 00a6c9ccca, 2026-10-16) + `src/Driver/ReactInputDriver.php` live; toast `src/Alert.php` + `AlertTypeRegistry` + `AlertTypeDefinition` + `ToastTickMsg.php` (added f0c0e6a78a, 2026-11-22) live, `compositeInto` present in Toast.php (G14-F4); spring STALE-CLAIM CORRECTED — alias-removal scope already landed on-chain at 1d6d2513e6 (2026-11-16, P0-C3), `class_alias` count is 0 across the lib at anchor ⇒ no-op close; cellbuffer STALE — §6 scope 'none of note beyond performance', zero named surface ⇒ no-op close, optional perf micro-audit logged; treelist — **FLIP WITHHELD**: BO-CENSUS LANDED evidence 'src/Model.php depth/expand/collapse surface' is FALSE-to-disk (zero depth/expand/collapse functions in sugar-treelist/src; `src/Model.php` is the real core list-model class — `final class Model` — merely carrying six @deprecated rename-forwarder setters, not a façade), the UPSTREAM-PLAN :128/:204 named scope ('Build out depth and expansion') — that file is an UNTRACKED orchestrator working-set artifact with zero git permanence (same caveat as the :242 usage, PLAN-AUDIT-1213 G12-F1 class) — is NOT shipped ⇒ bucket stays build work (totals-changing), not a record close; constraints/style/markdown/mouse/cli untouched here — they are NOT BO-L8 buckets and stay open per G14/BO-CENSUS)* |
| after one phase 2-3 step | colorprofile (P1-15-CLOSE) [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], overlay and focus (P2-9) [**L8: overlay CLOSED-BY-RECORD 2026-12-13** — see line note; focus untouched, not an L8 bucket], navstack (P2-5), datepicker (P2-11), readline and quickpick (P2-10), fuzzy (P3-13a) [**L8: STALE-CLOSED-BY-RECORD 2026-12-13** — see line note], gallery (P3-13b), panels (CC2-PANES, library-first requests) [**L8 2026-12-13: CC2-PANES stays PREREQ-UNLANDED per G14-F3 — LANE-CC2 is live and its weld is pending; panels is NOT record-closable and stays build work (BO-L3)**], diff (P3-4), charts (P3-11), ignore (P3-9) [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], metrics (P3-6), releases (P3-8), mcp-client (P3-7), video (P3-3), image (IMG-PORT-g3), animation (PD-TRACKER-animation), forms (PD-TRACKER-forms), table and widgets (P2-7b) [**L8: table CLOSED-BY-RECORD 2026-12-13** — see line note; widgets untouched, PARTIAL, stays build work], log (SL-ROT-1) [**L8: CLOSED-BY-RECORD 2026-12-13** — see line note], pty (P3-1c-pty) *(prereq status dated 2026-12-13 PLAN-AUDIT-1213 G14-F3 — four of these never landed, ledger token-count 0 at chain-91: P1-15-CLOSE UNLANDED-BUT-EXECUTABLE (its VERIFY verdict was never recorded — G1-F1 — while its precondition is provably TRUE at the anchor: sugar-image callers ZERO, InfocmpBinary.php:293/:364 usleep loops still present per G1 #9), CC2-PANES UNLANDED (panels BO blocked), PD-TRACKER-animation UNLANDED (live count 50 per the :245 DOCS-1 re-derive; animation BO blocked), PD-TRACKER-forms UNLANDED (live count 146; forms BO blocked))* *(record-flips dated 2026-12-13 PLAN-AUDIT-1213/BO-L8, anchor chain-92 5cc9a2612e, all surfaces disk-verified at anchor; evidence — colorprofile `src/AsyncProbe.php` (added 988e313b25, 2026-10-16) live and the NO_COLOR/CLICOLOR short-circuit in force (Palette.php + Probe family; the crush-libs-era commit aa8955d757 verified ancestor of the anchor, subject 'candy-palette: NO_COLOR now short-circuits the whole capability ladder' — the lib was renamed to sugar-colorprofile since) — **P1-15-CLOSE blocker is VACUOUS-FOR-BO**: the G14-F3 note above stands as a record (its flip never landed) while the §6 colorprofile surface is live on disk, so the record close proceeds without the prereq token; overlay `src/ModalStack.php` (added 76eb95b419, 2026-11-22) + `src/Placement.php` + `src/Position.php` + `src/Veil.php` + `src/VeilStack.php` (added 931ca5e985, 2026-10-16) live — census path correction: Veil/VeilStack sit at the src top level, there is NO `Veil/` directory; ignore `src/Glob.php` + `src/IgnoreWalker.php` (added 6f31410f50, 2026-12-09) live; fuzzy STALE — §6 scope 'none of note beyond performance', zero named surface ⇒ no-op close, optional perf micro-audit logged (same class as cellbuffer on the :263 row); table TEA path documented and live in `src/Table.php` with `ClickRowMsg`/`ScrollByMsg`/`SortColumnMsg`/`SortType` live at anchor (widgets stays open — PARTIAL per G14/BO-CENSUS, BO-L3 build work); log `src/LogReader.php` (added cbc7247a12, 2026-11-27) with `tail()` :115 + `tailWindow()` :198 + `follow()` :253 live (census line-cite ':233' drifted — functions live, immaterial) + `src/LogFilter.php` live; **prereq SL-ROT-1 record correction**: BO-CENSUS cites ledger row 19, whose carrier `b3b43e7573` is NOT an ancestor of the anchor (a tmp/SL-ROT-1-era leftover — re-verified at chain-92), yet SL-ROT-1 itself landed ON-CHAIN in chain-18 — correction 2026-12-13 (BO-L8-FIX): re-quoted after PLAN-AUDIT-1213-BO-L8-r1 MAJOR-1 (the previously quoted subjects existed nowhere in history — zero `git log --all` hits); real subject-verified commits 8d89516d18 'log: bound the tail generation walk to the kept ceiling (SL-ROT-1 cure)' + 3cc8531e7c 'sugar-log: document size rotation in README and regenerate site docs (SL-ROT-1)' + c4116f7dc3 'sugar-log: LogTailWindow reads rotated generations; LogViewer follows rotation (SL-ROT-1)' — all ancestors of the anchor, atop the family legs 9746d70068 'sugar-log: Rotator - size rotation policy with keep-N generations (SL-ROT-1)' and landing carrier 592ed83de9 'handoff: land chain-18 (CC2-KEYS, NL-clipboard, SL-ROT-1) in ledger + plan'; the shipped mechanism is class `Rotator` + `Logger ?Rotator $rotation` + the `LogTailWindow` generation walk (the symbols `LogRotationService`/`rotateAt` are absent from the tree — grep-verified); the log §6 surface is disk-verified, so the record close stands on that proof; panels/CC2-PANES note above — flip NOT applied, CC2 lane live, weld pending)* |
| late | async (ASYNC-FW; must not delete `ChildPump::drain`), testing (P5-6), vterm (P5-2), ssh-server (P5-3), dashboard (P5-7), **core (alone: every lib depends on it, so its land-time rerun is the whole monorepo)** *(same dated census: P5-2 DISK-LANDED/RECORD-UNLANDED 2026-12-13 per the :249 flip — engine consolidation live at Terminal.php:7-8 but no carrier row exists; P5-3 UNLANDED (0 ledger rows; sugar-ssh-server in-process channel handlers + SftpStub + placeholder translations not shipped — the only SftpStub mention is the Subsystem.php:31 docblock example) → ssh-server BO blocked)* |

### 1j. End lane (owner order, last)

| ID | Scope | Status |
|---|---|---|
| E1 FIG-REFRESH | Brief `prompt_kit/handoff/briefs/figure-refresh-brief.json`. Run once, read the live count, then bump `candy-code/tests/Config/Support/suite-figure.json`, the `candy-code/README.md` headline and the `ci.yml` TSV-PIN line (`ci.yml:635`). Two more green runs, then `refresh-suite-figure.php`. This also clears the durations-TSV pin drift (`tools/tests/ParallelShardTuningTest.php`). | OPEN (after every test-adding step) *(re-pin LANDED record dated 2026-12-11 DOCS-1, chain-78 census: carriers 20f5e74fe1 (chain-77 trio re-pin: suite-figure.json 34,066T/802,544A/0F/0E/11S + candy-code/README.md:2907 pair, same commit) + 80e57613b0 (chain-78 ci.yml-comment completion pick); durations.tsv 2,165 rows; ledger.tsv 125 rows / 43 chain-rows — all live-read at the anchor; a further DRIFT-80 re-pin is authorized-pending; the recurring after-test-adding duty STANDS — this row never truly closes, it re-pins)* |
| E2 WIN-VERIFY (via CI windows-latest, owner 2026-12-08) | P1-5d, CIF-9 (`wt-cif-9-windows-tree-kill`, branch `tmp/cif-9-windows-tree-kill`), CG-WIN-1, WindowsBashSmokeTest, ChildPumpTest poll arm, the P1-8 ConPty items | land after review, verify on the master Windows CI jobs, fix any red |
| E3 CLEANUP | Remove only clean worktrees whose HEAD is merged into origin/master; `git branch -d` only. Keep `wt-cif-9-windows-tree-kill` *(DISPOSED-BY-DISK dated 2026-12-13 PLAN-AUDIT-1213 G13-F5: the KEEP instruction is contradicted by the tree — at the anchor the worktree is absent (`git worktree list` zero matches), branch tmp/cif-9-windows-tree-kill is absent (local list empty), AND the origin memento refs are empty (`git ls-remote origin 'refs/*cif-9*'` zero echoes, checked live at flip time) — so no restore path exists in-repo; the E3-FINAL 19-entry residue census never mentions it: disposal either silently overrode the keep-list or predates E3 — recorded as truth, NOTHING restored; if the E2 Windows re-verify seat for CIF-9 is owed again, the tree must be re-cut from a fresh branch)*. After IMG-PORT-g3 lands, its worktree, `tmp/rv-g3-image-png`, `backup/rv-g3-image-png-prev` and the scratchpad `wt-rv-g3-image-png`. Local master: fast-forward only. | OPEN |

### 1k. Landed: evidence, so nothing is redone

- **Phase 0:** A1 and A6 (phlix `c807549`) and A7 (phlix `d314583`), plus the plan DONE lines; A2 `56da937413`; A3, A5, A10 to A13 (their `ai/a*-` branches are merged); A8 `078d34b806`; A9 `3332e41736`; A14 `b38e6cbfb`; B4-fix `9e2e8b6c52`; C2 to C8 (`ee8c0f0dae`, `da970964e4`, `1cd16b5e9b`, `dd443806c9`, `c63a6ee600`, `a603e96907`; C3 merged).
- **Phase 1:** P1-1 (and E-DIFF `ee9dffdc78`); P1-2; P1-3; P1-4 and its MaskIngest and FileMentions consumers (`01a636573c`, `b40851f7f9`); P1-5 `acc4d6ae9` and P1-5c-cc1 `3e18f628bf` (no static `ChildPump::` caller is left in candy-code) *(precision dated 2026-12-11 DOCS-1: the drain() handoff is complete — zero `->drain()` call sites remain — but read literally the sentence is false: 3 live `ChildPump::new` static callers exist at candy-code/src/Support/ProcessContainment.php:415, WindowsTaskKill.php:889, Keychain.php:394; `ChildPump::drain` must NOT be deleted per the ASYNC-FW row's wave note — its deletion is P1-5d scope, BLOCKED-WIN)*; P1-6 and its consumers (`758fd8de35`, `6d52885b6`, `903db26d1`, `722f3fc0b8`, `a83b680513`); P1-7 `052c068150`; P1-8a to P1-8f (`add762de9`, `6e8c1d3d7`, `86e23ba85`, `449251792f`, `6e4813aa8d`, `ddac3351a9`); P1-8c-cc1 (via CC1C-a2 and P1-8d); P1-9 `c3ab86fc1` and P1-9c-cc1 `57d59059a`; P1-10a and P1-10b; P1-11 (cc4 `87157a4b4`, cc5 `fec06d34d`, gitserver merged); P1-12 (c-cc2 merged, c-cc4 `9ecbe46468`, c-mdview `20d2b9640`); P1-13 (c-cc3 `9524cecb3`, c-image `178306452`); P1-14a to P1-14f; P1-15 and c-mdview `3a13daac0d`; P1-16 `aea9d10198`.
- **Phase 2:** P2-1 `57de324ea1`; the P2-2 library `dca18907554`, plus the FormTabs, SettingsTabStrip, candy-files and candy-sql tab consumers; all of P2-3 (Disclosure, Confirm, Window, Viewport, Menu, SW-CONFIRM-1 `770b033fde`, CONFIRM-CF-2 `3d93718f00`, SW-MENU-1 `d509ac118e`, MENU-CC-2, MENU-TOP-1 and MENU-TOP-2); P2-4 `063b1fbd71`; P2-8 and its fix `c6aa1601cc`; P2-12 (`f334729a09`, `c0651a5be9`, SC-ARG-1 to SC-ARG-3, CC5-ARGV-4); PL-2a (the `pl-2a-project-scope` branch is merged, and the plugin plan is complete).
- **Phase 3:** P3-5 library (a to d, SL-RAW-1, SL-WIN-1); consumers LogTail `d4e7d42934` and AuditLogReader `fa0d9840c2`. The owner dropped NoticeSink, TuiErrorLog, AuditHook, git-server LogSafety and the P3-12 log read.
- **Phase 4:** P4-12 CC-1 and its closure; CC3-voice; CC4-1 to CC4-5; CC5-1, CC5-2b and CC5-4; P4-10b `dbbbd33d5`; the D9 skeletons (wiring only).

---

## 2. Conflict model

Two steps conflict if they write the same file, the same generated output, or the same shared hot spot. Lanes
(plan section 11.1) are the first filter. The rules below refine them for this tree.

### 2a. Lanes as used here

- `lib:<slug>` and `app:<slug>`: one writer at a time per package. That covers its `src/`, `tests/`, `README.md`, `composer.json`, `lang/*.php`, `CALIBER_LEARNINGS.md` and its own docs page (`docs/_data/<slug>.*`, `docs/lib/<slug>.html`).
- **candy-code is split by file ownership, not just by area.** Proposed sub-lanes:
  - **cc-2h (hot spots, strictly serial):** `src/Chat.php`, `src/Chat/Handlers/*`, `src/Tui/Renderer.php`, `src/App/App.php`, `src/Commands/KeyBindingRegistry.php`. This follows plan 11.6; I added the `Chat/Handlers` directory.
  - **cc-2l (leaf UI components):** for example `Tui/SplitLayout.php`, `Tui/SessionPicker.php`, `Tui/MediaForm/*`. One cc-2l step may run beside one cc-2h step, as long as its brief's file globs avoid every cc-2h file. If it needs a one-line wiring change in a hot spot, it lands after the running cc-2h step and takes the small merge conflict. **This split is my proposal. Each brief must declare its globs, so the split can be checked.**
  - **cc-1, cc-3, cc-4, cc-5:** as in plan 11.1. Two steps in the same cc lane may run together **only if their file globs are disjoint** (for example, SL-ROT-2 in Hooks and Diagnostics beside P3-9c-cc4 in Context). Otherwise, run them one after the other.
  - **Cross-lane exceptions:** P1-7c-cc1 holds cc-1, cc-5 Host and cc-2h together (36 files, listed in 1b). P5-5 and PD-TRACKER-cc are candy-code exclusive.
- `bundles` (candy-discord and candy-msteams, plus `scripts/channel-bridge`); `phlix` (the external repo, serial).

### 2b. Hot spots and how each one is handled

| Hot spot | Who writes it | Rule |
|---|---|---|
| `scripts/parallel-tests-durations.tsv` | every step that adds a candy-code test file | **Trivially mergeable.** Append rows. On a conflict, keep both sides (union). Order does not matter, because `ParallelShardTuningTest` sorts it itself. The TSV-PIN drift it causes waits for E1. |
| `candy-code/tests/Config/Support/suite-figure.json`, the `candy-code/README.md` headline, the `ci.yml` TSV-PIN line | **E1 only** | Nobody else touches them. ReadmeSuiteFigureDriftTest and the ParallelShardTuningTest pin are the accepted drift reds until E1. |
| `candy-code/lang/*.php` (and every other lib's `lang/*.php`) | candy-code steps that add strings (IMG-PORT-g3 does now); lib steps in their own lane | **Mergeable with care.** Insert keys next to related keys, not at the end of the array, so concurrent edits rarely touch the same hunk. On a conflict, keep both sides' keys. Each lib's LangParityTest checks the result. |
| `candy-code/README.md`, `candy-code/docs/*.md`, `candy-code/COMPARISON.md` (drift-pinned) | CC2-KEYS (`KEYBINDINGS.md`), P3-8c-cc5 (USAGE, README help), P3-7c-cc4 (`MCP.md`), SL-ROT-2 (`HOOKS.md`), CC5-WSRPC (`SERVER.md`), D20 | Serialize steps that edit the **same doc file**. Different files are independent. On a conflict, re-apply your own section on top of master and rerun the drift tests (`tests/Config/*DriftTest.php`, `tests/Commands/KeyBindingDriftTest.php`). |
| `docs/_data/<slug>.api.html`, `docs/lib/<slug>.html`, `docs/js/search-index.json` (generated) | any step that changes PHPDoc or signatures in its lib | **Never hand-merge.** On a conflict, take master's copy, then rerun `php tools/gen-api-reference.php <slug>` and `php tools/gen-docs.php`. Per-lib files only collide inside one lib lane. `search-index.json` is shared: regenerate it. |
| `docs/MATCHUPS.md`, root `README.md`, `PROJECT_NAMES.md`, `LOCALES.md`, `docs/index.html` | DOC-J. Lib steps that change what a lib owns: P2-7b (widgets Table gone), P3-1c-pty (pty Output gone), P3-12, P3-11, NL-* (status rows), P2-11L (readline owns LineBuffer). Steps that add a `sugarcraft/*` require change root README dependency columns: P2-6, P3-8c-top, P4-8, P4-11, CC5-WSRPC, CC5-CLIP and others. | **Merge lane.** The step edits only its own row or line. At land time, a conflict is resolved by re-applying that row on master. DOC-J runs alone in the merge lane. Two steps that rewrite **the same row** never run together; lib lanes mostly prevent that already. |
| root `composer.json` and `composer.lock` | only a step that adds a third-party dependency (most likely NL-wsrpc, maybe NL-jwt) | **Serialize** through the merge lane, then refresh the root lock (as `579df4abc1` did) and run the root guards. |
| `.github/workflows/*.yml` | P4-4 (Windows CI job), P4-10e (if a workflow names channel-bridge), E1 (TSV-PIN), a `vhs.yml` `all=(...)` row for any new demo | **Serialize.** One workflow-editing step in flight at a time. |
| `tools/gen-api-reference.php` | PD-TRACKER-guard | **Exclusive**: it regenerates every fragment, so nothing that edits PHPDoc may be in flight when it lands. |
| `reviews/UPSTREAM-PLAN.md`, `plan_doc.md`, `prompt_kit/handoff/*` (untracked owner files) | Status: DONE lines, G | **Single writer: the orchestrator.** Impl and review agents never edit them. |
| Per-lib `composer.json` during testing | `refresh-deps.php --mode=linked` rewrites it | Worktree-local. Revert with `git checkout -- '*/composer.json'` before every commit. Never commit a `repositories[]` block or a per-lib lock. |

### 2c. Pairs that must be serialized (not obvious from the lane names)

- sugar-log: SL-API-1, then SL-ROT-1 (both edit `Logger.php`), then BO-sugar-log.
- sugar-readline: P2-11L, then P2-10 (FileHistory merge), then BO-readline.
- sugar-widgets: P2-6 (alias surface), then P2-7b, then BO-widgets.
- sugar-async: P3-10, then ASYNC-FW, then BO-async. P1-5d (Windows) comes last of all.
- sugar-mcp-client: P3-10 (JsonLines out), then P3-7, then BO-mcp-client.
- sugar-ssh-server: A4, then P1-7c-ssh, then P1-8c-ssh, then P5-3, then BO.
- sugar-pty: P1-8-REST, then P3-1c-pty, then BO-pty.
- sugar-dashboard: C1, then P3-11c-dash, then P3-12, then P5-7, then BO.
- sugar-vterm: P3-1, then PD-TRACKER-vterm, then P5-2, then BO.
- Apps, one step at a time each: candy-top (P3-8c-top, then P3-11c-top, then P4-4); candy-vcr (P3-1c-vcr, then P3-2c-vcr, then P4-9a); candy-gifview (P3-2c-gifview, then P3-8c-gifview, then P4-3d); candy-image (P3-8c-image, then P4-3e); candy-sql (P1-7c-sql, then P3-11c-sql, then P4-5); candy-git (DISC-GIT-1, then P3-4c-git, then P4-6a, then P5-4); candy-codetime (P3-9c-codetime, then P3-11c-codetime, then P4-9c); candy-scriptui (P1-7c-scriptui, then P4-1); candy-git-server (P3-6c-gitserver, then P4-6b); bundles (P4-10a, then P4-10c, then P4-10d, then P4-10e).
- candy-code: the cc-2h chain is P1-7c-cc1, then CC2-KEYS, CC2-POINTER, CC2-CHAT, P3-4c-cc2, CC2-MOUSE, P5-5. The cc-2l chain is CC2-PANES, then CC2-TABS, CC2-FORMS, CC2-PICKERS. Also cc-3 (CC3-REST, then P3-10c-cc3), cc-1 Tools (P3-4c-cc1, then P3-9c-cc1), and cc-4 MCP (P3-7pre-cc4, then P3-7c-cc4, which also waits for K-FIX and D20). **The cc-2h chain is the critical path of the whole plan.**

---

## 3. Wave schedule

**How waves work:** a wave is a start group, not a barrier. Dispatch is rolling. When a slot frees, start the
highest-priority step from the earliest wave whose prereqs have landed **and** whose lanes and globs are free. Inside a
wave, longer steps are listed first; start them first. **Slot 15 of every wave is the phlix lane** while P4-13 runs. Each
step runs as one track (impl, then review, then fix, one agent at a time), so 15 steps means 15 agents.

### Wave 1 (15 slots: 14 new, 1 in flight)

| # | Step | Lanes | Why it is safe here |
|---|---|---|---|
| 1 | IMG-PORT-g3 (in flight — dated 2026-12-11 DOCS-1: LANDED; adoption receipts in the 2026-12-09 update note) | lib:sugar-image; candy-code Attachments, Media, Protocol/TurnMethods, Server, MediaForm/Sections, lang | already running; nothing below touches those files |
| 2 | P1-7c-cc1 (L) | cc-1, cc-5 Host, cc-2h | start of the critical cc-2h chain; disjoint from IMG-PORT (it touches `MediaMethods`, not `TurnMethods`) |
| 3 | CC2-PANES (L) | cc-2l | leaf files only; must not touch the cc-2h files |
| 4 | P3-1 (L) | lib:sugar-vterm | single lib |
| 5 | P3-2 (L) | lib:sugar-animation | single lib |
| 6 | P3-4 (L) | lib:sugar-diff | head of P3-4c-* and P3-12 |
| 7 | P3-11 (L) | lib:sugar-charts | head of the P3-11c-* steps and P3-12 |
| 8 | NL-wsrpc (L) | lib:sugar-ws-rpc (root lock via the merge lane if needed) | head of CC5-WSRPC, P4-10d, phlix Workerman |
| 9 | P2-11L (M) | lib:sugar-readline | head of the forms chain |
| 10 | P2-9 (M) | lib:sugar-focus, lib:sugar-overlay | LANDED — head of the forms chain |
| 11 | P2-7a (M) | lib:sugar-table | head of P2-7b, P3-12, P4-4, P4-5 |
| 12 | P3-7pre-cc4 (M) | cc-4 MCP | MCP files only |
| 13 | P3-8 (M) | lib:sugar-releases | head of 7 consumers (owner answer C) |
| 14 | C1 (M) | lib:sugar-dashboard | head of the dashboard chain |
| 15 | P4-13-0 | phlix | external repo; first coordinate with the running opencode phlix sweep |

### Wave 2 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | VERIFY-PACK | none (read-only) | settles the 6 VERIFY rows, B1, B3 and B5, the BO approval question, and the owner gates in R7 |
| 2 | P3-3 (M) | lib:sugar-video | |
| 3 | P3-6 (M) | lib:sugar-metrics | |
| 4 | P3-9 (M) | lib:sugar-ignore | |
| 5 | P3-10 (M) | lib:sugar-async, lib:sugar-mcp-client | P3-7 is not yet running |
| 6 | NL-codec (M) | lib:sugar-codec | |
| 7 | NL-jwt (M) | lib:sugar-jwt | |
| 8 | P2-5 (M) | lib:sugar-navstack | |
| 9 | P1-7c-sql (S) | app:candy-sql | |
| 10 | P1-7c-scriptui (S) | app:candy-scriptui | |
| 11 | A4 + B2 (S) | lib:sugar-ssh-server | PTY-heavy: counts toward the PTY cap |
| 12 | SL-API-1 (S) | lib:sugar-log | |
| 13 | D20 (S) | cc-5 `Session/EnhancedSessionStore.php`, one candy-code doc | disjoint from P1-7c-cc1 (which holds Host, not Session) |
| 14 | K-FIX + F-FIX (S, one track, two commits) | cc-4 `tests/LSP/LspConnectionForkSafetyTest.php`; cc-5 `tests/Host/Commands/ShellsCommandTest.php` | test-only. Neither file references CancellationToken (grep), so both are disjoint from P1-7c-cc1. K-FIX is disjoint from P3-7pre-cc4 (MCP). |
| 15 | P4-13-1 | phlix | |

**Filler queue (no fixed wave; take the first free slot once the prereq is met):**

- G: an orchestrator plan-file edit. It takes no slot.
- P1-15-CLOSE: after VERIFY-PACK and IMG-PORT-g3.
- P3-5c-bundles: after VERIFY-PACK; usually closed by a record line.
- CC5-REST: after VERIFY-PACK and P1-7c-cc1, because both touch `Host/Commands`.
- P4-10a: after VERIFY-PACK, and before P4-10c in wave 7.

### Wave 3 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | P2-10 (M) | lib:sugar-quickpick, lib:sugar-readline | after P2-11L |
| 2 | ASYNC-FW (M) | lib:sugar-async | after P3-10 |
| 3 | P1-8-REST (M) | lib:sugar-pty | PTY cap |
| 4 | P3-13a (M) | lib:sugar-fuzzy | |
| 5 | P3-13b (M) | lib:sugar-gallery | |
| 6 | CC3-REST (M) | cc-3 Providers | |
| 7 | CC4-REST (M) | cc-4 Permissions, Hooks/AutoTestHook, Attachments/MentionIndex; one line in `Cli/LaunchContext.php` | IMG-PORT edits `FileMentions`, not `MentionIndex`; `PermissionPrompt` (P1-7c-cc1) is not in its globs |
| 8 | P4-2 (M) | app:candy-mail | |
| 9 | P5-6 (M) | lib:sugar-testing | |
| 10 | P2-11 (S) | lib:sugar-datepicker | after P2-11L |
| 11 | P1-7c-ssh (S) | lib:sugar-ssh-server | after A4 |
| 12 | NL-clipboard (S) | lib:sugar-clipboard | |
| 13 | DISC-GIT-1 (S) | app:candy-git | |
| 14 | DOC-J (S) | merge lane | the only root-doc writer in flight |
| 15 | P4-13-2 | phlix | after IMG-PORT-g3 lands and a sync |

### Wave 4 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | P2-6 (L) | lib:sugar-forms, lib:sugar-widgets | after P2-11L and P2-9 |
| 2 | CC2-KEYS (L) | cc-2h | after P1-7c-cc1 |
| 3 | P3-7 (L) | lib:sugar-mcp-client | after P3-7pre-cc4 and P3-10 |
| 4 | P3-4c-cc1 (M) | cc-1 Tools/Edit, Tools/Concerns | not in P1-7c-cc1's files |
| 5 | P3-4c-git (M) | app:candy-git | after DISC-GIT-1 |
| 6 | P3-8c-top (M) | app:candy-top | |
| 7 | P3-8c-cc5 (M) | cc-5 `Cli/{SelfUpdate,HelpPageReflow,Help}.php`, `Support/Version.php` | Cli files are disjoint from D20 (Session) and CC4-REST (one LaunchContext line; if both are in flight, the second lands after the first) |
| 8 | SL-ROT-1 (M) | lib:sugar-log | after SL-API-1 |
| 9 | P3-11c-dash (S) | lib:sugar-dashboard | after C1 and P3-11 |
| 10 | P3-1c-codeshot (S) | app:candy-codeshot | |
| 11 | P3-1c-pty (S) | lib:sugar-pty | after P1-8-REST (PTY cap) |
| 12 | P3-1c-vcr (S) | app:candy-vcr | |
| 13 | P3-2c-gifview (S) | app:candy-gifview | |
| 14 | P4-9e (S) | app:candy-ansi-inspect | |
| 15 | P4-13-3 | phlix | after P2-5 and a sync |

### Wave 5 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | CC2-POINTER (M) | cc-2h | after CC2-KEYS |
| 2 | P2-7b (M) | lib:sugar-widgets, lib:sugar-table | after P2-6 frees sugar-widgets |
| 3 | P3-10c-cc3 (M) | cc-3 | after CC3-REST |
| 4 | CC2-TABS (M, if VERIFY-PACK keeps it) | cc-2l | after CC2-PANES; if it needs `Tui/Renderer.php`, move it behind CC2-CHAT |
| 5 | P3-9c-cc1 (S) | cc-1 Tools/BuiltIn | after P3-4c-cc1 |
| 6 | P3-9c-cc4 (S) | cc-4 `Context/RuleLoader.php` | |
| 7 | P1-8c-ssh (S, if VERIFY-PACK keeps it) | lib:sugar-ssh-server | after P1-7c-ssh |
| 8 | P3-2c-vcr (S) | app:candy-vcr | after P3-1c-vcr |
| 9 | P3-8c-gifview (S) | app:candy-gifview | after P3-2c-gifview |
| 10 | P3-8c-image (S) | app:candy-image | |
| 11 | P3-8c-tetris (S) | app:candy-tetris | |
| 12 | P3-8c-minesweeper (S) | app:candy-minesweeper | |
| 13 | P3-8c-flappy (S) | app:candy-flappy | |
| 14 | P4-3f (S) | app:candy-starter | |
| 15 | P4-13-4 | phlix | |

### Wave 6 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | P3-12 (L) | lib:sugar-dashboard | after P3-11c-dash, P3-4 and P2-7a |
| 2 | P3-7c-cc4 (L) | cc-4 MCP and LSP, cc-5 `Session/SessionLock.php` | after P3-7, K-FIX and D20 |
| 3 | CC2-CHAT (M) | cc-2h | after CC2-POINTER |
| 4 | CC4-VALID (M) | cc-4 `Config/Settings/Validator/*` | disjoint from P3-7c-cc4 and SL-ROT-2 |
| 5 | SL-ROT-2 (M) | cc-4 Hooks and Diagnostics, `docs/HOOKS.md` | three cc-4 steps with disjoint globs; `candy-code/lang` union rule |
| 6 | P4-1 (M) | app:candy-scriptui | after P2-6, P1-7c-scriptui and P3-8 |
| 7 | P4-8 (M) | app:candy-kv | after NL-codec |
| 8 | P3-9c-codetime (S) | app:candy-codetime | |
| 9 | P3-11c-sql (S) | app:candy-sql | after P1-7c-sql |
| 10 | P3-11c-top (S) | app:candy-top | after P3-8c-top |
| 11 | P3-6c-gitserver (S) | app:candy-git-server | |
| 12 | P4-3a (S) | app:candy-tetris | |
| 13 | P4-3c (S) | app:candy-flappy | |
| 14 | P4-3e (S) | app:candy-image | |
| 15 | P4-13-5 | phlix | after P2-6, P2-10 and a sync |

### Wave 7 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | CC2-FORMS (L) | cc-2l | after P2-6 and CC4-VALID; runs beside P3-4c-cc2 (cc-2h) |
| 2 | P4-5 (L) | app:candy-sql | |
| 3 | P4-6b (L) | app:candy-git-server | |
| 4 | P4-7 (L) | app:candy-files | after ASYNC-FW and P2-6 |
| 5 | P3-4c-cc2 (M) | cc-2h `Tui/Renderer.php`, `Tui/DiffGutter.php` | after CC2-CHAT |
| 6 | CC5-WSRPC (M) | cc-5 `Host/RemoteSessionHost.php` | after NL-wsrpc and P1-7c-cc1 |
| 7 | P4-3b (M) | app:candy-minesweeper | |
| 8 | P4-9d (M) | app:candy-mdview | after ASYNC-FW |
| 9 | P4-10c (M) | bundles, lib:sugar-plugins | after P4-10a (VERIFY) |
| 10 | P4-11 (M) | app:candy-ssh-launcher | after P2-10 and NL-codec |
| 11 | PD-TRACKER-forms (S-M) | lib:sugar-forms | after P2-6 |
| 12 | CC5-CLIP (S) | cc-5 `Support/ClipboardImage.php` | disjoint from CC5-WSRPC |
| 13 | P3-11c-codetime (S) | app:candy-codetime | after P3-9c-codetime |
| 14 | P4-3d (S) | app:candy-gifview | after P3-8c-gifview and ASYNC-FW |
| 15 | P4-13-6 | phlix | |

### Wave 8 (15)

| # | Step | Lanes | Notes |
|---|---|---|---|
| 1 | P4-4 (L) | app:candy-top, **`ci.yml`** (merge lane) | the only workflow editor in flight |
| 2 | P4-6a (L) | app:candy-git | after P3-4c-git, P2-9 and ASYNC-FW |
| 3 | P5-7 (L) | lib:sugar-dashboard | after P3-12 |
| 4 | CC2-PICKERS (M) | cc-2l | after CC2-FORMS and P2-10 |
| 5 | P4-9a (M) | app:candy-vcr | |
| 6 | P4-9b (M) | app:candy-codeshot | |
| 7 | P4-9c (M) | app:candy-codetime | |
| 8 | P4-10d (M) | bundles, `scripts/channel-bridge` | after NL-wsrpc, NL-jwt and P4-10c |
| 9 | DOC-LATE-wsrpc (S) | docs for sugar-ws-rpc | gen-docs regenerate rule |
| 10 | DOC-LATE-codec (S) | docs for sugar-codec | |
| 11 | DOC-LATE-jwt (S) | docs for sugar-jwt | |
| 12 | DOC-LATE-clipboard (S) | docs for sugar-clipboard | |
| 13 | PD-TRACKER-animation (S) | lib:sugar-animation | |
| 14 | PD-TRACKER-vterm (S) | lib:sugar-vterm | before P5-2 |
| 15 | P4-13-7 | phlix | |

### Wave 9 (15)

CC2-MOUSE (cc-2h, after P3-4c-cc2 and CC2-PICKERS), P5-2 (L, vterm), P5-3 (L, ssh-server, PTY cap), P5-4 (L, candy-git,
after P4-6a), P4-10e (S, bundles, plus a workflow if one names channel-bridge), and 9 build-outs with no prereq left:
BO-ansi-parser, BO-cellbuffer, BO-constraints, BO-style, BO-flexbox, BO-input, BO-markdown, BO-toast, BO-treelist.
Phlix: P4-13-8.

### Wave 10 (15)

P5-5 (L, candy-code wide: LaunchContext, cc-2h and cc-5; nothing else in candy-code runs beside it), then 13 build-outs:
BO-mouse, BO-cli, BO-spring (probably a no-op; close by record), BO-colorprofile, BO-overlay, BO-focus, BO-navstack,
BO-datepicker, BO-readline, BO-quickpick, BO-fuzzy, BO-gallery, BO-panels. Phlix: P4-13-9.

### Wave 11 (15)

Build-outs: BO-diff, BO-charts, BO-ignore, BO-metrics, BO-releases, BO-mcp-client, BO-video, BO-image, BO-animation,
BO-forms, BO-table, BO-widgets, BO-log, BO-pty (PTY cap). Phlix: P4-13-10 (final lock bump).

### Wave 12 (up to 8)

PD-TRACKER-cc (L, candy-code exclusive; nothing else in candy-code is left by now), BO-async, BO-testing, BO-vterm,
BO-ssh-server, BO-dashboard, P5-1 (phlix), then **BO-core last and alone** (its land-time rerun covers the whole
monorepo).

### Wave 13 (single lane, merge lane)

PD-TRACKER-guard (exclusive; regenerates every `*.api.html`), then DEPTH-FINAL.

### End lane (owner order)

E1 FIG-REFRESH, then E2 WIN-CHECK (BLOCKED-WIN: report only), then E3 CLEANUP.

### Concurrency summary

| Wave | Steps in flight | Of which new |
|---|---|---|
| 1 | 15 | 14 (plus IMG-PORT-g3 in flight — dated 2026-12-11 DOCS-1: landed) |
| 2 | 15 | 15 |
| 3 | 15 | 15 |
| 4 to 11 | 15 each | 15 each |
| 12 | up to 8 | 8 |
| 13 and the end lane | 1 | 1 at a time |

Critical path (longest chain, roughly): P1-7c-cc1 (L), CC2-KEYS (L), CC2-POINTER (M), CC2-CHAT (M), P3-4c-cc2 (M),
CC2-MOUSE (M), P5-5 (L), PD-TRACKER-cc (L), PD-TRACKER-guard (M), E1. The phlix lane is a close second: 12 serial
phases, each waiting on a split-repo sync. **Never leave a cc-2h step or a phlix phase waiting for a slot; give them
priority over build-outs.**

---

## 4. Resource rules for 15 agents on this host

Host: 64 cores (`nproc`), 251 GB RAM (about 200 GB available), 2.9 TB free on `/`. Other sessions share the machine
(right now an opencode phlix sweep runs jest). PARATEST-STATE records a full candy-code run at K=32 as about 150 to
170 s wall and 3,700 to 4,100 s CPU, slower under load.

1. **Two-slot candy-code suite lock.** A full candy-code ParaTest run (`CANDY_CODE_MCP_DISABLE=1 env -u LINES -u COLUMNS bash scripts/paratest.sh -p 32 --out <scratch dir> </dev/null`) takes a slot first:
   `mkdir -p /tmp/sugarcraft-locks && flock /tmp/sugarcraft-locks/cc-full.1.lock <cmd> || flock /tmp/sugarcraft-locks/cc-full.2.lock <cmd>`.
   Use `flock -n` on slot 1, then fall back to a blocking `flock` on slot 2. **At most 2 full runs at once (64 workers fill the machine), and prefer 1.** Load stretches the timing tests, and the owner wants timing reds fixed, not accepted. So when the load average is above about 48, wait for slot 1 only.
2. **During implementation, candy-code tests run per file or per directory** (`vendor/bin/phpunit tests/<Dir>/<File>Test.php`, or paratest on one directory with `-p 8`). Output goes to a scratch file and is read from that file, never piped. **There is one full run per step, at land time, under the lock**, plus a second one only if the merge of origin/master brought candy-code changes.
3. **PTY-heavy cap: at most 2 at once** among sugar-pty, sugar-ssh-server and the candy-code PTY directories (`tests/Pty*`, LSP, Shell). Use `/tmp/sugarcraft-locks/pty.{1,2}.lock` the same way. The plan's 11.9 hazard list covers this; it has not been measured.
4. **Other lib suites need no lock.** Cap the concurrent phpunit processes outside candy-code at about 12. The steps in the waves above mostly run small suites.
5. **Worktrees live outside the main tree**, at `/home/sites/wt-<step-id>` (opencode's convention, per STATE.md). The repo-root `wt-*` directories show up as untracked noise in the owner's main checkout. Create one per step from fresh `origin/master`: `git fetch origin master && git worktree add -b tmp/<id> /home/sites/wt-<id> origin/master`.
6. **Composer wiring per worktree:** `php scripts/refresh-deps.php --mode=linked --libs=<every lib the step tests>`, run inside the worktree. Check with `php scripts/refresh-deps.php --status`. Revert with `git checkout -- '*/composer.json'` before every commit. Stagger installs: about 2 at a time is enough, because the Packagist cache is shared.
7. **HOME and ports:** the plan marks candy-code HOME writes and fixed ports as unverified (11.9). Do not override HOME by default. If two concurrent runs collide (a lock file or socket under HOME, or "address in use"), serialize those suites through the candy-code lock and record the collision.
8. **Each step lands by fast-forward push after a clean review.** The impl and review agents never push. The orchestrator, or the track script's land phase, does.

---

## 5. How to run it (opencode)

### 5a. Per-step brief shape

Start from `prompt_kit/handoff/briefs/consumer-step-template.json`:
`{"track":{"planName","planFile","steps":[{"id","label","title","branch","worktree","plan","acceptance"}]},"scratch","maxRounds"}`.
The `plan` text of each step must contain:

1. **Worktree:** fetch, then `git worktree add -b tmp/<id> /home/sites/wt-<id> origin/master`. Confirm with `git log` that the named prerequisite commits are included.
2. **Read list:** exact files and line ranges, the library API it moves onto (with the landing sha), and every caller found by grep before editing.
3. **Declared globs:** the files the step may write, plus a "do NOT touch" list: other lanes, the cc-2h files unless it owns them, `reviews/*`, `plan_*.md`, `prompt_kit/handoff/*`, `suite-figure.json`, the `ci.yml` TSV-PIN line, and generated docs except through the generators.
4. **Stop-and-report rule (consumer steps):** if a difference a user can see remains, stop with no change and report the exact difference. Then the orchestrator writes a library step that is opt-in with the default unchanged (an SC-ARG-n, SW-MENU-n or SW-CONFIRM-n style id), lands it, and retries the consumer. Never edit a test expectation to fit. Never re-ask this rule.
5. **Tests:** each affected suite runs once, stdin from `/dev/null`, output to a scratch file. Inspect that file, then delete that exact file. candy-code runs per file during the work (section 4). A new candy-code test file gets a row in `scripts/parallel-tests-durations.tsv`.
6. **Gates:** `php tools/check-one-type-per-file.php`, `php tools/check-cross-file-test-types.php`, `php tools/check-path-repos.php --no-lib-path-repos`, and `php tools/check-child-lifetimes.php` for any `proc_open` change. After a PHPDoc or signature change, run `php tools/gen-api-reference.php <slug>`, then `php tools/gen-docs.php`.
7. **Commit:** author Joe Huss; the trailer the owner uses (`Co-Authored-By: Claude <model> <noreply@anthropic.com>`; opencode should use its own model name). Never run caliber. **Impl and review step text never says land, push or master.**
8. **Cleanup:** delete only the named scratch files. Remove the worktree and branch after the land.

### 5b. Land order rule (orchestrator or the track's land phase)

1. The review is clean and the gates pass.
2. In the worktree, run `git fetch origin master && git merge origin/master`. Merge is fine (owner); never force-push.
3. If the merge brought commits, list the changed files (`git diff --name-only ORIG_HEAD HEAD`). Pipe them to `php scripts/affected-libs.php --files-stdin` and intersect the result with the step's suites. Rerun those suites once, taking the candy-code lock for candy-code. For hot-spot conflicts, use the rules in section 2b: regenerate generated files, union the TSV and lang rows, and re-apply your own row in the root docs.
4. `git push origin HEAD:master` (fast-forward only). If rejected (non-fast-forward), go back to step 2. After 3 rejections, take `/tmp/sugarcraft-locks/land.lock` and hold it from the fetch through the rerun to the push, so the step cannot starve.
5. After the push: fast-forward the owner's main checkout (`git -C /home/sites/sugarcraft pull --ff-only`; it has untracked owner files, so ff only). Append `Status: DONE on master at <sha>` under the step in the plan file (orchestrator only). Dispatch any steps that just became ready.
6. **phlix steps** land on phlix's own master (authorized). Before each phlix phase that needs new library code: master CI is green, the split-repo sync has run, then `composer update` only the needed `sugarcraft/*` packages.

### 5c. Standing owner rules (do not re-ask)

- No PRs, no new remote branches, no tags unless the owner asks.
- Every test failure is fixed, not accepted, timing reds included. The only exception is the figure drift until E1.
- Settled decisions (section 7 of the handoff, the D table defaults in plan section 10) are not re-asked. Use them and list them.
- Library-first for any visible difference.
- Delete only exact named files, never a glob.

---

## 6. Top risks

| # | Risk | Mitigation |
|---|---|---|
| R1 | **cc-2h is the critical path** (7 serial steps plus P5-5 and the candy-code scrub). P1-7c-cc1 alone is 36 src and 145 test files across four lanes. | Start P1-7c-cc1 first. Use the cc-2h/cc-2l split. Give cc-2h priority over everything except phlix. |
| R2 | **The phlix lane is serial and external.** opencode is in phlix now. Every phase needs a split-repo sync (an outward action) and a lock bump. | Coordinate before P4-13-0. Batch the syncs: one per phlix phase, not one per lib. |
| R3 | **The late libraries do not exist** (plan_doc.md says they do). NL-wsrpc gates CC5-WSRPC, P4-10d and the phlix Workerman phase. | NL-wsrpc goes in wave 1. DOC-LATE waits for each NL step. |
| R4 | **candy-code full-suite contention and load flakes.** Four or more candy-code steps can land in the same hour. | Two-slot lock, per-file runs during impl, land retry with the escalating lock. |
| R5 | **External dev-master consumers break:** C1 (dashboard aliases) and P2-6 (forms and widgets aliases) can break `/home/sites/webhooks.interserver.net` and `/home/sites/php-dup-finder`. | The Group C caller grep across `/home/sites` goes in those briefs. Report any hit before deleting. |
| R6 | **P2-10 deletes the QuickPick setters that phlix `CommandPalette.php:119,176` still calls.** Any phlix lock bump after P2-10 and before P4-13-5 goes red. | Pin quickpick in the interim phlix bumps (do not update it), or migrate CommandPalette in the first bump after P2-10. LANDED 2026-12-10: risk materialized-as-accepted — the out-of-repo phlix victim is plan-sanctioned (R6 class); do not relitigate. |
| R7 | **Owner gates still to confirm:** BO list approval (phase 6); the D13 wording conflict in P4-4; the D20 note in plan section 10 ("stays FULL") is overridden by the 2026-12-08 answer D (WAL+NORMAL). | VERIFY-PACK collects these. Ask once if no record is found. |
| R8 | **Hot-spot merge churn:** `candy-code/lang/*.php`, `durations.tsv`, root README and MATCHUPS rows, `search-index.json`. | The section 2b rules. Generated files are regenerated, never hand-merged. |
| R9 | **Windows-only items stay unverified** (P1-5d, CIF-9, CG-WIN-1, the ConPty items). P1-5d must also move `AsyncOps.php:692`'s internal `ChildPump::drain` call. | End lane E2, report only. |
| R10 | **Rough counts:** the tracker-ID hit counts come from a broad grep; the S/M/L sizes are schedule units, not hours. | Each PD-TRACKER step re-probes with the generator's own guard before scrubbing. |

## Follow-ups landed (salvage agent, 2026-12-09)

- C1: Status: DONE on master at 43532940ee (C1 landed 2026-12-09). Note: the C1-FOLLOWUP dirty work (Housekeeping checkActive directory-mode preservation + 0700 home test + docs truth edits) was never persisted on disk — wt-C1 clean, stash list empty, git log --all shows no trace of checkActive or Housekeeping.php at any path; the follow-up is lost and needs a redo lane, not salvage. What was salvaged and landed is the committed tmp/C1 branch itself: its content (2.0 legacy-surface removal: 88 get* forwarders + 9 class_alias shims) was provably absent from origin/master (git cherry '+', forwarders still live). Landed after a clean merge of origin/master: sugar-dashboard suite 8755T/32930A/5 deprecations RC=0; gates check-path-repos, check-child-lifetimes, gen-docs --check, gen-ansi-readme --check all rc0. Co-Authored-By: Qwen trailer on eb2bb0d3b4 disclosed, not rewritten. *(redo subsequently LANDED dated 2026-12-11 DOCS-1: master carrier d33bfdfc76 "candy-code: session housekeeping checkActive judges the store directory, never repairs (C1-FOLLOWUP redo)"; content proven live at chain-78 in candy-code/tests/Session/HousekeepingTest.php (checkActive judgment + 0700/0600 never-widen pins); the in-era sha 2e0a2b3457 is the lane-side object, NOT a master ancestor — cite d33bfdfc76)*
- PNG-KEY-FIX: Status: DONE on master at 5301f1c092 (PNG-KEY-FIX landed 2026-12-09). Note: the stream-signal follow-up (addStreamFromResponse VERIFY_MESSAGE preservation + its test) was never persisted on disk — wt-PNG-KEY-FIX clean, stash empty, git log --all shows no VERIFY_MESSAGE at any ref; the follow-up is lost and needs a redo lane. What was salvaged and landed is the committed tmp/PNG-KEY-FIX branch itself (bad PNG IDAT length reported with the png key, not the apng one), provably absent from origin/master (git cherry '+', png.bad_idat_length key not present). Landed after clean merges of origin/master (one rejected push: external vhs churn 6752d203b6 re-merged): sugar-image suite 1872T/119093A/8S RC=0 x2; four gates rc0 at final tip. Co-Authored-By: Qwen trailer on 42724120c4 disclosed, not rewritten. *(redo subsequently LANDED dated 2026-12-11 DOCS-1: 22b67982a7 "sugar-image: preserve signals across PNG verify-stream teardown (PNG-SIGNAL-REDO)" + f2b10b898e "candy-code: an interrupted PNG verify aborts the attach instead of verdicting damage" + cce73070d2 "sugar-image: pin the pump's dispatch on the probe-less verifyStream path" — all chain-78 ancestors; 50a5c9a01b22 circulated in-era is a pre-weld lane tip, NOT an ancestor — do not cite as landing)*

---

## FINAL STATUS — 2026-12-13 (chain-91, program closed)

*(Flip owed by the E3-FINAL OWED-DOCS-ROW (forensics/E3-FINAL/REPORT.md, which drafted this block saying "chain-90 was the program's final commit"); applied by LANE-RECORD-B of PLAN-AUDIT-1213 and RE-DATED chain-90 → chain-91 per G13-F6 — chain-91 landed after that record was written, so the closing anchor moves. History above untouched; this is the program's terminal record cell.)*

- **Chains 19-91 ALL landed and pushed.** Anchor origin/master == `a0dfdbd69e7316f8fb4ae6f259733996f5c958a1` (chain-91: WELD-91b root composer.lock regen 0.10.3→0.22.0 clearing the openai advisory + ledger row-138 carrier; rebased content-identical onto the adopted foreign vhs-GIF anchor `b428104340`). Prior chain-90 anchor: `b49327cf9ab1d3590c65af192f8eb91d67bda48d`.
- **Ledger: 138 rows / 56 chain-rows** at the chain-91 anchor (prompt_kit/handoff/ledger.tsv, welder-owned; this lane never edited it).
- **CI — DATED HISTORIC, measured at chain-90 (`b49327cf9a`), NOT re-run at chain-91 here:** run 49054277197 COMPLETED SUCCESS 33m50s — 8.3 ParaTest 34,066T/800,801A/11S + 8.4 34,066T/800,800A/11S CONSERVATION PASS tol=250 (−41/−42), Deprecations ZERO, Coverage 34,066T/800,828A/0F/0E/11S no OOM; PHPStan/tools/path-repo/dist-parity/docs/build-matrix SUCCESS; the two chain-89 fixture TypeErrors GONE. Chain-91's own legs are lock+ledger only (pair/trio untouched — diff-EMPTY by design at that weld).
- **OD-7 sync arm exercised (chain-90-era record):** run 49054277220 at b49327cf9a SUCCESS 33m39s.
- **PHAR live-closure (chain-90-era record):** run 49057145989 retargeted candy-tetris/latest + candy-code/latest (phar-dev.yml dormant-failing since 2026-11-13 — report-only row).
- **E2 (Windows/macOS):** via CI-REWATCH-89/90 (chain-90-era record) — win+mac smoke SUCCESS; full matrices not-run by diff-scope honesty.
- **E3 (residue hygiene, chain-90-era record):** 25 worktrees removed, 5 save branches -d'd, 28 tmp/save left, 9 broken-HEAD left (incl sacred wt-P3-9c-codetime), origin swept to chain-62..90 mementos + ASYNC-FW pair; all local tmp/save/chain-* KEPT; zero repo commits/pushes by the cleanup lane. Chain-91 disposal (per its weld record): tmp/P4-6b+save swept-origin-side per owner order, wt-P4-6b removed, chain-91 mementos kept.
- **STILL-OPEN AT CLOSURE (disclosed, honest-OPEN — PLAN-AUDIT-1213):** 42 Phase-6 BO buckets never landed, zero ledger rows across all buckets [G14-F1]; 6 prereq steps never landed-as-record — P1-15-CLOSE (precondition now TRUE on disk, step unexecuted), CC2-PANES, PD-TRACKER-animation, PD-TRACKER-forms, P5-2 (DISK-LANDED / RECORD-UNLANDED — zero carrier rows), P5-3 [G14-F2/F3]; wt-cif-9 DISPOSED-BY-DISK despite the plan's KEEP cell [G13-F5]; phlix OWNER-NEVER-TOUCH keep-list unrecorded in the E3 census [G12-F2]. Owner headline row: fund-vs-defer ruling owed on the BO wave.
- **Push posture:** the chain-19-91 era ran under the owner's push-authorized plan; master==origin at the closing anchor.
