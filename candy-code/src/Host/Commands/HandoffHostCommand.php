<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Context\Compaction\StateSummaryTemplate;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Methods\SessionMethods;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\Import\RemoteSessionPush;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Support\TranscriptDigest;
use SugarCraft\Code\Util\Exporter;
use SugarCraft\Code\Usage;

/**
 * `/handoff [focus]` (roadmap 5.14c) — carry the work into a NEW session that
 * starts from a state summary of this one, instead of from its whole transcript.
 * `/handoff --remote <url>` (C-SES-7.g) is the teleport arm: same transcript
 * question, different answer — the session is exported over `session.import`
 * to another serve and the attach line for it is reported here.
 *
 * Cline's `/newtask` and Kilo's plan hand-over are the model: when a context is
 * full of dead ends, the cheapest way on is a fresh session that knows only
 * where the work stands. The summary is the W5 state block
 * ({@see StateSummaryTemplate}, roadmap 2.5), so the new session reads the same
 * fixed headings a compaction leaves, and every later compaction there merges
 * with it as the previous state row.
 *
 * WHO WRITES IT. The session's summary model, when there is one and the spend
 * cap allows, writes the model headings; the derived ones (files read and
 * modified, the latest request verbatim) are read off the transcript and any
 * heading the model left out is filled from the heuristic block, the audit a
 * compaction's block gets. With no model — or one that failed or wrote no
 * block — the heuristic block alone is the seed, so `/handoff` always opens a
 * session.
 *
 * LINKED AS A BRANCH. The new session is a fork ({@see SessionStore::forkSession()},
 * kind `branch`, `parent_id` this session) whose transcript is then replaced by
 * the one seed row, so the picker groups it under its source, it inherits the
 * working directory, the todos and the checkpoints — `/rewind` there can still
 * step back into the full conversation — and its context ledger starts empty,
 * since the rows the parent's ledger names are not in it.
 *
 * THE SEED IS A USER ROW the agent reads on its first turn: a transcript that
 * opens on an assistant row is one strict providers reject (audit 15b-03). It
 * carries the `[summary] ` marker, so the compaction paths treat it as the
 * prior state rather than as a request.
 */
final class HandoffHostCommand implements HostCommand
{
    /**
     * The framing the summary model is given. `%s` is the heading list, built
     * from {@see StateSummaryTemplate::MODEL_HEADINGS} so the two cannot drift.
     */
    public const PROMPT = <<<'PROMPT'
        You are writing a handoff. The conversation below, between a user and an AI coding agent, continues in a NEW
        session, and the agent there starts from your summary alone: write enough for a developer new to the work to
        pick up exactly where it left off. You cannot run tools.

        Write ONE state block: a line <session-state>, then these headings in this order, each on its own line with its
        content under it, then a line </session-state>:
        %s
        Write "none" under a heading with nothing to record. Carry any security-relevant instruction or constraint the
        user stated (what not to touch, what not to send, a permission boundary) into Constraints VERBATIM, quoted. Keep
        file paths, command names and error strings exactly as they appear. Do not list files and do not restate the
        user's latest request: both are filled in mechanically. Record only what the conversation shows; inventing a
        decision or a preference is worse than leaving it out. No preamble and no commentary outside the block.
        PROMPT;

    /** What each heading's line in {@see PROMPT} adds after its name. */
    private const HEADING_NOTES = [
        'Progress' => ' (three sub-lists: ### Done, ### In progress, ### Blocked)',
        'Pending tasks' => ' (with their ids where the conversation gave any)',
        'Errors and fixes' => ' (each error string verbatim, then what fixed it)',
    ];

    /**
     * @param Backend|null $summaryBackend the backend that writes the summary;
     *        read only when $summaryBackendSet, else the context's title backend
     * @param bool $summaryBackendSet whether the driver chose the backend —
     *        a TUI at its spend cap passes null and true, so nothing is asked
     */
    public function __construct(
        private readonly ?Backend $summaryBackend = null,
        private readonly bool $summaryBackendSet = false,
    ) {
    }

    public function run(CommandContext $context, string $text): CommandResult
    {
        $store = $context->sessionStore;
        if ($store === null) {
            return CommandResult::errorReply($text, Lang::t('host.handoff.no_store'));
        }

        $sessionId = $context->sessionId;
        if ($sessionId === null) {
            return CommandResult::errorReply($text, Lang::t('host.handoff.no_session'));
        }

        if (Message::agentVisible($context->history) === []) {
            return CommandResult::errorReply($text, Lang::t('host.handoff.nothing_yet'));
        }

        // C-SES-7.g: the teleport arm reads no backend and forks nothing —
        // every refusal below happens BEFORE a socket opens.
        $words = CommandText::words($text);
        if (($words[0] ?? '') === '--remote') {
            if ($context->permissionGate?->channelScope() !== null) {
                return CommandResult::errorReply($text, Lang::t('host.bg.limited'));
            }

            return self::remote($context, $text, $words);
        }

        $backend = $this->summaryBackendSet ? $this->summaryBackend : $context->titleBackend;

        return CommandResult::reply($text, Lang::t($backend === null ? 'host.handoff.opening' : 'host.handoff.summarising'))
            ->withEffect(CommandEffect::async(
                self::call($store, $context->transcripts, $sessionId, $context->history, $backend, CommandText::argument($text)),
                self::row(...),
            ));
    }

    /**
     * The summary model's request: the framing, then the transcript, any state
     * block an earlier compaction left, and the user's focus, in one user turn.
     *
     * @param array<int, Message> $history
     * @return list<Message>
     */
    public static function request(array $history, string $focus = ''): array
    {
        $transcript = TranscriptDigest::of($history);
        $content = "The conversation so far, oldest first:\n<transcript>\n"
            . ($transcript === '' ? '(empty)' : $transcript) . "\n</transcript>";

        $previous = StateSummaryTemplate::latestIn(array_map(
            static fn (Message $m): string => $m->content,
            Message::agentVisible($history),
        ));
        if ($previous !== null) {
            $content .= "\n\nAn earlier compaction of this conversation left this state block. Carry forward what still "
                . "holds; where it and the conversation disagree, the conversation wins:\n<prior-summary>\n"
                . TranscriptDigest::fenced($previous->render(), 'prior-summary') . "\n</prior-summary>";
        }

        $focus = trim($focus);
        if ($focus !== '') {
            $content .= "\n\nThe user asked the handoff to pay particular attention to:\n<focus>\n"
                . TranscriptDigest::fenced($focus, 'focus') . "\n</focus>";
        }

        return [
            Message::system(self::summaryInstructions()),
            Message::user($content . "\n\nWrite the state block now. Do not call any tool."),
        ];
    }

    /** {@see PROMPT} with its heading list filled in. */
    public static function summaryInstructions(): string
    {
        $lines = array_map(
            static fn (string $heading): string => '  ## ' . $heading . (self::HEADING_NOTES[$heading] ?? ''),
            StateSummaryTemplate::MODEL_HEADINGS,
        );

        return sprintf(self::PROMPT, implode("\n", $lines));
    }

    /**
     * The block a model reply carries, audited against $fallback — or null
     * when the reply names none of the model headings, which is no block.
     */
    public static function stateFromReply(string $reply, StateSummaryTemplate $fallback): ?StateSummaryTemplate
    {
        $reply = Sanitize::untrusted((string) preg_replace('/<think>.*?<\/think>/is', '', $reply));
        [$block] = StateSummaryTemplate::extractFromReply($reply);
        $parsed = StateSummaryTemplate::parse($block ?? $reply);
        if (\count($parsed->missingHeadings()) === \count(StateSummaryTemplate::MODEL_HEADINGS)) {
            return null;
        }

        return $parsed->filledFrom($fallback);
    }

    /** The seed row's content: the rendered block, marked as a summary row. */
    public static function seedRow(StateSummaryTemplate $state): string
    {
        return StateSummaryTemplate::ROW_PREFIX . $state->render();
    }

    /**
     * The handoff as a thunk resolving to a {@see HandoffSeededMsg} — never
     * rejecting: a failed summary falls back to the heuristic block, and a
     * session that cannot be opened says why.
     *
     * @param array<int, Message> $history
     * @return \Closure(): PromiseInterface<HandoffSeededMsg>
     */
    public static function call(
        SessionStore|EnhancedSessionStore $store,
        TranscriptStore $transcripts,
        string $parentId,
        array $history,
        ?Backend $backend,
        string $focus = '',
    ): \Closure {
        $fallback = CompactionService::heuristicState(array_values($history));
        $request = self::request($history, $focus);

        $open = static function (StateSummaryTemplate $state, bool $modelWritten, ?Usage $usage, ?string $note) use ($store, $transcripts, $parentId): HandoffSeededMsg {
            $seed = self::seedRow($state);
            try {
                // The fork copies the STORED parent, so what is still waiting
                // on the debounce is written first (audit R2).
                $transcripts->flush();
                $id = $store->forkSession($parentId, SessionKind::Branch);
                $transcripts->save($id, [Message::user($seed)->withOrigin(\SugarCraft\Code\Context\RowOrigin::Harness)]);
                $transcripts->saveLedger($id, ContextLedger::new());
            } catch (\Throwable $e) {
                return new HandoffSeededMsg($parentId, null, $seed, $modelWritten, $usage, Lang::t('host.handoff.open_failed', ['reason' => self::oneLine($e->getMessage())]));
            }

            return new HandoffSeededMsg($parentId, $id, $seed, $modelWritten, $usage, $note);
        };

        return static function () use ($backend, $request, $fallback, $open): PromiseInterface {
            if ($backend === null) {
                return \React\Promise\resolve($open($fallback, false, null, null));
            }

            $failed = static fn (\Throwable $e): HandoffSeededMsg => $open(
                $fallback,
                false,
                null,
                Lang::t('host.handoff.model_failed', ['reason' => self::oneLine($e->getMessage())]),
            );
            try {
                $promise = $backend->completeAsync($request);
            } catch (\Throwable $e) {
                return \React\Promise\resolve($failed($e));
            }

            return $promise->then(
                static function (Message $reply) use ($fallback, $open): HandoffSeededMsg {
                    $state = self::stateFromReply($reply->content, $fallback);

                    return $state === null
                        ? $open($fallback, false, $reply->usage, Lang::t('host.handoff.model_empty'))
                        : $open($state, true, $reply->usage, null);
                },
                $failed,
            );
        };
    }

    /**
     * `/handoff --remote <url>` (C-SES-7.g): teleport this transcript to
     * another serve. The URL is validated, loopback-lawed, size-bound and
     * tokened here — all before any socket opens — and the dial itself is
     * the effect. The local window keeps working where it is: no fork, no
     * switch, just the `candy-code attach` line to carry on over there.
     *
     * @param list<string> $words
     */
    private static function remote(CommandContext $context, string $text, array $words): CommandResult
    {
        $url = (string) ($words[1] ?? '');
        if ($url === '' || isset($words[2])) {
            return CommandResult::errorReply($text, Lang::t('cmd.handoff.remote.usage'));
        }

        $ws = RemoteSessionPush::websocketUrl($url);
        if ($ws === null) {
            return CommandResult::errorReply($text, Lang::t('cmd.handoff.remote.bad_url'));
        }
        if (!RemoteSessionPush::dialAllowed($ws)) {
            return CommandResult::errorReply($text, Lang::t('cmd.handoff.remote.insecure'));
        }

        $content = Exporter::toJson($context->history);
        if (!RemoteSessionPush::fitsWithinImportBound($content)) {
            return CommandResult::errorReply($text, Lang::t('cmd.handoff.remote.too_large', [
                'size' => (string) strlen($content),
                'limit' => (string) SessionMethods::IMPORT_MAX_CONTENT_BYTES,
            ]));
        }

        $token = RemoteSessionPush::resolveToken();
        if ($token === null) {
            return CommandResult::errorReply($text, Lang::t('cmd.handoff.remote.no_token'));
        }

        $display = self::oneLine($url);

        return CommandResult::reply($text, Lang::t('cmd.handoff.remote.dialling', ['url' => $display]))
            ->withEffect(CommandEffect::async(
                self::pushCall((string) $context->sessionId, $content, $ws, $token, $display),
                self::row(...),
            ));
    }

    /**
     * The teleport as a thunk resolving to a {@see HandoffSeededMsg} — never
     * rejecting: a refused dial lands as a failure row naming the reason,
     * a settled one carries the attach line for the new session in $seed.
     *
     * @return \Closure(): PromiseInterface<HandoffSeededMsg>
     */
    public static function pushCall(string $parentId, string $content, string $wsUrl, string $token, string $display): \Closure
    {
        return static function () use ($parentId, $content, $wsUrl, $token, $display): PromiseInterface {
            return RemoteSessionPush::push($wsUrl, $token, $content)->then(
                static fn (string $newId): HandoffSeededMsg => new HandoffSeededMsg(
                    $parentId,
                    null,
                    Lang::t('cmd.handoff.remote.attached', ['id' => $newId, 'url' => $display]),
                    false,
                    null,
                    null,
                    $display,
                ),
                static fn (\Throwable $e): HandoffSeededMsg => new HandoffSeededMsg(
                    $parentId,
                    null,
                    '',
                    false,
                    null,
                    self::oneLine($e->getMessage()),
                    $display,
                ),
            );
        };
    }

    /**
     * The row a settled handoff lands as on a headless driver, verdict
     * carried (ISS-097): a handoff that opened no session FAILED, and the
     * renderer paints flagged rows in the error colour. The teleport arm
     * carries no local session id at all, so its verdict rides $error.
     */
    public static function row(mixed $msg): ?Message
    {
        if (!$msg instanceof HandoffSeededMsg) {
            return null;
        }

        return Message::assistant(self::describe($msg))->withUiOnly()->withError(self::isFailure($msg));
    }

    /** Whether a settled handoff FAILED, on either arm (the ISS-097 verdict). */
    private static function isFailure(HandoffSeededMsg $msg): bool
    {
        return $msg->remoteUrl !== null ? $msg->error !== null : $msg->sessionId === null;
    }

    /**
     * The row a landing adds: where the work went, or why it did not. A TUI
     * that moved onto the new session reads it there; a headless host, whose
     * session id is fixed for life, leaves the new one for a client to open.
     * A teleport never moved anything locally, so it reports its attach line.
     */
    public static function describe(HandoffSeededMsg $msg): string
    {
        if ($msg->remoteUrl !== null) {
            return $msg->error === null
                ? $msg->seed
                : Lang::t('cmd.handoff.remote.failed', ['reason' => $msg->error]);
        }

        if ($msg->sessionId === null) {
            return Lang::t('host.handoff.failed', ['reason' => $msg->error ?? Lang::t('host.handoff.no_session_opened')]);
        }

        $line = Lang::t($msg->modelWritten ? 'host.handoff.done.model' : 'host.handoff.done.mechanical', [
            'id' => $msg->sessionId,
            'from' => $msg->fromSessionId,
        ]);

        return $line . ($msg->error === null ? '.' : Lang::t('host.handoff.done.note', ['note' => $msg->error]));
    }

    private static function oneLine(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', Sanitize::untrusted($text)));

        return $line === '' ? Lang::t('host.handoff.no_reason') : mb_substr($line, 0, 200);
    }
}
