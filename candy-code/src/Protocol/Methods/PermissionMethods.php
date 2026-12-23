<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Config\Settings\SettingsWriter;
use SugarCraft\Code\Hooks\BuiltIn\AuditLogReader;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Host\TranscriptProjector;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\OfferedScope;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionPrompt;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SavedRules;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\SessionFeed;
use SugarCraft\Code\Protocol\SessionProject;

/**
 * Permission questions over the wire (Appendix O §6.7).
 *
 * A question is an EVENT (`permission.requested`, durable), so every client
 * following the session sees it, and an answer is a REQUEST any of them may
 * send. THE FIRST VALID ANSWER WINS: a later one is refused `-32009` with
 * `data.kind = "already_resolved"` and the winning settlement in
 * `data.resolved`. The reply reaches exactly the call that was asked about —
 * the `askId` is a hash of the call id, tool and (rewritten) arguments.
 *
 * - `always` is remembered for the session (every later turn's gate), and
 *   covers the other questions already open that the remembered grant
 *   covers (the pattern, or the identical call), which are answered `once`
 *   on its strength (listed in `cascaded`);
 * - `reject` with `cascade: true` rejects every other open question of the
 *   session and soft-cancels the turn ("Reject & stop");
 * - `remember: "project"` is refused — permission rules are user-tier only;
 *   `remember: "user"` answers `always` and saves the question's patterns as
 *   allow-rules in the user config through {@see SavedRules} (the TUI `p`
 *   set, effective next launch), and its notice rides back in `saved`;
 * - since ISS-004 a `sessionId` that names no open session is tried as a
 *   RELAYED BACKGROUND QUESTION (`bg.*` sessions answer through the
 *   supervisor's answer file); the same first-answer-wins law applies,
 *   and `cascade` on one is refused `cascade_unavailable`.
 *
 * `permission.audit` answers a different question — what has
 * ALREADY been decided — by reading {@see \SugarCraft\Code\Hooks\BuiltIn\AuditHook}'s
 * redacted log through {@see AuditLogReader}. It sits at `Scope::Approve`,
 * deliberately tighter than the gap's original Read: the log spans every
 * session and every project root of this user, so a viewer who cannot answer
 * one permission question should not read its whole history either.
 */
final class PermissionMethods
{
    /** The longest scope an answer may carry in place of the offered one. */
    public const PATTERN_BYTES = 2048;

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('permission.respond', Scope::Approve, 'Answer an open permission question; the first answer wins.', self::respond(...), true));
        $registry->add(MethodSpec::new('permission.pending', Scope::Read, 'The questions still open, for one session or all open sessions.', self::pending(...)));
        $registry->add(MethodSpec::new('permission.rules', Scope::Read, 'The effective permission mode and rules, read-only; saved user-tier rows carry their tier and 1-based saved index.', self::rules(...)));
        $registry->add(MethodSpec::new('permission.forget', Scope::Approve, 'Remove one saved permission rule from the user config, addressed by its pattern or by its 1-based saved index.', self::forget(...), true));
        $registry->add(MethodSpec::new('permission.audit', Scope::Approve, 'Recent tool-call decisions from this user\'s redacted audit log tail; a bounded read, every session unless one is named.', self::audit(...)));
    }

    /** @return array<string, mixed> */
    private static function respond(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $askId = $params->string('askId', 64);
        $reply = PermissionReply::from($params->enum('reply', \array_map(static fn (PermissionReply $r): string => $r->value, PermissionReply::cases())));
        $note = $params->optionalString('note', 2048);
        $remember = $params->has('remember') ? $params->enum('remember', ['session', 'project', 'user']) : null;

        // Which answer an 'always' on a protect-files policy question is:
        // 'file' (the default) or 'dir' (every later call under the matched
        // protected roots). Ignored by every other question.
        $scope = $params->has('scope') ? $params->enum('scope', ['file', 'dir']) : null;

        $pattern = $params->optionalString('pattern', self::PATTERN_BYTES) ?? '';

        if ($remember === 'project') {
            throw RpcError::of(ErrorCode::Forbidden, 'permission rules are user-tier only; a project cannot be told to allow a tool', 'remember_refused');
        }
        $rememberUser = $remember === 'user';
        if (($remember === 'session' || $rememberUser) && $reply === PermissionReply::Once) {
            // A remember that reaches past this single call implies the
            // session grant: `remember: "user"` answers `always` first (the
            // Wire verdict "Always (save)") and persists on top.
            $reply = PermissionReply::Always;
        }

        $host = $call->server->hub()->get($sessionId);
        $authorizationId = AuthorizationMethods::check($call, $host, $params);
        if ($host === null) {
            // ISS-004: not a hosted session — it may be a background daemon
            // whose question this server is relaying. Those live outside the
            // hub, on the supervisor's ask/answer files; a sessionId that is
            // neither stays the same `ask_not_found` it always was.
            return self::respondRelayed($call, $sessionId, $askId, $reply, $note, $params, $rememberUser, $scope, $pattern);
        }
        $call->feed($host);

        $asked = null;
        foreach ($host->pendingAsks() as $ask) {
            if ($ask->askId === $askId) {
                $asked = $ask;
            }
        }

        // Before anything is done about the question: whoever may not answer it
        // leaves it open for somebody who may.
        $stops = $reply === PermissionReply::Reject && $params->bool('cascade');
        if ($asked !== null) {
            AuthorizationMethods::refuse($host->access()->answerRefusal($asked, $authorizationId, $reply === PermissionReply::Always, $rememberUser)
                ?? ($stops ? $host->stopRefusal($authorizationId) : null));
        }

        // P1 core (approval-expiry parity): an aged question is never
        // honored silently. It settles on the existing answer path as an
        // honest reject — the blocked turn is released and every watcher
        // sees the resolution — and the caller is refused with its own
        // kind, so an approver that missed its window learns the truth
        // instead of steering a ghost. No timer decided this; the stamp
        // did, here at consume time.
        if ($asked !== null && $rememberUser && $asked->isPolicyAsk()) {
            // A policy answer is a session grant over paths and is never
            // written to disk — no saved rule may answer a protect-files
            // question. Refused before anything is applied, so the question
            // stays open for a plain `always` (or `once`).
            throw RpcError::of(ErrorCode::Forbidden, 'a protect-files policy answer is a session grant and is never saved; answer it without remember: "user"', 'remember_refused');
        }

        if ($asked !== null && $asked->hasExpired()) {
            $host->answer($askId, PermissionReply::Reject, 'the approval request aged out of its 30-minute window before it was answered');

            throw RpcError::of(ErrorCode::NotFound, 'this question expired unanswered; the answer was not applied', 'ask_expired', [
                'askId' => $askId,
                'askedAt' => $asked->askedAt(),
            ]);
        }

        if ($asked !== null) {
            $pattern = self::checkedPattern($pattern, $reply, $asked, $host->workspace()->root);
            self::assertOffersPaths($reply, $asked, $scope);
        }
        $resolution = $stops
            ? $host->rejectAndStop($askId, $note, $params->bool('byUser'), $authorizationId)
            : $host->answer($askId, $reply, $note, $scope, $params->bool('byUser'), $pattern);
        if ($resolution === null) {
            $previous = $host->resolution($askId);
            if ($previous !== null) {
                throw RpcError::of(ErrorCode::Conflict, 'this question was already answered', 'already_resolved', ['resolved' => TranscriptProjector::resolvedData($previous)]);
            }

            throw RpcError::notFound(\sprintf('no open question %s', $askId), 'ask_not_found');
        }

        $cascaded = [];
        if ($stops) {
            foreach ($host->pendingAsks() as $other) {
                if ($host->answer($other->askId, PermissionReply::Reject, 'rejected together with an earlier question') !== null) {
                    $cascaded[] = $other->askId;
                }
            }
        } elseif ($resolution->reply === PermissionReply::Always && $asked !== null) {
            // Only what the grant just remembered covers — the pattern
            // (`Bash(git status *)`) or the identical call — never the tool as
            // a whole: `always` on `git status` must not answer an open
            // `git push`.
            // Gate-alone questions only: a protect-files policy question
            // offers `always` too, but an ordinary grant never answers one.
            foreach ($host->pendingAsks() as $other) {
                if (!$other->hasExpired()
                    && \SugarCraft\Code\Permissions\PolicyGrantDecision::patternAnswers($other, $host->grantsFor($other), $host->workspace()->root)
                    && $host->answer($other->askId, PermissionReply::Once) !== null) {
                    $cascaded[] = $other->askId;
                }
            }
        }

        $saved = null;
        if ($rememberUser && $reply === PermissionReply::Always && $asked !== null) {
            $saved = $resolution->reply === PermissionReply::Always
                ? self::saveAnsweredGrant($asked, $host->workspace(), $host->workspace()->root, $pattern)
                : Lang::t('chat.permission.not_persisted_once', ['tool' => $asked->tool]);
        }

        return [
            'applied' => true,
            'askId' => $askId,
            'reply' => $resolution->reply?->value,
            'cascaded' => $cascaded,
            'saved' => $saved,
            'granted' => $asked === null ? null : self::granted($resolution, $asked, $host->workspace()->root),
        ];
    }

    /** What the session remembers after $resolution, as the terminal's prompt words it; null when nothing. */
    private static function granted(PermissionResolved $resolution, PendingAsk $asked, ?string $root): ?string
    {
        return match (true) {
            $resolution->reply !== PermissionReply::Always => null,
            $asked->isPolicyAsk() => PermissionPrompt::policyLabel($asked->policyScope[$resolution->scope === 'dir' ? 'dirs' : 'files'] ?? []),
            default => self::scopeOf($asked, $resolution->pattern, $root),
        };
    }

    /** How the scope an `always` to $asked remembers reads: the one written, else the one offered. */
    private static function scopeOf(PendingAsk $asked, string $pattern, ?string $root): string
    {
        return ($pattern === '' ? null : SessionPermissionMemo::scopeLabel($pattern, $asked->tool, $asked->arguments, $root))
            ?? SessionPermissionMemo::scopeOf($asked->tool, $asked->arguments, $root);
    }

    /**
     * $pattern as the scope to remember: empty for the offer itself. Refused
     * before anything is applied, so the question stays open for an answer
     * that can be given ({@see OfferedScope}).
     */
    private static function checkedPattern(string $pattern, PermissionReply $reply, PendingAsk $asked, ?string $root): string
    {
        if ($pattern === '') {
            return '';
        }
        if ($reply !== PermissionReply::Always || !$asked->isGateAlone()) {
            throw RpcError::invalidParams('a pattern goes with an `always` to a question that offers one', 'scope_refused');
        }
        $offer = OfferedScope::of($asked->tool, $asked->arguments, $root);
        $refusal = $offer->refusal($pattern);
        if ($refusal !== null) {
            throw RpcError::invalidParams($refusal, 'scope_refused');
        }

        return $offer->isOffer($pattern) ? '' : $pattern;
    }

    /** A policy question is answered for the files or the directories it named, never for a list it does not have. */
    private static function assertOffersPaths(PermissionReply $reply, PendingAsk $asked, ?string $scope): void
    {
        if ($scope === null || $reply !== PermissionReply::Always || !$asked->isPolicyAsk()) {
            return;
        }
        if (($asked->policyScope[$scope === 'dir' ? 'dirs' : 'files'] ?? []) === []) {
            throw RpcError::invalidParams(\sprintf('this question names no %s to allow', $scope === 'dir' ? 'directory' : 'file'), 'scope_refused');
        }
    }

    /**
     * The persistence behind `remember: "user"` on a hosted question: exactly
     * what the TUI's `p` saves ({@see SessionPermissionMemo::savablePatterns()}).
     *
     * Answers what became of it, always: where the rule was saved
     * ({@see SavedRules::append()}), why it could not be, or that no rule says
     * what was granted. Whoever asked to save must not be left to believe that
     * a later session will not ask again.
     *
     * @param ?string $root the directory the call was asked for in, which the rule shown was read against
     */
    private static function saveAnsweredGrant(PendingAsk $asked, WorkspaceContext $workspace, ?string $root, string $pattern): string
    {
        $patterns = $asked->isGateAlone() ? SessionPermissionMemo::savablePatterns($asked->tool, $asked->arguments, $root, $pattern === '' ? null : $pattern) : [];
        if ($patterns === []) {
            return Lang::t('chat.permission.not_persistable', ['scope' => self::scopeOf($asked, $pattern, $root)]);
        }

        $writer = $workspace->service(SettingsWriter::class);

        return (new SavedRules($writer instanceof SettingsWriter ? $writer : null))->append($patterns);
    }

    /**
     * Answer to a question relayed by a background daemon (ISS-004).
     *
     * The narrow edges, stated rather than papered over: `cascade` is refused
     * (a daemon holds one question at a time and the server keeps no roster
     * of its siblings' opens to reject alongside). Everything else is as for
     * a question of an open session: an `always`, its `scope`, `pattern` and
     * `remember: "user"` are taken where the question offers them, and lands
     * as `once` where it does not. The run remembers an `always` until it
     * ends, and so does the conversation that started it while it is open
     * here ({@see \SugarCraft\Code\Host\SessionHost::keepGrant()}): it answers the
     * questions it covers of that conversation's other runs. The answer names the
     * asking it was given for: `askToken` echoes the token the
     * `permission.asked` event carried, and is required — a daemon re-asks a
     * re-issued call under the same id with a fresh token, so an answer
     * without one, or with an earlier asking's, could settle a question its
     * human never saw (`ask_token_required`, `ask_reissued`).
     *
     * @return array<string, mixed>
     */
    private static function respondRelayed(CallContext $call, string $sessionId, string $askId, PermissionReply $reply, ?string $note, Params $params, bool $rememberUser, ?string $scope, string $pattern): array
    {
        $events = $call->server->background();
        if ($events === null) {
            throw RpcError::notFound(\sprintf('session %s is not open, so no question of it is open', $sessionId), 'ask_not_found');
        }
        if ($reply === PermissionReply::Reject && $params->bool('cascade')) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'a relayed background question is answered one at a time; a background session holds no siblings to reject with it', 'cascade_unavailable');
        }
        $askToken = $params->optionalString('askToken', 64);
        if ($askToken === null || $askToken === '') {
            throw RpcError::invalidParams('an answer to a relayed background question names the asking it answers: echo the askToken of its permission.asked', 'ask_token_required');
        }

        AuthorizationMethods::checkRelayed($call, $events->supervisor()->session($sessionId)?->parentSessionId());
        $asked = $events->question($sessionId, $askId, $askToken);
        $parent = $events->conversationOf($sessionId);
        $host = $parent === null ? null : $call->server->hub()->get($parent);
        $workspace = $host?->workspace() ?? $call->server->hub()->workspace();
        $run = $events->supervisor()->session($sessionId);
        $root = $run->workingDirectory ?? $workspace->root;
        if ($asked !== null) {
            if ($rememberUser && $asked->isPolicyAsk()) {
                throw RpcError::of(ErrorCode::Forbidden, 'a protect-files policy answer is a session grant and is never saved; answer it without remember: "user"', 'remember_refused');
            }
            $pattern = self::checkedPattern($pattern, $reply, $asked, $root);
            self::assertOffersPaths($reply, $asked, $scope);
        }

        $outcome = $events->answerAsk($sessionId, $askId, $reply->value, $note ?? '', $askToken, $params->bool('byUser'), $scope ?? '', $pattern);
        if ($outcome['status'] === 'unknown') {
            throw RpcError::notFound(\sprintf('no open question %s', $askId), 'ask_not_found');
        }
        if ($outcome['status'] === 'reissued') {
            throw RpcError::of(ErrorCode::Conflict, \sprintf('question %s was asked again since the asking this answer names; answer the new asking', $askId), 'ask_reissued');
        }
        if ($outcome['status'] === 'already') {
            throw RpcError::of(ErrorCode::Conflict, 'this question was already answered', 'already_resolved', ['resolved' => [
                'askId' => $askId,
                'reply' => $outcome['reply'] ?? null,
            ]]);
        }

        $applied = PermissionReply::from($outcome['reply'] ?? $reply->value);
        $saved = null;
        if ($asked !== null && $applied === PermissionReply::Always) {
            $host?->keepGrant($asked, $scope ?? '', $pattern);
            $saved = match (true) {
                !$rememberUser => null,
                $run?->isolated() === true => Lang::t('chat.permission.not_persisted_worktree', ['scope' => self::scopeOf($asked, $pattern, $root)]),
                default => self::saveAnsweredGrant($asked, $workspace, $root, $pattern),
            };
        } elseif ($asked !== null && $rememberUser && $reply === PermissionReply::Always) {
            $saved = Lang::t('chat.permission.not_persisted_once', ['tool' => $asked->tool]);
        }

        return [
            'applied' => true,
            'askId' => $askId,
            'reply' => $applied->value,
            'cascaded' => [],
            'saved' => $saved,
            'granted' => $asked === null ? null : self::granted(PermissionResolved::replied($askId, $applied, scope: $scope ?? '')->withPattern($pattern), $asked, $root),
        ];
    }

    /** @return array<string, mixed> */
    private static function pending(CallContext $call, Params $params): array
    {
        $hub = $call->server->hub();
        $sessionIds = $params->has('sessionId') ? [SessionMethods::sessionId($params)] : $hub->openSessionIds();

        $sight = ClientSight::of($call->client);
        $items = [];
        foreach (\array_filter($sessionIds, $sight->covers(...)) as $sessionId) {
            foreach ($hub->get($sessionId)?->pendingAsks() ?? [] as $ask) {
                // An aged question is never presented: the pairing ghost
                // law (livePending prunes before announcing), so a client
                // polling here cannot be handed a card it is doomed to
                // have refused. The row still holds its turn until the
                // settle — respond names the expiry honestly (ask_expired).
                if ($ask->hasExpired()) {
                    continue;
                }
                $items[] = ['sessionId' => $sessionId, ...SessionFeed::askSummary($ask)];
            }
        }

        // ISS-004: relayed background questions are open questions of this
        // server too — a client polling `permission.pending` sees them beside
        // the hosted sessions', each named by its background id.
        $background = $call->server->background();
        if ($background !== null) {
            foreach ($background->pendingAsks() as $ask) {
                if ($params->has('sessionId') ? $ask['sessionId'] === SessionMethods::sessionId($params) : $sight->covers($background->supervisor()->session($ask['bgId'])?->parentSessionId())) {
                    $items[] = $ask;
                }
            }
        }

        if ($items === []) {
            // Only now: a background question is asked for by its background
            // id, which is no session of the store.
            SessionProject::known($call, $params);
        }

        return ['items' => $items];
    }

    /** @return array<string, mixed> */
    private static function rules(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $workspace = $call->server->hub()->workspace();
        $backend = $workspace->backend;
        $gate = $backend instanceof EngineBackend ? $backend->permissionGate() : $workspace->permissionGate;

        $host = $params->has('sessionId') ? $call->server->hub()->get(SessionMethods::sessionId($params)) : null;

        // A rule the user SAVED through `p` or `remember: "user"`
        // is told apart from a hand-edited config row, and numbered with the
        // SAME 1-based count `permission.forget` and `/permissions saved`
        // address by. A saved file that cannot be read degrades every row to
        // `config` rather than sinking this read-only audit view — the launch
        // already refuses a corrupt file with its own warning.
        $savedIndex = [];
        try {
            $writer = $workspace->service(SettingsWriter::class);
            if ($writer instanceof SettingsWriter) {
                foreach ((new SavedRules($writer))->list() as $position => $row) {
                    if ($row['action'] === PermissionAction::Allow->value && !isset($savedIndex[$row['pattern']])) {
                        $savedIndex[$row['pattern']] = $position + 1;
                    }
                }
            }
        } catch (\Throwable) {
            $savedIndex = [];
        }

        return [
            'mode' => ($host?->permissionMode() ?? $gate?->mode())?->value,
            'modeSource' => $gate?->modeSource(),
            'rules' => \array_map(static function (PermissionRule $rule) use ($savedIndex): array {
                $user = $rule->action === PermissionAction::Allow && isset($savedIndex[$rule->pattern]);

                return [
                    'pattern' => $rule->pattern,
                    'action' => $rule->action->value,
                    'tier' => $user ? 'user' : 'config',
                    'savedIndex' => $user ? $savedIndex[$rule->pattern] : null,
                ];
            }, $gate?->rules() ?? []),
            'sessionGrants' => $host?->grants()->patterns() ?? [],
        ];
    }

    /**
     * Take one saved rule back out (the wire twin of
     * `/permissions forget`). `Scope::Approve`: removing a saved allow-rule
     * narrows what the agent may do without asking — strictly the safe
     * direction — but it edits the operator's config, and only an approver
     * may do that from the wire. Unlike the kinder append, a failed removal
     * REFUSES (a half-reported forget is the lie the permission screen exists
     * to prevent); a pattern or number that matches nothing is an honest
     * empty `removed` that wrote nothing.
     *
     * @return array<string, mixed>
     */
    private static function forget(CallContext $call, Params $params): array
    {
        $pattern = $params->optionalString('pattern', 512);
        $index = $params->optionalInt('index', 1);
        if (($pattern === null) === ($index === null)) {
            throw RpcError::of(ErrorCode::InvalidParams, 'permission.forget takes exactly one of pattern or index', 'forget_target');
        }

        $writer = $call->server->hub()->workspace()->service(SettingsWriter::class);
        if (!$writer instanceof SettingsWriter) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'this server registers no settings write door; the saved rules cannot be edited over the wire', 'no_writer');
        }

        $rules = new SavedRules($writer);
        try {
            $gone = $rules->remove($index ?? $pattern);
        } catch (\Throwable $e) {
            throw RpcError::of(ErrorCode::Internal, \sprintf('forgetting the saved rule failed: %s', $e->getMessage()), 'forget_failed');
        }

        return [
            'removed' => \array_map(static fn (array $row): array => [
                'pattern' => (string) ($row['pattern'] ?? ''),
                'action' => (string) ($row['action'] ?? ''),
            ], $gone),
            'path' => (string) $rules->path(),
        ];
    }

    /**
     * The recent decisions, newest last ( — the web panel's data
     * arm). Deliberately NOT tied to a hosted session: the audit log is
     * this process's own per-user trail, and a server may be asked about it
     * before (or without) any session. `unreadable` answers only when the
     * named log exists but refused to open, so "no decisions yet" and "the
     * trail is there and I could not read it" stay two different sentences;
     * a missing file is the honest empty list the class note promises.
     *
     * @return array<string, mixed>
     */
    private static function audit(CallContext $call, Params $params): array
    {
        SessionProject::known($call, $params);
        $sessionId = $params->has('sessionId') ? SessionMethods::sessionId($params) : null;
        $limit = $params->optionalInt('limit', 1, AuditLogReader::MAX_ROWS) ?? AuditLogReader::DEFAULT_ROWS;

        return AuditLogReader::tail($limit, null, $sessionId);
    }
}
