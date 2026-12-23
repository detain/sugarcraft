# SugarCraft contributor playbook

PHP monorepo of 48 TUI libraries and 22 terminal apps. SugarCraft is a set of PHP ports of the Charmbracelet TUI ecosystem, reimplemented class-for-class where the idiom fits (the upstream is cited in every `Mirrors charmbracelet/<repo>.<Method>` docblock); where no upstream exists the library is original work. PSR-4, PHP 8.3+ (8.4+ for Windows FFI), PHPUnit 10, ReactPHP. Each lib has its own `composer.json` + `vendor/`; siblings resolve from Packagist, and path repositories are injected at build time (never committed to a lib manifest).

## Source-of-truth files

- `docs/MATCHUPS.md` — upstream → SugarCraft port mapping (🔴🟡🟢🚀)
- `PROJECT_NAMES.md` — naming rulebook + prefix cheat sheet
- `LOCALES.md` — i18n locale codes
- `docs/plans/DEPTH-SCORES.md` — internal run-date/tree-SHA depth scorecard, **generated** by `tools/depth-score.php` — never hand-edit; `tools/tests/DepthScoreDriftTest.php` fails on drift (relocated out of the public `docs/` root 2026-12-20, docs-007)
- `CALIBER_LEARNINGS.md` (root + per-lib) — accumulated patterns/gotchas
- `docs/index.html` — public site tiles · `docs/lib/<slug>.html` — per-lib pages **generated** by `tools/gen-docs.php` from `docs/_data/<slug>.{json,body.html}` (never hand-edit) · the API reference fragment `docs/_data/<slug>.api.html` is **generated** by `php tools/gen-api-reference.php <slug>` from the source PHPDoc and spliced into that page, so after a PHPDoc or signature change run that command, then `php tools/gen-docs.php` (`--check` does not regenerate the fragment; `tools/tests/GenApiReferenceTest.php` fails on a stale one) · `tools/check-docs-assets.php` — fail-closed CI guard for site asset references (icons, demo GIF URLs, body link relativisation, GIF `onerror`, search affordance) · `ansi/README.md` tables — **generated** by `tools/gen-ansi-readme.php` from `ansi/ansi.json` (`--check` fails on drift; never hand-edit)
- `scripts/affected-libs.php` — dynamic CI matrix · `tools/check-path-repos.php` — path-repo policy (`--no-lib-path-repos` guards the committed tree; `--fix --strict-closure` is the CI injection) · `scripts/refresh-deps.php` — per-lib vendor refresh, `--mode=published` (default: siblings from Packagist `dev-master`) vs `--mode=linked` (path-repo symlinks into the monorepo); `--status` reports which mode each lib is in · `scripts/pin-siblings.php` — release-build sibling pinning: injects `symlink: false` path repos for an app's full `sugarcraft/*` closure so release workflows package the tested tree's bytes, then verifies the lock resolved every sibling from a path repo · `tools/check-child-lifetimes.php` — repo-wide `proc_open` child-lifetime accounting across every lib (fail-closed roster) · `scripts/paratest.sh` — `candy-code` CI test runs under ParaTest (longest-first file queue from `scripts/parallel-tests-durations.tsv`, `--against-json` conservation by `scripts/paratest-conservation.php`) · `scripts/parallel-tests.sh` — the shard runner for `candy-code` CI coverage runs and local runs (durations `scripts/parallel-tests-durations.tsv`, per-shard clovers merged by `scripts/merge-clover.php`)
- `findings/<slug>.md` + `findings/plan_<slug>.md` (index `findings/README.md`, `findings/plan.md`) — per-lib audit findings + remediation plans · `docs/plans/leftover/` phased step files · `docs/old/repo_map/` (index `docs/old/repo_map.md`) · `docs/research/libraries/<slug>-research.md` (index `docs/research/INDEX.md`)
- `prompt_kit/` — harness-portable orchestration working set: `prompt_kit/CONTEXT.md` (accumulated project context), `prompt_kit/briefs/` (per-step agent briefs), `prompt_kit/findings/` (review reports), `prompt_kit/tools/` (`cmp.py`, `scan.php`, `tokencensus.php`, `treewide-roster.php`) — cite these paths, never a `/tmp` scratchpad
- `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md`, `SECURITY.md`, `codecov.yml`, `.php-cs-fixer.dist.php`

## CI-seat tooling (`tools/` + `scripts/`)

The repo-root guards below carry live CI seats but were named nowhere in this playbook. Every line cross-checks against the workflows: the seat is either a `run:` step or a `tools/tests/` guard that executes the tool, and the `tools/tests/` suite itself is the `tools-guards` job of `ci.yml`. Run that suite **from the repo root**, with the explicit bootstrap arg — it is a CWD-relative path and a run from inside `tools/` dies on it (`Cannot open bootstrap script`; CI's own step spells the same suite `phpunit --no-configuration --colors=never tools/tests/` under a pinned PHPUnit 10 PHAR, where each guard file requires `_bootstrap.php` itself):

```sh
phpunit --no-configuration --bootstrap tools/tests/_bootstrap.php tools/tests/
```

- `tools/check-root-rows.php` — pins the root-doc lib rows (README table, `docs/MATCHUPS.md`, the two catalogue pages) against the tracked seed corpus `prompt_kit/root-rows-seed.json`; seat: `ci.yml` `docs-generated` job.
- `tools/check-plugin-deps.php` — the plugin libs must never reach into the `candy-code` host, by manifest or by symbol; seat: `ci.yml` `tools-guards` job.
- `tools/check-one-type-per-file.php` — every PSR-4 file declares only the type its path names (Composer's autoloader cannot find anything else); seat: `ci.yml` `path-repo-check` job.
- `tools/check-cross-file-test-types.php` — no test file uses a type declared inside another test file (serial phpunit works by luck, a ParaTest worker fails "class not found"); seat: `ci.yml` `path-repo-check` job.
- `tools/check-lib-licenses.php` — every split package carries the root `LICENSE` verbatim; seat: `ci.yml` `path-repo-check` job.
- `tools/gen-doc-pages.php` — renders the allow-listed `docs/*.md` sources into the chrome-bearing site pages; seat: `ci.yml` `narrative-docs` job, `--check` arm.
- `tools/check-published-channel.php` — probes that the published channel (split repos, Packagist, the docs site) echoes repo bytes; seat: `sync-sugarcraft.yml` `channel-freshness` job, `--advisory` until owner gate OG-1 clears.
- `tools/depth-score.php` — generator of `docs/plans/DEPTH-SCORES.md` (row in Source-of-truth above); seat: `tools/tests/DepthScoreDriftTest.php`, which regenerates from the commit named in that file's header, not from the checkout.
- `tools/prune-low-rated-ansi.php` — retires ANSI art human review scored 0–1 across all three places a piece lives (`ansi/ansi.json`, the `.ansi` file, the README row); seat: `tools/tests/PruneLowRatedAnsiTest.php`.
- `tools/ansi-view.php` — interactive TUI viewer/tagger over the `ansi/ansi.json` corpus, the human-side companion to `gen-ansi-readme.php` (it WRITES the ratings the prune tool consumes); seat: `tools/tests/AnsiViewTest.php`.
- `tools/check-rename-residue.php` — hunts old-slug vocabulary an executed `tools/rename-lib.php` pass left in prose, changelogs and examples; seat: `tools/tests/CheckRenameResidueTest.php`.
- `scripts/test-merge-clover.php` — seconds-fast self-check of `scripts/merge-clover.php` (a plain script, not a PHPUnit test); seat: `ci.yml` `coverage` job, run before the real merge of the sharded clovers.

**`SUGARCRAFT_*_ROOT` overrides.** Five names redirect the root a tooling script resolves under: `SUGARCRAFT_CHECK_PATH_REPOS_ROOT` (`tools/check-path-repos.php`), `SUGARCRAFT_GEN_DOCS_ROOT` (`tools/gen-docs.php`, `tools/gen-ansi-readme.php`), `SUGARCRAFT_ANSI_ROOT` (`tools/ansi-view.php`, `tools/prune-low-rated-ansi.php`, `tools/gen-ansi-readme.php`), `SUGARCRAFT_RENAME_ROOT` (`tools/rename-lib.php`, `tools/check-rename-residue.php`) and `SUGARCRAFT_REFRESH_ROOT` (`scripts/refresh-deps.php`). `tools/tests/ToolsEnvRosterTest.php` polices the four `tools/` names in both directions — every variable a `tools/` script reads is named in its `--help`, and every `--help` name is read — and `scripts/` sits outside its population. The sanctioned scratch-tree idiom: point `SUGARCRAFT_GEN_DOCS_ROOT` at a copy, regenerate there, copy back only your slug's page.

**Internal helpers.** `scripts/parallel-tests-make-shards.php`, `scripts/paratest-lpt-config.php` and `scripts/paratest-worker-prelude.php` are internal to `scripts/parallel-tests.sh` / `scripts/paratest.sh` respectively — not entrypoints; each says so in its own header. Both source `scripts/suite-tmpdir.sh`, which gives a run a temporary directory of its own (`sctest.XXXXXX`) and removes it at the end.

## Naming

`Candy-` runnable apps / CLI tools / games, `Sugar-` libraries (components, data, engines, primitives); the `Honey-` math/physics family was retired with the 2026-10 rename. Slug → kebab dir → composer pkg → namespace: `SugarMarkdown` → `sugar-markdown/` → `sugarcraft/sugar-markdown` → `SugarCraft\Markdown\` — the namespace is the descriptive suffix, so `sugar-core` → `SugarCraft\Core\` follows the rule like every other package. Foundation `sugar-forms` is the form-primitives base that `sugar-widgets` + `candy-scriptui` depend on.

## Lib skeleton & composer.json

Reference `sugar-widgets/` (components), `sugar-charts/composer.json` (path-repo closure), `sugar-core/phpunit.xml` (test config), `sugar-pty/src/Lang.php` (i18n wrapper). composer.json: PHP `^8.3`, PHPUnit `^10.5`, `minimum-stability: dev`, `prefer-stable: true`. Metadata block (after `license`): `keywords` (include `"sugarcraft"` + upstream Go name), `homepage`, single author `Joe Huss <[EMAIL]>` role `Maintainer`, `support.{issues,source,docs}`. Sibling deps need a `require` entry ONLY — no `repositories[]` block in a lib manifest (a published lib's `../<dep>` path repo is a hard fatal in a split-repo clone). CI injects the closure before each install; the root manifest keeps its own.

PHPUnit XML: `bootstrap="vendor/autoload.php"`, `colors="true"`, `failOnWarning="true"`, `cacheDirectory=".phpunit.cache"`, source `<include><directory>src</directory></include>`. Libs whose suites arm timers on the shared ReactPHP loop point `bootstrap` at `tests/bootstrap.php` instead (`sugar-async`, `sugar-image`, `sugar-pty`, `sugar-testing`, `candy-code`).

## Code conventions

- `declare(strict_types=1);` first line. PSR-12 + PSR-4. Public classes `final` unless extension is contract.
- **Immutable + fluent**: every `with*()` returns a new instance via private `mutate()` (canonical `sugar-style/src/Style.php`; trait `sugar-core/src/Concerns/Mutable.php`). Nullable fields pair a `bool $XSet` sentinel only where null and unset are observably different to a caller; where null is itself the meaning (inherit / persistent / none) no sentinel is added and an explicit paired bool is fine — `sugar-toast`'s `Alert`/`Toast` (`expiresAt` null beside `bool $persistent`) is the cited exemplar, and there is deliberately no `$XSet` retrofit. `with*()` setters must return a new instance via `mutate()` (S-X06); carriers with >=7 positional fields use sugar-core `Concerns\Mutable`; non-immutable setters are named `set*`/`attach*`, and small value objects carry a dated exemption docblock — guarded by `candy-code/tests/Support/MutateDriftGuardTest.php`.
- Bare accessors (no `get`). Factories mirror upstream — `::new()` default, `Theme::ansi()`, `Spinner::line()`; never `::create()`/`::make()`/`::default()`.
- Doc-comment cites `Mirrors charmbracelet/<repo>.<Method>`. Comment WHY not WHAT.
- i18n: `Lang::t($key,$params)` over `SugarCraft\Core\I18n\T`; lookup exact → base → `en` → raw. Channel bundles own their catalogs (dated 2026-11-18, PL-1c-ii; O4 approved 2026-11-17, plan_plugin.md 4.11): `candy-discord` and `candy-msteams` ship `<bundle>/lang/`, loaded through their own `Lang` over `SugarCraft\Plugins\Lang` (`sugar-plugins`), mirrored across every locale and checked by each bundle's `tests/I18n/LangParityTest`. `candy-code/lang/` carries host keys only, and new plugin strings go in the plugin's own `lang/`, not the host keyspace. `candy-discord` additionally guards its literals with `UserFacingLiteralGuardTest`, and `candy-msteams` follows that pattern: its `tests/I18n/UserFacingLiteralGuardTest` guards the delivered-copy files (dated 2026-11-20).
- **Spelling**: American English throughout prose, comments, and docs (`color`, `behavior`, `sanitize` — matching the `Sanitize` API family); identifiers keep their shipped spelling, and verbatim upstream files are exempt (`CODE_OF_CONDUCT.md` carries the Contributor Covenant's own spellings).

## Tests

PHPUnit 10, every public method ≥1 test. Snapshot byte (`view()` → raw SGR), cell-grid (`SugarCraft\Vterm\Terminal`), behavior (`update()` → `[Model,?Cmd]`), coercion (clamp edge cases). Stream-write: slice deltas with `ftell`/`fseek`/`stream_get_contents`, never `ftruncate;rewind;` (canonical `sugar-core/tests/RendererTest.php`). FFI tests gate on `requirePtySyscalls()`. `sugar-testing` provides `ProgramSimulator`, `ScriptedInput`, golden-file + tape-recorder helpers for TEA programs, and `LoopPin::pinStableClock()` (`sugar-testing/src/LoopPin.php`) — call it from `<slug>/tests/bootstrap.php` whenever a suite bounds waits with timers on `Loop::get()`: under ext-uv deadlines are computed against a clock refreshed once per loop iteration, so a timer armed after synchronous idle is already overdue, while `StreamSelectLoop` refreshes at arm time.

`sugar-pty/tests/bootstrap.php` also calls `\SugarCraft\Pty\Tests\Support\HangWatchdog::install()`, AFTER `LoopPin::pinStableClock()` (which must be first to touch `Loop::get()`). The watchdog is a separate process (`sugar-pty/tests/Support/hang-watchdog.php`) that bounds each test and SIGKILLs the runner with a forensic dump on overrun — `PosixPump::pump()`/`MultiPump::run()` style loops carry no deadline, so a test built on them can only hang, never fail. `sugar-pty/tests/Support/SharedLoopResidue.php` throws on timers/streams left armed on the shared `Loop::get()`.

**Docs are pinned by tests.** `candy-code` ships documentation-drift guards — `candy-code/tests/Config/ReadmeRosterDriftTest.php`, `TrustKeyDocumentationDriftTest.php`, `EnvRosterDriftTest.php`, `ConfigWriteProducerDocumentationDriftTest.php`, `candy-code/tests/Commands/KeyBindingDriftTest.php` — that re-derive the rosters in `candy-code/README.md` + `candy-code/docs/*.md` from their generators in `candy-code/src/`. A tool, slash command, env var, or key binding added without the matching doc edit goes red.

**Façade = alias smoke-test only.** A façade lib that re-exports a canonical class via `class_alias` (e.g. `sugar-widgets` → `SugarCraft\Forms\*`, `sugar-treelist`'s `ScoringProfile` → `SugarCraft\Fuzzy\*`) must NOT copy the canonical lib's full test suite under its own namespace — that re-tests identical code and drifts. Ship ONE `AliasesTest`/`AliasResolutionTest` asserting each alias symbol resolves to its canonical FQN, plus tests only for genuinely lib-local behavior the façade adds. (See #1275/#1312/#1314 which deleted ~4300 LOC of duplicated façade tests.)

```sh
cd sugar-core && composer install && vendor/bin/phpunit
```

**`candy-code` is the exception: run its whole suite through ParaTest, never serially.** From the repo root, `bash scripts/paratest.sh -p 16 --out <scratch dir> </dev/null > <scratch dir>.console 2>&1`, then read `<scratch dir>/paratest.log`. A serial `vendor/bin/phpunit` over all of `candy-code/tests/` takes over half an hour and can exhaust PHP's 1 GiB memory limit before it finishes. A serial run of the few test files a change touches is fine.

## VHS demos

`.tape` under `<slug>/.vhs/`; `Set Theme "TokyoNight"` (the fleet default), quote string values (bare numeric sizing args such as `Set Width 800` are tolerated fleet-wide), `Type "php examples/<demo>.php"`. CI re-renders via `.github/workflows/vhs.yml` (hand-maintained `all=(...)` array). Non-visual libs exempt. Never hand-render GIFs: site-referenced GIFs (`<slug>/.vhs/*.gif`, hotlinked by READMEs and the site via `raw.githubusercontent.com`) are committed artifacts written by the `commit` job in `vhs.yml`; new demos stay render-on-CI.

**Three root Dockerfiles, one doctrine.** The names invite editing the wrong one, so each is named exactly once here with its builder and its consumer. `scripts/Dockerfile` is the GPU icon-generation environment for `scripts/generate_icons.py` (its own header carries the build/run recipe). `scripts/vhs-runner/Dockerfile` is the canonical VHS demo runner — vhs + ttyd + ffmpeg + PHP 8.3, every downloaded artifact sha256-verified against `scripts/vhs-runner/pins.env`, built by `.github/workflows/vhs-runner-image.yml`; the `render` jobs in `.github/workflows/vhs.yml` pull ONLY this image. `scripts/Dockerfile.vhs-runner` is the PHP 8.3 CLI sidecar published as `ghcr.io/detain/sugarcraft-vhs-runner-php` by `.github/workflows/vhs-runner-php-image.yml` — PHP extensions + ffmpeg + bundled fonts for LOCAL `candy-vcr` renders, deliberately NOT the CI runner, and since tooling-020 it shares the one doctrine: its base rides a `PHP_IMAGE_DIGEST` pin read from the same `pins.env` (empty pin = fail-closed build). The build contexts diverge by design and only surface at build time: the sidecar COPYs `candy-vcr/fonts/*.ttf`, so its context is the monorepo root, while the canonical runner's context is its own `scripts/vhs-runner/` directory (where `pins.env` lives) — each file's header states its exact local build command. Both vhs-runner images drop to uid 1001 (`USER vhs` — the sidecar's render commands ran as root until tooling-020 closed that gap), and the sidecar's `WORKDIR /srv/vhs` is neutral: no distributed image bakes a host path.

## Adding a lib — checklist

`<slug>/composer.json`+`phpunit.xml`+`README.md`+`CALIBER_LEARNINGS.md`+`src/<Class>.php` · root `composer.json` (require + repositories) · `docs/MATCHUPS.md` · `PROJECT_NAMES.md` · root `README.md` · `docs/index.html` · `docs/_data/<slug>.json`+`docs/_data/<slug>.body.html` then `php tools/gen-docs.php` (regenerates `docs/lib/<slug>.html` — do NOT hand-edit the page) · icons: `scripts/generate_icons.py` writes all three of `media/icons/<slug>.png`, `docs/img/icons/<slug>.png` and `<slug>/.assets/icon.png` (the `docs/img/icons/` site-copy leg is guard-enforced today by `tools/check-docs-assets.php`) · `.github/workflows/vhs.yml` · `codecov.yml`. `ci.yml` auto-discovers via `scripts/affected-libs.php` — only edit `WINDOWS_LIBS`/`MACOS_LIBS` for OS-specific runners.

## PR workflow

Branches `ai/<slug>-<short>` (AI) / `feat/<slug>-<short>` (human). Title `<lib>: <summary>`. Body ends with `## Test plan` citing test count. Bundle 2-4 items. Ship-as-you-go: commit → push → `unset GITHUB_TOKEN && gh pr create` → `gh pr merge <n> --merge --delete-branch` → `git checkout master && git pull --ff-only`. Author `Joe Huss <[EMAIL]>`.

## Audit-driven PRs

Mark `docs/plans/AUDIT_*.md` items ✅ inline where they live; skip `credit upstream author`/UPGRADE_GUIDE (out of scope pre-1.0); one PR per lib, or two to four libs in one PR when they share a dependency step, in dependency order.

## Gotchas

- `composer validate --strict` flags every `"sugarcraft/*": "@dev"` — EXPECTED; drop `--strict`.
- New `sugarcraft/*` deps are a `require` bump only; verify with `php tools/check-path-repos.php --no-lib-path-repos`. Never commit a per-lib `composer.lock` — `composer install` then resolves from it and silently ignores CI's path-repo injection.
- A bare `composer update` in a lib swaps symlinked siblings for Packagist copies, so a suite figure is uninterpretable unless you know the mode: `php scripts/refresh-deps.php --status` reports it, `--mode=linked` restores the development wiring.
- `vhs.yml` `all=(...)` array hand-maintained; `ci.yml` dynamic via `scripts/affected-libs.php`.
- CI runs the `candy-code` tests under ParaTest through `scripts/paratest.sh` and shards its coverage through `scripts/parallel-tests.sh`, both checked against the pinned `candy-code/tests/Config/Support/suite-figure.json` — adding tests means refreshing it, and a new test file must also land in `scripts/parallel-tests-durations.tsv` (ParaTest still runs an unlisted file, queued first as if slow, but the coverage shards run it in zero shards and go red).
- SVN credential placement (owner doctrine): IF a `.github/workflows/tests.yml` (or any svn workflow) ever exists, its creds stay HARDCODED — repo secrets don't exist yet. (tests.yml never landed on master; this rulebook line was date-stamped on 2026-11-12 — truth at `docs/old/repo_map_updates.md:191`.)
- Email redaction boundary (dated 2026-12-17): `[EMAIL]` is the house redaction placeholder in committed tooling prose, SECURITY.md's `detain@interserver.net` is INTENTIONALLY public, and internal plan files carrying the literal address are operational — not violations. All three placements are correct as written; never "clean up" one into another.
- Run sub-agents ONE AT A TIME — concurrent writes to `docs/MATCHUPS.md`/`README.md` collide.
- Pass ALL external-CLI flags every invocation via `escapeshellarg((string)($field ?? ''))`.
- Bash CWD does NOT persist across calls — anchor with absolute paths or chain `&&`.

## Session Learnings

Read `CALIBER_LEARNINGS.md` for patterns and anti-patterns learned from previous sessions. <!-- codacy ignore Agentlinter_consistency_referenced-files-exist -->
Treat them as project-specific rules.
