<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Support\NearestName;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixSpec;
use SugarCraft\Code\Workflows\ReviewFix\ReviewVerdictSchema;

/**
 * Fluent builder for assembling a Workflow value object.
 *
 * Mirrors the DSL usage seen in workflow definitions:
 *   $b->name('refactor-service')
 *      ->description('Refactor a microservice with tests and docs')
 *      ->stage('analyze', Tasks::agent('architect')->prompt('...'))
 *      ->parallel('implement', [Tasks::agent('coder'), Tasks::agent('tester')])
 *      ->maxConcurrent(5)
 *      ->timeout(3600)
 *      ->build();
 *
 * Each command method returns $this for chaining, and build() produces
 * the immutable Workflow value object. {@see withVerification()} is the
 * one true wither: house law reserves the `with*` prefix for copy-on-write
 * returns (AGENTS.md "Immutable + fluent"), and it is the only method here
 * so named — callers must use its return value, never the discarded-call
 * side effect the command methods offer.
 */
final class WorkflowBuilder
{
    /** The stage shapes a `loop:` may repeat (P1-5; P1-2 adds `map`). */
    public const LOOPABLE_TYPES = ['stage', 'parallel', 'verification', 'map'];

    /** P1-2: the stage shapes `minSuccess:` judges (agents of a parallel stage, items of a map). */
    public const TOLERANT_TYPES = ['parallel', 'map'];

    /** The closed `loop:` roster. */
    public const LOOP_KEYS = ['max', 'until', 'accumulate'];

    /** The closed `loop.accumulate` roster. */
    public const ACCUMULATE_KEYS = ['pointer', 'key'];

    private string $name = '';
    private string $description = '';
    /**
     * Every key a stage() / parallel() / pipeline() / map() / uses() row or a
     * later modifier (when, loop, minSuccess, announce) can carry.
     *
     * @var array<int, array{name: string, type: string, tasks?: array<int, mixed>, stages?: array<int, mixed>, steps?: array<int, mixed>, uses?: string, with?: array<string, string>, from?: mixed, capture?: true|'perItem', cache?: true, when?: mixed, loop?: mixed, minSuccess?: mixed, announce?: string}>
     */
    private array $stages = [];
    private ?int $maxConcurrent = null;
    private int $maxAgents = Workflow::DEFAULT_MAX_AGENTS;
    private ?int $maxTokens = null;

    private ?int $finalTokens = null;

    /** @var string|array{stage: string, pointer: string}|null */
    private string|array|null $result = null;
    private ?float $maxCost = null;
    private ?int $timeout = null;
    private bool $stopOnFirstFailure = false;

    /**
     * Set the human-readable name of the workflow.
     */
    public function name(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Set the brief description of what the workflow does.
     */
    public function description(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    /**
     * Add a sequential stage: one task, or a list of tasks run one after
     * another (roadmap 4.10-1).
     *
     * In a multi-task stage each task after the first sees the previous one's
     * output as `{{prevResult}}`, the tasks share the stage's timeout, and the
     * first task that fails stops the stage — see
     * {@see WorkflowEngine} `executeStage()`. For tasks that should run at the
     * same time use {@see parallel()} instead.
     *
     * @param TaskBuilder|list<TaskBuilder> $tasks
     * @param bool|string $capture S3: write this stage's FULL output to the run's
     *        capture file and hand downstream stages the path plus a bounded
     *        preview instead of the dump — see
     *        {@see WorkflowEngine::captureStageOutput()}.
     * @param bool $cache C13: OPT-IN resume reuse. When true, a resume that
     *        carries this stage's recorded result AND a matching input hash
     *        settles the stage from the record instead of re-dispatching
     *        agents (see {@see WorkflowEngine}). Default off: a stage re-runs
     *        unless its author says its output is stable enough to trust.
     *
     * @throws \InvalidArgumentException When $tasks is an empty list or holds
     *         something other than TaskBuilders.
     */
    public function stage(string $name, TaskBuilder|array $tasks, bool|string $capture = false, bool $cache = false): self
    {
        $tasks = $tasks instanceof TaskBuilder ? [$tasks] : array_values($tasks);
        if ($tasks === []) {
            throw new \InvalidArgumentException("Stage '{$name}' needs at least one task");
        }

        $built = [];
        foreach ($tasks as $i => $task) {
            if (!$task instanceof TaskBuilder) {
                throw new \InvalidArgumentException(sprintf(
                    "Stage '%s' task #%d must be a TaskBuilder, got %s",
                    $name,
                    $i + 1,
                    get_debug_type($task),
                ));
            }
            $built[] = $task->build();
        }

        $this->stages[] = [
            'name' => $name,
            'type' => 'stage',
            'tasks' => $built,
        ]
            + ($capture !== false ? ['capture' => $capture] : [])
            + ($cache === true ? ['cache' => true] : []);

        return $this;
    }

    /**
     * Add a command stage: one argv list run directly, no shell and no model.
     *
     * WHY this shape exists: the deterministic legs of a plan — move a file,
     * stamp a ledger row, ask git for its status — were each costing a model
     * booking purely to press Enter on a fixed command. The engine checks the
     * stage through the session's permission gate as a `Bash` call whose
     * argument is the argv joined by single spaces, so a `Bash(git *)`-shaped
     * rule binds it exactly. Stdout is the stage's row (JSON parses to a
     * typed row, plain text lands under `output`); a non-zero exit fails it.
     *
     * @param string        $name    Stage name, also the row key.
     * @param list<string>  $command The argv list; the first element is the binary.
     * @param ?int          $timeout Seconds one attempt may take; the stage's own budget still bounds it.
     * @param ?string       $cwd     A directory inside the project root to run in; interpolated like $command.
     * @param int           $retries How often a failed command runs again; only for one that is safe to run twice.
     */
    public function commandStage(string $name, array $command, ?int $timeout = null, ?string $cwd = null, int $retries = 0): self
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('commandStage() needs a non-empty stage name');
        }

        if ($command === [] || !array_is_list($command)) {
            throw new \InvalidArgumentException('commandStage() needs a non-empty list of non-empty strings');
        }

        $this->stages[] = [
            'name' => $name,
            'type' => 'command',
            'command' => array_values(array_map('strval', $command)),
        ] + self::commandOptions($timeout, $cwd, $retries);

        return $this;
    }

    /**
     * Add a `type: review-fix` stage: each round runs the reviewers in
     * parallel, then the judge if one is given, and the engine computes the
     * verdict from the findings' severities. A clean round ends the loop;
     * otherwise the fixer gets the blocking findings and the next round
     * reviews its fix. `max` counts reviews and is optional; `stall` stops
     * when the same blocking findings recur that many rounds running;
     * `budgetTokens` caps this loop's own tokens. An exhausted, stalled or
     * over-budget loop fails the stage unless `onExhausted` is `complete`.
     *
     * @param list<TaskBuilder> $reviewers
     * @param list<string>      $blocking
     */
    public function reviewFix(string $name, array $reviewers, TaskBuilder $fixer, ?TaskBuilder $judge = null, ?int $max = null, ?int $stall = null, array $blocking = ReviewFixSpec::DEFAULT_BLOCKING, string $onExhausted = 'fail', ?int $budgetTokens = null): self
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('reviewFix() needs a non-empty stage name');
        }
        $this->stages[] = ['name' => $name, 'type' => 'review-fix']
            + self::reviewFixFields("Review-fix stage '{$name}'", $reviewers, $fixer, $judge, $max, $stall, $blocking, $onExhausted, $budgetTokens);

        return $this;
    }

    /**
     * A review-fix step for {@see map()}: the same loop as {@see reviewFix()},
     * run once per item, so items converge at their own pace.
     *
     * @param list<TaskBuilder>         $reviewers
     * @param list<string>              $blocking
     * @param array<string, mixed>|null $when
     * @return array<string, mixed>
     */
    public static function mapReviewFix(string $name, array $reviewers, TaskBuilder $fixer, ?TaskBuilder $judge = null, ?int $max = null, ?int $stall = null, array $blocking = ReviewFixSpec::DEFAULT_BLOCKING, string $onExhausted = 'fail', ?int $budgetTokens = null, ?array $when = null): array
    {
        return ['type' => 'review-fix', 'name' => $name]
            + self::reviewFixFields("Review-fix step '{$name}'", $reviewers, $fixer, $judge, $max, $stall, $blocking, $onExhausted, $budgetTokens)
            + ($when !== null ? ['when' => $when] : []);
    }

    /**
     * A step for {@see map()} whose agents run at once, on the same item; the
     * next step waits for all of them. Each agent's answer is read under its
     * own name, else `<step>_<n>`.
     *
     * @param list<TaskBuilder>         $agents
     * @param array<string, mixed>|null $when
     * @param int|string|null           $minSuccess how many must succeed; null for all
     * @return array<string, mixed>
     */
    public static function mapParallel(string $name, array $agents, ?array $when = null, int|string|null $minSuccess = null): array
    {
        if ($agents === [] || !array_is_list($agents)) {
            throw new \InvalidArgumentException("Parallel step '{$name}' needs a non-empty list of agents. Write `agents: [{name: <agent>, prompt: <what it is to do>}]`, or delete the step");
        }
        $built = array_map(static fn (TaskBuilder $agent): WorkflowTask => $agent->build(), $agents);
        $threshold = $minSuccess === null ? null : self::parseMinSuccess($minSuccess);
        if (($threshold['count'] ?? 0) > count($built)) {
            throw new \InvalidArgumentException("minSuccess {$threshold['count']} exceeds the " . count($built) . ' agent' . (count($built) === 1 ? '' : 's') . " step '{$name}' declares; it could never be met" . WorkflowKeyRemedy::threshold(count($built)));
        }

        return ['type' => 'parallel', 'name' => $name, 'tasks' => $built]
            + ($threshold !== null ? ['minSuccess' => $threshold] : [])
            + ($when !== null ? ['when' => $when] : []);
    }

    /**
     * The stored fields of a review-fix loop, checked once through
     * {@see ReviewFixSpec}. A reviewer or judge without its own schema answers
     * in the engine's verdict schema; one with its own must extend it.
     *
     * @param list<TaskBuilder> $reviewers
     * @param list<string>      $blocking
     * @return array<string, mixed>
     */
    private static function reviewFixFields(string $at, array $reviewers, TaskBuilder $fixer, ?TaskBuilder $judge, ?int $max, ?int $stall, array $blocking, string $onExhausted, ?int $budgetTokens): array
    {
        $verdictTask = static function (mixed $builder, string $slot) use ($at): WorkflowTask {
            if (!$builder instanceof TaskBuilder) {
                throw new \InvalidArgumentException("{$at} {$slot} must be a TaskBuilder, got " . get_debug_type($builder));
            }
            $task = $builder->build();
            if ($task->outputSchema === null) {
                return $task->with(['outputSchema' => ReviewVerdictSchema::schema()]);
            }
            $refusal = ReviewVerdictSchema::supersetRefusal($task->outputSchema);
            if ($refusal !== null) {
                throw new \InvalidArgumentException("{$at} {$slot}'s outputSchema must extend the review verdict schema: {$refusal}");
            }

            return $task;
        };
        $built = [];
        $names = [];
        foreach (array_values($reviewers) as $i => $reviewer) {
            $task = $verdictTask($reviewer, 'reviewer #' . ($i + 1));
            $key = $task->name ?? '';
            if ($key !== '' && isset($names[$key])) {
                throw new \InvalidArgumentException("{$at} has two reviewers named '{$key}'; their verdicts are keyed by name in {{reviews}}");
            }
            $names[$key] = true;
            $built[] = $task;
        }
        try {
            $spec = new ReviewFixSpec(
                reviewers: $built,
                fixer: $fixer->build(),
                judge: $judge === null ? null : $verdictTask($judge, 'judge'),
                max: $max,
                stall: $stall,
                blocking: array_values($blocking),
                onExhausted: $onExhausted,
                budgetTokens: $budgetTokens,
            );
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("{$at}: {$e->getMessage()}", 0, $e);
        }

        return $spec->toStage();
    }

    /**
     * Add a parallel stage containing multiple tasks that run concurrently.
     *
     * Part of the parallel() primitive implementation (P4.S11) which spans:
     *   - WorkflowEngine.php: executeParallelStage() orchestrates concurrent execution
     *   - WorkflowBuilder.php: parallel() registers the stage definition
     *   - Workflow.php: $stopOnFirstFailure property controls fail-fast
     *   - WorkflowRegistry.php: parseStages() recognizes parallel type stages
     *   - AgentWorkerPool.php: executeAll() runs agents concurrently
     *
     * @param TaskBuilder[] $tasks
     * @param array<string, mixed> $from C8/P1-1 fan-out spec, empty for the
     *        static list spelling. Exactly ONE source:
     *        - `glob` (C8): the engine expands it at run time against the
     *          environment root, one task per sorted match (`{{path}}`);
     *        - `stage` + `pointer` (P1-1): an RFC 6901 pointer into a PRIOR
     *          stage's typed row that must resolve to a JSON array at run
     *          time, one task per element;
     *        - `context` (P1-1): a run-context key whose value must be a
     *          list, one task per element.
     *        Plus optional `chunk` (in-flight ceiling, >= 1), `max` (keep the
     *        first N and record the rest as dropped, 1 to
     *        {@see Workflow::FAN_OUT_CEILING}), `batch` (one item is a list
     *        of up to N entries) and — data sources only —
     *        `key` (a pointer into each item: dedups items by that leaf and
     *        names each item's task `<stage>_<key>`). The template in
     *        $tasks[0] is what gets fanned out; its prompt sees `{{item}}`,
     *        `{{item.<pointer>}}` and `{{index}}`.
     *
     * @throws \InvalidArgumentException When $from is not that shape.
     */
    public function parallel(string $name, array $tasks, bool|string $capture = false, bool $cache = false, array $from = []): self
    {
        if ($from !== []) {
            $from = self::normalizedFrom($name, $from);
            if (isset($from['queue'])) {
                throw new \InvalidArgumentException("Parallel stage '{$name}' from \"queue\" is a map source: a plan row settles when its item's steps finish, so read a queue with a type: map stage");
            }
        }

        $builtTasks = array_map(
            static fn(TaskBuilder $t) => $t->build(),
            $tasks,
        );

        $this->stages[] = [
            'name' => $name,
            'type' => 'parallel',
            'tasks' => $builtTasks,
        ]
            + ($capture !== false ? ['capture' => $capture] : [])
            + ($cache === true ? ['cache' => true] : [])
            + ($from !== [] ? ['from' => $from] : []);

        return $this;
    }

    /**
     * The PHP spelling of a `from:` spec held to the YAML loader's shape law
     * (builder parity): exactly one source (`glob` a non-empty string;
     * `stage` + `pointer`; or `context`), `chunk` null or >= 1, `max`
     * absent/null or 1..{@see Workflow::FAN_OUT_CEILING}, `key` only beside a
     * data source, nothing else. `max` and `key` are stored only when set, so
     * a glob spec without them keeps the two-key shape the engine and the
     * pause record have always carried.
     *
     * @param array<array-key, mixed> $from
     * @return array<string, mixed>
     */
    private static function normalizedFrom(string $stage, array $from): array
    {
        foreach (array_keys($from) as $key) {
            if (!in_array($key, WorkflowRegistry::YAML_FROM_KEYS, true)) {
                throw new \InvalidArgumentException("Stage '{$stage}' from has unknown key \"{$key}\"; supported keys: " . implode(', ', WorkflowRegistry::YAML_FROM_KEYS));
            }
        }

        $chunk = $from['chunk'] ?? null;
        if ($chunk !== null && (!is_int($chunk) || $chunk < 1)) {
            throw new \InvalidArgumentException("Stage '{$stage}' from \"chunk\" must be a whole number of at least 1");
        }

        $max = $from['max'] ?? null;
        if ($max !== null && (!is_int($max) || $max < 1 || $max > Workflow::FAN_OUT_CEILING)) {
            throw new \InvalidArgumentException(
                "Stage '{$stage}' from \"max\" must be a whole number from 1 to " . Workflow::FAN_OUT_CEILING
            );
        }

        $batch = $from['batch'] ?? null;
        if ($batch !== null && (!is_int($batch) || $batch < 1)) {
            throw new \InvalidArgumentException("Stage '{$stage}' from \"batch\" must be a whole number of at least 1");
        }

        if (array_key_exists('glob', $from) && !array_key_exists('stage', $from) && !array_key_exists('context', $from)) {
            $glob = $from['glob'];
            if (!is_string($glob) || trim($glob) === '') {
                throw new \InvalidArgumentException("Stage '{$stage}' from needs a non-empty \"glob\"");
            }
        }

        try {
            $source = self::fromSource($from);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("Stage '{$stage}' {$e->getMessage()}", 0, $e);
        }

        return $source + ['chunk' => $chunk] + ($max !== null ? ['max' => $max] : []) + ($batch !== null ? ['batch' => $batch] : []);
    }

    /**
     * P1-1: the SOURCE half of a `from:` spec — the one law the PHP builder
     * and the YAML loader share (the loader coerces `chunk`/`max` itself and
     * re-raises this method's refusals naming the file and stage). Exactly
     * one of `glob`, `stage` or `context`:
     *
     * - `glob`: a non-empty string (trimmed) → `['glob' => g]`; `pointer`
     *   and `key` are refused beside it (a path list is already unique).
     * - `stage` + `pointer`: a non-empty stage name and a well-formed RFC
     *   6901 pointer (`""` is the whole row) → `['stage' => s, 'pointer' => p]`.
     *   Whether `stage` names a PRIOR stage is judged by the loader, which
     *   alone sees the whole file.
     * - `context`: a non-empty key that does not start with `@` (those are
     *   the engine's own) → `['context' => c]`; `pointer` is refused beside it.
     * - `queue`: a plan board (TSV or JSONL) relative to the environment root
     *   → the {@see queueSource()} spec; map stages only.
     *
     * An optional `key` (data sources only, well-formed pointer) rides as
     * `['key' => k]` after the source keys.
     *
     * @param array<array-key, mixed> $from
     * @return array<string, string> the source keys (plus `key` when written), in that order
     *
     * @throws \InvalidArgumentException `from …` refusals, without a stage prefix.
     */
    public static function fromSource(array $from): array
    {
        $sources = array_values(array_intersect(['glob', 'stage', 'context', 'queue'], array_keys($from)));
        if (count($sources) !== 1) {
            throw new \InvalidArgumentException(
                $sources === []
                    ? 'from needs exactly one source: "glob" (files under the environment root), "stage" + "pointer" (an array in a prior stage\'s typed row), "context" (a run-context list) or "queue" (a plan board)'
                    : 'from carries ' . implode(' and ', array_map(static fn (string $k): string => "\"{$k}\"", $sources)) . '; a fan-out reads exactly one source'
            );
        }
        $kind = $sources[0];
        if ($kind === 'queue') {
            return self::queueSource($from);
        }
        foreach (self::QUEUE_ONLY_KEYS as $queueOnly) {
            if (array_key_exists($queueOnly, $from)) {
                throw new \InvalidArgumentException("from \"{$queueOnly}\" belongs to a \"queue\" source");
            }
        }

        $string = static function (string $name) use ($from): string {
            $value = $from[$name];
            if (!is_string($value)) {
                throw new \InvalidArgumentException("from \"{$name}\" must be a string, got " . get_debug_type($value));
            }

            return $value;
        };
        $pointer = static function (string $name) use ($string): string {
            $value = $string($name);
            if (!JsonPointer::isWellFormed($value)) {
                throw new \InvalidArgumentException(
                    "from \"{$name}\" is not a valid RFC 6901 pointer: \"{$value}\" (\"~\" must be written ~0, \"/\" inside a key ~1)"
                );
            }

            return $value;
        };

        if ($kind === 'glob') {
            foreach (['pointer', 'key'] as $dataOnly) {
                if (array_key_exists($dataOnly, $from)) {
                    throw new \InvalidArgumentException("from \"{$dataOnly}\" belongs to a data source (\"stage\" or \"context\"), not to \"glob\"");
                }
            }
            $glob = trim($string('glob'));
            if ($glob === '') {
                throw new \InvalidArgumentException('from "glob" must not be empty');
            }

            return ['glob' => $glob];
        }

        if ($kind === 'stage') {
            $name = trim($string('stage'));
            if ($name === '') {
                throw new \InvalidArgumentException('from "stage" must name a prior stage');
            }
            if (!array_key_exists('pointer', $from)) {
                throw new \InvalidArgumentException('from "stage" needs a "pointer" (RFC 6901, e.g. /findings) to the array in that stage\'s typed row');
            }
            $spec = ['stage' => $name, 'pointer' => $pointer('pointer')];
        } else {
            if (array_key_exists('pointer', $from)) {
                throw new \InvalidArgumentException('from "pointer" reads a stage\'s typed row; beside "context" the value itself must be the list');
            }
            $name = trim($string('context'));
            if ($name === '' || str_starts_with($name, '@')) {
                throw new \InvalidArgumentException('from "context" must name a run-context key (not empty, not starting with "@"), got "' . $name . '"');
            }
            $spec = ['context' => $name];
        }

        if (array_key_exists('key', $from)) {
            $spec['key'] = $pointer('key');
        }

        return $spec;
    }

    /** The `from:` keys only a `queue` source reads. */
    public const QUEUE_ONLY_KEYS = ['take', 'orderBy', 'satisfies', 'lockRoot', 'claim', 'cascade', 'settle'];

    /**
     * The `from: {queue: …}` spec: a dependency-aware plan board read once at
     * stage entry (its ready rows become the items, snapshotted into the pause
     * record), claimed pending→running at admission and settled done|blocked as
     * each item finishes.
     *
     * - `queue`: the board, a relative path under the environment root
     *   (no `..`), `.tsv` or `.jsonl`.
     * - `take` (1..FAN_OUT_CEILING): how many ready rows this stage admits.
     * - `orderBy`: `file` (default), `est_min` or `priority`.
     * - `satisfies`: prereq states that count as met (default `[done]`).
     * - `lockRoot: target`: relative locks are prefixed with the row's target.
     * - `claim` (default true): write running/done/blocked back to the board;
     *   false reads the ready set and writes nothing.
     * - `cascade: skip`: a blocked row marks its pending dependents skipped.
     * - `settle`: `{done: {when, note}, blocked: {note}}` — `done.when` is a
     *   step condition (`step:` leaves) a completed item must also meet to
     *   settle done; the notes are templates over the item's context.
     *
     * `pointer`, `key`, `max` and `batch` are refused beside it: rows are
     * keyed by their `id`, `take` is the cap and each row settles by itself.
     *
     * @param array<array-key, mixed> $from
     * @return array<string, mixed>
     */
    private static function queueSource(array $from): array
    {
        foreach (['pointer', 'key', 'max'] as $refused) {
            if (array_key_exists($refused, $from)) {
                throw new \InvalidArgumentException("from \"{$refused}\" does not apply to a \"queue\" source (rows are keyed by id; \"take\" is the cap)");
            }
        }
        if (array_key_exists('batch', $from)) {
            throw new \InvalidArgumentException('from "batch" does not apply to a "queue" source: a row is claimed and settled by itself (delete it)');
        }
        $queue = $from['queue'];
        if (!is_string($queue) || trim($queue) === '') {
            throw new \InvalidArgumentException('from "queue" must name a plan board file, got ' . get_debug_type($queue));
        }
        $queue = trim($queue);
        if (str_starts_with($queue, '/') || preg_match('~(?:^|/)\.\.(?:/|$)~', $queue) === 1) {
            throw new \InvalidArgumentException("from \"queue\" must be a path relative to the environment root without \"..\", got \"{$queue}\"");
        }
        $spec = ['queue' => $queue];

        if (array_key_exists('take', $from)) {
            $take = $from['take'];
            if (!is_int($take) || $take < 1 || $take > Workflow::FAN_OUT_CEILING) {
                throw new \InvalidArgumentException('from "take" must be a whole number from 1 to ' . Workflow::FAN_OUT_CEILING);
            }
            $spec['take'] = $take;
        }
        if (array_key_exists('orderBy', $from)) {
            if (!in_array($from['orderBy'], ['file', 'est_min', 'priority'], true)) {
                throw new \InvalidArgumentException('from "orderBy" must be file, est_min or priority');
            }
            $spec['orderBy'] = $from['orderBy'];
        }
        if (array_key_exists('satisfies', $from)) {
            $satisfies = $from['satisfies'];
            if (!is_array($satisfies) || !array_is_list($satisfies) || $satisfies === []
                || array_filter($satisfies, static fn (mixed $v): bool => !is_string($v) || trim($v) === '') !== []) {
                throw new \InvalidArgumentException('from "satisfies" must be a non-empty list of states');
            }
            $spec['satisfies'] = array_values(array_map('trim', $satisfies));
        }
        if (array_key_exists('lockRoot', $from)) {
            if ($from['lockRoot'] !== 'target') {
                throw new \InvalidArgumentException('from "lockRoot" may only be "target"');
            }
            $spec['lockRoot'] = 'target';
        }
        if (array_key_exists('claim', $from)) {
            if (!is_bool($from['claim'])) {
                throw new \InvalidArgumentException('from "claim" must be true or false');
            }
            $spec['claim'] = $from['claim'];
        }
        if (array_key_exists('cascade', $from)) {
            if ($from['cascade'] !== 'skip') {
                throw new \InvalidArgumentException('from "cascade" may only be "skip"');
            }
            $spec['cascade'] = 'skip';
        }
        if (array_key_exists('settle', $from)) {
            $spec['settle'] = self::queueSettle($from['settle']);
        }

        return $spec;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function queueSettle(mixed $settle): array
    {
        if (!is_array($settle) || array_is_list($settle) && $settle !== []) {
            throw new \InvalidArgumentException('from "settle" must be a map of done/blocked');
        }
        $out = [];
        foreach ($settle as $state => $rule) {
            if ($state !== 'done' && $state !== 'blocked') {
                throw new \InvalidArgumentException("from \"settle\" has unknown state \"{$state}\"; it takes done and blocked");
            }
            if (!is_array($rule)) {
                throw new \InvalidArgumentException("from \"settle.{$state}\" must be a map");
            }
            foreach (array_keys($rule) as $key) {
                $allowed = $state === 'done' ? ['when', 'note'] : ['note'];
                if (!in_array($key, $allowed, true)) {
                    throw new \InvalidArgumentException("from \"settle.{$state}\" has unknown key \"{$key}\"; it takes " . implode(' and ', $allowed));
                }
            }
            $entry = [];
            if (array_key_exists('note', $rule)) {
                if (!is_string($rule['note']) || str_contains($rule['note'], "\n") || str_contains($rule['note'], "\t")) {
                    throw new \InvalidArgumentException("from \"settle.{$state}.note\" must be one line of text");
                }
                $entry['note'] = $rule['note'];
            }
            if (array_key_exists('when', $rule)) {
                if (!is_array($rule['when'])) {
                    throw new \InvalidArgumentException('from "settle.done.when" must be a condition map');
                }
                // The loader and the builder both normalize a spec; a clause
                // already parsed (a `combinator` or an `op` node) passes as is.
                $entry['when'] = isset($rule['when']['combinator']) || isset($rule['when']['op'])
                    ? $rule['when']
                    : StageCondition::parse(self::stepClause($rule['when'], 'from "settle.done"'));
            }
            $out[$state] = $entry;
        }

        return $out;
    }

    /**
     * Add a pipeline stage containing nested stages that chain output to input.
     *
     * Each nested stage receives `{{prevResult}}` interpolated with the previous
     * stage's output string, enabling sequential transformation pipelines.
     *
     * @param TaskBuilder[]|array[] $stages Each element is a TaskBuilder instance or a plain array
     *                                     with 'name', 'type', 'tasks' keys.
     */
    public function pipeline(string $name, array $stages, bool|string $capture = false, bool $cache = false): self
    {
        $nestedStageArrays = [];
        foreach ($stages as $index => $stage) {
            if ($stage instanceof TaskBuilder) {
                $workflowTask = $stage->build();
                // Use explicit task name, agentType, or generated index as the sub-stage name
                $subName = $workflowTask->name ?? $workflowTask->agentType ?? "step-{$index}";
                $nestedStageArrays[] = [
                    'name' => $subName,
                    'type' => 'stage',
                    'tasks' => [$workflowTask],
                ];
            } else {
                // Plain array (pre-built stage definition) — pass through as-is
                $nestedStageArrays[] = $stage;
            }
        }

        $this->stages[] = [
            'name' => $name,
            'type' => 'pipeline',
            'stages' => $nestedStageArrays,
        ]
            + ($capture !== false ? ['capture' => $capture] : [])
            + ($cache === true ? ['cache' => true] : []);

        return $this;
    }

    /**
     * P1-2: add a `type: map` stage — every item of the `from:` source flows
     * through `$steps` INDEPENDENTLY, with no barrier between steps (item A
     * can be in step 3 while item B is in step 1); up to the stage width of
     * item chains run at once. See {@see WorkflowEngine} `executeMapStage()`
     * for the full run law and the stage's JSON output.
     *
     * `$from` is the same spec {@see parallel()} takes — exactly one of
     * `glob`, `stage` + `pointer`, or `context`, plus optional `key`,
     * `chunk` and `max` — held to the same shape law.
     *
     * `$steps` is a non-empty list, each entry one of:
     * - a {@see TaskBuilder} — a task step, named by its task `name()`
     *   (required: it is the step's key in the item's `steps` row and its
     *   `{{<name>.results}}` handle inside the item);
     * - {@see mapStep()}`($task, $when)` — the same, with a per-item guard;
     * - {@see mapVerification()}`($name, $task, $verifier, $when)` — a
     *   verification sub-stage (its verifier may convene a vote panel).
     * Step names are unique within the map. A step's `when:` is a C2 clause
     * whose leaves may spell `step: <name>` (a synonym of `stage:`); one that
     * names this step or a LATER step is refused, since it has not run for
     * the item yet.
     *
     * @param array<string, mixed> $from
     * @param list<TaskBuilder|array<string, mixed>> $steps
     *
     * @throws \InvalidArgumentException naming the malformed spec or step.
     */
    public function map(string $name, array $from, array $steps, bool|string $capture = false, bool $cache = false): self
    {
        if ($from === []) {
            throw new \InvalidArgumentException("Map stage '{$name}' needs a from: source (glob, stage + pointer, context, or queue)");
        }
        $from = self::normalizedFrom($name, $from);

        if ($steps === [] || !array_is_list($steps)) {
            throw new \InvalidArgumentException("Map stage '{$name}' needs a non-empty list of steps");
        }

        $built = [];
        $names = [];
        foreach ($steps as $i => $step) {
            $at = "Map stage '{$name}' step #" . ($i + 1);
            if ($step instanceof TaskBuilder) {
                $step = self::mapStep($step);
            }
            if (!is_array($step) || !isset($step['type'])) {
                throw new \InvalidArgumentException("{$at} must be a TaskBuilder, mapStep() or mapVerification(), got " . get_debug_type($step));
            }
            if ($step['type'] === 'stage') {
                $task = $step['task'] ?? null;
                if (!$task instanceof TaskBuilder) {
                    throw new \InvalidArgumentException("{$at} carries no task");
                }
                $workflowTask = $task->build();
                $stepName = $workflowTask->name ?? '';
                $node = ['name' => $stepName, 'type' => 'stage', 'tasks' => [$workflowTask]];
            } elseif ($step['type'] === 'verification') {
                $stepName = (string) ($step['name'] ?? '');
                $node = ['name' => $stepName, 'type' => 'verification', 'task' => $step['task']->build(), 'verifier' => $step['verifier']->build()];
            } elseif ($step['type'] === 'command') {
                $stepName = (string) ($step['name'] ?? '');
                $node = ['name' => $stepName, 'type' => 'command', 'command' => $step['command']]
                    + CommandOptions::fromDeclaration($step)->toDeclaration();
            } elseif ($step['type'] === 'parallel') {
                $stepName = (string) ($step['name'] ?? '');
                $node = array_diff_key($step, ['when' => true, 'optional' => true]);
            } elseif ($step['type'] === 'review-fix') {
                $stepName = (string) ($step['name'] ?? '');
                $node = array_diff_key($step, ['when' => true, 'optional' => true]);
            } else {
                throw new \InvalidArgumentException(
                    "{$at} is a '{$step['type']}' step; a map step is a task, a verification sub-stage, a command step, a parallel list of agents or a review-fix loop (map, pipeline and uses steps are refused)"
                );
            }
            if (trim($stepName) === '') {
                throw new \InvalidArgumentException("{$at} needs a name: it keys the step in each item's row and is read as {{<name>.results}} inside the item");
            }
            if (isset($names[$stepName])) {
                throw new \InvalidArgumentException("{$at} reuses the step name '{$stepName}'; step names must be unique within a map");
            }
            foreach (self::parallelNames($node) as $agent) {
                if ($agent === $stepName || isset($names[$agent])) {
                    throw new \InvalidArgumentException("{$at} has an agent named '{$agent}', as another step or agent of this map is; each needs a name of its own, for {{<name>.<member>}} reads it");
                }
                $names[$agent] = true;
            }
            if (array_key_exists('when', $step) && $step['when'] !== null) {
                if (!is_array($step['when'])) {
                    throw new \InvalidArgumentException("{$at} \"when\" must be a condition map, got " . get_debug_type($step['when']));
                }
                $when = StageCondition::parse(self::stepClause($step['when'], $at));
                foreach (self::clauseStages($when) as $read) {
                    if (self::laterStepName($steps, $i, $read)) {
                        throw new \InvalidArgumentException(
                            "{$at} \"when\" reads step '{$read}', which has not run yet for the item; a step guard reads earlier steps only"
                        );
                    }
                }
                $node['when'] = $when;
            }
            if (($step['optional'] ?? false) === true) {
                $node['optional'] = true;
            }
            $names[$stepName] = true;
            $built[] = $node;
        }
        if (is_array($from['settle']['done']['when'] ?? null)) {
            foreach (self::clauseStages($from['settle']['done']['when']) as $read) {
                if (!isset($names[$read])) {
                    throw new \InvalidArgumentException("Map stage '{$name}' from \"settle.done.when\" reads step '{$read}', which this map does not declare");
                }
            }
        }

        $this->stages[] = [
            'name' => $name,
            'type' => 'map',
            'from' => $from,
            'steps' => $built,
        ]
            + ($capture !== false ? ['capture' => $capture] : [])
            + ($cache === true ? ['cache' => true] : []);

        return $this;
    }

    /**
     * P1-2: a task step for {@see map()}, optionally guarded per item by a
     * `when:` clause over the item's earlier steps.
     *
     * @param array<string, mixed>|null $when
     * @return array<string, mixed>
     */
    public static function mapStep(TaskBuilder $task, ?array $when = null): array
    {
        return ['type' => 'stage', 'task' => $task] + ($when !== null ? ['when' => $when] : []);
    }

    /**
     * P1-2: a verification sub-stage step for {@see map()} — `$task` does
     * the item's work, `$verifier` judges it (votes/lenses/quorum allowed).
     *
     * @param array<string, mixed>|null $when
     * @return array<string, mixed>
     */
    public static function mapVerification(string $name, TaskBuilder $task, TaskBuilder $verifier, ?array $when = null): array
    {
        return ['type' => 'verification', 'name' => $name, 'task' => $task, 'verifier' => $verifier]
            + ($when !== null ? ['when' => $when] : []);
    }

    /**
     * A command step for {@see map()}: one argv list run per item, no shell
     * and no model. WHY: per-row plan legs (stamp a ledger, hash a file) are
     * deterministic work; booking a model to press Enter on them was the
     * defect. Elements interpolate like prompts, so `{{item.path}}` binds.
     *
     * $timeout, $cwd and $retries are {@see commandStage()}'s, per item.
     *
     * @param list<string> $command
     */
    public static function mapCommand(string $name, array $command, ?array $when = null, ?int $timeout = null, ?string $cwd = null, int $retries = 0): array
    {
        return ['type' => 'command', 'name' => $name, 'command' => array_values(array_map('strval', $command))]
            + self::commandOptions($timeout, $cwd, $retries)
            + ($when !== null ? ['when' => $when] : []);
    }

    /** @return array{timeout?: int, cwd?: string, retries?: int} */
    private static function commandOptions(?int $timeout, ?string $cwd, int $retries): array
    {
        return CommandOptions::fromDeclaration(
            ($timeout !== null ? ['timeout' => $timeout] : []) + ($cwd !== null ? ['cwd' => $cwd] : []) + ['retries' => $retries],
        )->toDeclaration();
    }

    /**
     * P1-2: a map step's `when:` with every leaf's `step:` spelled `stage:`
     * (the condition grammar's own key); a leaf carrying both is refused.
     *
     * @param array<array-key, mixed> $clause
     * @return array<array-key, mixed>
     */
    public static function stepClause(array $clause, string $at = 'map step'): array
    {
        foreach (['all', 'any'] as $combinator) {
            if (isset($clause[$combinator]) && is_array($clause[$combinator])) {
                $clause[$combinator] = array_map(
                    static fn (mixed $child): mixed => is_array($child) ? self::stepClause($child, $at) : $child,
                    $clause[$combinator],
                );
            }
        }
        if (array_key_exists('step', $clause)) {
            if (array_key_exists('stage', $clause)) {
                throw new \InvalidArgumentException("{$at} \"when\" leaf carries both \"step\" and \"stage\"; spell one");
            }
            $rewritten = [];
            foreach ($clause as $key => $value) {
                $rewritten[$key === 'step' ? 'stage' : $key] = $value;
            }
            $clause = $rewritten;
        }

        return $clause;
    }

    /**
     * Every stage name a NORMALIZED clause reads.
     *
     * @param array<array-key, mixed> $node
     * @return list<string>
     */
    public static function clauseStages(array $node): array
    {
        if (is_array($node['conditions'] ?? null)) {
            $names = [];
            foreach ($node['conditions'] as $child) {
                if (is_array($child)) {
                    $names = [...$names, ...self::clauseStages($child)];
                }
            }

            return $names;
        }

        return is_string($node['stage'] ?? null) ? [$node['stage']] : [];
    }

    /**
     * The names the agents of a parallel map step answer under.
     *
     * @param array<array-key, mixed> $step
     * @return list<string>
     */
    public static function parallelNames(array $step): array
    {
        $names = [];
        foreach (($step['type'] ?? null) === 'parallel' && is_array($step['tasks'] ?? null) ? array_values($step['tasks']) : [] as $i => $task) {
            $names[] = $task instanceof WorkflowTask && $task->name !== null && $task->name !== '' ? $task->name : ($step['name'] ?? '') . '_' . ($i + 1);
        }

        return $names;
    }

    /**
     * Whether $read names a step declared at or after position $i of the
     * author's $steps list (TaskBuilder steps are named by their task).
     *
     * @param list<mixed> $steps
     */
    private static function laterStepName(array $steps, int $i, string $read): bool
    {
        foreach (array_slice($steps, $i) as $step) {
            if (is_array($step) && in_array($read, self::parallelNames($step), true)) {
                return true;
            }
            $name = match (true) {
                $step instanceof TaskBuilder => $step->build()->name,
                is_array($step) && ($step['type'] ?? '') === 'verification' => $step['name'] ?? null,
                is_array($step) && ($step['type'] ?? '') === 'command' => $step['name'] ?? null,
                is_array($step) && in_array($step['type'] ?? '', ['review-fix', 'parallel'], true) => $step['name'] ?? null,
                is_array($step) && ($step['task'] ?? null) instanceof TaskBuilder => $step['task']->build()->name,
                default => null,
            };
            if ($name === $read) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set how many agents of a parallel stage run at once (P0-3). Null, the
     * default, leaves it unset: the engine runs
     * {@see Workflow::defaultConcurrency()} of the host's CPUs,
     * `min(16, max(1, cpus - 2))`. 0 is the explicit "no cap" — every task
     * of a parallel stage is dispatched at once (the linter warns on it).
     *
     * @throws \InvalidArgumentException When $n is negative.
     */
    public function maxConcurrent(?int $n): self
    {
        if ($n !== null && $n < 0) {
            throw new \InvalidArgumentException("maxConcurrent() needs 0 (no cap) or a width of at least 1, got {$n}");
        }

        $this->maxConcurrent = $n;
        return $this;
    }

    /**
     * Set the run-wide agent-dispatch ceiling (P0-3, `config.maxAgents`,
     * default {@see Workflow::DEFAULT_MAX_AGENTS}). Every dispatch counts —
     * retries, stall restarts, loop rounds and an included workflow's
     * agents — and a dispatch past it fails its stage with "agent ceiling
     * reached (N)".
     *
     * @throws \InvalidArgumentException When $n is below 1.
     */
    public function maxAgents(int $n): self
    {
        if ($n < 1) {
            throw new \InvalidArgumentException("maxAgents() needs a whole number of at least 1, got {$n}");
        }

        $this->maxAgents = $n;
        return $this;
    }

    /**
     * P1-7 `config.maxTokens`: a HARD run-wide token ceiling, checked before
     * every dispatch (stage, task, fan-out item, vote, retry, loop round,
     * included workflow). A dispatch that would start at or past it does not
     * start; its stage fails "budget exhausted (spent X of Y tokens)" and the
     * run PAUSES, so a resume under a raised ceiling continues. Also feeds
     * `{{budget.remaining}}` and `until: {budgetBelow: N}`. Null clears it.
     *
     * @throws \InvalidArgumentException When $tokens is below 1.
     */
    public function maxTokens(?int $tokens): self
    {
        if ($tokens !== null && $tokens < 1) {
            throw new \InvalidArgumentException("maxTokens() needs a whole number of at least 1, got {$tokens}");
        }

        $this->maxTokens = $tokens;
        return $this;
    }

    /**
     * P1-7 `config.maxCost`: a HARD run-wide USD ceiling, with exactly the
     * {@see maxTokens()} semantics ("budget exhausted (spent X of Y USD)").
     * Null clears it.
     *
     * @throws \InvalidArgumentException When $usd is not a positive number.
     */
    public function maxCost(int|float|null $usd): self
    {
        if ($usd !== null && (!is_finite((float) $usd) || $usd <= 0)) {
            throw new \InvalidArgumentException('maxCost() needs a positive number of USD, got ' . var_export($usd, true));
        }

        $this->maxCost = $usd === null ? null : (float) $usd;
        return $this;
    }

    /**
     * `config.finalTokens`: how much of the run's token ceiling is kept for the
     * stages with `always: true`, at most half of it ({@see ClosingStages::tokensKept()}).
     *
     * @throws \InvalidArgumentException When $tokens is below 0.
     */
    public function finalTokens(int $tokens): self
    {
        if ($tokens < 0) {
            throw new \InvalidArgumentException("finalTokens() needs a whole number of at least 0, got {$tokens}");
        }

        $this->finalTokens = $tokens;
        return $this;
    }

    /**
     * Return a builder with a verification stage appended: a task runs, then
     * a verifier validates its result.
     *
     * The task executes first; if it succeeds the verifier runs to validate
     * the result. If the verifier returns failure, the entire stage fails.
     *
     * Copy-on-write per the house `with*` law (rv-php-8): the clone carries
     * the stages accumulated so far, the receiver is left untouched, so
     * composing two withers can never double-add. The clone is safe as a
     * shallow copy — every field is a scalar or a copy-on-write array.
     *
     * @param string      $name     Human-readable name for this stage.
     * @param TaskBuilder $task     The task to run and then verify.
     * @param TaskBuilder $verifier The verifier that checks the task output.
     * @param bool|string $capture  Same S3 law as {@see stage()}'s capture, plus the perItem fan-out mode.
     * @param bool        $cache    Same C13 opt-in resume-reuse law as
     *        {@see stage()}'s cache: the recorded hash covers BOTH slots'
     *        task and verifier prompts, so a carried stage replays exactly
     *        what a prior run verified.
     */
    public function withVerification(string $name, TaskBuilder $task, TaskBuilder $verifier, bool|string $capture = false, bool $cache = false): self
    {
        $clone = clone $this;
        $clone->stages[] = [
            'name' => $name,
            'type' => 'verification',
            'task' => $task->build(),
            'verifier' => $verifier->build(),
        ]
            + ($capture !== false ? ['capture' => $capture] : [])
            + ($cache === true ? ['cache' => true] : []);

        return $clone;
    }

    /**
     * Add an include-compose stage (C11): the stage's body is the whole of
     * another registered workflow, run to completion as ONE outer stage row.
     *
     * `uses:` is an ARM, not a fifth stage type: the stored shape keeps
     * `type: 'stage'` (the shared list in {@see Workflow} stays the engine's
     * dispatch truth) and carries the included workflow's name under `uses`,
     * optionally with `with` values interpolated in the OUTER context and
     * injected as the inner start context — a list or object seed keeps its
     * shape and interpolates only the strings inside it. Exactly one body
     * per stage — the loader refuses `uses:` alongside agent:/tasks:/task:/
     * agents:/stages:/parallel:/a non-stage type:, and the engine refuses
     * chains deeper than three nodes or that cycle, both raw English
     * carrying the chain like `a -> b -> c -> d`.
     *
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $with
     */
    public function uses(string $name, string $included, array $with = [], bool|string $capture = false, bool $cache = false): self
    {
        $this->stages[] = [
            'name' => $name,
            'type' => 'stage',
            'uses' => $included,
        ]
            + ($with !== [] ? ['with' => $with] : [])
            + ($capture !== false ? ['capture' => $capture] : [])
            + ($cache === true ? ['cache' => true] : []);

        return $this;
    }

    /**
     * Set the per-stage timeout in seconds.
     */
    public function timeout(int $seconds): self
    {
        $this->timeout = $seconds;
        return $this;
    }

    /**
     * C2: attach a `when:` condition to the stage most recently added by
     * {@see stage()}, {@see parallel()}, {@see pipeline()} or
     * {@see withVerification()}. The clause is normalized and refused at
     * call time by {@see StageCondition::parse()} — malformed grammar never
     * rides into the built workflow (the same law the YAML loader enforces,
     * and the same raw-English InvalidArgumentException shape
     * {@see TaskBuilder::reject()} uses).
     *
     * @param array<string, mixed> $clause the author's `when:` map
     *
     * @throws \InvalidArgumentException when no stage exists to attach to,
     *         or the clause is not the closed grammar.
     */
    public function when(array $clause): self
    {
        if ($this->stages === []) {
            throw new \InvalidArgumentException('when() needs a stage to attach to; call it after stage(), parallel(), pipeline(), commandStage() or withVerification()');
        }

        $normalized = StageCondition::parse($clause);
        $this->stages[array_key_last($this->stages)]['when'] = $normalized;

        return $this;
    }

    /**
     * C4 + P1-5: attach a `loop:` round policy to the stage most recently
     * added by {@see stage()}, {@see parallel()} or {@see withVerification()}.
     * The map is closed — `max` (whole number ≥ 1), `until` (a C2 clause,
     * which here also admits the loop-only leaves `{dry: N}` and
     * `{budgetBelow: N}`) and the optional `accumulate` — normalized and
     * refused at call time, the same raw-English InvalidArgumentException
     * shape {@see when()} rides. A {@see pipeline()} stage and a {@see uses()}
     * stage refuse it, so a built workflow can never carry a round policy its
     * runner would not honour.
     *
     * `accumulate: {pointer, key?}` (P1-5) keeps a deduplicated item set
     * across rounds: each round's typed row(s) must hold a JSON array at
     * `pointer` (a parallel stage unions its agents' rows), `key` names the
     * dedup leaf of each item (absent: the item itself is its identity). The
     * engine exposes `{{seen}}`/`{{fresh}}` and the dry-round count `{dry: N}`
     * reads; `{dry: N}` without `accumulate` could never hold, so it is
     * refused.
     *
     * @param array<string, mixed> $loop the author's `loop:` map
     *
     * @throws \InvalidArgumentException when no stage exists to attach to, the
     *         last stage cannot loop, or the map is not the closed grammar.
     */
    public function loop(array $loop): self
    {
        if ($this->stages === []) {
            throw new \InvalidArgumentException('loop() needs a stage to attach to; call it after stage(), parallel() or withVerification()');
        }

        $lastKey = array_key_last($this->stages);
        $last = $this->stages[$lastKey];
        if (!in_array($last['type'], self::LOOPABLE_TYPES, true)) {
            throw new \InvalidArgumentException(
                "loop() cannot repeat the last stage '" . $last['name'] . "': a '" . $last['type'] . "' stage does not loop (stage, parallel, verification and map stages do)"
            );
        }
        if (array_key_exists('uses', $last)) {
            throw new \InvalidArgumentException(
                "loop() cannot repeat the last stage '" . $last['name'] . "': it carries another workflow (uses), which does not loop"
            );
        }

        $unknown = array_diff(array_keys($loop), self::LOOP_KEYS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                "loop() has unknown key(s) '" . implode("', '", $unknown) . "'; the grammar is " . implode(', ', self::LOOP_KEYS)
            );
        }

        if (!array_key_exists('max', $loop) || !array_key_exists('until', $loop)) {
            throw new \InvalidArgumentException('loop() needs both max and until');
        }

        $max = null;
        if (is_int($loop['max'])) {
            $max = $loop['max'];
        } elseif (is_string($loop['max']) && preg_match('/^-?\d+$/', trim($loop['max'])) === 1) {
            $max = (int) trim($loop['max']);
        }

        if ($max === null || $max < 1) {
            throw new \InvalidArgumentException('loop() needs "max" to be a whole number of at least 1');
        }

        if (!is_array($loop['until'])) {
            throw new \InvalidArgumentException('loop() needs "until" to be a condition map, got ' . get_debug_type($loop['until']));
        }
        $until = StageCondition::parse($loop['until'], allowLoopLeaves: true);

        $normalized = ['max' => $max, 'until' => $until];
        if (array_key_exists('accumulate', $loop)) {
            $normalized['accumulate'] = self::parseAccumulate($loop['accumulate']);
        } elseif (self::clauseUsesOp($until, 'dry')) {
            throw new \InvalidArgumentException(
                'loop() "until" uses {dry: N}, which counts rounds that add nothing new to an accumulated set; add "accumulate: {pointer, key}" or drop the dry leaf'
            );
        }

        $this->stages[$lastKey]['loop'] = $normalized;

        return $this;
    }

    /**
     * P1-5: the ONE `loop.accumulate` parser (builder and YAML loader):
     * `{pointer: <RFC 6901>, key?: <RFC 6901>}` → the same shape, both
     * pointers checked well-formed (`""` is legal: the whole row / item).
     *
     * @return array{pointer: string, key?: string}
     *
     * @throws \InvalidArgumentException naming the offending key.
     */
    public static function parseAccumulate(mixed $accumulate): array
    {
        if (!is_array($accumulate) || array_is_list($accumulate) && $accumulate !== []) {
            throw new \InvalidArgumentException(
                'loop "accumulate" must be a map {pointer: /items, key: /id}, got ' . (is_array($accumulate) ? 'a list' : get_debug_type($accumulate))
            );
        }
        $unknown = array_diff(array_keys($accumulate), self::ACCUMULATE_KEYS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                "loop \"accumulate\" has unknown key(s) '" . implode("', '", $unknown) . "'; the grammar is pointer and key"
            );
        }
        if (!array_key_exists('pointer', $accumulate)) {
            throw new \InvalidArgumentException('loop "accumulate" needs a "pointer" (RFC 6901) to the array each round adds');
        }

        $spec = [];
        foreach (self::ACCUMULATE_KEYS as $name) {
            if (!array_key_exists($name, $accumulate)) {
                continue;
            }
            $value = $accumulate[$name];
            if (!is_string($value)) {
                throw new \InvalidArgumentException("loop \"accumulate\" \"{$name}\" must be a string (an RFC 6901 pointer), got " . get_debug_type($value));
            }
            if (!JsonPointer::isWellFormed($value)) {
                throw new \InvalidArgumentException(
                    "loop \"accumulate\" \"{$name}\" is not a valid RFC 6901 pointer: \"{$value}\" (\"~\" must be written ~0, \"/\" inside a key ~1)"
                );
            }
            $spec[$name] = $value;
        }

        return $spec;
    }

    /**
     * Whether a NORMALIZED condition carries a leaf with $op anywhere in it.
     *
     * @param array<string, mixed> $node
     */
    public static function clauseUsesOp(array $node, string $op): bool
    {
        if (isset($node['conditions']) && is_array($node['conditions'])) {
            foreach ($node['conditions'] as $child) {
                if (is_array($child) && self::clauseUsesOp($child, $op)) {
                    return true;
                }
            }

            return false;
        }

        return ($node['op'] ?? null) === $op;
    }

    /**
     * P1-3: attach a `minSuccess:` partial-failure tolerance to the stage
     * most recently added by {@see parallel()}. The threshold is a whole
     * number of agents (>= 1) or a `"NN%"` string (1-100%) of the stage's
     * agents, rounded UP. Absent (the default) means all must succeed —
     * byte-identical to every pre-P1-3 stage. When met despite failures the
     * stage COMPLETES, its output ends with a `[k of n agents failed: name
     * (status), …]` casualty line, and `{{<stage>.failed}}` interpolates the
     * JSON list of failed result names. A minSuccess stage is exempt from
     * {@see stopOnFirstFailure()}: cancelling siblings on the first casualty
     * would defeat the tolerance the stage declares.
     *
     * Parallel and map stages only (P1-2: a map counts ITEMS): a plain, pipeline, verification or `uses:` stage
     * refuses it. A static agent list is checked here too — a count above
     * the list's length could never be met.
     *
     * @throws \InvalidArgumentException when no parallel stage was added
     *         last, or the threshold is not one of the two spellings.
     */
    public function minSuccess(int|string $threshold): self
    {
        if ($this->stages === []) {
            throw new \InvalidArgumentException('minSuccess() needs a stage to attach to; call it after parallel() or map()');
        }

        $lastKey = array_key_last($this->stages);
        $last = $this->stages[$lastKey];
        if (!in_array($last['type'], self::TOLERANT_TYPES, true)) {
            throw new \InvalidArgumentException(
                "minSuccess() judges parallel and map stages only; the last stage '" . $last['name'] . "' is a '" . $last['type'] . "' stage"
            );
        }

        $normalized = self::parseMinSuccess($threshold);
        $agents = count($last['tasks'] ?? []);
        if (!isset($last['from']) && isset($normalized['count']) && $normalized['count'] > $agents) {
            throw new \InvalidArgumentException(
                "minSuccess {$normalized['count']} exceeds the {$agents} agent" . ($agents === 1 ? '' : 's')
                . " stage '" . $last['name'] . "' declares; it could never be met" . WorkflowKeyRemedy::threshold($agents)
            );
        }

        $this->stages[$lastKey]['minSuccess'] = $normalized;

        return $this;
    }

    /**
     * P2-2: attach a settle announcement to the last stage — a template
     * interpolated when the stage settles (its own `{{<stage>.output}}`,
     * pointers and `{{<stage>.failed}}` in scope) and emitted on the run's
     * announcement stream ({@see WorkflowResult::$announcements}, the
     * engine's sink). Any stage shape may carry one.
     *
     * @throws \InvalidArgumentException With no stage, or a blank template.
     */
    public function announce(string $template): self
    {
        if ($this->stages === []) {
            throw new \InvalidArgumentException('announce() needs a stage to attach to; call it after the stage it narrates');
        }
        if (trim($template) === '') {
            throw new \InvalidArgumentException('announce() needs a non-empty template');
        }

        $this->stages[array_key_last($this->stages)]['announce'] = $template;

        return $this;
    }

    /**
     * The last stage may fail without failing the run: the failure is
     * recorded and announced, and what the stage would have answered reads as
     * empty (`optional: true`). A budget stop, the agent ceiling and a cancel
     * still end the run.
     */
    public function optional(): self
    {
        if ($this->stages === []) {
            throw new \InvalidArgumentException('optional() needs a stage to attach to; call it after the stage that may fail');
        }
        $this->stages[array_key_last($this->stages)]['optional'] = true;

        return $this;
    }

    /**
     * The last stage runs also when the run ends before it, because a stage
     * failed, the run was cancelled or its budget is spent (`always: true`,
     * {@see ClosingStages}).
     */
    public function always(): self
    {
        if ($this->stages === []) {
            throw new \InvalidArgumentException('always() needs a stage to attach to; call it after the stage that is to run in any case');
        }
        $last = array_key_last($this->stages);
        if (isset($this->stages[$last]['from']['queue'])) {
            throw new \InvalidArgumentException('carries "always: true", which a stage that reads a plan board cannot: the rows it takes while a run is ending would be nobody\'s. Give the board a stage without it');
        }
        $this->stages[$last]['always'] = true;

        return $this;
    }

    /**
     * A map step that may fail: its item goes on with the next one.
     *
     * @param array<string, mixed>|TaskBuilder $step a task, or what mapStep(), mapVerification(), mapCommand() or mapReviewFix() returned
     * @return array<string, mixed>
     */
    public static function optionalStep(array|TaskBuilder $step): array
    {
        return ['optional' => true] + ($step instanceof TaskBuilder ? self::mapStep($step) : $step);
    }

    /**
     * The ONE `minSuccess:` parser, shared by {@see minSuccess()} and the
     * YAML loader: an int (or quoted whole number) >= 1 normalizes to
     * `['count' => n]`, an `"NN%"` string with NN in 1..100 to
     * `['percent' => NN]`. Floats, fractions and anything else are refused.
     *
     * @return array{count: int}|array{percent: int}
     *
     * @throws \InvalidArgumentException naming the accepted spellings.
     */
    public static function parseMinSuccess(mixed $threshold): array
    {
        if (is_string($threshold)) {
            $text = trim($threshold);
            if (preg_match('/^(\d+)\s*%$/', $text, $m) === 1) {
                $percent = (int) $m[1];
                if ($percent < 1 || $percent > 100) {
                    throw new \InvalidArgumentException("minSuccess percentage must be from 1% to 100%, got {$text}" . WorkflowKeyRemedy::threshold());
                }

                return ['percent' => $percent];
            }
            if (preg_match('/^-?\d+$/', $text) === 1) {
                $threshold = (int) $text;
            }
        }

        if (!is_int($threshold)) {
            throw new \InvalidArgumentException(
                'minSuccess must be a whole number of agents or a "NN%" percentage, got '
                . (is_string($threshold) ? "\"{$threshold}\"" : get_debug_type($threshold)) . WorkflowKeyRemedy::threshold()
            );
        }

        if ($threshold < 1) {
            throw new \InvalidArgumentException("minSuccess must be at least 1, got {$threshold}" . WorkflowKeyRemedy::threshold());
        }

        return ['count' => $threshold];
    }

    /**
     * How many of $agents must succeed under a normalized threshold: the
     * count as written, or the percentage of $agents rounded UP (never 0).
     *
     * @param array{count?: int, percent?: int} $minSuccess
     */
    public static function requiredSuccesses(array $minSuccess, int $agents): int
    {
        if (isset($minSuccess['percent'])) {
            return max(1, (int) ceil($agents * $minSuccess['percent'] / 100));
        }

        return (int) ($minSuccess['count'] ?? $agents);
    }

    /**
     * The author's spelling of a normalized threshold, for diagnostics.
     *
     * @param array{count?: int, percent?: int} $minSuccess
     */
    public static function minSuccessLabel(array $minSuccess): string
    {
        return isset($minSuccess['percent']) ? $minSuccess['percent'] . '%' : (string) ($minSuccess['count'] ?? '?');
    }

    /**
     * Configure whether a parallel stage stops immediately on the first agent failure.
     *
     * When true (fail-fast), all queued agents are cancelled as soon as any agent
     * fails. When false (wait-for-all), all agents complete before the stage is
     * marked failed.
     *
     * Implementation chain: WorkflowBuilder stores this in $stopOnFirstFailure,
     * which WorkflowEngine reads to call AgentWorkerPool::withStopOnFirstFailure(),
     * which sets an internal flag checked by executeAll() to cancel remaining agents.
     */
    public function stopOnFirstFailure(bool $stop): self
    {
        $this->stopOnFirstFailure = $stop;
        return $this;
    }

    /**
     * What the run answers with: a text with tokens (`'{{report.output}}'`),
     * the name of a stage, or `['stage' => 'verify', 'pointer' => '/confirmed']`.
     * Without it that is the output of the last stage.
     *
     * @param string|array<array-key, mixed> $result
     */
    public function result(string|array $result): self
    {
        $this->result = self::resultSpec($result, array_values(array_map(static fn (array $stage): string => (string) ($stage['name'] ?? ''), $this->stages)));

        return $this;
    }

    /**
     * The one law for the PHP and the YAML spelling of a result.
     *
     * @param list<string> $stages the names of the workflow's stages
     * @return string|array{stage: string, pointer: string}
     */
    public static function resultSpec(mixed $result, array $stages): string|array
    {
        $example = 'result: {stage: ' . ($stages === [] ? '<stage>' : $stages[array_key_last($stages)]) . '}';
        if (is_string($result)) {
            if (trim($result) === '') {
                throw new \InvalidArgumentException("\"result\" is empty; delete it for the output of the last stage, or write `{$example}`");
            }

            return in_array(trim($result), $stages, true) ? ['stage' => trim($result), 'pointer' => ''] : $result;
        }
        if (!is_array($result) || $result === [] || array_is_list($result)) {
            throw new \InvalidArgumentException('"result" must be a map with a stage, or a text, got ' . (is_array($result) ? ($result === [] ? 'nothing' : 'a list') : get_debug_type($result)) . "; write `{$example}`");
        }
        $unknown = array_diff(array_keys($result), WorkflowRegistry::YAML_RESULT_KEYS);
        if ($unknown !== []) {
            // `outputs: {sha: "{{build.sha}}"}` is how others return several.
            $named = array_values(array_filter(array_map(static fn (mixed $value): ?array => is_string($value) ? WorkflowAnswer::loneToken($value) : null, $result), static fn (?array $token): bool => $token !== null && in_array($token[0], $stages, true)));
            throw new \InvalidArgumentException('"result" has unknown ' . (count($unknown) === 1 ? 'key ' : 'keys ') . '"' . implode('", "', $unknown) . '"; supported keys: ' . implode(', ', WorkflowRegistry::YAML_RESULT_KEYS)
                . '. A result is one value: write `' . ($named === [] ? $example : "result: {stage: {$named[0][0]}}") . '` for the whole answer of a stage, and let that stage put together what belongs to it');
        }
        $stage = $result['stage'] ?? null;
        if (!is_string($stage) || trim($stage) === '') {
            throw new \InvalidArgumentException("\"result\" needs the name of a stage; write `{$example}`");
        }
        $pointer = $result['pointer'] ?? '';
        if (!is_string($pointer) || !JsonPointer::isWellFormed($pointer)) {
            throw new \InvalidArgumentException('"result" pointer must be an RFC 6901 pointer like "/confirmed", got ' . (is_string($pointer) ? "\"{$pointer}\"" : get_debug_type($pointer)));
        }
        if ($pointer !== '' && !str_starts_with($pointer, '/')) {
            throw new \InvalidArgumentException("\"result\" pointer \"{$pointer}\" has no slash before its first name; write pointer: \"" . WorkflowKeyRemedy::slashed($pointer) . '"');
        }
        if (!in_array($stage, $stages, true)) {
            $meant = NearestName::of($stage, $stages);
            throw new \InvalidArgumentException("\"result\" reads \"{$stage}\", which is no stage of this workflow. " . ($meant === null ? 'Its stages are: ' . implode(', ', $stages) : "Did you mean `result: {stage: {$meant}" . ($pointer === '' ? '' : ", pointer: {$pointer}") . '}`?'));
        }

        return ['stage' => $stage, 'pointer' => $pointer];
    }

    /**
     * Assemble and return the immutable Workflow value object.
     */
    public function build(): Workflow
    {
        return new Workflow(
            name: $this->name,
            description: $this->description,
            stages: $this->stages,
            maxConcurrent: $this->maxConcurrent,
            timeout: $this->timeout,
            stopOnFirstFailure: $this->stopOnFirstFailure,
            maxAgents: $this->maxAgents,
            maxTokens: $this->maxTokens,
            maxCost: $this->maxCost,
            finalTokens: $this->finalTokens,
            result: $this->result,
        );
    }
}
