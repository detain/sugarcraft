# candy-codetime-STEP-01 — Bind hasAnyHeartbeat to the probe's exact truth value

Commit: b5f67360fcb5001fcdd3bf4ad8ae5703d6288d06

## Design

`SqliteBackend::hasAnyHeartbeat()` (src/Storage/SqliteBackend.php:380) returned
`@$this->db->querySingle('SELECT 1 FROM heartbeats LIMIT 1') !== null`. Measured
the three shapes `querySingle` can answer on this exact statement:

- row present → `int(1)` → `!== null` true (correct by accident)
- empty table → `NULL` → `!== null` false (correct by accident)
- prepare/exec failure → `bool(false)` → `false !== null` **true** — the bug: a
  backend whose `heartbeats` table was dropped out from under its open handle
  claimed data it could not read, and the two `HeartbeatReader`
  implementations (this vs the file lane's stat-based probe at
  src/Store.php:669) disagreed observably at the dashboard's getting-started
  gate (src/Dashboard.php:269, Renderer.php:110-118).

Fix is the body's prescribed form:

    $probe = @$this->db->querySingle('SELECT 1 FROM heartbeats LIMIT 1');
    return $probe === 1;

The `@`-silence is kept and the WHY (both false-paths must answer "no
heartbeat") is stated in the method docblock, citing CT-S46. No signature
change; the public PHPDoc text changed, so the regen law ran:
`php tools/gen-api-reference.php candy-codetime` then `php tools/gen-docs.php`
— both rc=0, and `docs/_data/candy-codetime.api.html` +
`docs/lib/candy-codetime.html` came out **byte-identical** to HEAD
(`git status --porcelain` on the pair: empty), so nothing to stage there.

## Tests added

- `tests/Storage/SqliteBackendTest.php` —
  `testAProbeThatFailsToPrepareAnswersNoHeartbeat`: stored beat → true, then a
  saboteur connection `DROP TABLE heartbeats` (precedent: DashboardTest's
  swapped-out database) → the probe must answer false. The body's arms (a)
  empty→false and (b) row→true were already pinned by the existing
  `testTheEmptinessProbeFollowsTheRows`; arm (c) is the new test.
- `tests/DashboardTest.php` —
  `testTheSqliteSourceDrivesTheGettingStartedPane`: an empty sqlite-backed
  source paints the getting-started rows (`Nothing recorded yet` in the
  stripped view, `storeEmpty` true); after one inserted beat a reload clears
  the flag and the ordinary panes return.

## Gate figures

- Baseline: `OK (442 tests, 8825 assertions)`, rc=0.
- Final: `OK (444 tests, 8832 assertions)`, rc=0. No new test FILES; the
  figure moved via added arms inside the two existing files.

## Mutation result

Ran the three probe tests against the OLD `!== null` source before landing the
fix: `testAProbeThatFailsToPrepareAnswersNoHeartbeat` reddened
("Failed asserting that true is false", rc=1) while the empty/row arms stayed
green — exactly the body's predicted mutation signature (reverting to
`!== null` reddens the failure-shape pin). Post-fix the same tests are green
inside the full-suite gate.

## Files touched

- candy-codetime/src/Storage/SqliteBackend.php
- candy-codetime/tests/Storage/SqliteBackendTest.php
- candy-codetime/tests/DashboardTest.php
