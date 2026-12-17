<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Pruning;

use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Util\TokenEstimate;

/**
 * When to remind the model that its context is filling up, and where the
 * reminder sits (roadmap 3.B-4, DCP §13.2 E / §4.7) — the model's own
 * context-management tools (`Prune`, and `Compress` when it is offered) are
 * worth nothing if it never thinks to use them.
 *
 * ANCHORED, NOT APPENDED. A reminder is not a row added to the end of each
 * request — that would move along the tail and rewrite the bytes the provider
 * cached on every step. {@see decide()} instead ANCHORS a nudge on one row
 * the model has read (a tool result or a user prompt, by its
 * {@see ContextLedger::rowKeys()} key) and the {@see ContextProjector}
 * appends the nudge's fixed text to that row on every later request: one
 * row's bytes change, once. NEVER on an assistant row — a request that ends
 * on a synthetic assistant turn is a "prefill" some providers reject (DCP
 * #520), and the projector only renders nudges on tool results and user rows.
 *
 * THE RULES (DCP's, with candy-code's tool rows standing in for its
 * messages):
 * - only in the `auto` pruning mode — `manual` and `off` are the person's
 *   own management, and get no reminders;
 * - right after a successful `Prune` or `Compress` call, every anchor is
 *   cleared and none is added: the COOLDOWN — the model just acted;
 * - below the minimum ({@see MIN_PERCENT_OF_COMPACTION} of the point where
 *   automatic compaction fires) nothing is added;
 * - above the maximum ({@see MAX_PERCENT_OF_COMPACTION} of that point) the
 *   newest row gets a {@see KIND_LIMIT} nudge;
 * - nothing is added while there is nothing worth pruning: when the tool
 *   outputs the model could still prune come to less than
 *   {@see PruningPolicy::MIN_FREED_TOKENS} (prompts, protected outputs and
 *   pruned ones do not count), or when its newest `Prune`/`Compress` call
 *   failed and fewer than {@see ITERATION_THRESHOLD} tool results have
 *   arrived since — see {@see worthManaging()};
 * - in between, a turn's prompt gets a {@see KIND_TURN} nudge, and a run of
 *   {@see ITERATION_THRESHOLD} tool results since the last prompt gets a
 *   {@see KIND_ITERATION} nudge on the newest;
 * - a new anchor needs {@see NUDGE_FREQUENCY} rows since the last one, so a
 *   long run is reminded at a steady pace rather than on every step.
 *
 * The texts are constants ({@see text()}), pure functions of the kind, so an
 * anchored row renders the same bytes on every request.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final readonly class NudgePolicy
{
    public const KIND_TURN = 'turn';

    public const KIND_ITERATION = 'iteration';

    public const KIND_LIMIT = 'limit';

    /**
     * The minimum, as a percentage of the token count at which automatic
     * compaction fires: below it the context is not worth managing yet.
     *
     * WHY A SHARE OF THE COMPACTION POINT AND NOT A FIXED FIGURE. The limits
     * used to be 60,000 and 120,000 tokens, set when compaction fired far
     * lower. With compaction at 200,000 tokens on a 744K window, every anchor
     * past 120K carried "past its working limit, manage it NOW" for the whole
     * stretch before compaction — measured in one session as 191 `Prune`
     * calls in 1,612 tool calls, 35 of them refused for having nothing to
     * prune, and each successful one a prompt-cache rewrite. Tied to the
     * compaction point, the strong reminder comes only just before compaction
     * would do the job anyway, whatever the cap or window.
     */
    public const MIN_PERCENT_OF_COMPACTION = 60;

    /** The maximum, likewise: above it every new anchor is the strong {@see KIND_LIMIT} one. */
    public const MAX_PERCENT_OF_COMPACTION = 90;

    /** Rows (tool results and prompts) between two anchors. */
    public const NUDGE_FREQUENCY = 5;

    /** Tool results since the last prompt that make an {@see KIND_ITERATION} nudge due. */
    public const ITERATION_THRESHOLD = 10;

    /** The tag the text is wrapped in, so the model can tell it from tool output. */
    public const OPEN = '<context-reminder>';

    public const CLOSE = '</context-reminder>';

    private const TEXTS = [
        self::KIND_LIMIT => 'Your context is past its working limit. Manage it NOW, before more exploration: '
            . 'Prune the tool outputs you are finished with (each ends with a <ctx-ref r="N"/> tag; distill the '
            . 'ones whose facts you still need), and, when the Compress tool is offered, compress the oldest '
            . 'closed range of the conversation into an exhaustive summary. If you are mid-way through an '
            . 'atomic change, finish that step first, then manage the context.',
        self::KIND_TURN => 'Your context is growing. Before you continue, look for tool outputs you are '
            . 'finished with and Prune them (distill what you still need), and, when the Compress tool is '
            . 'offered, compress closed ranges that no longer bear on this request. Keep whatever you will '
            . 'edit against or quote exactly.',
        self::KIND_ITERATION => 'You have been working for a while since the last prompt. If a portion of '
            . 'this run is closed — research finished before implementation, a dead end — Prune or distill '
            . 'its tool outputs now (or compress it, when the Compress tool is offered). Do this alongside '
            . 'your next real tool call.',
    ];

    /** The names of the tools whose successful call starts the cooldown. */
    private const MANAGEMENT_TOOLS = ['Prune', 'Compress'];

    private function __construct(
        public int $minContextTokens,
        public int $maxContextTokens,
        public int $nudgeFrequency,
        public int $iterationThreshold,
    ) {
    }

    /** The policy for the default automatic-compaction point ({@see CompactorConfig::DEFAULT_COMPACTION_TOKENS}). */
    public static function new(): self
    {
        return self::forCompactionAt(CompactorConfig::DEFAULT_COMPACTION_TOKENS);
    }

    /**
     * The policy for a context that compacts automatically at $tokens: the
     * minimum and maximum at {@see MIN_PERCENT_OF_COMPACTION} and
     * {@see MAX_PERCENT_OF_COMPACTION} of it.
     */
    public static function forCompactionAt(int $tokens): self
    {
        $tokens = max(0, $tokens);

        return new self(
            intdiv($tokens * self::MIN_PERCENT_OF_COMPACTION, 100),
            intdiv($tokens * self::MAX_PERCENT_OF_COMPACTION, 100),
            self::NUDGE_FREQUENCY,
            self::ITERATION_THRESHOLD,
        );
    }

    public function withContextTokens(int $min, int $max): self
    {
        $min = max(0, $min);

        return new self($min, max($min, $max), $this->nudgeFrequency, $this->iterationThreshold);
    }

    public function withNudgeFrequency(int $rows): self
    {
        return new self($this->minContextTokens, $this->maxContextTokens, max(1, $rows), $this->iterationThreshold);
    }

    public function withIterationThreshold(int $results): self
    {
        return new self($this->minContextTokens, $this->maxContextTokens, $this->nudgeFrequency, max(1, $results));
    }

    /** Whether $kind is one this policy writes. */
    public static function isKind(string $kind): bool
    {
        return isset(self::TEXTS[$kind]);
    }

    /** The fixed text of a $kind nudge, wrapped in its tag; '' for no kind. */
    public static function text(string $kind): string
    {
        return isset(self::TEXTS[$kind]) ? self::OPEN . "\n" . self::TEXTS[$kind] . "\n" . self::CLOSE : '';
    }

    /** $content with the $kind nudge on its own last lines. Idempotent. */
    public static function appendTo(string $content, string $kind): string
    {
        $text = self::text($kind);
        if ($text === '' || str_ends_with($content, $text)) {
            return $content;
        }

        return $content === '' ? $text : $content . "\n" . $text;
    }

    /**
     * $text with every reminder block the model echoed removed (DCP #608:
     * models copy whole reminder blocks into their replies).
     */
    public static function stripFrom(string $text): string
    {
        if (!str_contains($text, self::OPEN)) {
            return $text;
        }

        return preg_replace('/\n?' . preg_quote(self::OPEN, '/') . '.*?' . preg_quote(self::CLOSE, '/') . '/s', '', $text) ?? $text;
    }

    /**
     * The anchors to add before the next request — or the cooldown's clear —
     * as a delta the turn applies to its ledger; an empty delta when nothing
     * is due.
     *
     * @param int                $tokens   the context's size now, in tokens:
     *                                     the provider's count for the last
     *                                     request plus an estimate of what
     *                                     came since
     * @param list<TypedMessage> $messages the rows the next request is built from
     */
    public function decide(int $tokens, array $messages, ContextLedger $ledger): LedgerDelta
    {
        $delta = LedgerDelta::new();
        if ($ledger->effectiveMode() !== PruningMode::Auto) {
            return $delta;
        }
        $messages = array_values($messages);

        if (self::justManaged($messages)) {
            return $ledger->nudges === [] ? $delta : $delta->withNudgesCleared();
        }
        if ($tokens <= $this->minContextTokens) {
            return $delta;
        }
        if (!$this->worthManaging($messages, $ledger)) {
            return $delta;
        }

        $keys = ContextLedger::rowKeys($messages, true);
        if ($keys === []) {
            return $delta;
        }
        $positions = array_keys($keys);
        $lastAnchor = null;
        foreach ($keys as $index => $key) {
            if (isset($ledger->nudges[$key])) {
                $lastAnchor = $index;
            }
        }
        $since = $lastAnchor === null
            ? PHP_INT_MAX
            : \count(array_filter($positions, static fn (int $index): bool => $index > $lastAnchor));
        if ($since < $this->nudgeFrequency) {
            return $delta;
        }

        $newest = $positions[array_key_last($positions)];
        if ($tokens > $this->maxContextTokens) {
            return $delta->withNudge($keys[$newest], self::KIND_LIMIT);
        }

        // The newest prompt, and how many tool results came after it.
        $prompt = null;
        foreach ($keys as $index => $key) {
            if ($messages[$index] instanceof UserMessage) {
                $prompt = $index;
            }
        }
        $resultsSince = 0;
        $lastAssistant = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage) {
                $lastAssistant = $index;
            }
            if ($message instanceof ToolResultMessage && ($prompt === null || $index > $prompt)) {
                $resultsSince++;
            }
        }

        if ($prompt !== null && ($lastAssistant === null || $lastAssistant < $prompt)) {
            return $delta->withNudge($keys[$prompt], self::KIND_TURN);
        }
        if ($resultsSince >= $this->iterationThreshold && $messages[$newest] instanceof ToolResultMessage) {
            return $delta->withNudge($keys[$newest], self::KIND_ITERATION);
        }

        return $delta;
    }

    /**
     * Whether a reminder could lead anywhere: a nudge the model cannot act on
     * only spends its steps on refused `Prune` calls.
     *
     * Two answers are "no". The newest `Prune`/`Compress` call FAILED (it was
     * refused: protected rows, prompts, outputs too small) and fewer than
     * {@see $iterationThreshold} tool results have come since, so nothing new
     * has arrived to prune. Or the outputs still prunable — tool results that
     * are not already pruned and not from a protected tool
     * ({@see PruningPolicy::PROTECTED_TOOLS}, plus the management tools
     * themselves, which `Prune` refuses the same way) — come to less than
     * {@see PruningPolicy::MIN_FREED_TOKENS}, the least a prune must free to be
     * worth the cache rewrite it causes. The count is an upper bound: an output
     * inside a compressed range still counts, so this errs towards reminding.
     *
     * @param list<TypedMessage> $messages
     */
    private function worthManaging(array $messages, ContextLedger $ledger): bool
    {
        $managing = [];
        $failedAt = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls() ?? [] as $call) {
                    if ($call instanceof ToolCall && \in_array($call->name(), self::MANAGEMENT_TOOLS, true)) {
                        $managing[$call->id()] = true;
                    }
                }
            } elseif ($message instanceof ToolResultMessage && isset($managing[$message->toolCallId()])) {
                $failedAt = $message->isError() ? $index : null;
            }
        }
        if ($failedAt !== null) {
            $since = 0;
            foreach (\array_slice($messages, $failedAt + 1) as $message) {
                if ($message instanceof ToolResultMessage && !isset($managing[$message->toolCallId()])) {
                    $since++;
                }
            }
            if ($since < $this->iterationThreshold) {
                return false;
            }
        }

        $policy = PruningPolicy::new();
        $calls = ContextProjector::callsById($messages);
        $prunable = 0;
        foreach ($messages as $message) {
            if (!$message instanceof ToolResultMessage || $ledger->isPruned($message->toolCallId())) {
                continue;
            }
            $tool = ($calls[$message->toolCallId()] ?? null)?->name() ?? '';
            if ($policy->isProtected($tool) || \in_array($tool, self::MANAGEMENT_TOOLS, true)) {
                continue;
            }
            $prunable += TokenEstimate::ofText($message->content());
            if ($prunable >= PruningPolicy::MIN_FREED_TOKENS) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the newest step called `Prune` or `Compress` and one of those
     * calls succeeded — the cooldown.
     *
     * @param list<TypedMessage> $messages
     */
    private static function justManaged(array $messages): bool
    {
        $step = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage) {
                $step = $index;
            }
        }
        if ($step === null) {
            return false;
        }
        $managing = [];
        foreach ($messages[$step]->toolCalls() ?? [] as $call) {
            if ($call instanceof ToolCall && \in_array($call->name(), self::MANAGEMENT_TOOLS, true)) {
                $managing[$call->id()] = true;
            }
        }
        foreach (\array_slice($messages, $step + 1) as $message) {
            if ($message instanceof ToolResultMessage && isset($managing[$message->toolCallId()]) && !$message->isError()) {
                return true;
            }
        }

        return false;
    }
}
