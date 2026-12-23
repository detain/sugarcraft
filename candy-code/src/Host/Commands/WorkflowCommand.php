<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tui\WorkflowChip;
use SugarCraft\Code\Workflows\PlanSurroundings;
use SugarCraft\Code\Workflows\ResumableRuns;
use SugarCraft\Code\Workflows\RunContextValue;
use SugarCraft\Code\Workflows\StageResult;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowAnswer;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowNotFoundException;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowReply;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowStepFeed;
use SugarCraft\Code\Workflows\WorkflowToolGuide;

/**
 * `/workflow run|pause|resume|status|list|lint` (roadmap O-2h moved it out of
 * `Chat::handleWorkflowCommand()`; `Chat::workflowRun()` and
 * `Chat::driveWorkflowFiber()` delegate here).
 *
 * A run is a TURN, not a reply: {@see start()} answers with the echo and a
 * {@see CommandEffect::occupyTurn()} whose thunk steps the run's fiber from a
 * loop timer ({@see drive()}), so the TUI repaints between polls and a
 * headless host's loop never blocks. Everything else answers at once, and
 * holds whatever turn is running — `/workflow pause|status|view` may be typed
 * inside the run they control (audit WF-4).
 *
 * The read-only-window refusal of `run`/`resume` stays in `Chat`: it is about
 * which TUI owns the session, and a headless host holds the session's lock.
 */
final class WorkflowCommand implements HostCommand
{
    /**
     * How often the run's fiber is resumed. The loop is free between two
     * resumes, which is when the TUI paints the sub-agents the suspended run
     * has live.
     */
    public const STEP_INTERVAL_SECONDS = 0.05;

    /** `/workflow run --wait <name>`: the run in this turn, not in the daemon. */
    private const WAIT_FLAG = '--wait';

    /** How many of a session's runs `/workflow list` names, the latest first. */
    private const LISTED_RUNS = 10;

    public function run(CommandContext $context, string $inputText): CommandResult
    {
        $engine = $context->workflowEngine;
        if ($engine === null) {
            return self::respond($inputText, Lang::t('host.workflow.not_configured'), true);
        }

        [$command, $args] = self::subcommand($inputText);
        if ($context->onlyOwn() && trim($args) !== '' && \in_array($command, ['pause', 'resume', 'status', 'view'], true)) {
            $own = self::ownRun($engine, trim($args), (string) $context->currentSessionId(), $command === 'resume');
            if ($own === null) {
                // One answer for another conversation's run and for none.
                return self::respond($inputText, Lang::t('host.workflow.error', ['error' => Lang::t('host.workflow.no_run', ['id' => WorkflowRunId::printable(trim($args))])]), true);
            }
            $args = $own;
        }

        return match ($command) {
            '', 'help' => self::help($inputText),
            'run' => self::start($engine, $inputText, $args, $context),
            'pause' => WorkflowDaemonControl::pause($context, $inputText, trim($args)) ?? self::pause($engine, $inputText, $args),
            'resume' => self::goOn($engine, $inputText, trim($args), $context),
            'status' => self::status($engine, $inputText, $args, $context),
            'view' => self::view($engine, $inputText, trim($args)),
            'list' => self::list($engine, $inputText, $context),
            'lint' => self::lintCommand($inputText, $args, $context),
            default => self::help($inputText, Lang::t('host.workflow.unknown_command', ['command' => $command])),
        };
    }

    /**
     * The sub-command word and the rest of `/workflow <word> <rest>`; the word
     * is '' for a bare `/workflow`.
     *
     * @return array{0: string, 1: string}
     */
    public static function subcommand(string $inputText): array
    {
        $after = CommandText::argument($inputText);
        if ($after === '') {
            return ['', ''];
        }

        $parts = preg_split('/\s+/', $after, 2) ?: [$after];

        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * Whether `/workflow <draft>` answers at once (help, the run list, a run's
     * status) rather than waiting on a turn or being refused outright.
     * `pause` is NOT on this list on purpose: only a workflow turn lets the
     * pause through — that pass is Chat's mid-run control arm, consulted
     * before any policy — and at a model turn a pause mid-flight is refused
     * exactly as it was before the watching verbs existed. Unknown words
     * refuse too, keeping the family narrow.
     */
    public static function answersAtOnce(string $inputText): bool
    {
        return match (self::subcommand($inputText)[0]) {
            '', 'help', 'list', 'status', 'view' => true,
            default => false,
        };
    }

    /**
     * The verbs that take the turn: `run` and `resume` drive a workflow fiber
     * and `respond()` holds the turn for them; `lint` is only held out of
     * tidiness, since it reads the disk the model may be mid-edit on.
     */
    public static function occupiesTurn(string $command): bool
    {
        return match ($command) {
            'run', 'resume', 'lint' => true,
            default => false,
        };
    }

    /**
     * {@see occupiesTurn()} over a whole draft line: `run` and `resume` would
     * interleave a second run and `lint` reads the disk the model may be
     * mid-edit on, so mid-turn these queue behind the turn instead of being
     * refused — the queue answers them the moment the turn settles.
     */
    public static function planCarrying(string $inputText): bool
    {
        return self::occupiesTurn(self::subcommand($inputText)[0]);
    }

    /**
     * A workflow command's answer: the echo and the reply, UI-only.
     *
     * The turn is HELD, not released: every caller runs idle except
     * `/workflow pause|status|view` mid-run (audit WF-4), and releasing it there
     * would free the run's turn while its fiber keeps going.
     */
    private static function respond(string $inputText, string $response, bool $error = false): CommandResult
    {
        $result = $error
            ? CommandResult::errorReply($inputText, $response)
            : CommandResult::reply($inputText, $response);

        // The turn is HELD, not released: every caller runs idle except
        // `/workflow pause|status|view` mid-run (audit WF-4), and releasing it
        // there would free the run's turn while its fiber keeps going.
        return $result->holdingTurn();
    }

    /**
     * The error sentence `/workflow` answers with, as a flagged UI-only row
     * (ISS-097): the occupy channel's report is a string, so the verdict has
     * to ride in the row itself — both drivers land a `Message` report
     * verbatim.
     */
    public static function errorRow(string $error): Message
    {
        return Message::assistant(Lang::t('host.workflow.error', ['error' => $error]))->withUiOnly()->withError();
    }

    /**
     * Show help text for /workflow command.
     */
    private static function help(string $inputText, ?string $error = null): CommandResult
    {
        $lines = [];
        if ($error !== null) {
            $lines[] = Lang::t('host.workflow.error', ['error' => $error]);
            $lines[] = '';
        }
        $lines[] = Lang::t('host.workflow.help.heading');
        $lines[] = '';
        $lines[] = Lang::t('host.workflow.help.run');
        $lines[] = Lang::t('host.workflow.help.pause');
        $lines[] = Lang::t('host.workflow.help.resume');
        $lines[] = Lang::t('host.workflow.help.status');
        $lines[] = Lang::t('host.workflow.help.view');
        $lines[] = Lang::t('host.workflow.help.list');
        $lines[] = Lang::t('host.workflow.help.lint');
        $lines[] = Lang::t('host.workflow.help.self');
        $lines[] = '';
        $lines[] = Lang::t('host.workflow.help.note');
        // Whoever mistyped a command wants the commands, not how a plan is written.
        if ($error === null) {
            $lines[] = '';
            $lines[] = self::writingHelp();
        }

        return self::respond($inputText, implode("\n", $lines), $error !== null);
    }

    /**
     * How a workflow is written, for a person and in their language; Markdown, or
     * with $terminal what is printed as it stands, without the marks of a heading
     * and of a code block.
     */
    public static function writingHelp(bool $terminal = false): string
    {
        $rules = [
            Lang::t('host.workflow.rule.command'),
            Lang::t('host.workflow.rule.first'),
            Lang::t('host.workflow.rule.exit'),
            Lang::t('host.workflow.rule.tools'),
            Lang::t('host.workflow.rule.width'),
        ];
        $heading = Lang::t('host.workflow.help.writing_heading');
        $lines = [$terminal ? trim($heading, '*') : $heading, '', Lang::t('host.workflow.help.writing'), ''];
        foreach ($rules as $i => $rule) {
            $lines[] = ($i + 1) . '. ' . $rule;
        }

        $example = WorkflowToolGuide::SMALL_EXAMPLE;

        return implode("\n", $lines) . "\n\n" . ($terminal ? $example : "```yaml\n{$example}\n```");
    }

    /**
     * Handle /workflow run command.
     *
     * ## This used to freeze the whole TUI, and why the obvious fix was wrong
     *
     * `WorkflowEngine::run()` was called synchronously from inside `update()`,
     * so no frame painted, no keystroke was read and no spinner turned until
     * the last stage was over — for as long as the run took, up to
     * `ProcessExecutor`'s 300s-per-worker ceiling.
     *
     * The fix recorded here for a long time was "the fork-plus-socket pattern
     * {@see \SugarCraft\Code\Backend\EngineBackend::completeAsync()} already uses". Measured,
     * that pattern would have made the command asynchronous and made the
     * feature it was blocking permanently unreachable: the split-pane
     * compositor renders from `AgentManager::liveOutputs()`, which reads the
     * manager's sub-agent map — an object graph in THIS process. Fork the
     * workflow and every sub-agent it creates lives, and dies, in a child the
     * renderer cannot see. The parent would repaint a blank pane promptly.
     *
     * ## What it does instead
     *
     * The run goes into a `\Fiber`, and the driver resumes it from a periodic
     * timer on the same ReactPHP loop that repaints
     * ({@see drive()}). A fiber suspends its whole call stack, so
     * one suspension point deep inside the pool
     * ({@see \SugarCraft\Code\Agents\AgentWorkerPool::idle()}) yields the
     * entire `Chat → WorkflowEngine → AgentManager → AgentWorkerPool` chain
     * back to the loop, and everything stays in this process where the
     * renderer can see it.
     *
     * Nothing runs before this method returns: the fiber is not started here,
     * only handed to the timer. `update()` returns on the same tick the user
     * pressed Enter, with the command echoed and `inFlight` set.
     *
     * WHAT IS NOT COVERED: the yield granularity is one poll of a parallel
     * stage's worker pool. A stage type that blocks the PARENT rather than
     * dispatching to workers still holds the fiber for its duration; it just
     * no longer holds it for the whole workflow.
     *
     * All of that is the run IN THIS TURN: a `--wait`, a PHP workflow, a plan
     * that could ask a permission question, `workflow.background` off, or a
     * host without a daemon. Any other run goes to the daemon first
     * ({@see WorkflowDaemonControl::run()}) and holds no turn at all.
     *
     * The run itself is {@see CommandEffect::occupyTurn()}: `Chat` drives the
     * fiber from its Cmd channel and a headless host from its loop, both
     * through {@see drive()}.
     */
    public static function start(WorkflowEngineInterface $engine, string $inputText, string $args, ?CommandContext $commandContext = null): CommandResult
    {
        [$workflowName, $context, $problems, $wait] = self::parseRunArguments($args, $commandContext?->root, $commandContext?->runBackend instanceof EngineBackend ? $commandContext->runBackend->permissionGate() : null, $commandContext?->chat === null ? null : $commandContext->fileToRead(...));

        if ($problems !== []) {
            // Loud refusal, not silent drop: the old whitespace split quietly
            // ran the plan without any pair it could not parse, and gave values
            // no way to carry a space.
            return self::respond(
                $inputText,
                Lang::t('host.workflow.error', ['error' => 'Malformed run arguments: '
                    . implode('; ', $problems)
                    . '. Quote values that contain spaces (key="two words").']),
                true,
            );
        }

        if ($workflowName === '') {
            return self::help($inputText, Lang::t('host.workflow.usage.run'));
        }
        // The name as it was parsed: the text may put a flag or a quote before it.
        $commandContext?->chat?->hold(new ToolCall('Workflow', ['workflow' => $workflowName]));

        // P0-4: lint before the first dispatch. Errors refuse the run with
        // nothing spent; warnings ride the report under its heading.
        $lintWarnings = '';
        $lint = $commandContext === null ? null : self::preRunLint($workflowName, $context, $commandContext);
        if ($lint !== null) {
            if ($lint->hasErrors()) {
                return self::respond(
                    $inputText,
                    Lang::t('host.workflow.error', ['error' => sprintf(
                        "workflow `%s` was not run: lint found %d error(s), %d warning(s) (nothing was dispatched).\n%s",
                        $workflowName,
                        $lint->errorCount(),
                        $lint->warningCount(),
                        $lint->renderFindings(),
                    )]),
                    true,
                );
            }
            $lintWarnings = WorkflowTool::lintWarningHeader($lint);
        }

        // Out of the turn when it can be, as a run the model starts: the
        // session stays usable and the run outlives this process.
        $background = $wait || $commandContext === null ? null
            : WorkflowDaemonControl::run($commandContext, $inputText, $workflowName, $context, self::registryFor($commandContext), $lintWarnings);
        if ($background instanceof CommandResult) {
            return $background;
        }

        // The run's Esc Esc: held as this turn's inFlightCancellation, so the
        // double-Escape arm's existing cancel() reaches the engine, which
        // kills the stage's agents and stops the run (see drive()).
        $cancellation = CancellationSource::new();

        // Built here, started by the driver's FIRST timer tick. Everything
        // inside runs off the main stack.
        $local = LocalWorkflowRun::on($engine, $commandContext, $cancellation);
        $fiber = new \Fiber(static function () use ($engine, $workflowName, $context, $cancellation, $lintWarnings, $local) {
            try {
                $result = $local->execute(static fn (): WorkflowResult => $engine->run($workflowName, $context, $cancellation));

                return self::withLintWarnings(self::describeWorkflowResult($workflowName, $result, resumable: self::canGoOn($engine, $result)), $lintWarnings);
            } catch (\Throwable $e) {
                // One catch, where there used to be three arms
                // ({@see \SugarCraft\Code\Workflows\WorkflowNotFoundException}, {@see \SugarCraft\Code\Workflows\WorkflowLoadException},
                // everything else) that produced the same string: inside a
                // fiber the distinction matters LESS, not more, because an
                // uncaught throw here surfaces on the driver's timer tick with
                // no user-facing context at all.
                return self::errorRow($e->getMessage());
            }
        });

        // The workflow is a turn: it occupies the session, the spinner should
        // run, and a second prompt must queue behind it rather than interleave
        // with it. Released when drive() settles, on both the success and the
        // error path -- both resolve, neither rejects.
        return self::echoing($inputText, $background)->withEffect(
            CommandEffect::occupyTurn(static fn (): PromiseInterface => self::drive($fiber, onStep: $local->step(...)), $cancellation),
        );
    }

    /** $inputText echoed, with why the run holds this turn when $why says so. */
    private static function echoing(string $inputText, ?string $why): CommandResult
    {
        return $why === null
            ? CommandResult::echo($inputText)
            : CommandResult::reply($inputText, Lang::t('host.workflow.here', ['reason' => $why]));
    }

    /**
     * P0-4: the pre-run lint of a named workflow, through the same registry
     * tiers, tool universe and `uses:` resolver `/workflow lint` uses, seeded
     * with the run's own context so a `{{key}}` the user passed is not
     * reported. Null when the name does not load here: the engine's own
     * load refusal owns that verdict, and the lint must not invent one.
     *
     * @param array<string, string> $runContext
     */
    private static function preRunLint(string $workflowName, array $runContext, CommandContext $context): ?WorkflowLinter
    {
        try {
            $workflow = self::registryFor($context)->load($workflowName);
        } catch (\Throwable) {
            return null;
        }

        return WorkflowLinter::lint(self::lintView($workflow, $context), $runContext, self::toolUniverse($context), self::includeResolver($context), self::presetNames($workflow, $context), self::modelProbe($context), self::surroundings($context, $runContext));
    }

    /**
     * C5: the preset names a `preset:` may name in this session, for the
     * lint's unknown-preset check — asked only when $workflow names one (the
     * roster reads preset files). The session's `/workflow` engine answers
     * first (its roster, or its manager's); a bare AgentManager next; null
     * leaves the check to the engine's own pre-flight refusal.
     *
     * @return ?list<string>
     */
    private static function presetNames(Workflow $workflow, CommandContext $context): ?array
    {
        if (WorkflowEngine::presetsNamedBy($workflow) === []) {
            return null;
        }

        if ($context->workflowEngine instanceof WorkflowEngine) {
            $names = $context->workflowEngine->presetNames();
            if ($names !== null) {
                return $names;
            }
        }

        if ($context->agentManager === null) {
            return null;
        }

        $names = array_values(array_unique(array_map(static fn ($agent): string => $agent->name, array_values($context->agentManager->all()))));
        sort($names);

        return $names;
    }

    /** $report with the lint-warning block placed under its heading line. */
    private static function withLintWarnings(string $report, string $warnings): string
    {
        if ($warnings === '') {
            return $report;
        }

        $split = strpos($report, "\n\n");

        return $split === false
            ? $report . "\n\n" . rtrim($warnings)
            : substr($report, 0, $split + 2) . $warnings . substr($report, $split + 2);
    }

    /**
     * Split a `/workflow run` argument line into [name, context, problems, wait].
     *
     * Quote-aware: a value may carry spaces by wrapping it in single or double
     * quotes (`msg="two words"`), which the old whitespace split made
     * impossible. Every token that is not a well-formed key=value pair is
     * REPORTED by name instead of dropped — the previous loop ran the plan
     * without any pair it could not parse, silently. '@'-prefixed keys are
     * refused here as well, mirroring WorkflowEngine's own run-entry rule: the
     * engine rejects them, so accepting them at the keyboard is a lie.
     *
     * C6: `key:=<json>` (httpie's spelling) decodes its value as JSON, so a
     * list-reading stage (`from: {context: files}`) can run from here;
     * malformed JSON is reported naming the key. `key=value` stays a string,
     * and `key:=@file.json` reads the JSON from a file inside $root.
     *
     * `--wait`, before or after the name, asks for the run in this turn.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: list<string>, 3: bool}
     */
    public static function parseRunArguments(string $args, ?string $root = null, ?\SugarCraft\Code\Permissions\PermissionGate $gate = null, ?\Closure $fileToRead = null): array
    {
        $tokens = [];
        $current = '';
        $has = false;
        $quote = null;
        $length = strlen($args);

        for ($i = 0; $i < $length; $i++) {
            $char = $args[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                } else {
                    $current .= $char;
                    $has = true;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $has = true;
                continue;
            }
            if ($char === ' ' || $char === "\t") {
                if ($has) {
                    $tokens[] = $current;
                    $current = '';
                    $has = false;
                }
                continue;
            }
            $current .= $char;
            $has = true;
        }

        if ($quote !== null) {
            return ['', [], ['unterminated quote in `' . $current . '`'], false];
        }
        if ($has) {
            $tokens[] = $current;
        }

        $wait = in_array(self::WAIT_FLAG, $tokens, true);
        $tokens = array_values(array_diff($tokens, [self::WAIT_FLAG]));
        $name = $tokens[0] ?? '';
        $context = [];
        $problems = [];

        foreach (array_slice($tokens, 1) as $pair) {
            $split = RunContextValue::split($pair);
            if ($split === null) {
                $problems[] = 'expected key=value, got `' . $pair . '`';
                continue;
            }
            [$key, $raw, $isJson] = $split;
            if ($key === '') {
                $problems[] = 'empty key in `' . $pair . '`';
                continue;
            }
            if ($key[0] === '@') {
                $problems[] = '`' . $key . '` is a reserved run-context key — the engine refuses \'@\'' . "-prefixed names at run entry";
                continue;
            }
            if (!$isJson) {
                $context[$key] = $raw;
                continue;
            }
            // C6: `key:=<json>` carries a typed value — a list for
            // `from: {context: key}`, a number, an object. Quote it so the
            // JSON's own quotes survive: files:='["a.php","b.php"]'.
            try {
                $context[$key] = RunContextValue::decode($key, $raw, $root, $gate, $fileToRead);
            } catch (\InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return [$name, $context, $problems, $wait];
    }

    /**
     * How many stages of a finished run actually RAN.
     *
     * `count($result->stageResults)` is not that number: the whole-workflow
     * pre-flight in WorkflowEngine reports a refusal it caught before
     * dispatch as one synthetic Failed StageResult whose own engine comment
     * says "Nothing ran", so a run that dispatched nothing used to print
     * "Stages completed: 1" (tracker #85 / E8). The synthetic entry and a
     * per-stage declaration refusal that fired before the stage's first agent
     * share the same nothing-ran shape - Failed, no agents, no tokens - so
     * the rule is derived from that shape rather than from the pre-flight's
     * file of origin: a stage counts when it completed or when it ran agents.
     * A dispatch that threw before recording any agent is the same nothing
     * the pre-flight is; the honest line says 0.
     */
    public static function countDispatchedStages(WorkflowResult $result): int
    {
        return count(array_filter(
            $result->stageResults,
            static fn(StageResult $stage): bool => ($stage->isSuccess() && !$stage->tolerated) || $stage->agents !== [],
        ));
    }

    /**
     * Render a finished run as the assistant's reply.
     *
     * Static so the fiber body closes over nothing but its arguments: a fiber
     * outlives the `Chat` that created it (that instance is replaced on the
     * very next `update()`), and capturing a driver would pin a stale model
     * for the length of the run.
     *
     * @param bool $resumable whether the run left a record to go on from; a paused one has
     */
    public static function describeWorkflowResult(string $workflowName, WorkflowResult $result, bool $resumed = false, bool $resumable = false): string
    {
        // The heading is chosen from the status, never assumed. AUDIT WF-2:
        // `/workflow resume` printed "resumed and completed" for every result,
        // so a resumed run that FAILED again, or was paused again, read as a
        // success; and a run paused while live reported "completed".
        $outcome = match (true) {
            $result->status === WorkflowStatus::Paused => Lang::t('host.workflow.outcome.paused'),
            // Ahead of isFailure(), which counts Cancelled as a failure: a run
            // the user stopped did not fail, and must not read as though it had.
            $result->status === WorkflowStatus::Cancelled => Lang::t('host.workflow.outcome.cancelled'),
            $result->isFailure() => Lang::t('host.workflow.outcome.failed'),
            $result->isSuccess() => self::completed($result->optionalFailed()),
            default => $result->status->value,
        };
        $response = Lang::t($resumed ? 'host.workflow.report.resumed' : 'host.workflow.report.heading', [
            'name' => $workflowName,
            'outcome' => $outcome,
        ]) . "\n\n";
        $response .= Lang::t('host.workflow.report.id', ['id' => $result->workflowId]) . "\n";
        $response .= Lang::t('host.workflow.report.status', ['status' => $result->verdict()]) . "\n";
        $response .= Lang::t('host.workflow.report.stages', ['count' => self::countDispatchedStages($result)]) . "\n";
        $response .= Lang::t('host.workflow.report.tokens', ['tokens' => $result->totalTokens]) . "\n";
        $response .= Lang::t('host.workflow.report.cost', ['cost' => $result->totalCost]);
        $response .= "\n" . Lang::t('host.workflow.report.view', ['id' => $result->workflowId]);
        // Since WF-1(b) a stage's agent may be re-run after a failed or
        // timed-out attempt; the pool folds every attempt into ONE result, so
        // without this line a stage that took three tries to pass (and paid
        // for all three) read exactly like one that passed first time.
        foreach ($result->stageResults as $stage) {
            $attempts = max([1, ...array_map(static fn(AgentResult $agent): int => $agent->attempts, $stage->agents)]);
            if ($attempts > 1) {
                $response .= "\n" . Lang::t('host.workflow.report.attempts', ['stage' => $stage->stageName, 'attempts' => $attempts]);
            }
        }
        // The failing stage's message, or the reason never reaches the
        // user at all: a failed run used to print the word "completed" in
        // bold with `Status: failed` under it and nothing else, so a stage
        // refused for declaring a tool this session's mode denies looked
        // like a workflow that had simply not worked. The engine puts the
        // reason on the stage; this is the only place that can show it.
        $failure = $result->firstFailure();
        if ($failure !== null && ($failure->error ?? '') !== '') {
            $response .= "\n\n" . Lang::t('host.workflow.report.failure', ['stage' => $failure->stageName, 'error' => $failure->error]);
        }

        foreach ($result->tolerated() as $stage) {
            $response .= "\n\n" . Lang::t('host.workflow.report.optional', ['stage' => $stage->stageName, 'error' => (string) $stage->error]);
        }
        if ($result->isSuccess() && $result->optionalFailed() > 0) {
            $response .= "\n\n" . Lang::t('host.workflow.report.optional_again', ['id' => $result->workflowId]);
        }
        $closing = array_map(static fn (StageResult $stage): string => $stage->stageName, array_filter($result->stageResults, static fn (StageResult $stage): bool => $stage->closing));
        if ($closing !== []) {
            $response .= "\n\n" . Lang::t('host.workflow.report.closing', ['stages' => implode(', ', $closing)]);
        }

        if ($result->result !== null) {
            $response .= "\n\n" . Lang::t('host.workflow.report.result') . "\n\n" . $result->result->shown(WorkflowAnswer::INLINE);
        }

        // P2-2: the run's announcements — `announce:` lines and the
        // engine's mandatory notices (truncations, minSuccess casualties,
        // budget stops, the agent ceiling) — as transcript lines. Absent when
        // the run made none, so an announcement-free report is unchanged.
        if ($result->announcements !== []) {
            $response .= "\n\nAnnouncements:";
            foreach ($result->announcements as $line) {
                $response .= "\n- " . $line;
            }
        }

        if ($result->status === WorkflowStatus::Cancelled) {
            $response .= "\n\n" . ($result->stopped
                ? Lang::t('host.workflow.report.stopped') . ' ' . Lang::t('host.workflow.report.continue', ['id' => $result->workflowId])
                : Lang::t('host.workflow.report.cancelled'));
        }

        if ($resumable || $result->status === WorkflowStatus::Paused) {
            $response .= "\n\n" . Lang::t('host.workflow.report.continue', ['id' => $result->workflowId]);
        }

        return $response;
    }

    /**
     * Step a workflow fiber from the event loop until it terminates, and
     * resolve with its report — the text of the reply that settles the run
     * (`Chat` lands it as an `AssistantMsg`, or as a
     * {@see \SugarCraft\Code\App\CancelledWorkflowReportMsg} once Esc Esc released
     * the turn; a headless host appends it the same way).
     *
     * ## The invariant this exists to hold
     *
     * BETWEEN two resumes the loop is free. That is the entire point: sugar-core's
     * `Program` repaints from its own periodic timer on this same loop, so a
     * frame lands in every gap, and `Renderer::renderView()` reads
     * `AgentManager::liveOutputs()` at that moment — the sub-agents the
     * suspended fiber has running, in this process, with the partial text
     * `AgentWorkerPool::pumpProgress()` mirrored onto them on its last poll.
     *
     * `start()` therefore happens on the first TICK, never inline: doing it
     * here would run the workflow up to its first suspension point inside
     * `update()`, which is the freeze this change is about, only shorter.
     *
     * ## Failure and cancellation
     *
     * The promise RESOLVES on a throwing fiber rather than rejecting. A
     * rejection dispatches sugar-core's `ExceptionMsg`, which this model does
     * not handle, so a workflow that died would have cleared nothing and left
     * `inFlight` latched on forever with no message to explain it. An error
     * notice through the ordinary AssistantMsg arm both tells the user and
     * releases the turn.
     *
     * The timer is cancelled on every exit, including the throwing one; a live
     * periodic timer holding a terminated fiber would resume it and raise
     * `FiberError` on the next tick.
     *
     * ## Double-Escape stops the run
     *
     * $cancellation is the run's token, held as the turn's
     * `inFlightCancellation`, so the double-Escape arm's `cancel()` reaches
     * the engine. `WorkflowEngine` registered on it
     * ({@see CancellationSource::onCancel()}), so the cancel calls
     * `AgentWorkerPool::cancelAll()` on the stage's live pool THERE AND THEN —
     * the fiber is suspended in that pool's idle poll and could not look at a
     * flag itself — killing the stage's forked agents (asynchronously, with a
     * grace, on the loop), and the stage loop then stops with a Cancelled
     * result instead of starting the next stage. When the last stage is a
     * command or has its agents one after the other, without a `loop:`, and
     * all of them had ended by then, nothing was left to cancel and the run is
     * completed. An engine that ignores the token just finishes.
     *
     * THE PARTIAL REPORT STILL LANDS, marked cancelled
     * ({@see describeWorkflowResult()}): the stages that ran really ran and
     * cost money, and dropping the report would leave no record of them. It
     * arrives as a {@see \SugarCraft\Code\App\CancelledWorkflowReportMsg}, NOT an AssistantMsg,
     * because the cancel already released the turn — by the time the run
     * winds down the user may have started another, and an AssistantMsg would
     * settle that one on this run's behalf. This used to be a known
     * limitation: Esc Esc released the turn and the workflow ran on to the
     * end, forked workers and all.
     *
     * WHAT THAT LIMITATION USED TO IMPLY, and no longer does: because the
     * released turn accepts input again, a user could type a SECOND
     * `/workflow run` while the first was still stepping, and get it. Measured
     * — two runs live at once, exiting in an order unrelated to the order they
     * started, each popping the other's SIGINT/SIGTERM frame off
     * `WorkflowEngine`'s LIFO handler stack, and both collapsing onto one
     * `$resultsByName` slot when they shared a name (so `/workflow pause` on
     * run A's own printed id persisted run B). `WorkflowEngine` now REFUSES a
     * run that would interleave with a live one and says so; see
     * `WorkflowEngine::$liveRunOwners`. Nesting — a stage re-entering `run()`
     * on the same call stack — is unaffected and still works. The refusal
     * still matters after a cancel: the run winds down over the kill's grace,
     * and a `/workflow run` typed in that window is refused rather than
     * interleaved.
     */
    public static function drive(\Fiber $fiber, float $interval = self::STEP_INTERVAL_SECONDS, ?\Closure $onStep = null): PromiseInterface
    {
        $deferred = new Deferred();
        $loop = Loop::get();
        $timer = null;

        $timer = $loop->addPeriodicTimer(
            $interval,
            static function () use ($fiber, $loop, &$timer, $deferred, $onStep): void {
                try {
                    $fiber->isStarted() ? $fiber->resume() : $fiber->start();
                } catch (\Throwable $e) {
                    $loop->cancelTimer($timer);
                    $deferred->resolve(self::errorRow($e->getMessage()));

                    return;
                }

                if (!$fiber->isTerminated()) {
                    if ($onStep !== null) {
                        $onStep();
                    }

                    return;
                }

                $loop->cancelTimer($timer);
                $report = $fiber->getReturn();
                $deferred->resolve($report instanceof Message ? $report : (string) $report);
            },
        );

        return $deferred->promise();
    }

    /**
     * Handle /workflow pause command.
     *
     * A LIVE run is reachable here: its fiber is suspended between agent polls
     * whenever this runs. The turn the run occupies refuses slash commands
     * (`Chat::refuseInFlightCommand()`) except this one and `/workflow status`
     * (`Chat::isWorkflowControlDuringWorkflowTurn()`, audit WF-4), so the user
     * pauses it mid-run by typing it — the turn stays in flight. The engine
     * then stops the run before its next stage, and the run's own report, when
     * {@see drive()} delivers it, says `paused` (AUDIT WF-2).
     *
     * Pause (cooperative here, or via WorkflowEngine's real SIGINT/SIGTERM
     * handling on a genuine interrupt) captures whatever whole stages have
     * actually completed so far. Resume granularity stays per-whole-stage
     * only: if a 'parallel' stage is mid-flight when the pause happens, its
     * individual in-progress agent results are not captured and that stage
     * is re-run from scratch on resume — there is no partial-credit resume
     * for a parallel sub-stage. See WorkflowEngine's class docblock.
     *
     */
    public static function pause(WorkflowEngineInterface $engine, string $inputText, string $args): CommandResult
    {
        $workflowId = trim($args);

        if ($workflowId === '') {
            return self::help($inputText, Lang::t('host.workflow.usage.pause'));
        }

        try {
            // Asked BEFORE pausing, because the two cases mean different things
            // to the user: a finished run is paused at once, while a LIVE one
            // (its fiber suspended between agent polls) finishes the stage in
            // flight and stops before the next — its report lands later, as
            // `paused`, through the run's own fiber.
            try {
                $live = $engine->status($workflowId) === WorkflowStatus::Running;
            } catch (\Throwable) {
                $live = false;
            }

            $engine->pause($workflowId);
            return self::respond($inputText, $live
                ? Lang::t('host.workflow.pause_requested', ['id' => $workflowId])
                : Lang::t('host.workflow.paused', ['id' => $workflowId]));
        } catch (\Throwable $e) {
            return self::respond($inputText, Lang::t('host.workflow.error', ['error' => $e->getMessage()]), true);
        }
    }

    /**
     * `/workflow resume <runId|name>`: in the daemon when that has the run or
     * may take it, else in this process. Which run a name means is settled
     * first ({@see WorkflowEngine::runToResume()}), for both alike.
     */
    private static function goOn(WorkflowEngineInterface $engine, string $inputText, string $named, CommandContext $context): CommandResult
    {
        $runId = $named;
        if ($engine instanceof WorkflowEngine && $named !== '') {
            try {
                $runId = $engine->runToResume($named);
            } catch (\Throwable $e) {
                return self::respond($inputText, Lang::t('host.workflow.error', ['error' => $e->getMessage()]), true);
            }
        }

        self::holdResume($engine, $runId, $context);

        $background = WorkflowDaemonControl::resume($context, $inputText, $runId, self::registryFor($context));

        return $background instanceof CommandResult ? $background : self::resume($engine, $inputText, $context->chat === null ? $named : $runId, $context, $background);
    }

    /**
     * The run of conversation $sessionId that $named, a run ID or a workflow's
     * name, means: of a name its latest run, or for $resume the latest that can
     * go on. Null when this conversation started none.
     */
    private static function ownRun(WorkflowEngineInterface $engine, string $named, string $sessionId, bool $resume): ?string
    {
        if (!$engine instanceof WorkflowEngine) {
            return null;
        }
        $directory = $engine->runRecordDirectory();
        $latest = null;
        foreach (WorkflowRunCatalog::in($directory)->ofSession($sessionId) as $run) {
            if ($run->id === $named) {
                return $run->id;
            }
            if ($run->name !== $named) {
                continue;
            }
            $latest ??= $run->id;
            if (!$resume) {
                break;
            }
            if (ResumableRuns::canResume($directory, $run->id, $run->isPlanRun() ? '' : $run->name)) {
                return $run->id;
            }
        }

        return $latest;
    }

    /** Hold a chat's sender to the call that resuming $runId is, by the name its workflow is saved under. */
    private static function holdResume(WorkflowEngineInterface $engine, string $runId, CommandContext $context): void
    {
        if ($context->chat === null || $runId === '') {
            return;
        }
        $saved = null;
        if ($engine instanceof WorkflowEngine) {
            try {
                $saved = WorkflowRunId::isValid($runId) ? $engine->planToResume($runId)['saved'] : $engine->savedWorkflowToResume($runId);
            } catch (\Throwable) {
                // The resume meets the same trouble and words it.
            }
        }
        $context->chat->hold(new ToolCall('Workflow', ['workflow' => $saved ?? self::nameOfRun($engine, $runId) ?? $runId, 'resumeFrom' => $runId]));
    }

    /**
     * The name of the workflow that run $runId is of, or null when no journal
     * has it. A run is resumed by its ID as well, and that is not its name.
     */
    private static function nameOfRun(WorkflowEngineInterface $engine, string $runId): ?string
    {
        if (!$engine instanceof WorkflowEngine || !WorkflowRunId::isRun($runId)) {
            return null;
        }
        $name = WorkflowRunCatalog::in($engine->runRecordDirectory())->run($runId)->name;

        // As the heading of the reply can say it ({@see WorkflowReply}).
        return preg_match('/^\P{C}{1,200}$/uD', $name) === 1 ? $name : null;
    }

    /** Whether the run that ended with $result can be resumed. */
    private static function canGoOn(WorkflowEngineInterface $engine, WorkflowResult $result): bool
    {
        return $engine instanceof WorkflowEngine && $engine->resumableAs($result->workflowId) !== null;
    }

    /**
     * Drive a resume in this process.
     *
     * Driven exactly like {@see start()}: the resume goes into a `\Fiber`
     * stepped by {@see drive()}, `inFlight` is set, and the report
     * arrives as the reply when it settles. AUDIT WF-2: it used to run
     * synchronously inside `update()`, so a resumed run froze the TUI for its
     * whole length and — since nothing else could run while it did — could
     * never be paused. It also printed "resumed and completed" whatever the
     * result was; the heading now comes from {@see describeWorkflowResult()}.
     *
     * @param ?string $why why a run the daemon could have taken is resumed here
     */
    public static function resume(WorkflowEngineInterface $engine, string $inputText, string $args, ?CommandContext $context = null, ?string $why = null): CommandResult
    {
        $workflowId = trim($args);

        if ($workflowId === '') {
            return self::help($inputText, Lang::t('host.workflow.usage.resume'));
        }

        // Esc Esc stops a resumed run exactly as a fresh one; see start().
        $cancellation = CancellationSource::new();

        // Static for the reason start()'s fiber is: it outlives the Chat that typed it.
        $local = LocalWorkflowRun::on($engine, $context, $cancellation);
        $fiber = new \Fiber(static function () use ($engine, $workflowId, $cancellation, $local) {
            try {
                $result = $local->execute(static fn (): WorkflowResult => $engine->resume($workflowId, $cancellation));

                return self::describeWorkflowResult(self::nameOfRun($engine, $result->workflowId) ?? $workflowId, $result, resumed: true, resumable: self::canGoOn($engine, $result));
            } catch (\Throwable $e) {
                // WorkflowNotRunningException (nothing paused under that id),
                // WorkflowNotFoundException (the definition is gone) and the
                // engine's interleaving refusal all read the same to the user.
                return self::errorRow($e->getMessage());
            }
        });

        // A resumed run is a turn exactly as a fresh one is; see start().
        return self::echoing($inputText, $why)->withEffect(
            CommandEffect::occupyTurn(static fn (): PromiseInterface => self::drive($fiber, onStep: $local->step(...)), $cancellation),
        );
    }

    /**
     * Where a run stands beyond its status word — the stage in flight, its
     * agents, the tokens so far — or '' when the run left no journal. The
     * stage ledger knows settled stages only, so a run eighty minutes into
     * its first stage used to look as if nothing had happened.
     */
    public static function progressLine(WorkflowEngineInterface $engine, string $workflowId): string
    {
        try {
            $progress = $engine instanceof WorkflowEngine ? $engine->runProgress($workflowId) : null;
        } catch (\Throwable) {
            return '';
        }
        $text = $progress === null ? '' : WorkflowChip::progressText($progress);

        return $text === '' ? '' : "\n" . Lang::t('host.workflow.status_progress', ['progress' => $text]);
    }

    /**
     * Handle /workflow status command.
     *
     */
    public static function status(WorkflowEngineInterface $engine, string $inputText, string $args, ?CommandContext $context = null): CommandResult
    {
        $workflowId = trim($args);

        if ($workflowId === '') {
            return self::help($inputText, Lang::t('host.workflow.usage.status'));
        }

        try {
            $status = $engine->status($workflowId);

            $text = Lang::t('host.workflow.status', ['id' => $workflowId, 'status' => $status->value])
                . self::progressLine($engine, $workflowId);
            $resumable = $engine instanceof WorkflowEngine ? $engine->resumableAs($workflowId) : null;
            if ($resumable !== null) {
                $text .= "\n" . ($engine->resumeObstacle($resumable) ?? Lang::t('host.workflow.report.continue', ['id' => $resumable]));
            }

            // C14: a PAUSED run's own ledger file carries the per-stage plan
            // the enum line hides — durations, spend, tokens, attempts. The
            // engine's interface only answers the enum, and live runs keep
            // their stage detail in a private map, so the pause plane is what
            // is reachable from here; when there is no ledger the plain row
            // stands exactly as before. The whole leg is fail-soft: a status
            // line must never break because its garnish could not be read.
            if ($context !== null) {
                try {
                    $ledger = WorkflowLinter::readPauseLedger(self::registryFor($context)->workflowsPath(), $workflowId);
                } catch (\Throwable) {
                    $ledger = null;
                }
                if ($ledger !== null) {
                    $detail = WorkflowLinter::renderStageLedger($ledger);
                    if ($detail !== '') {
                        $text .= "\n\n" . $detail;
                    }
                }
            }

            return self::respond($inputText, $text);
        } catch (\Throwable $e) {
            return self::respond($inputText, Lang::t('host.workflow.error', ['error' => $e->getMessage()]), true);
        }
    }

    /**
     * `/workflow view <runId>`: the steps of a run, whether it goes on, is over
     * or was cut off by a restart. A terminal opens the run's own view instead
     * ({@see \SugarCraft\Code\App\App::openAgentView()}); this is what a host
     * without one answers, and what both answer for a run nobody has a record of.
     */
    private static function view(WorkflowEngineInterface $engine, string $inputText, string $runId): CommandResult
    {
        if ($runId === '') {
            return self::help($inputText, Lang::t('host.workflow.usage.view'));
        }
        $journal = self::journalOf($engine, $runId);
        if ($journal === null) {
            return self::respond($inputText, Lang::t('host.workflow.error', ['error' => Lang::t('host.workflow.no_run', ['id' => WorkflowRunId::printable($runId)])]), true);
        }
        $feed = WorkflowStepFeed::at($journal)->drain();
        $lines = [Lang::t('host.workflow.status', ['id' => $runId, 'status' => self::endOf($feed)]), ''];
        foreach ($feed->steps() as $step) {
            $lines[] = '- ' . self::code(implode(' · ', array_unique(array_filter([HostRuns::label($step->label), $step->name])))) . ': ' . $step->status . ($step->optional ? ' (' . Lang::t('tui.workflow.optional') . ')' : '');
        }

        return self::respond($inputText, implode("\n", $lines));
    }

    /** The journal of run $runId, or null when $engine keeps none for it. */
    public static function journalOf(?WorkflowEngineInterface $engine, string $runId): ?string
    {
        if (!$engine instanceof WorkflowEngine || !WorkflowRunId::isRun($runId)) {
            return null;
        }
        $journal = WorkflowProgressJournal::pathFor($engine->runRecordDirectory(), $runId);

        return is_file($journal) ? $journal : null;
    }

    /** $text as code, whose characters say nothing to the Markdown around it. */
    private static function code(string $text): string
    {
        return '`' . str_replace('`', "'", trim((string) preg_replace('/\s+/u', ' ', $text))) . '`';
    }

    /** The word for a run that completed, which says so when optional stages did not. */
    private static function completed(int $optionalFailed): string
    {
        return match ($optionalFailed) {
            0 => Lang::t('host.workflow.outcome.completed'),
            1 => Lang::t('host.workflow.outcome.completed_but_one'),
            default => Lang::t('host.workflow.outcome.completed_but', ['count' => $optionalFailed]),
        };
    }

    /**
     * How the run of $feed ended, in the words its report has for it.
     *
     * @param bool $counted say how many optional stages failed; false where {@see WorkflowProgress::parts()} stand beside it
     */
    public static function endOf(WorkflowStepFeed $feed, bool $counted = true): string
    {
        return match ($feed->ended()) {
            '' => Lang::t('host.workflow.outcome.none'),
            'completed' => self::completed($counted ? $feed->progress()->optionalFailed : 0),
            'failed' => Lang::t('host.workflow.outcome.failed'),
            'paused' => Lang::t('host.workflow.outcome.paused'),
            'cancelled' => Lang::t('host.workflow.outcome.cancelled'),
            default => $feed->ended(),
        };
    }

    /**
     * The latest runs session $sessionId started, each with the command that
     * opens it, which is also what a click in the terminal goes by, and the one
     * that goes on with it, where there is something to go on with.
     *
     * @return list<string>
     */
    private static function runLines(WorkflowEngineInterface $engine, ?string $sessionId): array
    {
        if ($sessionId === null || !$engine instanceof WorkflowEngine) {
            return [];
        }
        $directory = $engine->runRecordDirectory();
        $runs = WorkflowRunCatalog::in($directory)->ofSession($sessionId);
        $lines = [];
        foreach (\array_slice($runs, 0, self::LISTED_RUNS) as $run) {
            if (self::journalOf($engine, $run->id) === null) {
                continue;
            }
            $lines[] = sprintf(
                '- `/workflow view %s` · %s · %s · %s%s',
                $run->id,
                self::code($run->name),
                self::endOf(WorkflowStepFeed::at($run->journal)->drain()),
                date('Y-m-d H:i', $run->activeAt),
                ResumableRuns::canResume($directory, $run->id, $run->isPlanRun() ? '' : $run->name) ? " · `/workflow resume {$run->id}`" : '',
            );
        }

        return $lines === [] ? [] : ['', Lang::t('host.workflow.runs_heading'), ...$lines];
    }

    /** `/workflow list`: the workflows there are to run, and the runs this session started. */
    public static function list(WorkflowEngineInterface $engine, string $inputText, ?CommandContext $context = null): CommandResult
    {
        $workflows = $engine->listWorkflows();

        if ($workflows === []) {
            // BOTH tiers named, because Bootstrap::workflowEngine() searches
            // both: naming only the home one sends a user who checked a
            // workflow into their repo off to fix the wrong directory. The
            // project tier's `.yaml`-only rule is named for the same reason —
            // otherwise a user who committed `deploy.php` is pointed at the
            // right directory and the wrong extension (see
            // WorkflowRegistry::__construct() for why that tier refuses PHP).
            $response = Lang::t('host.workflow.none');
        } else {
            $lines = [Lang::t('host.workflow.list_heading')];
            foreach ($workflows as $i => $name) {
                $lines[] = ($i + 1) . ". `{$name}`";
            }
            $response = implode("\n", $lines);
        }
        $response .= implode("\n", ['', ...self::runLines($engine, $context?->currentSessionId())]);

        return self::respond($inputText, rtrim($response));
    }

    /**
     * Handle /workflow lint command (C5).
     *
     * Static check of a workflow plan WITHOUT dispatching agents: a plan
     * table plus findings with severity. The cannot-load verdict rides an
     * error-flagged row — the slash surface has no exit codes, and the
     * 0/1/2 mapping is reported as a protocol seam (WorkflowMethods carries
     * no lint row and protocol regen is a serialized surface).
     */
    private static function lintCommand(string $inputText, string $args, CommandContext $context): CommandResult
    {
        $target = trim($args);

        if ($target === '') {
            return self::help($inputText, Lang::t('host.workflow.usage.lint'));
        }

        // A path is one by its extension as typed; what it leads to may have another.
        $file = \in_array(self::extension($target), ['yaml', 'yml'], true) ? $context->fileToRead($target) : null;

        try {
            $workflow = self::lintTarget($target, $file, $context);
        } catch (\Throwable $e) {
            return self::respond($inputText, Lang::t('host.workflow.error', ['error' => 'cannot-load — ' . $e->getMessage()]), true);
        }

        // C11: the include-compose edges resolve against the same two tiers
        // the engine will load through at run time, so `lint` by name or by
        // .yaml path sees the cycle/depth the run would hit, and a name
        // neither tier holds is the error the run would meet at that stage.
        $includeResolver = self::includeResolver($context);

        $report = WorkflowLinter::lint(self::lintView($workflow, $context), [], self::toolUniverse($context), $includeResolver, self::presetNames($workflow, $context), self::modelProbe($context), self::surroundings($context, null));

        // The framing is localised (S-H08); the plan table, findings and
        // verdictLine() content stay machine-side English by design — they
        // are the linter's own stable report text.
        $lines = [Lang::t('host.workflows.lint_header', ['name' => $workflow->name]), '', $report->renderPlanTable()];
        if ($report->hasFindings()) {
            $lines[] = '';
            $lines[] = $report->renderFindings();
        }
        $lines[] = '';
        $lines[] = Lang::t('host.workflows.lint_verdict', ['verdict' => $report->verdictLine()]);

        return self::respond($inputText, implode("\n", $lines), $report->hasErrors());
    }

    private static function extension(string $target): string
    {
        return strtolower(pathinfo($target, PATHINFO_EXTENSION));
    }

    /**
     * Resolve the lint target: a `<file>.yaml`/`.yml` path loads through the
     * same fail-closed YAML parser the registry uses (a path lint cannot
     * consult tiers it was not asked about); anything else is a NAME and
     * loads through the registry tiers, project before user. A `.php` path
     * is refused loudly — requiring it would EXECUTE the file.
     *
     * @param ?string $file the file to open when $target is a path to one
     */
    private static function lintTarget(string $target, ?string $file, CommandContext $context): Workflow
    {
        if (self::extension($target) === 'php') {
            throw new \RuntimeException('a PHP workflow file executes at load; lint it by NAME (the registry tiers load it) instead');
        }

        if ($file !== null) {
            $contents = is_file($file) ? @file_get_contents($file) : false;
            if ($contents === false) {
                throw new \RuntimeException("no workflow file at {$target}");
            }

            return (new WorkflowRegistry())->fromYamlString($contents, $target);
        }

        return self::registryFor($context)->load($target);
    }

    /**
     * The same two tiers WorkflowEngine sees: a read-only mirror of
     * Bootstrap::workflowEngine()'s registry wiring (project tier from the
     * resolved config root, user tier from the trusted config dir). Built
     * per call on purpose — the command must not cache a registry across
     * config edits.
     */
    private static function registryFor(CommandContext $context): WorkflowRegistry
    {
        $configRoot = LaunchContext::configRoot($context->root);
        $userConfigDir = Bootstrap::trustedConfigDirPath();

        return new WorkflowRegistry(
            $userConfigDir . '/workflows',
            $configRoot === null ? null : rtrim($configRoot, '/') . '/.candy-code/workflows',
            projectRoot: $configRoot,
            userHome: dirname($userConfigDir),
        );
    }

    /**
     * C11: the `uses:` edge walker's registry view for
     * {@see WorkflowLinter::lint()} — a name loads, or its load refusal (which
     * names the directories searched) becomes a lint error; any other failure
     * yields null, "no verdict from here".
     */
    private static function includeResolver(CommandContext $context): callable
    {
        $registry = self::registryFor($context);

        return static function (string $name) use ($registry): ?Workflow {
            try {
                return $registry->load($name);
            } catch (WorkflowLoadException|WorkflowNotFoundException $e) {
                throw $e;
            } catch (\Throwable) {
                return null;
            }
        };
    }

    /**
     * The plan as the run will see it — each `preset:` merged under its task
     * by the session's own engine — so the lint judges a preset's tools and
     * model, and the plan table shows what each step runs as. Without an
     * engine the plan is linted as written.
     */
    private static function lintView(Workflow $workflow, CommandContext $context): Workflow
    {
        return $context->workflowEngine instanceof WorkflowEngine ? $context->workflowEngine->lintView($workflow) : $workflow;
    }

    /**
     * How the session answers a model ask, for the lint's model leg; null
     * (leg skipped) on a context without an engine backend.
     *
     * @return ?\Closure(string): ?array{runsOn: string, why: ?string}
     */
    private static function modelProbe(CommandContext $context): ?\Closure
    {
        return $context->backend instanceof EngineBackend ? WorkflowEngine::modelProbeFor($context->backend) : null;
    }

    /** @param ?array<string, mixed> $runContext null when only the file is looked at */
    private static function surroundings(CommandContext $context, ?array $runContext): ?PlanSurroundings
    {
        // The engine a run goes to the daemon from, under the mode in force
        // now; the session's own engine keeps the launch's until it is bound.
        if ($context->runBackend instanceof EngineBackend) {
            return WorkflowTool::backgroundEngine($context->runBackend, $context->root ?? '', self::registryFor($context))->surroundings($runContext);
        }

        return $context->workflowEngine instanceof WorkflowEngine ? $context->workflowEngine->surroundings($runContext) : null;
    }

    /**
     * The declared-vs-known tool leg needs the session's tool universe;
     * EngineBackend::tools() is not on the Backend contract, so a context
     * without one (or with a non-engine double) degrades the leg to skipped
     * rather than guessing a universe.
     *
     * @return ?list<string> null = universe unreachable => skip that leg
     */
    private static function toolUniverse(CommandContext $context): ?array
    {
        $backend = $context->backend;
        if (!$backend instanceof EngineBackend) {
            return null;
        }

        return WorkflowTool::toolNamesOf($backend);
    }
}
