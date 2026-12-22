<?php

declare(strict_types=1);

/**
 * review-board.php: the review pipeline's board CLI.
 *
 * One script owns every mechanical operation on the review-pipeline board
 * (`reviews/plan_review.queue.tsv`): selection, claiming, booking, release,
 * promotion and validation. Before it existed, every one of those was model
 * work: a single orchestrator session spent 882 Bash calls hand-rolling awk
 * over the board and 460 more grepping prereqs and locks out of a 2 MB plan,
 * and a hand-written selector let 14 of 40 seats through with unmet prereqs.
 * A script answers in a few hundred bytes of JSON and cannot drift.
 *
 * Every mutation is fail-closed: it takes an exclusive flock, copies the board
 * to `reviews/board-backups/` first, writes through tmp + rename so a reader
 * never sees half a file, then mirrors the board to the forensics twin and
 * proves md5 equality. A mutation that cannot prove the twin exits non-zero.
 *
 * The board, seats, ledgers and twin are gitignored working data; only this
 * script is tracked. Run `php review-board.php --help` for the schema.
 */
final class ReviewBoard
{
    public const HEADER = [
        'step_id', 'target', 'severity', 'est_min', 'status', 'prereqs', 'soft_prereqs',
        'locks', 'round', 'run_id', 'owner', 'seat_file', 'updated',
    ];

    public const LEGACY_HEADER = ['target', 'step_id', 'severity', 'est_min', 'status'];

    public const STATUSES = ['pending', 'running', 'review', 'fix', 'done', 'done-honest-zero', 'blocked', 'skipped'];

    /** Statuses whose rows will never be dispatched again. */
    public const TERMINAL = ['done', 'done-honest-zero', 'blocked', 'skipped'];

    /**
     * A prereq in one of these statuses no longer holds its dependents back.
     * A SKIPPED prereq is not satisfied by default: skipping work without doing it
     * must not silently open every door behind it. It releases its dependent only
     * when a written ruling names that exact (dependent, prereq) pair.
     */
    public const SATISFIED = ['done', 'done-honest-zero'];

    /** Rows in these statuses hold their locks: a fixer may still edit the files. */
    public const ACTIVE = ['running', 'review', 'fix'];

    public const SEVERITIES = ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'UNKNOWN'];

    /**
     * Default wave cap when board.json names no max_wave. A policy knob, not a
     * runtime limit: a Workflow-tool background run has no wall-clock bound.
     */
    public const MAX_WAVE = 20;

    public const DEFAULT_WAVE = 15;

    public const MAX_FIX_ROUNDS = 20;

    /**
     * Lock tags that name one fleet-wide resource; every other tag is scoped to its target.
     * gen-docs and gen-api-reference stay TARGET-scoped by a dated decision (2026-12-18):
     * each package regenerates only its own fragment and page, so a fleet-wide tag would
     * serialize every docs-touching lane against every other one for no safety gain; the
     * genuinely shared artifacts are already covered by @suite-figure and @durations-tsv.
     */
    public const GLOBAL_TAGS = ['ci-gate', 'suite-figure', 'durations-tsv', 'web-dist'];

    private const STEP_ID = '[a-z][a-z0-9-]*-STEP-\d+';

    /**
     * The forensics twin of the live sugarcraft board, and that board's directory. The
     * twin may only ever mirror THAT directory: a scratch copy of the workset (a copied
     * script, a --reviews/--root probe, a copied board.json that names this twin) would
     * otherwise overwrite the real forensics board with probe rows, which is how a
     * reviewer's test row once reached it.
     */
    public const FORENSICS_TWIN = '/home/sites/sugarcraft-forensics/review-pipeline-1213/reviews';

    public const LIVE_REVIEWS = '/home/sites/sugarcraft/reviews';

    /** Why the twin was disarmed for this board ('' when it was not). */
    public string $twinNote = '';

    /** The ledger event that records a deliberate "this step needs no locks" ruling. */
    public const LOCKS_NONE_EVENT = 'locks-none';

    private string $root;
    private string $reviews;
    private ?string $twin;
    private bool $verifyGit;
    public int $maxWave = self::MAX_WAVE;
    public int $defaultWave = self::DEFAULT_WAVE;
    public int $maxFixRounds = self::MAX_FIX_ROUNDS;
    /**
     * Profile key many_per_target: rows of one target run side by side when their
     * locks allow it, and one that names no locks keeps its target to itself. A
     * caller who writes --many-per-target answers for such rows himself.
     */
    public bool $manyPerTarget = false;
    /** @var list<string> */
    public array $globalTags = self::GLOBAL_TAGS;
    public string $boardFile = 'plan_review.queue.tsv';

    /** @var resource|null */
    private $lock = null;

    /**
     * The tool is one shared program for every project board (owner decision: the
     * phlix board runs on this same code). A small JSON profile — reviews/board.json
     * by convention, or --profile explicitly — tunes the board file name, the forensics
     * twin, the wave and fix-round caps and which lock tags are fleet-wide. With no
     * profile every default reproduces the sugarcraft board byte-for-byte.
     *
     * @param array<string, mixed>|null $profile
     */
    public function __construct(string $root, ?string $reviews = null, ?string $twin = null, bool $verifyGit = true, ?array $profile = null)
    {
        $this->root = rtrim($root, '/');
        $this->reviews = rtrim($reviews ?? $this->root . '/reviews', '/');
        $this->twin = $twin === null ? null : rtrim($twin, '/');
        $this->verifyGit = $verifyGit;
        if (is_string($profile['board_file'] ?? null) && $profile['board_file'] !== '') {
            $this->boardFile = (string) $profile['board_file'];
        }
        if ($this->twin === null && is_string($profile['twin'] ?? null) && $profile['twin'] !== '') {
            $this->twin = rtrim((string) $profile['twin'], '/');
        }
        foreach ([['max_wave', 'maxWave'], ['default_wave', 'defaultWave'], ['max_fix_rounds', 'maxFixRounds']] as [$key, $prop]) {
            if (is_int($profile[$key] ?? null) && $profile[$key] > 0) {
                $this->$prop = $profile[$key];
            }
        }
        if (is_array($profile['global_tags'] ?? null) && $profile['global_tags'] !== []) {
            $this->globalTags = array_values(array_map('strval', $profile['global_tags']));
        }
        $this->manyPerTarget = ($profile['many_per_target'] ?? false) === true;
        if ($this->defaultWave > $this->maxWave) {
            $this->defaultWave = $this->maxWave;
        }
        // Keyed on the real directories, whatever named the twin (default, profile,
        // env or flag) and wherever this script was copied to.
        if ($this->twin !== null && self::samePath($this->twin, self::FORENSICS_TWIN) && !self::samePath($this->reviews, self::LIVE_REVIEWS)) {
            $this->twinNote = 'the forensics twin mirrors ' . self::LIVE_REVIEWS . ' only, and ' . $this->reviews . ' is not that board; mirroring is off for it';
            $this->twin = null;
        }
    }

    private static function samePath(string $a, string $b): bool
    {
        $ra = realpath($a);
        $rb = realpath($b);

        return $ra !== false && $rb !== false ? $ra === $rb : rtrim($a, '/') === rtrim($b, '/');
    }

    public function __destruct()
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
    }

    public function boardPath(): string
    {
        return $this->reviews . '/' . $this->boardFile;
    }

    // ------------------------------------------------------------------
    // Board I/O
    // ------------------------------------------------------------------

    /** @return list<array<string, string>> */
    public function readBoard(): array
    {
        $path = $this->boardPath();
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("board not readable: $path");
        }
        $lines = explode("\n", rtrim($raw, "\n"));
        $header = explode("\t", (string) array_shift($lines));
        if ($header === self::LEGACY_HEADER) {
            throw new RuntimeException("board $path still has the legacy 5-column header; run `migrate` first");
        }
        if ($header !== self::HEADER) {
            throw new RuntimeException("board $path header is not the 13-column schema: " . implode(',', $header));
        }
        $rows = [];
        foreach ($lines as $i => $line) {
            $cells = explode("\t", $line);
            if (count($cells) !== count(self::HEADER)) {
                throw new RuntimeException(sprintf('board line %d has %d cells, expected %d', $i + 2, count($cells), count(self::HEADER)));
            }
            $rows[] = array_combine(self::HEADER, $cells);
        }

        return $rows;
    }

    /** @param list<array<string, string>> $rows */
    public static function serialize(array $rows): string
    {
        $out = implode("\t", self::HEADER) . "\n";
        foreach ($rows as $row) {
            $cells = [];
            foreach (self::HEADER as $col) {
                $cells[] = self::cell($row[$col] ?? '-');
            }
            $out .= implode("\t", $cells) . "\n";
        }

        return $out;
    }

    /** One value per cell: no tabs, no newlines, never empty. */
    public static function cell(string $value): string
    {
        $value = trim(preg_replace('/[\t\r\n]+/', ' ', $value) ?? '');

        return $value === '' ? '-' : $value;
    }

    /**
     * Write the board: backup, atomic replace, twin mirror, md5 proof.
     *
     * @param list<array<string, string>> $rows
     */
    public function writeBoard(array $rows, string $op): string
    {
        $path = $this->boardPath();
        if (is_file($path)) {
            $dir = $this->reviews . '/board-backups';
            self::ensureDir($dir);
            // The random suffix keeps backups unique per call: two writes inside the same
            // clock second must never clobber each other's backup.
            $backup = sprintf('%s/plan_review.queue.%s.%s.%s.tsv', $dir, gmdate('Ymd\THis\Z'), preg_replace('/[^a-z0-9-]+/i', '-', $op), bin2hex(random_bytes(3)));
            if (!copy($path, $backup)) {
                throw new RuntimeException("could not back up the board to $backup");
            }
        }
        self::atomicWrite($path, self::serialize($rows));
        $this->mirror($path);

        return md5_file($path) ?: '';
    }

    /** Mirror one file under reviews/ to the twin, and prove the copy is byte-equal. */
    public function mirror(string $absPath): void
    {
        if ($this->twin === null) {
            return;
        }
        // Compare resolved real paths: a string prefix check lets '../' segments inside
        // an otherwise-prefixed path escape the reviews directory onto the twin's parent.
        $real = realpath($absPath);
        $prefix = realpath($this->reviews);
        if ($real === false || $prefix === false || !str_starts_with($real, $prefix . '/')) {
            throw new RuntimeException("refusing to mirror a path outside reviews/: $absPath");
        }
        $dest = $this->twin . '/' . substr($real, strlen($prefix) + 1);
        self::ensureDir(dirname($dest));
        self::atomicWrite($dest, (string) file_get_contents($absPath));
        if (md5_file($dest) !== md5_file($absPath)) {
            throw new RuntimeException("twin md5 mismatch after mirroring $absPath");
        }
    }

    public function lockExclusive(): void
    {
        if (is_resource($this->lock)) {
            // Already held by this process. A second call must not open a fresh descriptor
            // on the same file: flock locks are owned per open file description, so a new fd
            // in the same process deadlocks against the one it already holds.
            return;
        }
        self::ensureDir($this->reviews);
        $handle = fopen($this->reviews . '/.board.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('could not take the board lock');
        }
        $this->lock = $handle;
    }

    public static function atomicWrite(string $path, string $bytes): void
    {
        $tmp = $path . '.tmp.' . getmypid();
        if (file_put_contents($tmp, $bytes) !== strlen($bytes)) {
            @unlink($tmp);
            throw new RuntimeException("short write to $tmp");
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("could not rename $tmp over $path");
        }
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException("could not create $dir");
        }
    }

    /** Run labels prefix lane ids, branches and /tmp dirs, so they must not contain the '-' that separates them. */
    public static function assertRunLabel(string $run): void
    {
        if (!preg_match('/^[a-z][a-z0-9]{2,}$/', $run)) {
            throw new RuntimeException("run label '$run' must be lowercase letters and digits only (e.g. rp1218a), so its prefix cannot match another run");
        }
    }

    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /** @param array<string, mixed> $event */
    public function ledger(string $stepId, array $event): void
    {
        $base = preg_replace('/^seat:/', '', $stepId) ?? $stepId;
        $dir = $this->reviews . '/exec/' . $base;
        self::ensureDir($dir);
        $path = $dir . '/ledger.jsonl';
        $line = json_encode(['ts' => self::now(), 'step' => $stepId] + $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("could not append to $path");
        }
        $this->mirror($path);
    }

    /** @return list<array<string, mixed>> */
    public function ledgerEvents(string $stepId): array
    {
        $base = preg_replace('/^seat:/', '', $stepId) ?? $stepId;
        $path = $this->reviews . '/exec/' . $base . '/ledger.jsonl';
        if (!is_file($path)) {
            return [];
        }
        $events = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $events[] = $decoded;
            }
        }

        return $events;
    }

    // ------------------------------------------------------------------
    // Cell helpers
    // ------------------------------------------------------------------

    /** @return list<string> */
    public static function listCell(string $cell): array
    {
        if ($cell === '-' || $cell === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(';', $cell)), static fn (string $v): bool => $v !== ''));
    }

    /** @param list<string> $values */
    public static function joinCell(array $values): string
    {
        $values = array_values(array_unique($values));

        return $values === [] ? '-' : implode(';', $values);
    }

    /**
     * @param list<array<string, string>> $rows
     * @return array<string, int>
     */
    public static function index(array $rows): array
    {
        $index = [];
        foreach ($rows as $i => $row) {
            $index[$row['step_id']] = $i;
        }

        return $index;
    }

    /**
     * @param list<array<string, string>> $rows
     * @return array<string, int>
     */
    public static function census(array $rows): array
    {
        $census = array_fill_keys(self::STATUSES, 0);
        foreach ($rows as $row) {
            $census[$row['status']] = ($census[$row['status']] ?? 0) + 1;
        }
        $census['total'] = count($rows);

        return $census;
    }

    /** Do two normalized locks name an overlapping resource? */
    public static function locksConflict(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (str_starts_with($a, '@') || str_starts_with($b, '@')) {
            return false;
        }
        if ((str_ends_with($a, '/') && str_starts_with($b, $a)) || (str_ends_with($b, '/') && str_starts_with($a, $b))) {
            return true;
        }

        return (strpbrk($a, '*?[') !== false && fnmatch($a, $b)) || (strpbrk($b, '*?[') !== false && fnmatch($b, $a));
    }

    // ------------------------------------------------------------------
    // check
    // ------------------------------------------------------------------

    /** @return array{ok: bool, errors: list<string>, warnings: list<string>, census: array<string, int>, follow_on_edges: int} */
    public function check(): array
    {
        $errors = [];
        $warnings = [];
        $rows = $this->readBoard();
        $index = [];
        foreach ($rows as $i => $row) {
            $line = $i + 2;
            $id = $row['step_id'];
            if (!preg_match('/^(?:seat:)?' . self::STEP_ID . '$/', $id)) {
                $errors[] = "line $line: step_id '$id' is not a canonical <target>-STEP-NN id";
            }
            if (isset($index[$id])) {
                $errors[] = "line $line: duplicate step_id $id (first at line " . ($index[$id] + 2) . ')';
            }
            $index[$id] = $i;
            if (!in_array($row['status'], self::STATUSES, true)) {
                $errors[] = "line $line: $id status '{$row['status']}' is not in the enum (" . implode(', ', self::STATUSES) . ')';
            }
            if (!in_array($row['severity'], self::SEVERITIES, true)) {
                $errors[] = "line $line: $id severity '{$row['severity']}' is not in the enum";
            }
            if (!ctype_digit($row['est_min'])) {
                $errors[] = "line $line: $id est_min '{$row['est_min']}' is not a whole number";
            }
            if (!ctype_digit($row['round'])) {
                $errors[] = "line $line: $id round '{$row['round']}' is not a whole number";
            }
            if (in_array($row['status'], ['running', 'review'], true) && $row['run_id'] === '-') {
                // A running or review row without a run is a wedge: unclaimable, invisible
                // to next-round, yet still holding locks. (An unowned `fix` row is legal by
                // design — nextRound dispatches those straight from the cure ledger.)
                $errors[] = "line $line: $id is {$row['status']} with no run_id";
            }
            foreach (self::listCell($row['locks']) as $lock) {
                if (str_starts_with($lock, '@')) {
                    if (!preg_match('/^@[a-z0-9-]+(?::[a-z0-9-]+)?$/', $lock)) {
                        $errors[] = "line $line: $id lock tag '$lock' is malformed";
                    }
                } elseif (str_starts_with($lock, '/') || str_contains($lock, '..') || preg_match('/\s/', $lock) || str_starts_with($lock, 'tmp/')) {
                    $errors[] = "line $line: $id lock '$lock' is not a repo-root-relative path";
                }
            }
            if ($row['seat_file'] !== '-' && !is_file($this->reviews . '/' . $row['seat_file'])) {
                $errors[] = "line $line: $id seat_file {$row['seat_file']} does not exist";
            }
            if ($row['locks'] === '-' && $row['seat_file'] !== '-' && !in_array($row['status'], self::TERMINAL, true)) {
                // A lock-less row is dispatched beside every other lane with no conflict
                // signal, so one whose seat names repo files must either carry locks or
                // say on the record that it needs none. Say so once per row.
                $events = array_column($this->ledgerEvents($id), 'event');
                if (!in_array(self::LOCKS_NONE_EVENT, $events, true)) {
                    if (in_array('migrate-dropped-lock-tokens', $events, true)) {
                        $warnings[] = "line $line: $id lost every lock token to migration (the tokens live in its ledger); run relock or record a locks:none ruling (`note $id --event " . self::LOCKS_NONE_EVENT . ' --text <why>`)';
                    } elseif (($named = $this->seatRepoPaths($row['seat_file'], $row['target'])) !== []) {
                        $warnings[] = "line $line: $id has no locks but its seat names " . implode(', ', array_slice($named, 0, 3)) . (count($named) > 3 ? ' …' : '') . '; add locks to its annotation and relock, or record a locks:none ruling (`note ' . $id . ' --event ' . self::LOCKS_NONE_EVENT . ' --text <why>`)';
                    }
                }
            }
            if ($row['seat_file'] === '-' && !in_array($row['status'], self::TERMINAL, true)) {
                $errors[] = "line $line: $id is {$row['status']} but has no seat file";
            }
        }

        $followOn = $this->followOnIds();
        $followOnEdges = 0;
        $graph = [];
        foreach ($rows as $i => $row) {
            $line = $i + 2;
            $id = $row['step_id'];
            foreach (['prereqs' => true, 'soft_prereqs' => false] as $col => $hard) {
                foreach (self::listCell($row[$col]) as $p) {
                    if (str_starts_with($p, 'follow-on:')) {
                        $fid = substr($p, 10);
                        if (!isset($followOn[$fid])) {
                            $errors[] = "line $line: $id $col names $p, which is not a step in reviews/follow-on/";
                        } elseif (isset($index[$fid])) {
                            $errors[] = "line $line: $id $col spells $p as follow-on, but it is a board row now; write $fid";
                        } elseif ($hard && !in_array($row['status'], self::TERMINAL, true)) {
                            $followOnEdges++;
                            $errors[] = "line $line: $id needs follow-on step $fid, which is not on the board — promote it (`review-board.php promote $fid`) or have the owner drop the edge";
                        }
                        continue;
                    }
                    if (!isset($index[$p])) {
                        $errors[] = "line $line: $id $col names $p, which is neither a board row nor a follow-on: id";
                        continue;
                    }
                    if ($hard) {
                        $graph[$id][] = $p;
                        // A skipped prereq releases its dependent only under a written
                        // ruling; a dangling unruled skip is a board-level lie about order.
                        if ($rows[$index[$p]]['status'] === 'skipped'
                            && !in_array($row['status'], self::TERMINAL, true)
                            && !$this->edgeIsRuled($id, $p)) {
                            // Visibility, not a dispatch-blocker: ready/claim already hold such a row back
                            // (a skipped prereq releases only via a ruling naming the pair); check must not
                            // freeze every other lane's dispatch while a ruling on one pair is still owed.
                            $warnings[] = "line $line: $id names prereq $p which is skipped without a ruling releasing the pair (RULINGS.tsv or PREREQ-RULINGS.tsv)";
                        }
                    }
                }
            }
        }
        // Report every cycle: cut the closing edge of each one found and search again.
        for ($guard = 0; $guard < 50 && ($cycle = self::findCycle($graph)) !== null; $guard++) {
            $errors[] = 'prereq cycle: ' . implode(' -> ', $cycle);
            $from = $cycle[count($cycle) - 2];
            $graph[$from] = array_values(array_diff($graph[$from], [end($cycle)]));
        }

        $errors = array_merge($errors, $this->checkRulings($index, $followOn, $warnings));

        if ($this->twin !== null) {
            // The twin mirrors the profile's board file, whatever the profile names it.
            $twinBoard = $this->twin . '/' . $this->boardFile;
            if (!is_file($twinBoard)) {
                $errors[] = "twin board missing: $twinBoard";
            } elseif (md5_file($twinBoard) !== md5_file($this->boardPath())) {
                $errors[] = "twin board md5 differs from the board (run `review-board.php sync-twin`)";
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'census' => self::census($rows),
            'follow_on_edges' => $followOnEdges,
        ];
    }

    /**
     * Repo paths a seat names that exist on disk, package-relative ones (`src/…`)
     * resolved against the row's target, exactly as a lock would resolve them.
     *
     * @return list<string>
     */
    private function seatRepoPaths(string $seatFile, string $target): array
    {
        $this->pathParser ??= new PlanParser($this->root, $this->globalTags);

        return $this->pathParser->existingPaths((string) @file_get_contents($this->reviews . '/' . $seatFile), $target);
    }

    private ?PlanParser $pathParser = null;

    /**
     * @param array<string, list<string>> $graph
     * @return list<string>|null
     */
    public static function findCycle(array $graph): ?array
    {
        $state = [];
        $stack = [];
        $walk = static function (string $node) use (&$walk, &$state, &$stack, $graph): ?array {
            $state[$node] = 1;
            $stack[] = $node;
            foreach ($graph[$node] ?? [] as $next) {
                if (($state[$next] ?? 0) === 1) {
                    return array_merge(array_slice($stack, (int) array_search($next, $stack, true)), [$next]);
                }
                if (($state[$next] ?? 0) === 0) {
                    $found = $walk($next);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
            array_pop($stack);
            $state[$node] = 2;

            return null;
        };
        foreach (array_keys($graph) as $node) {
            if (($state[$node] ?? 0) === 0) {
                $found = $walk((string) $node);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, int> $index
     * @param array<string, string> $followOn
     * @param list<string> $warnings
     * @return list<string>
     */
    private function checkRulings(array $index, array $followOn, array &$warnings): array
    {
        $errors = [];
        $path = $this->reviews . '/RULINGS.tsv';
        if (!is_file($path)) {
            $warnings[] = 'reviews/RULINGS.tsv is absent';

            return $errors;
        }
        $anchors = $this->decisionAnchors();
        foreach ($this->rulings() as $n => $r) {
            $line = $n + 2;
            if (!in_array($r['source'], ['owner-letter', 'doctrine-flip', 'recommendation', 'halt'], true)) {
                $errors[] = "RULINGS.tsv line $line: source '{$r['source']}' is not owner-letter|doctrine-flip|recommendation|halt";
            }
            if ($r['decision_anchor'] !== '-' && !isset($anchors[$r['decision_anchor']])) {
                $errors[] = "RULINGS.tsv line $line: anchor {$r['decision_anchor']} is not a heading in reviews/DECISIONS.md";
            }
            if (!isset($index[$r['step_id']]) && !isset($followOn[$r['step_id']])) {
                $warnings[] = "RULINGS.tsv line $line: {$r['step_id']} is neither a board row nor a follow-on step";
            }
        }

        return $errors;
    }

    /** @return list<array<string, string>> */
    public function rulings(): array
    {
        $path = $this->reviews . '/RULINGS.tsv';
        if (!is_file($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $header = explode("\t", (string) array_shift($lines));
        if ($header !== ['step_id', 'decision_anchor', 'resolved', 'source', 'text']) {
            throw new RuntimeException('RULINGS.tsv header must be step_id, decision_anchor, resolved, source, text');
        }
        $out = [];
        foreach ($lines as $line) {
            $cells = explode("\t", $line);
            if (count($cells) !== 5) {
                throw new RuntimeException("RULINGS.tsv row has " . count($cells) . " cells: $line");
            }
            $out[] = array_combine($header, $cells);
        }

        return $out;
    }

    /** @return array<string, string> anchor => step id ('' when the row names no step) */
    public function decisionAnchors(): array
    {
        $path = $this->reviews . '/DECISIONS.md';
        $anchors = [];
        if (!is_file($path)) {
            return $anchors;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^### (D:[a-z0-9-]+:\S+)(?:\s+\(step (\S+)\))?\s*$/', $line, $m)) {
                $anchors[$m[1]] = $m[2] ?? '';
            }
        }

        return $anchors;
    }

    /** The resolved choice a lane must implement, as one short line. */
    public function rulingFor(string $stepId): string
    {
        $parts = [];
        foreach ($this->rulings() as $r) {
            if ($r['step_id'] === $stepId) {
                $parts[] = sprintf('%s [%s, %s]: %s', $r['resolved'], $r['source'], $r['decision_anchor'], $r['text']);
            }
        }
        if ($parts !== []) {
            return implode(' | ', $parts);
        }
        foreach ($this->decisionAnchors() as $anchor => $step) {
            if ($step === $stepId) {
                return "No owner letter. Decision row $anchor in reviews/DECISIONS.md: resolve it by the owner decision doctrine (prompt_review.md), then the row's RECOMMENDATION, else halt and report.";
            }
        }

        return '(none)';
    }

    /** @var list<array<string, string>>|null */
    private ?array $rulingRowsCache = null;

    /** @return list<array<string, string>> */
    private function rulingRows(): array
    {
        return $this->rulingRowsCache ??= $this->rulings();
    }

    /**
     * Does a prereq edge release its dependent? Done statuses always do; a skipped
     * prereq does so only when a written ruling names both steps of the pair —
     * skipping work without doing it must not silently open every door behind it.
     */
    private function prereqMet(string $prereq, string $dependent, string $status): bool
    {
        if (in_array($status, self::SATISFIED, true)) {
            return true;
        }

        return $status === 'skipped' && $this->edgeIsRuled($dependent, $prereq);
    }

    /**
     * Is the (dependent, skipped prereq) edge released by a written ruling? Either a
     * RULINGS.tsv row for the dependent names the prereq id, or PREREQ-RULINGS.tsv
     * rules the dependent's hard edge set and leaves the prereq out of it (that file
     * replaces the parsed edges outright, so an id it omits holds nothing back).
     */
    private function edgeIsRuled(string $dependent, string $prereq): bool
    {
        foreach ($this->rulingRows() as $r) {
            if ($r['step_id'] === $dependent && (self::namesStep($r['text'], $prereq) || self::namesStep($r['resolved'], $prereq))) {
                return true;
            }
        }
        $edges = $this->prereqRulingRows()[$dependent] ?? null;

        return $edges !== null && !in_array($prereq, $edges['prereqs'], true);
    }

    /**
     * Does free text name a step id as a whole token? A substring test would let a
     * ruling about step 115 of a target release the unrelated edge on its step 11.
     */
    public static function namesStep(string $text, string $id): bool
    {
        return preg_match('/(?<![A-Za-z0-9-])' . preg_quote($id, '/') . '(?![A-Za-z0-9])/', $text) === 1;
    }

    /** @var array<string, array{prereqs: list<string>, soft_prereqs: list<string>, reason: string}>|null */
    private ?array $prereqRulingsCache = null;

    /** @return array<string, array{prereqs: list<string>, soft_prereqs: list<string>, reason: string}> */
    private function prereqRulingRows(): array
    {
        return $this->prereqRulingsCache ??= Migrator::prereqRulings($this->reviews . '/PREREQ-RULINGS.tsv');
    }

    /** @return array<string, string> follow-on step id => file */
    public function followOnIds(): array
    {
        $ids = [];
        foreach (glob($this->reviews . '/follow-on/*.md') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^### (' . self::STEP_ID . ')(?=\s|$)/', $line, $m)) {
                    $ids[$m[1]] ??= basename($file);
                }
            }
        }

        return $ids;
    }

    // ------------------------------------------------------------------
    // ready / claim / release
    // ------------------------------------------------------------------

    /**
     * @return array{items: list<array<string, mixed>>, census: array<string, int>, blocked_on_follow_on: list<string>, held: list<array{id: string, reason: string}>}
     */
    public function ready(int $n, bool $onePerTarget, string $order, string $lanePrefix): array
    {
        if ($n < 1 || $n > $this->maxWave) {
            throw new RuntimeException(sprintf('--n must be 1..%d (the board profile\'s max_wave)', $this->maxWave));
        }
        $rows = $this->readBoard();
        $index = self::index($rows);
        $activeTargets = [];
        $activeLocks = [];
        // Targets a row works on that names no lock: nothing says what else is safe beside it.
        $unlocked = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], self::ACTIVE, true)) {
                $activeTargets[$row['target']] = true;
                if ($this->holdsItsTarget($row)) {
                    $unlocked[$row['target']] = true;
                }
                foreach (self::listCell($row['locks']) as $lock) {
                    $activeLocks[] = $lock;
                }
            }
        }
        $counts = ['pending' => 0, 'eligible' => 0, 'blocked_by_prereq' => 0, 'blocked_on_follow_on' => 0, 'target_busy' => 0, 'lock_conflict' => 0, 'held' => 0];
        $followOnBlocked = [];
        $held = [];
        $cands = [];
        foreach ($rows as $row) {
            if ($row['status'] !== 'pending' || str_starts_with($row['step_id'], 'seat:')) {
                continue;
            }
            $counts['pending']++;
            $met = true;
            foreach (self::listCell($row['prereqs']) as $p) {
                if (str_starts_with($p, 'follow-on:')) {
                    $met = false;
                    $followOnBlocked[] = $row['step_id'] . ' <- ' . $p;
                    $counts['blocked_on_follow_on']++;
                    break;
                }
                if (!isset($index[$p]) || !$this->prereqMet($p, $row['step_id'], $rows[$index[$p]]['status'])) {
                    $met = false;
                    $counts['blocked_by_prereq']++;
                    break;
                }
            }
            if (!$met) {
                continue;
            }
            $hold = $this->holdReason($row['step_id']);
            if ($hold !== '') {
                $counts['held']++;
                $held[] = ['id' => $row['step_id'], 'reason' => $hold];
                continue;
            }
            if ($onePerTarget && isset($activeTargets[$row['target']])) {
                $counts['target_busy']++;
                continue;
            }
            $softWait = 0;
            foreach (self::listCell($row['soft_prereqs']) as $p) {
                if (isset($index[$p]) && !in_array($rows[$index[$p]]['status'], self::TERMINAL, true)) {
                    $softWait = 1;
                }
            }
            $counts['eligible']++;
            $cands[] = ['row' => $row, 'soft' => $softWait];
        }
        usort($cands, static function (array $a, array $b) use ($order): int {
            $est = (int) $a['row']['est_min'] <=> (int) $b['row']['est_min'];

            return ($a['soft'] <=> $b['soft'])
                ?: ($order === 'longest' ? -$est : $est)
                ?: strcmp($a['row']['step_id'], $b['row']['step_id']);
        });
        $picked = [];
        $usedTargets = $activeTargets;
        $heldLocks = $activeLocks;
        foreach ($cands as $cand) {
            $row = $cand['row'];
            if ($onePerTarget && isset($usedTargets[$row['target']])) {
                continue;
            }
            $alone = $this->holdsItsTarget($row);
            if (isset($unlocked[$row['target']]) || ($alone && isset($usedTargets[$row['target']]))) {
                $counts['target_busy']++;
                continue;
            }
            $locks = self::listCell($row['locks']);
            foreach ($locks as $lock) {
                foreach ($heldLocks as $heldLock) {
                    if (self::locksConflict($lock, $heldLock)) {
                        $counts['lock_conflict']++;
                        continue 3;
                    }
                }
            }
            $usedTargets[$row['target']] = true;
            if ($alone) {
                $unlocked[$row['target']] = true;
            }
            array_push($heldLocks, ...$locks);
            $picked[] = $row;
            if (count($picked) >= $n) {
                break;
            }
        }
        $items = [];
        foreach ($picked as $i => $row) {
            $items[] = $this->item($row, $lanePrefix, $i + 1);
        }

        return ['items' => $items, 'census' => $counts, 'blocked_on_follow_on' => $followOnBlocked, 'held' => $held];
    }

    /**
     * Does a row have its whole target to itself? Where the profile lets rows of one
     * target run together, one that names no lock does, unless a locks-none ruling
     * says that it needs none: only the locks tell two rows of a target apart.
     *
     * @param array<string, string> $row
     */
    private function holdsItsTarget(array $row): bool
    {
        return $this->manyPerTarget && self::listCell($row['locks']) === []
            && !in_array(self::LOCKS_NONE_EVENT, array_column($this->ledgerEvents($row['step_id']), 'event'), true);
    }

    /**
     * Why a row is held back ('' when it is not). A hold is the newest hold or unhold
     * event of the row's ledger, so the board keeps its columns and its statuses.
     */
    public function holdReason(string $id): string
    {
        $reason = '';
        foreach ($this->ledgerEvents($id) as $event) {
            // A seat amendment (seat:<id>) and its step write to one ledger.
            if (($event['step'] ?? $id) !== $id) {
                continue;
            }
            if (($event['event'] ?? '') === 'hold') {
                $reason = (string) ($event['text'] ?? 'no reason given');
            } elseif (($event['event'] ?? '') === 'unhold') {
                $reason = '';
            }
        }

        return $reason;
    }

    /**
     * The newest of the row's own events of one of these $kinds that $run wrote.
     *
     * @return array<string, mixed>
     */
    private function newestOf(string $id, string $run, string ...$kinds): array
    {
        $newest = [];
        foreach ($this->ledgerEvents($id) as $event) {
            if (($event['step'] ?? $id) === $id && ($event['run'] ?? '') === $run && in_array($event['event'] ?? '', $kinds, true)) {
                $newest = $event;
            }
        }

        return $newest;
    }

    /** @return array<string, mixed> */
    public function hold(string $id, string $reason, bool $on): array
    {
        if (trim($reason) === '') {
            throw new RuntimeException('hold: --reason is required; it is what the next reader of the board gets to see');
        }
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        if (!isset($index[$id])) {
            throw new RuntimeException("hold: $id is not a board row");
        }
        $was = $this->holdReason($id);
        if (!$on && $was === '') {
            throw new RuntimeException("unhold: $id is not held");
        }
        $this->ledger($id, ['event' => $on ? 'hold' : 'unhold', 'text' => $reason]);

        return ['id' => $id, 'held' => $on, 'reason' => $reason, 'status' => $rows[$index[$id]]['status']];
    }

    /**
     * Change what a row waits for, or show it when nothing is to be changed.
     *
     * @param array{set: ?string, add: ?string, drop: ?string} $change ';'-separated ids
     * @return array<string, mixed>
     */
    public function prereqs(string $id, array $change, bool $soft, string $reason): array
    {
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        if (!isset($index[$id])) {
            throw new RuntimeException("prereqs: $id is not a board row");
        }
        $column = $soft ? 'soft_prereqs' : 'prereqs';
        $from = self::listCell($rows[$index[$id]][$column]);
        if (array_filter($change, static fn (?string $v): bool => $v !== null) === []) {
            return ['id' => $id, 'prereqs' => self::listCell($rows[$index[$id]]['prereqs']), 'soft_prereqs' => self::listCell($rows[$index[$id]]['soft_prereqs']), 'held' => $this->holdReason($id)];
        }
        if (trim($reason) === '') {
            throw new RuntimeException('prereqs: --reason is required; the ledger is the only record of why');
        }
        $drop = self::listCell($change['drop'] ?? '-');
        if (array_diff($drop, $from) !== []) {
            throw new RuntimeException("prereqs: $id does not wait for " . implode(', ', array_diff($drop, $from)) . '; nothing was changed');
        }
        $to = $change['set'] !== null ? self::listCell($change['set']) : $from;
        $to = array_values(array_unique(array_diff(array_merge($to, self::listCell($change['add'] ?? '-')), $drop)));
        $followOn = $this->followOnIds();
        foreach (array_diff($to, $from) as $p) {
            $step = preg_replace('/^follow-on:/', '', $p) ?? $p;
            if ($step !== $p && isset($followOn[$step]) && !isset($index[$step])) {
                // `check` refuses such an edge, and nothing is dispatched while it does.
                throw new RuntimeException("prereqs: $step is a follow-on that is no board row yet; run `promote $step`, then add $step; nothing was changed");
            }
            if (!isset($index[$p]) || $p === $id) {
                throw new RuntimeException("prereqs: $p is " . ($p === $id ? 'the row itself' : 'no board row') . '; nothing was changed');
            }
        }
        $rows[$index[$id]][$column] = self::joinCell($to);
        $rows[$index[$id]]['updated'] = self::now();
        if (!$soft) {
            $graph = [];
            foreach ($rows as $row) {
                $graph[$row['step_id']] = array_values(array_filter(self::listCell($row['prereqs']), static fn (string $p): bool => isset($index[$p])));
            }
            $cycle = self::findCycle($graph);
            if ($cycle !== null && in_array($id, $cycle, true)) {
                throw new RuntimeException('prereqs: that would be a cycle: ' . implode(' -> ', $cycle) . '; nothing was changed');
            }
        }
        $md5 = $this->writeBoard($rows, 'prereqs-' . $id);
        $this->ledger($id, ['event' => 'prereqs', 'column' => $column, 'from' => self::joinCell($from), 'to' => self::joinCell($to), 'reason' => $reason]);

        return ['id' => $id, 'column' => $column, 'from' => $from, 'to' => $to, 'board_md5' => $md5];
    }

    /**
     * What a wave works on: the rows the run already owns, or else the next ready
     * ones (with $fix the rows that wait for a fix round), claimed for it. A
     * workflow calls it as its first stage, so a run cannot work on rows it does
     * not own, and calling it a second time gives the same rows.
     *
     * $workflow is the ID of the workflow run. A label belongs to the first one that
     * starts with it: launched twice, the second would do every row again. Rows
     * claimed by hand belong to nobody yet and are taken over; a resumed run keeps
     * its ID and with it its rows.
     *
     * @return array{run: string, claimed: list<string>, items: list<array<string, mixed>>}
     */
    public function start(string $run, bool $fix, int $n, bool $onePerTarget, string $order, ?string $workflow, int $maxRounds): array
    {
        self::assertRunLabel($run);
        $this->lockExclusive();
        $rows = $this->readBoard();
        $owned = array_values(array_filter($rows, static fn (array $r): bool => $r['run_id'] === $run && $r['status'] === 'running'));
        usort($owned, static fn (array $a, array $b): int => (int) $a['est_min'] <=> (int) $b['est_min'] ?: strcmp($a['step_id'], $b['step_id']));
        if ($owned !== []) {
            $items = [];
            $byHand = [];
            foreach ($owned as $i => $row) {
                $id = $row['step_id'];
                $holder = $this->newestOf($id, $run, 'claim', 'take-over')['workflow'] ?? null;
                if ($holder !== null && $holder !== $workflow) {
                    throw new RuntimeException("start: the rows of $run belong to workflow run $holder, which works on them or can be resumed. Launch with a new label, resume $holder, or give it up with `release --run $run`");
                }
                if ($holder === null) {
                    $byHand[] = $id;
                }
                $item = $this->item($row, $run, $i + 1);
                $cure = $this->latestCure($id);
                if ($fix !== (($this->newestOf($id, $run, 'claim')['from'] ?? '') === 'fix') || ($fix && $cure === '')) {
                    throw new RuntimeException("start: run $run owns $id, which " . ($fix ? 'waits for no fix round: it is for drive-wave' : 'waits for a fix round: it is for fix-round'));
                }
                $items[] = $fix ? $item + $this->cureOf($id, $cure) : $item;
            }
            if ($workflow !== null && $byHand !== []) {
                foreach ($rows as $i => $row) {
                    if (in_array($row['step_id'], $byHand, true)) {
                        $rows[$i]['owner'] = $workflow;
                        $this->ledger($row['step_id'], ['event' => 'take-over', 'run' => $run, 'owner' => $workflow, 'workflow' => $workflow]);
                    }
                }
                $this->writeBoard($rows, 'start-' . $run);
            }

            return ['run' => $run, 'claimed' => [], 'items' => $items];
        }
        if ($fix) {
            $index = self::index($rows);
            $items = [];
            $refused = [];
            foreach ($this->nextRound($this->maxWave, $maxRounds, $run)['items'] as $item) {
                $ids = array_merge(array_column($items, 'id'), [$item['id']]);
                $why = $this->claimRefusals($rows, $index, $ids, $onePerTarget, false);
                if ($why === []) {
                    $items[] = $item;
                } else {
                    array_push($refused, ...$why);
                }
                if (count($items) >= $n) {
                    break;
                }
            }
            if ($items === []) {
                throw new RuntimeException('start: no row waits for a fix round' . ($refused === [] ? '' : ' that can run now: ' . implode('; ', $refused)));
            }
            $claimed = $this->claim(array_column($items, 'id'), $run, $workflow ?? 'orchestrator', $onePerTarget, false, $workflow);
        } else {
            $ready = $this->ready($n, $onePerTarget, $order, $run);
            $items = $ready['items'];
            if ($items === []) {
                throw new RuntimeException('start: no row is ready: ' . json_encode($ready['census']));
            }
            $claimed = $this->claim(array_column($items, 'id'), $run, $workflow ?? 'orchestrator', $onePerTarget, true, $workflow);
        }

        return ['run' => $run, 'claimed' => $claimed, 'items' => $items];
    }

    /** @return array{cure_brief: string, landing: string} */
    private function cureOf(string $id, string $cure): array
    {
        $sha = $this->latestLanding($id);

        return ['cure_brief' => $cure, 'landing' => $sha === '' ? '(see ledger)' : $sha];
    }

    /**
     * The workflow context item for one row: identifiers and file paths, never seat text.
     *
     * @param array<string, string> $row
     * @return array<string, mixed>
     */
    public function item(array $row, string $lanePrefix, int $ordinal): array
    {
        $slug = preg_replace('/^(sugar|candy)-/', '', $row['target']) ?? $row['target'];
        $stepNo = (int) preg_replace('/.*-STEP-(\d+)$/', '$1', $row['step_id']);

        return [
            'id' => $row['step_id'],
            'pkg' => $row['target'],
            'lane' => sprintf('%s-%02d-%s%02d', $lanePrefix, $ordinal, substr((string) preg_replace('/[^a-z0-9]/', '', $slug), 0, 6), $stepNo),
            'est_min' => (int) $row['est_min'],
            'severity' => $row['severity'],
            'round' => (int) $row['round'],
            'seat_file' => $this->reviews . '/' . $row['seat_file'],
            'ruling' => $this->rulingFor($row['step_id']),
        ];
    }

    /**
     * @param list<string> $ids
     * @param bool $idleFixHolds whether a fix row nobody works on holds its locks against the claim
     * @param ?string $workflow the workflow run that claims, see {@see start()}
     * @return list<string> the claimed ids
     */
    public function claim(array $ids, string $run, string $owner, bool $onePerTarget = true, bool $idleFixHolds = true, ?string $workflow = null): array
    {
        if ($ids === []) {
            throw new RuntimeException('claim needs at least one step id');
        }
        self::assertRunLabel($run);
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        foreach ($ids as $id) {
            if (!isset($index[$id])) {
                throw new RuntimeException("claim: $id is not a board row; nothing was claimed");
            }
            $row = $rows[$index[$id]];
            if (!in_array($row['status'], ['pending', 'fix'], true) || $row['run_id'] !== '-') {
                throw new RuntimeException("claim: $id is {$row['status']} (run {$row['run_id']}); only an unowned pending or fix row can be claimed; nothing was claimed");
            }
        }
        $reasons = $this->claimRefusals($rows, $index, $ids, $onePerTarget, $idleFixHolds);
        if ($reasons !== []) {
            throw new RuntimeException('claim refused: ' . implode('; ', $reasons) . '; nothing was claimed');
        }
        $now = self::now();
        foreach ($ids as $id) {
            $i = $index[$id];
            $from = $rows[$i]['status'];
            $rows[$i]['status'] = 'running';
            $rows[$i]['run_id'] = $run;
            $rows[$i]['owner'] = $owner;
            $rows[$i]['updated'] = $now;
            $this->ledger($id, ['event' => 'claim', 'run' => $run, 'owner' => $owner, 'from' => $from] + ($workflow === null ? [] : ['workflow' => $workflow]));
        }
        $this->writeBoard($rows, 'claim-' . $run);

        return $ids;
    }

    /**
     * Why these rows cannot all be claimed now; empty when they can.
     *
     * @param list<array<string, string>> $rows
     * @param array<string, int> $index
     * @param list<string> $ids
     * @return list<string>
     */
    private function claimRefusals(array $rows, array $index, array $ids, bool $onePerTarget, bool $idleFixHolds): array
    {
        // A claim is a dispatch decision and must pass the same gates ready() applies:
        // prereqs satisfied (a skipped prereq only under a written ruling naming the pair),
        // no unpromoted follow-on edge, locks disjoint with the ACTIVE board and with the
        // other ids in the call, and one row per target unless the caller opts out.
        // Every refusal happens before a single row is written.
        $activeTargets = [];
        $activeLocks = [];
        $unlocked = [];
        foreach ($rows as $row) {
            if (!$idleFixHolds && $row['status'] === 'fix' && $row['run_id'] === '-') {
                continue;
            }
            if (in_array($row['status'], self::ACTIVE, true) && !in_array($row['step_id'], $ids, true)) {
                $activeTargets[$row['target']] = true;
                if ($this->holdsItsTarget($row)) {
                    $unlocked[$row['target']] = $row['step_id'];
                }
                foreach (self::listCell($row['locks']) as $lock) {
                    $activeLocks[] = $lock;
                }
            }
        }
        $reasons = [];
        $batchTargets = [];
        $batchLocks = [];
        foreach ($ids as $id) {
            $row = $rows[$index[$id]];
            foreach (self::listCell($row['prereqs']) as $p) {
                if (str_starts_with($p, 'follow-on:')) {
                    $reasons[] = "$id waits on $p, which has not been promoted";
                    continue;
                }
                if (!isset($index[$p])) {
                    $reasons[] = "$id names an unknown prereq $p";
                    continue;
                }
                if (!$this->prereqMet($p, $id, $rows[$index[$p]]['status'])) {
                    $reasons[] = "$id waits on prereq $p (status {$rows[$index[$p]]['status']})";
                }
            }
            $hold = $this->holdReason($id);
            if ($hold !== '') {
                $reasons[] = "$id is held: $hold (`unhold $id --reason …` lets it go)";
            }
            $alone = $this->holdsItsTarget($row);
            if ($onePerTarget && (isset($activeTargets[$row['target']]) || isset($batchTargets[$row['target']]))) {
                $reasons[] = "$id targets {$row['target']}, which an active or same-call row already holds";
            } elseif (isset($unlocked[$row['target']]) || ($alone && (isset($activeTargets[$row['target']]) || isset($batchTargets[$row['target']])))) {
                $reasons[] = "$id shares {$row['target']} with " . ($unlocked[$row['target']] ?? 'an active or same-call row') . ', and ' . ($alone ? $id : $unlocked[$row['target']]) . ' names no locks, so nothing says that they can run together';
            }
            if ($alone) {
                $unlocked[$row['target']] = $id;
            }
            // A row's own locks may overlap each other (a dir beside a file inside it);
            // they join the batch only after the whole row is checked, as in ready().
            $rowLocks = self::listCell($row['locks']);
            foreach ($rowLocks as $lock) {
                foreach (array_merge($activeLocks, $batchLocks) as $held) {
                    if (self::locksConflict($lock, $held)) {
                        $reasons[] = "$id locks $lock, which collides with active or same-call lock $held";
                        continue 2;
                    }
                }
            }
            array_push($batchLocks, ...$rowLocks);
            $batchTargets[$row['target']] = true;
        }

        return $reasons;
    }

    /**
     * Return a dead run's rows to the queue.
     *
     * `pending` re-dispatches the IMPLEMENTER, so it is only safe for a row with no
     * landing on record. A row whose ledger holds a landed sha goes to `fix` when a
     * cure order exists (next-round dispatches a fixer on top of the landing), and
     * otherwise is HELD: it stays `review` under its run for the orchestrator, since
     * re-implementing would stack a second landing on master and an unowned review
     * row would wedge (unclaimable, invisible to next-round, still holding locks).
     *
     * @return array{released: list<string>, held: list<string>}
     */
    public function release(string $run, string $reason): array
    {
        $this->lockExclusive();
        if ($this->verifyGit) {
            // Best effort: the landing probe reads origin/master, so read a fresh one.
            $this->git(['fetch', '--quiet', 'origin', 'master']);
        }
        $rows = $this->readBoard();
        $released = [];
        $held = [];
        $now = self::now();
        foreach ($rows as $i => $row) {
            if ($row['run_id'] !== $run || !in_array($row['status'], self::ACTIVE, true)) {
                continue;
            }
            $from = $row['status'];
            if ($from !== 'fix') {
                $to = (int) $row['round'] > 0 ? 'fix' : 'pending';
                if ($this->hasLanded($row['step_id'])) {
                    $to = $this->latestCure($row['step_id']) !== '' ? 'fix' : null;
                }
                if ($to === null) {
                    $rows[$i]['status'] = 'review';
                    $rows[$i]['updated'] = $now;
                    $held[] = $row['step_id'];
                    $this->ledger($row['step_id'], ['event' => 'release-held', 'run' => $run, 'from' => $from, 'to' => 'review', 'reason' => $reason . ' (a landing is on record and no cure order exists; the orchestrator rules)']);
                    continue;
                }
                $rows[$i]['status'] = $to;
            }
            $rows[$i]['run_id'] = '-';
            $rows[$i]['owner'] = '-';
            $rows[$i]['updated'] = $now;
            $released[] = $row['step_id'];
            $this->ledger($row['step_id'], ['event' => 'release', 'run' => $run, 'from' => $from, 'to' => $rows[$i]['status'], 'reason' => $reason]);
        }
        if ($released === [] && $held === []) {
            throw new RuntimeException("release: no running/review/fix row is owned by run $run");
        }
        $this->writeBoard($rows, 'release-' . $run);

        return ['released' => $released, 'held' => $held];
    }

    // ------------------------------------------------------------------
    // book
    // ------------------------------------------------------------------

    /**
     * Book every item of a drive-wave or fix-round capture.
     *
     * The capture is the map stage's JSON document. Items are matched to rows
     * by their `key` (the workflows fan out with `key: /id`), falling back to
     * the context file by index. Only rows owned by $run are touched: the
     * board is shared with a human orchestrator, and a row this run does not
     * own is never rewritten, whatever the capture says about it.
     *
     * @return array<string, mixed>
     */
    public function bookCapture(string $capturePath, string $run, ?string $contextPath, ?string $waveLog, int $maxRounds): array
    {
        $doc = self::decodeCapture($capturePath);
        $context = $contextPath === null ? [] : json_decode((string) file_get_contents($contextPath), true, 512, JSON_THROW_ON_ERROR);
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        $result = ['booked' => [], 'honest_zero' => [], 'fix' => [], 'blocked' => [], 'review' => [], 'released' => [], 'seat_defects' => [], 'skipped' => []];
        $fetched = false;
        foreach ($doc['items'] ?? [] as $n => $item) {
            $id = is_string($item['key'] ?? null) ? $item['key'] : ($context[$item['index'] ?? $n]['id'] ?? null);
            if (!is_string($id) || !isset($index[$id])) {
                $result['skipped'][] = ['item' => $n, 'reason' => 'no board row for item key ' . json_encode($id)];
                continue;
            }
            $i = $index[$id];
            if ($rows[$i]['run_id'] !== $run) {
                // A booking that is run again, say by a resumed workflow, finds its rows given
                // back. One the run claimed or lost since then has not been booked.
                $booked = ($this->newestOf($id, $run, 'claim', 'release', 'release-held', 'book')['event'] ?? '') === 'book';
                $result['skipped'][] = !$booked
                    ? ['id' => $id, 'reason' => "row is owned by run {$rows[$i]['run_id']}, not $run"]
                    : ['id' => $id, 'reason' => "run $run has booked this row before", 'already' => true];
                continue;
            }
            if (!$fetched && $this->verifyGit) {
                $this->git(['fetch', '--quiet', 'origin', 'master']);
                $fetched = true;
            }
            $outcome = $this->judgeItem($id, (array) ($item['steps'] ?? []), (int) $rows[$i]['round'], $maxRounds, (string) ($item['error'] ?? ''));
            $rows[$i]['status'] = $outcome['status'];
            $rows[$i]['round'] = (string) $outcome['round'];
            $rows[$i]['updated'] = self::now();
            if (in_array($outcome['status'], self::TERMINAL, true) || $outcome['status'] === 'pending' || $outcome['status'] === 'fix') {
                $rows[$i]['run_id'] = '-';
                $rows[$i]['owner'] = '-';
            }
            $this->ledger($id, ['event' => 'book', 'run' => $run] + $outcome['ledger']);
            $bucket = match ($outcome['status']) {
                'done' => 'booked',
                'done-honest-zero' => 'honest_zero',
                'fix' => 'fix',
                'blocked' => 'blocked',
                'pending' => 'released',
                default => 'review',
            };
            $result[$bucket][] = ['id' => $id, 'sha' => $outcome['ledger']['sha'] ?? null, 'why' => $outcome['why']];
            foreach ($outcome['seat_defects'] as $defect) {
                $seatId = 'seat:' . $id;
                if (!isset($index[$seatId])) {
                    $rows[] = [
                        'step_id' => $seatId, 'target' => $rows[$i]['target'], 'severity' => 'LOW', 'est_min' => '5',
                        'status' => 'pending', 'prereqs' => '-', 'soft_prereqs' => '-',
                        'locks' => 'reviews/' . $rows[$i]['seat_file'], 'round' => '0', 'run_id' => '-', 'owner' => '-',
                        'seat_file' => $rows[$i]['seat_file'], 'updated' => self::now(),
                    ];
                    $index[$seatId] = count($rows) - 1;
                }
                $this->ledger($id, ['event' => 'seat-defect', 'run' => $run, 'text' => $defect]);
                $result['seat_defects'][] = ['id' => $id, 'text' => mb_substr($defect, 0, 300)];
            }
        }
        $md5 = $this->writeBoard($rows, 'book-' . $run);
        $result['census'] = self::census($rows);
        $result['board_md5'] = $md5;
        $result['twin'] = $this->twin === null ? 'disabled' : 'md5-equal';
        $this->appendWaveLog($waveLog ?? $this->reviews . "/exec/WAVE-$run.md", $run, $result);

        return $result;
    }

    /** @return array<string, mixed> */
    public static function decodeCapture(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("capture not readable: $path");
        }
        $start = strpos($raw, '{');
        if ($start === false) {
            throw new RuntimeException("capture $path holds no JSON document");
        }
        $body = substr($raw, $start);
        $decoded = json_decode($body, true);
        // A minSuccess map may trail a casualty note after the document; cut back to the last brace that parses.
        $end = strlen($body);
        while (!is_array($decoded) && ($end = strrpos(substr($body, 0, $end), '}')) !== false) {
            $decoded = json_decode(substr($body, 0, $end + 1), true);
        }
        if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
            throw new RuntimeException("capture $path is not a map stage document ({\"items\": [...]})");
        }

        return $decoded;
    }

    /**
     * Decide one item's outcome from its step results.
     *
     * Step names are read by shape, so the same judge books drive-wave
     * (impl, rNs/rNe, adjN, fixN, verify) and fix-round (fix, rs, re, adj).
     *
     * @param array<string, mixed> $steps
     * @return array{status: string, round: int, why: string, ledger: array<string, mixed>, seat_defects: list<string>}
     */
    public function judgeItem(string $id, array $steps, int $round, int $maxRounds, string $itemError): array
    {
        $data = static fn (string $name): ?array => (($steps[$name]['status'] ?? '') === 'completed' && is_array($steps[$name]['data'] ?? null)) ? $steps[$name]['data'] : null;
        $landings = [];
        $adjs = [];
        $verdicts = [];
        foreach ($steps as $name => $step) {
            $d = $data((string) $name);
            if ($d === null) {
                continue;
            }
            if (preg_match('/^(impl|fix\d*)$/', (string) $name) && ($d['landed'] ?? false) === true) {
                $landings[] = ['step' => $name] + $d;
            } elseif (preg_match('/^adj\d*$/', (string) $name)) {
                $adjs[] = ['step' => $name] + $d;
            } elseif (preg_match('/^(r\d*[se]|verify)$/', (string) $name)) {
                $verdicts[$name] = array_intersect_key($d, array_flip(['approve', 'critical', 'major', 'minor', 'nit']));
            }
        }
        $ledger = ['verdicts' => $verdicts];
        $defects = [];
        foreach ($adjs as $adj) {
            $brief = (string) ($adj['cure_brief'] ?? '');
            if (str_contains($brief, 'SEAT-DEFECT')) {
                $defects[] = $brief;
            }
        }
        $impl = $data('impl');
        $newRound = $round + count($adjs);
        // By reference: the landing facts are added to $ledger below, after this closure exists.
        $out = static function (string $status, string $why, array $extra = []) use (&$ledger, $newRound, $defects): array {
            return ['status' => $status, 'round' => $newRound, 'why' => $why, 'ledger' => $ledger + $extra + ['why' => $why], 'seat_defects' => $defects];
        };

        if ($landings === []) {
            if ($impl !== null && ($impl['phantom'] ?? false) === true) {
                $verify = $data('verify');
                if ($verify !== null && ($verify['approve'] ?? false) === true && (int) ($verify['critical'] ?? 1) === 0 && (int) ($verify['major'] ?? 1) === 0) {
                    return $out('done-honest-zero', 'phantom confirmed by the independent verify step', ['notes' => $impl['notes'] ?? '']);
                }

                return $out('review', 'implementer reported phantom, but no approving verify verdict exists', ['notes' => $impl['notes'] ?? '']);
            }
            if ($impl !== null) {
                return $out('pending', 'implementer landed nothing (partial or refused); released for a fresh dispatch', ['notes' => $impl['notes'] ?? '']);
            }
            if ($round > 0 && isset($steps['fix'])) {
                // A fixer that timed out or refused leaves the cure order standing: the row waits for the next round.
                $fix = $data('fix');

                return $out('fix', 'fixer produced no landing: ' . ($fix['notes'] ?? ($itemError ?: 'no structured answer')), ['cure' => $this->latestCure($id)]);
            }

            return $out('review', 'chain failed before a landing was recorded: ' . ($itemError ?: 'no implementer answer') . ' — probe origin for a landing before re-dispatch');
        }

        $last = end($landings);
        $landingNotes = [];
        foreach ($landings as $k => $landing) {
            $landingNote = '';
            $problem = $this->verifyLanding((string) ($landing['sha'] ?? ''), $landing['patch_id'] ?? null, $landingNote);
            if ($problem !== null) {
                // The claimed sha is kept even though it failed: a commit that broke the
                // identity or body law may still be ON master, and release must see it.
                return $out('review', "disk-verify failed for {$landing['step']}: $problem", ['claimed_sha' => (string) ($landing['sha'] ?? '')]);
            }
            if ($landingNote !== '') {
                $landings[$k]['landing_note'] = $landingNote;
                $landingNotes[] = $landing['step'];
            }
        }
        $ledger['landings'] = array_map(static fn (array $l): array => array_intersect_key($l, array_flip(['step', 'sha', 'parent', 'patch_id', 'suite_before', 'suite_after', 'landing_note'])), $landings);
        $ledger['sha'] = $last['sha'] ?? null;
        if ($landingNotes !== []) {
            $ledger['landing_notes'] = $landingNotes;
        }
        if ($adjs === []) {
            return $out('review', 'landed, but no adjudication ran: ' . ($itemError ?: 'chain stopped after the landing'));
        }
        $final = self::finalAdjudication($adjs);
        if (($final['approve'] ?? false) === true) {
            // Approval books done only over clean reviewer verdicts: the standing law is
            // that the FINAL round's static and execution verdicts must each be present
            // and carry zero criticals and zero majors. Earlier rounds are history — a
            // round-1 rejection is dirty by definition, and its cure is what the later
            // round judged. A missing half fails the gate (absence is not proof), and
            // such a row stays in review for the orchestrator to rule on.
            if ($verdicts === []) {
                return $out('review', 'approved with no reviewer verdicts on the capture; verdicts are the gate, the adjudicator alone cannot open it');
            }
            $missing = [];
            $dirty = [];
            foreach (self::roundVerdictNames((string) $final['step']) as $name) {
                if (!isset($verdicts[$name])) {
                    $missing[] = $name;
                } elseif ((int) ($verdicts[$name]['critical'] ?? 1) !== 0 || (int) ($verdicts[$name]['major'] ?? 1) !== 0) {
                    $dirty[] = $name;
                }
            }
            if ($missing !== []) {
                return $out('review', "approved by {$final['step']}, but the final round has no completed verdict from " . implode(', ', $missing) . '; both halves are the gate, kept for the orchestrator');
            }
            if ($dirty !== []) {
                return $out('review', 'approved despite unclean verdicts (' . implode(', ', $dirty) . ' carry criticals or majors); kept for the orchestrator');
            }

            return $out('done', "approved by {$final['step']} at round $newRound with clean verdicts");
        }
        $brief = (string) ($final['cure_brief'] ?? '');
        if ($newRound >= $maxRounds) {
            return $out('blocked', "still rejected after $newRound rounds (the fix-round cap is $maxRounds)", ['cure' => $brief]);
        }
        if ($brief === '') {
            // A rejection with no cure order has nothing for a fixer to execute; booking it
            // as fix would make the next round silently report it exhausted. A review row
            // keeps it visible instead.
            return $out('review', "rejected by {$final['step']} with an empty cure order; no fixer dispatch is possible");
        }

        return $out('fix', "rejected by {$final['step']} at round $newRound; cure order stored", ['cure' => $brief]);
    }

    /**
     * The adjudication that closed the chain: the highest-numbered `adjN`, or the
     * fix-round's single `adj`. Chosen by number, not by capture order, so a
     * capture that lists steps out of execution order still judges the last round.
     *
     * @param non-empty-list<array<string, mixed>> $adjs
     * @return array<string, mixed>
     */
    private static function finalAdjudication(array $adjs): array
    {
        usort($adjs, static fn (array $a, array $b): int => (int) substr((string) $a['step'], 3) <=> (int) substr((string) $b['step'], 3));

        return end($adjs);
    }

    /**
     * The static and execution verdict steps an adjudication judged: `adjN` reads
     * `rNs` + `rNe` (drive-wave), the un-numbered `adj` reads `rs` + `re` (fix-round).
     *
     * @return array{0: string, 1: string}
     */
    public static function roundVerdictNames(string $adjStep): array
    {
        $n = substr($adjStep, 3);

        return ["r{$n}s", "r{$n}e"];
    }

    /**
     * Classify a landing commit's message body against the booking law. An empty
     * body is the preferred shape and passes silently; a body consisting ONLY of
     * the single sanctioned co-author trailer passes with a visible note (an
     * interim reconciliation between two commit laws, owner-ratified 2026-12-18,
     * pending any final revision); anything else must be refused. Pure — no git,
     * no I/O.
     *
     * @return array{ok: bool, note: string}
     */
    public static function classifyBody(string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return ['ok' => true, 'note' => ''];
        }
        // Assembled from parts so this tracked file carries no address literal.
        $sanctioned = 'Co-Authored-By: Claude Opus 5.5 <' . 'noreply' . '@' . 'anthropic' . '.' . 'com' . '>';
        if ($trimmed === $sanctioned) {
            return ['ok' => true, 'note' => 'landing-verified-with-note (sanctioned co-author trailer; the empty-body law remains the preferred shape)'];
        }

        return ['ok' => false, 'note' => ''];
    }

    /**
     * @param string|null $note out: a non-empty visible note when the landing
     *                          carries the sanctioned co-author trailer
     * @param-out string $note
     * @return string|null null when the landing passes every disk leg
     */
    public function verifyLanding(string $sha, mixed $patchId, ?string &$note = null): ?string
    {
        $note = '';
        if (!preg_match('/^[0-9a-f]{7,40}$/', $sha)) {
            return "not a commit sha: '$sha'";
        }
        if (!$this->verifyGit) {
            return null;
        }
        if ($this->git(['merge-base', '--is-ancestor', $sha, 'origin/master'], $code) === null || $code !== 0) {
            return "$sha is not an ancestor of origin/master";
        }
        $meta = $this->git(['log', '-1', '--format=%an%x00%ae%x00%cn%x00%ce%x00%s%x00%b', $sha]);
        if ($meta === null) {
            return "git log failed for $sha";
        }
        [$an, $ae, $cn, $ce, , $body] = array_pad(explode("\0", rtrim($meta, "\n")), 6, '');
        // Built from parts, as the lane law spells it, so this tracked file carries no address literal.
        $email = 'detain' . '@' . 'interserver.net';
        foreach (['author name' => [$an, 'Joe Huss'], 'author email' => [$ae, $email], 'committer name' => [$cn, 'Joe Huss'], 'committer email' => [$ce, $email]] as $leg => [$got, $want]) {
            if ($got !== $want) {
                return "$sha $leg is '$got'";
            }
        }
        $shape = self::classifyBody($body);
        if (!$shape['ok']) {
            return "$sha carries a commit body; the law is a one-line subject and an empty body"
                . ' (only the single sanctioned co-author trailer is tolerated, and then with a visible note)';
        }
        $note = $shape['note'];
        if (is_string($patchId) && $patchId !== '') {
            $show = $this->git(['show', $sha]);
            $pid = $show === null ? null : $this->pipe(['git', '-C', $this->root, 'patch-id', '--stable'], $show);
            $actual = $pid === null ? '' : (string) strtok($pid, ' ');
            if ($actual === '' || !str_starts_with($actual, $patchId) && !str_starts_with($patchId, $actual)) {
                return "$sha patch-id is '$actual', the lane claimed '$patchId'";
            }
        }

        return null;
    }

    /** @param array<string, mixed> $result */
    private function appendWaveLog(string $path, string $run, array $result): void
    {
        $lines = ["", "## Booking tranche — run $run — " . self::now(), ""];
        foreach (['booked' => 'done', 'honest_zero' => 'done-honest-zero', 'fix' => 'fix (next round owed)', 'blocked' => 'blocked', 'review' => 'review (orchestrator)', 'released' => 'released to pending'] as $key => $label) {
            foreach ($result[$key] as $entry) {
                $lines[] = sprintf('- %s — %s%s — %s', $entry['id'], $label, $entry['sha'] ? ' @ ' . $entry['sha'] : '', $entry['why']);
            }
        }
        foreach ($result['seat_defects'] as $entry) {
            $lines[] = "- {$entry['id']} — SEAT-DEFECT row seat:{$entry['id']} opened";
        }
        foreach ($result['skipped'] as $entry) {
            $lines[] = '- skipped: ' . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $census = $result['census'];
        $lines[] = '';
        $lines[] = 'Census: ' . implode(' · ', array_map(static fn ($k, $v) => "$k $v", array_keys($census), $census)) . " · board md5 {$result['board_md5']} ({$result['twin']})";
        self::ensureDir(dirname($path));
        if (file_put_contents($path, implode("\n", $lines) . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("could not append the wave log $path");
        }
        $this->mirror($path);
    }

    /**
     * Book one row by hand (a manual verdict, an honest zero proved outside a run).
     *
     * @return array<string, mixed>
     */
    public function bookOne(string $id, string $status, ?string $sha, ?string $patchId, ?string $run, string $note, bool $force): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new RuntimeException("book: status '$status' is not in the enum");
        }
        if ($status === 'done' && ($sha === null || trim($sha) === '')) {
            // Shape is refused before any board I/O: a done row asserts a landing, so the
            // sha is mandatory — never bookable on a note alone.
            throw new RuntimeException('book: a done row needs --sha (subject-only, ancestor of origin/master, author law honored); nothing was booked');
        }
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        if (!isset($index[$id])) {
            throw new RuntimeException("book: $id is not a board row");
        }
        $i = $index[$id];
        $owner = $rows[$i]['run_id'];
        if ($owner !== '-' && $owner !== $run && !$force) {
            throw new RuntimeException("book: $id is owned by run $owner; pass --run $owner (or --force with a reason)");
        }
        $landingNote = '';
        if ($status === 'done') {
            // The sha is mandatory (refused above); here it must also survive disk-verify.
            if ($this->verifyGit) {
                $this->git(['fetch', '--quiet', 'origin', 'master']);
            }
            $problem = $this->verifyLanding($sha, $patchId, $landingNote);
            if ($problem !== null) {
                throw new RuntimeException("book: disk-verify failed: $problem; nothing was booked");
            }
        }
        $from = $rows[$i]['status'];
        $rows[$i]['status'] = $status;
        $rows[$i]['updated'] = self::now();
        if ($status !== 'running') {
            $rows[$i]['run_id'] = '-';
            $rows[$i]['owner'] = '-';
        }
        $this->ledger($id, array_filter(['event' => 'book', 'from' => $from, 'to' => $status, 'sha' => $sha, 'run' => $run, 'note' => $note, 'landing_note' => $landingNote], static fn ($v) => $v !== null && $v !== ''));
        $md5 = $this->writeBoard($rows, 'book-' . $id);
        $result = ['id' => $id, 'from' => $from, 'to' => $status, 'board_md5' => $md5];
        if ($landingNote !== '') {
            $result['landing_note'] = $landingNote;
        }

        return $result;
    }

    // ------------------------------------------------------------------
    // next-round / promote / set
    // ------------------------------------------------------------------

    /** @return array{items: list<array<string, mixed>>, exhausted: list<string>, held: list<array{id: string, reason: string}>} */
    public function nextRound(int $n, int $maxRounds, string $lanePrefix): array
    {
        if ($n < 1 || $n > $this->maxWave) {
            throw new RuntimeException(sprintf('--n must be 1..%d', $this->maxWave));
        }
        $items = [];
        $exhausted = [];
        $held = [];
        foreach ($this->readBoard() as $row) {
            if ($row['status'] !== 'fix' || $row['run_id'] !== '-') {
                continue;
            }
            $hold = $this->holdReason($row['step_id']);
            if ($hold !== '') {
                $held[] = ['id' => $row['step_id'], 'reason' => $hold];
                continue;
            }
            if ((int) $row['round'] >= $maxRounds) {
                $exhausted[] = $row['step_id'];
                continue;
            }
            if (count($items) >= $n) {
                continue;
            }
            $cure = $this->latestCure($row['step_id']);
            if ($cure === '') {
                $exhausted[] = $row['step_id'] . ' (no cure order in its ledger)';
                continue;
            }
            $items[] = $this->item($row, $lanePrefix, count($items) + 1) + $this->cureOf($row['step_id'], $cure);
        }

        return ['items' => $items, 'exhausted' => $exhausted, 'held' => $held];
    }

    /**
     * Promote follow-on steps onto the board as pending rows.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function promote(array $ids): array
    {
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        $seats = [];
        foreach (glob($this->reviews . '/follow-on/*.md') ?: [] as $file) {
            foreach (PlanParser::seats((string) file_get_contents($file), 'follow-on/' . basename($file), basename($file, '.md')) as $seat) {
                $seats[$seat['id']] ??= $seat;
            }
        }
        $promoted = [];
        foreach ($ids as $id) {
            if (isset($index[$id])) {
                throw new RuntimeException("promote: $id is already a board row");
            }
            if (!isset($seats[$id])) {
                throw new RuntimeException("promote: $id is not a step in reviews/follow-on/");
            }
        }
        $parser = new PlanParser($this->root, $this->globalTags);
        foreach ($ids as $id) {
            $seat = $seats[$id];
            $seatFile = 'seats/' . $id . '.md';
            self::ensureDir($this->reviews . '/seats');
            self::atomicWrite($this->reviews . '/' . $seatFile, PlanParser::seatFileText($seat));
            $this->mirror($this->reviews . '/' . $seatFile);
            $edges = $parser->prereqEdges($seat, []);
            $row = PlanParser::rowFromSeat($seat, $seatFile, $parser->seatLocks($seat)['locks'], self::now());
            $row['prereqs'] = self::joinCell(array_map(static fn (string $p): string => isset($index[$p]) || in_array($p, $ids, true) ? $p : 'follow-on:' . $p, $edges['hard']));
            $row['soft_prereqs'] = self::joinCell(array_map(static fn (string $p): string => isset($index[$p]) || in_array($p, $ids, true) ? $p : 'follow-on:' . $p, $edges['soft']));
            $rows[] = $row;
            $index[$id] = count($rows) - 1;
            $this->ledger($id, ['event' => 'promote', 'from' => $seat['source'] . ':' . $seat['line']]);
            $promoted[] = $id;
        }
        foreach ($rows as $i => $row) {
            foreach (['prereqs', 'soft_prereqs'] as $col) {
                $rows[$i][$col] = self::joinCell(array_map(static fn (string $p): string => str_starts_with($p, 'follow-on:') && in_array(substr($p, 10), $promoted, true) ? substr($p, 10) : $p, self::listCell($row[$col])));
            }
        }
        $this->writeBoard($rows, 'promote');

        return $promoted;
    }

    /**
     * Admin override: move one row to any status, skipping the claim gates.
     *
     * `running` and `review` are owned states (check() reports either one without a
     * run as a wedge), so setting one needs a run: the given `$run`, else the run the
     * row already has; an unowned row with no `$run` is refused before any write.
     *
     * @return array<string, mixed>
     */
    public function set(string $id, string $status, string $reason, ?int $round = null, string $cure = '', string $sha = '', ?string $run = null): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new RuntimeException("set: status '$status' is not in the enum");
        }
        if (trim($reason) === '') {
            throw new RuntimeException('set: --reason is required; the ledger is the only record of why');
        }
        $seatAmendment = str_starts_with($id, 'seat:');
        if ($status === 'done' && $sha === '' && !$seatAmendment) {
            // Shape before I/O: a done row asserts a landing and must name the sha. A
            // seat:<id> amendment row is the exception: its work is an edit to the
            // gitignored seat file, so there is no commit to name.
            throw new RuntimeException('set: a done row needs --sha (the landing it asserts); nothing was set');
        }
        if ($run !== null) {
            self::assertRunLabel($run);
        }
        $this->lockExclusive();
        $rows = $this->readBoard();
        $index = self::index($rows);
        if (!isset($index[$id])) {
            throw new RuntimeException("set: $id is not a board row");
        }
        if ($sha !== '' && !preg_match('/^[0-9a-f]{7,40}$/', $sha)) {
            throw new RuntimeException("set: --sha '$sha' is not a commit id");
        }
        // next-round dispatches a fix row only with a cure order to hand the fixer.
        if ($status === 'fix' && trim($cure) === '' && $this->latestCure($id) === '') {
            throw new RuntimeException("set: a fix row needs --cure (the fixer's whole order); $id has none in its ledger");
        }
        $landingNote = '';
        if ($status === 'done' && $sha !== '') {
            // Same proof bar as book: the sha is mandatory (refused above) and must survive disk-verify.
            if ($this->verifyGit) {
                $this->git(['fetch', '--quiet', 'origin', 'master']);
            }
            $problem = $this->verifyLanding($sha, null, $landingNote);
            if ($problem !== null) {
                throw new RuntimeException("set: disk-verify failed: $problem; nothing was set");
            }
        }
        $i = $index[$id];
        $owned = in_array($status, ['running', 'review'], true);
        $owner = $run ?? ($rows[$i]['run_id'] !== '-' ? $rows[$i]['run_id'] : null);
        if ($owned && $owner === null) {
            throw new RuntimeException("set: $id has no run, and a $status row without one is a wedge; pass --run R; nothing was set");
        }
        $from = $rows[$i]['status'];
        $rows[$i]['status'] = $status;
        if ($round !== null) {
            $rows[$i]['round'] = (string) $round;
        }
        if ($owned) {
            if ($rows[$i]['run_id'] !== $owner) {
                $rows[$i]['owner'] = 'orchestrator';
            }
            $rows[$i]['run_id'] = (string) $owner;
        } else {
            $rows[$i]['run_id'] = '-';
            $rows[$i]['owner'] = '-';
        }
        $rows[$i]['updated'] = self::now();
        $event = ['event' => 'set', 'from' => $from, 'to' => $status, 'round' => $round, 'reason' => $reason];
        if ($owned) {
            $event['run'] = $owner;
        }
        if (trim($cure) !== '') {
            $event['cure'] = $cure;
        }
        if ($sha !== '') {
            $event['sha'] = $sha;
        }
        if ($landingNote !== '') {
            $event['landing_note'] = $landingNote;
        }
        $md5 = $this->writeBoard($rows, 'set-' . $id);
        $this->ledger($id, $event);
        $result = ['id' => $id, 'from' => $from, 'to' => $status, 'board_md5' => $md5];
        if ($landingNote !== '') {
            $result['landing_note'] = $landingNote;
        }

        return $result;
    }

    // ------------------------------------------------------------------
    // status
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function status(bool $offline): array
    {
        $rows = $this->readBoard();
        $anchor = null;
        if (!$offline) {
            $out = $this->git(['ls-remote', 'origin', 'refs/heads/master']);
            $anchor = $out === null ? 'ls-remote failed' : substr(trim($out), 0, 10);
        }
        $resume = null;
        $newest = 0;
        foreach (glob($this->reviews . '/exec/RESUME-*.md') ?: [] as $file) {
            if (filemtime($file) > $newest) {
                $newest = (int) filemtime($file);
                $resume = $file;
            }
        }
        $active = [];
        $seatRows = [];
        $held = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], ['pending', 'fix'], true) && ($hold = $this->holdReason($row['step_id'])) !== '') {
                $held[] = ['id' => $row['step_id'], 'reason' => $hold];
            }
            if (str_starts_with($row['step_id'], 'seat:') && !in_array($row['status'], self::TERMINAL, true)) {
                $seatRows[] = $row['step_id'];
            }
            if (in_array($row['status'], self::ACTIVE, true) && $row['run_id'] !== '-') {
                $active[$row['run_id']]['rows'][] = $row['step_id'] . ' (' . $row['status'] . ')';
                $active[$row['run_id']]['live'] = self::runIsLive($row['run_id']);
            }
        }
        $fixWaiting = count(array_filter($rows, static fn (array $r): bool => $r['status'] === 'fix' && $r['run_id'] === '-'));
        $check = $this->check();

        return [
            'anchor' => $anchor,
            'resume_doc' => $resume,
            'census' => self::census($rows),
            'runs' => $active,
            'fix_rows_waiting_for_a_round' => $fixWaiting,
            'seat_amendments_owed' => $seatRows,
            'held' => $held,
            'check' => ['ok' => $check['ok'], 'errors' => count($check['errors']), 'warnings' => count($check['warnings'])],
            'board_md5' => md5_file($this->boardPath()),
        ];
    }

    /**
     * A run is live while a `candy-code workflow run … run=<label>` process exists.
     *
     * With `$exceptOwnAncestors`, a carrying process that is an ancestor of this one
     * does not count: the drive-wave and fix-round sweep stages run INSIDE the very
     * workflow process that carries the label, so without this the in-workflow sweep
     * would always see its own run as live and refuse.
     */
    public static function runIsLive(string $run, bool $exceptOwnAncestors = false): bool
    {
        $ancestors = $exceptOwnAncestors ? self::ancestorPids(getmypid() ?: 0) : [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $pid = (int) basename(dirname($file));
            if (isset($ancestors[$pid])) {
                continue;
            }
            $argv = explode("\0", (string) @file_get_contents($file));
            if (in_array('workflow', $argv, true) && preg_grep('/(^|[\s,])run=' . preg_quote($run, '/') . '($|[\s,])/', $argv) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, true> this process and every ancestor, by pid */
    private static function ancestorPids(int $pid): array
    {
        $seen = [];
        while ($pid > 1 && !isset($seen[$pid])) {
            $seen[$pid] = true;
            $stat = (string) @file_get_contents("/proc/$pid/stat");
            // The comm field may hold spaces and parentheses; the ppid is the second
            // field after the LAST closing parenthesis.
            $tail = substr($stat, (int) strrpos($stat, ')') + 2);
            $pid = (int) (explode(' ', $tail)[1] ?? 0);
        }

        return $seen;
    }

    // ------------------------------------------------------------------
    // relock
    // ------------------------------------------------------------------

    /**
     * Recompute every row's locks from its seat file: the annotation line, or the
     * seat body when the annotation names none (see PlanParser::seatLocks()).
     *
     * The seat is the source of truth for locks; this re-derives the board
     * column after a seat amendment or a normalizer fix, and ledgers each change
     * with the source it came from.
     * Rows held by a run are left alone, since a live lane was admitted on the
     * lock set it has.
     *
     * @return array<string, mixed>
     */
    public function relock(bool $dryRun): array
    {
        $this->lockExclusive();
        $rows = $this->readBoard();
        $parser = new PlanParser($this->root, $this->globalTags);
        $changed = [];
        $skipped = [];
        foreach ($rows as $i => $row) {
            $file = $this->reviews . '/' . $row['seat_file'];
            if ($row['seat_file'] === '-' || !is_file($file)) {
                continue;
            }
            $seat = PlanParser::seats((string) file_get_contents($file), $row['seat_file'])[0] ?? null;
            if ($seat === null) {
                continue;
            }
            // Preserve migration-era losses in the row's own ledger before anything else:
            // dropped lock tokens and prose prereq notes are evidence, and a re-run must
            // never duplicate them (see persistMigrationLosses).
            if (!$dryRun) {
                $this->persistMigrationLosses($row['step_id'], $seat, $parser);
            }
            if (in_array($row['status'], self::TERMINAL, true)) {
                // A finished row's locks guard nothing (only ACTIVE rows hold them), so its
                // lock column is never re-derived. (Its migration-loss events above are still
                // archived, once each.)
                continue;
            }
            $derived = $parser->seatLocks($seat, $row['target']);
            $locks = self::joinCell($derived['locks']);
            if ($locks === $row['locks']) {
                continue;
            }
            if (in_array($row['status'], self::ACTIVE, true) && $row['run_id'] !== '-') {
                $skipped[] = $row['step_id'];
                continue;
            }
            $changed[] = ['id' => $row['step_id'], 'from' => $row['locks'], 'to' => $locks, 'source' => $derived['source']];
            $rows[$i]['locks'] = $locks;
            $rows[$i]['updated'] = self::now();
        }
        if (!$dryRun && $changed !== []) {
            $this->writeBoard($rows, 'relock');
            foreach ($changed as $c) {
                $this->ledger($c['id'], ['event' => 'relock', 'from' => $c['from'], 'to' => $c['to'], 'source' => $c['source']]);
            }
        }

        return ['dry_run' => $dryRun, 'changed' => $changed, 'skipped_active' => $skipped];
    }

    /**
     * Ledger the losses a migration can quietly cause: lock tokens the normalizer
     * discarded, and prereq prose that never became an edge. Both are written once —
     * the event names act as their own idempotence sentinel — so the board's history
     * carries what the columns do not.
     *
     * @param array<string, mixed> $seat
     */
    private function persistMigrationLosses(string $id, array $seat, PlanParser $parser): void
    {
        $seen = [];
        foreach ($this->ledgerEvents($id) as $event) {
            $seen[(string) ($event['event'] ?? '')] = true;
        }
        if (!isset($seen['migrate-dropped-lock-tokens'])) {
            $dropped = $parser->normalizeLocks($seat['annotation']['locks'] ?? '', $seat['target'])['dropped'];
            if ($dropped !== []) {
                $this->ledger($id, ['event' => 'migrate-dropped-lock-tokens', 'tokens' => $dropped]);
            }
        }
        if (!isset($seen['migrate-prereq-notes'])) {
            // Passing an empty known-set keeps this pass about notes only: dangling
            // reporting belongs to the migration itself, not to a loss-archiving run.
            $notes = $parser->prereqEdges($seat, [])['notes'];
            if ($notes !== []) {
                $this->ledger($id, ['event' => 'migrate-prereq-notes', 'notes' => $notes]);
            }
        }
    }

    // ------------------------------------------------------------------
    // sweep
    // ------------------------------------------------------------------

    /**
     * Remove one run's lane residue: worktrees under /tmp/rp-<run>-*, their
     * lane/<run>-* branches, and the /tmp/rp-<run>-* directories.
     *
     * Scoped by the run label alone, so a sweep can never reach another run's
     * live lanes; a blanket `git worktree prune` is deliberately absent.
     *
     * @return array<string, mixed>
     */
    public function sweep(string $run, bool $dryRun, bool $force = false): array
    {
        self::assertRunLabel($run);
        if (!$dryRun && !$force) {
            if (self::runIsLive($run, true)) {
                // Sweeping a live run deletes its lanes' worktrees under it mid-flight.
                throw new RuntimeException("sweep: run $run still has a live workflow process; let it finish, or pass --force with a recorded reason");
            }
            // The run's own workflow process is excluded above so the sweep STAGE can run,
            // which also exempts a sweep an agent inside that run might start. The board
            // tells the two apart: the sweep stage runs after book, when no row of the run
            // is still `running`; a lane mid-flight still has its row `running`.
            $inFlight = array_column(array_filter($this->readBoard(), static fn (array $r): bool => $r['run_id'] === $run && $r['status'] === 'running'), 'step_id');
            if ($inFlight !== []) {
                throw new RuntimeException("sweep: run $run still has running rows (" . implode(', ', array_slice($inFlight, 0, 5)) . (count($inFlight) > 5 ? ' …' : '') . '); their lanes may be mid-flight. Book or release the run first, or pass --force with a recorded reason');
            }
        }
        $prefix = "/tmp/rp-$run-";
        $out = ['run' => $run, 'dry_run' => $dryRun, 'worktrees' => [], 'branches' => [], 'dirs' => []];
        foreach (explode("\n", (string) $this->git(['worktree', 'list', '--porcelain'])) as $line) {
            if (str_starts_with($line, 'worktree ') && str_starts_with(substr($line, 9), $prefix)) {
                $out['worktrees'][] = substr($line, 9);
            }
        }
        foreach (explode("\n", trim((string) $this->git(['for-each-ref', '--format=%(refname:short)', "refs/heads/lane/$run-*"]))) as $ref) {
            if ($ref !== '') {
                $out['branches'][] = $ref;
            }
        }
        foreach (glob($prefix . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $out['dirs'][] = $dir;
        }
        if ($dryRun) {
            return $out;
        }
        $failed = [];
        foreach ($out['worktrees'] as $wt) {
            if ($this->git(['worktree', 'remove', '--force', $wt]) === null) {
                $failed[] = "worktree $wt";
            }
        }
        foreach ($out['branches'] as $ref) {
            if ($this->git(['branch', '-D', $ref]) === null) {
                $failed[] = "branch $ref";
            }
        }
        foreach ($out['dirs'] as $dir) {
            $real = realpath($dir);
            if ($real === false || !str_starts_with($real . '/', $prefix)) {
                $failed[] = "dir $dir (resolves outside $prefix*)";
                continue;
            }
            if ($this->pipe(['rm', '-rf', '--', $real]) === null) {
                $failed[] = "dir $dir";
            }
        }
        $out['failed'] = $failed;
        $out['left'] = count(glob($prefix . '*') ?: []);

        return $out;
    }

    // ------------------------------------------------------------------
    // process helpers
    // ------------------------------------------------------------------

    /** @param list<string> $args */
    public function git(array $args, ?int &$code = null): ?string
    {
        return $this->pipe(array_merge(['git', '-C', $this->root], $args), null, $code);
    }

    /**
     * @param list<string> $cmd
     * @param-out int $code
     */
    public function pipe(array $cmd, ?string $stdin = null, ?int &$code = null): ?string
    {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            $code = -1;

            return null;
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return $code === 0 ? $out : null;
    }

    /**
     * Has any commit for this step landed? A verified landing in the ledger answers
     * yes; otherwise the commit's presence on master decides: a sha the ledger only
     * claimed (it failed disk-verify) that master contains, or a master commit that
     * names the step. Without the presence check a landing that failed the identity
     * or body law, or one pushed before its chain died, would be re-implemented.
     */
    private function hasLanded(string $stepId): bool
    {
        if ($this->latestLanding($stepId) !== '') {
            return true;
        }
        if (!$this->verifyGit) {
            return false;
        }
        foreach ($this->ledgerEvents($stepId) as $event) {
            $claimed = $event['claimed_sha'] ?? null;
            if (is_string($claimed) && preg_match('/^[0-9a-f]{7,40}$/', $claimed)
                && $this->git(['merge-base', '--is-ancestor', $claimed, 'origin/master'], $code) !== null && $code === 0) {
                return true;
            }
        }
        if (!preg_match('/^[A-Za-z0-9:-]+$/', $stepId)) {
            // Ids carry no ERE metacharacters; anything else is not probed by pattern.
            return false;
        }
        // Whole-id match: a commit naming step 011 says nothing about step 01.
        $named = $this->git(['log', '--format=%H', '-E', '--grep=(^|[^A-Za-z0-9-])' . $stepId . '([^A-Za-z0-9]|$)', 'origin/master']);

        return $named !== null && trim($named) !== '';
    }

    /** The newest landed sha a step's ledger records ('' when none ever landed). */
    private function latestLanding(string $stepId): string
    {
        $sha = '';
        foreach ($this->ledgerEvents($stepId) as $event) {
            if (is_string($event['sha'] ?? null) && $event['sha'] !== '') {
                $sha = $event['sha'];
            }
        }

        return $sha;
    }

    private function latestCure(string $stepId): string
    {
        $cure = '';
        foreach ($this->ledgerEvents($stepId) as $event) {
            if (is_string($event['cure'] ?? null) && $event['cure'] !== '') {
                $cure = $event['cure'];
            }
        }

        return $cure;
    }
}

/**
 * Reads the legacy plan, the follow-on files and the 5-column queue, and
 * writes the 13-column board, the per-step seat files and the split-out docs.
 * Kept separate from ReviewBoard because it is one-shot: after the cut-over
 * only `promote` still reuses its seat and prereq parsing.
 */
final class PlanParser
{
    private const SEAT_HEADING = '/^### ([a-z][a-z0-9-]*-STEP-\d+)(?=\s|$)/';

    /** Words that make a body prereq conditional: it orders, it never blocks. */
    private const SOFT_MARKERS = '/\b(if|or|pointer|either order|recommended|optional|soft|unless|ideally|preferably|coordinate)\b/i';

    /** @var array<string, array<string, string>> target => annotation id => step id */
    private array $annotationIds = [];

    public function __construct(private readonly string $root, public array $globalTags = ReviewBoard::GLOBAL_TAGS)
    {
    }

    /**
     * Split a markdown file into its `### <id>` step sections.
     *
     * A seat runs to the next seat heading, the next `## ` heading, or the
     * target's `_Overflow → …_` footer. Inner `### LOW (DD)`-style headings
     * stay inside the seat: they are part of its body, and the old selector's
     * habit of stopping at any `###` silently truncated those seats.
     *
     * @return list<array{id: string, target: string, source: string, line: int, text: string, annotation: array<string, string>|null}>
     */
    public static function seats(string $markdown, string $source, ?string $onlyTarget = null, int $firstLine = 1): array
    {
        $seats = [];
        $cur = null;
        foreach (explode("\n", $markdown) as $n => $line) {
            if (preg_match(self::SEAT_HEADING, $line, $m)) {
                if ($cur !== null) {
                    $seats[] = self::finishSeat($cur);
                }
                $target = (string) preg_replace('/-STEP-\d+$/', '', $m[1]);
                $cur = ($onlyTarget !== null && $target !== $onlyTarget)
                    ? null
                    : ['id' => $m[1], 'target' => $target, 'source' => $source, 'line' => $n + $firstLine, 'lines' => [$line]];
                continue;
            }
            if (str_starts_with($line, '## ') || str_starts_with($line, '_Overflow → ')) {
                if ($cur !== null) {
                    $seats[] = self::finishSeat($cur);
                }
                $cur = null;
                continue;
            }
            if ($cur !== null) {
                $cur['lines'][] = $line;
            }
        }
        if ($cur !== null) {
            $seats[] = self::finishSeat($cur);
        }

        return $seats;
    }

    /**
     * @param array{id: string, target: string, source: string, line: int, lines: list<string>} $cur
     * @return array{id: string, target: string, source: string, line: int, text: string, annotation: array<string, string>|null}
     */
    private static function finishSeat(array $cur): array
    {
        $lines = $cur['lines'];
        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }
        $annotation = null;
        foreach ($lines as $l) {
            if (preg_match('/^- annotation id (.+?) \| covers (.*?) \| bucket (\S+) \| est (\d+) min \| prereqs (.*?) \| locks (.*)$/', $l, $m)) {
                $annotation = ['aid' => $m[1], 'covers' => $m[2], 'bucket' => $m[3], 'est' => $m[4], 'prereqs' => $m[5], 'locks' => $m[6]];
                break;
            }
        }

        return ['id' => $cur['id'], 'target' => $cur['target'], 'source' => $cur['source'], 'line' => $cur['line'], 'text' => implode("\n", $lines), 'annotation' => $annotation];
    }

    /**
     * The seat file body: provenance line, then the section verbatim with retired scratch paths rewritten.
     *
     * @param array{id: string, source: string, line: int, text: string} $seat
     */
    public static function seatFileText(array $seat): string
    {
        $text = (string) preg_replace('#/tmp/opencode\b/?#', '/tmp/rp-<lane>/', $seat['text']);

        return "<!-- seat {$seat['id']} — verbatim from reviews/{$seat['source']}:{$seat['line']}; retired scratch paths rewritten to /tmp/rp-<lane>/ -->\n" . $text . "\n";
    }

    /**
     * @param array{id: string, target: string, annotation: array<string, string>|null, text: string} $seat
     * @param list<string> $locks
     * @return array<string, string>
     */
    public static function rowFromSeat(array $seat, string $seatFile, array $locks, string $now): array
    {
        $heading = strtok($seat['text'], "\n") ?: '';
        $severity = 'UNKNOWN';
        if (preg_match('/\b(CRITICAL|HIGH|MEDIUM|LOW)\b/', $heading, $m)) {
            $severity = $m[1];
        } elseif (preg_match('/\[(critical|high|medium|low)\]/', $seat['annotation']['covers'] ?? '', $m)) {
            $severity = strtoupper($m[1]);
        }

        return [
            'step_id' => $seat['id'], 'target' => $seat['target'], 'severity' => $severity,
            'est_min' => (string) (int) ($seat['annotation']['est'] ?? 0), 'status' => 'pending',
            'prereqs' => '-', 'soft_prereqs' => '-', 'locks' => ReviewBoard::joinCell($locks), 'round' => '0',
            'run_id' => '-', 'owner' => '-', 'seat_file' => $seatFile, 'updated' => $now,
        ];
    }

    /** @param list<array<string, mixed>> $seats */
    public function learnAnnotationIds(array $seats): void
    {
        foreach ($seats as $seat) {
            $aid = $seat['annotation']['aid'] ?? null;
            if (is_string($aid) && !str_contains($aid, ' ') && !preg_match('/^STEP-\d+$/', $aid)) {
                $this->annotationIds[$seat['target']][$aid] ??= $seat['id'];
            }
        }
    }

    public static function canonical(string $target, string $prefix, string $num): string
    {
        $t = $prefix !== '' ? rtrim($prefix, '-') : $target;

        return sprintf('%s-STEP-%02d', $t, (int) $num);
    }

    /**
     * Parse a seat's prereqs from BOTH spellings into hard and soft edges.
     *
     * The annotation field (`| prereqs <ids> |`) is canonical and always hard.
     * A body `- Prereq:` line is hard unless it is conditional; ids that only
     * appear inside parentheses, or that are named by annotation id (S02,
     * MM07, sap-S06 …) rather than STEP id, are ordering hints and go soft.
     *
     * @param array<string, mixed> $seat
     * @param array<string, true> $known every step id that exists anywhere
     * @return array{hard: list<string>, soft: list<string>, notes: list<string>, dangling: list<string>}
     */
    public function prereqEdges(array $seat, array $known): array
    {
        $target = $seat['target'];
        $hard = [];
        $soft = [];
        $notes = [];
        $field = $seat['annotation']['prereqs'] ?? '—';
        foreach (preg_split('/\s*[,;]\s*/', trim($field)) ?: [] as $tok) {
            $tok = trim($tok, " .");
            if ($tok === '' || $tok === '—' || $tok === '-') {
                continue;
            }
            if (preg_match('/^([a-z][a-z0-9-]*-)STEP-(\d+)$/', $tok, $m)) {
                $hard[] = self::canonical($target, $m[1], $m[2]);
            } else {
                $notes[] = "annotation prereq token '$tok'";
            }
        }
        foreach (explode("\n", $seat['text']) as $line) {
            if (!preg_match('/^- Prereqs?:\s*(.*)$/', $line, $m)) {
                continue;
            }
            if (preg_match('/^\s*(none|—)(?![a-z])/i', $m[1])) {
                // "none — but steps 14/29/30 chain AFTER this" names dependents, not prereqs.
                $notes[] = 'body prereq declares none: ' . $m[1];
                continue;
            }
            [$main, $paren] = self::splitParens($m[1]);
            foreach (self::stepIds($paren, $target) as $id) {
                $soft[] = $id;
            }
            foreach ($this->annotationRefs($paren . ' ' . $main, $target) as $id) {
                $soft[] = $id;
            }
            $main = (string) preg_replace_callback('/\bSTEPS\s+((?:\d+\s*(?:[,\/]|and)\s*)*\d+)/i', static fn (array $mm): string => 'STEP-' . preg_replace('/\s*(?:[,\/]|and)\s*/', '/', $mm[1]), $main);
            foreach (preg_split('/\s*(?:[,;+]|\band\b)\s*/', $main) ?: [] as $tok) {
                $ids = self::stepIds($tok, $target);
                if ($ids === []) {
                    $t = trim($tok, " .");
                    if ($t !== '' && !preg_match('/^(none|—|-)$/i', $t)) {
                        $notes[] = "body prereq prose '$t'";
                    }
                    continue;
                }
                if (preg_match(self::SOFT_MARKERS, (string) preg_replace('/(?:[a-z][a-z0-9-]*-)?STEP-\d+(?:\/\d+)*/', '', $tok))) {
                    array_push($soft, ...$ids);
                } else {
                    array_push($hard, ...$ids);
                }
            }
        }
        $self = $seat['id'];
        $hard = array_values(array_unique(array_filter($hard, static fn (string $id): bool => $id !== $self)));
        $soft = array_values(array_unique(array_filter($soft, static fn (string $id): bool => $id !== $self && !in_array($id, $hard, true))));
        $dangling = $known === [] ? [] : array_values(array_filter(array_merge($hard, $soft), static fn (string $id): bool => !isset($known[$id])));
        $soft = $known === [] ? $soft : array_values(array_filter($soft, static fn (string $id): bool => isset($known[$id])));

        return ['hard' => $hard, 'soft' => $soft, 'notes' => $notes, 'dangling' => $dangling];
    }

    /** @return array{0: string, 1: string} text outside parentheses, text inside them */
    public static function splitParens(string $text): array
    {
        $main = '';
        $paren = '';
        $depth = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if ($ch === '(') {
                $depth++;
                $paren .= ' ';
                continue;
            }
            if ($ch === ')' && $depth > 0) {
                $depth--;
                $paren .= ' ';
                continue;
            }
            if ($depth > 0) {
                $paren .= $ch;
            } else {
                $main .= $ch;
            }
        }

        return [$main, $paren];
    }

    /** @return list<string> */
    public static function stepIds(string $text, string $target): array
    {
        $ids = [];
        if (preg_match_all('/(?<![a-z0-9-])((?:[a-z][a-z0-9-]*-)?)STEP-(\d+)((?:\/\d+)*)/', $text, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $ids[] = self::canonical($target, $m[1], $m[2]);
                foreach (array_filter(explode('/', $m[3])) as $more) {
                    $ids[] = self::canonical($target, $m[1], $more);
                }
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private function annotationRefs(string $text, string $target): array
    {
        $ids = [];
        foreach ($this->annotationIds[$target] ?? [] as $aid => $stepId) {
            if (preg_match('/(?<![A-Za-z0-9-])' . preg_quote($aid, '/') . '(?![A-Za-z0-9])/', $text)) {
                $ids[] = $stepId;
            }
        }

        return $ids;
    }

    /**
     * Normalize a raw `locks` annotation field into repo-root-relative paths and @tags.
     *
     * @return array{locks: list<string>, dropped: list<string>}
     */
    public function normalizeLocks(string $raw, string $target): array
    {
        $locks = [];
        $dropped = [];
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^(—|-)\.?$/', $raw)) {
            return ['locks' => [], 'dropped' => []];
        }
        $targetDir = is_dir($this->root . '/' . $target) ? $target : null;
        foreach (preg_split('/\s*;\s*|,\s+/', $raw) ?: [] as $tok) {
            // Only trailing dots are punctuation: a leading one is part of `.github/...` or `.vhs/`.
            $tok = rtrim(ltrim($tok, " `'\""), " .,`'\"");
            if ($tok === '' || $tok === '—' || $tok === '-') {
                continue;
            }
            $tag = $this->lockTag($tok, $target);
            if ($tag !== null) {
                $locks[] = $tag;
                continue;
            }
            $pieces = preg_split('/\s+/', $tok) ?: [];
            $paths = [];
            foreach ($pieces as $piece) {
                $piece = (string) preg_replace('/(\.[A-Za-z0-9]+)(?::[\d:,\-]+|::\S*)$/', '$1', rtrim(ltrim($piece, " `'\""), " .,`'\""));
                // A line-range suffix on an extensionless file (`bin/tool:488-489`) is a
                // location, not part of the path: without this the whole token was dropped.
                $piece = (string) preg_replace('/(?<=[A-Za-z0-9_]):\d[\d:,\-]*$/', '', $piece);
                // A bare `.golden` names a file kind, not a file: lock it only if it exists.
                if (preg_match('/^\.[A-Za-z0-9_-]+$/', $piece) && !file_exists($this->root . '/' . $piece) && !file_exists($this->root . '/' . $target . '/' . $piece)) {
                    $paths = null;
                    break;
                }
                $piece = (string) preg_replace('#^/home/sites/sugarcraft/#', '', $piece);
                // A bare version number (`10.0.8`) passes the extension test but names no file.
                if (preg_match('/^\d+(?:\.\d+)+$/', $piece)) {
                    $paths = null;
                    break;
                }
                if (!preg_match('/^[A-Za-z0-9_.\-\/*{},]+$/', $piece) || str_starts_with($piece, '/') || str_contains($piece, '..')
                    || !(str_contains($piece, '/') || preg_match('/\.[A-Za-z0-9]+$/', $piece) || is_dir($this->root . '/' . $piece))) {
                    $paths = null;
                    break;
                }
                $paths[] = $piece;
            }
            if ($paths === null || $paths === []) {
                $dropped[] = $tok;
                continue;
            }
            foreach ($paths as $path) {
                foreach (self::braceExpand($path) as $expanded) {
                    $locks[] = $this->rootRelative($expanded, $targetDir);
                }
            }
        }

        return ['locks' => array_values(array_unique($locks)), 'dropped' => $dropped];
    }

    /**
     * A seat's locks: the annotation's `| locks …` field, and when that yields none,
     * the seat body. Consolidation wrote `locks —` into many annotations whose body
     * still declares a `- Locks:` line, or at least names the files it edits in a
     * `- File(s):` / `- Paths:` line; a row derived from the annotation alone then
     * dispatched beside every other lane with no conflict signal. Body-derived paths
     * must exist on disk (prose is looser than the annotation grammar, and a lock
     * on a path that does not exist guards nothing).
     *
     * @param array{target: string, text: string, annotation: array<string, string>|null} $seat
     * @param string|null $target the board row's target (defaults to the seat id's prefix)
     * @return array{locks: list<string>, dropped: list<string>, source: string}
     */
    public function seatLocks(array $seat, ?string $target = null): array
    {
        $target ??= $seat['target'];
        $fromAnnotation = $this->normalizeLocks($seat['annotation']['locks'] ?? '', $target);
        if ($fromAnnotation['locks'] !== []) {
            return $fromAnnotation + ['source' => 'annotation'];
        }
        $lines = ['locks' => [], 'files' => []];
        foreach (explode("\n", $seat['text']) as $line) {
            if (preg_match('/^\s*[-*]\s*(?:\*\*)?Locks?(?:\*\*)?\s*:\s*(?:\*\*)?\s*(.*)$/i', $line, $m)) {
                $lines['locks'][] = $m[1];
            } elseif (preg_match('/^\s*[-*]\s*(?:\*\*)?(?:File\(s\)|Files?|Paths?)(?:\*\*)?\s*:\s*(?:\*\*)?\s*(.*)$/i', $line, $m)) {
                $lines['files'][] = $m[1];
            }
        }
        // Tags a Locks: line declares (`gen:<pkg>-api`, GENAPI) always ride along, whether
        // the paths come from that line, from File(s), or nowhere: a step that only
        // regenerates its package's API page still serializes on that page.
        $tags = [];
        $paths = ['locks' => [], 'files' => []];
        foreach ($lines as $kind => $texts) {
            foreach ($texts as $text) {
                if ($kind === 'locks' && preg_match('/\bgen[:-]|\bGENAPI\b/i', $text)) {
                    $tags[] = (string) $this->lockTag('gen-docs', $target);
                }
                // A directory in a File(s) line is where new files go, not a declared
                // lock; only an explicit Locks: line may claim a tree.
                array_push($paths[$kind], ...$this->existingPaths($text, $target, $kind === 'locks'));
            }
        }
        $tags = array_values(array_unique($tags));
        foreach (['locks', 'files'] as $kind) {
            if ($paths[$kind] !== []) {
                return ['locks' => array_values(array_unique([...$tags, ...$paths[$kind]])), 'dropped' => $fromAnnotation['dropped'], 'source' => 'seat-body-' . $kind];
            }
        }
        if ($tags !== []) {
            return ['locks' => $tags, 'dropped' => $fromAnnotation['dropped'], 'source' => 'seat-body-locks'];
        }

        return $fromAnnotation + ['source' => 'annotation'];
    }

    /**
     * Repo paths named in free text that exist on disk, resolved like a lock (package-
     * relative when the target has a directory). Existence is the filter: prose also
     * holds release asset names, version strings and ratios that look like paths.
     *
     * @return list<string>
     */
    public function existingPaths(string $text, string $target, bool $allowDirs = true): array
    {
        $targetDir = is_dir($this->root . '/' . $target) ? $target : null;
        preg_match_all('#(?<![A-Za-z0-9_./~:-])([A-Za-z0-9_.-]*[A-Za-z0-9_-]/[A-Za-z0-9_./*{},-]*[A-Za-z0-9_*}/]|[A-Za-z0-9_-][A-Za-z0-9_.-]*\.[A-Za-z][A-Za-z0-9]{0,5})(?![A-Za-z0-9_/])#', $text, $m);
        $found = [];
        foreach ($m[1] as $token) {
            foreach (self::braceExpand(rtrim($token, '.,')) as $path) {
                $path = $this->rootRelative($path, $targetDir);
                if ((!$allowDirs && str_ends_with($path, '/')) || str_contains($path, '..') || str_starts_with($path, 'reviews/')) {
                    continue;
                }
                if (file_exists($this->root . '/' . rtrim($path, '/')) || (strpbrk($path, '*?[') !== false && (glob($this->root . '/' . $path) ?: []) !== [])) {
                    $found[] = $path;
                }
            }
        }

        return array_values(array_unique($found));
    }

    private function lockTag(string $tok, string $target): ?string
    {
        $lower = strtolower($tok);
        $word = null;
        if (preg_match('/gen-docs|gen-api-reference/', $lower)) {
            $word = 'gen-docs';
        } elseif (preg_match('/^(goldens|lang-fanout|ci-gate|web-dist|suite-figure)$/', $lower, $m)) {
            $word = $m[1];
        } elseif (preg_match('/^\.(golden|ansi)$/', $lower)) {
            // A seat naming the golden file kind serializes on the package's goldens.
            $word = 'goldens';
        }
        if ($word === null) {
            return null;
        }

        return in_array($word, $this->globalTags, true) ? '@' . $word : '@' . $word . ':' . $target;
    }

    private function rootRelative(string $path, ?string $targetDir): string
    {
        $exists = fn (string $p): bool => file_exists($this->root . '/' . rtrim($p, '/')) || (strpbrk($p, '*?[') !== false && (glob($this->root . '/' . $p) ?: []) !== []);
        $first = explode('/', rtrim($path, '/'))[0];
        $topLevel = $first !== '' && is_dir($this->root . '/' . $first);
        if ($targetDir !== null && $path !== $targetDir && !str_starts_with($path, $targetDir . '/')) {
            // Package-relative unless the path only makes sense from the repo root:
            // prefer whichever spelling exists; a new file under a root dir stays root-relative.
            $local = $targetDir . '/' . $path;
            if ($exists($local) || !$topLevel) {
                $path = $local;
            }
        }
        if (!str_ends_with($path, '/') && strpbrk($path, '*?[') === false && is_dir($this->root . '/' . $path)) {
            $path .= '/';
        }

        return $path;
    }

    /** @return list<string> */
    public static function braceExpand(string $path): array
    {
        if (!preg_match('/^(.*?)\{([^{}]*)\}(.*)$/', $path, $m)) {
            return [$path];
        }
        $out = [];
        foreach (explode(',', $m[2]) as $alt) {
            foreach (self::braceExpand($m[1] . $alt . $m[3]) as $expanded) {
                $out[] = $expanded;
            }
        }

        return $out;
    }

    /**
     * The retired selector's token normalizer, kept only so `migrate` can report which
     * of its tokens were malformed and what each became.
     *
     * @param array{target: string, text: string} $seat
     * @return list<string>
     */
    public static function legacyTokens(array $seat): array
    {
        $pkg = $seat['target'];
        $norm = static function (string $tok) use ($pkg): ?string {
            $tok = trim((string) preg_replace('/\s*\(.*?\)\s*$/', '', trim($tok)));
            if ($tok === '' || $tok === '—' || !str_contains($tok, 'STEP-')) {
                return null;
            }

            return preg_match('/^(candy|sugar|tooling|docs)-/', $tok) ? $tok : $pkg . '-' . $tok;
        };
        $out = [];
        if (preg_match('/^- Prereq:\s*(.+)$/m', $seat['text'], $m)) {
            foreach (preg_split('/[,;]\s*/', $m[1]) ?: [] as $t) {
                $x = $norm($t);
                if ($x !== null && !preg_match('/^[a-z][a-z0-9-]*-STEP-\d+$/', $x)) {
                    $out[] = $x;
                }
            }
        }

        return $out;
    }
}

/**
 * One-shot cut-over from the legacy workset to the board + seat-file layout.
 */
final class Migrator
{
    public function __construct(private readonly ReviewBoard $board, private readonly string $root, private readonly string $reviews)
    {
    }

    /** @return array<string, mixed> */
    public function run(bool $promoteReferenced): array
    {
        $boardPath = $this->board->boardPath();
        $legacy = explode("\n", rtrim((string) file_get_contents($boardPath), "\n"));
        if (explode("\t", $legacy[0]) !== ReviewBoard::LEGACY_HEADER) {
            throw new RuntimeException('migrate: the board is not the legacy 5-column queue (already migrated?)');
        }
        foreach (['plan_review.full.md', 'plan_review.queue.legacy.tsv', 'DECISIONS.md'] as $f) {
            if (file_exists($this->reviews . '/' . $f)) {
                throw new RuntimeException("migrate: reviews/$f already exists; refusing to run twice");
            }
        }
        $planText = (string) file_get_contents($this->reviews . '/plan_review.md');
        $planLines = explode("\n", $planText);
        $sections = self::sections($planLines);
        $parser = new PlanParser($this->root, $this->board->globalTags);

        $planSeats = [];
        foreach ($sections['targets'] as [$name, $from, $to]) {
            $chunk = implode("\n", array_slice($planLines, $from, $to - $from));
            foreach (PlanParser::seats($chunk, 'plan_review.full.md', null, $from + 1) as $seat) {
                $planSeats[$seat['id']] ??= $seat;
            }
        }
        $followSeats = [];
        foreach (glob($this->reviews . '/follow-on/*.md') ?: [] as $file) {
            foreach (PlanParser::seats((string) file_get_contents($file), 'follow-on/' . basename($file)) as $seat) {
                $followSeats[$seat['id']] ??= $seat;
            }
        }
        $parser->learnAnnotationIds(array_values($planSeats));
        $parser->learnAnnotationIds(array_values($followSeats));
        $known = array_fill_keys(array_merge(array_keys($planSeats), array_keys($followSeats)), true);

        $now = ReviewBoard::now();
        $rows = [];
        $ledger = [];
        $report = ['legacy_rows' => 0, 'seat_from_plan' => 0, 'seat_from_follow_on' => 0, 'no_seat' => [], 'dropped_lock_tokens' => 0,
            'prereq_notes' => 0, 'dangling_prereqs' => [], 'legacy_malformed_tokens' => [], 'promoted' => [], 'ledger_rows' => 0];
        foreach (array_slice($legacy, 1) as $n => $line) {
            $c = explode("\t", $line);
            if (count($c) !== 5) {
                throw new RuntimeException('migrate: legacy line ' . ($n + 2) . ' does not have 5 cells');
            }
            [$target, $id, $sev, $est, $col5] = $c;
            $status = strtok(trim($col5), ' ') ?: '';
            if (!in_array($status, ReviewBoard::STATUSES, true)) {
                throw new RuntimeException("migrate: $id status token '$status' is not in the enum");
            }
            $seat = $planSeats[$id] ?? $followSeats[$id] ?? null;
            $report['legacy_rows']++;
            $row = ['step_id' => $id, 'target' => $target, 'severity' => $sev, 'est_min' => $est, 'status' => $status,
                'prereqs' => '-', 'soft_prereqs' => '-', 'locks' => '-', 'round' => '0', 'run_id' => '-', 'owner' => '-', 'seat_file' => '-', 'updated' => $now];
            if ($seat !== null) {
                $report[isset($planSeats[$id]) ? 'seat_from_plan' : 'seat_from_follow_on']++;
                $row['seat_file'] = 'seats/' . $id . '.md';
            } else {
                $report['no_seat'][] = "$id ($status)";
            }
            if (trim($col5) !== $status) {
                $ledger[$id] = trim($col5);
            }
            $rows[$id] = ['row' => $row, 'seat' => $seat];
        }

        // Promote referenced follow-on steps (transitively) before edges are spelled.
        $promote = [];
        if ($promoteReferenced) {
            $queue = [];
            foreach ($rows as $id => $r) {
                if ($r['seat'] !== null && !in_array($r['row']['status'], ReviewBoard::TERMINAL, true)) {
                    $queue[] = $r['seat'];
                }
            }
            while ($queue !== []) {
                $seat = array_shift($queue);
                foreach ($parser->prereqEdges($seat, $known)['hard'] as $p) {
                    if (!isset($rows[$p]) && !isset($promote[$p]) && isset($followSeats[$p])) {
                        $promote[$p] = true;
                        $queue[] = $followSeats[$p];
                    }
                }
            }
            ksort($promote, SORT_NATURAL);
            foreach (array_keys($promote) as $p) {
                $rows[$p] = ['row' => PlanParser::rowFromSeat($followSeats[$p], 'seats/' . $p . '.md', [], $now), 'seat' => $followSeats[$p]];
                $report['promoted'][] = $p;
            }
        }

        $overrides = self::prereqRulings($this->reviews . '/PREREQ-RULINGS.tsv');
        foreach (array_keys($overrides) as $oid) {
            if (!isset($rows[$oid])) {
                throw new RuntimeException("migrate: PREREQ-RULINGS.tsv rules on $oid, which is not a board row");
            }
        }
        $report['prereq_rulings_applied'] = [];
        $onBoard = array_fill_keys(array_keys($rows), true);
        foreach ($rows as $id => &$r) {
            $seat = $r['seat'];
            if ($seat === null) {
                continue;
            }
            $edges = $parser->prereqEdges($seat, $known);
            if (isset($overrides[$id])) {
                // A human ruling replaces the parsed edges outright: the parse is what was wrong.
                $edges['hard'] = $overrides[$id]['prereqs'];
                $edges['soft'] = $overrides[$id]['soft_prereqs'];
                $report['prereq_rulings_applied'][] = $id;
            }
            $spell = static fn (string $p): string => isset($onBoard[$p]) ? $p : 'follow-on:' . $p;
            $r['row']['prereqs'] = ReviewBoard::joinCell(array_map($spell, array_values(array_filter($edges['hard'], static fn (string $p): bool => isset($known[$p])))));
            $r['row']['soft_prereqs'] = ReviewBoard::joinCell(array_map($spell, $edges['soft']));
            foreach ($edges['dangling'] as $d) {
                $report['dangling_prereqs'][] = "$id -> $d";
            }
            $report['prereq_notes'] += count($edges['notes']);
            $locks = $parser->normalizeLocks($seat['annotation']['locks'] ?? '', $r['row']['target']);
            $r['row']['locks'] = ReviewBoard::joinCell($locks['locks']);
            $report['dropped_lock_tokens'] += count($locks['dropped']);
            foreach (PlanParser::legacyTokens($seat) as $tok) {
                $report['legacy_malformed_tokens'][] = ['step' => $id, 'legacy_token' => $tok, 'prereqs' => $r['row']['prereqs'], 'soft_prereqs' => $r['row']['soft_prereqs']];
            }
            $r['dropped_locks'] = $locks['dropped'];
            $r['prereq_notes'] = $edges['notes'];
        }
        unset($r);
        if ($report['dangling_prereqs'] !== []) {
            throw new RuntimeException("migrate: prereqs name steps that exist nowhere; rule on them before migrating:\n  " . implode("\n  ", $report['dangling_prereqs']));
        }

        // Write everything. The originals survive as plan_review.full.md and plan_review.queue.legacy.tsv.
        $write = function (string $rel, string $bytes): void {
            $abs = $this->reviews . '/' . $rel;
            ReviewBoard::ensureDir(dirname($abs));
            ReviewBoard::atomicWrite($abs, $bytes);
            $this->board->mirror($abs);
        };
        $write('plan_review.full.md', $planText);
        $write('plan_review.queue.legacy.tsv', implode("\n", $legacy) . "\n");
        foreach ($rows as $id => $r) {
            if ($r['seat'] !== null) {
                $write($r['row']['seat_file'], PlanParser::seatFileText($r['seat']));
            }
        }
        $write('DECISIONS.md', self::decisions($planLines, $sections['decisions']));
        foreach ($sections['targets'] as [$name, $from, $to]) {
            $write("targets/$name.md", self::targetPreamble($planLines, $name, $from, $to));
        }
        $write('plan_review.md', self::slimPlan($planLines, $sections));
        foreach ($ledger as $id => $text) {
            $this->board->ledger($id, ['event' => 'migrate', 'legacy_status_text' => $text]);
            $report['ledger_rows']++;
        }
        foreach ($report['prereq_rulings_applied'] as $id) {
            $this->board->ledger($id, ['event' => 'prereq-ruling', 'prereqs' => $overrides[$id]['prereqs'], 'soft_prereqs' => $overrides[$id]['soft_prereqs'], 'reason' => $overrides[$id]['reason']]);
        }
        foreach ($report['promoted'] as $p) {
            $this->board->ledger($p, ['event' => 'promote', 'from' => $followSeats[$p]['source'] . ':' . $followSeats[$p]['line'], 'why' => 'referenced as a hard prereq by a non-terminal row (owner ruling: promote referenced follow-on steps)']);
        }
        // What the normalization could not keep must not silently vanish: per row, the
        // dropped lock tokens and the prose prereq notes land in that step's ledger
        // (same event shapes the relock command writes for an already-migrated board).
        foreach ($rows as $id => $r) {
            if (($r['dropped_locks'] ?? []) !== []) {
                $this->board->ledger($id, ['event' => 'migrate-dropped-lock-tokens', 'tokens' => $r['dropped_locks']]);
                $report['ledger_rows']++;
            }
            if (($r['prereq_notes'] ?? []) !== []) {
                $this->board->ledger($id, ['event' => 'migrate-prereq-notes', 'notes' => $r['prereq_notes']]);
                $report['ledger_rows']++;
            }
        }
        $md5 = $this->board->writeBoard(array_values(array_map(static fn (array $r): array => $r['row'], $rows)), 'migrate');
        $report['board_md5'] = $md5;
        $report['census'] = ReviewBoard::census(array_values(array_map(static fn (array $r): array => $r['row'], $rows)));
        $report['no_seat_count'] = count($report['no_seat']);
        $write('exec/BOARD-MIGRATE.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return $report;
    }

    /**
     * Owner/orchestrator rulings on prereq edges the parse cannot get right
     * (a cycle in the consolidator's own field, prose that reads both ways).
     *
     * @return array<string, array{prereqs: list<string>, soft_prereqs: list<string>, reason: string}>
     */
    public static function prereqRulings(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $header = explode("\t", (string) array_shift($lines));
        if ($header !== ['step_id', 'prereqs', 'soft_prereqs', 'reason']) {
            throw new RuntimeException('PREREQ-RULINGS.tsv header must be step_id, prereqs, soft_prereqs, reason');
        }
        $out = [];
        foreach ($lines as $line) {
            $c = explode("\t", $line);
            if (count($c) !== 4 || trim($c[3]) === '') {
                throw new RuntimeException("PREREQ-RULINGS.tsv row needs 4 cells and a reason: $line");
            }
            $out[$c[0]] = ['prereqs' => ReviewBoard::listCell($c[1]), 'soft_prereqs' => ReviewBoard::listCell($c[2]), 'reason' => $c[3]];
        }

        return $out;
    }

    /**
     * @param list<string> $lines
     * @return array{decisions: array{0: int, 1: int}, targets: list<array{0: string, 1: int, 2: int}>, tail: int}
     */
    public static function sections(array $lines): array
    {
        $h2 = [];
        foreach ($lines as $n => $line) {
            if (str_starts_with($line, '## ')) {
                $h2[] = [$n, substr($line, 3)];
            }
        }
        $find = static function (string $prefix) use ($h2): int {
            foreach ($h2 as [$n, $title]) {
                if (str_starts_with($title, $prefix)) {
                    return $n;
                }
            }
            throw new RuntimeException("migrate: plan has no '## $prefix' section");
        };
        $next = static function (int $at) use ($h2, $lines): int {
            foreach ($h2 as [$n]) {
                if ($n > $at) {
                    return $n;
                }
            }

            return count($lines);
        };
        $dec = $find('Decisions for the user');
        $index = $find('Target-by-target index');
        $tail = $find('Fleet totals');
        $targets = [];
        foreach ($h2 as [$n, $title]) {
            if ($n > $index && $n < $tail) {
                $targets[] = [trim($title), $n, $next($n)];
            }
        }

        return ['decisions' => [$dec, $next($dec)], 'targets' => $targets, 'tail' => $tail, 'index' => $index];
    }

    /**
     * `## Decisions for the user`, re-keyed with stable anchors.
     *
     * The rows are copied verbatim; the only additions are a `### D:<target>:<key>`
     * heading before each row (with the step it governs, when the row names one)
     * so rulings cite an anchor that survives edits instead of a plan line number.
     *
     * @param list<string> $lines
     * @param array{0: int, 1: int} $range
     */
    public static function decisions(array $lines, array $range): string
    {
        [$from, $to] = $range;
        $out = [
            '# Decisions for the user',
            '',
            '<!-- Moved verbatim from reviews/plan_review.md (now plan_review.full.md lines ' . ($from + 1) . '-' . $to . '). The only additions are the',
            '     `### D:<target>:<key>` anchors: cite those, never a line number. `review-board.php rulings <step>` resolves a step\'s choice. -->',
            '',
        ];
        $target = null;
        $seen = [];
        $rowN = 0;
        foreach (array_slice($lines, $from + 1, $to - $from - 1) as $line) {
            if (preg_match('/^### ([a-z][a-z0-9-]*)\s*$/', $line, $m)) {
                $target = $m[1];
                $out[] = '## ' . $target;
                continue;
            }
            $key = null;
            $step = null;
            if ($target !== null) {
                if (preg_match('/^\*\*(' . '[a-z][a-z0-9-]*-STEP-\d+' . ')\*\* \(annotation/', $line, $m)) {
                    $key = $m[1];
                    $step = $m[1];
                } elseif (preg_match('/^(?:- )?(?:\*\*)?(D-\d+)\b/', $line, $m)) {
                    $key = $m[1];
                    if (preg_match('/\bSTEP-(\d+)\b/', $line, $s) || preg_match('/\(S(\d+)\s*\//', $line, $s)) {
                        $step = sprintf('%s-STEP-%02d', $target, (int) $s[1]);
                    }
                } elseif (preg_match('/^- ([a-z]{1,5}-S(\d+)) \(/', $line, $m)) {
                    $key = $m[1];
                    $step = sprintf('%s-STEP-%02d', $target, (int) $m[2]);
                } elseif (preg_match('/^\d+\. \*\*STEP-(\d+)\b/', $line, $m)) {
                    $step = sprintf('%s-STEP-%02d', $target, (int) $m[1]);
                    $key = $step;
                } elseif (preg_match('/^- \*\*(.+?)\*\*/', $line, $m)) {
                    $rowN++;
                    if (preg_match('/\(([a-z]{1,4}-S\d+)\)/', $m[1], $s)) {
                        $key = $s[1];
                    } elseif (preg_match('/(-\d{3})\b/', $m[1], $s)) {
                        $key = $target . $s[1];
                    } else {
                        $key = 'row-' . $rowN;
                    }
                }
            }
            if ($key !== null) {
                $anchor = "D:$target:$key";
                $seen[$anchor] = ($seen[$anchor] ?? 0) + 1;
                if ($seen[$anchor] > 1) {
                    $anchor .= '-' . $seen[$anchor];
                }
                $out[] = '';
                $out[] = '### ' . $anchor . ($step !== null ? " (step $step)" : '');
            }
            $out[] = $line;
        }

        return implode("\n", $out) . "\n";
    }

    /** @param list<string> $lines */
    public static function targetPreamble(array $lines, string $name, int $from, int $to): string
    {
        $out = ["# $name — target preamble", '', "<!-- The non-seat lines of `## $name` from plan_review.full.md lines " . ($from + 1) . "-$to. Seats live in reviews/seats/. -->", ''];
        $inSeat = false;
        foreach (array_slice($lines, $from + 1, $to - $from - 1) as $line) {
            if (preg_match('/^### [a-z][a-z0-9-]*-STEP-\d+(?=\s|$)/', $line)) {
                $inSeat = true;
                continue;
            }
            if (str_starts_with($line, '_Overflow → ')) {
                $inSeat = false;
            }
            if (!$inSeat) {
                $out[] = $line;
            }
        }

        return rtrim(implode("\n", $out)) . "\n";
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $sections
     */
    public static function slimPlan(array $lines, array $sections): string
    {
        $census = [];
        $inCensus = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '## Census & derivation notes')) {
                $inCensus = true;
                continue;
            }
            if ($inCensus && str_starts_with($line, '## ')) {
                break;
            }
            if ($inCensus) {
                $census[] = $line;
            }
        }
        $tail = array_slice($lines, $sections['tail']);
        $owner = [];
        $keep = false;
        foreach ($tail as $line) {
            if (str_starts_with($line, '## OWNER RULINGS')) {
                $keep = true;
            } elseif (str_starts_with($line, '## ')) {
                $keep = false;
            }
            if ($keep) {
                $owner[] = $line;
            }
        }
        $out = [
            '# Review pipeline plan (board edition, migrated ' . gmdate('Y-m-d') . ')',
            '',
            'This file is the plan\'s header only. It carries no figures: run',
            '`php /home/sites/sugarcraft/prompt_kit/tools/review-board.php status` for the census, and the program doc',
            '`reviews/prompt_review.md` for every rule of execution.',
            '',
            '| What | Where |',
            '|---|---|',
            '| The board (status, prereqs, locks, round, run) | `reviews/plan_review.queue.tsv` — schema: `review-board.php --help` |',
            '| One step\'s contract | `reviews/seats/<step_id>.md` (verbatim from the original plan) |',
            '| Decision rows, stable anchors `D:<target>:<key>` | `reviews/DECISIONS.md` |',
            '| Owner letters and doctrine flips, per step | `reviews/RULINGS.tsv` — `review-board.php rulings <step>` |',
            '| Per-target register preambles | `reviews/targets/<target>.md` |',
            '| Per-step history (verdicts, landings, old status notes) | `reviews/exec/<step_id>/ledger.jsonl` |',
            '| The original 2 MB plan, untouched | `reviews/plan_review.full.md` |',
            '| Non-queued overflow steps | `reviews/follow-on/<target>.md` |',
            '',
            '## Census & derivation notes (generation-time record — the figures here are the 2026-12-15 consolidation\'s, not live)',
        ];
        array_push($out, ...$census);
        $out[] = '## BOT-OPS PRIORITY TIER';
        $out[] = '';
        $out[] = 'Drained 20/20; the table and its directive are history in `plan_review.full.md` (section `## BOT-OPS PRIORITY TIER`).';
        $out[] = '';
        array_push($out, ...$owner);

        return rtrim(implode("\n", $out)) . "\n";
    }
}

/**
 * Command-line front door.
 */
final class ReviewBoardCli
{
    private const HELP = <<<'TXT'
review-board.php — the review pipeline's board CLI (JSON on stdout; exit 1 on any refusal, exit 2 on bad usage)

  migrate [--promote-referenced]     one-shot: legacy 5-col queue + 2 MB plan -> 13-col board, reviews/seats/,
                                     DECISIONS.md, targets/, slim plan_review.md (originals kept as *.full.md / *.legacy.tsv)
  check                              validate the board; exit 1 on any error (run before every dispatch)
  status [--offline]                 anchor (ls-remote), census, live runs, RESUME doc, seat amendments owed
  ready --run R [--n N] [--order shortest|longest] [--many-per-target] [--out ctx.json]
                                     next eligible wave (default 15, max 20, shortest-first, one per target,
                                     prereqs met, locks disjoint from active rows); lanes are <R>-NN-<pkg><step>;
                                     --out writes the workflow context (the `steps` param) and makes its directory.
                                     With --many-per-target, or many_per_target in the profile, rows of one target
                                     run side by side when their locks do not overlap. Under the profile's choice a
                                     row without locks (and without a locks-none ruling) keeps its target to itself;
                                     --many-per-target does not look at that. --one-per-target switches the profile's
                                     choice off for one call. Held rows are listed, not offered
  claim <id>... --run R [--owner O] [--many-per-target] | claim --from ctx.json --run R
                                     pending/fix -> running, owned by run R (all-or-nothing; re-checks prereqs,
                                     follow-ons and lock-disjointness exactly like ready, unless --many-per-target)
  start --run R [--fix] [--n N] [--order O] [--owner WORKFLOW-RUN-ID]
                                     ready and claim in one step, for the first stage of a workflow: prints
                                     {run, claimed, items}. Rows the run already owns are the answer when there are
                                     any, so it may be called again. With --owner the rows belong to that workflow
                                     run: another one that starts with the same label is refused, rows claimed by
                                     hand are taken over. --fix takes the rows that wait for a fix round, with their
                                     cure order. Exit 1 when there is nothing to do
  hold <id> --reason T | unhold <id> --reason T
                                     keep a row out of ready, next-round, start and claim until it is let go; the
                                     reason is in its ledger and in ready, next-round and status
  prereqs <id> [--set IDS | --add IDS | --drop IDS] [--soft] [--reason T]
                                     show or change what a row waits for (IDS ';'-separated, - = none); refuses an
                                     unknown id, a follow-on that is no row yet and a cycle, and writes the change
                                     to the ledger
  release --run R [--reason T]       a dead run's rows: running -> pending (or fix if mid-loop), review resets the
                                     same way (an unowned review row would wedge); clears ownership. A row with a
                                     landing on record goes to fix if a cure exists, else is held in review
  book --from-capture FILE --run R [--context ctx.json] [--wave-log FILE] [--max-rounds 20]
                                     book a drive-wave / fix-round capture: disk-verify landings (ancestry,
                                     identity, empty body, patch-id), flip status, write ledgers + wave log.
                                     Exit 1 when it booked no row, unless this run has booked them before
  book <id> --status S [--sha SHA] [--patch-id P] [--run R] [--note T] [--force]
                                     book one row by hand (a done needs --sha and is disk-verified first)
  next-round --run R [--n N] [--max-rounds 20] [--out ctx.json]
                                     rows in `fix` with their stored cure order: the fix-round.yaml context
  relock [--dry-run]                 re-derive every idle row's locks from its seat: the annotation line, else
                                     the body's Locks: line, else the existing files its File(s)/Paths lines name
  sweep --run R [--dry-run] [--force] remove run R's lane residue: /tmp/rp-<R>-* worktrees and dirs, lane/<R>-*
                                     branches; refuses while a live workflow process (other than the sweep's own
                                     ancestors, so the in-workflow sweep stage runs) still carries the run
                                     label, or while any board row of run R is still running, unless --force
                                     or --dry-run
  rulings <id>                       the resolved owner/doctrine choice for a step
  promote <follow-on-id>...          put follow-on steps on the board as pending rows
  set <id> --status S --reason T [--round N] [--cure TEXT] [--sha SHA] [--run R]
                                     admin override that skips the claim gates (closes seat:<id> amendment rows,
                                     re-opens a row); running/review need a run: --run R, else the row's own
  note <id> --event E --text T       append a ledger event without touching the board; `--event locks-none`
                                     records that a lock-less row needs no locks (silences check's warning)
  sync-twin [<reviews-relative path>...]
                                     mirror the board (or the named files) to the forensics twin, md5-proved

Global: --root DIR (repo root; default: this script's repo) · --reviews DIR · --twin DIR · --no-twin · --no-git
      · --profile FILE (project profile; default: reviews/board.json when present — keys board_file, twin,
        default_wave, max_wave, max_fix_rounds, global_tags, many_per_target; absent, every default is this repo's board)

Board: reviews/plan_review.queue.tsv, TSV, header line 1, line N = row N-1, one value per cell, '-' = empty:
  step_id  target  severity  est_min  status  prereqs  soft_prereqs  locks  round  run_id  owner  seat_file  updated
  status        pending | running | review | fix | done | done-honest-zero | blocked | skipped
                (review = needs the orchestrator; fix = rejected, cure order in the ledger, waiting for next-round)
  prereqs       hard: canonical ids ';'-separated; `follow-on:<id>` = not on the board, never met until promoted
  soft_prereqs  ordering only: a row whose soft prereq is unfinished sorts after rows without one; never blocks
  locks         repo-root-relative paths, or @tags (@gen-docs:<target>, @goldens:<target>, @lang-fanout:<target>,
                fleet-wide @ci-gate, @suite-figure, @web-dist)
  round         review rounds adjudicated so far; after the fix-round cap (default 20, profile key
                max_fix_rounds) a rejected row goes blocked
  seat_file     reviews-relative path of the step's contract; seat:<id> rows are seat amendments owed (never dispatched)
Free text never goes on the board: it lives in reviews/exec/<step_id>/ledger.jsonl.
TXT;

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        array_shift($argv);
        $opts = ['root' => dirname(__DIR__, 2), 'reviews' => null, 'twin' => ReviewBoard::FORENSICS_TWIN, 'git' => true];
        // One shared tool, per-project profiles: reviews/board.json (or --profile FILE)
        // tunes the board name, twin, caps and fleet tags; absent, every default is sugarcraft's.
        $boolFlags = ['--no-twin', '--no-git', '--offline', '--promote-referenced', '--many-per-target', '--one-per-target', '--fix', '--soft', '--force', '--dry-run'];
        $valueFlags = ['--root', '--reviews', '--twin', '--profile', '--lane-prefix', '--run', '--owner', '--n', '--order', '--out', '--from', '--from-capture', '--context', '--wave-log', '--max-rounds', '--status', '--sha', '--patch-id', '--note', '--reason', '--round', '--cure', '--event', '--text', '--set', '--add', '--drop'];
        $flags = [];
        $args = [];
        for ($i = 0; $i < count($argv); $i++) {
            $a = $argv[$i];
            if ($a === '--help' || $a === '-h') {
                fwrite(STDOUT, self::HELP . "\n");

                return 0;
            }
            if (in_array($a, $boolFlags, true)) {
                $flags[$a] = true;
                continue;
            }
            if (str_starts_with($a, '--')) {
                if (!in_array($a, $valueFlags, true)) {
                    fwrite(STDERR, "review-board: unknown flag $a; valid flags: --help " . implode(' ', array_merge($boolFlags, $valueFlags)) . " (see the help text)\n");

                    return 2;
                }
                if (!array_key_exists($i + 1, $argv)) {
                    fwrite(STDERR, "review-board: $a needs a value\n");

                    return 2;
                }
                $flags[$a] = $argv[++$i];
                continue;
            }
            $args[] = $a;
        }
        $root = (string) ($flags['--root'] ?? getenv('REVIEW_BOARD_ROOT') ?: $opts['root']);
        $reviewsDir = isset($flags['--reviews']) ? (string) $flags['--reviews'] : null;
        if (isset($flags['--profile'])) {
            $profileFile = (string) $flags['--profile'];
            if (!is_file($profileFile)) {
                fwrite(STDERR, "review-board: profile not readable: $profileFile\n");

                return 2;
            }
        } else {
            $profileFile = ($reviewsDir ?? $root . '/reviews') . '/board.json';
        }
        $profile = null;
        if (is_file($profileFile)) {
            $decoded = json_decode((string) file_get_contents($profileFile), true);
            if (!is_array($decoded)) {
                fwrite(STDERR, "review-board: profile is not valid JSON: $profileFile\n");

                return 2;
            }
            $profile = $decoded;
        }
        // An explicit --no-twin outranks the profile: without this the constructor
        // would re-apply the profile's twin whenever the resolved twin arg is null.
        if (isset($flags['--no-twin'])) {
            unset($profile['twin']);
        }
        $defaultTwin = (string) $opts['twin'];
        $envTwin = getenv('REVIEW_BOARD_TWIN');
        $twin = isset($flags['--no-twin']) ? null : (string) ($flags['--twin'] ?? ($envTwin !== false && $envTwin !== '' ? $envTwin : (($profile['twin'] ?? null) ?: $defaultTwin)));
        $twinIsDefault = $twin !== null && !isset($flags['--twin']) && ($envTwin === false || $envTwin === '') && ($profile['twin'] ?? null) === null;
        if ($twinIsDefault && !is_dir($defaultTwin)) {
            fwrite(STDERR, "review-board: forensics twin dir $defaultTwin does not exist; mirroring is off for this run (pass --twin DIR to name one, --no-twin to silence)\n");
            $twin = null;
        }
        $board = new ReviewBoard($root, $reviewsDir, $twin, !isset($flags['--no-git']), $profile);
        if ($board->twinNote !== '') {
            fwrite(STDERR, 'review-board: ' . $board->twinNote . "\n");
        }
        $cmd = array_shift($args) ?? '';
        try {
            $result = self::dispatch($board, $cmd, $args, $flags, $root);
        } catch (Throwable $e) {
            fwrite(STDERR, 'review-board ' . $cmd . ': ' . $e->getMessage() . "\n");

            return 1;
        }
        fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        // A booking that took no row must not look like one that did: the caller, a
        // workflow stage for one, sees the exit status and nothing else.
        if ($cmd === 'book' && isset($flags['--from-capture'])) {
            $taken = array_sum(array_map(static fn (string $k): int => count($result[$k]), ['booked', 'honest_zero', 'fix', 'blocked', 'review', 'released']));
            if ($taken === 0 && array_column($result['skipped'], 'already') === []) {
                $reasons = array_unique(array_column($result['skipped'], 'reason'));
                fwrite(STDERR, 'review-board book: no row was booked' . ($reasons === [] ? ': the capture has no items' : ', ' . count($result['skipped']) . ' skipped: ' . implode('; ', array_slice($reasons, 0, 5))) . "\n");

                return 1;
            }
        }

        return ($cmd === 'check' && !$result['ok']) ? 1 : 0;
    }

    /**
     * @param list<string> $args
     * @param array<string, string|true> $flags
     * @return array<string, mixed>
     */
    private static function dispatch(ReviewBoard $board, string $cmd, array $args, array $flags, string $root): array
    {
        $str = static fn (string $k, ?string $default = null): ?string => isset($flags[$k]) && is_string($flags[$k]) ? $flags[$k] : $default;
        $need = static function (string $k) use ($str): string {
            $v = $str($k);
            if ($v === null || $v === '') {
                throw new RuntimeException("$k is required");
            }

            return $v;
        };
        $prefix = $str('--lane-prefix', $str('--run', 'rp' . gmdate('md')));
        $onePerTarget = isset($flags['--one-per-target']) || !(isset($flags['--many-per-target']) || $board->manyPerTarget);
        $board->manyPerTarget = $board->manyPerTarget && !isset($flags['--many-per-target']);
        $order = $str('--order', 'shortest') === 'longest' ? 'longest' : 'shortest';
        switch ($cmd) {
            case 'migrate':
                $board->lockExclusive();

                return (new Migrator($board, $root, dirname($board->boardPath())))->run(isset($flags['--promote-referenced']));
            case 'check':
                return $board->check();
            case 'status':
                return $board->status(isset($flags['--offline']));
            case 'ready':
                $res = $board->ready((int) $str('--n', (string) $board->defaultWave), $onePerTarget, $order, (string) $prefix);

                return self::maybeOut($res, $str('--out'));
            case 'next-round':
                $res = $board->nextRound((int) $str('--n', (string) $board->defaultWave), (int) $str('--max-rounds', (string) $board->maxFixRounds), (string) $prefix);

                return self::maybeOut($res, $str('--out'));
            case 'claim':
                $ids = $args;
                if ($str('--from') !== null) {
                    $ctx = json_decode((string) file_get_contents((string) $str('--from')), true, 512, JSON_THROW_ON_ERROR);
                    $ids = array_merge($ids, array_map(static fn (array $it): string => (string) $it['id'], $ctx));
                }

                return ['claimed' => $board->claim($ids, $need('--run'), (string) $str('--owner', 'orchestrator'), $onePerTarget)];
            case 'start':
                return $board->start($need('--run'), isset($flags['--fix']), (int) $str('--n', (string) $board->defaultWave), $onePerTarget, $order, $str('--owner'), (int) $str('--max-rounds', (string) $board->maxFixRounds));
            case 'hold':
            case 'unhold':
                if (count($args) !== 1) {
                    throw new RuntimeException("$cmd needs one step id");
                }

                return $board->hold($args[0], $need('--reason'), $cmd === 'hold');
            case 'prereqs':
                if (count($args) !== 1) {
                    throw new RuntimeException('prereqs needs one step id');
                }

                return $board->prereqs($args[0], ['set' => $str('--set'), 'add' => $str('--add'), 'drop' => $str('--drop')], isset($flags['--soft']), (string) $str('--reason', ''));
            case 'release':
                return $board->release($need('--run'), (string) $str('--reason', 'run is no longer live'));
            case 'book':
                if ($str('--from-capture') !== null) {
                    return $board->bookCapture((string) $str('--from-capture'), $need('--run'), $str('--context'), $str('--wave-log'), (int) $str('--max-rounds', (string) $board->maxFixRounds));
                }
                if (count($args) !== 1) {
                    throw new RuntimeException('book needs exactly one step id, or --from-capture');
                }

                return $board->bookOne($args[0], $need('--status'), $str('--sha'), $str('--patch-id'), $str('--run'), (string) $str('--note', ''), isset($flags['--force']));
            case 'rulings':
                if (count($args) !== 1) {
                    throw new RuntimeException('rulings needs one step id');
                }

                return ['step' => $args[0], 'rulings' => array_values(array_filter($board->rulings(), static fn (array $r): bool => $r['step_id'] === $args[0])), 'resolved' => $board->rulingFor($args[0])];
            case 'promote':
                return ['promoted' => $board->promote($args)];
            case 'set':
                if (count($args) !== 1) {
                    throw new RuntimeException('set needs one step id');
                }

                return $board->set($args[0], $need('--status'), $need('--reason'), $str('--round') === null ? null : (int) $str('--round'), (string) $str('--cure', ''), (string) $str('--sha', ''), $str('--run'));
            case 'note':
                if (count($args) !== 1) {
                    throw new RuntimeException('note needs one step id');
                }
                $board->lockExclusive();
                $board->ledger($args[0], ['event' => $need('--event'), 'text' => $need('--text')]);

                return ['noted' => $args[0]];
            case 'relock':
                return $board->relock(isset($flags['--dry-run']));
            case 'sweep':
                return $board->sweep($need('--run'), isset($flags['--dry-run']), isset($flags['--force']));
            case 'sync-twin':
                $board->lockExclusive();
                $reviews = dirname($board->boardPath());
                $paths = $args === [] ? [$board->boardFile] : $args;
                foreach ($paths as $p) {
                    $board->mirror($reviews . '/' . ltrim($p, '/'));
                }

                return ['mirrored' => $paths];
            default:
                // A row id where the command belongs (`RB seat:<id> --status
                // done`) is the one slip a caller makes in practice: name the
                // verb it dropped rather than send it to --help.
                if (preg_match('/^(seat:|review:)?[a-z0-9-]+-STEP-\d+$/i', $cmd) === 1) {
                    throw new RuntimeException("unknown command '$cmd': it is a row id, not a command; did you mean `set $cmd --status <status> --reason <text>`? (see --help)");
                }
                throw new RuntimeException("unknown command '$cmd' (see --help)");
        }
    }

    /**
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private static function maybeOut(array $res, ?string $out): array
    {
        if ($out === null) {
            return $res;
        }
        $json = json_encode($res['items'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        ReviewBoard::ensureDir(dirname($out));
        ReviewBoard::atomicWrite($out, $json . "\n");
        $res['out'] = $out;
        $res['ids'] = array_map(static fn (array $it): string => $it['id'], $res['items']);
        unset($res['items']);

        return $res;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(ReviewBoardCli::main($argv));
}
