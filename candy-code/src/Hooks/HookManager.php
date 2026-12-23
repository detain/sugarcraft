<?php

declare(strict_types=1);

namespace SugarCraft\Code\Hooks;

use SugarCraft\Code\Backend;
use SugarCraft\Code\Permissions\ApprovalVerdict;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Tools\Sandbox\SandboxBackend;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;

/**
 * Manages hook loading and execution.
 */
final class HookManager
{
    /**
     * How many times one turn's `Stop` / `SubagentStop` chain may refuse to
     * Let it end  before the turn ends anyway. Each refusal costs
     * a provider call, so a hook that never lets go is bounded here as well
     * as by the turn's step ceiling and spend cap.
     */
    public const MAX_STOP_CONTINUATIONS = 8;

    /**
     * The first tool verdict this manager returned that asked the RUN to
     * stop ({@see HookResult::haltsTurn()}), or null — see {@see turnHalt()}.
     */
    private ?HookResult $turnHalt = null;

    /**
     * The backend `type: prompt` entries will be answered on, or null when
     * this launch has no title backend. {@see setPromptBackend()} installs it
     * from `Bootstrap::hooks()` BEFORE any {@see loadEntries()} call, because
     * {@see PromptHook::fromConfig()} captures the backend into the hook row
     * it builds — a setter that ran after the file load would leave every
     * prompt hook on the null door (allow-with-notice under the claude
     * dialect, denial under the native one).
     */
    private ?Backend $promptBackend = null;

    /**
     * The jail `hooks`-scoped script rows spawn inside, or null when this
     * launch asked for no such scope (or `bashSandbox` is off). {@see
     * setScriptSandbox()} installs it from `Bootstrap::hooks()` BEFORE any
     * {@see loadEntries()} call for exactly the reason the prompt backend
     * above has: {@see ScriptHook::fromConfig()} builds the row at load time,
     * and a setter that ran after the file load would leave every script hook
     * unconfined — the fail-open direction exists to close. The
     * refusal travels beside it because a script hook's spawn path has no
     * captured-run door to probe through; the launch answers once.
     */
    private ?SandboxBackend $scriptSandbox = null;

    private ?string $scriptSandboxRefusal = null;

    /**
     * Delegated runs in progress, per fiber — see {@see runAsSubagent()}.
     * The `null` fiber (code running outside any fiber) is kept apart in
     * {@see $subagentOutsideFibers} because a WeakMap cannot key on null.
     *
     * @var \WeakMap<\Fiber, list<array{agent_id: string, agent_type: string}>>|null
     */
    private static ?\WeakMap $subagentFibers = null;

    /** @var list<array{agent_id: string, agent_type: string}> */
    private static array $subagentOutsideFibers = [];

    public function __construct(
        private HookRegistry $registry,
    ) {}

    /**
     * A clone gets its OWN registry, so registering on the copy leaves the
     * original's chain alone ({@see
     * \SugarCraft\Code\Backend\EngineBackend::withWorktreeRoot()} used to add
     * its worktree-scoped Bash guard to the parent backend's shared manager).
     * The registry's state is arrays of hook instances, so a shallow registry
     * clone is a full copy of the chain; the hook objects themselves are
     * shared, exactly as they are between two turns on one manager.
     *
     * A clone also starts with no {@see turnHalt()}: the engine takes a
     * per-turn copy of the launch's manager, and a halt the launch's own
     * gate recorded (Chat's tool path) must not end the next turn before it
     * has made a call.
     */
    public function __clone()
    {
        $this->registry = clone $this->registry;
        $this->turnHalt = null;
    }

    /**
     * Install the backend `type: prompt` entries are answered on.
     *
     * MUTATES and returns `$this`, which is why it is a `set*` and not a `with*`
     * (S-X06: a `with*` name promises a new instance): this is the LAUNCH-OWNED chain object (the one
     * `Bootstrap::hooks()` builds and hands to every consumer), and a clone
     * here would orphan the built-ins and file hooks already registered on
     * the original.      *
     * @param null|Backend $backend the title backend, or null when this
     *                              launch has none — prompt hooks then take
     *                              their documented no-backend door
     */
    public function setPromptBackend(?Backend $backend): self
    {
        $this->promptBackend = $backend;

        return $this;
    }

    /**
     * Install the jail `hooks`-scoped script rows run inside.
     *
     * MUTATES and returns `$this` (a `set*`, not a `with*`), following the {@see
     * setPromptBackend()} precedent exactly: this is the LAUNCH-OWNED chain
     * object, and a clone here would orphan the built-ins and file hooks
     * already registered on the original. Install BEFORE {@see
     * loadEntries()} — the law stated at {@see $scriptSandbox}.
     *
     * @param null|SandboxBackend $sandbox the jail, or null for none
     * @param null|string $refusal the launch's one probe answer for that
     *        jail; a scoped script hook is refused rather than run
     *        unconfined when it is non-null
     */
    public function setScriptSandbox(?SandboxBackend $sandbox, ?string $refusal): self
    {
        $this->scriptSandbox = $sandbox;
        $this->scriptSandboxRefusal = $refusal;

        return $this;
    }

    /**
     * Load hooks from a YAML hook file, adding each one to the chain.
     *
     * LIVE since Phase 2 item 5:
     * {@see \SugarCraft\Code\Cli\Bootstrap::hooks()} calls this for
     * `~/.candy-code/hooks.yaml` — and for `{root}/.candy-code/hooks.yaml`
     * only when the user has TRUSTED that project, since a hook entry is a
     * shell command and a project file arrives with whatever was cloned (see
     * {@see \SugarCraft\Code\Cli\Bootstrap::hookFiles()}) — after
     * {@see registerBuiltIns()}, which is what makes {@see ScriptHook}'s
     * `exit 3`/`exit 4` (ASK and MODIFY) reachable from configuration rather
     * than only from hand-written PHP — the reachability
     * {@see HookRegistry::executeHooks()} and {@see HookRegistry::isReserved()}
     * are written against. Embedders still call it directly for their own
     * files.
     *
     * A LOADED HOOK MAY ONLY ADD TO THE CHAIN, NEVER REPLACE ANYTHING IN IT.
     * {@see HookRegistry::register()} keys by event+name and overwrites, so
     * without the guard below a file saying `name: confirm-rm` on
     * `event: PreToolUse` would UNINSTALL {@see BuiltIn\ConfirmRemoveHook} — a
     * config file switching a guard off by naming it, which is the same hole
     * {@see HookRegistry::isReserved()} closes for the permission gate, and
     * which a file the CLI now reads by convention makes reachable. Refusing
     * BOTH HALVES OF THAT EXAMPLE ARE LOAD-BEARING, and this line spent its
     * whole life naming the wrong one. It read `confirm-remove` — the CLASS
     * name's spelling, not the hook's. {@see BuiltIn\ConfirmRemoveHook::name()}
     * returns `confirm-rm`, so `confirm-remove` is the one name here that
     * collides with nothing and is quietly ACCEPTED as an additional hook.
     * The example demonstrated the opposite of the outcome it claimed, which
     * `docs/HOOKS.md`'s own table has stated correctly the whole time
     * (`confirm-rm` refused, `confirm-remove` accepted). The event half matters
     * for the same reason: the key is event PLUS name, so `confirm-rm` on
     * `PostToolUse` is also accepted. A guard example that names neither
     * coordinate precisely is not an example of the guard.
     *
     * The guard itself was never wrong — it asks
     * {@see HookRegistry::get()} for `$event` + `$name` and hardcodes no list,
     * so it protects whatever is registered. Only this prose was.
     *
     * Refusing is also what keeps the outcome independent of WHICH file was
     * loaded first: a project `.candy-code/hooks.yaml` cannot disarm a hook the
     * user wrote in their home directory by reusing its name, in either
     * registration order.
     *
     * @throws \RuntimeException when the file exists and cannot be read
     * @throws \InvalidArgumentException when the file cannot be used, or when
     *         one of its hooks would displace an already-registered hook
     */
    public function loadFromFile(string $path): void
    {
        $this->loadEntries(HookConfig::loadFromFile($path), $path);
    }

    /**
     * {@see loadFromFile()} with the parse already done — same registration
     * contract, same refusals, $source only naming the file the entries came
     * from so the messages stay actionable.
     *
     * Split out for {@see \SugarCraft\Code\Cli\Bootstrap::hookFileEntries()},
     * which reads each hook file ONCE PER LAUNCH and replays the entries into
     * every hook manager it builds, so a file appearing or changing mid-session
     * cannot install shell into a chain the launch already vetted. Embedders
     * that just want "load my file" keep calling loadFromFile().
     *
     * @param array<array{name: string, event: string, matcher: string, command: string, description: string, disabled: bool, timeout: float, unattendedAsk: bool, type: string, url: string, headers: array<string, string>, allowedEnvVars: list<string>, prompt: string, model: string}> $configs
     *
     * @throws \InvalidArgumentException when an entry would displace an
     *         already-registered hook
     */
    public function loadEntries(array $configs, string $source): void
    {
        foreach ($configs as $config) {
            // `disabled: true` MEANS NOT IN THE CHAIN, and it means it by not
            // registering rather than by calling {@see HookRegistry::disable()}.
            // That registry method keys by NAME ALONE, across every event, so
            // routing a config file's disable through it would let an entry
            // named after a hook registered on a DIFFERENT event switch that
            // one off — a config file disarming a guard by naming it, which is
            // the hole {@see HookRegistry::isReserved()} and the
            // already-registered refusal below exist to close, re-opened by
            // the back door. The entry is still fully VALIDATED first (see
            // {@see HookConfig::parse()}), so `disabled: true` beside a
            // misspelled key or an uncompilable matcher still stops the launch.
            if ($config['disabled'] ?? false) {
                continue;
            }

            // The entry says which kind of hook it is, and
            // the kind decides the class. an earlier change added the third arm: a
            // `prompt` row builds a {@see PromptHook} on the launch's title
            // backend. All three builders read the SAME vetted row, and the
            // command and http arms hand their verdict to {@see
            // HookEnvelope} while the prompt arm reads the model's own ok/reason
            // reply, so an HTTP or prompt hook can be registered exactly where a
            // command hook was — including beside a built-in of the same name,
            // which the refusal below still stops.
            $hook = match ($config['type'] ?? HookConfig::TYPE_COMMAND) {
                HookConfig::TYPE_HTTP => HttpHook::fromConfig($config),
                HookConfig::TYPE_PROMPT => PromptHook::fromConfig($config, $this->promptBackend),
                // The command arm is the scoped one. When the
                // launch paired `hooks` into a jail the row is built through
                // withSandbox(); out of scope (null jail) it is the byte-for-byte
                // row this arm has always returned.
                default => $this->scriptSandbox === null
                    ? ScriptHook::fromConfig($config)
                    : ScriptHook::fromConfig($config)->withSandbox($this->scriptSandbox, $this->scriptSandboxRefusal),
            };
            $event = $hook->event()->value;
            $name = $hook->name();

            if ($this->registry->get($event, $name) !== null) {
                throw new \InvalidArgumentException(
                    "{$source}: a hook named '{$name}' is already registered for {$event}; "
                    . 'a hook file may add to the chain but may not replace what is already in it.',
                );
            }

            $this->registry->register($hook);
        }
    }

    /**
     * Register built-in hooks.
     *
     * The two guard built-ins are wired to a LAZY read of the permission mode
     * (owner ruling 2026-10-06: `bypass-permissions` is allow-all above their
     * heuristics). Lazy rather than a gate passed at construction: the gate
     * lands on this registry AFTER registerBuiltIns() — Bootstrap::hooks() and
     * EngineBackend::resolveHookManager() append {@see BuiltIn\PermissionGateHook}
     * last — and a mode switch REPLACES that hook with one on a new gate
     * object, so only a read through the registry at execute time can ever see
     * the mode the session actually holds. A manager whose chain has no gate
     * answers null, and null keeps every guard enforcing.
     */
    public function registerBuiltIns(): void
    {
        $modeReader = function (): ?PermissionMode {
            $gate = $this->registry->get(HookEvent::PreToolUse->value, BuiltIn\PermissionGateHook::NAME);

            return $gate instanceof BuiltIn\PermissionGateHook ? $gate->gate()->mode() : null;
        };

        $this->registry->register(new BuiltIn\ProtectFilesHook(null, null, $modeReader));
        $this->registry->register(new BuiltIn\ConfirmRemoveHook($modeReader));
        $this->registry->register(new BuiltIn\AuditHook());
    }

    /**
     * Register a custom hook.
     */
    public function register(HookInterface $hook): void
    {
        $this->registry->register($hook);
    }

    /**
     * Re-anchor the built-in guards' lazy mode read at THIS manager's
     * registry, and hand the policy guard a snapshot of the session's
     * remembered policy answers.
     *
     * {@see registerBuiltIns()} wires the mode reader as a closure bound to
     * the manager it was called on. {@see __clone()} clones the registry
     * while the hook OBJECTS ride along shared — and
     * {@see \SugarCraft\Code\Backend\EngineBackend::resolveHookManager()}
     * registers each turn's permission gate on the CLONE. Without this step a
     * guard on the turn's chain still reads the LAUNCH manager's registry:
     * every mode the session holds after that manager was built (a mode
     * switch, a per-turn gate) is invisible to it, so a bypass read at launch
     * keeps standing the guard down after the session stopped meaning it —
     * and the reverse keeps asking what bypass already waived. Same lazy
     * shape as the built-in wiring; only the registry it reads moves.
     *
     * RE-REGISTERS, NEVER RESURRECTS: a guard that is not in this chain (a
     * `withoutHooks()` turn, or a launch that skipped it) is left out — the
     * chain the caller built is the chain the caller keeps. Custom patterns
     * and existing grants survive because the rebind re-wraps the INSTALLED
     * instance through its own withers rather than constructing a fresh one.
     *
     * @param PolicyPathGrants|null $policyGrants the session's policy
     *        grants as this backend's turn sees them; null keeps whatever
     *        the installed guard already carries.
     */
    public function rebindBuiltInGuards(?PolicyPathGrants $policyGrants = null): void
    {
        $modeReader = $this->modeReader();

        $protect = $this->registry->get(HookEvent::PreToolUse->value, BuiltIn\ProtectFilesHook::NAME);
        if ($protect instanceof BuiltIn\ProtectFilesHook) {
            $rebound = $protect->withModeReader($modeReader);
            if ($policyGrants !== null) {
                $rebound = $rebound->withPolicyGrants($policyGrants);
            }
            $this->registry->register($rebound);
        }

        $remove = $this->registry->get(HookEvent::PreToolUse->value, 'confirm-rm');
        if ($remove instanceof BuiltIn\ConfirmRemoveHook) {
            $this->registry->register($remove->withModeReader($modeReader));
        }
    }

    /**
     * The lazy mode read {@see registerBuiltIns()} and
     * {@see rebindBuiltInGuards()} wire into the guard built-ins: a
     * permission mode straight from THIS manager's registry at execute time,
     * or null when the chain holds no gate (never stands a guard down).
     */
    private function modeReader(): \Closure
    {
        return function (): ?PermissionMode {
            $gate = $this->registry->get(HookEvent::PreToolUse->value, BuiltIn\PermissionGateHook::NAME);

            return $gate instanceof BuiltIn\PermissionGateHook ? $gate->gate()->mode() : null;
        };
    }

    /**
     * A {@see HookDispatcher} over THIS manager's registry — the same chain,
     * for the events dispatched outside a tool call: the team task events
     * (`TaskCreated`, `TaskCompleted`, `TeammateIdle`), which
     * {@see \SugarCraft\Code\Agents\TaskList} raises (roadmap 4.6-2).
     *
     * Shares the registry rather than copying it, so a hook registered after
     * this call — {@see \SugarCraft\Code\Cli\Bootstrap::hooks()} appends the
     * permission gate last — is part of what the dispatcher scans, and a
     * disabled hook stays disabled on both paths.
     */
    public function dispatcher(): HookDispatcher
    {
        return new HookDispatcher($this->registry);
    }

    /**
     * Hand this launch's session dispatcher to its workflow engine — the TUI
     * seat wires this right after the workspace closes, so `/workflow run`
     * announces stage lifecycle through the same built-ins, user script hooks
     * and permission gate the turn path rides. The dispatcher Shares the
     * registry ({@see dispatcher()}), so hooks registered later are visible
     * to the engine too.
     *
     * The CLI verb seat deliberately never calls this: a headless run keeps
     * the engine's null=unarmed contract byte-for-byte. Null and any non-
     * concrete engine — a test double of {@see WorkflowEngineInterface} —
     * read the guard and return silently; the guard IS the contract for
     * those callers, not a courtesy.
     */
    public function armWorkflow(?WorkflowEngineInterface $engine): void
    {
        if (!$engine instanceof WorkflowEngine) {
            return;
        }

        $engine->bindHookDispatcher($this->dispatcher());
    }

    /**
     * The hook registered for $event under $name, or null.
     *
     * A reader rather than an exposed registry, so a caller can find the one
     * hook it needs — {@see \SugarCraft\Code\Chat} recovering the launch's
     * {@see BuiltIn\PermissionGateHook} to carry its gate across a provider
     * switch — without gaining the ability to re-key the chain from outside.
     */
    public function hook(string $event, string $name): ?HookInterface
    {
        return $this->registry->get($event, $name);
    }

    /**
     * The read-only view `/hooks` renders (roadmap VIS-3a): every chain entry
     * as the registry's own value copies, plus the matchers this process could
     * not evaluate — the fail-open ledger {@see HookRegistry::matcherFailures()}
     * keeps, surfaced here so the panel is the place a user learns their
     * pathological matcher was widened. Nothing in either half can execute a
     * hook or re-key the chain.
     *
     * @return array{hooks: array<string, list<array{name: string, matcher: string, disabled: bool, builtIn: bool}>>, matcherFailures: array<string, string>}
     */
    public function inspect(): array
    {
        return [
            'hooks' => $this->registry->all(),
            'matcherFailures' => $this->registry->matcherFailures(),
        ];
    }

    /**
     * Pre-tool-use hook execution.
     *
     * A HookResult::ask() decision is passed through verbatim, not collapsed
     * into allow/deny: only the caller owns the UI that can answer it. Until
     * the blocking permission-request flow lands, Runtime's gate treats ASK as
     * not-permitted (HookResult::permitsExecution() is false for it), so an
     * unanswered ASK fails closed rather than running the tool.
     */
    public function preToolUse(HookContext $context): HookResult
    {
        // FAIL-CLOSED ON A THROW, like postToolUse(): a hook that throws has
        // vetted nothing, so the call is refused with a named DENY
        // (`hook failed: <class>: <message>`, refusedBy = the hook) and the
        // user turn continues with that refusal as the tool result, instead of
        // the exception escaping the gate and killing the turn.
        // Timed for a delegated run's `hook` phase ({@see HookClock}).
        return HookClock::measure(fn (): HookResult => $this->noteHalt($this->registry->executeHooks(HookEvent::PreToolUse->value, $context, failClosedOnThrow: true)));
    }

    /**
     * The first verdict {@see preToolUse()} or {@see postToolUse()} returned
     * that asked the run to stop — a script hook's JSON `"continue": false`
     * ({@see HookResult::haltsTurn}) — or null when none has.
     *
     * The verdict itself already refused the call it was raised on; this is
     * how the turn loop that owns the chain learns the hook wanted MORE than
     * that ({@see \SugarCraft\Code\Backend\EngineBackend::runTurn()} ends the
     * turn at the step boundary and shows the stop reason). Recorded here,
     * beside the chain, because both tool gates run through this manager in
     * the turn's own process ({@see \SugarCraft\Code\Runtime}'s gate and
     * settle run in the parent of any forked tool child), so no other seam
     * sees every verdict. First one wins: it is the reason the run stopped.
     */
    public function turnHalt(): ?HookResult
    {
        return $this->turnHalt;
    }

    private function noteHalt(HookResult $result): HookResult
    {
        if ($this->turnHalt === null && $result->haltsTurn()) {
            $this->turnHalt = $result;
        }

        return $result;
    }

    /**
     * Turn an answered ASK into a settled ALLOW or DENY.
     *
     * ASK is the one action that cannot settle itself: the PreToolUse gate
     * returns it, the UI puts the question to the user, and the answer comes
     * back here. This lives on HookManager rather than HookResult because a
     * HookResult is a readonly value with no notion of a user or a session.
     *
     * An {@see ApprovalVerdict} settles the same way as its
     * `permits()` bit, and a refusing verdict's feedback — a user's note, or
     * the reason nobody could answer — is appended to the hook's question
     * ({@see ApprovalVerdict::denialMessage()}) rather than replacing it, so
     * the model reads both what was asked and what came back. The `bool`
     * form is unchanged for every existing caller.
     *
     * @param HookResult $ask the ASK decision preToolUse() returned
     * @param bool|ApprovalVerdict $approved true (or a permitting verdict) when
     *                         the user permitted the call
     * @param string $feedback optional "reject with feedback" text that
     *                         replaces the hook's own prompt in the settled
     *                         result's message; ignored for a verdict, which
     *                         carries its own
     * @throws \InvalidArgumentException when $ask is not an ASK — an already
     *         settled decision must not be re-resolved, since doing so is a
     *         path from DENY to ALLOW
     */
    public function resolveAsk(HookResult $ask, bool|ApprovalVerdict $approved, string $feedback = ''): HookResult
    {
        if (!$ask->isAsk()) {
            throw new \InvalidArgumentException(
                "Cannot resolve a '{$ask->action}' hook result: only an ask awaits a user decision.",
            );
        }

        if ($approved instanceof ApprovalVerdict) {
            $feedback = $approved->permits() ? '' : $approved->denialMessage($ask->message);
            $approved = $approved->permits();
        }

        $message = $feedback !== '' ? $feedback : $ask->message;

        // The chain's collected `additionalContext` (see
        // {@see HookRegistry::executeHooks()}) travels with the settled verdict
        // through EVERY arm — deny, allow and modify alike — or approving an ASK
        // would silently drop the model-visible note the chain gathered before it
        // raised the question. This is the last of the four internal rebuild
        // points; the field is produced upstream and consumed downstream, and a
        // drop here (the settled verdict a real run returns to Runtime/Chat) is
        // the one that would make the whole slice dead in practice.
        if (!$approved) {
            return HookResult::deny($message, $ask->additionalContext);
        }

        // An ASK raised over a call an earlier hook already REWROTE settles as
        // that rewrite, not as a bare allow: the question was put about the
        // rewritten arguments ({@see HookRegistry::executeHooks()} re-scans
        // against them), so dropping the rewrite here would run the originals
        // the user was never asked about.
        return $ask->modifiedInput === null
            ? HookResult::allow($message, $ask->additionalContext)
            : HookResult::modify($ask->modifiedInput, $message, $ask->additionalContext);
    }

    /**
     * Post-tool-use hook execution.
     *
     * FAIL-CLOSED ON A THROW. The call has already run, so a hook
     * that throws cannot unwind anything — but it has vetted nothing, and the
     * hooks queued behind it never ran. It is reported as a DENY naming the
     * hook that threw, which both tool paths turn into withheld output, exactly
     * as they treat a hook that timed out. It used to escape to the caller,
     * which noted it next to the output and showed the model every byte the
     * rest of the chain would have judged.
     *
     * The audit hook runs LAST in this chain (see
     * {@see HookRegistry::findMatches()}), so a refusal or a throw reaches the
     * caller before it has logged an excerpt of the refused output.
     */
    public function postToolUse(HookContext $context): HookResult
    {
        return HookClock::measure(fn (): HookResult => $this->noteHalt($this->registry->executeHooks(HookEvent::PostToolUse->value, $context, failClosedOnThrow: true)));
    }

    /**
     * Session-start hook execution (P7.S2).
     *
     * Anthropic fires `SessionStart` at the "start of conversation, before the
     * first prompt" — insertion-point table, prompt_expand.md §4.12 (Anthropic
     * hooks documentation, external-verified 2026-09-05) — and it is one of only
     * three events whose plain stdout reaches the model at all. Before this
     * method existed the event PARSED and REGISTERED and was then never
     * dispatched: {@see HookConfig::parse()} accepted the name, {@see HookRegistry}
     * put the hook in its `SessionStart` bucket, and the hook sat there silent.
     *
     * WHY THE CONTEXT IS TOOL-SHAPED, i.e. why a session event arrives in a value
     * whose fields are named `toolName`/`toolInput`/`toolOutput`: {@see HookContext}
     * is the shared readonly value every hook in the tree already reads, and the
     * script protocol already feeds it (`ScriptHook` hands the child
     * `CRUSH_TOOL_NAME`/`CRUSH_TOOL_INPUT` and nothing else — there is no stdin
     * payload). Adding `prompt`/`source` fields would ripple through the value's
     * three withers and every construction site for no reach a smuggled field does
     * not already give. So {@see \SugarCraft\Code\Chat} packs the real payload the
     * same way {@see \SugarCraft\Code\Chat::gateToolCall()} always has:
     *
     * - `toolName` carries the EVENT NAME as a sentinel, because that slot is what
     *   a hook's matcher is actually tested against
     *   ({@see HookRegistry::findMatches()}) — for these two events the matcher is
     *   the event itself.
     * - `toolInput` carries a JSON object: `{"prompt": "<opening text>",
     *   "source": "startup"}`.
     * - `model`/`provider` are EMPTY, per the `gateToolCall()` precedent — Chat has
     *   no model/provider identity to report at this seam, and guessing would be
     *   worse than reporting nothing.
     *
     * A DENY here does not stop the session: `HookEvent::stderrToUserOnly()` says
     * this event's block output is operator-facing, so the caller discards the note
     * and surfaces the reason.
     */
    public function sessionStart(HookContext $context): HookResult
    {
        return $this->registry->executeHooks(HookEvent::SessionStart->value, $context);
    }

    /**
     * User-prompt-submit hook execution (P7.S2).
     *
     * Anthropic fires `UserPromptSubmit` "alongside the submitted prompt"
     * (prompt_expand.md §4.12, external-verified 2026-09-05) and a block there
     * DISCARDS the prompt itself — that is what `HookEvent::discardsOnBlock()`
     * declares, and it is the caller's decision to act on, not this method's: the
     * verdict passes through verbatim exactly as {@see preToolUse()} passes an ASK
     * through rather than collapsing it.
     *
     * Context smuggling is as described on {@see self::sessionStart()} —
     * `toolName` = the `'UserPromptSubmit'` sentinel, `toolInput` = JSON
     * `{"prompt": "<submitted text>"}`, `model`/`provider` empty.
     */
    public function userPromptSubmit(HookContext $context): HookResult
    {
        return $this->registry->executeHooks(HookEvent::UserPromptSubmit->value, $context);
    }

    /**
     * Pre-compaction hook execution (roadmap 2.12).
     *
     * Context smuggling follows {@see self::sessionStart()}: `toolName` is the
     * `'PreCompact'` sentinel the matcher tests, `toolInput` is JSON
     * `{"trigger": "manual"|"auto", "custom_instructions": "<the /compact focus>"}`
     * (Claude Code's field names), `model`/`provider` are empty. A verdict that
     * does not permit is the caller's cue to SKIP the compaction; the verdict is
     * passed through verbatim, as every turn event's is.
     */
    public function preCompact(HookContext $context): HookResult
    {
        return $this->registry->executeHooks(HookEvent::PreCompact->value, $context);
    }

    /**
     * Post-compaction hook execution (roadmap 2.12): `toolInput` is JSON
     * `{"trigger": …, "compact_summary": "<the state summary the model now reads>"}`.
     * Observe-only — the compaction has already been applied, so the caller
     * reports a refusal and changes nothing.
     */
    public function postCompact(HookContext $context): HookResult
    {
        return $this->registry->executeHooks(HookEvent::PostCompact->value, $context);
    }

    /**
     * Stop hook execution : the agent answered without calling a
     * tool and is about to end its turn.
     *
     * Context smuggling follows {@see self::sessionStart()}: `toolName` is the
     * `'Stop'` sentinel the matcher tests, `toolInput` is JSON
     * `{"stop_hook_active": bool, "last_assistant_message": "<the answer>"}`
     * (Claude Code's field names; `stop_hook_active` is true once a Stop
     * refusal has already kept this turn going, so a hook can let go).
     *
     * A verdict that does not permit KEEPS THE TURN GOING: its reason goes
     * back to the agent as a new prompt, at most
     * {@see MAX_STOP_CONTINUATIONS} times a turn. A `"continue": false`
     * verdict ({@see HookResult::haltsTurn()}) ends it and shows the stop
     * reason. Both are the caller's to act on
     * ({@see \SugarCraft\Code\Backend\EngineBackend::runTurn()}); the verdict
     * passes through verbatim.
     *
     * FAIL-CLOSED ON A THROW, as {@see postToolUse()} is: a hook that throws
     * is reported as a refusal naming it rather than escaping into the turn
     * loop, whose step budget and continuation cap bound what it can cost.
     *
     * $beat, when given, is the turn's throttled "still alive" beat, handed
     * to the chain as {@see HookContext::$heartbeat}: the chain runs in the
     * turn's own process, which sends its parent nothing while a hook works,
     * so a long hook ({@see BuiltIn\AutoTestHook}'s test run) beats through
     * it instead of being cut short to fit inside the turn's idle ceiling.
     *
     * @param (\Closure(): void)|null $beat
     */
    public function stop(HookContext $context, ?\Closure $beat = null): HookResult
    {
        return $this->registry->executeHooks(HookEvent::Stop->value, $beat !== null ? $context->withHeartbeat($beat) : $context, failClosedOnThrow: true);
    }

    /**
     * SubagentStop hook execution : a delegated run — a `Task`
     * sub-agent, or an agent a workflow stage runs ({@see runAsSubagent()}) —
     * answered without calling a tool and is about to end. Same verdict
     * contract as {@see stop()}, applied to the SUB-AGENT's turn: a refusal
     * keeps it working, `"continue": false` ends it with the stop reason in
     * its report. `toolInput` adds `agent_id` and `agent_type` to
     * {@see stop()}'s fields.
     */
    public function subagentStop(HookContext $context): HookResult
    {
        return $this->registry->executeHooks(HookEvent::SubagentStop->value, $context, failClosedOnThrow: true);
    }

    /**
     * SessionEnd hook execution : the process is about to exit —
     * once, after the TUI's program loop returns (`bin/candy-code`) or after
     * a `-p` run's answer is printed
     * ({@see \SugarCraft\Code\Cli\NonInteractive::fireSessionEnd()}).
     * `toolInput` is JSON `{"reason": …}` in Claude Code's vocabulary
     * (`prompt_input_exit` for the TUI, `other` for `-p` and for a TUI an
     * error ended).
     *
     * Observe-only: nothing is left to stop, so a refusal's reason reaches
     * the operator only (on stderr), and a hook that throws is reported the
     * same way instead of failing the exit.
     */
    public function sessionEnd(HookContext $context): HookResult
    {
        return $this->registry->executeHooks(HookEvent::SessionEnd->value, $context, failClosedOnThrow: true);
    }

    /**
     * The line a turn ended by a hook's `"continue": false` closes its reply
     * with: the hook's `stopReason` (its operator-facing reason), else the
     * refusal it carried, and the hook's name when the registry recorded one
     * ({@see HookResult::refusingHook()} — never the hook's own say-so).
     */
    public static function stopNotice(HookResult $halt): string
    {
        $reason = trim($halt->stopReason !== '' ? $halt->stopReason : $halt->message);
        $hook = $halt->refusingHook();

        return sprintf(
            '[turn stopped by %s%s]',
            $hook === null ? 'a hook' : sprintf('hook "%s"', self::displayName($hook)),
            $reason === '' ? '' : ': ' . $reason,
        );
    }

    /**
     * The prompt a `Stop` / `SubagentStop` refusal sends back to the agent
     * : the hook's reason, said to be the hook's and not the
     * user's, so the model knows why it is asked to carry on.
     */
    public static function stopFeedback(HookResult $verdict, HookEvent $event): string
    {
        $reason = trim($verdict->message);
        $hook = $verdict->refusingHook();

        return sprintf(
            '%s hook%s did not let you finish yet%s',
            $event->value,
            $hook === null ? '' : sprintf(' "%s"', self::displayName($hook)),
            $reason === '' ? '. Continue the task.' : ': ' . $reason,
        );
    }

    /**
     * A hook's name as model- and operator-visible text: a YAML entry without
     * `name:` is named after its whole `command`, so it is clipped and has its
     * control characters blanked, as {@see HookResult::withheldNotice()} does.
     */
    public static function displayName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', mb_scrub($name, 'UTF-8'));

        return mb_strlen($name) <= HookResult::MAX_NAMED_HOOK_CHARS
            ? $name
            : mb_substr($name, 0, HookResult::MAX_NAMED_HOOK_CHARS) . '…';
    }

    /**
     * The tool-shaped context a non-tool event is dispatched with — see
     * {@see self::sessionStart()} for why: `toolName` is the event's name (the
     * slot a matcher is tested against) and `toolInput` is $payload as JSON.
     *
     * @param array<string, mixed> $payload
     */
    public static function eventContext(
        HookEvent $event,
        array $payload,
        string $sessionId,
        string $projectRoot,
        string $model = '',
        string $provider = '',
    ): HookContext {
        return new HookContext(
            sessionId: $sessionId,
            toolName: $event->value,
            toolArgs: $payload,
            toolInput: (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            toolOutput: '',
            model: $model,
            provider: $provider,
            projectRoot: $projectRoot,
        );
    }

    /**
     * Run $run as a DELEGATED run, so a turn it drives ends on `SubagentStop`
     * Rather than `Stop`.
     *
     * WHY A SCOPE AND NOT A FLAG ON THE ENGINE: a `Task` sub-agent's engine
     * already carries its grant, which is how
     * {@see \SugarCraft\Code\Backend\EngineBackend::runTurn()} tells it
     * apart; an agent a workflow stage runs
     * ({@see \SugarCraft\Code\Agents\EngineExecutor}) is handed the session's
     * own engine and carries nothing that says it is delegated. The run is
     * synchronous in the code that calls this, so it is scoped to the call.
     *
     * Keyed by FIBER, because a streamed stage run suspends its fiber
     * mid-run ({@see \SugarCraft\Code\Agents\EngineExecutor::executeStream()})
     * and whatever runs while it is suspended — the session's own next turn
     * on a host without a forked turn child — is not the delegated run and
     * must still end on `Stop`.
     *
     * @template T
     * @param \Closure(): T $run
     * @return T
     */
    public static function runAsSubagent(string $agentId, string $agentType, \Closure $run): mixed
    {
        $frame = ['agent_id' => $agentId, 'agent_type' => $agentType];
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$subagentOutsideFibers[] = $frame;
        } else {
            self::$subagentFibers ??= new \WeakMap();
            self::$subagentFibers[$fiber] = [...(self::$subagentFibers[$fiber] ?? []), $frame];
        }

        try {
            return $run();
        } finally {
            if ($fiber === null) {
                array_pop(self::$subagentOutsideFibers);
            } else {
                $frames = self::$subagentFibers[$fiber] ?? [];
                array_pop($frames);
                if ($frames === []) {
                    unset(self::$subagentFibers[$fiber]);
                } else {
                    self::$subagentFibers[$fiber] = $frames;
                }
            }
        }
    }

    /**
     * The innermost delegated run the current fiber is inside
     * ({@see runAsSubagent()}), or null.
     *
     * @return array{agent_id: string, agent_type: string}|null
     */
    public static function currentSubagent(): ?array
    {
        $fiber = \Fiber::getCurrent();
        $frames = $fiber === null ? self::$subagentOutsideFibers : (self::$subagentFibers[$fiber] ?? []);

        return $frames === [] ? null : $frames[array_key_last($frames)];
    }

    /**
     * True when at least one enabled hook that would run for $event against
     * $matchSubject executes OUT OF PROCESS ({@see BoundedHookInterface}, i.e. a
     * {@see ScriptHook}) — the hooks whose run is a blocking `proc_open()` drain
     * of up to {@see ScriptHook::DEFAULT_TIMEOUT_SECONDS}.
     *
     * WHY A QUERY RATHER THAN AN ASYNC TWIN OF {@see userPromptSubmit()}: the
     * caller that needs it ({@see \SugarCraft\Code\Chat}, audit 15b-04) runs
     * the chain in a forked child so the TUI keeps painting while a script
     * hook works, and a fork is only the right trade when something in the
     * chain actually leaves the process. A chain of hand-written PHP hooks runs
     * in-process exactly as before — forking it would run each hook in a copy
     * of memory and silently drop whatever state it keeps — so the caller needs
     * to ask first, and the answer belongs here beside the registry it reads.
     *
     * Read through {@see HookRegistry::findMatches()}, the same selection
     * {@see HookRegistry::executeHooks()} runs, so "would fork" and "would run"
     * cannot disagree about a disabled hook or a matcher.
     */
    public function runsOutOfProcess(HookEvent $event, string $matchSubject): bool
    {
        foreach ($this->registry->findMatches($event->value, $matchSubject) as $hook) {
            if ($hook instanceof BoundedHookInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when at least one enabled hook would run for $event against
     * $matchSubject — the same {@see HookRegistry::findMatches()} selection
     * {@see runsOutOfProcess()} reads. A caller that must take a slower route
     * only when something is actually wired ({@see \SugarCraft\Code\Chat}'s
     * compaction gate, roadmap 2.12) asks this first, so an unhooked session's
     * path is unchanged.
     */
    public function hasHooksFor(HookEvent $event, string $matchSubject): bool
    {
        return $this->registry->findMatches($event->value, $matchSubject) !== [];
    }

    /**
     * What the built-in guards of the chain would answer to a call that has not
     * been made, or null when a hook would see it that cannot be asked ahead
     * of time: a script, a request or a model call has effects of its own.
     *
     * The permission gate's hook is left out, because running it moves the
     * gate's counters and may pay for a review; the caller asks the gate
     * itself ({@see \SugarCraft\Code\Permissions\PermissionGate::foresee()}).
     * A hook that would rewrite the call refuses it here: what was judged is
     * then not what would run.
     */
    public function foresee(HookContext $context): ?PermissionDecision
    {
        $matches = $this->registry->findMatches(HookEvent::PreToolUse->value, $context->toolName, $context->toolArgs);
        foreach ($matches as $hook) {
            if ($hook instanceof BoundedHookInterface || $hook instanceof PromptHook) {
                return null;
            }
        }

        $decision = PermissionDecision::Allow;
        foreach ($matches as $hook) {
            if ($hook instanceof BuiltIn\PermissionGateHook) {
                continue;
            }
            try {
                $result = $hook->execute($context);
            } catch (\Throwable) {
                return PermissionDecision::Deny;
            }
            if ($result->isAsk()) {
                $decision = PermissionDecision::Ask;
            } elseif (!$result->permitsExecution() || $result->isModified()) {
                return PermissionDecision::Deny;
            }
        }

        return $decision;
    }

    /**
     * Apply hooks to a tool call input.
     */
    public function applyPreHooks(
        string $toolName,
        string $input,
        HookContext $baseContext,
    ): HookResult {
        $context = $baseContext->withToolInput($input);
        return $this->preToolUse($context);
    }
}
