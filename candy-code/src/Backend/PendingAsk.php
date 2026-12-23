<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\ServeProtocol\Protocol;

/**
 * The reply handle for one open ASK raised inside a running turn (Appendix O
 * §5.1, decision D1) — what a {@see \SugarCraft\Code\Events\PermissionAsked}
 * hands its receiver so a LATER answer can reach the process that is blocked
 * on the question.
 *
 * Deliberately not immutable, and the one class in this namespace that is
 * not: it is a handle onto a single settle-once fact, in the same family as
 * React's `Deferred`. The question's description is public `readonly`; the
 * settlement is private and moves exactly once, from open to replied or to
 * cancelled. Every later {@see reply()} or {@see cancel()} is a no-op that
 * answers false, which is what makes "the turn was torn down while the modal
 * was open, then the user pressed y" harmless — no frame is written to a
 * socket that is already closed, and nothing throws into the UI.
 *
 * WHO SETTLES IT. The `$settle` closure belongs to whoever raised the ask:
 * {@see EngineBackend::completeInteractive()}'s parent writes the
 * `ask_reply` frame and re-arms the idle ceiling, the pcntl-less fallback
 * just records the answer for the in-process approver to read. This class
 * only guarantees the closure is called once, with the clipped note.
 */
final class PendingAsk
{
    /** How {@see source()} names a question the tool put itself. */
    public const TOOL_SOURCE_PREFIX = 'tool:';

    /** How {@see source()} names a question the permission gate put alone. */
    public const GATE_SOURCE = 'gate';

    /**
     * The most subjects one policy frame list may carry. A longer list is
     * refused whole, never truncated: a cut list would be judged covered
     * over the subjects it kept.
     */
    public const MAX_POLICY_SUBJECTS = 64;

    /** The tools whose call IS a question to the user (roadmap 5.7-2). */
    public const QUESTION_TOOLS = [AskUserTool::NAME, PlanExitTool::NAME];

    /**
     * How long a question stays answerable, in seconds, measured at CONSUME
     * time by {@see hasExpired()} — no timer watches the clock. This is the
     * authoritative floor code-chat §11.6 and §2.5 promise ("expires at 30
     * min; a late approval cannot restart the cancelled turn"); the serve
     * feed's `askTimeoutSeconds` ceiling is the best-effort surface of the
     * same posture (loop-bound, default 0 = never, gone on restart), while
     * this stamp travels with the ask and survives every restart. The
     * candy-discord bridge's `approvals.ttlMinutes` default (30) is the
     * co-TTL on the card side: the card retires its UI at the same horizon
     * this refuses the answer; change one and the other must move with it.
     * Both bridge bundles now READ this constant when arming their card
     * timers and self-clamp a longer configured ttlMinutes to it (a loud
     * `approval_ttl_clamped` log names both numbers), so the pair cannot
     * silently diverge upward; this sentence still pins the default. The
     * shape mirrors candy-discord's
     * PairingCodes: lazy stamp-compare, expiry AT equality, and a row with
     * no stamp ages closed ({@see hasExpired()}). An aged question is never
     * honored silently: {@see \SugarCraft\Code\Protocol\Methods\PermissionMethods::respond()}
     * refuses it loudly, and `permission.pending` never presents it.
     */
    public const EXPIRY_SECONDS = Protocol::ASK_EXPIRY_SECONDS;

    private ?PermissionResolved $resolution = null;

    private ?\SugarCraft\Code\Permissions\AskOrigin $attributed = null;

    /** {@see raisedFor()} */
    private ?string $principalId = null;

    /** {@see keepOnServer()} */
    private bool $keptOnServer = false;

    /**
     * @param array<string, mixed>                  $arguments   the call's arguments AFTER any
     *                                                           hook rewrite — what will run
     * @param list<string>                          $suggestions the {@see PermissionReply} values on offer
     * @param array<string, string>                 $alwaysScope what an `always` would cover
     *                                                           (`tool`, `pattern` in words,
     *                                                           and `saves` when a rule can
     *                                                           be saved for it);
     *                                                           empty when `always` is not on offer
     * @param \Closure(PermissionResolved): void     $settle
     * @param ?\SugarCraft\Code\Permissions\AskOrigin $origin the delegated run that asked
     *                                                           (roadmap P-E2), when the
     *                                                           process that put the question
     *                                                           knew it; display only
     */
    public function __construct(
        public readonly string $askId,
        public readonly string $toolCallId,
        public readonly string $tool,
        public readonly array $arguments,
        public readonly string $reason,
        public readonly string $source,
        public readonly string $mode,
        public readonly array $suggestions,
        public readonly array $alwaysScope,
        private readonly \Closure $settle,
        public readonly ?\SugarCraft\Code\Permissions\AskOrigin $origin = null,
        /**
         * Why this question is put every time and `always` cannot remember it
         * (a hook asked, or the gate flagged a security finding), for the
         * modal's "this always asks (…)" line; '' when `always` is offered,
         * or for the model's own questions ({@see question()}).
         */
        public readonly string $alwaysAsks = '',
        /**
         * The server-computed unified diff of the proposed call
         * ({@see \SugarCraft\Code\Permissions\AskDiffPreview}) — confined to the
         * session root, capped, and ABSENT (null) when the call has no
         * previewable outcome or the root cannot be established. Unlike the
         * client's snippet-minted preview, its `@@` headers carry real file
         * line numbers. Display only — replying never consults it.
         */
        public readonly ?string $diff = null,
        /**
         * Second-resolution mint stamp written by {@see describe()} and
         * carried through {@see fromFrame()}; null only on a hand-built
         * handle (test twins) or a frame with no valid stamp — and a
         * missing stamp is treated as ALREADY AGED (fail-closed toward
         * refusal, the PairingCodes `expiresAt ?? 0` law), never as fresh.
         */
        public readonly ?int $askedAt = null,
        /**
         * The subjects a protect-files policy question is ABOUT, as canonical
         * absolute paths: `['files' => list<string>, 'dirs' => list<string>,
         * 'globs' => list<string>]` — `globs` holding the directory of each
         * wildcard subject, which only a directory grant over it answers.
         * Present only for the policy class ({@see HookResult::isPolicyRememberable()}),
         * and only after {@see fromFrame()} has validated every entry as an
         * absolute path; `files` is empty when the question maps only to
         * globs, which no frame-side answer may auto-allow. The answers are
         * session-scoped grants over these paths — never written to disk.
         *
         * @var ?array{files: list<string>, dirs: list<string>, globs?: list<string>}
         */
        public readonly ?array $policyScope = null,
    ) {
    }

    /**
     * The D1 ask id: the first 16 hex digits of a hash over the call's id,
     * tool and (rewritten) arguments.
     *
     * Content-derived rather than a counter so that both ends — and, later, a
     * server client replaying the event log — name the same question the same
     * way without sharing any state. The arguments are part of it because the
     * id has to change when a hook rewrite changes what is being asked about.
     *
     * @param array<string, mixed> $arguments
     */
    public static function askId(string $toolCallId, string $tool, array $arguments): string
    {
        return substr(hash('sha256', serialize([$toolCallId, $tool, $arguments])), 0, 16);
    }

    /**
     * The `ask` frame for $call, which {@see \SugarCraft\Code\Runtime::settleAsk()}
     * has ALREADY rebuilt with the question's rewrite applied — so the
     * arguments here are what will execute, never the model's proposal.
     *
     * `always` is offered only for a question the permission gate asked
     * alone, or for a protect-files policy question the session grants can
     * answer: the gate-alone case is the same question for the same call
     * ({@see HookResult::askedOnlyBy()} on why a user hook's "confirm
     * before touching prod" must be put every time), and exactly the rule
     * {@see PermissionReply::Always} already documents; the policy case
     * means `always` for THIS FILE only — a session-scoped grant over the
     * canonical subjects carried in the frame's `policyScope`, never
     * written to disk ({@see HookResult::isPolicyRememberable()}).
     *
     * @return array<string, mixed>
     */
    public static function describe(ToolCall $call, HookResult $ask, string $mode, ?string $projectRoot = null): array
    {
        $gateOnly = $ask->isRememberable();
        $policyScope = $ask->isPolicyRememberable() ? $ask->policyScope : null;
        $scope = $gateOnly ? self::alwaysScopeOf($call->name(), $call->arguments(), $projectRoot) : [];
        $alwaysAsks = $gateOnly || $policyScope !== null ? '' : self::alwaysAsksReason($call->name(), $ask);

        return [
            'kind' => ChildChannel::ASK,
            'askId' => self::askId($call->id(), $call->name(), $call->arguments()),
            'toolCallId' => $call->id(),
            'tool' => $call->name(),
            'arguments' => $call->arguments(),
            'reason' => $ask->message,
            'source' => self::source($call, $ask),
            'mode' => $mode,
            'suggestions' => $gateOnly || $policyScope !== null
                ? [PermissionReply::Once->value, PermissionReply::Always->value, PermissionReply::Reject->value]
                : [PermissionReply::Once->value, PermissionReply::Reject->value],
            'alwaysScope' => $scope,
            // P1 core: the consume-time expiry stamp (EXPIRY_SECONDS),
            // minted where the question is born so it travels every path
            // the frame takes — parent, relayed child, serialized log.
            'askedAt' => \time(),
            // P-E2: which delegated run asked, when this process was told
            // (a relayed member's question); absent for the turn's own.
        ] + ($alwaysAsks === '' ? [] : ['alwaysAsks' => $alwaysAsks])
            + (($origin = \SugarCraft\Code\Permissions\AskOrigin::current()) === null ? [] : ['origin' => $origin->toArray()])
            // The diff of what will run, computed here against the
            // real files — absent (the key, not a null value) when there is no
            // previewable outcome.
            + (($diff = \SugarCraft\Code\Permissions\AskDiffPreview::for($call->name(), $call->arguments(), $projectRoot)) === null ? [] : ['diff' => $diff])
            // The canonical subjects this policy question is ABOUT, so every
            // client (and the parent relaying a child's question) can answer
            // it with a session grant over exactly those paths. Absent for
            // every other question.
            + ($policyScope === null ? [] : [
                'policyScope' => ['files' => $policyScope->files(), 'dirs' => $policyScope->roots(), 'globs' => $policyScope->globs()],
            ]);
    }

    /**
     * What `always` will remember, for a client to show (the web card's
     * label) — the same text the TUI's `a` row names, in words where the
     * grant is no pattern: this exact call, or every call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string>
     */
    public static function alwaysScopeOf(string $tool, array $arguments, ?string $projectRoot): array
    {
        $scope = ['tool' => $tool, 'pattern' => \SugarCraft\Code\Permissions\SessionPermissionMemo::scopeOf($tool, $arguments, $projectRoot)];
        // Named only when a saved rule can say it: without this there is
        // nothing for "Always (save)" to save, so it is not offered.
        if (\SugarCraft\Code\Permissions\SessionPermissionMemo::savablePatterns($tool, $arguments, $projectRoot) !== []) {
            $scope['saves'] = $scope['pattern'];
        }
        // Both what an editor starts from and the word that a narrower scope
        // will be read ({@see PermissionResolved::$pattern}).
        $edit = \SugarCraft\Code\Permissions\OfferedScope::of($tool, $arguments, $projectRoot)->narrowable();
        if ($edit !== null) {
            $scope['edit'] = $edit;
        }

        return $scope;
    }

    /**
     * Why a question `always` cannot remember is put every time, in words
     * for the modal — '' for the model's own questions, which say what they
     * are themselves.
     */
    public static function alwaysAsksReason(string $tool, HookResult $ask): string
    {
        if ($ask->askEveryTime !== null) {
            return $ask->askEveryTime;
        }

        // The policy hook asked, but the command names its paths in a shape
        // no grant could stand behind — a substitution, a variable, a word we
        // cannot canonicalise. Say what is unmappable instead of naming the
        // hook, which has an answer for every question it CAN map.
        if ($ask->policyScope === null
            && \in_array(ProtectFilesHook::NAME, $ask->askedBy, true)
            && \array_diff($ask->askedBy, [ProtectFilesHook::NAME, PermissionGateHook::NAME]) === []) {
            return \SugarCraft\Code\Lang::t('chat.permission.always_asks.unmappable');
        }

        $hooks = array_values(array_diff($ask->askedBy, [PermissionGateHook::NAME]));
        if ($hooks !== []) {
            return \SugarCraft\Code\Lang::t('chat.permission.always_asks.hook', ['hooks' => implode(', ', $hooks)]);
        }

        return in_array($tool, self::QUESTION_TOOLS, true) ? '' : \SugarCraft\Code\Lang::t('chat.permission.always_asks.unattributed');
    }

    /**
     * Who put the question: `gate` for the permission gate alone,
     * `hook:<names>` when hooks asked, and `tool:<name>` for an ask no hook
     * raised — the call's own question, which is what `AskUser` and `PlanExit`
     * put through {@see \SugarCraft\Code\Tools\RelaysPermissionAsks}
     * (roadmap 5.7-2). That last one used to read `hook:unknown`, naming a
     * hook that did not exist.
     */
    public static function source(ToolCall $call, HookResult $ask): string
    {
        if ($ask->askedOnlyBy(PermissionGateHook::NAME)) {
            return self::GATE_SOURCE;
        }

        return $ask->askedBy === []
            ? self::TOOL_SOURCE_PREFIX . $call->name()
            : 'hook:' . implode(',', $ask->askedBy);
    }

    /**
     * The question tool whose own question this is — `AskUser` or `PlanExit`
     * — or null for a permission question about a call. Read off the
     * {@see source()} the asking process wrote, so a hook's ask about an
     * `AskUser` call stays a permission question.
     */
    public function question(): ?string
    {
        return \in_array($this->tool, self::QUESTION_TOOLS, true) && $this->source === self::TOOL_SOURCE_PREFIX . $this->tool
            ? $this->tool
            : null;
    }

    /**
     * The choices an `AskUser` question offers, in order (option 1 is the
     * recommended one), at most {@see AskUserTool::MAX_OPTIONS}: what the
     * session protocol carries. Empty for any other ask, or one whose
     * arguments carry none.
     *
     * @return list<string>
     */
    public function choices(): array
    {
        return \array_slice($this->offered(), 0, AskUserTool::MAX_OPTIONS);
    }

    /**
     * Every choice the question offers, in order. The `AskUser` tool refuses
     * more than {@see AskUserTool::MAX_OPTIONS}, but an MCP elicitation's
     * `enum` rides the same ask uncapped, and the modal lists all of it: an
     * option cut from the form could not be read, let alone picked.
     *
     * @return list<string>
     */
    public function offered(): array
    {
        if ($this->question() !== AskUserTool::NAME || !\is_array($this->arguments['options'] ?? null)) {
            return [];
        }

        $choices = [];
        foreach ($this->arguments['options'] as $option) {
            if (\is_string($option) && $option !== '') {
                $choices[] = $option;
            }
        }

        return $choices;
    }

    /**
     * Rebuild the handle from an `ask` frame, or null when the frame is not a
     * shape {@see describe()} writes. The frame was unserialized with
     * `allowed_classes => false`, so every field is checked rather than
     * trusted; an out-of-shape `suggestions` entry is dropped, and a list
     * that ends up without `reject` gets it back — refusing must always be on
     * offer.
     *
     * @param array<string, mixed>               $frame
     * @param \Closure(PermissionResolved): void $settle
     */
    public static function fromFrame(array $frame, \Closure $settle): ?self
    {
        $askId = $frame['askId'] ?? null;
        $toolCallId = $frame['toolCallId'] ?? null;
        $tool = $frame['tool'] ?? null;
        $arguments = $frame['arguments'] ?? null;
        if (!is_string($askId) || preg_match('/\A[0-9a-f]{16}\z/', $askId) !== 1
            || !is_string($toolCallId) || !is_string($tool) || $tool === '' || !is_array($arguments)) {
            return null;
        }

        $suggestions = [];
        foreach ((array) ($frame['suggestions'] ?? []) as $value) {
            if (is_string($value) && PermissionReply::tryFrom($value) !== null && !in_array($value, $suggestions, true)) {
                $suggestions[] = $value;
            }
        }
        if (!in_array(PermissionReply::Reject->value, $suggestions, true)) {
            $suggestions[] = PermissionReply::Reject->value;
        }

        $alwaysScope = [];
        foreach ((array) ($frame['alwaysScope'] ?? []) as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $alwaysScope[$key] = $value;
            }
        }

        $string = static fn (mixed $v): string => is_string($v) ? $v : '';

        // The diff is a peer-supplied string on an un-validated
        // channel — a shape check and the wire bound, or it is dropped. A
        // dropped or absent value is the same as never having one; the card
        // falls back to its client-side preview and the raw arguments.
        $diff = $frame['diff'] ?? null;
        if (!is_string($diff) || $diff === '' || strlen($diff) > \SugarCraft\Code\Permissions\AskDiffPreview::MAX_DIFF_BYTES) {
            $diff = null;
        }

        // The expiry stamp is trusted only as a positive int; a forged or
        // malformed value falls to null, which {@see hasExpired()} reads as
        // already aged — a peer cannot mint a question that never expires.
        $askedAt = $frame['askedAt'] ?? null;
        if (!is_int($askedAt) || $askedAt < 1) {
            $askedAt = null;
        }

        // A peer's policy subjects are trusted only as lists of clean
        // absolute paths, whole or not at all: one forged, relative or
        // traversal spelling — or a list past the bound — makes the frame NOT
        // a policy question. Dropping just the bad entry would be a widening,
        // since coverage is judged over the subjects that are left.
        $policyScope = self::policyScopeOf($frame['policyScope'] ?? null);

        // `always` is on offer only for a question the gate put alone or a
        // policy question with subjects: a frame claiming it for anything
        // else (or whose subjects did not survive) settles as `once`.
        if ($policyScope === null && $string($frame['source'] ?? null) !== self::GATE_SOURCE) {
            $suggestions = array_values(array_diff($suggestions, [PermissionReply::Always->value]));
        }

        return new self(
            $askId,
            $toolCallId,
            $tool,
            $arguments,
            $string($frame['reason'] ?? null),
            $string($frame['source'] ?? null),
            $string($frame['mode'] ?? null),
            $suggestions,
            $alwaysScope,
            $settle,
            \SugarCraft\Code\Permissions\AskOrigin::fromArray($frame['origin'] ?? null),
            mb_strcut($string($frame['alwaysAsks'] ?? null), 0, 512, 'UTF-8'),
            $diff,
            $askedAt,
            $policyScope,
        );
    }

    /**
     * The validated policy subjects of a frame, or null when it carries none
     * or any entry is out of shape.
     *
     * @return ?array{files: list<string>, dirs: list<string>, globs: list<string>}
     */
    private static function policyScopeOf(mixed $rawScope): ?array
    {
        // A frame that does not say which wildcards it asked about cannot be
        // judged covered by a file grant, so a missing `globs` list (an older
        // or hand-built frame) drops the whole scope instead of reading as
        // "no wildcards".
        if (!is_array($rawScope) || !array_key_exists('globs', $rawScope)) {
            return null;
        }

        $lists = [];
        foreach (['files', 'dirs', 'globs'] as $list) {
            $entries = $rawScope[$list] ?? [];
            if (!is_array($entries) || count($entries) > self::MAX_POLICY_SUBJECTS) {
                return null;
            }
            $kept = [];
            foreach ($entries as $entry) {
                if (!is_string($entry) || $entry === '' || $entry[0] !== '/' || str_contains($entry, "\0")
                    || preg_match('#(^|/)\.{1,2}(/|$)#', $entry) === 1) {
                    return null;
                }
                $kept[] = $entry;
            }
            $lists[$list] = $kept;
        }

        return $lists['files'] !== [] || $lists['dirs'] !== [] || $lists['globs'] !== [] ? $lists : null;
    }

    /**
     * Whether $reply is one of the answers this question offers.
     */
    public function offers(PermissionReply $reply): bool
    {
        return in_array($reply->value, $this->suggestions, true);
    }

    /**
     * Whether this is the permission gate's question alone, with `always` on
     * offer — the one kind an ORDINARY session grant (a remembered pattern)
     * may answer. A protect-files policy question offers `always` too, but
     * only a policy grant over its subjects answers it; reading "offers
     * always" as "the gate asked alone" would let `Bash(sed *)` answer
     * `sed -i` on an agent preset.
     */
    public function isGateAlone(): bool
    {
        return $this->source === self::GATE_SOURCE && $this->offers(PermissionReply::Always) && !$this->isPolicyAsk();
    }

    /**
     * Whether this is a protect-files policy question — `always` answers it
     * with a session-scoped file grant over {@see $policyScope}'s subjects,
     * never a saved rule. A frame's forged or malformed subject lists were
     * dropped by {@see fromFrame()}, so a true here means the paths are
     * clean absolute spellings.
     */
    public function isPolicyAsk(): bool
    {
        return $this->policyScope !== null;
    }

    /**
     * Answer the question. An `always` on a question that does not offer it
     * settles as `once`: the caller gets the call it approved, and nothing
     * is remembered for a question that must be put every time.
     *
     * @param ?string $note on a reject, feedback for the model; on a
     *                      permitting reply to a {@see question()}, the
     *                      user's answer (a choice's number picks it);
     *                      clipped to {@see ChildChannel::MAX_NOTE_BYTES}
     * @param string $scope which answer an `always` on a protect-files
     *                      policy question was: `file` or `dir`; empty (and
     *                      ignored) on every other question
     * @param bool   $byUser a person gave this answer; left out by a refusal
     *                      the program makes itself, whose $note is then a
     *                      reason and not the user's words
     *
     * @param bool   $save   an `always` is to outlive the session: said to
     *                      the server that keeps the grant
     *                      ({@see isKeptOnServer()}), whose rules it goes to
     * @param string $notice what the person is told once the server has taken
     *                      the answer; never shown for one it refused
     * @param string $pattern the scope to remember in place of the offered
     *                      one, on an `always` to the gate's own question
     *                      ({@see \SugarCraft\Code\Permissions\SessionPermissionMemo::withPattern()}); ignored on every other
     *
     * @return bool false when the question was already settled — answered
     *              before, or cancelled with the turn — and nothing was sent
     */
    public function reply(PermissionReply $reply, ?string $note = null, string $scope = '', bool $byUser = false, bool $save = false, string $notice = '', string $pattern = ''): bool
    {
        if ($reply === PermissionReply::Always && !$this->offers($reply)) {
            $reply = PermissionReply::Once;
        }

        if ($reply !== PermissionReply::Always || ! $this->isPolicyAsk()) {
            $scope = '';
        }

        $resolution = PermissionResolved::replied($this->askId, $reply, ChildChannel::clipNote($note ?? ''), $scope, $byUser);

        return $this->settleWith($resolution->withSave($save && $reply === PermissionReply::Always)->withNotice($notice)
            ->withPattern($reply === PermissionReply::Always && $this->isGateAlone() ? $pattern : ''));
    }

    /**
     * Settle the question as unanswered: the turn is going away under it.
     *
     * @return bool false when it was already settled
     */
    public function cancel(string $reason = ''): bool
    {
        return $this->settleWith(PermissionResolved::cancelled($this->askId, ChildChannel::clipNote($reason)));
    }

    /**
     * Say that a server put this question and keeps what an `always` to it
     * grants. Whoever shows the question then keeps no grant of its own: the
     * server may take another client's answer instead, or forget the grant
     * later (`/permissions revoke`), and a copy here would go on answering.
     */
    public function keepOnServer(): self
    {
        $this->keptOnServer = true;

        return $this;
    }

    public function isKeptOnServer(): bool
    {
        return $this->keptOnServer;
    }

    /**
     * Say which delegated run asked, for a question whose frame could not:
     * a lone Task asks through its turn's own channel, so only whoever holds
     * the turn can tell ({@see \SugarCraft\Code\Permissions\AskOrigin::locate()}).
     * What the frame names itself stands.
     */
    public function attribute(\SugarCraft\Code\Permissions\AskOrigin $origin): void
    {
        $this->attributed = $this->origin ?? $origin;
    }

    /** Say in whose turn the question came up, by the id their chat platform knows them by. */
    public function raisedFor(string $principalId): void
    {
        $this->principalId = $principalId;
    }

    /** {@see raisedFor()}; null where no person of a chat was named. Shown, and never what decides who may answer. */
    public function principalId(): ?string
    {
        return $this->principalId;
    }

    /** The delegated run that asked, by the frame or by {@see attribute()}; null for the main turn's own question. */
    public function askedBy(): ?\SugarCraft\Code\Permissions\AskOrigin
    {
        return $this->origin ?? $this->attributed;
    }

    public function isSettled(): bool
    {
        return $this->resolution !== null;
    }

    /**
     * How the question was settled, or null while it is still open.
     */
    public function resolution(): ?PermissionResolved
    {
        return $this->resolution;
    }

    /**
     * The mint stamp, or null when the handle never got one (which
     * {@see hasExpired()} treats as aged).
     */
    public function askedAt(): ?int
    {
        return $this->askedAt;
    }

    /**
     * Whether the question has aged out of {@see EXPIRY_SECONDS}, decided
     * here at consume time against an injected clock — no timer anywhere
     * . Expiry lands AT equality (the PairingCodes law), and an
     * un-stamped handle is already aged: fail-closed toward refusal.
     */
    public function hasExpired(?int $now = null): bool
    {
        $now ??= \time();

        return $this->askedAt === null || $this->askedAt + self::EXPIRY_SECONDS <= $now;
    }

    private function settleWith(PermissionResolved $resolution): bool
    {
        if ($this->resolution !== null) {
            return false;
        }
        $this->resolution = $resolution;
        ($this->settle)($resolution);

        return true;
    }
}
