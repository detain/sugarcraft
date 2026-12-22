<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use SugarCraft\Code\Attachments\ContextMentions;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Backend\ObservesReasoning;
use SugarCraft\Code\Commands\CommandLoader;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\UnknownCommand;
use SugarCraft\Code\Events\SpendCapBreached;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Host\SpendLedger;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Permissions\ToolRefusal;
use SugarCraft\Code\Skills\SkillMentions;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Skills\SkillSlashInvocation;
use SugarCraft\Code\Support\Daemonize;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\JsonSchemaArgument;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\BuiltIn\McpCallTool;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Core\Util\Ansi;

/**
 * The `-p "<prompt>"` / `run "<prompt>"` one-shot, non-interactive CLI path.
 *
 * Mirrors Claude Code's `-p`/`--print`, opencode's `run` subcommand, Codex's
 * `exec`, and Gemini CLI's `-p`/`--prompt`: take a single prompt (optionally
 * with piped stdin prepended as context), run it through the existing
 * synchronous backend, print the result, and exit with a Unix-style status
 * code — no TUI, no alt-screen, no render loop.
 *
 * `EngineBackend::complete()` already
 * runs the full bounded agentic loop synchronously and returns a finished
 * `Message` with no `Program`/`Chat` involved — this class is purely the
 * argv/stdin/stdout/exit-code plumbing wrapped around that existing
 * capability. See section 2 ("CLI commands, parameters, help
 * screens & non-interactive mode"), Recommendations 2 ("Add candy-code -p
 * ... one-shot mode built directly on EngineBackend::complete()"), 3
 * ("--output-format text|json on the one-shot path"), and 4 ("Exit codes
 * matching the Unix convention already implied by other bins in the repo").
 *
 * Production reachability: `bin/candy-code` calls `ArgvParser::parse($argv)`
 * first, then `exit(NonInteractive::run($args, null, $args->outputFormat))`
 * whenever `$args->promptRequested` is true (`-p`/`--prompt`/`--prompt=` or
 * the `run "<prompt>"` form appeared at all — including with no value, so the
 * "no prompt given" branch below is the single owner of that error rather
 * than the binary silently opening the TUI), ahead of ever constructing
 * `Bootstrap::chat()`/`Program` — so a real `candy-code -p "..." \
 * --output-format json` invocation reaches this class directly, with
 * `$args->outputFormat` (parsed from `--output-format`/`--output-format=`,
 * defaulting to `ParsedArgs::DEFAULT_OUTPUT_FORMAT`) flowing straight into
 * {@see self::format()}, and no TUI or alt-screen ever entered.
 *
 * Provider selection here is deliberately STRICTER than the TUI's. Both paths
 * agree on WHICH provider a run selected — {@see
 * Bootstrap::selectedProviderName()} is the single definition — but they
 * disagree on what to do when that provider cannot be built:
 * {@see Bootstrap::backend()} warns and degrades to the offline
 * {@see \SugarCraft\Code\Providers\EchoProvider}, which is right for a
 * developer opening an editor, while this class calls
 * {@see Bootstrap::backendFor()} and hard-fails, which is right for a caller
 * whose entire view of the run is stdout plus an exit code (
 * Phase 0 item 10 / §5). The Echo provider is still reachable from here — it
 * is simply never *substituted* for something else.
 */
final class NonInteractive
{
    public const FORMAT_TEXT = 'text';
    public const FORMAT_JSON = 'json';

    /**
     * AUT-3: NDJSON — the typed turn events as protocol-vocabulary lines,
     * then the `json` success document as the FINAL line (or as the only
     * line when the turn never produced events). Parsing: read lines while
     * the exit code lets you; the last line is always a schema-1 document.
     */
    public const FORMAT_STREAM_JSON = 'stream-json';

    /**
     * Top-level version of every `--output-format json` envelope (rv-tui-5).
     *
     * THE GAP THIS CLOSES: the envelope carried `result`, `error` and
     * `refusals` but no way for a machine consumer to tell which contract it is
     * reading, so the first future reshape (a `usage` block, a streamed answer)
     * lands on `jq` pipelines with no signal to branch on. Every document this
     * package puts on stdout — one-shot success, one-shot error, subcommand,
     * and the autoload-guard twin in `bin/candy-code` — now opens with
     * `"schema": 1`; a reader treats a document without the key as schema 0.
     *
     * FIRST KEY on every side, deliberately: `array_keys()` order is pinned
     * pair-wise between NonInteractive's real documents and the hand-rolled
     * guard literal (BinCandyCodeAutoloadGuardTest), and putting the version
     * before the payload means a streaming parser sees it before any bytes it
     * might need to interpret differently.
     */
    public const SCHEMA = 1;

    /** The prompt ran and produced an answer. */
    public const EXIT_OK = 0;

    /**
     * "Ran and failed": the backend was usable and threw anyway — an
     * unreachable host, a rejected key, a rate limit, a model error. Also the
     * code for an answer that arrived but could not be rendered in the
     * requested output format ({@see self::format()}'s `encoding` type).
     *
     * Everything under this code has the same operational meaning: something
     * was attempted, and attempting it again might produce a different result.
     *
     * Since Phase 5 item 8 that is a weaker statement than it
     * used to be FOR ONE OF THE BACKENDS, and both halves of that matter to
     * whoever wires a CI gate on this code.
     *
     * When the run's backend is the engine — which is every provider-selected
     * run and the offline default — the transient shapes
     * ({@see \SugarCraft\Code\Providers\TransientFailure}) have already been
     * attempted `TransientFailure::MAX_ATTEMPTS` times inside the provider call
     * before this code is returned. That is TOTAL attempts, not retries: at the
     * current value, one call and up to two retries. So a 1 from the engine
     * means "every attempt this run was willing to make failed", an outer retry
     * is still worth having for an outage longer than the seconds of backoff
     * that policy spends, and a gate that retries instantly is duplicating work
     * that just happened.
     *
     * When `$CANDY_CODE_BACKEND_CMD` selects {@see \SugarCraft\Code\Backend\CommandBackend}
     * or `$CANDY_CODE_BACKEND_CMD_STREAM` selects
     * {@see \SugarCraft\Code\Backend\StreamingCommandBackend}
     * — or an embedder injects its own {@see \SugarCraft\Code\Backend} — nothing
     * has been retried at all: `grep -rn TransientFailure src/` reaches only
     * `Runtime`, `AgentManager` and the providers, so a delegating backend's
     * failure arrives here on its first attempt. For those runs a 1 still means
     * "one attempt failed", exactly as it did before item 8. And since 1021
     * F-5 that sentence is finally true of the command tier's NONZERO EXITS
     * too: when the shell-out answers with an error-marked message instead of
     * throwing, `run()` maps `$message->error` to this code, where the same
     * answer used to print and exit 0.
     */
    public const EXIT_FAILURE = 1;

    /**
     * "Never ran": the invocation or the configuration is wrong, so nothing
     * was attempted and a retry cannot help. Three shapes reach it —
     *
     *   - the provider this run explicitly selected could not even be
     *     CONSTRUCTED: an unknown name, or a required credential/field missing
     *     ({@see \SugarCraft\Code\Providers\ProviderFactory::validateRequiredKeys()});
     *   - a usage error `bin/candy-code` catches pre-flight: an unrecognised
     *     flag, a `--root` naming no directory (both via {@see
     *     self::failUsage()});
     *   - a one-shot invocation with no prompt VALUE (`candy-code -p`,
     *     `candy-code run`), which is the same class: the invocation is
     *     malformed and nothing ran.
     *
     * That last one exited 1 in the first cut of this class and was moved here
     * deliberately. "No prompt given" is not "ran and failed" by any reading —
     * the backend is never even selected — and a CI gate that retries on 1
     * would have retried it forever. The 1 is preserved for the case it
     * describes (see {@see self::EXIT_FAILURE}); the one-shot path is
     * unreleased (pre-1.0, no tagged version of this binary exists), so the
     * back-compat cost of correcting it now is limited to this repo's own
     * tests, and correcting it later would not be.
     *
     * 2 rather than 1 deliberately, and it is the whole point of
     * Phase 0 item 10: no provider constructor in this codebase
     * performs any I/O (the OpenAI/Anthropic/SGLang factories only build a
     * Guzzle client, Bedrock only an AWS SDK client, Vertex only stores
     * strings), so a throw from construction is *always* a configuration
     * error and *never* a network one. Network failures surface later, from
     * `Backend::complete()`, and keep {@see self::EXIT_FAILURE}. A CI gate
     * can therefore tell "my config is wrong, retrying will not help" from
     * "the model was unreachable, retry might" — a distinction that did not
     * exist while both shapes silently became a canned Echo reply at exit 0.
     *
     * The value matches `bin/candy-code`'s existing usage-error exit (an
     * unrecognised flag, a `--root` naming no directory): same class of
     * problem — the invocation is wrong, nothing was attempted.
     */
    public const EXIT_CONFIG = 2;

    /**
     * Matches Claude Code's documented 10MB piped-stdin cap
     * (code.claude.com/docs/en/headless) so a runaway pipe can't exhaust
     * memory before the prompt is even sent to a backend.
     */
    private const MAX_STDIN_BYTES = 10 * 1024 * 1024;

    /**
     * The unit label for {@see MAX_STDIN_BYTES}: 10 * 1024 * 1024 is 10 MiB,
     * and the help text and the truncation notice both quote this one spelling.
     */
    public const STDIN_CAP_LABEL = '10 MiB';

    /**
     * Why a `-p` run puts no question to anyone (roadmap 5.7-2): what the
     * model reads when it calls `AskUser` or `PlanExit` here.
     */
    public const NO_INTERACTIVE_USER = 'this is a non-interactive `-p` run, which asks nobody anything';

    /**
     * How long a piped stdin gets to produce its FIRST byte before the one-shot
     * treats it as "no piped context" (ISS-080).
     *
     * `sleep 30 | candy-code -p hi` used to sit inside `stream_get_contents()`
     * with no bound above it — the whole process was as dead as the pipe was
     * silent, which is the ordinary shape when a wrapper spawns the binary with
     * `stdio: 'pipe'` and forgets to close fd 0. The grace is the middle ground
     * between that hang and the other failure the issue names (a producer that
     * IS writing, just slowly): a real pipe reports readiness as soon as bytes
     * arrive, so only silence costs anything here, and 2 s is the midpoint of
     * the issue's 1–3 s guidance. Once the first byte lands, the read still runs
     * to EOF — truncating a mid-stream producer would invent a prompt boundary.
     */
    private const STDIN_FIRST_BYTE_GRACE_SECONDS = 2;

    /**
     * The `kind` token a breached spend cap carries on its refusal row
     * (ISS-006), and the `tool` slot it names.
     *
     * Deliberately NOT a fourth {@see \SugarCraft\Code\Permissions\DenialKind}
     * case: the enum's three cases classify WHO refused a TOOL CALL, its
     * prefixes are a published wire vocabulary, and a cap breach refuses no
     * call — it declines to make the next one, which is the distinction the
     * event's own docblock demands renderings keep apart. A machine consumer
     * that has to tell the two apart gets one new token, `budget`, on a row
     * whose shape is otherwise the established three keys; the `turn` tool
     * slot says what the breach stopped — the turn's next provider call, not
     * any named tool — and stays stable whatever the model asked for when the
     * loop broke.
     */
    public const SPEND_CAP_ROW_KIND = 'budget';
    public const SPEND_CAP_ROW_TOOL = 'turn';

    /**
     * Run one prompt to completion and print the result.
     *
     * $backend can be supplied directly — used by tests to avoid depending on
     * `CANDY_CODE_*` environment state, and available to a future headless
     * server mode that already holds a constructed `Backend`. When it is
     * null, one is built here — and that is where this path deliberately
     * stops matching the TUI's leniency, see {@see
     * self::failUnusableProvider()}.
     *
     * @return int Unix exit code: {@see self::EXIT_OK} on success,
     *   {@see self::EXIT_CONFIG} when no prompt was given or an explicitly
     *   selected provider is unusable, {@see self::EXIT_FAILURE} when the
     *   backend threw, a turn hook denied the prompt (ISS-041), or the backend
     *   answered with an error-marked message — a command-tier nonzero exit
     *   (`CANDY_CODE_BACKEND_CMD`/`_STREAM`) now reaches the caller as exit 1
     *   instead of a printed failure at exit 0 (1021 F-5) — extending the existing `candy-mail`/`candy-ssh-launcher`
     *   bins' 0/1 convention (Recommendation 4) with
     *   `bin/candy-code`'s own 2-means-usage-error.
     */
    public static function run(ParsedArgs $args, ?Backend $backend = null, string $outputFormat = self::FORMAT_TEXT): int
    {
        if (($args->prompt === null || \trim($args->prompt) === '') && !$args->batch) {
            return self::failUsage(
                Lang::t('cli.noninteractive.no_prompt'),
                $outputFormat,
            );
        }

        // ISS-006: `$CANDY_CODE_MAX_COST` and the user-tier `maxCostUsd`
        // setting are read and VALIDATED here, before a backend is built or a
        // provider is contacted. Until this line the whole cap mechanism was
        // TUI-only — `Bootstrap::maxCostUsd()` had exactly two callers, and
        // the one install site, `TurnRunner`, is the host turn path `-p`
        // skips — so the documented exit-2 refusal of `CANDY_CODE_MAX_COST=5USD`
        // fired at a TUI launch and quietly meant "no cap" on the unattended
        // CI path that most needs the ceiling. Validation on an injected
        // backend too is deliberate: the value is about the launch, and a
        // caller that supplies its own engine has not opted out of the
        // operator's money.
        try {
            $spendCapUsd = Bootstrap::maxCostUsd();
            // The steps ceiling is judged here too and its value DISCARDED:
            // the resolver reads the same static later at backend build, but
            // an unusable `--max-turns` must refuse with this exit-2 usage
            // shape, not surface from inside backendFor()'s catch as a
            // mislabeled provider failure.
            Bootstrap::maxTurns();
        } catch (PermissionConfigException $e) {
            return self::failUsage($e->getMessage(), $outputFormat);
        }

        // AUT-4: `--json-schema` is DECODED here, at the CLI boundary —
        // ArgvParser deliberately stores the raw token, because deciding
        // "inline object or path to one" is filesystem work a parser must
        // never do. A bad value is a usage error (exit 2) on the same shape
        // as every other usage refusal; whether the SELECTED provider can
        // honour a good one is judged below, where the provider is known.
        try {
            $jsonSchema = self::decodeJsonSchema($args->jsonSchema);
        } catch (\InvalidArgumentException $e) {
            return self::failUsage($e->getMessage(), $outputFormat);
        }

        // C-CTX-4.g: the one-shot rule-append twin, decoded at the SAME
        // boundary for the SAME reason — deciding "inline text or @path to
        // some" is filesystem work the parser must never do, and the size
        // bound is a document rule, not a grammar one. A bad value is a
        // usage error (exit 2) on every other usage refusal's shape; the
        // splice itself rides the engine below, never a silent drop.
        try {
            $appendedPrompt = self::decodeAppendSystemPrompt($args->appendSystemPrompt);
        } catch (\InvalidArgumentException $e) {
            return self::failUsage($e->getMessage(), $outputFormat);
        }

        // D2 (RS-DRIVER b): `--input-format stream-json` turns stdin from a
        // context blob into a line-delimited feed of structured input events
        // — the reading twin of the NDJSON StreamJsonEmitter writes. The feed
        // is judged HERE, before the session funnel, the backend build and
        // any billed call: a mode that cannot work on this launch is the
        // never-ran usage refusal (exit 2) every other flag gate uses, and a
        // driver that forgets to pipe must learn that before it pays for a
        // turn. The default `text` path is untouched — its read still happens
        // exactly where it always did, inside the historyFrom() argument.
        $streamInputRows = [];
        if ($args->inputFormat === 'stream-json') {
            $streamRaw = self::readStdinIfPiped();
            if ($streamRaw === null) {
                return self::failUsage(
                    'candy-code: --input-format stream-json reads NDJSON input events from piped stdin, but this run has no stdin to read',
                    $outputFormat,
                    'Pipe one JSON object per line, e.g. {"type":"user","content":"..."}; drop the flag to get the default, where stdin is prepended as context instead.',
                );
            }

            try {
                [$streamInputRows, $ignoredLines, $firstIgnoredType] = self::parseStreamJsonInput($streamRaw);
            } catch (\InvalidArgumentException $e) {
                return self::failUsage($e->getMessage(), $outputFormat);
            }
            if ($ignoredLines > 0) {
                // LOUD-ONCE per the packet: machine traffic loses turns in
                // silence otherwise. One line names the count and the first
                // offending shape; every other ignored line rides the count.
                \fwrite(\STDERR, 'candy-code: --input-format stream-json ignored ' . $ignoredLines . ' stdin line(s) that were not usable {"type":"user"} input events'
                    . ($firstIgnoredType !== null ? ' (first: ' . $firstIgnoredType . ')' : '') . ".\n");
            }
        }

        // BM-1: under --batch the event feed is not a history seed — each
        // user row becomes its own sequential turn. The argv prompt, when
        // given, runs as the FINAL row, so the launch keeps the familiar
        // "and now answer this" shape. An empty feed is asked-for work that
        // does not exist: refused before a session is opened, the same
        // no-partial-sides law the no-prompt door above enforces.
        $batchRows = [];
        if ($args->batch) {
            $batchRows = $streamInputRows;
            if ($args->prompt !== null && \trim($args->prompt) !== '') {
                $batchRows[] = $args->prompt;
            }
            if ($batchRows === []) {
                return self::failUsage(
                    Lang::t('cli.noninteractive.batch.no_rows'),
                    $outputFormat,
                );
            }
        }

        // Step 3.D-2: only a run that built its own backend owns the session
        // whose end it reports — a caller that supplied one (the tests, a
        // headless host) owns that session's lifecycle, SessionEnd included.
        $ownsSession = $backend === null;

        // AUT-2: a one-shot run now lives in a real session row, opened
        // through the SAME funnel a TUI launch uses - Bootstrap::openSession()
        // honours --continue / --resume as useSessionLaunch() registered them
        // and mints a fresh lazy row for a plain run. The stored transcript
        // seeds this run's history (below, ahead of the user's line) and the
        // answer is saved back to the same row once it is out, so
        // `candy-code -p --resume <id>` continues where that session stopped,
        // `-c` picks up the cwd's latest conversation, and one-shot runs
        // appear in `session list` at all. THE STORE MUST NOT COST THE ANSWER:
        // the funnel is best-effort, and a failure downgrades to the exact
        // pre-AUT-2 behaviour - no history, nothing saved, no `session_id` in
        // the envelope - with one stderr line naming the cause.
        $opened = null;
        $sessionStore = null;
        // C-SES-7.c: `--incognito` keeps nothing, so a one-shot never opens
        // a row at all — $opened and $sessionStore stay null, which is
        // exactly the pre-AUT-2 downgrade shape the persist closure already
        // treats as "nothing to save": the AUT-2 save and the C-SES-1.a
        // usage-ledger append inside it both ride $opened, and the json
        // envelope's session_id key comes away absent. The parser refuses
        // the flag beside --continue/--resume, so no stored transcript is
        // being skipped — there is nothing stored to reopen.
        if ($ownsSession && !$args->incognito) {
            // The funnel reads the mode from useSessionLaunch(), which
            // bin/candy-code registers before dispatch. A run() entered
            // IN-process with session flags in its own $args must honour them
            // too - the flags belong to this call, and silently launching mode
            // 'new' beside a `--resume` is the very defect AUT-2 closes.
            // Re-registering the bin's own values is idempotent.
            Bootstrap::useSessionLaunch($args->continueSession, $args->resumeRequested, $args->resumeSession);
            // C-SES-7.c: clear-as-well-as-set, same contract as the launch
            // mode line above it. Reached only on non-incognito paths (the
            // gate skipped this block otherwise), where it pins the static
            // back to false so an earlier in-process --incognito verdict
            // cannot leak a null row into THIS run's openSession().
            Bootstrap::useIncognito($args->incognito);
            // D1 (RS-DRIVER a): --session-id registers on the same seam,
            // clear-as-set like the two lines above it — passing null (no
            // flag) pins the static back to null so an earlier in-process
            // preset cannot leak into THIS run's openSession(). Unset, every
            // reading below is the byte-identical pre-D1 state. The
            // collision against an already-stored row is judged by the
            // sessionLaunchError() pre-flight immediately after it.
            Bootstrap::useSessionLaunchPresetId($args->sessionId);

            // A --resume target that names nothing is the operator's argv
            // mistake, checked before anything heavy runs - the same verdict
            // bin/candy-code applies to a TUI launch, from the same source.
            $launchError = Bootstrap::sessionLaunchError();
            if ($launchError !== null) {
                return self::failUsage(
                    $launchError,
                    $outputFormat,
                    'Run `candy-code session list` to see stored sessions, or `candy-code --resume` to pick one.',
                );
            }

            try {
                $sessionStore = Bootstrap::sessionStore(prune: false);
                $candidate = Bootstrap::openSession($sessionStore, ...Bootstrap::selectedProviderLabel());
                if ($candidate['picker']) {
                    // Defensive: the parser refuses a bare --resume beside a
                    // prompt, so a picker request reaches here only from an
                    // in-process caller that registered the launch itself.
                    return self::failUsage(
                        Lang::t('cli.argv.resume_picker_with_prompt'),
                        $outputFormat,
                        Lang::t('cli.argv.hint.resume_needs_target'),
                    );
                }
                $opened = $candidate;
            } catch (\Throwable $e) {
                $opened = null;
                $sessionStore = null;
                \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.session_funnel_failed', ['error' => $e->getMessage()]) . "\n");
            }
        }

        if ($backend === null) {
            $providerName = Bootstrap::selectedProviderName();

            if ($providerName === null) {
                // No provider was asked for, so nothing is being substituted
                // for one — see noticeOfflineDefault() for why this stays
                // lenient. The notice is still worth a line of stderr.
                $backend = self::consoleBackend($args->root, null);
                self::noticeOfflineDefault();
            } else {
                try {
                    $backend = self::consoleBackend($args->root, $providerName);
                } catch (PermissionConfigException $e) {
                    // An unusable permission policy is not this provider's
                    // fault and must not be reported as if it were — it
                    // propagates to `bin/candy-code`, which reports it with
                    // its own message. See Bootstrap::permissionGate().
                    throw $e;
                } catch (\Throwable $e) {
                    return self::failUnusableProvider($providerName, $e, $outputFormat);
                }
            }

            // Building a backend scans the skill trees, and this path never
            // went through Bootstrap::chat(), which is where the one-line
            // "some skill files were not loaded" notice was raised — so a
            // `-p` run collected the skips and told nobody. Only meaningful
            // when a backend was actually built here: a caller that supplied
            // one (the tests, a headless server) has scanned nothing.
            Bootstrap::reportSkillSkips();
            // The memory twin of the same silence (audit R10): the backend's
            // prompt reads both memory stores, and a note it skipped as
            // unreadable — or legacy notes it just bound to this project —
            // reached a `-p` user nowhere.
            Bootstrap::reportMemorySkips($args->root);
            // Audit R1 and R12: what the prompt leaves out for budget, and a
            // step or token ceiling the resolvers ignored as nonsense — both
            // shape this run's answer and were reported to nobody.
            Bootstrap::reportPromptBudgetDeferrals($args->root);
            Bootstrap::reportNonsenseLimits();
            // And the other half of the same silence: a project skills
            // directory refused wholesale for resolving out of the checkout.
            Bootstrap::reportProjectTierRefusals();
        }

        $backend = self::withoutInteractiveUser($backend);
        $backend = self::withHeadlessSpendCap($backend, $spendCapUsd);

        // AUT-2 envelope plumbing: the engine carries the session id the same
        // way the TUI's does (fireSessionEnd() below reads it back), and
        // records each step's provider-reported usage as the engine already
        // computes it - a read-only tap, no timing, no request change (E646).
        $sessionUsages = [];
        if ($opened !== null && $backend instanceof \SugarCraft\Code\Backend\EngineBackend) {
            $backend = $backend->withSessionId($opened['id']);
            $backend = $backend->withStepUsageObserver(static function (?\SugarCraft\Code\Usage $usage) use (&$sessionUsages): void {
                $sessionUsages[] = $usage;
            });
        }

        // AUT-4 honesty gate, BEFORE the first billed call and before the
        // turn hooks: a provider that does not consume CompleteRequest's
        // `jsonSchema` would answer UNCONSTRAINED while the caller paid for
        // and parses a structured shape — silence here is the bug (the W1
        // audit's ClaudeCode capability-lie is exactly this defect with the
        // polarity flipped). An injected non-engine backend carries the
        // schema surface nowhere, so it earns the same refusal.
        if ($jsonSchema !== null) {
            if (!$backend instanceof \SugarCraft\Code\Backend\EngineBackend) {
                return self::failJsonSchemaUnsupported(null, $outputFormat);
            }

            if (!$backend->provider()->supportsJsonSchema()) {
                return self::failJsonSchemaUnsupported($backend->provider()->name(), $outputFormat);
            }

            $backend = $backend->withJsonSchema($jsonSchema);
        }

        // C-CTX-4.g honesty gate, beside AUT-4's and for its reason: an
        // injected non-engine backend carries the appended rules nowhere, and
        // answering as though they had shipped would be the same silence the
        // W1 audit names. No provider is judged here: the append is prompt
        // text, not a wire contract, and every provider reads it from the
        // assembly — so unlike --json-schema the refusal is about backend
        // SHAPE only.
        if ($appendedPrompt !== null) {
            if (!$backend instanceof \SugarCraft\Code\Backend\EngineBackend) {
                return self::failUsage(
                    'candy-code: ' . Lang::t('cli.noninteractive.append_system_prompt_no_backend'),
                    $outputFormat,
                );
            }

            $backend = $backend->withAppendedSystemPrompt($appendedPrompt);
        }

        // Audit 15b-15 residual: `@` mentions resolve from the typed prompt
        // against the same root the TUI's Chat uses (`--root`, else the cwd)
        // - and NEVER from piped stdin, which is context of unknown origin: a
        // `cat untrusted.txt | candy-code -p '...'` must not attach whatever
        // file that text happens to name.
        $mentionNotices = [];
        $mentionRoot = $args->root ?? (getcwd() ?: '');
        // The keyword mentions: `@session:` opens the session store only when
        // one is named (read-only - no retention sweep from a -p run), a
        // URL a permission rule denies WebFetch is not fetched, and
        // `@agent:` is answered from the launch's roster below.
        $gate = $backend instanceof \SugarCraft\Code\Backend\EngineBackend ? $backend->permissionGate() : null;
        $skills = $backend instanceof \SugarCraft\Code\Backend\EngineBackend ? $backend->skillRegistry() : null;
        $mistyped = self::mistypedCommand([(string) $args->prompt, ...$streamInputRows], $mentionRoot, $skills);
        if ($mistyped !== null) {
            return self::failUsage($mistyped->notSentNotice(), $outputFormat);
        }
        $history = self::historyFrom(
            // BM-1: the first event row IS the prompt when batching; the
            // argv prompt (if any) waits at the back of the queue.
            $args->batch && $batchRows !== [] ? $batchRows[0] : $args->prompt,
            // D2: in stream mode the feed was already drained and judged
            // above, and its turns ride $streamInputRows — passing the raw
            // document through the context channel too would double-embed
            // the JSON. `text` mode reads stdin exactly where it always did.
            $args->inputFormat === 'stream-json' ? null : self::readStdinIfPiped(),
            $mentionRoot,
            $mentionNotices,
            ContextMentions::new($mentionRoot)
                ->withSessionStore(static fn () => Bootstrap::sessionStore(prune: false))
                ->withUrlPolicy(static fn (string $url): ?string => $gate?->ruleDecision(
                    new \SugarCraft\Code\ToolCall('WebFetch', ['url' => $url]),
                ) === \SugarCraft\Code\Permissions\PermissionDecision::Deny
                    ? 'a permission rule denies WebFetch for it.'
                    : null)
                // C-MCP-2.a: the `@mcp:` leg, worded as the controller arms it
                // for the TUI and serve — the launch's memoised client or the
                // same one-line refusal; a headless run never starts a server
                // the trust decision refused.
                ->withMcpReader(static function (string $server, string $uri) use ($mentionRoot): array {
                    $client = Bootstrap::mcpClient($mentionRoot);
                    if ($client === null) {
                        throw new \RuntimeException('no MCP client is open for this project');
                    }

                    return $client->readResource($server, $uri);
                })
                // GAP-AGT-20: `@agent:<name>` reads the launch's roster.
                ->withAgentRoster(self::launchAgentRoster($mentionRoot)),
            // C-WEB-2.c: the typed prompt also carries the skill routes —
            // a `/skill-name` rewrite and `$name` mentions — resolved
            // against the SAME registry this launch's backend drives the
            // Skill tool with, read off the backend itself (never a second
            // fresh discovery pass). A non-engine injected backend carries
            // none, and the whole leg stays off, byte-identical to before.
            $skills,
        );
        foreach ($mentionNotices as $notice) {
            self::noticeAttachment($notice);
        }

        // The resumed transcript goes AHEAD of this run's prompt, in the same
        // position the TUI's Chat puts it when openSession() hands it history:
        // turn hooks (SessionStart's empty-history gate below) and the prompt
        // itself both see the whole conversation, not just the new line.
        if ($opened !== null && $opened['history'] !== []) {
            $history = [...$opened['history'], ...$history];
        }

        // D2 (RS-DRIVER b): the NDJSON user turns slot between the resumed
        // transcript and this run's typed prompt — the conversation reads in
        // the order the driver fed it, and the typed `-p` prompt stays the
        // final word, the same precedence law historyFrom() applies to stdin
        // context. The rows are plain Message::user: the @/$ mention scan
        // stays on the typed prompt ONLY (C-WEB-2.c — machine-fed text is
        // not a privileged attachment request).
        // BM-1: under --batch the rows run as turns, not a seed — splicing
        // them into history would bill row 2 twice (as seed AND as turn).
        if ($streamInputRows !== [] && !$args->batch) {
            $feed = \array_map(static fn (string $row): Message => Message::user($row), $streamInputRows);
            $history = [...\array_slice($history, 0, -1), ...$feed, ...\array_slice($history, -1)];
        }

        // E173, THEN E219. A refusal this turn raises reached the JSON consumer
        // nowhere at all: the document said `{"result": "<the answer>"}` for a
        // turn in which a tool was stopped and the model answered around it.
        //
        // THIS COMMENT ONCE OPENED "every refusal this turn raises reaches the
        // operator on stderr". Round 47 measured that false — only
        // {@see HeadlessPermissionPrompt} wrote to stderr, and it is reached
        // only for a hook verdict of ASK, while a plain
        // {@see \SugarCraft\Code\Hooks\HookResult::deny()} returns out of
        // {@see \SugarCraft\Code\Runtime::gate()} before `settleAsk()` is
        // called. Round 47 then rewrote it to say the gap was open and belonged
        // on the deny path in `Runtime`. WHAT IS TRUE NOW: the gap is closed
        // and it was NOT closed in `Runtime` — see {@see self::noticeRefusal()}
        // for the measurement that ruled that out. This observer writes the
        // line, so every refusal reaches BOTH channels on BOTH formats: stderr
        // as it happens, and the `refusals` array on `--output-format json`.
        // WHY THE HISTORY STILL EARNS ITS PLACE: the false sentence was the
        // stated reason `--output-format text` carried no refusal list, and
        // that decision is still the right one for a different reason — see
        // {@see self::format()}.
        //
        // The tool-lifecycle observer is the only seam this class has for it —
        // the approver itself is built four frames away inside
        // {@see Bootstrap::backend()} — and it is enough, because a blocked call
        // terminates through {@see \SugarCraft\Code\Runtime::failure()},
        // which emits a {@see ToolFinished} carrying the reason.
        // THE ARM QUALIFIER (E375). Both prompt arms — nobody at the keyboard,
        // and a person who answered `n` — settle through the SAME
        // {@see DenialKind::Refused}, so the `kind` token cannot tell them
        // apart ({@see \SugarCraft\Code\Tests\Cli\RefusalStderrSurfaceTest::testBothArmsDoubleAndTheseAreTheBytesTheyWrite()}
        // pins that they are byte-identical). The no-tty arm therefore records
        // the fact that it ran ({@see self::noteUnattendedAsk()}) and
        // {@see self::refusalFrom()} converts that note into an optional
        // `unattended` key on the row it assembles for exactly that call. The
        // carrier is scoped to THIS invocation: cleared on entry, consumed on
        // assembly, so no earlier run — or an approver driven outside this
        // method — can qualify a row this document carries.
        self::$askWasUnattended = false;

        /** @var list<array{tool: string, kind: string, reason: string, unattended?: bool}> $refusals */
        $refusals = [];
        $observeRefusals = static function (object $event) use (&$refusals): void {
            if ($event instanceof SpendCapBreached) {
                // ISS-006's reporting half: the loop stopped itself on the cap,
                // and an operator whose entire view of the run is stdout plus
                // an exit code must be able to tell "capped" from "answered".
                $row = self::spendCapRow($event);
                $refusals[] = $row;
                self::noticeRefusal($row['tool'], $row['kind'], $row['reason']);

                return;
            }

            $refusal = self::refusalFrom($event);
            if ($refusal !== null) {
                $refusals[] = $refusal;
                self::noticeRefusal($refusal['tool'], $refusal['kind'], $refusal['reason']);
            }
        };

        // ISS-041: `UserPromptSubmit` and `SessionStart` run BEFORE the
        // first billed call, through the one body the TUI and the host
        // dispatch with — {@see \SugarCraft\Code\Host\TurnController::runTurnHooks()}
        // (gate-first, SessionStart only into an empty history, which a
        // one-shot run always is). Until here a configured guard hook fired
        // for every interactive prompt and for `-p` not once, so
        // `candy-code -p "$(evil.sh)"` bypassed exactly the chain its own
        // config said must judge every prompt. A denied prompt is NOT sent:
        // the run exits {@see self::EXIT_FAILURE} with the reason filed as a
        // `hook`-kind refusal row on both channels, and an unanswered ASK
        // fails closed for the same reason the host's
        // {@see \SugarCraft\Code\Host\TurnController::turnHookRefusalReason()}
        // documents — nobody is here to answer it. Permitted notes
        // (SessionStart's first, then the prompt's, in the host's order) are
        // spliced ahead of the user's line exactly as
        // {@see \SugarCraft\Code\Host\TurnController::turnHookNotes()} hands
        // them to the TUI. DIVERGENCE from the TUI, deliberate: the TUI
        // forks an out-of-process chain because a 60 s `proc_open()` froze
        // its event loop; a one-shot run has no loop to freeze and blocks on
        // the backend anyway, so the chain runs here synchronously. And,
        // mirroring the SessionEnd ownership rule further down, only a run
        // that built its own backend owns the session whose start and
        // submission these events describe — an injected backend belongs to
        // its caller, tests included, so the family filters stay hermetic.
        if ($ownsSession || self::$turnHooksForTesting !== null) {
            $blocked = self::fireTurnHooks($args, $backend, $history, $refusals, $outputFormat);
            if ($blocked !== null) {
                return $blocked;
            }
        }

        // AUT-3: under stream-json the same observer seam that already feeds
        // refusal rows into the document additionally feeds the NDJSON
        // emitter. The refusal observer runs FIRST and untouched — stderr
        // discipline is byte-identical across the three formats; the emitter
        // only ADDS stdout lines. The answer's own deltas ride $onToken /
        // $onReasoning, which the text and json formats never passed at all
        // (headless had no live surface to paint); passing them here changes
        // no provider request — they are pure observation (E646).
        $emitter = $outputFormat === self::FORMAT_STREAM_JSON
            ? new StreamJsonEmitter(self::$streamOutForTesting ?? \STDOUT)
            : null;
        $onToken = static function (string $text) use ($emitter): void {
            $emitter?->onToken($text);
        };
        $onReasoning = static function (string $text) use ($emitter): void {
            $emitter?->onReasoning($text);
        };
        // C-SES-4.c (GAP-OBS-02, `-p` half): the one-shot path exports OTLP
        // spans through the SAME static seam `buildChat()` threads into Chat,
        // dialed once here — no second copy of the dark/lit decision, and no
        // `Bootstrap.php` edit. Dark (unset `OTEL_EXPORTER_OTLP_ENDPOINT`)
        // the call is one `getenv()` read and a `NullEventSink` whose
        // `consume()` is a no-op; lit, the seam already carries the bounded
        // shutdown flush (E646: the per-request HTTP timeout bounds it, never
        // a wall-clock kill), and this run's events ride it in batches.
        $eventSink = Bootstrap::observabilitySink();
        $sawToolResult = false;
        $onEvent = static function (object $event) use ($observeRefusals, $eventSink, $emitter, &$sawToolResult): void {
            // C-AGT-7.b: "the turn ran a tool" is read off the SAME observer
            // stream, not re-derived. ToolFinished is the terminating half of
            // EVERY call — executed, unknown-name, or hook-denied all arrive
            // here (its doc-block says so) — and every one of them lands a
            // tool-result row in the history the next request is built from,
            // which is exactly the condition that pushes the settled answer
            // past the schema's reach (Runtime::jsonSchemaFor constrains the
            // FIRST request of a turn only).
            if ($event instanceof ToolFinished) {
                $sawToolResult = true;
            }
            $observeRefusals($event);
            // The sink folds EVERY event the observer sees — the same shapes
            // Chat's three consume points (settle queue, pump head, coalesced
            // run) hand it, so a `-p` run's `chat.turn` spans carry the same
            // step openings and settle closings. Pure observation: consume()
            // never throws and never waits (E646).
            $eventSink->consume($event);
            $emitter?->onEvent($event);
        };

        // BM-1: one failure flag for the whole queue — a row that breaks
        // records here and the run proceeds; the exit status at the tail
        // honours it exactly like an error-marked answer does.
        $batchFailed = false;

        try {
            // ObservesReasoning doctrine (see the interface docblock): a narrow
            // userland complete() silently DROPS a surplus positional argument,
            // so ask the backend whether it observes reasoning before passing
            // the tracker — the capability check TurnRunner performs. The
            // 4-arg consumers (EngineBackend, RemoteBackend) keep their path
            // bit-for-bit; narrow backends received nothing anyway.
            $message = $backend instanceof ObservesReasoning
                ? $backend->complete($history, $emitter === null ? null : $onToken, $onEvent, $emitter === null ? null : $onReasoning)
                : $backend->complete($history, $emitter === null ? null : $onToken, $onEvent);
        } catch (\Throwable $e) {
            // 1021 F-7: same choke as failUsage() — the emitter owns the
            // stderr label, the document carries the raw sentence.
            $raw = self::unlabel($e->getMessage());
            \fwrite(\STDERR, self::ERROR_LABEL . $raw . "\n");
            self::emitErrorDocument($outputFormat, 'backend', $raw, null, $refusals);

            return self::EXIT_FAILURE;
        }

        // C-AGT-7.b: the schema rode only this turn's FIRST request — the
        // engine decides that boundary (Runtime::jsonSchemaFor), and this path
        // only reports it. When the settled answer follows a tool result —
        // either ONE RAN THIS RUN ($sawToolResult, read off the observer
        // above) or the CARRIED history ends on one a resume has to answer
        // (historyCarriesUnansweredToolResult) — the shape
        // the caller asked for was never in force on the answering step. Say
        // so on stderr for all three formats, and let the JSON envelope carry
        // `json_schema_applied: false`: the key reports what happened, and its
        // ABSENCE on a no-tool turn is the ordinary "the schema rode the
        // answer" case — never a hard `true` this renderer cannot itself
        // verify past the provider.
        $schemaUnapplied = $jsonSchema !== null && self::schemaUnappliedFor($sawToolResult, $history);
        if ($schemaUnapplied) {
            \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.json_schema_unapplied') . "\n");
        }

        // AUT-2: persist this run to its session row so the session the
        // end-event names is the session that now holds the transcript. The
        // lazy mint lands inside: runs that died earlier leave no empty row.
        // A failed save cannot retract an answer the caller already holds:
        // one stderr line, exit status unchanged. DIVERGENCE from the TUI,
        // deliberate: the TUI replays a resumed session's stored permission
        // grants into the gate; a headless run asks nobody
        // (HeadlessPermissionPrompt refuses every ASK unattended), so
        // persisted grants have no live surface to be honoured by and nothing
        // is replayed.
        //
        // C-AGT-7.b moved WHEN this runs, per format. Under `json` and
        // `stream-json` the session id is INSIDE the document, so the save now
        // happens BEFORE rendering and the id a caller reads is by construction
        // the row whose save succeeded — the previous ordering announced a
        // stored session the store had just refused to write. `text` keeps the
        // answer-first order untouched: its stdout is the answer and nothing
        // else, so a slower or failing save cannot withhold anything a `text`
        // consumer reads. The closure returns the id iff the whole save —
        // mint, turn, transcript, ledger — came through.
        // BM-1: under --batch the session's first recorded turn is the
        // first ROW, not the argv prompt (which waits as the final row).
        $leadTurnText = $args->batch && $batchRows !== [] ? $batchRows[0] : (string) $args->prompt;
        $persistSession = static function () use ($ownsSession, $opened, $sessionStore, $history, $message, $sessionUsages, $backend, $leadTurnText): ?string {
            if (!$ownsSession || $opened === null || $sessionStore === null) {
                return null;
            }
            try {
                $mint = $opened['mint'] ?? null;
                if ($mint !== null) {
                    $mint();
                }
                $sessionStore->recordTurn($opened['id'], $leadTurnText);
                \SugarCraft\Code\Host\TranscriptStore::new($sessionStore)->save($opened['id'], [...$history, $message]);

                // C-SES-1.a: the run's provider-reported usage joins the durable
                // ledger, crossing the SAME choke the TUI settles through at
                // {@see \SugarCraft\Code\Chat::accountUsage()} and the serve path
                // crosses at {@see \SugarCraft\Code\Host\SessionHost::usageRecordSink()}:
                // SpendLedger::account() with an appendUsageRecord sink. The steps
                // are summed once here rather than appended inside the observer
                // because the observer fires before the lazy mint has opened the
                // row — an append per step would name a session id that does not
                // exist yet. Null summed usage (an echo run, or a provider that
                // reported nothing) is a no-op inside account(), so the ledger
                // never invents a zero-dollar call. A store that fails HERE rides
                // this try exactly like recordTurn/save do: one stderr line, exit
                // status unchanged — the answer is already out.
                \SugarCraft\Code\Host\SpendLedger::new()->account(
                    new \SugarCraft\Code\Util\TokenTracker(),
                    \SugarCraft\Code\Usage::sum($sessionUsages),
                    static function (\SugarCraft\Code\Usage $usage, ?string $model = null) use ($sessionStore, $opened): void {
                        $sessionStore->appendUsageRecord($opened['id'], $usage, $model);
                    },
                    $backend instanceof \SugarCraft\Code\Backend\EngineBackend ? $backend->model() : null,
                );

                return (string) $opened['id'];
            } catch (\Throwable $e) {
                \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.session_save_failed', ['error' => $e->getMessage()]) . "\n");

                return null;
            }
        };

        $persistsFirst = $outputFormat === self::FORMAT_JSON || $outputFormat === self::FORMAT_STREAM_JSON;
        $persistedId = $persistsFirst ? $persistSession() : null;

        // The answer exists but may not be representable in the format the
        // caller asked for. Emitting the typed document instead of an empty
        // stdout keeps the JSON contract intact on this branch too, and 1
        // rather than 2 because something really did run.
        try {
            $rendered = self::format(
                $message,
                // Under stream-json the terminal line IS the json success
                // document (AUT-3): the same shape, the same keys, encoded
                // by the same encoder — a stream-json reader's last line
                // parses exactly like an `--output-format json` run's only
                // line. The format constant stays distinguishable for the
                // paths above; only this rendering maps to the document.
                $emitter !== null ? self::FORMAT_JSON : $outputFormat,
                $refusals,
                // C-AGT-7.b: on the two formats whose document carries the
                // id, the value is now the row whose SAVE SUCCEEDED (null
                // when the store refused it — the key disappears with it).
                // `text` never reads this argument, so its answer-first
                // order stands exactly as AUT-2 shipped it.
                $persistsFirst ? $persistedId : ($opened['id'] ?? null),
                \SugarCraft\Code\Usage::sum($sessionUsages)?->toArray(),
                // D1-fix (plan_comparison audit 2026-10-21): the stop-condition
                // flags the engine folded onto this settled Message ride the
                // render call too — the trailer (text) and the typed keys
                // (json) are decided from the SAME read of the Message.
                self::stopFlags($message),
                $schemaUnapplied,
            );
        } catch (\JsonException $e) {
            \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.answer_not_json', ['error' => $e->getMessage()]) . "\n");
            self::emitErrorDocument($outputFormat, 'encoding', $e->getMessage(), null, $refusals);

            return self::EXIT_FAILURE;
        }

        // The TUI shows this as a UI-only notice after the reply: an image the
        // active model cannot see went out as a text placeholder.
        if ($message->attachmentNotice !== null) {
            self::noticeAttachment($message->attachmentNotice);
        }

        // D1-fix (plan_comparison audit 2026-10-21), the fifth settled-message
        // announcement, in the TUI settle arm's order: an unpriced model must
        // not bill a CI run as free without saying so. One stderr line, the
        // same channels discipline as every notice on this path; the exit
        // status is deliberately unchanged — the answer is complete, the
        // BOOKKEEPING is what carries the caveat.
        self::noticeUnpricedModel($message);

        if ($emitter !== null) {
            $emitter->emitLine($rendered);
        } else {
            echo $rendered . "\n";
        }

        // C-AGT-7.b: under `text` the save still runs AFTER the answer is out
        // — the ordering AUT-2 shipped, byte-unchanged. Under the two JSON
        // formats it already ran before rendering, so this arm is a no-op
        // there (no second write, no double ledger row).
        if (!$persistsFirst) {
            $persistSession();
        }

        // BM-1: the rest of the batch runs here, in order, in this one
        // session — each row a full turn on the backend that answered row 1,
        // each answer persisted and emitted as its own result doc. A row
        // that throws records its error envelope and the queue moves on;
        // the crash-blast the probe warned about is bounded to the row that
        // broke. A row-1 FAILURE skipped this whole block: there the backend
        // itself answers badly and billing more calls at it is not the
        // bargain. No timers anywhere (E646) — each row runs as long as its
        // own provider leg needs.
        if ($args->batch && \count($batchRows) > 1 && !$message->error) {
            $history = [...$history, $message];
            $usageOffset = \count($sessionUsages);
            foreach (\array_slice($batchRows, 1) as $row) {
                self::$askWasUnattended = false;
                $refusals = [];
                $sawToolResult = false;
                $trial = [...$history, Message::user($row)];
                try {
                    // Same capability check as the single-pass arm above.
                    $answer = $backend instanceof ObservesReasoning
                        ? $backend->complete($trial, $emitter === null ? null : $onToken, $onEvent, $emitter === null ? null : $onReasoning)
                        : $backend->complete($trial, $emitter === null ? null : $onToken, $onEvent);
                } catch (\Throwable $e) {
                    // 1021 F-7 law holds per row: emitter owns the label,
                    // the document carries the raw sentence.
                    $raw = self::unlabel($e->getMessage());
                    \fwrite(\STDERR, self::ERROR_LABEL . $raw . "\n");
                    self::emitErrorDocument($outputFormat, 'backend', $raw, null, $refusals);

                    $batchFailed = true;
                    continue;
                }

                $history = [...$trial, $answer];
                $message = $answer;
                $rowUsage = \SugarCraft\Code\Usage::sum(\array_slice($sessionUsages, $usageOffset));
                $usageOffset = \count($sessionUsages);

                // The schema leg is re-derived per row off the same observer
                // slots (by reference in $onEvent), so each document tells
                // the truth about its own turn.
                $rowSchemaUnapplied = $jsonSchema !== null && self::schemaUnappliedFor($sawToolResult, $trial);
                if ($rowSchemaUnapplied) {
                    \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.json_schema_unapplied') . "\n");
                }

                if ($ownsSession && $opened !== null && $sessionStore !== null) {
                    try {
                        $sessionStore->recordTurn($opened['id'], $row);
                        \SugarCraft\Code\Host\TranscriptStore::new($sessionStore)->save($opened['id'], $history);
                        \SugarCraft\Code\Host\SpendLedger::new()->account(
                            new \SugarCraft\Code\Util\TokenTracker(),
                            $rowUsage,
                            static function (\SugarCraft\Code\Usage $usage, ?string $model = null) use ($sessionStore, $opened): void {
                                $sessionStore->appendUsageRecord($opened['id'], $usage, $model);
                            },
                            $backend instanceof \SugarCraft\Code\Backend\EngineBackend ? $backend->model() : null,
                        );
                    } catch (\Throwable $e) {
                        \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.session_save_failed', ['error' => $e->getMessage()]) . "\n");
                    }
                }

                try {
                    $renderedRow = self::format(
                        $answer,
                        $emitter !== null ? self::FORMAT_JSON : $outputFormat,
                        $refusals,
                        $opened['id'] ?? null,
                        $rowUsage?->toArray(),
                        self::stopFlags($answer),
                        $rowSchemaUnapplied,
                    );
                } catch (\JsonException $e) {
                    \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.answer_not_json', ['error' => $e->getMessage()]) . "\n");
                    self::emitErrorDocument($outputFormat, 'encoding', $e->getMessage(), null, $refusals);

                    $batchFailed = true;
                    continue;
                }

                if ($answer->attachmentNotice !== null) {
                    self::noticeAttachment($answer->attachmentNotice);
                }
                self::noticeUnpricedModel($answer);

                if ($emitter !== null) {
                    $emitter->emitLine($renderedRow);
                } else {
                    echo $renderedRow . "\n";
                }
            }
        }

        // Step 3.D-2: the run is over and its answer is out — the one point
        // a successful `-p` session ends, so SessionEnd fires here, once,
        // after stdout carries the whole document.
        // The chain is rebuilt from the launch's own sources (the hook files
        // are read once per launch, so it is the chain the run used); a chain
        // that cannot be built now changes nothing about a run that is done.
        if ($ownsSession) {
            try {
                $hooks = Bootstrap::hooks(null, $args->root);
            } catch (\Throwable) {
                $hooks = null;
            }
            self::fireSessionEnd(
                $hooks,
                $backend instanceof \SugarCraft\Code\Backend\EngineBackend ? ($backend->sessionId() ?? '') : '',
                $args->root ?? (getcwd() ?: ''),
                'other',
            );
        }

        // 1021 F-5: the command-tier backends do not THROW on a nonzero exit —
        // they answer with an error-marked message (CommandBackend::finish(),
        // StreamingCommandBackend::finish()). Until here, run() printed that
        // message as an ordinary answer and exited 0: a silently failing CI
        // pipeline. The answer is still printed, the session still persisted,
        // SessionEnd still fires; only the status code changes, to the one
        // whose contract already promises "ran and failed".
        // BM-1: a row that failed anywhere in the queue gives the whole run
        // the "ran and failed" status — same contract the tail has always
        // kept for the single answer.
        return $message->error || $batchFailed ? self::EXIT_FAILURE : self::EXIT_OK;
    }

    /**
     * $backend with the model's own questions closed (roadmap 5.7-2): every
     * `AskUser` fails closed with a "no interactive user" result, every
     * `PlanExit` is refused, so plan mode is never left in a `-p` run, and —
     * since C-MCP-3.b — every MCP `elicitation/create` a stdio server puts
     * mid-call answers `cancel`: an {@see \SugarCraft\Code\Tools\McpToolBridge}
     * or {@see \SugarCraft\Code\Tools\BuiltIn\McpCallTool} copy installed here
     * ignores any approver bound later, the same sticky law `AskUser` obeys.
     *
     * Applied whatever approver the run carries. At a terminal
     * {@see HeadlessPermissionPrompt} can take a `y`/`n` for a permission
     * question, but an `AskUser` answer is words and a plan approval needs
     * the plan in front of someone, so neither is put to stderr: the model is
     * told nobody can answer and decides for itself, saying what it assumed.
     * A backend that is not an engine has no tools to close.
     */
    public static function withoutInteractiveUser(Backend $backend): Backend
    {
        if (!$backend instanceof \SugarCraft\Code\Backend\EngineBackend) {
            return $backend;
        }

        $closed = false;
        $tools = [];
        foreach ($backend->tools() as $key => $tool) {
            if ($tool instanceof AskUserTool || $tool instanceof PlanExitTool) {
                $tool = $tool->withoutInteractiveUser(self::NO_INTERACTIVE_USER);
                $closed = true;
            } elseif ($tool instanceof \SugarCraft\Code\Tools\McpToolBridge || $tool instanceof McpCallTool) {
                // C-MCP-3.b: the MCP spellings cancel their elicitations —
                // the closure, not a refusal row, is what a `-p` server gets.
                $tool = $tool->withoutInteractiveUser(self::NO_INTERACTIVE_USER);
                $closed = true;
            }
            $tools[$key] = $tool;
        }

        return $closed ? $backend->withTools($tools) : $backend;
    }

    /**
     * $backend with the mid-turn spend cap installed (ISS-006).
     *
     * The same {@see \SugarCraft\Code\Backend\EngineBackend::withSpendCap()}
     * the host `TurnRunner` installs, with `0.0` for the session spend at
     * start: a one-shot run begins its ledger at zero, so the cap is measured
     * against this process's own calls and nothing inherited. Null cap and
     * non-engine backends pass through untouched — a cap can only bind a loop
     * that bills. The breach is reported, never silent: the settled
     * {@see SpendCapBreached} frame lands in the refusal observer installed
     * by {@see self::run()} and reaches both channels like any other refusal
     * row, under the distinct `budget` kind ({@see self::SPEND_CAP_ROW_KIND}).
     * {@see \SugarCraft\Code\Backend\EngineBackend::complete()} is the only
     * `-p` loop that bills at all.
     */
    public static function withHeadlessSpendCap(Backend $backend, ?float $capUsd): Backend
    {
        if ($capUsd === null || !$backend instanceof \SugarCraft\Code\Backend\EngineBackend) {
            return $backend;
        }

        return $backend->withSpendCap($capUsd, 0.0);
    }

    /**
     * Run the `SessionEnd` chain (step 3.D-2) as the process is about to
     * exit: after a `-p` run's answer ({@see run()}), and after the TUI's
     * program loop returns (`bin/candy-code`, with the hosted Chat's own
     * chain). Once per process, never from the TUI's `Cmd::quit()` sites,
     * which are ways OUT of the loop rather than the end of the session.
     *
     * $reason is Claude Code's vocabulary: `prompt_input_exit` when the
     * person left the interactive prompt, `other` otherwise. Observe-only —
     * nothing is left to stop — so a refusal, a timeout or a hook that threw
     * is one line on stderr (by now the terminal is the operator's again),
     * and an unhooked session does nothing at all. Returns that line, or
     * null when nothing was written.
     */
    public static function fireSessionEnd(?HookManager $hooks, string $sessionId, string $root, string $reason): ?string
    {
        $event = HookEvent::SessionEnd;
        if ($hooks === null || !$hooks->hasHooksFor($event, $event->value)) {
            return null;
        }

        $verdict = $hooks->sessionEnd(HookManager::eventContext($event, ['reason' => $reason], $sessionId, $root));
        if ($verdict->permitsExecution()) {
            return null;
        }

        $hook = $verdict->refusingHook();
        $reason = \trim($verdict->message) === '' ? Lang::t('cli.noninteractive.no_reason_given') : \trim($verdict->message);
        $line = 'candy-code: ' . match (true) {
            $hook === null => Lang::t('cli.noninteractive.session_end_refused', ['reason' => $reason]),
            $verdict->stoppedAfter !== null => Lang::t('cli.noninteractive.session_end_hook_stopped', [
                'hook' => HookManager::displayName($hook),
                'seconds' => \rtrim(\rtrim(\number_format($verdict->stoppedAfter, 3, '.', ''), '0'), '.'),
            ]),
            default => Lang::t('cli.noninteractive.session_end_hook_refused', ['hook' => HookManager::displayName($hook), 'reason' => $reason]),
        } . "\n";
        \fwrite(\STDERR, $line);

        return $line;
    }

    /**
     * Run the same {@see fireSessionEnd()} chain without making the operator
     * wait for it (x1102). The TUI calls this from `bin/candy-code` after the
     * terminal is already the operator's again, so the only thing a chain can
     * accomplish by running here is holding the shell hostage: a `SessionEnd`
     * entry asks for {@see ScriptHook::DEFAULT_TIMEOUT_SECONDS} at a time, and
     * a chain of them is bounded by their SUM — a minute of `caliber` on the
     * prompt looked like a hang.
     *
     * The whole chain goes to a detached daemon, because every slow kind of
     * hook is under one roof here (a script, an HTTP call, an LLM prompt) and
     * a per-kind decision would have to know which. The daemon outlives this
     * process and runs to the deadlines the hooks themselves asked for, so
     * the configured behavior is kept, not cancelled: it is the WAITING that
     * goes away. With nothing registered for `SessionEnd` there is no fork at
     * all, so an unhooked exit costs what it always did.
     *
     * Where the handover cannot happen — no log to send the output to, this
     * build cannot daemonize, or the fork itself fails ({@see Daemonize::detach()}
     * throws on a transient resource story) — the chain runs here instead: a
     * hook that fires late beats one that never fires, and an uncaught trace
     * across a terminal the operator is already using is the worst of both.
     */
    public static function fireSessionEndDetached(
        ?HookManager $hooks,
        string $sessionId,
        string $root,
        string $reason,
        ?string $logPath,
    ): void {
        $event = HookEvent::SessionEnd;
        if ($hooks === null || !$hooks->hasHooksFor($event, $event->value)) {
            return;
        }

        if (self::sessionEndHandedToDaemon($hooks, $sessionId, $root, $reason, $logPath)) {
            return;
        }

        self::fireSessionEnd($hooks, $sessionId, $root, $reason);
    }

    /**
     * Try to give the `SessionEnd` chain to a detached daemon, reporting
     * whether it was taken (x1102). False means the caller still owes the
     * chain a run — never "the hooks are dropped".
     */
    private static function sessionEndHandedToDaemon(
        HookManager $hooks,
        string $sessionId,
        string $root,
        string $reason,
        ?string $logPath,
    ): bool {
        if ($logPath === null || Daemonize::unavailableReason() !== null) {
            return false;
        }

        try {
            Daemonize::detach($logPath, static function () use ($hooks, $sessionId, $root, $reason): int {
                self::fireSessionEnd($hooks, $sessionId, $root, $reason);
                // The daemon leaves through exitNow(), a self-SIGKILL that
                // skips the inherited shutdown: a still-buffered write would
                // die in the stream wrapper with it.
                @\fflush(\STDOUT);
                @\fflush(\STDERR);

                return ForkedChild::exitNow(0);
            });
        } catch (\RuntimeException) {
            // A refused fork is transient by nature (process table, memory),
            // so this is not the moment to tell the operator their configured
            // hook will never run — and not the moment to print a fatal
            // either, with the shell already back. Run it here, pay the wait.
            return false;
        }

        return true;
    }

    /**
     * Run `UserPromptSubmit` and `SessionStart` for one `-p` submission
     * (ISS-041) and either splice the permitted notes into $history ahead of
     * the user's line, or refuse to send it.
     *
     * Delegates the whole verdict vocabulary to the single dispatch body —
     * {@see \SugarCraft\Code\Host\TurnController::runTurnHooks()} and its
     * two readers — so `-p`, the TUI and the host share one definition of
     * what a hook answer means; the WHY of gate-first ordering, of ASK
     * failing closed, and of note order lives in those methods' docblocks
     * and is not restated here. A chain that cannot be built lets the run
     * proceed unhooked — the same polarity {@see self::fireSessionEnd()}
     * applies on the way out: failing OPEN is consistent in both directions,
     * and a broken config file is a launch problem, not a prompt problem.
     *
     * @param list<Message> $history       by reference: notes prepend
     * @param list<array{tool: string, kind: string, reason: string}> $refusals by reference: the deny row lands here
     *
     * @return ?int null when the prompt may proceed, otherwise the exit code
     *   this run must take ({@see self::EXIT_FAILURE}) after emitting its
     *   document.
     */
    private static function fireTurnHooks(
        ParsedArgs $args,
        Backend $backend,
        array &$history,
        array &$refusals,
        string $outputFormat,
    ): ?int {
        if (self::$turnHooksForTesting !== null) {
            $hooks = self::$turnHooksForTesting;
        } else {
            try {
                $hooks = Bootstrap::hooks(null, $args->root);
            } catch (\Throwable) {
                return null;
            }
        }

        $turns = \SugarCraft\Code\Host\TurnController::new();
        $promptEvent = HookEvent::UserPromptSubmit;
        $sessionEvent = HookEvent::SessionStart;
        $root = $args->root ?? (getcwd() ?: '');
        $sessionId = $backend instanceof \SugarCraft\Code\Backend\EngineBackend ? ($backend->sessionId() ?? '') : '';
        $promptContext = $turns->turnHookContext($promptEvent->value, (string) $args->prompt, false, $sessionId, $root);
        $sessionContext = $turns->turnHookContext($sessionEvent->value, (string) $args->prompt, true, $sessionId, $root);

        [$promptResult, $sessionResult] = \SugarCraft\Code\Host\TurnController::runTurnHooks(
            $hooks,
            $promptContext,
            $sessionContext,
        );

        $blocked = $turns->turnHookRefusalReason($promptResult);
        if ($blocked !== null) {
            // The same `turn` slot as {@see self::SPEND_CAP_ROW_TOOL}: what
            // the hook stopped is the turn itself, not any named tool.
            $row = ['tool' => 'turn', 'kind' => DenialKind::Hook->token(), 'reason' => $blocked];
            $refusals[] = $row;
            self::noticeRefusal($row['tool'], $row['kind'], $row['reason']);
            self::emitErrorDocument(
                $outputFormat,
                'hook',
                Lang::t('cli.noninteractive.turn_hook_blocked', ['reason' => $blocked]),
                null,
                $refusals,
            );

            return self::EXIT_FAILURE;
        }

        $notes = $turns->turnHookNotes($promptResult, $sessionResult);
        if ($notes !== []) {
            $history = [...$notes, ...$history];
        }

        return null;
    }

    /**
     * Report a usage error — the invocation itself is malformed, so nothing
     * ran — and return {@see self::EXIT_CONFIG}.
     *
     * Public because `bin/candy-code` detects two of these BEFORE this class
     * is reached (an unrecognised flag, a `--root` naming no directory) and
     * used to `exit(2)` straight from the binary with an empty stdout — which
     * broke the "`--output-format json` always puts exactly one JSON object on
     * stdout" contract on two of the three exit-2 causes the README lists.
     * Routing them through here rather than hand-rolling a second document in
     * the binary is what keeps the two from drifting: there is one definition
     * of the failure shape, in {@see self::emitErrorDocument()}.
     *
     * THAT ARGUMENT USED TO BE STATED WITHOUT AN EXCEPTION, and there is one.
     * WHAT IS TRUE NOW: `bin/candy-code`'s autoload guard DOES hand-roll a
     * second document (E84), because it runs before `vendor/autoload.php` has
     * been found and cannot call this method at all. WHY THE RULE STILL EARNS
     * ITS PLACE: that is the only site in the project where this class is
     * unreachable, so it is the only site where the choice is between a
     * duplicate and an empty pipe. Every OTHER pre-flight check in the binary
     * can reach here and therefore must — a second hand-rolled document
     * anywhere the autoloader is available would be drift with no reason
     * behind it.
     *
     * @param string $message One line, and also the JSON document's
     *   `error.message` — WITHOUT the app label. A leading {@see
     *   self::ERROR_LABEL} is accepted and stripped here, so callers that
     *   still bake it (external usage errors, the pre-F-7 spelling) neither
     *   double it on stderr nor leak it into the document: 1021 F-7 made the
     *   emitter the label's only owner.
     * @param string|null $hint An extra stderr-only line (e.g. "Try
     *   `candy-code --help`…"). Deliberately not part of the document: a
     *   machine consumer branches on `error.type`, and the hint is prose
     *   aimed at whoever is reading the terminal.
     */
    public static function failUsage(string $message, string $outputFormat, ?string $hint = null): int
    {
        $raw = self::unlabel($message);
        \fwrite(\STDERR, self::ERROR_LABEL . $raw . "\n" . ($hint === null ? '' : $hint . "\n"));
        self::emitErrorDocument($outputFormat, 'usage', $raw, null);

        return self::EXIT_CONFIG;
    }

    /**
     * 1021 F-7: the single label every stderr emitter of this class prepends.
     * JSON documents carry NO label — the choke points (failUsage,
     * failJsonSchemaUnsupported, failUnusableProvider) apply it to stderr
     * only, so `error.message` holds one sentence regardless of who composed
     * it.
     */
    private const ERROR_LABEL = 'candy-code: ';

    /**
     * Remove a leading {@see self::ERROR_LABEL} if present; leave everything
     * else byte-identical. Tolerates both caller spellings (labeled legacy
     * strings from `bin` and Bootstrap, raw sentences from this file's
     * post-F-7 callers) without double-labeling stderr or shipping the label
     * inside a machine-consumed document.
     */
    private static function unlabel(string $message): string
    {
        return \str_starts_with($message, self::ERROR_LABEL)
            ? \substr($message, \strlen(self::ERROR_LABEL))
            : $message;
    }

    /**
     * Round 2: did the CARRIED history (the rows a resume prepends
     * to this run's $history) end on a tool result the next request has to
     * answer? This is the resume-half of the same position rule the observer
     * above covers live: {@see Runtime::jsonSchemaFor()} withholds the schema
     * once a tool-result row is at or after the last tool-call row, so the
     * FIRST request of a resumed run whose transcript ended after a tool
     * result already goes out unconstrained — while this run itself fires no
     * ToolFinished until the answer, so the observer alone would report the
     * schema as silently applied. The rule is read off the engine's own
     * Message DTO rows (toolCalls/toolResults), scanned for the LAST row
     * carrying each; a toolResults row must exist, and the result sitting on
     * the same row as its calls counts as carried (>=), mirroring that the
     * answer to it is still owed. No tool rows at all keeps the answer false.
     * The engine itself is untouched — this only reports its decision.
     *
     * @param list<Message> $history
     */
    private static function historyCarriesUnansweredToolResult(array $history): bool
    {
        $lastCall = -1;
        $lastResult = -1;
        foreach ($history as $index => $row) {
            if ($row->toolCalls !== []) {
                $lastCall = $index;
            }
            if ($row->toolResults !== []) {
                $lastResult = $index;
            }
        }

        return $lastResult >= 0 && $lastResult >= $lastCall;
    }

    /**
     * Whether one dispatched request answered WITHOUT its JSON schema riding: either
     * the run just watched a tool result land (the observer the $onEvent closure
     * mutates by reference — see historyCarriesUnansweredToolResult for why that is
     * unseeable once a scope re-seeds the flag), or the request history already ends
     * on a consumed tool round-trip the engine refused the schema for. Both arms say
     * the same thing about the answer: the schema did not constrain it. Named so the
     * batch loop and the single-pass arm state the predicate identically.
     */
    private static function schemaUnappliedFor(bool $observedToolResult, array $requestHistory): bool
    {
        return $observedToolResult || self::historyCarriesUnansweredToolResult($requestHistory);
    }

    /**
     * AUT-4: parse `--json-schema`'s raw token at the boundary — inline
     * object if it opens with `{`, otherwise a file to read — and refuse
     * anything that is not a JSON object with a usage error BEFORE a call
     * is billed. G3 (wf-g2g3): the parse now lives in ONE copy at
     * {@see JsonSchemaArgument::decode()}, shared with the workflow stage's
     * `outputSchema:` so the same token means the same schema on both
     * surfaces; see that class for the list-refusal and unreadable-file
     * law.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeJsonSchema(?string $raw): ?array
    {
        return JsonSchemaArgument::decode($raw);
    }

    /**
     * Resolve the RAW `--append-system-prompt` token into the rules
     * text to splice, or null when the flag never appeared. A leading `@` is
     * the file sign. The unreadable-miss check is the law {@see
     * decodeJsonSchema()}'s path arm already spells: file_get_contents()
     * raises a PHP WARNING on a miss (the suite fails on warnings), so
     * is_file()/is_readable() lead and a TOCTOU loss still lands on the same
     * honest refusal via the false arm. The bound is
     * {@see \SugarCraft\Code\Context\InstructionFileLoader::MAX_DOCUMENT_BYTES}
     * — the ceiling one instruction document already carries, because this
     * section IS one (the MAX_IMPORT_BYTES borrowing precedent). Nothing is
     * truncated into the prompt and nothing is silently dropped: an unusable
     * value throws, and run() turns the throw into its usage refusal.
     */
    private static function decodeAppendSystemPrompt(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $text = \trim($raw);
        if (\str_starts_with($text, '@')) {
            $path = \substr($text, 1);
            if (!\is_file($path) || !\is_readable($path)) {
                throw new \InvalidArgumentException(Lang::t('cli.noninteractive.append_system_prompt_unreadable', ['path' => $path]));
            }

            $contents = \file_get_contents($path);
            if ($contents === false) {
                throw new \InvalidArgumentException(Lang::t('cli.noninteractive.append_system_prompt_unreadable', ['path' => $path]));
            }

            $text = \trim($contents);
        }

        if ($text === '') {
            // A whitespace-only inline value and an @file that holds only
            // whitespace both land here: the parser refused an EMPTY token,
            // but emptiness the parser cannot see is refused at this boundary.
            throw new \InvalidArgumentException(Lang::t('cli.argv.append_system_prompt.empty'));
        }

        $bytes = \strlen($text);
        if ($bytes > \SugarCraft\Code\Context\InstructionFileLoader::MAX_DOCUMENT_BYTES) {
            throw new \InvalidArgumentException(Lang::t('cli.noninteractive.append_system_prompt_too_large', [
                'max' => (string) \SugarCraft\Code\Context\InstructionFileLoader::MAX_DOCUMENT_BYTES,
                'bytes' => (string) $bytes,
            ]));
        }

        return $text;
    }

    /**
     * AUT-4 refusal: the operator asked for a JSON-Schema-constrained answer
     * the selected provider provably cannot produce. Refused BEFORE the
     * first billed call, on the `failUsage()` shape — one stderr line, the
     * typed document on stdout when the format prints documents, exit 2.
     *
     * @param string|null $provider The provider's name, or null when the
     *                              injected backend is no engine at all
     *                              (a host wiring its own Backend).
     */
    private static function failJsonSchemaUnsupported(?string $provider, string $outputFormat): int
    {
        $message = Lang::t(
            $provider === null
                ? 'cli.noninteractive.json_schema_no_backend'
                : 'cli.noninteractive.json_schema_unsupported',
            ['name' => $provider ?? ''],
        );
        \fwrite(\STDERR, self::ERROR_LABEL . $message . "\n");
        self::emitErrorDocument($outputFormat, 'json_schema_unsupported', $message, $provider);

        return self::EXIT_CONFIG;
    }

    /**
     * Report an explicitly selected provider that could not be constructed,
     * and refuse to answer (Phase 0 item 10).
     *
     * This is the asymmetry the item exists to create. {@see
     * Bootstrap::backend()} — which the interactive TUI still reaches through
     * {@see Bootstrap::app()} — catches this same throw, warns, and hands back
     * a working offline backend, because refusing to open the editor over a
     * missing API key would be a worse experience than an offline session a
     * developer can still browse files and run `/help` in. A one-shot run has
     * no such consolation: its entire observable output is one string on
     * stdout and one exit code, and a canned Echo sentence at exit 0 is
     * indistinguishable from a real answer to the CI job consuming it.
     *
     * The provider name is named in the message because the whole failure is
     * "you asked for X and X is unusable" — and the remediation line names the
     * SOURCE, because {@see Bootstrap::selectedProviderName()} has two of them
     * and they are fixed in completely different places. Telling an operator
     * to "unset CANDY_CODE_PROVIDER" when the name actually came from a
     * persisted Ctrl+P "Switch model" choice sends them looking for a variable
     * nothing ever set; the config file is named instead, since that is the
     * file they have to edit. The branch mirrors
     * {@see Bootstrap::selectedProviderName()}'s own precedence: a non-empty
     * `$CANDY_CODE_PROVIDER` wins, so if it is set it IS the source.
     *
     * Note this also refuses the `$CANDY_CODE_BACKEND_CMD` /
     * `$CANDY_CODE_BACKEND_CMD_STREAM` tiers that {@see
     * Bootstrap::backend()} would drop to next when BOTH are set. Substituting
     * a shell-out for a requested provider is a smaller lie than substituting
     * Echo, but it is the same lie: the caller reads one string and cannot see
     * which backend produced it. Clearing the selection selects the command
     * backend deliberately, which is what the message says.
     */
    private static function failUnusableProvider(string $providerName, \Throwable $e, string $outputFormat): int
    {
        $fromEnv = \getenv('CANDY_CODE_PROVIDER');
        $remedy = ($fromEnv !== false && $fromEnv !== '')
            ? Lang::t('cli.noninteractive.provider_remedy_env')
            : Lang::t('cli.noninteractive.provider_remedy_config', ['path' => Bootstrap::userConfigPath()]);

        // 1021 F-7: the document carries the TYPED provider_unusable sentence
        // — the same text the operator sees — instead of the bare exception,
        // which was the inverse of every other error surface (the exception
        // message names the provider, but only the sentence says the run
        // REFUSED because of it). Label stays on stderr alone.
        $sentence = Lang::t('cli.noninteractive.provider_unusable', [
            'provider' => $providerName,
            'error' => $e->getMessage(),
        ]);

        \fwrite(
            \STDERR,
            self::ERROR_LABEL . $sentence . "\n"
            . self::ERROR_LABEL . Lang::t('cli.noninteractive.provider_refusing', ['remedy' => $remedy]) . "\n",
        );

        self::emitErrorDocument($outputFormat, 'provider_configuration', $sentence, $providerName);

        return self::EXIT_CONFIG;
    }

    /**
     * Say on stderr that this run has no provider at all and the reply below
     * came from the offline {@see \SugarCraft\Code\Providers\EchoProvider}.
     *
     * Not an error, and deliberately not fatal: with nothing configured
     * nothing was substituted for anything, `candy-code -p "hi"` with zero
     * config is the documented zero-network smoke test, and turning "no
     * config" into a crash would make the offline provider unreachable from
     * the one-shot path entirely rather than merely un-substitutable. But the
     * CI caller who simply forgot to export `$CANDY_CODE_PROVIDER` hits the
     * same "plausible canned sentence" trap as the misconfigured one, so the
     * run says so out loud on the stream that is not the result.
     *
     * Silent when either shell-out tier is what got selected
     * (`$CANDY_CODE_BACKEND_CMD` or `$CANDY_CODE_BACKEND_CMD_STREAM`): that IS
     * an explicit backend choice, and it really did run. The condition asks
     * {@see Bootstrap::selectedProviderLabel()} rather than reading env vars
     * here, so a tier added to {@see Bootstrap::backend()} cannot leave this
     * notice claiming nothing was configured on a run that configured
     * something — which is what a second copy of the list would have done.
     *
     * DECISION STAMP (E78c, round 62): the raw `fwrite(STDERR, …)` is the
     * INTENTIONAL route, not an unmigrated one. The launch-notice seam cannot
     * reach this path by design — `Bootstrap::launchNotices()` is read only by
     * `Bootstrap::chat()`/`app()`, which are TUI entries; a one-shot run has no
     * alt-screen, no transcript for a row to survive into, and no later paint
     * that could swallow the line, so stderr IS the user-facing channel and it is
     * still the stream that is not the result under `--output-format json`.
     * Plumbing the notice into the model's prompt for symmetry with the TUI was
     * considered and declined: nothing is dropped where the user sees neither,
     * and the process exits after the answer. Recorded on the NO-FIX ledger.
     */
    private static function noticeOfflineDefault(): void
    {
        if (Bootstrap::selectedProviderLabel()[0] !== 'echo') {
            return;
        }

        \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.offline_default') . "\n");
    }

    /**
     * Write the machine-readable failure document, for `--output-format json`
     * only.
     *
     * Every failure branch above already writes a human line to stderr, which
     * is the whole story for `--output-format text`. It is NOT the whole story
     * for JSON: a caller running `candy-code -p ... --output-format json | jq
     * -r .result` reads stdout and nothing else, and on every failure path
     * stdout used to be completely empty — so `jq` failed on an unexpected EOF
     * and the caller learned nothing beyond "something went wrong somewhere in
     * the pipeline". Emitting a document keeps the contract "if you asked for
     * JSON, stdout is always one JSON object" true on both outcomes.
     *
     * `result` is present and null rather than omitted so a consumer reading
     * only `.result` keeps working; `error.type` is the field to branch on.
     *
     * `error.type` is NOT the exit code by another name — the earlier claim
     * that it "mirrors" it was wrong, because `usage` reaches this method from
     * two different places. Each type does determine exactly one exit code,
     * but the mapping is many-to-one:
     *
     *   `usage`                 -> {@see self::EXIT_CONFIG} (2), from the
     *                              no-prompt branch here and from
     *                              `bin/candy-code`'s pre-flight checks via
     *                              {@see self::failUsage()}
     *   `provider_configuration`-> {@see self::EXIT_CONFIG} (2)
     *   `backend`               -> {@see self::EXIT_FAILURE} (1)
     *   `encoding`              -> {@see self::EXIT_FAILURE} (1)
     *   `hook`                  -> {@see self::EXIT_FAILURE} (1) — a turn
     *                              hook denied (or unansuably asked about)
     *                              the prompt, so it was never sent (ISS-041)
     *
     * A consumer that kept the exit code and wants to know WHICH kind of 2 it
     * got is exactly who `type` is for.
     *
     * ## `refusals`, and why it is OPTIONAL ON THIS DOCUMENT (E173)
     *
     * Every other key in THIS document is unconditional. `refusals` is
     * emitted here only when the run actually blocked a tool call, and that
     * asymmetry is a decision with two measurements behind it rather than a
     * shortcut. The SUCCESS document no longer shares the asymmetry: since
     * the ruling recorded further down this section, `format()` carries the
     * key on every run. This method's conditionality stands on the FIRST
     * measurement, and that measurement reaches this method alone.
     *
     * FIRST — AND THIS REASON REACHES THIS METHOD'S DOCUMENT ONLY, which the
     * paragraph did not say when it landed and which is the whole of what
     * makes it a measurement rather than an appeal. THE ERROR DOCUMENT WITH NO
     * REFUSALS HAS TO STAY BYTE-IDENTICAL TO THE ONE THIS PACKAGE ALREADY
     * SHIPS, because a second party is compared against it key-for-key.
     * {@see \SugarCraft\Code\Tests\Integration\BinCandyCodeAutoloadGuardTest::testTheGuardsDocumentHasTheSameShapeAsNonInteractives()}
     * asserts `array_keys()` equality between this method's document and the
     * one `bin/candy-code`'s autoload guard hand-rolls — and that guard runs
     * BEFORE `vendor/autoload.php` has been found, in a process where no tool
     * could ever have run, so it can never grow the key. An unconditional
     * `refusals` would therefore have to be added to a hand-rolled literal in
     * the binary purely to satisfy a comparison, which is the drift that
     * comparison exists to prevent.
     *
     * WHAT THAT TEST DOES NOT CONSTRAIN, stated because {@see self::format()}
     * used to redirect a reader here for the SUCCESS document's shape too, and
     * this paragraph does not answer for it: that test drives
     * {@see self::failUsage()}, so it compares this method's ERROR document and
     * never `format()`'s. MEASURED on PHP 8.3.6 at round 47 by making the key
     * unconditional in each place separately, full-suite scope both times —
     * unconditional here reds that test, and unconditional in `format()` reds
     * exactly one test, {@see \SugarCraft\Code\Tests\Cli\NonInteractiveRefusalDocumentTest::testATurnThatRefusesNothingEmitsTheStableKeySet()}
     * (the same test, under the name it has held since the reversal below),
     * with the autoload guard staying green. The success document's shape was
     * held by that one test and by nothing external. It was held for the SAME
     * reason — a consumer of `{"result": …}` should not have to learn a new
     * key to keep working — but that was this package's own promise, not a
     * constraint imposed from outside it, and conflating the two is how a
     * justification stops being checkable.
     *
     * THE SELF-IMPOSED HALF WAS REVERSED ON 2026-11-06 (owner ruling, lane
     * wf-s5, phlix-eval S5): a machine consumer branches on data, not on
     * presence, so the STABLE shape won — `format()` now writes the key on
     * every success document, `[]` when the turn refused nothing. The test
     * named above pins the new promise: the zero-refusal success document
     * carries exactly `schema`, `result`, `refusals`, the last an empty
     * array. What the ruling did NOT touch is THIS method's conditionality:
     * the external FIRST measurement reaches the error document and it
     * alone, so a run that threw without refusing still emits the
     * byte-identical guard-legacy shape.
     *
     * SECOND, IT RIDES ON THE ERROR DOCUMENT AS WELL AS THE ANSWER, because a
     * turn can refuse a tool call and then throw. Attaching it only to
     * {@see self::format()}'s success document would lose the refusals of
     * exactly the runs whose consumer has least other information — which is
     * the shape of the gap E173 recorded in the first place.
     *
     * WHAT IT IS NOT: it is not a list of tool calls that FAILED. A tool that
     * ran and returned an error is a result, and it is the model's business —
     * it saw the error and answered around it. A refusal is a call the run
     * stopped, which the model also saw, and which the OPERATOR could not
     * see at all from stdout. {@see self::refusalFrom()} draws that line, and
     * draws it with the roster the TUI renderer already uses.
     *
     * FIVE MORE TYPES EXIST THAT THIS METHOD NEVER EMITS, and this table used
     * to name one of them and call it the only one.
     *
     *   WHAT IT SAID. That `installation` was "the one type this method never
     *   emits". WHAT IS TRUE NOW. It is one of five. WHY THE ENTRY STILL EARNS
     *   ITS PLACE. `installation` is the only one that is a DUPLICATE of this
     *   shape rather than another caller of it, which is why it is the one with
     *   a justification below; the other four are ordinary callers that happen
     *   not to route through this method. The count was the wrong thing to
     *   lean on, not the distinction.
     *
     *   `installation`          -> {@see self::EXIT_CONFIG} (2), hand-rolled by
     *                              `bin/candy-code`'s autoload guard — see below
     *   `not-found`             -> {@see self::EXIT_FAILURE} (1), from
     *                              `candy-code session delete <id>` on an id the
     *                              store does not hold
     *   `mcp-config`            -> {@see self::EXIT_FAILURE} (1), from
     *                              `candy-code mcp list` on a trusted
     *                              `.mcp.json` that could not be read or decoded
     *   `import-refused`        -> {@see self::EXIT_FAILURE} (1), from
     *                              `candy-code session import` when the
     *                              {@see \SugarCraft\Code\Session\SessionImporter}
     *                              refuses the transcript (unreadable bytes, an
     *                              unparsable shape, a source shrinking under
     *                              its own ledger)
     *   `lsp-install`           -> {@see self::EXIT_FAILURE} (1), from
     *                              `candy-code lsp install` when the probe
     *                              produces no server
     *
     * The last four are {@see Subcommands}', built through its own
     * `emitDocument()` over {@see self::encodeDocument()} — the same shape and
     * the same flags, a different caller. They are listed here because this
     * doc-block is the closest thing the source has to an index of the contract,
     * and an index that lists six of eleven sends a reader looking in the wrong
     * file. {@see \SugarCraft\Code\Tests\Config\ReadmeJsonErrorContractDriftTest}
     * derives the full set from `src/` and `bin/` and reds if this list or
     * README.md falls behind it again.
     *
     * `installation` IS EMITTED BY `bin/candy-code`'s AUTOLOAD GUARD, hand-rolled
     * there rather than routed here, and the duplication is deliberate: that
     * branch fires when `vendor/autoload.php` was not found, so THIS CLASS
     * CANNOT BE LOADED at that point in the boot. `json_encode()` is core and
     * needs no autoloader, which is why the guard can still honour the contract
     * (E84) — the shape's OWNER is unreachable there, the shape is not. The two
     * are kept from drifting by
     * {@see \SugarCraft\Code\Tests\Integration\BinCandyCodeAutoloadGuardTest},
     * which asserts them key-for-key against each other; change the keys here
     * and that test reds until the guard is changed to match.
     *
     * THE KEY COMPARISON CANNOT SEE AN ENCODE FLAG, and this doc-block used to
     * claim it could ("change the keys OR THE FLAGS here"). It cannot: that test
     * `json_decode()`s both documents, so the flags are gone by the time it
     * looks, and the guard's only payload is an ASCII literal with no slash and
     * no non-ASCII byte, so its flag set has no observable effect on any output
     * in the suite. Round 43's review dropped
     * `JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE` from the guard, and
     * separately from {@see self::encodeDocument()}, and the suite stayed green
     * both times. The flags are pinned by SOURCE instead — that test compares
     * the two `json_encode()` flag expressions token-for-token, with
     * `JSON_THROW_ON_ERROR` expected on this side only (the guard has no
     * exception handler and tests the `string|false` return directly).
     */
    private static function emitErrorDocument(
        string $outputFormat,
        string $type,
        string $message,
        ?string $provider,
        array $refusals = [],
    ): void {
        // AUT-3: stream-json prints the same one-line typed document — as
        // its terminal line when events preceded it, as its only line when
        // the run died before any. One document either way, so the reader's
        // "last line is the schema-1 result" rule holds on every exit path.
        if ($outputFormat !== self::FORMAT_JSON && $outputFormat !== self::FORMAT_STREAM_JSON) {
            return;
        }

        $error = ['type' => $type, 'message' => $message];
        if ($provider !== null) {
            $error['provider'] = $provider;
        }

        $document = ['schema' => self::SCHEMA, 'result' => null, 'error' => $error];
        if ($refusals !== []) {
            $document['refusals'] = $refusals;
        }

        try {
            $json = self::encodeDocument($document);
        } catch (\JsonException) {
            // Unreachable with the flags below, and handled anyway because an
            // empty stdout is the one outcome this whole method exists to
            // prevent. $type is always one of this class's own ASCII literals,
            // so the replacement document is encodable by construction; the
            // provider-supplied message and the refusal list — the two fields
            // that can carry bytes we do not control — are dropped. Losing the
            // refusals here rather than in the ordinary document is the right
            // trade in the one branch where the alternative is an empty pipe,
            // and the JSON consumer is told the message could not be encoded
            // rather than handed an empty pipe.
            //
            // THIS COMMENT SAID "and stderr still carried every one of them",
            // round 47 measured that false, and the correction it was replaced
            // with — "so the refusals dropped here are dropped from every
            // channel" — is now false in its turn. WHAT IS TRUE NOW: E219 put
            // the line back, from {@see self::noticeRefusal()}, and it is
            // written as each refusal ARRIVES rather than when the document is
            // built — so a refusal dropped from this replacement document has
            // already reached the operator on stderr. WHY THE PARAGRAPH STILL
            // EARNS ITS PLACE: the loss is real for the MACHINE consumer, which
            // reads stdout and never sees stderr, and that is the reader this
            // branch is apologising to. It fires only when the message itself
            // is unencodable, and an empty stdout at exit 1 is worse.
            $json = \sprintf(
                '{"schema":%d,"result":null,"error":{"type":"%s","message":"error message could not be encoded as JSON"}}',
                self::SCHEMA,
                $type,
            );
        }

        echo $json . "\n";
    }

    /**
     * Encode one contract document.
     *
     * WHY the flags, and why this is not an inline `json_encode()` any more:
     * `json_encode()` returns `false` — not a partial string — on a single
     * invalid UTF-8 byte, and `(string) false` is `''`, so the JSON contract
     * broke in precisely the case it exists to cover. A provider exception
     * quoting a response body (Guzzle embeds body excerpts, and a 500 from a
     * proxy is routinely not UTF-8) put a bare newline on stdout at exit 1 and
     * `jq` died on a syntax error — the empty pipe, from the code written to
     * prevent it. `JSON_INVALID_UTF8_SUBSTITUTE` replaces those bytes with
     * U+FFFD so a document is always produced, and `JSON_THROW_ON_ERROR` makes
     * any other failure loud at the call site rather than silently empty.
     *
     * PUBLIC because {@see Subcommands} emits contract documents of its own
     * (`candy-code models --output-format json`, `doctor`, `session list`) and
     * has to produce the SAME shape with the SAME flags. A second
     * `json_encode()` over there would be a second definition of the document —
     * exactly the drift {@see failUsage()} routes through
     * {@see emitErrorDocument()} to avoid — and it would re-open the
     * invalid-UTF-8 hole described above for every session name and MCP command
     * string, which are bytes this package does not control.
     *
     * THE INVISIBILITY POST-PASS. `JSON_UNESCAPED_UNICODE` is
     * what keeps CJK and emoji grep-able on the consumer side; it is also what
     * lets DEL (U+007F), the whole C1 range (U+0080-U+009F — `json_encode()`
     * escapes C0 only) and every Unicode Cf format character — the bidi
     * overrides U+202A-U+202E and U+2066-U+2069, the zero-widths
     * U+200B-U+200F, soft hyphen U+00AD, Arabic letter mark U+061C, the BOM
     * U+FEFF, the astral tag characters — reach a consumer's terminal raw,
     * carried by provider answers, file paths and session names: bytes this
     * package does not control. After encoding they are rewritten as
     * `\uXXXX` (astral code points as their surrogate pair). The sweep is safe
     * over the whole encoded string because `json_encode()` emits those code
     * points only inside strings, never as structure, and
     * `JSON_INVALID_UTF8_SUBSTITUTE` has already made every byte valid UTF-8;
     * decoding the swept document is identical to decoding the unswept one.
     * The TUI half of this line has been drawn since ISS-100 by
     * `Message::escapeInvisible()`; this is the machine-readable half.
     *
     * @param array<string, mixed> $document
     *
     * @throws \JsonException
     */
    public static function encodeDocument(array $document): string
    {
        $json = \json_encode(
            $document,
            \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR,
        );

        // json_encode() is declared `string|false`; JSON_THROW_ON_ERROR turns
        // every false into an exception, so this is unreachable — asserted
        // rather than silently cast, because the silent cast IS the bug above.
        $encoded = $json === false
            ? throw new \JsonException('json_encode() returned false without raising')
            : $json;

        // The invisibility post-pass the doc-block above describes.
        // A `/u` code-point class rather than a byte list, so every match is
        // exactly one whole character; the escape it writes is the shape
        // json_encode() itself uses for those code points when
        // JSON_UNESCAPED_UNICODE is NOT passed, which is why decoding stays
        // byte-identical on the other side.
        return (string) \preg_replace_callback(
            '/[\x{007F}-\x{009F}\p{Cf}]/u',
            static function (array $match): string {
                $code = (int) \mb_ord($match[0], 'UTF-8');

                if ($code <= 0xFFFF) {
                    return \sprintf('\\u%04x', $code);
                }

                // Astral Cf (the Unicode tag characters): JSON has no astral
                // escape, so the surrogate pair spells it the way
                // json_encode() would have.
                $code -= 0x10000;

                return \sprintf('\\u%04x\\u%04x', 0xD800 + ($code >> 10), 0xDC00 + ($code & 0x3FF));
            },
            $encoded,
        );
    }

    /**
     * Build the one-shot conversation history: piped stdin context (if
     * any) followed by the CLI prompt, collapsed into a single user turn —
     * mirrors Claude Code's `cat file | claude -p '...'` contract, where
     * stdin is context prepended to the prompt rather than a separate
     * message.
     *
     * @param string|null $mentionRoot Where the prompt's `@` mentions
     *   resolve; null resolves none.
     * @param list<string>|null $mentionNotices Set to the mention notices
     *   ({@see FileMentions::resolve()}, {@see ContextMentions::resolve()})
     *   for the caller to show.
     * @param ContextMentions|null $contextMentions The keyword resolver
     *   (`@diff`, `@session:<id>`, `@https://…`, roadmap 5.8); null builds a
     *   bare one over $mentionRoot, which has no session store and applies no
     *   permission rule to a URL.
     * @param SkillRegistry|null $skillRegistry The registry the launch's
     *   backend was built with (C-WEB-2.c). With one, a typed
     *   `/skill-name args` prompt is rewritten to the `$skill-name args`
     *   mention spelling — the TUI's {@see
     *   \SugarCraft\Code\Skills\SkillSlashInvocation} rule — and every `$name`
     *   mention in the typed prompt attaches that skill for this turn only,
     *   exactly as {@see \SugarCraft\Code\Host\TurnController::userTurnMessage()}
     *   does for an interactive turn. Null keeps the pre-C-WEB-2.c behaviour
     *   byte-identical: no rewrite, no `$` scan.
     * @return list<Message>
     */
    public static function historyFrom(
        string $prompt,
        ?string $stdinContext,
        ?string $mentionRoot = null,
        ?array &$mentionNotices = null,
        ?ContextMentions $contextMentions = null,
        ?SkillRegistry $skillRegistry = null,
    ): array {
        // C-WEB-2.c: only the TYPED prompt is rewritten and scanned — never
        // $stdinContext, which can be anything a pipeline produced. With no
        // registry the draft is the prompt unchanged, so a legacy caller's
        // byte-shape and the `@`-leg below both ride exactly as before.
        $text = SkillSlashInvocation::draft($prompt, $skillRegistry) ?? $prompt;
        $content = ($stdinContext !== null && $stdinContext !== '')
            ? $stdinContext . "\n\n" . $text
            : $text;

        $message = Message::user($content)->withOrigin(\SugarCraft\Code\Context\RowOrigin::Person);
        $mentionNotices = [];
        // The `$name` leg needs no root: the registry is the whole answerer.
        // Gated on a literal `$` the way the TUI gates it, so a plain prompt
        // never pays for a scan, and `$HOME`/`$1` stay text inside the
        // resolver's own rules.
        $skilled = $skillRegistry !== null && str_contains($text, '$')
            ? SkillMentions::new($skillRegistry)->resolve($text)
            : ['attachments' => [], 'notices' => []];
        // Audit 15b-15 residual: `@file` mentions, the TUI's rule. Only
        // the rewritten prompt is scanned - the words the user typed on the
        // command line - never $stdinContext. A null root keeps the
        // pre-attachment behaviour for a caller that does not ask.
        $resolved = ['attachments' => [], 'notices' => []];
        $context = ['attachments' => [], 'notices' => []];
        if ($mentionRoot !== null && str_contains($text, '@')) {
            $resolved = FileMentions::resolve($text, $mentionRoot);
            // GAP-AGT-20: a caller that brings its own scanner keeps it
            // whole; the bare fallback arms only the two legs it can
            // answer itself — the file leg above and the launch-roster
            // `@agent:` leg below. `@session:`/`@mcp:`/`@url` land on
            // their existing no-store / no-client / no-policy refusals.
            $context = ($contextMentions ?? ContextMentions::new($mentionRoot)->withAgentRoster(self::launchAgentRoster($mentionRoot)))->resolve($text);
        }
        // Skill attachments join FIRST — the TUI's order, so the skill body
        // reads ahead of the files the same prompt mentions.
        foreach ([...$skilled['attachments'], ...$resolved['attachments'], ...$context['attachments']] as $attachment) {
            $message = match ($attachment->type) {
                AttachmentType::Image => $message->attachImage($attachment->path, $attachment->data, $attachment->mimeType),
                AttachmentType::Document => $message->attachDocument($attachment->path, $attachment->data, $attachment->mimeType),
                AttachmentType::File => $message->attachFile($attachment->path, $attachment->data, $attachment->skill),
            };
        }
        $mentionNotices = [...$skilled['notices'], ...$resolved['notices'], ...$context['notices']];

        return [$message];
    }

    /**
     * The first of $prompts that is a mistyped slash command, as the terminal
     * judges one. A command that exists stays what it is on this route, prose:
     * only a name nothing has is refused, before anything is billed.
     *
     * @param list<string> $prompts
     */
    private static function mistypedCommand(array $prompts, string $root, ?SkillRegistry $skills): ?UnknownCommand
    {
        $rows = null;
        foreach ($prompts as $prompt) {
            $prompt = trim($prompt);
            if (!str_starts_with($prompt, '/')) {
                continue;
            }
            if ($rows === null) {
                // Silent, and with the project's files whatever their trust:
                // they are only read for their names here.
                $loader = new CommandLoader(false);
                $loader->useBundles(Bootstrap::bundles($root === '' ? null : $root));
                $rows = [...CommandRegistry::slashCommands(), ...array_values($loader->loadAll($root === '' ? '.' : $root, true))];
            }
            $unknown = UnknownCommand::in($prompt, $rows, $skills);
            if ($unknown !== null) {
                return $unknown;
            }
        }

        return null;
    }

    /**
     * The `@agent:<name>` answerer for the headless route: the
     * launch's roster, built by the same {@see Bootstrap::agentManager()}
     * the TUI and the worker pools build from. Lazy — a prompt without an
     * `@agent:` mention never pays for it — and memoized per construction,
     * so five named agents still build it once. A root that cannot build a
     * manager at all throws inside the answerer and {@see
     * \SugarCraft\Code\Attachments\ContextMentions}'s agent leg treats it as
     * "not in the roster": the notice, never a crash.
     *
     * @return \Closure(string): bool
     */
    private static function launchAgentRoster(string $root): \Closure
    {
        $roster = null;

        return static function (string $name) use (&$roster, $root): bool {
            $roster ??= Bootstrap::agentManager($root);

            return $roster->get($name) !== null;
        };
    }

    /**
     * One attachment notice on stderr (audit 15b-15 residual): a mention that
     * matched nothing, a refused file, or an image the model could not see.
     * The TUI posts these as UI-only transcript rows; headless, the one
     * channel that is not the answer is fd 2, and stdout stays the answer
     * alone. The text comes from {@see FileMentions} and
     * {@see \SugarCraft\Code\Backend\EngineBackend}, which already
     * flatten the user's path to one line.
     */
    private static function noticeAttachment(string $notice): void
    {
        \fwrite(\STDERR, 'candy-code: ' . $notice . "\n");
    }

    /**
     * D1-fix (plan_comparison audit 2026-10-21): the stop conditions the
     * engine folded onto a settled {@see Message}, read the one time per run
     * and carried to {@see self::format()} as an already-decided map.
     *
     * THE GAP THIS CLOSES: `candy-code -p` dropped every one of them. A turn
     * capped by the step ceiling, stopped at the provider's output limit, or
     * ended by the repeat-call loop guard printed its partial answer with no
     * mark at all and exited 0 — the TUI announces the SAME facts through
     * Chat.php's settle-arm system notices (`chat.turn.*`), and the one-shot
     * path had no equivalent, which is exactly what an unattended CI run
     * cannot tolerate: nobody is watching a transcript scroll by.
     *
     * WHY THE FLAGS ARE NOT RECOMPUTED HERE: EngineBackend folds all three
     * onto the Message before returning
     * ({@see \SugarCraft\Code\Backend\EngineBackend::complete()}); this method
     * only READS the fold, so both output formats announce precisely what the
     * engine decided and neither can invent a stop the other does not carry.
     * `attachmentNotice` and the spend-cap refusal row keep their own pre-
     * existing surfaces; nothing in this map duplicates them.
     *
     * @return array{steps_truncated?: bool, length_stopped?: bool, loop_guard_stopped_by?: string}
     *   A true flag rides; a false or null one is absent (presence = happened).
     */
    private static function stopFlags(Message $message): array
    {
        $flags = [];
        if ($message->stepsTruncated) {
            $flags['steps_truncated'] = true;
        }
        if ($message->lengthStopped) {
            $flags['length_stopped'] = true;
        }
        if ($message->loopGuardStoppedBy !== null && $message->loopGuardStoppedBy !== '') {
            $flags['loop_guard_stopped_by'] = $message->loopGuardStoppedBy;
        }

        return $flags;
    }

    /**
     * The plain-text lines {@see self::format()} appends after a stopped
     * answer, in the TUI settle arm's order (length, steps, loop guard).
     *
     * The wording is new keys, `cli.truncate.*`, not a reuse of the TUI
     * strings: `chat.turn.steps_exhausted` tells a terminal user to "say
     * `continue`" and `chat.turn.output_limit` to "ask for the remainder in
     * your next message" — instructions that mean nothing to a process, and a
     * trailer a human still reads (piping to a pager) deserves a fix that
     * does: raise the ceiling for the NEXT launch. The loop-guard line keeps
     * the TUI's {tool}/{count} placeholders because its facts — which tool,
     * how many repeats — are the whole notice.
     */
    private static function stopTrailers(array $stopFlags): array
    {
        $lines = [];
        if (($stopFlags['length_stopped'] ?? false) === true) {
            $lines[] = Lang::t('cli.truncate.length_stopped');
        }
        if (($stopFlags['steps_truncated'] ?? false) === true) {
            $lines[] = Lang::t('cli.truncate.steps');
        }
        if (($stopFlags['loop_guard_stopped_by'] ?? '') !== '') {
            $lines[] = Lang::t('cli.truncate.loop_guard', [
                'tool' => self::sanitizeTextAnswer((string) $stopFlags['loop_guard_stopped_by']),
                'count' => \SugarCraft\Code\Backend\ToolCallLoopGuard::END_TURN_AT,
            ]);
        }

        return $lines;
    }

    /**
     * The one stop-condition fact that gets NO stdout/document field: the
     * model this run billed has no rate on file, so `usage` carries $0.00 as
     * a lower bound (see `chat.turn.unpriced_model`, the TUI's notice, whose
     * wording fits a process verbatim — it names a config file, not a reply).
     * Stderr, ERROR_LABEL choke, once per run; the JSON contract on stdout
     * stays exactly one document whatever this line does.
     */
    private static function noticeUnpricedModel(Message $message): void
    {
        $unpriced = $message->usage?->unpricedModel;
        if ($unpriced === null || $unpriced === '') {
            return;
        }
        \fwrite(\STDERR, self::ERROR_LABEL . Lang::t('chat.turn.unpriced_model', ['model' => $unpriced]) . "\n");
    }

    /**
     * The stream this class's `-p` console family reads when no caller names
     * one, and the seam a test process uses to keep the suite off its own
     * descriptor 0. Two readers: {@see readStdinIfPiped()} and
     * {@see HeadlessPermissionPrompt::__construct()} — see
     * {@see stdinDefault()} for why the second one shares this pin rather than
     * declaring its own.
     *
     * Null means "the real STDIN", which is what every production entry point
     * gets: nothing in `src/` or `bin/` ever assigns this.
     *
     * @var resource|null
     */
    private static $stdinDefault = null;

    /**
     * The E375 arm-qualifier carrier: set by
     * {@see HeadlessPermissionPrompt::__invoke()}'s no-terminal arm when it
     * auto-refuses an ASK, read-and-cleared by {@see self::refusalFrom()} when
     * it assembles a `refused`-kind row, and cleared at the top of every
     * {@see self::run()} so the note cannot outlive the invocation that wrote
     * it.
     *
     * WHY A CARRIER IS THE ONLY CARRIER. The approver answers
     * `Runtime::settleAsk()`'s `\Closure(ToolCall, HookResult): bool` — one
     * bit — and the refusal's `reason` renders in `Runtime.php` behind the
     * `Permission denied:` prefix whose byte-identity across the two arms the
     * test cited above pins, so neither the verdict nor the text can carry
     * WHICH arm ran. The decision (round 69) is a qualifier on the row, not a
     * fourth {@see DenialKind} case; the only code that knows the arm is the
     * arm itself, and the only surface that survives to the JSON consumer is
     * this row. {@see HeadlessPermissionPrompt}'s class doc-block carries the
     * full decision record.
     */
    private static bool $askWasUnattended = false;

    /**
     * Point {@see readStdinIfPiped()}'s DEFAULT at $stream instead of the
     * process's real STDIN.
     *
     * THIS IS A HAZARD FIX, NOT TIDINESS. Every direct
     * {@see run()} call in the suite reached
     * `readStdinIfPiped(\STDIN)`, so what a `-p` test did depended on the
     * descriptor 0 the runner happened to inherit. Three outcomes, all real on
     * PHP 8.3.6: a terminal (`stream_isatty()` true) returns null and the test
     * passes; `/dev/null` or a closed pipe returns `''` and the test passes;
     * and a pipe that is OPEN AND NEVER WRITTEN blocks in
     * `stream_get_contents()` forever — the whole suite, not one test, with no
     * verdict and no output. A CI runner, a supervising agent, or a plain
     * `cat | vendor/bin/phpunit` all produce the third. The other two are not
     * safety either: an ambient pipe carrying bytes prepends them to the prompt
     * of every `-p` test as stdin context.
     *
     * PRODUCTION IS DELIBERATELY UNTOUCHED. The parameter of
     * {@see readStdinIfPiped()} still wins over this, and this still defers to
     * `\STDIN` when it was never set, so a real `candy-code -p "…" < file`
     * reads exactly the stream it always did. `tests/bootstrap.php` is the only
     * caller, which is why the pin covers test files that do not exist yet
     * rather than each `run()` call site one at a time.
     *
     * @param resource|null $stream a stream to read instead of `\STDIN`, or
     *   null to go back to `\STDIN`
     */
    public static function pinStdinDefault($stream): void
    {
        self::$stdinDefault = $stream;
    }

    /**
     * A pinned chain (ISS-041 test seam, same convention as
     * {@see self::pinStdinDefault()}): when set, {@see self::fireTurnHooks()}
     * runs THIS {@see HookManager} instead of the launch-built one, and the
     * $ownsSession gate opens for injected backends.
     *
     * WHY A SEAM AND NOT A HOOKS.YAML FIXTURE: the gate that keeps a
     * caller-supplied backend off the session-lifecycle chains — the SessionEnd
     * rule this lane mirrored — is exactly what makes a file-built chain
     * unobservable to a backend-double test, and loosening the gate for YAML
     * fixtures would let every ambient dev HOME's guard scripts into every
     * `-p` test. The pin keeps production shape (real chain, real gate) and
     * test shape (explicit chain, explicit backend) each honest.
     */
    public static function pinTurnHooksForTesting(?HookManager $hooks): void
    {
        self::$turnHooksForTesting = $hooks;
    }

    private static ?HookManager $turnHooksForTesting = null;

    /**
     * The stream `--output-format stream-json` writes its NDJSON to — the
     * same pin shape as {@see pinStdinDefault()}, because writes to the
     * `\STDOUT` constant bypass output buffering and an e2e pin of line
     * ORDER (events first, schema-1 document last) has to see the bytes.
     * Null in every real run.
     *
     * @var resource|null
     */
    private static $streamOutForTesting = null;

    /**
     * @param resource|null $stream
     */
    public static function pinStreamOutputForTesting($stream): void
    {
        self::$streamOutForTesting = $stream;
    }

    /**
     * The stream this `-p` console family reads when its caller names none —
     * the pin from {@see pinStdinDefault()}, or the real `\STDIN`.
     *
     * Public because the pin is worth ASSERTING rather than trusting: a
     * `tests/bootstrap.php` that quietly stopped installing it would put the
     * suite back on the runner's descriptor 0 with every test still green, and
     * the failure that shape produces is a hang rather than a red.
     *
     * TWO READERS NOW, NOT ONE (E243). WHAT THIS SAID: "the stream
     * {@see readStdinIfPiped()} reads when its caller names none". WHAT IS
     * TRUE NOW: {@see HeadlessPermissionPrompt::__construct()} resolves its
     * own `$in` default through here as well, because it had the same
     * `?? \STDIN` and the same hazard — an approver built by
     * {@see Bootstrap::withConsolePermissionPrompt()} takes no `$in` at all.
     * WHY THE SENTENCE STILL EARNS ITS PLACE: `readStdinIfPiped()` is the
     * reader this seam was BUILT for and the one whose failure mode is a hang
     * rather than a prompt, so it is still the reason the seam is worth
     * having; the prompt is a second beneficiary of one pin rather than a
     * second pin.
     *
     * IT ANSWERS `null` FOR A DEAD DESCRIPTOR, WHICH IS NEW (E338), and the
     * reason is that the `?? \STDIN` fallback stopped being a live handle.
     * `tests/bootstrap.php` closes descriptor 0 on every non-tty run (E296's
     * option (a)), so inside the suite this method used to hand its callers a
     * CLOSED resource, and — MEASURED, PHP 8.3.6 — `stream_isatty()`,
     * `stream_get_contents()` and `fgets()` all throw
     * `TypeError: supplied resource is not a valid stream resource` on one.
     * `is_resource()` is the only member of that family that answers rather
     * than throwing, so it is the one this method uses.
     *
     * WHAT `@` DOES NOT DO, recorded because it is the trap this fix exists
     * to avoid re-opening: `@\stream_get_contents()` throws exactly the same
     * `TypeError` as the unsuppressed call. `@` suppresses DIAGNOSTICS, not
     * exceptions (measured alongside the above). A fix that guarded only the
     * `stream_isatty()` in {@see readStdinIfPiped()} — the shape a reader
     * spots first — would have RELOCATED the throw two lines down rather than
     * removed it.
     *
     * THE RETURN TYPE WIDENED AND BOTH CONSUMERS WERE CHECKED, not assumed.
     * {@see readStdinIfPiped()} takes the guard below, which covers a null
     * from here AND an explicitly-passed dead handle in one place.
     * {@see HeadlessPermissionPrompt::__construct()} needs no change: its
     * `$in` is only ever read behind `HeadlessPermissionPrompt::isInteractive()`,
     * which already opens with `\is_resource($this->in)`, so a null makes it
     * answer "not interactive" — which is the truth about a process with no
     * descriptor 0 — instead of throwing on the `\fgets()` below it.
     *
     * @return resource|null the stream, or null when there is no live
     *   descriptor 0 to hand back
     */
    public static function stdinDefault()
    {
        $stream = self::$stdinDefault ?? \STDIN;

        return \is_resource($stream) ? $stream : null;
    }

    /**
     * Read piped stdin, capped at {@see self::MAX_STDIN_BYTES}. Returns
     * null when $stream is a TTY (nothing was piped, mirrors
     * `candy-mail/bin/candy-mail`'s `!stream_isatty(STDIN)` guard) or when the
     * pipe was empty.
     *
     * THE DEFAULT USED TO BE THE `\STDIN` CONSTANT ITSELF, spelled in this
     * signature. WHAT THAT SAID: "$stream defaults to the real STDIN; tests
     * pass a `php://memory` stream instead so the suite never blocks on, or
     * depends on, the PHPUnit process's actual stdin." WHAT IS TRUE NOW: the
     * second half described only the three tests that call this method
     * DIRECTLY. Every test that goes through {@see run()} — which is where the
     * production call lives — passed nothing and got `\STDIN`, so the suite
     * both depended on and could block on the runner's descriptor 0. The
     * default is now {@see stdinDefault()}, which `tests/bootstrap.php` pins
     * once for the whole process. WHY THE SENTENCE STILL EARNS ITS PLACE: it
     * states the property the suite is supposed to have, and that property is
     * now enforced in one place instead of asserted per call site.
     *
     * ONE `is_resource()` GUARD COVERS BOTH READS, and that is deliberate
     * rather than tidy (E338). Two stream functions are called below and BOTH
     * throw `TypeError` on a closed resource — `@` in front of the second one
     * suppresses diagnostics, not exceptions — so a guard placed at either
     * call alone moves the throw to the other. Placing it on the resolved
     * `$stream` also covers the third route in, which neither call-site guard
     * would: a caller passing its own handle that has since been closed.
     * `null` is the answer because it is already this method's no-answer
     * value for every caller.
     *
     * DECISION STAMP (E78c, round 62): the truncation notice is a raw
     * `fwrite(\STDERR, …)` INTENTIONALLY, for the route reasons stamped at
     * {@see noticeOfflineDefault()} — one-shot has no alt-screen and no
     * transcript; stderr reaches the caller, and under `--output-format json`
     * stdout stays machine-clean. What the write does NOT do is tell the MODEL it
     * is answering half a question. That gap is recorded, not news: closing it
     * means appending a note onto the outgoing one-shot prompt — a different
     * mechanism with a different blast radius, which E78c itself declined to
     * assume. Left on the NO-FIX ledger pending that prompt-level decision.
     *
     * @param resource|null $stream the stream to read, or null for
     *   {@see stdinDefault()}
     */
    public static function readStdinIfPiped($stream = null): ?string
    {
        $stream ??= self::stdinDefault();

        if (!\is_resource($stream)) {
            return null;
        }

        if (\stream_isatty($stream)) {
            return null;
        }

        // ISS-080: wait only for the FIRST byte. A silent-but-open pipe is a
        // caller that has nothing to pipe, and `stream_get_contents()` cannot
        // tell that from a slow writer on its own — it just blocks. Silence
        // past the grace returns "no context" with one line on stderr, the
        // same channel and voice as the truncation notice below.
        if (self::stdinFirstByteArrived($stream) === false) {
            \fwrite(\STDERR, 'candy-code: ' . Lang::t(
                'cli.noninteractive.stdin_silent',
                ['seconds' => self::STDIN_FIRST_BYTE_GRACE_SECONDS],
            ) . "\n");

            return null;
        }

        $data = @\stream_get_contents($stream, self::MAX_STDIN_BYTES + 1);
        if ($data === false || $data === '') {
            return null;
        }

        if (\strlen($data) > self::MAX_STDIN_BYTES) {
            \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.noninteractive.stdin_truncated', ['cap' => self::STDIN_CAP_LABEL]) . "\n");
            $data = \substr($data, 0, self::MAX_STDIN_BYTES);
        }

        return $data;
    }

    /**
     * D2 (RS-DRIVER b): decode a `--input-format stream-json` stdin document
     * into the user turns it names.
     *
     * The line grammar is the READING direction of the NDJSON event stream
     * {@see StreamJsonEmitter} writes out: one JSON object per line, and only
     * `{"type":"user"}` events carry input.
     *
     * Accepted text shapes: `content` as a string (the emitter's own
     * spelling — it wins when a line carries both), then a nested `message`
     * that is itself a string or carries a string `content` (the
     * transcript-row spelling a driver round-tripping stored history
     * produces). Anything without usable text, plus every non-user event,
     * counts as IGNORED and is reported once by the caller with a count and
     * the first offending shape — the packet's loud-once law for machine
     * traffic, where a silently dropped line would be a lost turn.
     *
     * A line that is not JSON AT ALL is different in kind: it is a broken
     * protocol frame, not an unusable event, and it raises
     * {@see \InvalidArgumentException} naming the line number — the usage
     * error (exit 2) every other machine-facing spelling mistake gets,
     * judged before a single billed token is spent. The truncated tail of a
     * document over {@see MAX_STDIN_BYTES} lands in exactly this class
     * rather than posing as input.
     *
     * Pure — no streams, no output, no state — and public static like
     * {@see readStdinIfPiped()} and {@see historyFrom()} so the decoder is
     * pinned in-process while the run plumbing is pinned by child witnesses.
     *
     * @return array{0: list<string>, 1: int, 2: ?string}
     *
     * @throws \InvalidArgumentException when a line is not valid JSON
     */
    public static function parseStreamJsonInput(string $raw): array
    {
        $turns = [];
        $ignored = 0;
        $firstIgnoredType = null;

        foreach (\preg_split('/\R/u', $raw) ?: [] as $index => $line) {
            $line = \trim($line);
            if ($line === '') {
                continue;
            }

            $decoded = \json_decode($line, true);
            if (!\is_array($decoded)) {
                // Broken protocol frame, not an unusable event: raise with
                // the physical line number the driver can point at.
                if (\json_last_error() !== \JSON_ERROR_NONE) {
                    throw new \InvalidArgumentException(
                        'candy-code: --input-format stream-json: line ' . ($index + 1) . ' is not valid JSON',
                    );
                }
                if ($firstIgnoredType === null) {
                    $firstIgnoredType = 'an event that is not a JSON object';
                }
                ++$ignored;
                continue;
            }

            if (($decoded['type'] ?? null) === 'user') {
                $content = self::streamJsonUserText($decoded);
                if ($content !== null) {
                    $turns[] = $content;
                    continue;
                }
                if ($firstIgnoredType === null) {
                    $firstIgnoredType = 'a user event without text content';
                }
            } else {
                $type = $decoded['type'] ?? null;
                if ($firstIgnoredType === null) {
                    $firstIgnoredType = \is_string($type) ? 'type ' . $type : 'an event without a type';
                }
            }
            ++$ignored;
        }

        return [$turns, $ignored, $firstIgnoredType];
    }

    /**
     * D2: the text a `{"type":"user"}` input event carries — see {@see
     * parseStreamJsonInput()} for the accepted spellings and their precedence.
     * Null when the event has no usable text; the caller counts that as an
     * ignored line rather than shipping an empty turn nobody asked for.
     *
     * @param array<array-key, mixed> $event
     */
    private static function streamJsonUserText(array $event): ?string
    {
        $content = $event['content'] ?? null;
        if (\is_string($content) && $content !== '') {
            return $content;
        }

        $message = $event['message'] ?? null;
        if (\is_string($message) && $message !== '') {
            return $message;
        }

        if (\is_array($message)) {
            $inner = $message['content'] ?? null;
            if (\is_string($inner) && $inner !== '') {
                return $inner;
            }
        }

        return null;
    }

    /**
     * Whether $stream became readable within {@see STDIN_FIRST_BYTE_GRACE_SECONDS}.
     *
     * `true` a first byte arrived (or the stream type cannot participate in
     * select and the caller should proceed to the ordinary read), `false`
     * genuine silence past the grace.
     *
     * THE THREE ANSWERS COME FROM THE MEASUREMENTS, not from the signature.
     * `php://memory` — the shape `tests/bootstrap.php` pins the default to, and
     * any test's in-memory fixture — makes `stream_select()` emit a warning and
     * then throw `ValueError: No stream arrays were passed` (measured, PHP
     * 8.3.6): an exception here therefore means "I could not watch this
     * stream", never "this stream is silent", and the fall-through keeps the
     * pre-ISS-080 behaviour for exactly the non-selectable shapes that were
     * never the hanging one. Regular files report ready instantly (measured
     * `int(1)`), so a redirected stdin costs nothing. Only a real pipe/socket
     * can answer `int(0)`, and only `int(0)` returns false. The `false` return
     * (signal-interrupted select) likewise falls through rather than refusing
     * context nobody proved absent.
     */
    private static function stdinFirstByteArrived($stream): bool
    {
        if (\SugarCraft\Code\Support\WindowsPipes::runtimeNeedsIt()) {
            return self::stdinFirstByteArrivedWindows($stream);
        }

        $read = [$stream];
        $write = null;
        $except = null;

        try {
            $ready = @\stream_select($read, $write, $except, self::STDIN_FIRST_BYTE_GRACE_SECONDS);
        } catch (\Throwable) {
            return true;
        }

        if ($ready === false) {
            return true;
        }

        return $ready > 0;
    }

    /**
     * Windows twin of {@see stdinFirstByteArrived()}: select() cannot watch
     * Windows stdio. A console waits on its handle, a pipe is polled with
     * fstat for the grace, and anything else (a redirected file, an in-memory
     * fixture) proceeds to the ordinary read.
     *
     * @param resource $stream
     */
    private static function stdinFirstByteArrivedWindows($stream): bool
    {
        $graceMs = (int) (self::STDIN_FIRST_BYTE_GRACE_SECONDS * 1000);

        $console = \SugarCraft\Core\Util\Tty\WindowsConsoleInput::forStdin();
        if ($console !== null) {
            try {
                $kernel32 = \SugarCraft\Core\Util\Tty\Kernel32::self();

                return $kernel32->waitForSingleObject($kernel32->stdIn(), $graceMs) === 0;
            } catch (\Throwable) {
                return true;
            }
        }

        $stat = @\fstat($stream);
        $type = \is_array($stat) ? ((int) ($stat['mode'] ?? 0) & 0170000) : 0;
        if ($type !== 0010000) { // not a FIFO/pipe: a file or fixture reads without hanging
            return true;
        }

        $deadline = \microtime(true) + self::STDIN_FIRST_BYTE_GRACE_SECONDS;
        do {
            if (\SugarCraft\Code\Support\WindowsPipes::available($stream) > 0) {
                return true;
            }
            \usleep(\SugarCraft\Code\Support\WindowsPipes::POLL_MICROSECONDS);
        } while (\microtime(true) < $deadline);

        return false;
    }

    /**
     * The backend a one-shot run executes on — the ONLY route `run()` has to
     * one when the caller did not supply it.
     *
     * Three things happen here rather than at the two call sites. The first is
     * the existing strictness split: a run that named no provider gets
     * {@see Bootstrap::backend()}, which may degrade to the offline engine,
     * and a run that named one gets {@see Bootstrap::backendFor()}, which
     * throws instead (see the class docblock).
     *
     * The second is new, and is the reason this is a method: BOTH branches
     * pass `$consolePermissionPrompt: true`, attaching
     * {@see HeadlessPermissionPrompt} as the engine's approver. That closes the
     * hole where a `-p` run under `default`/`accept-edits`/`auto` had every
     * ASK settled as "permission required and no approver is attached to this
     * run" — {@see \SugarCraft\Code\Runtime::settleAsk()}'s fail-closed arm —
     * because nothing in `src/` or `bin/` called
     * {@see \SugarCraft\Code\Backend\EngineBackend::withPermissionApprover()}
     * at all. This path is the right owner: it holds stdin, it is synchronous
     * all the way down to `complete()`, and it never enters an alt-screen.
     *
     * Flag passed at BOTH branches, never one: an approver attached on only
     * one of them is an ASK answered when the run happens to reach that
     * branch and refused when it reaches the other, which is worse than
     * either behaviour applied consistently.
     *
     * The third is: this path names the HEADLESS console surface to
     * {@see Bootstrap::permissionGate()}, so a `-p` run that names no mode
     * starts in the asking `default` (its approver is the one attached above),
     * while a locally spawned daemon — which never routes here — keeps the
     * permissive background default. Resolving the gate HERE rather than
     * letting the builders' no-gate fallback answer is what carries the
     * surface; the flag/env/config precedence runs unchanged either way.
     *
     * @throws \SugarCraft\Code\Permissions\PermissionConfigException
     * @throws \Throwable when $providerName names a provider that cannot be built
     */
    public static function consoleBackend(?string $root, ?string $providerName): Backend
    {
        $gate = Bootstrap::permissionGate(consoleSurface: Bootstrap::PERMISSION_SURFACE_HEADLESS);

        return $providerName === null
            ? Bootstrap::backend($root, null, $gate, true)
            : Bootstrap::backendFor($providerName, $root, null, $gate, true);
    }

    /**
     * Render the finished Message per --output-format.
     *
     * `text` (default): the assistant's raw content, matching the plain
     * stdout contract of every tool surveyed in section 2.
     * `json`: `{"schema": 1, "result": "<content>", "refusals": [...]}`, plus
     * SIX conditional keys. `refusals` is the third key and a STABLE one
     * (owner ruling 2026-11-06, lane wf-s5): every success document carries
     * it, the empty array being the zero polarity, so `jq '.refusals'`
     * answers `[]` or rows and never null-for-absent. See
     * {@see self::emitErrorDocument()} for why the ERROR document keeps the
     * key conditional, and {@see self::refusalFrom()} for what counts as one
     * and for the optional per-row `unattended` qualifier an auto-refusal
     * carries (E375). `session_id` names the row this run persisted its
     * answer to —
     * under `json` and `stream-json` the save runs BEFORE this document is
     * built (C-AGT-7.b), so the id names a row whose save SUCCEEDED; a store
     * that refuses the write costs the key, never the answer —
     * and `usage` carries the run's summed token/cost report (AUT-2); both are
     * ABSENT - not null - when the run owns no session (an injected backend)
     * or the provider reported nothing billable. `jq '.usage'` answering null
     * then means "nothing was measured", which is the truth rather than a
     * forgotten field. Inside `usage` the buckets are
     * {@see \SugarCraft\Code\Usage::toArray()}'s camelCase keys verbatim;
     * the top-level envelope keys stay snake_case like `session_id`.
     * The stop-flag trio (D1-fix, plan_comparison audit 2026-10-21) is
     * likewise ABSENT-until-set: `steps_truncated` and `length_stopped` appear
     * as booleans only once the engine folds one true (a false row carries
     * neither — the keys report what happened, not what did not), and
     * `loop_guard_stopped_by` names the repeated tool exactly when the
     * repeat-call guard ended the turn. They are the machine half of the same
     * facts the `text` trailer spells for a human. The sixth key,
     * `json_schema_applied: false` (C-AGT-7.b), appears exactly when a
     * `--json-schema` launch settled its answer AFTER a tool result: the
     * engine constrains only the turn's FIRST request
     * ({@see \SugarCraft\Code\Runtime::jsonSchemaFor()}), so on a tool-using
     * turn the answering request rode no schema. Absent — never `true` — in
     * every other case; one stderr line accompanies it on all three formats.
     *
     * `text` CARRIES NO REFUSALS ON STDOUT, AND THE REASON GIVEN FOR THAT HAS
     * BEEN WRONG TWICE.
     *
     * WHAT IT SAID FIRST: that the format does not need them, because "on that
     * format the operator is reading the terminal, where
     * {@see HeadlessPermissionPrompt} has already written every one of them to
     * stderr". Round 47 measured that false — that class is reached only for a
     * hook verdict of ASK, so it covers the prompt-shaped refusals and, on the
     * pre-ask build, not the commonest one. On the pre-ask build a {@see \SugarCraft\Code\Hooks\BuiltIn\ConfirmRemoveHook}
     * match was a plain hook DENY, and a plain hook DENY returned out of
     * {@see \SugarCraft\Code\Runtime::gate()} before `settleAsk()`. A match is an
     * ASK now, so it goes through `settleAsk()` like the other prompt-shaped
     * refusals; a plain DENY from some other hook still returns early.
     *
     * WHAT IT SAID SECOND: that the gap was real and "its fix belongs on the
     * DENY path in `Runtime`, not here". The diagnosis was right and the owner
     * was not — {@see self::noticeRefusal()} carries the measurement, in short
     * that the TUI forks into the same `Runtime` with descriptor 2 pointing at
     * a terminal in the alternate screen.
     *
     * WHAT IS TRUE NOW: every refusal reaches the operator on stderr, from
     * {@see self::noticeRefusal()}, on both formats. THE DECISION HERE IS
     * UNCHANGED AND ITS ORIGINAL REASON IS THE ONE THAT SURVIVED: stdout under
     * `text` is the answer and no refusal list, and a second list there would
     * break the one contract this format has for the one caller — a shell
     * pipeline — that cannot tolerate it. That is why the line went to stderr
     * rather than here.
     * {@see \SugarCraft\Code\Tests\Cli\NonInteractiveRefusalDocumentTest}
     * pins both halves: the answer alone on stdout, the refusal alone on
     * stderr, asserted in one child process because splitting them would pass
     * with the two channels merged.
     * ONE QUALIFIER, D1-fix (plan_comparison audit 2026-10-21): a clean turn
     * still ends at the answer alone, but a turn the engine STOPPED EARLY —
     * step ceiling, provider output limit, repeat-call guard — now carries
     * plain-text trailer lines after the answer ({@see self::stopTrailers()}).
     * That is not a second list: it is part of the honest answer, and the
     * defect it cures was the one the audit named — an unattended run exiting
     * 0 with an unmarked truncated reply. The TUI already announced all three
     * stop conditions as system notices in its settle arm (Chat.php); this is
     * the one-shot path's same-fact vocabulary.
     *
     * Recommendation 3 sketched this envelope;
     * the first cut shipped `result` alone and left its `session_id`/`usage`
     * fields a promise. AUT-2 keeps the promise: both fields land when the
     * run has a session and a billing report to fill them. Any value other
     * than `self::FORMAT_JSON` falls back to plain text.
     *
     * The success path had the same invalid-UTF-8 hole the failure path did
     * (see {@see self::encodeDocument()}): a model that returns a byte
     * sequence PHP will not accept as UTF-8 — a hexdump, a file excerpt read
     * by the Read tool, a mojibake'd paste — used to produce a bare newline at
     * exit 0, which is the worst shape of all: an empty pipe that claims
     * success. Those bytes are now substituted, and the residual impossible
     * failure throws instead of returning `''`.
     *
     * @throws \JsonException When `--output-format json` was asked for and the
     *   answer cannot be encoded even with invalid bytes substituted.
     *   {@see self::run()} turns this into an `encoding`-typed document at
     *   {@see self::EXIT_FAILURE}; never into an empty stdout.
     */
    public static function format(Message $message, string $outputFormat, array $refusals = [], ?string $sessionId = null, ?array $usage = null, array $stopFlags = [], bool $schemaUnapplied = false): string
    {
        if ($outputFormat === self::FORMAT_JSON) {
            $document = ['schema' => self::SCHEMA, 'result' => $message->content];
            // A STABLE key of the success document (owner ruling 2026-11-06,
            // lane wf-s5): drivers branch on data, never on presence, and the
            // empty array is the zero polarity. The ERROR document keeps the
            // key conditional — the first measurement in
            // {@see self::emitErrorDocument()} reaches that method alone.
            $document['refusals'] = $refusals;
            if ($sessionId !== null) {
                $document['session_id'] = $sessionId;
            }
            if ($usage !== null) {
                $document['usage'] = $usage;
            }
            // D1-fix: the machine half of the stop conditions — each key
            // present only when its fact holds (a false flag stays absent,
            // not asserted), the trio's values fixed by the fold, never by
            // the renderer. json_encode escapes the tool name, so an
            // exotic-name turn cannot smuggle control bytes into this
            // document the way F-2 caught for the text arm.
            if (($stopFlags['steps_truncated'] ?? false) === true) {
                $document['steps_truncated'] = true;
            }
            if (($stopFlags['length_stopped'] ?? false) === true) {
                $document['length_stopped'] = true;
            }
            if (($stopFlags['loop_guard_stopped_by'] ?? '') !== '') {
                $document['loop_guard_stopped_by'] = (string) $stopFlags['loop_guard_stopped_by'];
            }
            // C-AGT-7.b: same report-what-happened polarity as the stop trio —
            // the key EXISTS only when the schema was asked for and the settled
            // answer followed a tool result, i.e. when the schema demonstrably
            // did not constrain the answering step (the engine rides only the
            // turn's first request). It is never a hard `true`: on a no-tool
            // turn the absence already says the ordinary case, and this
            // renderer cannot see past the provider to certify the shape.
            if ($schemaUnapplied) {
                $document['json_schema_applied'] = false;
            }

            return self::encodeDocument($document);
        }

        // 1021 v1:F-2: the JSON arm is immune to control bytes because
        // json_encode escapes them; this arm piped them through raw. A model
        // (or a command backend's fenced stderr tail) that emits SGR/OSC
        // sequences or stray C0 characters painted them straight onto the
        // caller's terminal — the corruption a JSON consumer never sees.
        // The D1 trailer joins this arm already sanitized by construction:
        // every line of it is a lang string or the sanitised tool name.
        $answer = self::sanitizeTextAnswer($message->content);
        $trailers = self::stopTrailers($stopFlags);

        return $trailers === [] ? $answer : $answer . "\n" . implode("\n", $trailers);
    }

    /**
     * Reduce an answer body to bytes that are safe to write to a text
     * terminal: every escape sequence goes (CSI/OSC/DCS/SOS/PM/APC, two-byte
     * Fe, stray 8-bit C1 and lone ESC — sugar-core's Ansi::strip owns that
     * alphabet), then a sweep drops the C0/DEL leftovers strip keeps for
     * other consumers while sparing the three layout bytes \t \n \r that a
     * multi-line answer legitimately carries.
     */
    private static function sanitizeTextAnswer(string $content): string
    {
        return (string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', Ansi::strip($content));
    }

    /**
     * Tell the operator, on stderr, that a tool call was stopped.
     *
     * THE GAP THIS CLOSES. Before it, a blocked call reached the operator on
     * exactly one surface and only in one format: the `refusals` array of an
     * `--output-format json` document. On the default `text` format a hook
     * refusal produced the answer on stdout, no tool execution, and NOTHING
     * anywhere saying so. On the pre-ask build the commonest such refusal was a
     * ConfirmRemoveHook match, a plain DENY; today the one a headless run hits
     * is an unanswered ConfirmRemoveHook ask. A tool
     * silently not running is the failure a headless caller has the least
     * chance of noticing: the model sees the refusal and answers around it, so
     * the reply reads as a completed piece of work.
     *
     * WHY THIS IS NOT ON `Runtime`'s DENY PATH, WHICH IS WHERE FIVE PLACES IN
     * THIS TREE SAID THE FIX BELONGED. That prescription does not survive
     * contact with the other caller. {@see \SugarCraft\Code\Runtime} is the
     * ENGINE, and the TUI reaches it too:
     * {@see \SugarCraft\Code\Backend\EngineBackend::completeAsync()}
     * `pcntl_fork()`s and runs the same `Runtime` in the child, and that child
     * inherits the parent's descriptor 2 — VERIFIED at the fork site and in
     * `runCompleteInChild()`, which between them close and re-block the socket
     * pair and touch no standard stream. VERIFIED at the other end too, rather
     * than assumed from "it is a TUI": `bin/candy-code` constructs its
     * `Program` with {@see \SugarCraft\Code\Chat::programOptions()}, which
     * passes `useAltScreen: true` — the parameter's own default is FALSE — and
     * `sugar-core`'s `Program::setupTerminal()` writes `Ansi::altScreenEnter()`
     * on exactly that flag. An `fwrite(STDERR, …)` in `Runtime::gate()` would
     * therefore paint a refusal line straight onto a live TUI frame on every
     * denied call — the hazard
     * {@see Bootstrap::warnPermissionConfigInTranscript()} exists to avoid for
     * launch-time writes. `Runtime` writing to stderr nowhere is a PROPERTY,
     * not an omission, and
     * {@see \SugarCraft\Code\Tests\Cli\NonInteractiveRefusalDocumentTest}
     * now pins it as one.
     *
     * The right owner is a class that knows it owns the console, and there are
     * exactly two such paths in `src/` — this one and
     * {@see \SugarCraft\Code\Background\BackgroundSessionRunner}, whose fd 2
     * is the session log. Neither opens an alternate screen. The TUI is not
     * silent about these either; it draws a refusal struck through
     * ({@see \SugarCraft\Code\Chat::isDeniedResult()}), which is why the gap
     * was headless-only in the first place.
     *
     * STDERR, NEVER STDOUT, and unconditionally on both formats. Under `text`
     * stdout is the answer and nothing else — a shell pipeline's whole
     * contract. Under `json` it is exactly one document, which is why
     * {@see HeadlessPermissionPrompt} puts its question here too.
     *
     * A DELIBERATE DOUBLE, ON EVERY ASK AND NOT ONLY AT A TERMINAL, stated
     * because it is visible and looks like a bug. WHAT THIS SAID: that an ASK
     * refused "at a real terminal" already writes the terse
     * `candy-code: refused <tool>.` from
     * {@see HeadlessPermissionPrompt::__invoke()}, "so that one case produces
     * two lines". WHAT IS TRUE NOW, MEASURED on PHP 8.3.6 at round 49 in a
     * child process with fd 2 on a plain file: the NO-TTY arm doubles too —
     * that class's nine-line refusal block plus this line. Both arms, not one.
     * WHY THE PARAGRAPH STILL EARNS ITS PLACE: the reason neither is
     * suppressed is unchanged and is the half a reader needs. The approver's
     * text records WHICH ARM — a person answering no, versus nobody being
     * there — and this line records the OUTCOME with the reason the MODEL was
     * handed. The second cannot substitute for the first: BOTH arms produce a
     * reason opening
     * {@see \SugarCraft\Code\Permissions\DenialKind::Refused}, so this
     * line alone cannot say which happened. Suppressing it would additionally
     * need this closure to know which refusals some approver had already
     * announced — and the approver is constructed four frames away inside
     * {@see Bootstrap::backend()}, so that coupling does not exist and should
     * not be invented.
     * {@see \SugarCraft\Code\Tests\Cli\RefusalStderrSurfaceTest} pins it.
     *
     * IT ALSO WRITES INTO THE TEST SUITE'S OWN CONSOLE, and that is a
     * decision rather than an accident. Several suites drive `self::run()`
     * IN-PROCESS rather than through a child, and `\STDERR` is bound to
     * descriptor 2 at startup with no `dup2` in PHP to redirect it, so those
     * turns put their refusal lines in PHPUnit's output. The alternative was
     * a settable stream on this class — a second piece of global state, on the
     * path whose whole point is that it has none — bought for tidier logs. The
     * lines are the same class as the `candy-code: ignoring …` notices already
     * in that output; the tests that must ASSERT on the bytes pay for a child
     * process instead ({@see \SugarCraft\Code\Tests\Cli\NonInteractiveRefusalDocumentTest}),
     * which is where the claim is made and where it is safe to make it.
     * Deliberately no count is written down: it is a property of how many
     * suites happen to drive a refusal, and a cardinality in prose is stale
     * the next time one is added.
     *
     * IT NOW CARRIES THE KIND AS A TOKEN, AND THE REASON IS NOT THE ONE E306
     * GAVE (E306). WHAT THAT ENTRY SAID: that "the terse arm-distinguishing
     * line is not machine-readable", and that naming the kind here would let
     * stderr tell "a person typed n" from "there was nobody at the keyboard".
     * WHAT IS TRUE, and it is checked rather than argued —
     * {@see \SugarCraft\Code\Tests\Cli\RefusalStderrSurfaceTest::testBothArmsDoubleAndTheseAreTheBytesTheyWrite()}
     * asserts the two arms' observer lines are BYTE-IDENTICAL: both arms
     * produce a {@see DenialKind::Refused}, so their token is the same word
     * and this line still cannot say which arm ran. Adding it did not close
     * that gap and was never going to.
     *
     * THAT CITATION WAS OVERSTATED WHEN IT LANDED, and is named here because
     * the sentence is load-bearing — it is the whole of why E306's premise was
     * refuted rather than implemented. The test asserted equality of the two
     * arms' `observerBytes`, i.e. of two INTS: equal LENGTH, which two
     * different reasons of the same size satisfy. It now compares the strings
     * themselves and keeps the length figures beside them, so "byte-identical"
     * is what is measured and not merely what was concluded. The conclusion
     * did not move — the strings are in fact identical — but a reader checking
     * the claim would have found an assertion that could not support it.
     *
     * WHY IT EARNS ITS PLACE ANYWAY: the gap it DOES close is the first of
     * E306's two, which is the one with a consumer. Under
     * `--output-format json` a refusal reaches a machine as the `kind` field
     * of a `refusals` entry; under `--output-format text` stdout carries
     * nothing about refusals at all by design, so stderr is the whole surface
     * — and it offered the classification only as a PREFIX inside the reason,
     * i.e. as the exact `str_starts_with` against published prose that
     * {@see DenialKind::token()} exists so a consumer never has to write. The
     * two formats now hand out the same three words.
     *
     * @param string $tool The runtime tool name, as the model called it.
     * @param string $kind {@see DenialKind::token()} — `hook`, `refused` or
     *   `unanswered` — or {@see self::SPEND_CAP_ROW_KIND}, the one non-DenialKind
     *   row this class writes (ISS-006). The stable machine key, deliberately
     *   not the prefix.
     * @param string $reason The finished result text, which opens with one of
     *   {@see DenialKind}'s three prefixes — so the line says WHICH of the
     *   three twice over, once for a person and once for a script.
     */
    private static function noticeRefusal(string $tool, string $kind, string $reason): void
    {
        \fwrite(\STDERR, self::refusalNotice($tool, $kind, $reason));
    }

    /**
     * The exact bytes {@see noticeRefusal()} puts on stderr for one refusal.
     *
     * SPLIT OUT SO THE LINE CAN BE MEASURED WITHOUT BEING RE-SPELLED (E256).
     * E240 recorded that a refused ASK writes two things to stderr and put
     * byte and line totals for both arms in two doc-blocks; neither had a
     * runnable generator, so nobody could re-derive them and nothing would
     * notice when they stopped being true.
     * {@see \SugarCraft\Code\Tests\Cli\RefusalStderrSurfaceTest} is the
     * generator now, and it needs this half of the pair. It cannot capture
     * the write itself — `\STDERR` is bound to descriptor 2 at startup and
     * PHP has no `dup2` — and reconstructing the format in the test would
     * make the measurement agree with a second copy of the thing it is
     * measuring rather than with the code that runs.
     *
     * STILL ONE `fwrite` AT ONE CALL SITE. This is a rendering, not a second
     * emitter: {@see \SugarCraft\Code\Tests\Cli\StderrEmitterCensusTest}
     * counts writes to fd 2 per file and this change does not move that count.
     */
    private static function refusalNotice(string $tool, string $kind, string $reason): string
    {
        return 'candy-code: ' . Lang::t('cli.noninteractive.refusal', ['kind' => $kind, 'tool' => $tool, 'reason' => $reason]) . "\n";
    }

    /**
     * `$event` as one `refusals` entry, or null when it is not a refusal.
     *
     * THE CLASSIFICATION IS NOT THIS CLASS'S TO INVENT, and that is the whole
     * design of the method. The party that refused a call stamps a
     * {@see DenialKind} on its result — "this call never ran" rather than
     * "this call ran and failed" — and that field is what
     * {@see \SugarCraft\Code\Chat::isDeniedResult()} reads to draw a
     * refusal as its own struck-through state in the TUI. Reusing it
     * makes the headless document and the interactive frame agree on
     * what a refusal IS by construction; a second list here would be two
     * parties disagreeing about the same tool call depending on which surface
     * the operator happened to be looking at.
     *
     * THE LAZINESS ARGUMENT THAT USED TO LIVE HERE IS OBSOLETE, AND IT IS
     * REWRITTEN RATHER THAN DROPPED, because it is the reason the roster was
     * moved. WHAT IT SAID, across two paragraphs: that
     * `Chat::DENIED_ERROR_PREFIXES` was "TOUCHED LAZILY, ON PURPOSE" since the
     * `-p` path exists partly so a run can avoid building a `Chat` at all and
     * a class constant is still a class load; and, correcting its own earlier
     * claim, that the guard below is `!isError()` rather than "is a refusal",
     * so a turn whose tool RAN AND FAILED — a `Read` on a missing path, a
     * `Bash` exiting non-zero — reached the roster and loaded `Chat` while
     * refusing nothing at all. That correction carried the measurement
     * {@see \SugarCraft\Code\Runtime}'s `DENIAL_HOOK` doc-block cites by
     * name: `class_exists(Chat::class, false)` after a full {@see self::run()}
     * on PHP 8.3.6 — FALSE for a turn with no tool events and for one whose
     * tool succeeded, TRUE for an errored non-refusal and TRUE for a refusal.
     *
     * WHAT IS TRUE NOW: the roster is {@see DenialKind}, a leaf enum in
     * `src/Permissions/` with no `use` statements at all, so this method
     * classifies without naming `Chat` and the load does not happen on ANY
     * turn. RE-MEASURED on PHP 8.3.6 by driving this method through reflection
     * with one errored {@see ToolFinished} carrying `Hook denied: nope`:
     * `class_exists(Chat::class, false)` is FALSE before AND after, where
     * against the previous line it was false before and TRUE after. WHY THE
     * PARAGRAPH STILL EARNS ITS PLACE: "do not make the headless path pay for
     * the TUI model" is the constraint that chose where the roster went, and
     * without it a future reader sees only a shorter `foreach` and puts the
     * list back on the nearest convenient class.
     *
     * THE KNOWN LIMIT RECORDED HERE IS CLOSED (E210). WHAT IT SAID: "a
     * permission refusal and a plain hook DENY are indistinguishable here, and
     * the reason is upstream of this class rather than a shortcut taken in it…
     * recovering it needs a distinguishable verdict from `Runtime`". WHAT IS
     * TRUE NOW: `Runtime` gives one. {@see \SugarCraft\Code\Runtime::gate()}
     * picks its {@see DenialKind} BEFORE `settleAsk()` flattens the verdict,
     * so a `reason` now opens with one of three roster entries —
     * {@see DenialKind::Hook} for a hook objecting,
     * {@see DenialKind::Refused} for an approver answering no,
     * {@see DenialKind::Unanswered} for an ASK that reached a run with no
     * approver attached.
     *
     * AND THE CONSUMER NO LONGER RE-DERIVES IT (E250). WHAT THIS PARAGRAPH
     * ENDED WITH: "a consumer reading the `refusals` array can tell the three
     * apart with the same `str_starts_with` this method uses". WHAT IS TRUE
     * NOW: it does not have to. Each entry carries a `kind` field —
     * {@see DenialKind::token()}, one of `hook`, `refused`, `unanswered` —
     * so the classification crosses the process boundary as a stable token
     * instead of as a prefix a `jq` script would have to re-match. WHY THE
     * SENTENCE STILL EARNS ITS PLACE: it is the reason the field is ADDITIVE
     * rather than a replacement. `reason` still opens with the prefix, so the
     * `str_starts_with` a consumer wrote against the old document keeps
     * working; the field is the supported way to stop.
     *
     * WHY THE PARAGRAPH STILL EARNS ITS PLACE: the diagnosis in it is the
     * reason the fix went where it did. The collapse happened in `Runtime`, not
     * here, so no amount of work in this method could have recovered the
     * distinction — and the same is true of the next one. This method
     * classifies; it does not author. {@see \SugarCraft\Code\Tests\DenialPrefixRosterTest}
     * pins the three, and pins that every one of them is on the roster.
     *
     * THE CLASSIFICATION IS NO LONGER SPELLED HERE EITHER (E292). WHAT THIS
     * METHOD USED TO BE: an `instanceof ToolFinished`, an `isError()` guard
     * and a {@see DenialKind::classify()} call —
     * {@see \SugarCraft\Code\Background\BackgroundSessionRunner::noticeRefusal()}
     * asked the same three questions in another file. Not the same LINES,
     * which is the part that mattered: its copy walked
     * `Chat::DENIED_ERROR_PREFIXES` with a `foreach` and a `str_starts_with`,
     * so the two decisions were spelled differently AND reached the roster
     * through different classes — and when E239 moved the roster off `Chat`,
     * only one of them was re-pointed. WHAT IS TRUE NOW:
     * {@see ToolRefusal::fromEvent()} owns the shape and both callers ask it.
     * This method is the `refusals`-entry projection of the answer and nothing
     * else.
     *
     * AND THE ANSWER IS NO LONGER READ OFF THE TEXT (audit F-P8). Every
     * paragraph above that speaks of a reason "opening with" a roster entry
     * describes how refusals are WRITTEN; until F-P8 it was also how they were
     * RECOGNISED, and that let any tool forge one — a Bash
     * `printf 'Permission denied: …'; exit 1` or an MCP server's error text
     * landed in this array as a call the policy blocked, though it ran.
     * {@see ToolRefusal::fromEvent()} now reads the result's structural
     * {@see \SugarCraft\Code\Tools\ToolResult::denial()}, which only the
     * refusing party sets, so such a call is an ordinary failed call here.
     *
     * THE OPTIONAL FOURTH KEY (E375). A `refused`-kind row additionally
     * carries `unattended: true` when — and only when — the note left by
     * {@see HeadlessPermissionPrompt::__invoke()}'s no-terminal arm is
     * standing, which is the one fact the shared `Permission denied:` reason
     * cannot spell: nobody was asked, as opposed to somebody was and said no.
     * The key is CONSUMED by this read, so exactly the row for the call the
     * arm refused carries it; hook denies and unanswered ASKs never consume
     * and never qualify, because their `kind` already names what happened.
     * Human answers (a typed `n`, an EOF at a live prompt) leave the note
     * unset, so their rows keep the byte-identical three-key shape the
     * existing pins assert.
     *
     * @return array{tool: string, kind: string, reason: string, unattended?: bool}|null
     */
    private static function refusalFrom(object $event): ?array
    {
        $refusal = ToolRefusal::fromEvent($event);
        if ($refusal === null) {
            return null;
        }

        $row = [
            'tool' => $refusal->tool,
            'kind' => $refusal->kind->token(),
            'reason' => $refusal->reason,
        ];

        if ($refusal->kind === DenialKind::Refused && self::takeUnattendedAsk()) {
            $row['unattended'] = true;
        }

        return $row;
    }

    /**
     * The refusal row {@see self::run()}'s observer files for a breached
     * spend cap (ISS-006).
     *
     * The reason reuses the host ledger's own mid-turn sentence —
     * {@see \SugarCraft\Code\Host\SpendLedger::midTurnNotice()} — under the
     * same key and the same bound-money shape ({@see SpendLedger::boundUsd()},
     * SES-1: an unpriced breach sum prints `≥$` here exactly as the TUI
     * prints it), because "refused to start"
     * and "aborted mid-turn" are different promises about money and the
     * wording that keeps them apart exists once. A re-spelling here would be
     * the drift this method's whole `host.spend.mid_turn` choice refuses.
     *
     * The lookup runs pinned to English (RS-DRIVER c, machine-stability law):
     * the refusal envelope is a driver protocol surface, so its entries must
     * answer identically whatever locale the operator's `LANG` selected —
     * the same contract the frozen denial prefixes and `DenialKind` tokens
     * already keep. The TUI ledger sentence this row mirrors stays
     * locale-following; both render the identical bytes under `en`, which is
     * where the shared-wording ruling above is observed.
     *
     * @return array{tool: string, kind: string, reason: string}
     */
    private static function spendCapRow(SpendCapBreached $event): array
    {
        return [
            'tool' => self::SPEND_CAP_ROW_TOOL,
            'kind' => self::SPEND_CAP_ROW_KIND,
            'reason' => Lang::inLocale('en', static fn(): string => Lang::t('host.spend.mid_turn', [
                'calls' => $event->completedCalls,
                'spent' => SpendLedger::boundUsd($event->unpriced, $event->spentUsd),
                'cap' => \sprintf('%.4f', $event->capUsd),
            ])),
        ];
    }

    /**
     * Record that the console approver refused an ASK because there was no
     * terminal to ask at.
     *
     * The ONE write site in `src/` is
     * {@see HeadlessPermissionPrompt::__invoke()}'s no-tty arm; the only
     * reader is {@see self::refusalFrom()}, and {@see self::run()} clears the
     * note before it installs the observer that reads it. This is deliberately
     * not a constructor argument or a return value: the approver's `bool` is
     * the grant contract `Runtime::settleAsk()` settles on, and the refusal's
     * text is rendered by `Runtime` behind a prefix two arms share byte for
     * byte — the carrier is the only additive route that touches neither.
     */
    public static function noteUnattendedAsk(): void
    {
        self::$askWasUnattended = true;
    }

    /**
     * Read-and-clear the arm note (see {@see self::$askWasUnattended}).
     */
    private static function takeUnattendedAsk(): bool
    {
        $noted = self::$askWasUnattended;
        self::$askWasUnattended = false;

        return $noted;
    }
}
