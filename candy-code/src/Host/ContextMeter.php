<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\ContextAnchor;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Context\ContextOccupancy;
use SugarCraft\Code\Context\ContextPressure;
use SugarCraft\Code\Context\ContextWindow;
use SugarCraft\Code\Context\HistoryMemo;
use SugarCraft\Code\Context\IdleCompactionPolicy;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\UsageUpdated;
use SugarCraft\Code\Message;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Util\TokenEstimate;

/**
 * How full a session's context window is: the one occupancy figure every
 * context tier and readout reads, anchored on what the provider really counted
 * ({@see occupancy()}), the window it is measured against, and the
 * idle-compaction question asked of the pair (roadmap O-2c).
 *
 * WHY IT LEFT {@see Chat}. The arithmetic never needed a screen — it reads a
 * history, a backend and one anchor — but it lived as Chat privates, so a host
 * running sessions without a TUI (the server Appendix O designs) would have
 * had to re-spell it, and two spellings of a tier's numerator is how the 70%
 * reminder and the 85% compaction drift into measuring different things.
 * Chat now delegates every one of these figures here and keeps its methods'
 * names as thin delegates, because tests and docs cite them.
 *
 * STATELESS BY DESIGN. One meter serves every session of a workspace — it is
 * registered once on {@see WorkspaceContext} and read through
 * {@see WorkspaceContext::service()} — so the per-session state (the history
 * and its {@see ContextAnchor}) stays on the session
 * and is handed in. Nothing here mutates, which is what lets a forked turn
 * child and the parent agree without coordinating.
 */
final class ContextMeter
{
    /**
     * Audit 15b-15: what one attached image is counted as by
     * {@see rawTokens()}. Anthropic bills an image at roughly
     * width×height/750 tokens and downscales anything past ~1.15 megapixels,
     * which caps one image near 1,600; OpenAI's high-detail tiling lands in the
     * same range for a typical screenshot. The cap is the honest flat figure:
     * an estimate that errs high fires a tier a little early, one that errs
     * low lets a session of screenshots overrun the window.
     */
    public const IMAGE_ATTACHMENT_TOKEN_ESTIMATE = 1600;

    /**
     * CTX-2: a PDF's contribution when it is NOT on a document-capable wire.
     * The text heuristic must never run over binary bytes — both because the
     * answer is meaningless and because scanning megabytes of PDF on every
     * tier read is a stall — so a document gets a flat floor estimate, the
     * same shape the image branch answers with.
     */
    public const DOCUMENT_ATTACHMENT_TOKEN_ESTIMATE = 1600;

    /**
     * Each sent row's share of {@see rawTokens()}, kept per row.
     *
     * WHY. The status bar asks for the estimate on every frame, twice (the
     * figure and its percentage), and the estimate used to re-read every
     * row's text each time, so a frame's cost grew with the transcript's
     * size: on KeyHelpTest's 2,400-row history it was 72% of the test. A
     * {@see Message} and its {@see Attachment}s are readonly, so a row's
     * share is fixed once computed, and a WeakMap lets go of the row when
     * the transcript does. It caches a pure function of the row, so the
     * meter stays stateless in the sense above: no session's figure depends
     * on anything another session did.
     *
     * @var \WeakMap<Message, int>|null
     */
    private static ?\WeakMap $rowShares = null;

    /**
     * Each row's tool-call argument share, cached for the same reason as
     * {@see $rowShares}.
     *
     * @var \WeakMap<Message, int>|null
     */
    private static ?\WeakMap $argumentShares = null;

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * The content proxy — {@see TokenEstimate::ofText()} (chars/4 for
     * ASCII/Latin, heavier per character for CJK, other scripts and emoji)
     * + 10 per message, plus every inlined attachment.
     *
     * The same figure as {@see ContextCompactor}'s countTokens() since
     * 15b-13-rem, over the same rows: UI-only rows are skipped here, and the
     * compactor is never handed them.
     *
     * @param list<Message> $history
     */
    public function rawTokens(array $history): int
    {
        // A UI-only row is never sent (audit 15b-03), so it occupies none
        // of the window this estimates.
        // The walk itself is kept per history too ({@see HistoryMemo}): the
        // shares are cached, but visiting every row on every frame was still
        // a cost that grew with the session.
        return HistoryMemo::remember(null, 'meter.raw', $history, static function () use ($history): int {
            self::$rowShares ??= new \WeakMap();
            $total = 0;
            foreach ($history as $msg) {
                if ($msg->uiOnly) {
                    continue;
                }
                $total += self::$rowShares[$msg] ??= self::rowShare($msg);
            }

            return $total;
        });
    }

    /**
     * One sent row's tokens: its text and its inlined attachments.
     *
     * Script-weighted, not codepoints/4 (audit 15b-13); S-X09: the +10
     * role-overhead law is shared with ContextCompactor through
     * TokenEstimate::ofMessages().
     */
    private static function rowShare(Message $msg): int
    {
        $total = TokenEstimate::ofMessages([$msg->content]);
        // Audit 15b-15: an attached file is inlined into the request and
        // an image billed as image tokens, so both occupy the window - a
        // 256 KiB `@file` must reach the tiers, not hide behind a short
        // prompt.
        foreach ($msg->attachments as $attachment) {
            if (!$attachment instanceof Attachment || $attachment->data === null) {
                continue;
            }
            // CTX-2: a document's bytes are binary too - flat floor, never
            // the text heuristic.
            if ($attachment->type === AttachmentType::Document) {
                $total += self::DOCUMENT_ATTACHMENT_TOKEN_ESTIMATE;

                continue;
            }
            $total += $attachment->type === AttachmentType::Image
                ? self::IMAGE_ATTACHMENT_TOKEN_ESTIMATE
                : TokenEstimate::ofText($attachment->data);
        }

        return $total;
    }

    /**
     * The history's share of the next request: {@see rawTokens()} plus every
     * tool-call argument the rows carry (a Write payload, an Edit's strings —
     * they travel beside the content, so the content tally misses them,
     * ISS-015), less what the context ledger prunes out of the wire.
     *
     * @param list<Message> $history
     * @param int $prunedTokens the ledger's live freed figure
     *        ({@see \SugarCraft\Code\Context\Pruning\ContextLedger::wireFreedTokens()})
     */
    public function wireTokens(array $history, int $prunedTokens = 0): int
    {
        $arguments = HistoryMemo::remember(null, 'meter.arguments', $history, static function () use ($history): int {
            self::$argumentShares ??= new \WeakMap();
            $arguments = 0;
            foreach ($history as $msg) {
                if ($msg->uiOnly || $msg->toolCalls === []) {
                    continue;
                }
                $arguments += self::$argumentShares[$msg] ??= self::argumentShare($msg);
            }

            return $arguments;
        });

        return max(0, $this->rawTokens($history) + $arguments - max(0, $prunedTokens));
    }

    /**
     * How many tokens the next request carries — the one figure the status
     * bar, the context pane and every compaction tier read.
     *
     * Anchored when $anchor still covers $history: the provider's own count
     * of the last request plus the estimate of what the history gained or
     * lost since ({@see wireTokens()} now less what it was then). A removal
     * since — a prune, a dropped row — subtracts in the same unit it was
     * added in. Otherwise the estimate alone: $overheadTokens (the system
     * prompt, tool schemas, memory and skills the last context measurement
     * priced; 0 when none was taken) plus the wire.
     *
     * @param list<Message> $history
     */
    public function occupancy(array $history, ?ContextAnchor $anchor, int $overheadTokens = 0, int $prunedTokens = 0): ContextOccupancy
    {
        $wire = $this->wireTokens($history, $prunedTokens);
        if ($anchor !== null && $anchor->covers($history)) {
            // Never below the history alone: a delta can over-subtract when
            // the estimate ran high on the rows that left, and the request
            // can never be smaller than the rows it still carries.
            return new ContextOccupancy(max($wire, $anchor->promptTokens + $wire - $anchor->wireTokens), true, $wire);
        }

        return new ContextOccupancy(max(0, $overheadTokens) + $wire, false, $wire);
    }

    /**
     * The anchor a settled request gives: $stepUsage is the LAST step's usage
     * (one request, never the turn's sum) and $sent the history that request
     * was built from. Null when the provider reported no prompt figure.
     *
     * @param list<Message> $sent
     */
    public function anchor(?Usage $stepUsage, array $sent, int $prunedTokens = 0): ?ContextAnchor
    {
        return ContextAnchor::of($stepUsage, $sent, $this->wireTokens($sent, $prunedTokens));
    }

    /**
     * The reading of a turn in flight, or null when nothing was measured yet:
     * the engine already measures every step's request (anchored on the
     * provider's count of the step before, {@see \SugarCraft\Code\Context\ContextPressure}),
     * and once a step's response is billed its own prompt figure is newer
     * still. The host's history does not hold the turn's rows until it
     * settles, so its own estimate would lag the turn by every step.
     */
    public static function liveOccupancy(?StepStarted $step, ?UsageUpdated $usage): ?ContextOccupancy
    {
        $billed = $usage === null ? null : ContextPressure::promptTokensOf($usage->usage);
        if ($billed !== null && $billed > 0 && ($step === null || $usage->step >= $step->step)) {
            return new ContextOccupancy($billed, true, 0);
        }
        $pressure = $step?->pressure;
        if ($pressure === null) {
            return null;
        }

        return new ContextOccupancy($pressure->tokens, $pressure->anchorTokens !== null, $pressure->deltaTokens);
    }

    /** One row's tool-call arguments at script weight. */
    private static function argumentShare(Message $msg): int
    {
        $total = 0;
        foreach ($msg->toolCalls as $call) {
            if ($call instanceof ToolCall && $call->arguments !== []) {
                $total += TokenEstimate::ofText((string) json_encode($call->arguments));
            }
        }

        return $total;
    }

    /**
     * The window every context tier is a percentage of: the backend's
     * provider-reported context window when it implements
     * {@see \SugarCraft\Code\Backend\ReportsContextWindow} and reports a
     * positive one, else {@see ContextWindow::FALLBACK_TOKENS}. The figure is
     * MODEL-AWARE and provider-reported; no literal here is a contract.
     */
    public function limit(Backend $backend): int
    {
        return ContextWindow::ofBackend($backend);
    }

    /**
     * Whether the idle-compaction prompt is due: idle longer than
     * $idleSeconds AND the estimate past the whole window. The caller supplies
     * the limit because the backend is what it can see, and the idle bound
     * because the session's settings are.
     *
     * @param int $idleSeconds the session's `compaction.idleOfferSeconds`
     *        ({@see \SugarCraft\Code\Context\CompactorConfig::$idleOfferSeconds}),
     *        else {@see IdleCompactionPolicy::IDLE_SECONDS}; `0` never offers
     */
    public function shouldPromptIdleCompaction(
        int $tokenCount,
        ?\DateTimeImmutable $lastActivityAt,
        int $tokenLimit,
        int $idleSeconds = IdleCompactionPolicy::IDLE_SECONDS,
    ): bool {
        return IdleCompactionPolicy::shouldPrompt($tokenCount, $lastActivityAt, $tokenLimit, idleSeconds: $idleSeconds);
    }
}
