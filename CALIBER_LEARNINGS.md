# Caliber Learnings

Accumulated patterns and anti-patterns from development sessions.
Auto-managed by [caliber](https://github.com/caliber-ai-org/ai-setup) — do not edit manually.

- **[gotcha]** Do not use `$prevField > 0.0` to mean "initialized" on a `round(microtime(true) - $start, 3)` value, because the first event can legitimately be 0.0. Use a separate `bool $hasPriorEvent`. Canonical: `candy-vcr/src/Recorder.php::writeEvent()`.
- **[pattern]** TTY safety net for raw-mode CLIs:
  - `register_shutdown_function` plus `pcntl_signal(SIGTERM/SIGHUP)` with `pcntl_async_signals(true)`.
  - Keep the Termios snapshot in a STATIC property.
  - Drop a `sys_get_temp_dir().'/<cmd>-rescue.<pid>'` marker holding `posix_ttyname(STDIN)`.
  - Handlers must be signal-safe and idempotent.
  - Canonical: `candy-vcr/src/Cli/RecordCommand.php`.
- **[gotcha]** In `tearDown()`, reset ALL static properties through Reflection when testing static class state. PHPUnit order is not source order, so a leaked snapshot breaks the next test.
- **[pattern]** PTY-real tests skip cleanly through a `requirePtySyscalls()` preamble that checks:
  - not Windows;
  - `ext-ffi`;
  - `/dev/ptmx` is readable and writable;
  - `ext-pcntl` when `controllingTerminal: true`;
  - the child binary is executable (fall back to `command -v vim` for interactive children).
- **[gotcha]** Real-PTY tests whose child sleeps between outputs need a stdin that does not hit EOF. `/dev/null` hits EOF at once, and `stdinEofGraceSec` then closes the master. Use `stream_socket_pair()`, keep both ends open, and close both in `finally`.
- **[convention]** `sugar-vterm` `Screen` and `Buffer` expose dimensions as public readonly PROPERTIES: `$screen->cols`/`$screen->rows`, not methods.
- **[pattern]** Pump-overhead microbench:
  - one untimed warmup, then N=5 timed iterations;
  - take the MEDIAN;
  - assert `(median_with - median_without)/median_without ≤ budget`, with a CI budget of 5%.
  - Canonical: `candy-vcr/tests/Integration/ShirleyOverheadTest.php`.
- **[fix]** A stale `dev-ai/<old-branch>` pin in a consuming lib's `composer.lock` shows up in CI as `Interface … not found`. On a new branch:
  1. `composer update sugarcraft/<dep>`
  2. `sed -i 's|dev-ai/<branch>|dev-master|g' <lib>/composer.lock`
  3. Run `composer validate` and the full phpunit suite.
  4. Commit.
- **[gotcha]** A class-not-found error on a freshly merged master commit has one of two causes:
  - a stale lock pin: `grep -A1 '"name": "sugarcraft/<dep>"' <lib>/composer.lock`;
  - an `actions/cache` `restore-keys:` partial restore that overwrites the committed lock. Fix this one by bumping the cache-key `vN`.
- **[convention]** When bumping CI cache keys in `.github/workflows/ci.yml`, bump EVERY `-vN-` key together (`lock-cov`, `vendor`, `vendor-cov`, `vendor-stan`, `vendor-win`, `vendor-mac`). List them with `grep -n 'cov-v\|vendor-v\|key: lock-'`.
- **[pattern]** Two-step CI lock and cache fix: the first PR fixes the lock pin. Only if master CI still fails the same way, ship a second PR that bumps the cache key. Do not bundle the two.
- **[gotcha]** `gh run view <id> --log-failed | grep -E '(FAIL|Error|Tests:)'` often returns nothing because PHPUnit fatals lack those tokens. Use `grep -B1 -A6 'inside PHPUnit'` or `--log-failed 2>&1 | tail -80`.
- **[gotcha]** `gh run list --workflow=ci.yml --branch=master --limit=1` returns the newest run in any state. Use `--status=success` to confirm green.
- **[pattern]** Summarize a CI run: `gh run view <id> --json conclusion,jobs | python3 -c "import sys,json; d=json.load(sys.stdin); jobs=d['jobs']; fail=[j['name'] for j in jobs if j['conclusion']=='failure']; print('overall',d['conclusion'],len(jobs)-len(fail),'pass /',len(fail),'fail'); [print(' FAIL:',n) for n in fail]"`.
- **[pattern]** Drive vim deterministically:
  - spawn with `-N -u NONE -i NONE <scratch>`;
  - preload the whole keystroke script onto a `stream_socket_pair()` before `RecordCommand::run()`;
  - accept exit code 0 or 1.
  - Canonical: `candy-vcr/tests/Integration/ShirleyVimTest.php`.
- **[pattern]** Supervisor-driven multi-agent refactor:
  - The supervisor reads only `docs/old/repo_map_supervisor.md`, the current step file and `docs/old/repo_map_updates.md`. It never reads source.
  - Every subagent gets the step file, its role file and the scratchpad contents.
  - Halt on any `BLOCKING:` line.
- **[gotcha]** `docs/old/repo_map_step_*.md` may carry stale acceptance counts. Check them against `ls docs/old/repo_map_step_*.md | wc -l`, note any difference in `repo_map_updates.md`, and proceed.
- **[convention:ansi16-canon]** `SugarCraft\Core\Util\Color::ANSI16_RGB` is the single source of truth for the ANSI-16 palette (white = `#E5E5E5`). Libs mapping SGR 30–37/40–47/90–97/100–107 must index it, never redeclare it, and ship an `Ansi16TableParityTest` tripwire.
- **[convention:vt-line-rendition]** sugar-vterm line renditions:
  - `ESC #3/#4/#5/#6` stamp the row with `Rendition`.
  - DECDWL makes the next glyph two columns wide.
  - DECALN (`ESC # 8`) CLEARS per-cell renditions, and DECSTR PRESERVES them.
  - `Parser\RendererHandler` routes `escDispatch` into `CsiHandlerImpl`.
- **[convention:subparams-push]** Colon sub-parameters are PUSHED. `SubparamsAwareHandler::setSubparams()` is called right before `csiDispatch()`/`dcsDispatch()` and never before esc/osc/sosPmApc. Never cache the list across a dispatch. The pull crutches are retired, so a plain wrapper around a capable handler must implement and forward the call itself.
- **[pattern:vt-async-feed]**
  - `Terminal::feedAsync()` resolves with the pending-response bytes.
  - `feedStream()` settles exactly once and detaches, even when something throws.
  - The React deps are require lines only.
  - Async tests pump the loop with a bound, not sleeps, with `LoopPin::pinStableClock()` first.
  - The grid is one immutable `Buffer` with no mutating `set()`.
- **[gotcha:cp-al-hardlinks]** In `cp -al` workdir fleets, in-place writes (`sed -i`, rewriting editors) go through the hardlinks into every sibling tree.
  - De-hardlink the owned lib before editing: `find <lib> -type f -not -path '*/vendor/*' -print0 | xargs -0 -I{} sh -c 'cat "{}" > "{}.uh" && mv "{}.uh" "{}"'`.
  - NEVER run `scripts/refresh-deps.php` inside a `cp -al` tree.
  - Prove isolation with `ReflectionClass::getFileName()`.
- **[pattern:crush-figure-sharding]** `candy-code` CI conservation is one-directional: a LINKED-mode tree may report more assertions than a published-mode pin. Re-pin with `bash scripts/parallel-tests.sh 8 --durations scripts/parallel-tests-durations.tsv --against-json candy-code/tests/Config/Support/suite-figure.json`, and state the mode in the commit.
- **[gotcha:landings-race-probes]** An agent-reported SHA is a claim, not disk state.
  - Probe with `git cat-file` plus `merge-base --is-ancestor` in the same turn.
  - If the probe fails, resume the session and re-anchor before declaring the report fabricated.
  - Never write a launch into a ledger before its tool result exists.
- **[fix]** Adding or removing `candy-code` tests turns `ReadmeSuiteFigureDriftTest` red: `testReadmeHeadlineTestsFigureMatchesTheLiveEnumeration` and `testArtifactIsNotStaleAgainstTheLiveEnumeration` (e.g. `34013 is identical to 34114`). This is expected drift, not a regression. To refresh:
  1. Run the suite with `--log-junit`.
  2. From `candy-code/`, run `php tests/Config/Support/refresh-suite-figure.php <junit.xml>`.
  3. Update the README headline from the same run.
- **[gotcha]** `php scripts/refresh-deps.php --mode=linked --libs=<slug>` (scoped to one lib) rewrites `*/composer.json` manifests in place. Before staging, run `git checkout -- '*/composer.json'`, and check the real changes with `git status --porcelain | grep -v composer.json`. Otherwise injected path repos get committed.
- **[pattern]** `scripts/paratest.sh` takes `--lib <slug>` for any lib (default candy-code). Pass `-p 32 --out <scratch-dir> --print-failures < /dev/null > <scratch>/out 2>&1`. Failure details land in `<out-dir>/paratest.log` (`grep -nE '^[0-9]+\) '`), so inspect that log instead of re-running.
- **[env]** The full `sugar-image` phpunit suite (~3 min, about 1,870 tests) and a candy-code ParaTest run at K=32 (~3 min) both exceed the default 2-min Bash timeout. Pass `timeout: 600000`.
- **[pattern]** For multi-line mechanical source edits, use a `python3 - <<'EOF'` script that runs `assert s.count(old)==1, old` before each `s.replace(old,new)`. A stale anchor then fails loudly instead of silently doing nothing, as `sed` would. Batch several replacements across files in one script.
- **[pattern]** To assert bounded memory in a PHPUnit test (PHP 8.2+): `$before = memory_get_usage(); memory_reset_peak_usage(); <work>; $this->assertLessThan(N, memory_get_peak_usage() - $before)`. Canonical: `sugar-image/tests/PngPixelsVerifyTest.php::testTheStreamVerifyNeverHoldsTheFile`.
