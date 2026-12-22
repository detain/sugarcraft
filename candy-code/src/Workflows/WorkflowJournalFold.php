<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What a run's journal lines add up to: the run's header, its stages and one
 * record per agent or command. The one place that knows what a line means;
 * {@see WorkflowProgressTail} reads its counts from it and
 * {@see WorkflowStepFeed} its steps.
 *
 * AN END MAY BE WRITTEN TWICE. A forked child writes its agent's end, and so
 * does the engine for an agent that did not complete, because a killed child
 * writes nothing. The second line for the same attempt changes no status and
 * adds no agent; its spend covers every attempt (the engine's result does), so
 * an agent's spend is the larger of the engine's figure and the sum of what
 * its attempts reported.
 *
 * WHAT ENDS A RUNNING AGENT besides its own line: the run's `end`, and the
 * `run` line of a later leg — a run whose process was killed says neither, and
 * its agents are plainly gone once somebody resumed it.
 *
 * Lines written before agents carried a label, a kind or an attempt still
 * fold: a start after an end is the next attempt.
 */
final class WorkflowJournalFold
{
    /** A loop that announces every round must not make a reader grow with it. */
    public const ANNOUNCEMENTS_KEPT = 200;

    private string $runId = '';

    private string $session = '';

    private string $name = '';

    /** @var list<string> */
    private array $stages = [];

    private string $stage = '';

    private int $stageIndex = 0;

    private int $stagesSeen = 0;

    /** Counts stage starts: an agent belongs to the one it was first seen in. */
    private int $wave = 0;

    /** Counts the times the run was started or resumed. */
    private int $leg = 0;

    /** @var array<string, array{status: string, round: int, error: ?string, optional: bool}> */
    private array $stageStates = [];

    /** @var array<string, int> the wave each stage last started, by its path through the `uses:` stages around it */
    private array $stageWaves = [];

    /** @var array<string, true> the optional stages that failed, by the same path */
    private array $wentOnWithout = [];

    /** What the run's end says of them, which also counts those whose line is no longer kept; null until then. */
    private ?int $optionalFailed = null;

    /**
     * @var array<string, array{label: StepLabel, name: string, kind: string, status: string, attempt: int, model: string,
     *     spend: array<int, array{0: int, 1: float}>, total: ?array{0: int, 1: float}, error: ?string, transcript: ?string,
     *     startedAt: ?float, settledAt: ?float, wave: int, leg: int, top: array{0: string, 1: int}, optional: bool}>
     */
    private array $agents = [];

    /** @var array<string, true> ids of the agents that run */
    private array $running = [];

    /** @var array<string, true> ids of the agents a line changed since {@see takeTouched()} */
    private array $touched = [];

    /** @var list<array{line: string, kind: string, stage: ?string}> the newest, at most {@see ANNOUNCEMENTS_KEPT} */
    private array $announcements = [];

    private string $lastError = '';

    private string $ended = '';

    /** @param array<string, mixed> $event @return bool whether anything changed */
    public function add(array $event): bool
    {
        return match ($event['e'] ?? null) {
            WorkflowProgressJournal::E_RUN => $this->run($event),
            WorkflowProgressJournal::E_STAGE => $this->stageLine($event),
            WorkflowProgressJournal::E_AGENT => $this->agentLine($event),
            WorkflowProgressJournal::E_ANNOUNCE => $this->announceLine($event),
            WorkflowProgressJournal::E_END => $this->end($event),
            default => false,
        };
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function session(): string
    {
        return $this->session;
    }

    public function name(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function stages(): array
    {
        return $this->stages;
    }

    /** @return array<string, array{status: string, round: int, error: ?string, optional: bool}> */
    public function stageStates(): array
    {
        return $this->stageStates;
    }

    /** @return list<array{line: string, kind: string, stage: ?string}> */
    public function announcements(): array
    {
        return $this->announcements;
    }

    public function ended(): string
    {
        return $this->ended;
    }

    public function progress(): WorkflowProgress
    {
        $running = $ok = $failed = $tokens = 0;
        $cost = 0.0;
        foreach ($this->agents as $agent) {
            [$spent, $paid] = self::spend($agent);
            $tokens += $spent;
            $cost += $paid;
            if ($agent['kind'] !== WorkflowStep::KIND_AGENT) {
                continue;
            }
            if ($agent['status'] === WorkflowStep::RUNNING) {
                $running++;
            } elseif ($agent['wave'] === $this->wave && $agent['status'] !== WorkflowStep::INTERRUPTED) {
                // The counts are the stage in flight's: a new stage (or a new
                // round of a loop) starts them over.
                $agent['status'] === WorkflowStep::COMPLETED ? $ok++ : $failed++;
            }
        }

        return new WorkflowProgress(
            name: $this->name,
            stages: $this->stages,
            stage: $this->stage,
            stageIndex: $this->stageIndex,
            stageCount: \count($this->stages),
            running: $running,
            ok: $ok,
            failed: $failed,
            tokens: $tokens,
            costUsd: $cost,
            lastError: $this->lastError,
            ended: $this->ended,
            optionalFailed: $this->optionalFailed ?? \count($this->wentOnWithout),
        );
    }

    public function hasRunning(): bool
    {
        return $this->running !== [];
    }

    /** @return list<string> ids of the agents that run */
    public function running(): array
    {
        return array_map('strval', array_keys($this->running));
    }

    /**
     * The ids of the agents a line changed since the last call, each once, in
     * the order they changed.
     *
     * @return list<string>
     */
    public function takeTouched(): array
    {
        $touched = array_map('strval', array_keys($this->touched));
        $this->touched = [];

        return $touched;
    }

    /**
     * Every step, in the order they started.
     *
     * @param bool $writerGone the process that ran them is known to be gone
     * @return list<WorkflowStep>
     */
    public function steps(bool $writerGone = false): array
    {
        return $this->stepsOf(array_map('strval', array_keys($this->agents)), $writerGone);
    }

    /**
     * The steps of agents $ids, in that order.
     *
     * @param list<string> $ids
     * @return list<WorkflowStep>
     */
    public function stepsOf(array $ids, bool $writerGone = false): array
    {
        $steps = [];
        foreach ($ids as $id) {
            $agent = $this->agents[$id];
            [$tokens, $cost] = self::spend($agent);
            $steps[] = new WorkflowStep(
                id: $agent['transcript'] === null ? $id : basename($agent['transcript'], '.jsonl'),
                agentId: $id,
                label: $agent['label'],
                name: $agent['name'],
                kind: $agent['kind'],
                status: $writerGone && $agent['status'] === WorkflowStep::RUNNING ? WorkflowStep::INTERRUPTED : $agent['status'],
                attempt: $agent['attempt'],
                model: $agent['model'],
                tokens: $tokens,
                costUsd: $cost,
                error: $agent['error'],
                transcript: $agent['transcript'],
                startedAt: $agent['startedAt'],
                settledAt: $agent['settledAt'],
                leg: $agent['leg'],
                topStage: $agent['top'][0],
                topRound: $agent['top'][1],
                optional: $agent['optional'],
            );
        }

        return $steps;
    }

    /** @param array<string, mixed> $event */
    private function run(array $event): bool
    {
        $this->runId = self::text($event, 'run') ?? $this->runId;
        $this->name = self::text($event, 'name') ?? $this->name;
        $this->session = $this->session !== '' ? $this->session : (self::text($event, 'session') ?? '');
        $stages = is_array($event['stages'] ?? null) ? $event['stages'] : [];
        $this->stages = array_values(array_filter($stages, 'is_string'));
        if (($event['carried'] ?? null) === true) {
            // The header repeated at the top of a rotated journal, not a new leg.
            return true;
        }
        $this->ended = '';
        $this->optionalFailed = null;
        $this->leg++;
        $this->interruptRunning(self::time($event));

        return true;
    }

    /** @param array<string, mixed> $event */
    private function stageLine(array $event): bool
    {
        $stage = self::text($event, 'stage');
        if ($stage === null) {
            return false;
        }
        $status = (string) ($event['status'] ?? '');
        $error = self::text($event, 'error');
        $within = StepLabel::fromArray($event)->within;
        $optional = ($event['optional'] ?? null) === true;
        $path = [...array_column($within, 'stage'), $stage];
        $key = implode("\n", $path);
        unset($this->wentOnWithout[$key]);
        // Of the run's own stages: an included workflow may use one of their names.
        $this->stageStates[$stage] = ['status' => $status, 'round' => is_int($event['round'] ?? null) ? $event['round'] : 0, 'error' => $error, 'optional' => $optional && $within === []];
        if ($status === 'started') {
            if ($stage !== $this->stage) {
                $this->stagesSeen++;
            }
            $this->stage = $stage;
            $position = array_search($stage, $this->stages, true);
            $this->stageIndex = $position === false ? $this->stagesSeen : $position + 1;
            $this->stageWaves[$key] = ++$this->wave;
        } elseif ($error !== null) {
            $this->lastError = $stage . ': ' . $error;
        }
        if ($optional) {
            $this->wentOnWithout[$key] = true;
            $this->markFailures($path, $this->stageWaves[$key] ?? 0);
        }

        return true;
    }

    /**
     * The run went on without the stage at $path: so it did without each of
     * its steps that did not complete since wave $since, in which it started.
     *
     * @param list<string> $path
     */
    private function markFailures(array $path, int $since): void
    {
        foreach ($this->agents as $id => $agent) {
            $label = $agent['label'];
            if ($agent['wave'] >= $since && $agent['status'] !== WorkflowStep::COMPLETED
                && \array_slice([...array_column($label->within, 'stage'), $label->stage], 0, \count($path)) === $path) {
                $this->keep((string) $id, ['optional' => true] + $agent);
            }
        }
    }

    /** @param array<string, mixed> $event */
    private function agentLine(array $event): bool
    {
        $id = self::text($event, 'agent');
        if ($id === null) {
            return false;
        }
        $status = (string) ($event['status'] ?? '');
        $running = $status === WorkflowStep::RUNNING;
        $known = $this->agents[$id] ?? null;
        $settled = $known !== null && $known['status'] !== WorkflowStep::RUNNING;
        $attempt = is_int($event['attempt'] ?? null)
            ? max(1, $event['attempt'])
            : ($known['attempt'] ?? 1) + ($running && $settled ? 1 : 0);

        $label = StepLabel::fromArray($event);
        $agent = $known ?? [
            'label' => new StepLabel(), 'name' => '', 'kind' => WorkflowStep::KIND_AGENT, 'status' => WorkflowStep::RUNNING, 'attempt' => $attempt,
            'model' => '', 'spend' => [], 'total' => null, 'error' => null, 'transcript' => null,
            'startedAt' => $running ? self::time($event) : null, 'settledAt' => null, 'wave' => $this->wave, 'leg' => $this->leg,
            'top' => $this->place($label), 'optional' => false,
        ];
        $agent['label'] = $label->isEmpty() ? $agent['label'] : $label;
        $agent['name'] = self::text($event, 'name') ?? $agent['name'];
        $agent['kind'] = self::text($event, 'kind') ?? $agent['kind'];
        $byEngine = ($event['by'] ?? null) === WorkflowProgressJournal::BY_ENGINE;
        if (!$byEngine || $agent['model'] === '') {
            // The agent's own process knows the model that answered; the
            // engine knows only the one it asked for.
            $agent['model'] = self::text($event, 'model') ?? $agent['model'];
        }
        $agent['transcript'] = self::text($event, 'transcript') ?? $agent['transcript'];

        if ($running) {
            if ($attempt >= $agent['attempt'] && !($settled && $attempt === $known['attempt'])) {
                $agent['attempt'] = $attempt;
                $agent['status'] = WorkflowStep::RUNNING;
                $agent['settledAt'] = null;
                $agent['optional'] = false;
            }
            $this->keep($id, $agent);

            return true;
        }

        $spend = [
            is_int($event['tokens'] ?? null) ? $event['tokens'] : 0,
            is_float($event['cost'] ?? null) || is_int($event['cost'] ?? null) ? (float) $event['cost'] : 0.0,
        ];
        if ($byEngine) {
            $agent['total'] = $spend;
        } else {
            $agent['spend'][$attempt] = $spend;
        }
        // A late word about an earlier attempt, or a second one about this
        // attempt, is spend and nothing else.
        if ($attempt >= $agent['attempt'] && !($settled && $attempt === $known['attempt'] && $known['status'] !== WorkflowStep::INTERRUPTED)) {
            $agent['attempt'] = $attempt;
            $agent['status'] = $status === '' ? 'failed' : $status;
            $agent['settledAt'] = self::time($event);
            $agent['error'] = $status === WorkflowStep::COMPLETED ? null : self::text($event, 'error');
            if ($agent['error'] !== null) {
                $this->lastError = $agent['error'];
            }
        }
        $this->keep($id, $agent);

        return true;
    }

    /**
     * The stage of the run a step first seen now counts to, and its round: what
     * the label says of an including stage, else the stage's own line; where that
     * is no longer kept, the label's round, unless a loop inside the stage counts there.
     *
     * @return array{0: string, 1: int}
     */
    private function place(StepLabel $label): array
    {
        $stage = $label->topStage() !== '' ? $label->topStage() : $this->stage;

        return [$stage, max(1, $label->within[0]['round'] ?? $this->stageStates[$stage]['round'] ?? max($label->round, $label->stageRound))];
    }

    /** @param array<string, mixed> $event */
    private function announceLine(array $event): bool
    {
        $line = self::text($event, 'line');
        if ($line === null) {
            return false;
        }
        $this->announcements[] = ['line' => $line, 'kind' => self::text($event, 'kind') ?? 'announce', 'stage' => self::text($event, 'stage')];
        if (\count($this->announcements) > self::ANNOUNCEMENTS_KEPT) {
            array_shift($this->announcements);
        }

        return true;
    }

    /** @param array<string, mixed> $event */
    private function end(array $event): bool
    {
        $this->ended = (string) ($event['status'] ?? '');
        $this->optionalFailed = is_int($event['optionalFailed'] ?? null) ? max(0, $event['optionalFailed']) : 0;
        $this->interruptRunning(self::time($event));

        return true;
    }

    private function interruptRunning(?float $at): void
    {
        foreach ($this->running() as $id) {
            $this->keep($id, ['status' => WorkflowStep::INTERRUPTED, 'settledAt' => $at] + $this->agents[$id]);
        }
    }

    /**
     * @param array{label: StepLabel, name: string, kind: string, status: string, attempt: int, model: string,
     *     spend: array<int, array{0: int, 1: float}>, total: ?array{0: int, 1: float}, error: ?string, transcript: ?string,
     *     startedAt: ?float, settledAt: ?float, wave: int, leg: int, top: array{0: string, 1: int}, optional: bool} $agent
     */
    private function keep(string $id, array $agent): void
    {
        $this->agents[$id] = $agent;
        $this->touched[$id] = true;
        if ($agent['status'] === WorkflowStep::RUNNING) {
            $this->running[$id] = true;
        } else {
            unset($this->running[$id]);
        }
    }

    /**
     * @param array{spend: array<int, array{0: int, 1: float}>, total: ?array{0: int, 1: float}, ...} $agent
     * @return array{0: int, 1: float}
     */
    private static function spend(array $agent): array
    {
        return [
            max((int) array_sum(array_column($agent['spend'], 0)), $agent['total'][0] ?? 0),
            max((float) array_sum(array_column($agent['spend'], 1)), $agent['total'][1] ?? 0.0),
        ];
    }

    /** @param array<string, mixed> $event */
    private static function text(array $event, string $key): ?string
    {
        return is_string($event[$key] ?? null) && $event[$key] !== '' ? $event[$key] : null;
    }

    /** @param array<string, mixed> $event */
    private static function time(array $event): ?float
    {
        return is_float($event['t'] ?? null) || is_int($event['t'] ?? null) ? (float) $event['t'] : null;
    }
}
