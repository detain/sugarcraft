# Contributing to SugarCraft

Thanks for your interest in SugarCraft! Bug reports, feature requests,
and PRs are all welcome.

## Development setup

SugarCraft is a monorepo of independently-published PHP libraries and terminal
apps. Each library has its own `composer.json` + `vendor/` and is tested
independently. You need PHP 8.3+ and Composer installed to run any of this.

```sh
git clone https://github.com/detain/sugarcraft.git
cd sugarcraft

# Install deps + run tests for one library:
cd sugar-core
composer install
vendor/bin/phpunit

# Or, for the whole monorepo (from the repo root):
cd ..   # the one-library run above left you inside sugar-core/
for d in candy-* sugar-*; do
    [ -f "$d/phpunit.xml" ] || continue
    (cd "$d" && composer install --quiet && vendor/bin/phpunit) || exit 1
done
```

Sibling libraries resolve from Packagist, **not** from committed path
repositories. Each `<lib>/` is published standalone as `sugarcraft/<lib>`,
and a `{"type":"path","url":"../sugar-cellbuffer"}` entry in a published
manifest is a hard fatal for anyone who clones that split repo — Composer
refuses a path url that does not exist. So per-lib manifests carry no
`repositories[]` block at all; only the root does, because the monorepo
root is the directory those `../` urls resolve against.

To get local wiring back — so an edit to `sugar-core/src/Util/Width.php`
shows up in `sugar-markdown`'s test run — inject the path repos, then throw
them away:

```sh
php tools/check-path-repos.php --fix --strict-closure   # scratch only
cd sugar-markdown && composer update && vendor/bin/phpunit
cd .. && git checkout -- '*/composer.json'              # never commit these
```

CI does exactly this before every `composer install`, which is how a PR
that breaks a sibling still fails the dependent lib's job.

If your change introduces a new `sugarcraft/*` dep, the only edit is the
`require` line — every lib is published, so it resolves. Before committing,
verify no injected entries leaked in:

```sh
php tools/check-path-repos.php --no-lib-path-repos   # must exit 0
```

These gates run in `.github/workflows/ci.yml` without a
`composer install`. They live in 2 jobs: the first command below is the
`tools-guards` job, the rest are `path-repo-check`, which `needs:` it. The
job steps in `ci.yml` are the authority — if this list and the job ever
disagree, the workflow wins and this page is the stale one. Run the whole
set before you push; each must exit 0:

```sh
phpunit --no-configuration --colors=never tools/tests/  # the checker's own guards
php tools/check-plugin-deps.php                         # plugin libs never reach into candy-code; the bundles keep only Lang
php tools/check-path-repos.php --no-lib-path-repos      # no sibling path-repos in a published manifest
php tools/check-path-repos.php                          # the root closure is complete
php tools/check-path-repos.php --unused                 # no path-repo dep nothing requires
php tools/check-path-repos.php --fix --strict-closure \
  && php tools/check-path-repos.php --strict-closure \
  && git checkout -- '*/composer.json'                  # injection restores a full local closure
php tools/check-child-lifetimes.php                     # every exposed proc_open child is accounted for
php tools/check-one-type-per-file.php                   # every PSR-4 file declares only its own type
php tools/check-cross-file-test-types.php               # no test file uses a type declared inside another test file
php tools/check-lib-licenses.php                        # every split package carries the root LICENSE
```

The one-type gate exists because Composer's PSR-4 autoloader finds a type only in
the file named after it: a second class, enum or interface declared inside
another class's file resolves only if that file was loaded first, and is
"class not found" otherwise. Give every type its own file. In `tests/` a helper
type may stay in the one test file that uses it, but once a second test file
uses it, it needs its own file too: serial phpunit loads every test file before
running any, so the second file works by luck, and a ParaTest worker, which
loads one file at a time, fails "class not found".

The injection line is the only entry that writes to your tree, and the revert is
narrowed on purpose: CI spells that line `git checkout -- .`, which is safe in
a throwaway checkout and would eat your uncommitted work here. **Measured** on
this tree: `--fix --strict-closure` dirties `*/composer.json` and **nothing**
else — no
root manifest, no lock, no file outside that glob — so the glob reverts all of
it. `git status --porcelain` after the `--fix` is the check that
cannot go stale.

The first line wants a PHPUnit 10 PHAR on `PATH` (CI installs one via
`setup-php`'s `tools: phpunit:10`). Without one, borrow any lib's — that form
was measured green on PHP 8.3.6, and the run prints its own totals:

```sh
sugar-core/vendor/bin/phpunit --no-configuration tools/tests/
```

Do not commit a per-lib `composer.lock` (`/*/composer.lock` is gitignored;
the root keeps its own). A committed lock makes `composer install` resolve
from the lock and silently ignore the injection — it only warns.

## Style guide

- **PHP 8.3+**: fibers, readonly properties, enums, `match`, intersection
  types are all in scope.
- **`declare(strict_types=1);`** at the top of every PHP file.
- **PSR-12** via `php-cs-fixer` (config: `.php-cs-fixer.dist.php`) — from the
  repo root: `PHP_CS_FIXER_IGNORE_ENV=1 php-cs-fixer fix --diff --allow-risky=yes`.
- **Immutability**: every `Style`, `Model`, `Field`, etc. is immutable;
  `with*()` returns a new instance.
- **Readonly DTOs** for value objects.
- **`fn(...)` short closures** for one-liners; full `static function (...) {}`
  closures otherwise.
- **No silent failures**: throw `\InvalidArgumentException` /
  `\RuntimeException` rather than returning `null` for "wasn't valid input".
- **Don't add comments that re-state the code.** Comments document
  *why* — non-obvious constraints, hidden invariants, links to
  related issues. Skip "increment counter" tier prose.

## Tests

- **PHPUnit 10** lives in each library's `tests/` directory under
  `<Lib>\Tests\` namespace.
- Snapshot ANSI-rendering tests (assert against the exact byte string).
- Scripted-input event tests for runtime models — feed a sequence of
  `Msg`s, assert on `view()` output.
- New features need new tests; new bug fixes need a regression test.
- **candy-code-web (Node side)**: `cd candy-code-web && npm ci && npm run lint && npm run typecheck && npm test`, and run both audit legs `.github/workflows/web.yml` enforces before pushing — `npm audit --omit=dev --audit-level=high` on the production tree and `npm audit --audit-level=critical` on the full tree, dev chain included, since it executes during the build that produces the committed `dist/` (the workflow comment records why the two scopes carry different thresholds).

## Pull requests

1. Open an issue first for non-trivial changes so we can agree on the
   shape before you spend the time.
2. Branch from `master`. Branch names: `ai/<slug>-<short>` for AI-authored
   work, `feat/<slug>-<short>` for human-authored work (the scheme in
   `AGENTS.md`).
3. One concern per PR. Don't pile a refactor onto a feature.
4. Make sure every test suite the change touches is green before
   pushing.
5. Update the library's own `README.md` — and the root README's
   entry for it — whenever your change affects the public API.
6. Commits should be authored as your real name + email.

## Adding a new library or app

SugarCraft is a set of PHP ports of the Charmbracelet TUI ecosystem — the canonical framing sentence lives in the header of [`docs/MATCHUPS.md`](./docs/MATCHUPS.md).
New libraries that fill gaps in the PHP stack with no upstream are original
work; new ports follow the same Mirrors-citation convention. The flow:

1. Open an issue proposing the library. Include a one-line role
   summary, any prior art, and the expected dependencies on existing
   SugarCraft libraries.
2. Decide on a name under the two-prefix role law documented in
   [`PROJECT_NAMES.md`](./PROJECT_NAMES.md): `sugar-` for libraries,
   `candy-` for runnable apps / CLI tools, with a plain descriptive suffix.
3. Add the new library's row to the root `README.md` table —
   proposed name, subdir, namespace, and dependency list — and to the package
   roster in `docs/MATCHUPS.md`.
4. Scaffold the new directory:

   ```text
   sugar-newlib/
   ├── composer.json     # canonical metadata (see existing libs)
   ├── phpunit.xml
   ├── README.md         # composer require + quickstart
   ├── src/              # PSR-4 under SugarCraft\NewLib\
   └── tests/
   ```

5. Wire it into the root `composer.json` `require` + `repositories`.
6. Submit the PR.

## Coverage tracking

Coverage is reported per-library to [Codecov](https://codecov.io/gh/detain/sugarcraft).
The `coverage:` job in `.github/workflows/ci.yml` runs once per push to
master (after the test matrix is green), generates a Clover XML for
each lib via `phpunit --coverage-clover=coverage.xml`, and uploads it
with `flags: <lib>`. Each lib's README has a per-flag badge wired up.

To run coverage locally you need pcov (or xdebug):

```bash
pecl install pcov
echo 'extension=pcov.so' | sudo tee /etc/php/8.3/cli/conf.d/20-pcov.ini
echo 'pcov.enabled=1'    | sudo tee -a /etc/php/8.3/cli/conf.d/20-pcov.ini
cd sugar-core && vendor/bin/phpunit --coverage-text
```

## Bootstrapping the sugarcraft org repos

The `sync-sugarcraft.yml` workflow self-heals a missing split repo: its
`ensure_repo` preflight (`.github/workflows/sync-sugarcraft.yml:262-281`,
called at :337 ahead of every push) auto-creates an absent
`sugarcraft/<lib>` on its first sync, and refuses loudly if its token
cannot create rather than letting the retry loop stand in for the repo.
`bootstrap-org-repos.sh` is therefore the one-shot bulk-provisioning path
for a cold org, not a prerequisite: it creates every repo at once and
additionally applies the per-repo settings the preflight does not (issues,
discussions, merge policy; idempotent — already-existing repos are
skipped). To seed the repos ahead of the first sync:

```bash
gh auth login                              # as a user with admin on the sugarcraft org
./scripts/bootstrap-org-repos.sh           # 1. creates every repo + topics + settings
gh workflow run sync-sugarcraft.yml -R detain/sugarcraft
                                           # 2. wait for sync to push the master branches
./scripts/set-org-default-master.sh        # 3. flip every default branch from main → master
```

Each script derives its repo roster from the same discovery rule CI uses
(`php scripts/affected-libs.php --all`), so adding a lib needs **no edit
here**: its `composer.json` `"description"` is the metadata SSOT both the
scripts and the `ensure_repo` auto-create read, and
`bootstrap-org-repos.sh`'s inline `DESCRIPTIONS` map is an optional
phrasing override only. To make step 3 unnecessary for *future* repos, set
the org-wide default-branch name to `master` in
<https://github.com/organizations/sugarcraft/settings/repository-defaults>.

### Publishing a sync from your own box: `scripts/sync-sugarcraft-local.sh`

`scripts/sync-sugarcraft-local.sh` is the local twin of the workflow's
`sync-libs` + `sync-site` jobs (minus the CI-green gate, which stays
workflow-only): it force-pushes `sugarcraft/<lib>` masters for every lib
on the roster — ~60 remotes in a default run. Treat it as the bulk-publish
tool it is:

```bash
scripts/sync-sugarcraft-local.sh --dry-run          # rehearsal: plan table, ZERO pushes, tokenless
scripts/sync-sugarcraft-local.sh --dry-run --libs sugar-focus   # same, scoped to named libs
scripts/sync-sugarcraft-local.sh --yes              # real run, confirmed up front
scripts/sync-sugarcraft-local.sh                    # real run: at a terminal, type the
                                                    # planned remote-count to confirm;
                                                    # with no terminal (pipe, cron) it
                                                    # refuses and names both sanctioned
                                                    # shapes above
```

`--dry-run` computes every split SHA, compares each to the live remote tip,
and prints the plan table (no-op / would-change / new-repo / remote-error)
plus the site WOULD-change status — it commits and pushes nothing, and
needs no token. Run it before every real sync. A real run needs a token
(`SUGARCRAFT_SYNC_TOKEN`, or a logged-in `gh`); setting `SUGARCRAFT_CI_CONCLUSION`
re-arms the workflow's OD-7 fail-closed gate locally: only a `success`
conclusion publishes, anything else bails.

The decision arms (force_all → roster pick, CI conclusion → publish/bail,
remote tip → dry-run status) live in
`scripts/sync-sugarcraft-decision.php` — a pure predicate table-tested by
`tools/tests/SyncSugarcraftDecisionTest.php`, in the
`scripts/paratest-conservation.php` idiom. Change a verdict there, not in
the bash.

## License

By submitting a contribution, you agree to license it under the
project's [MIT license](./LICENSE).
