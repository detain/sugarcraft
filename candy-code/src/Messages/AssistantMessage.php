<?php

declare(strict_types=1);

namespace SugarCraft\Code\Messages;

use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Usage;
use SugarCraft\Core\Concerns\Mutable;

final readonly class AssistantMessage implements Message
{
    use Mutable;

    public function __construct(
        private string $content,
        private ?array $toolCalls = null,
        private ?string $reasoning = null,
        /**
         * What this ONE provider call cost, as the provider counted it, or
         * null when it reported nothing (Phase 5 item 7).
         * {@see \SugarCraft\Code\Runtime} sets it from
         * {@see \SugarCraft\Code\Providers\CompleteResponse}; until it did,
         * the count and cost every provider already returns were dropped here
         * and no caller could see them at all - the same silent conversion
         * loss {@see \SugarCraft\Code\Message::$reasoning} was added to fix
         * one seam further out.
         *
         * Per CALL, not per turn: {@see \SugarCraft\Code\Backend\EngineBackend::complete()}
         * runs up to `$maxSteps` of these and is where they are summed.
         */
        private ?Usage $usage = null,
        /**
         * Whether the provider ended this call at the OUTPUT ceiling -
         * E707 (round 81), folded from {@see
         * \SugarCraft\Code\Providers\CompleteResponse::$truncated} across a
         * turn's chunks. True means the wire said the reply was cut short;
         * false means either a clean end or that this provider's wire could
         * not report it. Deliberately NOT part of {@see toArray()}: the stop
         * verdict is accounting, not conversation content, exactly like
         * $usage above - replaying it into the next request would tell the
         * model about a limit it did not hit.
         */
        private bool $lengthStopped = false,
        /**
         * CTX-1 (§6.3): the signed thinking blocks this call produced, in
         * the Anthropic wire's own shape (see {@see
         * \SugarCraft\Code\Providers\CompleteResponse::$thinkingBlocks} for
         * the two block shapes and why a signature is what makes a block
         * replayable). The Messages wire replays them as the assistant
         * turn's LEADING content blocks when extended thinking is enabled -
         * dropping them here would 400 every tool turn of a thinking
         * conversation. `[]` on every message not produced by a
         * thinking-enabled Anthropic-family call.
         */
        private array $thinkingBlocks = [],
        /**
         * {@see RowOrigin::Carried} on the row a host compaction carries the
         * user's messages in, null on every other. Bookkeeping of the harness,
         * so not part of {@see toArray()}.
         */
        private ?RowOrigin $origin = null,
    ) {}

    /** What the harness recorded about this row - see the constructor's $origin docblock. */
    public function origin(): ?RowOrigin
    {
        return $this->origin;
    }

    /** The same step with $origin recorded. */
    public function withOrigin(?RowOrigin $origin): self
    {
        return $this->mutate(['origin' => $origin]);
    }

    /**
     * True when the provider stopped this call at its output limit - see the
     * constructor's $lengthStopped docblock for what false does and does not
     * prove.
     */
    public function lengthStopped(): bool
    {
        return $this->lengthStopped;
    }

    /**
     * This call's provider-counted usage, or null when none was reported - see
     * the constructor's $usage docblock and {@see Usage} on why null and zero
     * are deliberately different answers.
     */
    public function usage(): ?Usage
    {
        return $this->usage;
    }

    public function role(): string
    {
        return 'assistant';
    }

    public function content(): string
    {
        return $this->content;
    }

    public function toolCalls(): ?array
    {
        return $this->toolCalls;
    }

    public function reasoning(): ?string
    {
        return $this->reasoning;
    }

    /**
     * This call's signed thinking blocks for replay - see the constructor's
     * $thinkingBlocks docblock. Never null, often empty.
     *
     * @return array<int, array<string, mixed>>
     */
    public function thinkingBlocks(): array
    {
        return $this->thinkingBlocks;
    }

    /**
     * The same step carrying $toolCalls instead (null for none) - how
     * {@see HistorySanitizer} renames a call id an older transcript used
     * twice (step 0.2). Everything else, accounting and signed thinking
     * blocks included, is kept: a rename rewrites the tool_use block's id
     * and MUST NOT strand the thinking blocks that the same signed turn
     * produced, or the replay that 400s is worse than the duplicate id was.
     */
    public function withToolCalls(?array $toolCalls): self
    {
        return $this->mutate(['toolCalls' => $toolCalls]);
    }

    /**
     * The wire shape a provider is sent. Deliberately carries NO `usage`
     * key: this is what goes back INTO the next request, and a turn's cost
     * is engine-side accounting rather than conversation content. Adding it
     * here would put the previous call's bill into the next call's prompt.
     *
     * CTX-1: `thinkingBlocks` DOES belong, because unlike usage it is
     * conversation content in the protocol's own sense - the Messages wire
     * consumes it, and a rehydrated transcript that lost it could not
     * replay the turn. Readers must take it TOLERANTLY
     * (`$row['thinkingBlocks'] ?? []`): every transcript written before
     * CTX-1 lacks the key, and `[]` is the correct meaning of "legacy row".
     */
    public function toArray(): array
    {
        return [
            'role' => 'assistant',
            'content' => $this->content,
            'tool_calls' => $this->toolCalls,
            'reasoning' => $this->reasoning,
            'thinkingBlocks' => $this->thinkingBlocks,
        ];
    }
}
