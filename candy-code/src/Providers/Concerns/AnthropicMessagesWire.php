<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers\Concerns;

use SugarCraft\Async\JsonLines\Reader;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message;
use SugarCraft\Code\Messages\SystemMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\AttachmentEncoding;
use SugarCraft\Code\Providers\CacheBreakpoints;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\ContextOverflow;
use SugarCraft\Code\Providers\EffortBudget;
use SugarCraft\Code\Providers\ProviderException;
use SugarCraft\Code\Providers\ProviderStreamException;
use SugarCraft\Code\Providers\SseData;
use SugarCraft\Code\Providers\ThinkingCapability;
use SugarCraft\Code\Providers\TransientFailure;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Usage;

/**
 * The Anthropic Messages wire: request shaping, response parsing, streamed
 * event decoding, family pricing and prompt-cache marking.
 *
 * ISS-023 lifted this out of {@see \SugarCraft\Code\Providers\VertexProvider}
 * intact - the wire document is byte-identical to what that class built
 * before the move; only three labels changed shape, into the hooks below.
 * Two providers now speak it: Vertex's `:rawPredict` arm, and the native
 * `api.anthropic.com/v1/messages` endpoint in
 * {@see \SugarCraft\Code\Providers\AnthropicProvider}.
 *
 * WHY THE DOCUMENT IS NOT QUITE ENOUGH TO SHARE RAW
 * -------------------------------------------------
 * "Native Anthropic Messages body, passed through verbatim" is Vertex's own
 * description of `:rawPredict`, so the body itself has no Vertex flavoring -
 * but two wire-level details are genuinely per-host, and a trait cannot
 * guess them:
 *
 *   - WHERE THE MODEL TRAVELS. Vertex templates the model into the URL path
 *     and rejects a body `model` field, sending `anthropic_version` (the
 *     Vertex-spelled protocol marker, NOT Anthropic's own date string) as the
 *     body's first key. The native endpoint takes `model` in the body, names
 *     the protocol version in the `anthropic-version` REQUEST HEADER, and has
 *     no `anthropic_version` body key at all. So each host's opening keys are
 *     produced by {@see anthropicWireBodyPrelude()}, merged FIRST, and the
 *     shared builder below never mentions either spelling.
 *   - WHOSE NAME IS IN THE ERROR. Refusals and malformed-stream diagnostics
 *     name the transport that failed, because an operator greps for the arm
 *     they configured. {@see anthropicWireUnaryLabel()} and
 *     {@see anthropicWireStreamLabel()} supply it.
 *
 * CONTRACT ON THE USING CLASS. It must define the promoted private properties
 * `$defaultModel` (string), `$modelPrices` (array) and `$promptCache` (bool)
 * with those meanings - traits read them directly, exactly as they did when
 * this code lived inline. Extended thinking is reached through the OVERRIDABLE
 * hook {@see anthropicThinkingBudget()} rather than a required property,
 * because only the native arm is configured for it today: a host that leaves
 * the hook alone sends the exact body it sent before CTX-1.
 */
trait AnthropicMessagesWire
{
    /**
     * The Gemini pair. A `publishers/google` model is NOT one protocol: the
     * PaLM 2 family answers `:predict` with the `instances` envelope, while
     * Gemini answers `:generateContent` / `:streamGenerateContent` with a
     * `contents` document. Both live under the same publisher, so the
     * publisher segment cannot select the protocol - the model family has to.
     * See {@see isGeminiModel()}.
     */
    public const METHOD_GENERATE_CONTENT = 'generateContent';
    public const METHOD_STREAM_GENERATE_CONTENT = 'streamGenerateContent';

    /**
     * SHL-3 T2: how many RAW bytes an image riding a tool_result may carry to
     * enter the model's context as an `image` block. The lineage is the 256KiB
     * contract of the text page - {@see FileMentions::TEXT_MAX_BYTES} - reused
     * rather than re-invented, and pinned equal to it by test. The tool's own
     * 5MiB cap ({@see FileMentions::IMAGE_MAX_BYTES}) governs the HUMAN display
     * channel; base64 bloat inside a prompt prefix is a MODEL cost, so the
     * model budget is the smaller number. An image between the two caps rides
     * to the human as always and stays caption-only text on this wire — the
     * caption states the visibility condition, so nothing is silently lost.
     */
    public const TOOL_RESULT_IMAGE_MAX_BYTES = 256 * 1024;

    /**
     * C-TOOL-2 (GAP-TL-20): how many RAW bytes a PDF riding a tool_result may
     * carry to enter the model's context as a `document` block. One mebibyte,
     * an ORDER OF MAGNITUDE below the 20MiB user @-mention cap
     * ({@see FileMentions::DOCUMENT_MAX_BYTES}) — and deliberately not that
     * cap: a user attachment is one-shot and user-controlled with its own
     * session budget ({@see \SugarCraft\Code\Backend\EngineBackend::DOCUMENT_BASE64_BUDGET}),
     * while a tool result's bytes re-send on EVERY follow-up provider call of
     * the turn they live in, and base64 inflates them ×1.33 on the wire. A
     * 20MiB PDF re-sent every step would price a single Read at thousands of
     * wasted tokens; 1MiB keeps the worst realistic spec-sheet PDF useful and
     * the repeat cost bounded. Pinned below the user cap by test. A PDF over
     * this budget answers with caption text only, never truncated bytes — a
     * cut PDF is not a PDF, the same doctrine as the image leg — and the
     * caption states the visibility condition, so nothing is silently lost.
     */
    public const TOOL_RESULT_DOCUMENT_MAX_BYTES = 1024 * 1024;

    private const PUBLISHER_ANTHROPIC = 'anthropic';
    private const PUBLISHER_GOOGLE = 'google';

    /** `max_tokens` is REQUIRED by the Anthropic Messages API - there is no server-side default to fall back to. */
    private const DEFAULT_MAX_TOKENS = 4096;
    private const DEFAULT_TEMPERATURE = 0.7;
    /**
     * CTX-1 (§6.3): the smallest `budget_tokens` the Messages API accepts for
     * extended thinking - it answers anything under 1024 with a 400, so the
     * floor is a protocol constant, not a taste level, and the boundary
     * parse in `ProviderFactory::configuredAnthropicThinkingBudget()` refuses
     * against this same number. PUBLIC because the factory's boundary parse
     * for the `anthropic` provider block and the constructor that trusts its
     * result both refuse against this one definition.
     */
    public const MIN_THINKING_BUDGET = 1024;
    /**
     * CTX-1: the Messages API requires `temperature: 1` whenever extended
     * thinking is enabled - any other value is a 400 - so a thinking request
     * overrides whatever temperature the caller asked for rather than being
     * refused for it.
     */
    private const THINKING_TEMPERATURE = 1.0;
    /**
     * E707 (round 81): the two vocabularies this class routes between for the
     * one event each - a reply stopped by the OUTPUT ceiling. Anthropic
     * publishers say `max_tokens` in `stop_reason`; Gemini publishers say
     * `MAX_TOKENS` in a candidate's `finishReason`. Both strings sit in one
     * set because the membership test is exact-case and they cannot collide.
     * Deliberately absent: `refusal`/`SAFETY`/`RECITATION` ends (a filter cut
     * is not a ceiling to raise) and `stop_sequence` (the model chose to
     * stop). The legacy PaLM `predict` route is absent for a different reason
     * - its documented answer carries no stop field to read; see
     * parseResponse()'s note.
     *
     * @var list<string>
     */
    private const TRUNCATED_STOP_REASONS = ['max_tokens', 'MAX_TOKENS'];

    // ---- C-TOOL-2.c: server-side web search (Anthropic's `web_search`) ----

    /** Versioned type string of Anthropic's server-side web search tool. */
    public const SERVER_WEB_SEARCH_TOOL_TYPE = 'web_search_20250305';

    /** The name the server tool answers to on the wire. */
    public const SERVER_WEB_SEARCH_TOOL_NAME = 'web_search';

    /** The LOCAL client tool the server declaration replaces, in place. */
    public const WEB_SEARCH_CLIENT_TOOL_NAME = 'WebSearch';

    /**
     * The stop reason that asks the CALLER to resend the same request with
     * the partial assistant reply appended verbatim: the server paused
     * mid-search and the turn is unfinished. Deliberately NOT in
     * {@see TRUNCATED_STOP_REASONS} - a pause is a continuation, not a
     * ceiling - and never a failure.
     */
    public const PAUSE_STOP_REASON = 'pause_turn';

    /**
     * How many continuation requests ONE paused turn may raise - a COUNT of
     * legs, not a duration: the standing E646 ban is on wall-clock kills of
     * LLM calls, and bounding the loop by requests is the sanctioned shape.
     * A turn still pausing when the budget runs out is disclosed in the
     * reply's Sources notice rather than retried forever.
     */
    public const MAX_PAUSED_TURN_CONTINUATIONS = 8;

    /**
     * Built-in USD-per-1K list rates, keyed by normalised model FAMILY
     * ({@see pricingFamily()}) => [input, output] (audit A15).
     *
     * WHY A TABLE AND NOT 0.0: `costPer1kTokens()` used to answer a flat
     * `0.0` "placeholder" for every model, so a paid Claude turn reported a
     * confident `$0.0000` with no {@see Usage::$unpricedModel} beside it - the
     * "free" reading of zero, not the "unknown" one - and neither the
     * EngineBackend mid-turn spend cap nor Chat's pre-flight cap could ever
     * trip on this provider. A family missing here is now UNPRICED (null), the
     * loud lower bound, never guessed.
     *
     * The figures are the publishers' GLOBAL-endpoint list rates as of the
     * October 2026 audit (Anthropic's per-model list price, which Vertex
     * charges on its global endpoint; Google's Gemini rates for prompts up
     * to 200k tokens). They are an APPROXIMATION in two known directions:
     * Vertex regional endpoints can carry a premium over the global rate, and
     * a Gemini prompt over 200k tokens bills a higher tier. Both under-state,
     * which is the safe side for a lower-bound readout; an operator who needs
     * the exact figure declares it in `$modelPrices`.
     *
     * Retired families (Claude 2, PaLM, Gemini 1.x) and anything newer than
     * this table (`gemini-3*`, …) are deliberately absent: unpriced, not
     * priced at a neighbour's rate.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    private const PRICE_TABLE = [
        'claude-fable-5-1' => [0.01, 0.05],
        'claude-fable-5' => [0.01, 0.05],
        'claude-opus-5-5' => [0.004, 0.02],
        'claude-opus-5' => [0.005, 0.025],
        'claude-opus-4-8' => [0.005, 0.025],
        'claude-opus-4-7' => [0.005, 0.025],
        'claude-opus-4-6' => [0.005, 0.025],
        'claude-opus-4-5' => [0.005, 0.025],
        'claude-opus-4-1' => [0.015, 0.075],
        'claude-opus-4' => [0.015, 0.075],
        'claude-3-opus' => [0.015, 0.075],
        'claude-sonnet-5-5' => [0.002, 0.01],
        'claude-sonnet-5' => [0.002, 0.01],
        'claude-sonnet-4-6' => [0.003, 0.015],
        'claude-sonnet-4-5' => [0.003, 0.015],
        'claude-sonnet-4' => [0.003, 0.015],
        'claude-3-7-sonnet' => [0.003, 0.015],
        'claude-3-5-sonnet' => [0.003, 0.015],
        'claude-3-sonnet' => [0.003, 0.015],
        'claude-haiku-4-5' => [0.001, 0.005],
        'claude-3-5-haiku' => [0.0008, 0.004],
        'claude-3-haiku' => [0.00025, 0.00125],
        'gemini-2.5-pro' => [0.00125, 0.01],
        'gemini-2.5-flash' => [0.0003, 0.0025],
        'gemini-2.5-flash-lite' => [0.0001, 0.0004],
        'gemini-2.0-flash' => [0.00015, 0.0006],
        'gemini-2.0-flash-lite' => [0.000075, 0.0003],
    ];
    /**
     * Built-in USD-per-1K CACHE rates, keyed by the same normalised family as
     * {@see PRICE_TABLE} => [read, write] (audit A15, the cache half).
     *
     * Claude: Anthropic's published multipliers on the family's own input
     * rate - a cache READ (`cache_read_input_tokens`) bills at 0.1x, a cache
     * WRITE (`cache_creation_input_tokens`, the default 5-minute TTL this
     * class asks for) at 1.25x. Claude 3 Haiku is the one family whose
     * published pair is not the multiplier ($0.03 / $0.30 per 1M on a $0.25
     * input), so its row carries those figures. Claude 3 Sonnet has no row:
     * it never offered prompt caching, and {@see NO_PROMPT_CACHE_FAMILIES}
     * keeps breakpoints off it.
     *
     * Gemini: the cached-input column of Google's sheet - 0.1x input on the
     * 2.5 family, 0.25x on 2.0 Flash. The write side is null because the
     * protocol reports no write count (implicit caching is free to write;
     * explicit caching bills STORAGE by the hour, which no per-request usage
     * document can carry). 2.0 Flash-Lite publishes no cached rate.
     *
     * A family with no row here bills its cache tokens at its own INPUT rate
     * ({@see cacheCostPer1kTokens()}): never a discount nobody published, and
     * never unpriced when the input rate is known.
     *
     * @var array<string, array{0: float, 1: ?float}>
     */
    private const CACHE_PRICE_TABLE = [
        'claude-fable-5-1' => [0.001, 0.0125],
        'claude-fable-5' => [0.001, 0.0125],
        'claude-opus-5-5' => [0.0004, 0.005],
        'claude-opus-5' => [0.0005, 0.00625],
        'claude-opus-4-8' => [0.0005, 0.00625],
        'claude-opus-4-7' => [0.0005, 0.00625],
        'claude-opus-4-6' => [0.0005, 0.00625],
        'claude-opus-4-5' => [0.0005, 0.00625],
        'claude-opus-4-1' => [0.0015, 0.01875],
        'claude-opus-4' => [0.0015, 0.01875],
        'claude-3-opus' => [0.0015, 0.01875],
        'claude-sonnet-5-5' => [0.0002, 0.0025],
        'claude-sonnet-5' => [0.0002, 0.0025],
        'claude-sonnet-4-6' => [0.0003, 0.00375],
        'claude-sonnet-4-5' => [0.0003, 0.00375],
        'claude-sonnet-4' => [0.0003, 0.00375],
        'claude-3-7-sonnet' => [0.0003, 0.00375],
        'claude-3-5-sonnet' => [0.0003, 0.00375],
        'claude-haiku-4-5' => [0.0001, 0.00125],
        'claude-3-5-haiku' => [0.00008, 0.001],
        'claude-3-haiku' => [0.00003, 0.0003],
        'gemini-2.5-pro' => [0.000125, null],
        'gemini-2.5-flash' => [0.00003, null],
        'gemini-2.5-flash-lite' => [0.00001, null],
        'gemini-2.0-flash' => [0.0000375, null],
    ];
    /**
     * Anthropic families on Vertex that never offered prompt caching, so a
     * `cache_control` mark is not sent to them (an unsupported model's answer
     * to one is not something this repo can measure without credentials, and
     * the safe reading of "unknown" is not to ask). Claude 3 Sonnet is the one
     * retired family Vertex served without it - retired enough that ISS-025
     * removed it from being this provider's factory default id.
     *
     * @var list<string>
     */
    private const NO_PROMPT_CACHE_FAMILIES = ['claude-3-sonnet'];
    /**
     * Whether this provider was built to mark prompt-cache breakpoints (the
     * `promptCache` setting). Whether a given request carries them also
     * depends on its model - see {@see marksPromptCache()}.
     */
    public function promptCache(): bool
    {
        return $this->promptCache;
    }
    public function model(): string
    {
        return $this->defaultModel;
    }
    /**
     * This provider answering for $model (roadmap 4.1-1): the capability
     * flags below read the configured id, so a model switch through
     * {@see \SugarCraft\Code\Backend\EngineBackend::withModel()} rebinds
     * them here instead of leaving them the old model's.
     */
    public function withModel(string $model): static
    {
        return new self(...array_merge(get_object_vars($this), ['defaultModel' => $model]));
    }
    /**
     * @return null|float USD per 1K tokens, or null when neither the operator
     *         `$modelPrices` map nor {@see PRICE_TABLE} names a rate for the
     *         model - the loud-unknown answer {@see ProviderInterface} asks
     *         for (audit A15: this used to be a flat placeholder `0.0`).
     *
     * Lookup order: the operator's entry for the RAW id, then the operator's
     * entry for the normalised family, then the built-in family row. Once
     * the operator NAMES a model (either spelling) that entry is
     * authoritative, exactly as in {@see OpenAIProvider::costPer1kTokens()}:
     * a rate that fails validation answers unpriced rather than falling back
     * to the shipped row it overrode.
     */
    public function costPer1kTokens(string $model, string $direction): ?float
    {
        if (array_key_exists($model, $this->modelPrices)) {
            return $this->declaredRate($model, $direction);
        }

        $family = self::pricingFamily($model);
        if (array_key_exists($family, $this->modelPrices)) {
            return $this->declaredRate($family, $direction);
        }

        $row = self::PRICE_TABLE[$family] ?? null;
        if ($row === null) {
            return null;
        }

        return $direction === 'input' ? $row[0] : $row[1];
    }
    /**
     * The price-table key a Vertex model id belongs to.
     *
     * Vertex ids carry release decorations the family does not:
     * `claude-sonnet-4-5@20250929`, `claude-3-5-sonnet-v2@20241022`,
     * `claude-opus-4-0`, `gemini-2.5-flash-001`, and a configured id may even
     * be a resource path. Each decoration is stripped ONCE, in a fixed order
     * (path, `@version`, `-vN[:M]`, `-YYYYMMDD`, a three-digit Gemini
     * revision, the `-0` alias), and the remainder must then EQUAL a table
     * key. Exact equality, not a prefix match, is the point: a prefix rule
     * would price an unknown `claude-sonnet-4-7` at the `claude-sonnet-4`
     * row, which is a guess presented as a measurement.
     */
    private static function pricingFamily(string $model): string
    {
        $id = strtolower(trim($model));

        $slash = strrpos($id, '/');
        if ($slash !== false) {
            $id = substr($id, $slash + 1);
        }

        $at = strpos($id, '@');
        if ($at !== false) {
            $id = substr($id, 0, $at);
        }

        foreach (['/-v\d+(?::\d+)?$/', '/-\d{8}$/', '/-\d{3}$/', '/-0$/'] as $decoration) {
            $id = (string) preg_replace($decoration, '', $id);
        }

        return $id;
    }
    /**
     * One operator-declared rate, per-1K, for a model the operator NAMED in
     * `$modelPrices`; null when the declaration fails validation. Same rule
     * as {@see OpenAIProvider}'s: zero is legal (a genuinely free model),
     * sign-flipped or non-finite rates go the loud unpriced road rather than
     * being floored by {@see Usage} into a fake-free 0.0.
     */
    private function declaredRate(string $key, string $direction): ?float
    {
        $entry = $this->modelPrices[$key];
        $declared = is_array($entry) ? ($entry[$direction] ?? null) : null;
        if (!is_numeric($declared)) {
            return null;
        }

        $rate = ((float) $declared) / 1000; // config speaks USD-per-1M

        return $rate >= 0.0 && is_finite($rate) ? $rate : null;
    }
    /**
     * USD per 1K CACHE tokens for `$model` (the cache half): `read`
     * prices `cache_read_input_tokens` / Gemini's `cachedContentTokenCount`,
     * `write` prices `cache_creation_input_tokens`. Null only when the rate it
     * resolves to is unknown or fails validation - the same loud unpriced road
     * as {@see costPer1kTokens()}.
     *
     * Lookup order mirrors costPer1kTokens(): an operator entry (raw id, then
     * family) is authoritative - its `cached` / `cacheWrite` rate when it
     * declares one, else its own `input` rate, because a named model's entry
     * replaces the built-in row and its cache discount together (exactly
     * {@see OpenAIProvider}'s `cached` rule). Then the built-in
     * {@see CACHE_PRICE_TABLE} row; then the family's input rate. Billing a
     * cache token at the input rate when no cache rate is on file overstates a
     * read and understates a write, which is the honest cost of not inventing
     * a figure; an operator who needs the exact one declares it.
     *
     * @param 'read'|'write' $kind
     */
    public function cacheCostPer1kTokens(string $model, string $kind): ?float
    {
        $declaredKey = $kind === 'read' ? 'cached' : 'cacheWrite';

        foreach ([$model, self::pricingFamily($model)] as $key) {
            if (!array_key_exists($key, $this->modelPrices)) {
                continue;
            }

            $entry = $this->modelPrices[$key];

            return is_array($entry) && array_key_exists($declaredKey, $entry)
                ? $this->declaredRate($key, $declaredKey)
                : $this->declaredRate($key, 'input');
        }

        $row = self::CACHE_PRICE_TABLE[self::pricingFamily($model)] ?? null;
        $rate = $row === null ? null : ($kind === 'read' ? $row[0] : $row[1]);

        return $rate ?? $this->costPer1kTokens($model, 'input');
    }
    /**
     * Does a request for `$model` carry prompt-cache breakpoints? Only on the
     * Anthropic arm (the one wire here that spells `cache_control`), only
     * with the `promptCache` setting on, and never for a family in
     * {@see NO_PROMPT_CACHE_FAMILIES}. An empty id is the configured default,
     * as on the wire ({@see MarksPromptCache}).
     */
    public function marksPromptCache(string $model): bool
    {
        $model = $model !== '' ? $model : $this->defaultModel;

        return $this->promptCache
            && $this->isAnthropicModel($model)
            && !in_array(self::pricingFamily($model), self::NO_PROMPT_CACHE_FAMILIES, true);
    }
    /**
     * Anthropic publisher models are the `claude-*` family; Vertex ids append
     * a version suffix (`claude-3-5-sonnet-v2@20241022`), so match on the
     * family name rather than an exact id list that would go stale on every
     * model release.
     */
    public function isAnthropicModel(string $model): bool
    {
        return str_contains(strtolower($model), 'claude');
    }
    /**
     * Roadmap 2.7-2: the Anthropic Messages API (rawPredict) continues a
     * trailing assistant turn as a prefill, so a cut-off Claude reply is asked
     * for its exact rest. Gemini and the legacy route take no prefill and are
     * asked with a user row instead. A Claude model that refuses prefill
     * outright answers with an error naming it, which
     * {@see ReplyContinuation::rejectsPrefill()} turns into the same fallback.
     */
    public function acceptsAssistantPrefill(string $model): bool
    {
        return $this->isAnthropicModel($model !== '' ? $model : $this->defaultModel);
    }
    /**
     * The model is a URI path segment on both `predict` and `rawPredict`, so
     * an empty one would be templated into a malformed endpoint rather than
     * rejected usefully. Falling back to the configured model keeps a caller
     * that only set the provider's model working.
     */
    private function modelId(CompleteRequest $request): string
    {
        return $request->model !== '' ? $request->model : $this->defaultModel;
    }
    // -------------------------------------------------------------------------
    // Anthropic (rawPredict / streamRawPredict) request shaping
    // -------------------------------------------------------------------------
    /**
     * CTX-1 (§6.3): the host's extended-thinking budget for THIS request's
     * wire, or null to send no `thinking` field at all (the default, and the
     * exact pre-CTX-1 body). A host that answers non-null commits to the
     * protocol triangle that {@see anthropicBody()} enforces - budget >=
     * 1024, temperature forced to 1, max_tokens raised above the budget -
     * and to replaying the signed blocks {@see anthropicBlocks()} carries.
     * The budget must be boundary-parsed or boundary-BUILT: a configured
     * value is trusted because the factory refuses a malformed
     * `thinkingBudget` at construction, and a PRV-2-derived value is safe
     * because {@see EffortBudget::thinkingTokens()} cannot answer below
     * the floor. A host whose budget depends on the request (the effort
     * tier) reads it here rather than in the body builder, so the body,
     * the ceiling raise and the replay gate all see ONE answer per request.
     */
    protected function anthropicThinkingBudget(CompleteRequest $request): ?int
    {
        return null;
    }
    /**
     * The native Anthropic Messages API document the wire expects.
     *
     * The host-specific opening keys come from
     * {@see anthropicWireBodyPrelude()}: Vertex must NOT carry a `model` key
     * (it templates the model into the URL and rejects the body field), while
     * the native endpoint requires one - the shared builder below stays out
     * of that decision.
     *
     * @throws \InvalidArgumentException when the transcript yields no turns.
     * @return array<string, mixed>
     */
    private function anthropicBody(CompleteRequest $request, bool $stream): array
    {
        // PRV-2 (§6.5): resolved ONCE so the body triangle and the signed-
        // block replay gate can never answer with two different budgets for
        // one request - the hook may now read the request's effort tier,
        // and a per-message re-read would be re-deriving, not caching.
        $thinkingBudget = $this->anthropicThinkingBudget($request);

        // C-PRV-5.a: the family table gets the last word before the triangle
        // is computed. A family that predates extended thinking answers as if
        // no budget existed at all - on `claude-3-5-*` a `thinking` arm is a
        // server-side 400, so a configured number or an effort tier is
        // DROPPED here, not resent. A family that thinks has its budget
        // clamped into the family's published output ceiling, with the
        // protocol floor standing under it. An id outside every known family
        // keeps the pre-C-PRV-5 behavior byte-for-byte: the table refuses
        // nothing it does not know. (modelId() is the same resolution the
        // cache-breakpoint mark below uses - request model first, default
        // second - so both read one answer.)
        $model = $this->modelId($request);
        $ceiling = ThinkingCapability::outputCeiling($model);

        if ($thinkingBudget !== null) {
            if ($ceiling !== null && !ThinkingCapability::supportsThinking($model)) {
                // A family the table KNOWS never to think: drop the number
                // whole. An id outside every family is not "a family that
                // never thinks" - it is a family the table cannot place - and
                // keeps its arm, per the table's own law of refusing nothing
                // it does not know.
                $thinkingBudget = null;
            } else {
                $thinkingBudget = max(
                    self::MIN_THINKING_BUDGET,
                    EffortBudget::capToCeiling($thinkingBudget, $ceiling)
                );
            }
        }

        $maxTokens = $thinkingBudget === null
            ? ($request->maxTokens ?? self::DEFAULT_MAX_TOKENS)
            : max($request->maxTokens ?? self::DEFAULT_MAX_TOKENS, $thinkingBudget + intdiv($thinkingBudget, 2));
        $maxTokens = EffortBudget::capToCeiling($maxTokens, $ceiling);

        if ($thinkingBudget !== null && $maxTokens <= $thinkingBudget) {
            // A budget pinned at the ceiling leaves the reply leg no room
            // under the clamp. The triangle is the protocol's, so the budget
            // yields one token below the ceiling - never below the floor -
            // and the single resolved value feeds the message walk, the
            // signed-block replay gate and the thinking arm alike.
            $thinkingBudget = max(self::MIN_THINKING_BUDGET, $maxTokens - 1);
        }

        $messages = $this->formatAnthropicMessages($request->messages, $thinkingBudget);

        if ($messages === []) {
            // `messages` must hold at least one turn - an empty list is a
            // server-side 400 with no useful detail. The condition is entirely
            // local (an empty transcript, or one that is nothing but
            // SystemMessages, which systemInstruction() hoists out), so say so
            // here instead of burning a round trip on an opaque error.
            throw new \InvalidArgumentException(sprintf(
                '%s: the Anthropic Messages API requires at least one user or '
                . 'assistant turn, but the transcript produced none (it was empty, or held only '
                . 'system messages - which are hoisted into the top-level "system" field).',
                $this->anthropicWireUnaryLabel()
            ));
        }

        // CTX-1 (§6.3): extended thinking, once the host's budget hook is on.
        // The protocol pins three fields together, so they move together:
        // `thinking.budget_tokens` must be >= MIN_THINKING_BUDGET,
        // `temperature` must be exactly 1, and `max_tokens` must be larger
        // than the budget - the answer cannot fit inside the thoughts. The
        // max_tokens floor of budget x 1.5 is deliberate headroom; C-PRV-5.a
        // then caps the field at the family's published output ceiling, which
        // CAN shrink an explicit request ceiling the raw `max()` above would
        // have sent, and the equal-to-ceiling collision above keeps the
        // triangle holding under that cap.
        // ($thinkingBudget and $maxTokens were resolved above the message walk.)

        $body = array_merge($this->anthropicWireBodyPrelude($request), [
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $thinkingBudget === null
                ? ($request->temperature ?? self::DEFAULT_TEMPERATURE)
                : self::THINKING_TEMPERATURE,
        ]);

        $system = $this->systemInstruction($request);
        if ($system !== null) {
            // P10.S1: with a structured block list on the request, the one
            // protocol here that speaks a block-array `system` expresses it
            // that way; without one, the field is the joined string, exactly
            // as every request this class built before the field existed.
            $body['system'] = $request->systemBlocks !== null && $request->systemBlocks !== []
                ? $this->systemBlockArray($request)
                : $system;
        }

        if ($thinkingBudget !== null) {
            $body['thinking'] = ['type' => 'enabled', 'budget_tokens' => $thinkingBudget];
        }

        if ($request->topP !== null) {
            $body['top_p'] = $request->topP;
        }

        if ($request->topK !== null) {
            $body['top_k'] = $request->topK;
        }

        $stopSequences = $this->stopSequences($request);
        if ($stopSequences !== []) {
            $body['stop_sequences'] = $stopSequences;
        }

        if ($request->tools !== null && $request->tools !== []) {
            $body['tools'] = $this->formatAnthropicTools($request->tools);
        }

        if ($this->marksPromptCache($this->modelId($request))) {
            $body = $this->withCacheBreakpoints($body);
        }

        if ($stream) {
            // `streamRawPredict` still needs the body to opt into SSE; without
            // it Vertex answers with one buffered document.
            $body['stream'] = true;
        }

        return $body;
    }
    /**
     * Marks the body's prompt-cache breakpoints through {@see CacheBreakpoints}
     * (audit A15) - the system prompt, the last tool and the conversation
     * tail, re-derived from scratch on every request, which is every step of
     * an agentic turn.
     *
     * CacheBreakpoints reads system as a `role: system` turn inside
     * `messages`, while this wire carries it as the top-level `system` field
     * (a system turn in `messages` is a 400). So the system blocks ride in as
     * the first turn and are lifted back out afterwards - the hazard the
     * class records (its mark would be lost on the joined-string arm) is
     * closed by always handing it, and taking back, the BLOCK form: a string
     * system becomes one text block, the same bytes.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function withCacheBreakpoints(array $body): array
    {
        $system = $body['system'] ?? null;
        $systemBlocks = is_string($system) ? [['type' => 'text', 'text' => $system]] : $system;

        $turns = $body['messages'];
        if (is_array($systemBlocks) && $systemBlocks !== []) {
            array_unshift($turns, ['role' => 'system', 'content' => $systemBlocks]);
        }

        $marked = (new CacheBreakpoints())->apply($turns, $body['tools'] ?? []);
        $messages = array_values($marked['messages']);

        if (is_array($systemBlocks) && $systemBlocks !== []) {
            $body['system'] = array_shift($messages)['content'];
        }

        $body['messages'] = $messages;

        if (isset($body['tools'])) {
            $body['tools'] = array_values($marked['tools']);
        }

        return $body;
    }
    /**
     * The assembled system instruction for EITHER envelope this class builds.
     *
     * Anthropic takes the system prompt as a TOP-LEVEL field - a `system`
     * role inside `messages` is a 400. Google's `instances` envelope has no
     * system role at all and carries the instruction in `instances[0].context`
     * ({@see googleBody()}). Both hoist, both join the same way, so there is
     * ONE joiner: any SystemMessage in the transcript is lifted out here and
     * joined onto the request's own systemPrompt, assembled prompt first, in
     * message order.
     *
     * P10.S1 ADDED A SHAPING TWIN, not a second joiner:
     * {@see systemBlockArray()} applies the SAME hoist predicate to the SAME
     * transcript when the request carries
     * {@see CompleteRequest::$systemBlocks}, cutting the blocks per block
     * instead of one joined string. The two are byte-faithful to each other by
     * construction, and
     * `ProviderRequestResponseTest::testVertexAnthropicSystemBlockArrayFoldsToTheExactBytesTheStringArmTransmits`
     * says so on the wire. The Google and Gemini arms still read only this
     * method, so a block-carrying request and a blockless one of the same
     * bytes transmit the same `context` / `systemInstruction` text there.
     *
     * WAS NAMED `anthropicSystem()` until the Google arm was fixed to
     * transmit at all - the prefix described the only caller it then had, not
     * what it computes.
     *
     * An empty-string systemPrompt and an empty-content SystemMessage each
     * contribute nothing, so a request carrying only those yields `null` and
     * neither envelope grows an empty system field. That guard
     * (`!== null && !== ''`) is the one Sglang, Custom and this class already
     * use; OpenAI and Bedrock check only `!== null`. This method keeps the
     * stricter of the two rather than inventing a third.
     */
    private function systemInstruction(CompleteRequest $request): ?string
    {
        $parts = [];

        if ($request->systemPrompt !== null && $request->systemPrompt !== '') {
            $parts[] = $request->systemPrompt;
        }

        foreach ($request->messages as $msg) {
            if ($msg instanceof SystemMessage && $msg->content() !== '') {
                $parts[] = $msg->content();
            }
        }

        return $parts === [] ? null : implode("\n\n", $parts);
    }
    /**
     * The top-level Anthropic `system` field as a per-block text array.
     *
     * One `['type' => 'text', 'text' => ...]` entry per
     * {@see CompleteRequest::$systemBlocks} element, in order, each text
     * verbatim: the blocks already carry their own inter-layer separators
     * as leading bytes (that is the DTO's cut), so nothing is joined here.
     * The non-empty block list stands in for the flat `systemPrompt` part
     * of {@see systemInstruction()}; every hoisted SystemMessage still
     * rides along — as one trailing block each, prefixed by the joiner's
     * single "\n\n" — so for any request whose blocks fold to its flat
     * string, concatenating these block texts reproduces exactly the
     * string the same request transmits with the blocks absent. The
     * `instances[0].context` and Gemini `systemInstruction` arms keep
     * taking that joined string unchanged (plan P10.S1: the block array
     * exists for the one protocol that can spell it).
     *
     * @return list<array{type: string, text: string}>
     */
    private function systemBlockArray(CompleteRequest $request): array
    {
        $blocks = [];

        foreach ($request->systemBlocks as $block) {
            $blocks[] = ['type' => 'text', 'text' => $block];
        }

        foreach ($request->messages as $msg) {
            if ($msg instanceof SystemMessage && $msg->content() !== '') {
                $blocks[] = ['type' => 'text', 'text' => "\n\n" . $msg->content()];
            }
        }

        return $blocks;
    }
    /**
     * @return array<int, string>
     */
    private function stopSequences(CompleteRequest $request): array
    {
        if (is_string($request->stop)) {
            return $request->stop === '' ? [] : [$request->stop];
        }

        if (is_array($request->stop)) {
            return array_values(array_filter($request->stop, static fn ($s): bool => is_string($s) && $s !== ''));
        }

        return [];
    }
    /**
     * Renders the transcript as Anthropic content-block turns.
     *
     * Two rules the Google `instances` shape never had to honour:
     *   - SystemMessage is dropped here (hoisted by {@see systemInstruction()}).
     *   - Consecutive same-role turns are merged. Anthropic rejects two user
     *     turns in a row, and a tool-calling loop produces exactly that
     *     (assistant tool_use, then one ToolResultMessage per call, all of
     *     which are `user` turns).
     *
     * @param array<Message> $messages
     * @param int|null $thinkingBudget the request's resolved budget, threaded
     *        from {@see anthropicBody()} — it gates the signed-block replay
     *        (PRV-2 made it request-derived, so the walk takes the answer
     *        instead of re-asking the hook per message)
     * @return array<int, array{role: string, content: array<int, array<string, mixed>>}>
     */
    private function formatAnthropicMessages(array $messages, ?int $thinkingBudget): array
    {
        $turns = [];

        foreach ($messages as $msg) {
            if (!$msg instanceof Message || $msg instanceof SystemMessage) {
                continue;
            }

            $blocks = $this->anthropicBlocks($msg, $thinkingBudget);
            if ($blocks === []) {
                // An empty text block is a 400; a turn with nothing in it is
                // simply not a turn.
                continue;
            }

            $role = $msg instanceof AssistantMessage ? 'assistant' : 'user';
            $last = array_key_last($turns);

            if ($last !== null && $turns[$last]['role'] === $role) {
                $turns[$last]['content'] = array_merge($turns[$last]['content'], $blocks);

                continue;
            }

            $turns[] = ['role' => $role, 'content' => $blocks];
        }

        return $turns;
    }
    /**
     * @return array<int, array<string, mixed>>
     */
    private function anthropicBlocks(Message $msg, ?int $thinkingBudget): array
    {
        if ($msg instanceof ToolResultMessage) {
            $content = $msg->content();

            // C-TOOL-2: media blocks append after the text, in the order
            // image, document; a lone block keeps the array-without-text
            // shape, and a result with NO media keeps the plain-string shape
            // byte-for-byte (both pinned by test).
            $media = [];
            $image = $this->toolResultImage($msg);
            if ($image !== null) {
                $media[] = $image;
            }
            $document = $this->toolResultDocument($msg);
            if ($document !== null) {
                $media[] = $document;
            }
            if ($media !== []) {
                $content = $content === '' ? $media : [
                    ['type' => 'text', 'text' => $content],
                    ...$media,
                ];
            }

            $block = [
                'type' => 'tool_result',
                'tool_use_id' => $msg->toolCallId(),
                'content' => $content,
            ];

            if ($msg->isError()) {
                $block['is_error'] = true;
            }

            return [$block];
        }

        // Audit 15b-15: a user turn's inlined files and its image blocks.
        if ($msg instanceof UserMessage) {
            return AttachmentEncoding::anthropicBlocks($msg);
        }

        $blocks = [];

        // CTX-1 (§6.3): signed thinking blocks replay FIRST. While extended
        // thinking is on, the Messages API refuses a tool turn whose assistant
        // history dropped the thinking blocks that preceded its tool_use
        // blocks - the signature is the chain of custody - so every stored
        // block leads this turn's content. The blocks were boundary-parsed
        // into wire shape at the parse seams that collected them (only
        // replayable shapes are ever stored), and they ride only while the
        // budget hook is on: a request that did not ask for thinking gets
        // exactly the body shape it got before CTX-1.
        if ($thinkingBudget !== null && $msg instanceof AssistantMessage) {
            foreach ($msg->thinkingBlocks() as $block) {
                // C-PRV-2.b: the carrier list is shared fleet-wide, so it
                // can hold the OpenAI Responses arm's tagged items (a store
                // replayed under a provider switch, or a future cross-family
                // fold). The Messages API 400s on a content block it does
                // not name, so only this wire's own two shapes replay.
                if (!is_array($block)) {
                    continue;
                }

                if (($block['type'] ?? null) !== 'thinking'
                    && ($block['type'] ?? null) !== 'redacted_thinking') {
                    continue;
                }

                $blocks[] = $block;
            }
        }

        if ($msg->content() !== '') {
            $blocks[] = ['type' => 'text', 'text' => $msg->content()];
        }

        if ($msg instanceof AssistantMessage) {
            foreach ($msg->toolCalls() ?? [] as $call) {
                $block = $this->toolUseBlock($call);
                if ($block !== null) {
                    $blocks[] = $block;
                }
            }
        }

        return $blocks;
    }
    /**
     * The using class answers for itself: images ride the wire only for a
     * vision-capable model (SHL-3 T2). Both users already implement it from
     * {@see \SugarCraft\Code\Providers\ProviderInterface}; the declaration
     * here exists so this trait's call is defined, as the thinking-budget
     * hook is for its own override point.
     */
    abstract public function supportsVision(): bool;
    /**
     * The using class answers for itself: PDFs ride the wire only for a
     * document-capable model (C-TOOL-2). Both users already implement it
     * from {@see \SugarCraft\Code\Providers\ProviderInterface}; the
     * declaration here exists so this trait's call is defined, exactly as
     * the vision hook above is for its own.
     */
    abstract public function supportsDocuments(): bool;
    /**
     * SHL-3 T2: the pixels a tool carried (T1: Read's in-cap image) enter the
     * model's context as an `image` block inside this `tool_result` — under an
     * explicit chain of decisions, each falling back to the caption text
     * rather than to a silently different wire shape:
     *
     *   - not an error result (`is_error` rows are text by construction);
     *   - the tool actually carried bytes ({@see ToolResultMessage::hasImage()});
     *   - this provider sees — {@see supportsVision()}, decided HERE because
     *     the tool cannot know the wire it will be rendered onto;
     *   - within the model budget ({@see TOOL_RESULT_IMAGE_MAX_BYTES});
     *   - and the header still sniffs — the bytes are re-sniffed rather than
     *     trusting the tool's earlier classification, so forged or rotted
     *     payload bytes stay caption text on the wire instead of becoming a
     *     400 from the API.
     *
     * WHY NOT THE OPENAI-FAMILY WORKAROUND (DECISION, not an omission): that
     * wire's `role: "tool"` message is string-only, so the known technique is
     * to smuggle the image in a FOLLOW-UP user turn. Rejected: it inverts the
     * role alternation the tool loop depends on, inserts a turn no call ever
     * produced (which the sanitizer and replay ledgers must then be taught to
     * forgive), and breaks the prompt-cache prefix at the insertion point on
     * every image-bearing turn. On those wires the caption travels alone, and
     * the caption names its own visibility; the bytes stay in the
     * human-visible tool-result channel.
     * C-PRV-2.b TRUTH-PATCH: that objection was always about the CHAT wire
     * and still describes it. The Responses sibling does not need the
     * smuggle — its `function_call_output` row takes a parts list natively,
     * so images ride the tool's own row over there ({@see
     * OpenAiResponsesWire}); nothing about THIS decision changes.
     *
     * @return ?array<string, mixed>
     */
    private function toolResultImage(ToolResultMessage $msg): ?array
    {
        if ($msg->isError() || !$msg->hasImage() || !$this->supportsVision()) {
            return null;
        }

        $bytes = (string) $msg->imageBytes();
        if ($bytes === '') {
            return null;
        }
        if (strlen($bytes) > self::TOOL_RESULT_IMAGE_MAX_BYTES) {
            AttachmentEncoding::announceOversize('image', $bytes, self::TOOL_RESULT_IMAGE_MAX_BYTES);

            return null;
        }

        // attachableImageMime, not sniffImage: a PNG with a damaged signature
        // or a corrupt body keeps sniffImage's label, and sending it would
        // earn a provider 400.
        $mediaType = FileMentions::attachableImageMime($bytes);
        if ($mediaType === null) {
            return null;
        }

        return AttachmentEncoding::anthropicImage($mediaType, $bytes);
    }
    /**
     * C-TOOL-2 (GAP-TL-20): the PDF a tool carried enters the model's
     * context as a `document` block inside this `tool_result`, under the
     * same explicit chain as {@see toolResultImage()} — error rows are text
     * by construction, the tool must have carried bytes, this provider must
     * accept documents, the bytes must sit within {@see
     * TOOL_RESULT_DOCUMENT_MAX_BYTES}, and the `%PDF-` header is RE-SNIFFED
     * rather than trusted, so forged or rotted payload bytes stay caption
     * text instead of becoming a 400 from the API. The encoder is the
     * user-attachment leg's own ({@see AttachmentEncoding::anthropicDocument()}),
     * so a PDF entering through either door presents identically.
     *
     * ONE ROAD PER READ: when a host text extractor answers, Read returns
     * numbered text and carries NO bytes, so no block is emitted here — the
     * document block is the wire's second door, not a third copy of what the
     * text already said. The OpenAI-family decline is by construction, same
     * story as the image leg's: those wires' `role: "tool"` rows are
     * string-only, so the caption travels alone; the Responses sibling is
     * C-TOOL-2.g's page, not this trait's.
     *
     * @return ?array<string, mixed>
     */
    private function toolResultDocument(ToolResultMessage $msg): ?array
    {
        if ($msg->isError() || !$msg->hasDocument() || !$this->supportsDocuments()) {
            return null;
        }

        $bytes = (string) $msg->documentBytes();
        if ($bytes === '') {
            return null;
        }
        if (strlen($bytes) > self::TOOL_RESULT_DOCUMENT_MAX_BYTES) {
            AttachmentEncoding::announceOversize('document', $bytes, self::TOOL_RESULT_DOCUMENT_MAX_BYTES);

            return null;
        }

        $mediaType = FileMentions::sniffDocument($bytes);
        if ($mediaType === null) {
            return null;
        }

        return AttachmentEncoding::anthropicDocument($mediaType, $bytes, (string) $msg->documentName());
    }
    /**
     * Assistant tool calls have to be replayed back to Anthropic as `tool_use`
     * blocks or the matching `tool_result` has nothing to attach to.
     *
     * {@see ToolCall} keeps its state behind bare accessors on private
     * properties, so handing the object to `json_encode()` emits `{}` - the
     * same trap {@see Concerns\ToolSchema::formatToolCalls()} documents for
     * the OpenAI shape. Pre-shaped arrays (a transcript replayed from disk,
     * in either this library's or OpenAI's spelling) are translated too.
     *
     * @return ?array<string, mixed>
     */
    private function toolUseBlock(mixed $call): ?array
    {
        if ($call instanceof ToolCall) {
            return $this->toolUseFrom($call->id(), $call->name(), $call->arguments());
        }

        if (!is_array($call)) {
            return null;
        }

        $name = $call['name'] ?? $call['function']['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }

        $arguments = $call['arguments'] ?? $call['input'] ?? $call['function']['arguments'] ?? [];
        if (is_string($arguments)) {
            // OpenAI streams `function.arguments` as a JSON string.
            $arguments = json_decode($arguments, true) ?? [];
        }

        return $this->toolUseFrom(
            is_string($call['id'] ?? null) ? $call['id'] : '',
            $name,
            is_array($arguments) ? $arguments : [],
        );
    }
    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function toolUseFrom(string $id, string $name, array $arguments): array
    {
        return [
            'type' => 'tool_use',
            'id' => $id,
            'name' => $name,
            // PHP cannot tell an empty map from an empty list, and `input: []`
            // is rejected as not-an-object - see Concerns\ToolSchema.
            'input' => $arguments === [] ? new \stdClass() : $arguments,
        ];
    }
    /**
     * C-TOOL-2.c: the server-side web search declaration this arm would swap
     * INTO the tools list, or null when it must not swap. The default is
     * null on purpose: the swap means the provider itself runs the search
     * inside the reply, and only the direct Anthropic Messages wire has that
     * server tool — every other arm (Vertex `rawPredict`, Gemini) keeps the
     * ordinary client-side `WebSearch` declaration untouched.
     * {@see AnthropicProvider::anthropicServerWebSearchTool()} overrides.
     *
     * @return array<string, mixed>|null
     */
    protected function anthropicServerWebSearchTool(): ?array
    {
        return null;
    }

    /**
     * C-TOOL-2.c: resend a PAUSED turn — the same body with the partial
     * assistant reply appended verbatim — and return the next response
     * document, or null to stop continuing. Default null: an arm whose trait
     * never sets this hook never pauses, and an arm without the unary
     * transport seam cannot redial. Overridden by
     * {@see AnthropicProvider::anthropicServerWebSearchResume()}.
     *
     * @param array<string, mixed> $body the ORIGINAL request body
     * @param list<array<string, mixed>> $assistantTurns partial replies, in order
     * @return array<string, mixed>|null
     */
    protected function anthropicServerWebSearchResume(array $body, array $assistantTurns, string $model): ?array
    {
        return null;
    }

    /**
     * Anthropic declares tools flat (`name`/`description`/`input_schema`),
     * not inside OpenAI's `{type: function, function: {...}}` wrapper.
     *
     * Under C-TOOL-2.c the local `WebSearch` declaration is SWAPPED for the
     * server tool IN PLACE — same slot, same order — when the native arm
     * runs searches. Position is load-bearing: the prompt cache keys on
     * these bytes and `withCacheBreakpoints()` marks the LAST tool, so a
     * swap that moved entries would re-prefill the tools block every step.
     *
     * @param array<mixed> $tools
     * @return array<int, array<string, mixed>>
     */
    private function formatAnthropicTools(array $tools): array
    {
        $formatted = [];
        $serverTool = $this->anthropicServerWebSearchTool();

        foreach ($tools as $tool) {
            if ($tool instanceof Tool) {
                if ($serverTool !== null && $tool->name() === self::WEB_SEARCH_CLIENT_TOOL_NAME) {
                    $formatted[] = $serverTool;

                    continue;
                }

                $formatted[] = [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    'input_schema' => $this->normalizeToolSchema($tool->inputSchema()),
                ];

                continue;
            }

            // Already-shaped declarations pass through untouched.
            if (is_array($tool)) {
                $formatted[] = $tool;
            }
        }

        return $formatted;
    }
    // -------------------------------------------------------------------------
    // Anthropic response parsing
    // -------------------------------------------------------------------------
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $requestBody the body that produced
     *                     $data — the pause_turn continuation (C-TOOL-2.c)
     *                     needs it to resend; only the native unary arm
     *                     passes it, every other caller (and the whole
     *                     pre-C-TOOL-2.c shape) reads the identical reply
     *                     through the identical walk.
     */
    private function parseAnthropicResponse(array $data, string $model, ?array $requestBody = null): CompleteResponse
    {
        if (isset($data['error'])) {
            return $this->anthropicErrorFrame($data);
        }

        $leg = $this->anthropicMessageLeg($data, $model);

        $text = $leg['text'];
        $reasoning = $leg['reasoning'];
        $toolCalls = $leg['toolCalls'];
        $thinkingBlocks = $leg['thinkingBlocks'];
        $usage = $leg['usage'];
        $sources = $leg['sources'];
        $stopReason = $leg['stopReason'];

        // C-TOOL-2.c, the `pause_turn` continuation: the server paused the
        // turn mid-search and asks the CALLER to resend with the partial
        // assistant reply — server blocks included, they are the receipt of
        // what it searched — appended VERBATIM. Bounded by leg count, never
        // by a clock (E646): a provider that keeps pausing stops at
        // MAX_PAUSED_TURN_CONTINUATIONS and the shortfall is disclosed in
        // the Sources notice below.
        $assistantTurns = [];
        $continuations = 0;

        while ($stopReason === self::PAUSE_STOP_REASON
            && $requestBody !== null
            && $leg['blocks'] !== []
            && $continuations < self::MAX_PAUSED_TURN_CONTINUATIONS
        ) {
            // C-TOOL-2.c fix-round: these blocks arrive RAW from the wire
            // (assoc-decoded), so the zero-argument-input normalization
            // toolUseFrom() applies at construction runs over them here.
            $assistantTurns[] = ['role' => 'assistant', 'content' => $this->normalizedEchoBlocks($leg['blocks'])];
            $next = $this->anthropicServerWebSearchResume($requestBody, $assistantTurns, $model);

            if (isset($next['error'])) {
                // The legs before this one were really answered and really
                // billed: their usage rides the error frame instead of being
                // lost. The merged text has no channel on an error frame —
                // disclosed loss, the refusal text is the user-visible verdict.
                return $this->anthropicErrorFrame($next, $usage);
            }

            $leg = $this->anthropicMessageLeg($next, $model);
            // The resumed text CONTINUES the same answer — no separator.
            $text .= $leg['text'];
            $reasoning .= $leg['reasoning'];
            $toolCalls = array_merge($toolCalls, $leg['toolCalls']);
            $thinkingBlocks = array_merge($thinkingBlocks, $leg['thinkingBlocks']);
            $usage = $usage->plus($leg['usage']);
            foreach (array_keys($leg['sources']) as $url) {
                $sources[$url] = true;
            }
            $stopReason = $leg['stopReason'];
            $continuations++;
        }

        // The UI-only "Sources" line (C-TOOL-2.c): folded into `reasoning`,
        // the human ticker — never `content`, which replays to the model and
        // persists as the answer — and names the unpriced-search lower
        // bound exactly as the plan requires.
        $notice = $this->anthropicSourcesNotice(
            array_keys($sources),
            $usage->webSearchRequests,
            $stopReason === self::PAUSE_STOP_REASON,
        );

        if ($notice !== null) {
            $reasoning = $reasoning === '' ? $notice : $reasoning . "\n" . $notice;
        }

        // P4.S2: one parsed Usage is the source of every usage number leaving
        // this method; tokensUsed/costUsd keep their exact prior expressions
        // for legitimate wire values (a negative count clamps to 0 per
        // Usage's doctrine, as in SglangProvider::parseResponse()).
        // E17: the whole parsed document also leaves on `usage:` — the unary
        // reply's input/output/cache buckets now cross into Runtime.
        // E707 (round 81): the unary Anthropic answer states its own ending.
        return new CompleteResponse(
            content: $text,
            reasoning: $reasoning !== '' ? $reasoning : null,
            toolCalls: $toolCalls === [] ? null : $toolCalls,
            tokensUsed: $usage->totalTokens,
            costUsd: $usage->costUsd,
            usage: $usage,
            truncated: in_array($stopReason, self::TRUNCATED_STOP_REASONS, true),
            thinkingBlocks: $thinkingBlocks,
        );
    }

    /**
     * The error frame this method has always built for a 200-with-error
     * document, lifted so the pause continuation can carry the ALREADY-PAID
     * usage of earlier legs onto it (C-TOOL-2.c). With no carried Usage the
     * frame is byte-identical to the pre-extraction shape.
     *
     * @param array<string, mixed> $data
     */
    private function anthropicErrorFrame(array $data, ?Usage $carried = null): CompleteResponse
    {
        $message = $data['error']['message'] ?? sprintf('%s returned an error', $this->anthropicWireUnaryLabel());

        $message = is_string($message) ? $message : sprintf('%s returned an error', $this->anthropicWireUnaryLabel());

        return new CompleteResponse(
            content: '',
            tokensUsed: $carried === null ? 0 : $carried->totalTokens,
            costUsd: $carried === null ? 0.0 : $carried->costUsd,
            usage: $carried,
            isError: true,
            // 2.7-1a: an overflow is named in the text, the only verdict
            // channel an error response has (see ContextOverflow::describe()).
            errorMessage: ContextOverflow::errorObjectOverflows($data['error'])
                ? ContextOverflow::describe($message)
                : $message,
            // A rawPredict error arrives as a 200 carrying an error object,
            // not as an HTTP status, so this is the only place its
            // transience is visible. See
            // TransientFailure::TRANSIENT_ANTHROPIC_ERROR_TYPES.
            errorTransient: TransientFailure::anthropicErrorIsTransient($data['error']),
            errorContextOverflow: ContextOverflow::errorObjectOverflows($data['error']),
        );
    }

    /**
     * ONE assistant message document parsed into its parts — the walk
     * {@see parseAnthropicResponse()} has always done, lifted so a paused
     * turn's continuation legs parse through identical code (C-TOOL-2.c).
     *
     * C-TOOL-2.c additions in the walk: a `web_search_tool_result` block
     * contributes its result URLs to `sources`; `server_tool_use` carries no
     * arm at all — the block rides `blocks` verbatim for the resume turn and
     * NEVER surfaces as a client ToolCall.
     *
     * @param array<string, mixed> $data
     * @return array{text:string, reasoning:string, toolCalls:list<ToolCall>, thinkingBlocks:list<array<string, mixed>>, usage:Usage, blocks:list<array<string, mixed>>, stopReason:?string, sources:array<string, true>}
     */
    private function anthropicMessageLeg(array $data, string $model): array
    {
        $text = '';
        $reasoning = '';
        $toolCalls = [];
        $thinkingBlocks = [];
        $sources = [];

        // An Anthropic reply is a LIST of content blocks, not one text field:
        // a thinking-enabled model puts a `thinking` block first, and a
        // tool-calling turn ends in one `tool_use` block per call.
        //
        // CTX-1 (§6.3) closed the extended-thinking round-trip that lived
        // here as a KNOWN-INCOMPLETE SEAM: the signature now rides out of
        // this method on CompleteResponse::$thinkingBlocks, AssistantMessage
        // stores it, and {@see anthropicBlocks()} replays the block first on
        // the next request. The text keeps folding into `reasoning` as well -
        // that field is the human ticker and stays display-only; this field
        // is protocol state. A `thinking` block WITHOUT a signature cannot be
        // replayed (a forged or truncated one 400s the turn), so it is not
        // collected; a `redacted_thinking` block carries opaque `data` and no
        // text at all - it never folded into `reasoning` before CTX-1 and
        // still does not, it only earns its place in the replay list.
        $blocks = $this->contentBlocks($data);

        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;

            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            } elseif ($type === 'thinking' && is_string($block['thinking'] ?? null)) {
                $reasoning .= $block['thinking'];
                if (is_string($block['signature'] ?? null) && $block['signature'] !== '') {
                    $thinkingBlocks[] = [
                        'type' => 'thinking',
                        'thinking' => $block['thinking'],
                        'signature' => $block['signature'],
                    ];
                }
            } elseif ($type === 'redacted_thinking' && is_string($block['data'] ?? null) && $block['data'] !== '') {
                $thinkingBlocks[] = ['type' => 'redacted_thinking', 'data' => $block['data']];
            } elseif ($type === 'tool_use') {
                $toolCalls[] = ToolCall::fromArray([
                    'id' => is_string($block['id'] ?? null) ? $block['id'] : '',
                    'name' => is_string($block['name'] ?? null) ? $block['name'] : '',
                    'arguments' => is_array($block['input'] ?? null) ? $block['input'] : [],
                ]);
            } elseif ($type === 'web_search_tool_result') {
                foreach ($this->webSearchResultUrls($block) as $url) {
                    $sources[$url] = true;
                }
            }
        }

        $usage = $this->parseAnthropicUsage(
            is_array($data['usage'] ?? null) ? $data['usage'] : [],
            $model,
        );

        return [
            'text' => $text,
            'reasoning' => $reasoning,
            'toolCalls' => $toolCalls,
            'thinkingBlocks' => $thinkingBlocks,
            'usage' => $usage,
            'blocks' => $blocks,
            'stopReason' => is_string($data['stop_reason'] ?? null) ? $data['stop_reason'] : null,
            'sources' => $sources,
        ];
    }

    /**
     * The `url` of every `web_search_result` item inside a
     * `web_search_tool_result` block (C-TOOL-2.c). Non-string urls and
     * foreign item shapes carry nothing — the harvest never has to succeed
     * for the reply itself to stand.
     *
     * @param array<string, mixed> $block
     * @return list<string>
     */
    private function webSearchResultUrls(array $block): array
    {
        $urls = [];
        $content = $block['content'] ?? null;

        if (!is_array($content)) {
            return $urls;
        }

        foreach ($content as $result) {
            if (is_array($result)
                && ($result['type'] ?? null) === 'web_search_result'
                && is_string($result['url'] ?? null)
                && $result['url'] !== ''
            ) {
                $urls[] = $result['url'];
            }
        }

        return $urls;
    }

    /**
     * The UI-only Sources line for a server-searched reply. English verbatim
     * like every other wire-parse prose on this trait (the streamed-argument
     * refusal above sets the precedent) — a Lang::t key would need all
     * sixteen locale files, which this step does not own; disclosed in the
     * lane report. The billing sentence is required by the plan: the
     * provider bills each server search OUTSIDE the price table on file
     * here, so a turn that searched reads as a lower bound (`>=`).
     *
     * @param list<string> $sources
     */
    private function anthropicSourcesNotice(array $sources, int $searches, bool $capped): ?string
    {
        if ($sources === [] && $searches === 0 && !$capped) {
            return null;
        }

        $notice = '';

        if ($sources !== []) {
            $notice .= 'Sources: ' . implode(', ', $sources);
        }

        if ($searches > 0) {
            $notice .= ($notice === '' ? '' : ' — ')
                . $searches . ' provider-side web search' . ($searches === 1 ? '' : 'es');
        }

        if ($notice !== '') {
            $notice .= '. The searches are billed by the provider outside the price table on file here, '
                . 'so the recorded session spend is a lower bound (>=).';
        }

        if ($capped) {
            $notice .= ($notice === '' ? '' : ' ')
                . 'The provider kept pausing the turn for more searches and the continuation limit of '
                . self::MAX_PAUSED_TURN_CONTINUATIONS . ' was reached; this answer may be incomplete.';
        }

        return $notice === '' ? null : $notice;
    }
    /**
     * Parses a native Anthropic Messages-API `usage` object into the
     * provider-counted token BUCKETS (prompt_plan.md P4.S2). Used by the
     * unary `:rawPredict` reply AND by both usage-bearing events of
     * {@see parseAnthropicChunk()} — one document shape, one parse, so the
     * streaming arm cannot drift from the non-streaming one.
     *
     * CACHE-FIELD FINDING — UNVERIFIED-DOCUMENTED, the honest label the
     * fallback source requires: `cache_read_input_tokens` and
     * `cache_creation_input_tokens` are Anthropic's published Messages-API
     * field names (and the same pair Bedrock's vendored `TokenUsage` shape
     * carries, modulo AWS's camelCase spelling — see
     * {@see BedrockProvider::parseUsage()}). This repo vendors no Anthropic
     * SDK, and Vertex's `rawPredict` passes the native document through
     * verbatim, so these names could not be pinned against a local artifact
     * or a live probe (no Vertex credentials exist for this plan); they are
     * NOT invented, they are the documented ones, and the UNVERIFIED label
     * travels with every fixture built on them.
     *
     * The two-bucket cache story is complete here, matching the §4.15 model:
     * `input_tokens` already counts only what FOLLOWS the last breakpoint
     * (Anthropic-shape semantics, same convention note as Bedrock's parse),
     * so no subtraction — `total = cacheRead + cacheCreation + input` is a
     * partition on this wire. No cache fields on an uncached response decode
     * to UNREPORTED (null), never to a measured zero: Anthropic omits the
     * cache members entirely when no cache breakpoint was used, which is
     * exactly what "said nothing" means to Usage.
     *
     * The unary `tokensUsed` stays `input + output`, exactly as before:
     * whether Anthropic's own view of a turn's billable total includes cache
     * tokens is a pricing-visible question outside this step's Goal,
     * REPORTED, not changed. The DOLLAR figure does include them (audit A15,
     * the cache half): since this class marks breakpoints, most of a long
     * agentic prompt arrives as cache reads, and a cost that priced only
     * `input_tokens` would bill the turn for the few tokens after the last
     * breakpoint. Reads and writes are priced at {@see cacheCostPer1kTokens()}.
     *
     * @param array<string, mixed> $usage the native usage document; non-array
     *                                    arrives as `[]` via the call sites
     */
    public function parseAnthropicUsage(array $usage, string $model): Usage
    {
        $inputTokens = self::usageInt($usage['input_tokens'] ?? null) ?? 0;
        $outputTokens = self::usageInt($usage['output_tokens'] ?? null) ?? 0;
        $cacheRead = self::usageInt($usage['cache_read_input_tokens'] ?? null);
        $cacheCreation = self::usageInt($usage['cache_creation_input_tokens'] ?? null);

        // Audit A15: an unknown model bills the 0.0 lower bound WITH its name
        // on the carrier, so the transcript notice and the spend-cap
        // disclosure can tell "unpriced" from "free".
        $cost = $this->cost($model, $inputTokens, $outputTokens, $cacheRead ?? 0, $cacheCreation ?? 0);

        // C-TOOL-2.c: `usage.server_tool_use.web_search_requests` — the count
        // of searches the provider ran SERVER-SIDE on this call. An UNPRICED
        // extra: it never enters totalTokens or costUsd (no per-search rate
        // is on file here), so a searched turn's spend reads as a lower
        // bound; Absent/non-numeric counts 0, the honest measured-not-there.
        $serverUse = is_array($usage['server_tool_use'] ?? null) ? $usage['server_tool_use'] : [];
        $webSearchRequests = self::usageInt($serverUse['web_search_requests'] ?? null) ?? 0;

        return Usage::new(
            // The exact expression this replaces: the sum of the two sides
            // each defaulted to 0 (see the tokensUsed paragraph above).
            $inputTokens + $outputTokens,
            $cost ?? 0.0,
            self::usageInt($usage['input_tokens'] ?? null),
            self::usageInt($usage['output_tokens'] ?? null),
            $cacheRead,
            $cacheCreation,
            unpricedModel: $cost === null ? $model : null,
            webSearchRequests: $webSearchRequests,
        );
    }
    /**
     * One usage number as reported: absent OR JSON null stays `null`
     * (unreported — never coerced to a measured zero); anything numeric
     * counts as its int. Non-numeric junk - strings, booleans, arrays,
     * objects - decodes to UNREPORTED, never a counted zero, while numeric
     * strings and floats count as their int (a float count floors,
     * tolerating a buggy provider exactly where the old strict-typed int
     * parameters would have crashed).
     */
    private static function usageInt(mixed $value): ?int
    {
        return $value === null || !is_numeric($value) ? null : (int) $value;
    }
    /**
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    private function contentBlocks(array $data): array
    {
        $content = $data['content'] ?? [];

        if (!is_array($content)) {
            return [];
        }

        return array_values(array_filter($content, 'is_array'));
    }
    /**
     * C-TOOL-2.c fix-round: prepare wire-decoded assistant blocks for the
     * `pause_turn` echo. A zero-argument `tool_use`/`server_tool_use`
     * arrives from the wire as `'input' => []` under assoc decoding (PHP
     * cannot tell an empty map from an empty list — see Concern\ToolSchema
     * and {@see toolUseFrom()}), and re-sending that as `"input":[]` is an
     * API-shape 400. Echoes of RAW decoded blocks run them through here;
     * blocks this file CONSTRUCTS (`server_tool_use`, streamed `tool_use`)
     * already carry the same normalization at their construction sites.
     * Non-empty and already-normalized inputs ride through untouched, so
     * the walk is idempotent.
     *
     * @param array<array-key, mixed> $blocks
     * @return array<array-key, mixed>
     */
    private function normalizedEchoBlocks(array $blocks): array
    {
        foreach ($blocks as $index => $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;

            if (($type === 'tool_use' || $type === 'server_tool_use')
                && ($block['input'] ?? []) === []
            ) {
                $block['input'] = new \stdClass();
                $blocks[$index] = $block;
            }
        }

        return $blocks;
    }
    /**
     * Translates one decoded Anthropic SSE event into a delta response, or
     * null when the event carries nothing a caller can use (`ping`,
     * `content_block_start` for a tool call, …).
     *
     * @param array<string, mixed> $event
     * @param array<int, array{id?: string, name?: string, json?: string}> $toolCallBuffer
     * @param array<string, mixed> $pauseState C-TOOL-2.c per-stream-leg
     *                     accumulator: `blocks` (index => partial assistant
     *                     block, the VERBATIM resume payload), `sources`
     *                     (url => true), `searches` (the leg's cumulative
     *                     server-search count), `paused` (the terminal
     *                     `pause_turn` verdict), `server` (open
     *                     `server_tool_use` buffers). Optional by design:
     *                     the arms that never swap in the server tool call
     *                     this 4-argument and read nothing.
     */
    private function parseAnthropicChunk(array $event, string $model, array &$toolCallBuffer, array &$thinkingBuffer, array &$pauseState = []): ?CompleteResponse
    {
        $type = $event['type'] ?? null;

        // A `tool_use` block announces its id/name up front and then streams
        // its arguments as `input_json_delta` fragments that are only valid
        // JSON once the block closes - so the call has to be buffered until
        // `content_block_stop`, exactly as the OpenAI shape is buffered by
        // ReassemblesStreamedToolCalls::reassembleStreamedToolCalls(), the
        // trait CustomProvider and SglangProvider share.
        if ($type === 'content_block_start') {
            $block = $event['content_block'] ?? [];

            if (is_array($block) && ($block['type'] ?? null) === 'tool_use') {
                $index = (int) ($event['index'] ?? 0);
                $toolCallBuffer[$index] = [
                    'id' => is_string($block['id'] ?? null) ? $block['id'] : '',
                    'name' => is_string($block['name'] ?? null) ? $block['name'] : '',
                    'json' => '',
                ];

                return null;
            }

            // C-TOOL-2.c: a `server_tool_use` block announces like a tool_use
            // and streams its input the same way — but it is the PROVIDER's
            // own call, never a client one. It gets its own buffer, under
            // $pauseState, so the tool loop below can never pick it up; the
            // closed block rides the verbatim resume payload.
            if (is_array($block) && ($block['type'] ?? null) === 'server_tool_use') {
                $index = (int) ($event['index'] ?? 0);
                $pauseState['server'][$index] = [
                    'id' => is_string($block['id'] ?? null) ? $block['id'] : '',
                    'name' => is_string($block['name'] ?? null) ? $block['name'] : '',
                    'json' => '',
                ];

                return null;
            }

            // C-TOOL-2.c: a `web_search_tool_result` block arrives WHOLE in
            // its start event (the results list is complete, no deltas follow)
            // — capture the block verbatim for the resume turn and harvest
            // the result URLs for the Sources notice. Nothing here becomes a
            // ToolCall, and the URLs feed display text only.
            if (is_array($block) && ($block['type'] ?? null) === 'web_search_tool_result') {
                $index = (int) ($event['index'] ?? 0);
                $pauseState['blocks'][$index] = $block;

                foreach ($this->webSearchResultUrls($block) as $url) {
                    $pauseState['sources'][$url] = true;
                }

                return null;
            }

            // CTX-1 (§6.3): a thinking block opens its buffer the same way a
            // tool call does - text arrives in `thinking_delta`s and the
            // signature in a trailing `signature_delta`, and neither can be
            // replayed until the block closes. A `redacted_thinking` block is
            // the exception that arrives WHOLE in the start event (opaque
            // `data`, no deltas at all), which is why `data` is captured here
            // and nowhere else.
            if (is_array($block) && in_array($block['type'] ?? null, ['thinking', 'redacted_thinking'], true)) {
                $index = (int) ($event['index'] ?? 0);
                $thinkingBuffer[$index] = [
                    'type' => $block['type'],
                    'thinking' => is_string($block['thinking'] ?? null) ? $block['thinking'] : '',
                    'signature' => is_string($block['signature'] ?? null) ? $block['signature'] : '',
                    'data' => is_string($block['data'] ?? null) ? $block['data'] : '',
                ];
            }

            return null;
        }

        if ($type === 'content_block_delta') {
            $delta = $event['delta'] ?? [];
            $deltaType = is_array($delta) ? ($delta['type'] ?? null) : null;

            if ($deltaType === 'input_json_delta') {
                $index = (int) ($event['index'] ?? 0);
                if (isset($toolCallBuffer[$index])) {
                    $toolCallBuffer[$index]['json'] .= (string) ($delta['partial_json'] ?? '');
                } elseif (isset($pauseState['server'][$index])) {
                    // C-TOOL-2.c: the provider's own call streams its input
                    // through the same delta type — same buffer discipline,
                    // separate buffer, resume payload only.
                    $pauseState['server'][$index]['json'] .= (string) ($delta['partial_json'] ?? '');
                }

                return null;
            }

            // CTX-1: the signature rides its own delta AFTER the thinking
            // text; it appends to the open block and never reaches the
            // ticker (the human reasoning stream wants prose, not crypto).
            if ($deltaType === 'signature_delta') {
                $index = (int) ($event['index'] ?? 0);
                if (isset($thinkingBuffer[$index])) {
                    $thinkingBuffer[$index]['signature'] .= (string) ($delta['signature'] ?? '');
                }

                return null;
            }

            $text = is_string($delta['text'] ?? null) ? $delta['text'] : '';
            $thought = is_string($delta['thinking'] ?? null) ? $delta['thinking'] : '';

            if ($text !== '') {
                // C-TOOL-2.c: a resumed turn must echo the partial TEXT
                // verbatim too — accumulate the open text block, but only
                // where this index is a text block (or still unopened; the
                // start arm leaves text blocks unbuffered, so first-write
                // opens it). A foreign type at this index is left alone.
                $index = (int) ($event['index'] ?? 0);
                if (!isset($pauseState['blocks'][$index])) {
                    $pauseState['blocks'][$index] = ['type' => 'text', 'text' => ''];
                }

                if (($pauseState['blocks'][$index]['type'] ?? null) === 'text') {
                    $pauseState['blocks'][$index]['text'] .= $text;
                }
            }

            if ($thought !== '') {
                // Accumulate for the replay while the SAME text still folds
                // into the ticker frame below - the str-reasoning contract
                // every consumer already relies on.
                $index = (int) ($event['index'] ?? 0);
                if (isset($thinkingBuffer[$index])) {
                    $thinkingBuffer[$index]['thinking'] .= $thought;
                }
            }

            if ($text === '' && $thought === '') {
                return null;
            }

            return new CompleteResponse(
                content: $text,
                reasoning: $thought !== '' ? $thought : null,
            );
        }

        if ($type === 'content_block_stop') {
            $index = (int) ($event['index'] ?? 0);

            // C-TOOL-2.c: a closing server_tool_use buffer becomes RESUME
            // PAYLOAD only — never a ToolCall. Its input decodes the same
            // way a client call's would; a truncated server document is not
            // a call this client could run or refuse, so an undecodable
            // input rides the echo with no arguments and the API judges it,
            // not us. C-TOOL-2.c fix-round: an EMPTY decoded map is
            // indistinguishable from an empty list in an assoc array, and
            // `"input":[]` is rejected as not-an-object — same law as
            // toolUseFrom(), so the emptiness rides the echo as `{}`.
            $serverUse = $pauseState['server'][$index] ?? null;
            if ($serverUse !== null) {
                unset($pauseState['server'][$index]);

                $decoded = $serverUse['json'] === '' ? [] : json_decode($serverUse['json'], true);
                $serverInput = is_array($decoded) ? $decoded : [];

                $pauseState['blocks'][$index] = [
                    'type' => 'server_tool_use',
                    'id' => $serverUse['id'],
                    'name' => $serverUse['name'],
                    'input' => $serverInput === [] ? new \stdClass() : $serverInput,
                ];

                return null;
            }

            // CTX-1: a closing thinking block leaves the stream as its own
            // frame carrying exactly the replayable shape - a `thinking`
            // block without text or without its signature cannot be sent
            // back, and an uncollected block simply never replays (the same
            // fail-safe the unary parse applies). C-TOOL-2.c: the replayable
            // shape ALSO rides the pause-turn echo verbatim.
            $thoughtBlock = $thinkingBuffer[$index] ?? null;
            if ($thoughtBlock !== null) {
                unset($thinkingBuffer[$index]);

                if ($thoughtBlock['type'] === 'redacted_thinking' && $thoughtBlock['data'] !== '') {
                    $pauseState['blocks'][$index] = ['type' => 'redacted_thinking', 'data' => $thoughtBlock['data']];

                    return new CompleteResponse(
                        content: '',
                        thinkingBlocks: [['type' => 'redacted_thinking', 'data' => $thoughtBlock['data']]],
                    );
                }

                if ($thoughtBlock['type'] === 'thinking'
                    && $thoughtBlock['thinking'] !== '' && $thoughtBlock['signature'] !== '') {
                    $pauseState['blocks'][$index] = [
                        'type' => 'thinking',
                        'thinking' => $thoughtBlock['thinking'],
                        'signature' => $thoughtBlock['signature'],
                    ];

                    return new CompleteResponse(
                        content: '',
                        thinkingBlocks: [[
                            'type' => 'thinking',
                            'thinking' => $thoughtBlock['thinking'],
                            'signature' => $thoughtBlock['signature'],
                        ]],
                    );
                }
            }

            $buffered = $toolCallBuffer[$index] ?? null;

            if ($buffered === null) {
                return null;
            }

            unset($toolCallBuffer[$index]);

            $json = $buffered['json'];

            // A tool that takes no arguments streams no `input_json_delta` at
            // all, so an EMPTY buffer legitimately means "called with {}".
            // A non-empty buffer that will not decode means the opposite: the
            // fragments were truncated (a dropped chunk, a stream cut short).
            // Those two must not collapse onto the same value. Coercing a
            // failed decode to `[]` - which is what this used to do - hands the
            // agentic loop a well-formed zero-argument call, so a destructive
            // tool runs with its arguments silently missing instead of the turn
            // being reported as broken.
            $arguments = $json === '' ? [] : json_decode($json, true);

            // `json_decode(..., true)` flattens a JSON object and a JSON LIST
            // onto the same PHP array, so an is_array() test alone accepts
            // `[1,2]` as an argument map while the error text below says the
            // buffer has to decode to an object. The two cases that must stay
            // accepted both look like a list to `array_is_list()` - the empty
            // buffer handled above, and an explicit `{}`, which also decodes to
            // `[]` - so the only sound discriminator left is the source text: a
            // document that decoded without error is an object iff it opens
            // with `{`.
            if (!is_array($arguments) || ($json !== '' && !str_starts_with(ltrim($json), '{'))) {
                // E27(b): the two shapes this branch catches must not share one
                // verdict. A document that will not DECODE is a stream cut short
                // mid-tool-call - transport, and the retry can recover it. A
                // document that decodes cleanly but is not an object was emitted
                // COMPLETE and is malformed by construction - retrying cannot
                // fix it and triples the cost. `json_last_error()` is exactly
                // that discriminator, so the message and the transient flag are
                // derived from one read of it.
                $cutShortMidToolCall = json_last_error() !== JSON_ERROR_NONE;

                return new CompleteResponse(
                    content: '',
                    isError: true,
                    errorMessage: sprintf(
                        '%s: tool call %s (%s) streamed argument JSON that does '
                        . 'not decode to an object (%s); %s Buffered fragment: %s',
                        $this->anthropicWireStreamLabel(),
                        var_export($buffered['name'], true),
                        $buffered['id'] === '' ? 'no id' : $buffered['id'],
                        $cutShortMidToolCall
                            ? json_last_error_msg()
                            // Reaching here WITH an array means it decoded to a
                            // list; get_debug_type() would just say "array".
                            : 'decoded to ' . (is_array($arguments) ? 'a JSON list' : get_debug_type($arguments)),
                        $cutShortMidToolCall
                            ? 'the call was truncated, not argumentless.'
                            : 'the document decoded completely; the model emitted a malformed call, not a truncated one.',
                        var_export(self::truncate($json), true),
                    ),
                    errorTransient: $cutShortMidToolCall,
                );
            }

            // C-TOOL-2.c: a completed client call inside a turn that then
            // pauses must ride the echo too, or the resume would lose it.
            $pauseState['blocks'][$index] = [
                'type' => 'tool_use',
                'id' => $buffered['id'],
                'name' => $buffered['name'],
                'input' => $arguments === [] ? new \stdClass() : $arguments,
            ];

            return new CompleteResponse(
                content: '',
                toolCalls: [ToolCall::fromArray([
                    'id' => $buffered['id'],
                    'name' => $buffered['name'],
                    'arguments' => $arguments,
                ])],
            );
        }

        // Usage arrives split across the stream: input tokens on
        // `message_start`, output tokens on the terminal `message_delta`.
        // P4.S2 reads both events' usage documents through the SAME
        // {@see parseAnthropicUsage()} the unary arm uses - `message_start`
        // is where Anthropic-shape caches report `cache_read_input_tokens`
        // and `cache_creation_input_tokens`, and a bucket wired only on the
        // non-streaming arm would read zero on every live stream (the
        // step-brief's named failure mode). The PER-DELTA shape these two
        // returns emit is P1.S5's contract and is untouched: each event
        // still bills exactly its own side and the 0-gates still hold.
        // Since the E17 fold the buckets ride the wire too - each event's
        // carrier document names ONLY its own side's tokens, never the whole
        // parsed document (see ACCOUNTING OWNERSHIP below), so the summed
        // turn still cannot double-bill. The `message_start` gate counts the
        // cache buckets as input-side tokens (audit A15, the cache half):
        // once this class marked breakpoints, a start whose whole prompt was
        // a cache hit - `input_tokens` 0 beside a positive cache read - is a
        // real, billed event, and the old input-only gate dropped it, cost
        // and buckets together. A start with nothing on any input-side
        // bucket still yields nothing, as before.
        //
        // ACCOUNTING OWNERSHIP, split on purpose (review-2): the PARSE owns
        // the document - the Usage parseAnthropicUsage() returns prices the
        // WHOLE usage document it was handed, and that is correct for the
        // unary arm, which bills one document once. The EMIT sites below own
        // P1.S5's per-delta event shape, so each prices ITS OWN side
        // explicitly - `cost($model, $inputTokens, 0)` on `message_start`,
        // `cost($model, 0, $outputTokens)` on `message_delta` - never the
        // composed whole-document cost. Anthropic's published streaming docs
        // show a `message_start` usage can carry `output_tokens` as it
        // progresses (UNVERIFIED-documented; this repo ships no Anthropic SDK
        // to check against), and a cumulative `message_delta` can carry
        // input - a both-sided document handed to a whole-document price
        // would bill the same side twice across the summed turn. Since audit
        // A15 priced this provider the split is observable through cost too
        // (VertexPricingTest pins each event's per-side dollar figure and its
        // unpriced signal); before that, costPer1kTokens() was a placeholder
        // `return 0.0` and only the tokensUsed side could be pinned. The E17 carriers make the
        // same ownership visible beside the cost: the start carrier reports
        // only the input-side buckets, the delta carrier only the output
        // side, whatever extra fields a stray document may have carried.
        if ($type === 'message_start') {
            // C-TOOL-2.c: one message document per stream leg — the resume
            // payload, the URL set, the search count and the pause verdict
            // all start fresh here, never carrying a previous leg's state.
            $pauseState = ['blocks' => [], 'sources' => [], 'searches' => 0, 'paused' => false, 'server' => []];

            $usage = $this->parseAnthropicUsage(
                is_array($event['message']['usage'] ?? null) ? $event['message']['usage'] : [],
                $model,
            );

            $input = $usage->inputTokens ?? 0;
            $cacheRead = $usage->cacheReadTokens ?? 0;
            $cacheCreation = $usage->cacheCreationTokens ?? 0;

            if ($input === 0 && $cacheRead === 0 && $cacheCreation === 0) {
                return null;
            }

            $startCost = $this->cost($model, $input, 0, $cacheRead, $cacheCreation);

            return new CompleteResponse(
                content: '',
                tokensUsed: $input,
                costUsd: $startCost ?? 0.0,
                usage: Usage::new(
                    $input,
                    $startCost ?? 0.0,
                    $usage->inputTokens,
                    null,
                    $usage->cacheReadTokens,
                    $usage->cacheCreationTokens,
                    unpricedModel: $startCost === null ? $model : null,
                ),
            );
        }

        if ($type === 'message_delta') {
            // E707 (round 81): on this wire the terminal `message_delta` is
            // where `delta.stop_reason` lands, so the stream's capacity stop
            // IS observable - unlike a hard transport cut. The flag rides the
            // same frame the usage lands on; a ceiling stop that somehow
            // arrives with no billable output still yields a flag-only frame
            // rather than the null that would swallow it.
            $stopReason = is_array($event['delta'] ?? null)
                ? ($event['delta']['stop_reason'] ?? null)
                : null;
            $truncated = in_array($stopReason, self::TRUNCATED_STOP_REASONS, true);

            $usage = $this->parseAnthropicUsage(
                is_array($event['usage'] ?? null) ? $event['usage'] : [],
                $model,
            );

            // C-TOOL-2.c: the terminal delta carries the leg's stop reason
            // and its CUMULATIVE server-search count. `pause_turn` is a
            // continuation request, not an end — recorded, never truncated
            // (pause is deliberately absent from TRUNCATED_STOP_REASONS);
            // the count keeps the max, as summing cumulative documents
            // would double-bill the leg.
            $pauseState['paused'] = $stopReason === self::PAUSE_STOP_REASON;

            if ($usage->webSearchRequests > (int) ($pauseState['searches'] ?? 0)) {
                $pauseState['searches'] = $usage->webSearchRequests;
            }

            if ($usage->outputTokens === null || $usage->outputTokens === 0) {
                return $truncated ? new CompleteResponse(content: '', truncated: true) : null;
            }

            $deltaCost = $this->cost($model, 0, $usage->outputTokens);

            return new CompleteResponse(
                content: '',
                tokensUsed: $usage->outputTokens,
                costUsd: $deltaCost ?? 0.0,
                usage: Usage::new(
                    $usage->outputTokens,
                    $deltaCost ?? 0.0,
                    null,
                    $usage->outputTokens,
                    unpricedModel: $deltaCost === null ? $model : null,
                    // The search count is an OUTPUT-side event count — it
                    // rides the terminal carrier so summed frames see it
                    // exactly once per leg.
                    webSearchRequests: $usage->webSearchRequests,
                ),
                truncated: $truncated,
            );
        }

        if ($type === 'error') {
            $message = $event['error']['message'] ?? sprintf('%s returned an error', $this->anthropicWireStreamLabel());

            $message = is_string($message) ? $message : sprintf('%s returned an error', $this->anthropicWireStreamLabel());

            return new CompleteResponse(
                content: '',
                isError: true,
                errorMessage: ContextOverflow::errorObjectOverflows($event['error'] ?? null)
                    ? ContextOverflow::describe($message)
                    : $message,
                // THE case this classification exists for: an overloaded
                // Anthropic-on-Vertex backend does not answer 503, it opens a
                // successful 200 SSE stream and puts
                // `{"type":"overloaded_error"}` in an `error` event. Reading
                // only HTTP statuses and exceptions would leave the provider's
                // most common transient failure unretried.
                errorTransient: TransientFailure::anthropicErrorIsTransient($event['error'] ?? null),
                errorContextOverflow: ContextOverflow::errorObjectOverflows($event['error'] ?? null),
            );
        }

        return null;
    }
    /**
     * The frame a streamed server-search turn ends with (C-TOOL-2.c).
     *
     *  - Turn ended normally WITH results: a reasoning-only frame carrying
     *    the Sources notice. The search count already rode the terminal
     *    `message_delta` carrier, so this frame carries NO usage — summing
     *    the turn's frames stays exact.
     *  - Turn ended on `pause_turn`: the continuation legs are fetched
     *    UNARY through the resume hook and delivered as ONE terminal frame.
     *    Already-streamed pre-pause deltas are never re-sent; this frame
     *    carries only the CONTINUATION legs' own usage (their tokens and
     *    search counts, added to the pre-pause leg's already-billed frames),
     *    the merged continuation text, and the full Sources notice over
     *    every URL the turn surfaced. Bounded by leg count, never a clock
     *    (E646) — the same shape as the unary pause loop.
     *
     * @param array<string, mixed> $body the streamed request body
     * @param array<string, mixed> $pauseState the accumulator from {@see parseAnthropicChunk()}
     */
    private function anthropicStreamWebSearchFrame(array $body, array $pauseState, string $model): ?CompleteResponse
    {
        $paused = ($pauseState['paused'] ?? false) === true;
        $searches = (int) ($pauseState['searches'] ?? 0);
        $sourceSeen = is_array($pauseState['sources'] ?? null) ? $pauseState['sources'] : [];

        if (!$paused) {
            $notice = $this->anthropicSourcesNotice(array_keys($sourceSeen), $searches, false);

            return $notice === null ? null : new CompleteResponse(content: '', reasoning: $notice);
        }

        if ($this->anthropicServerWebSearchTool() === null) {
            // An arm that can SEE a pause but cannot serve it: say so in the
            // notice rather than end the turn silent on a half answer.
            return new CompleteResponse(
                content: '',
                reasoning: $this->anthropicSourcesNotice(array_keys($sourceSeen), $searches, true),
            );
        }

        $blocks = is_array($pauseState['blocks'] ?? null) ? $pauseState['blocks'] : [];
        ksort($blocks);

        $text = '';
        $reasoning = '';
        $toolCalls = [];
        $thinkingBlocks = [];
        $usage = null;
        $assistantTurns = [];
        $continuations = 0;
        $stopReason = self::PAUSE_STOP_REASON;

        while ($stopReason === self::PAUSE_STOP_REASON
            && $blocks !== []
            && $continuations < self::MAX_PAUSED_TURN_CONTINUATIONS
        ) {
            $assistantTurns[] = ['role' => 'assistant', 'content' => array_values($blocks)];
            $next = $this->anthropicServerWebSearchResume($body, $assistantTurns, $model);

            if (isset($next['error'])) {
                return $this->anthropicErrorFrame($next, $usage);
            }

            $leg = $this->anthropicMessageLeg($next, $model);
            $text .= $leg['text'];
            $reasoning .= $leg['reasoning'];
            $toolCalls = array_merge($toolCalls, $leg['toolCalls']);
            $thinkingBlocks = array_merge($thinkingBlocks, $leg['thinkingBlocks']);
            $usage = $usage === null ? $leg['usage'] : $usage->plus($leg['usage']);

            foreach (array_keys($leg['sources']) as $url) {
                $sourceSeen[$url] = true;
            }

            $searches += $leg['usage']->webSearchRequests;
            $stopReason = $leg['stopReason'];
            // C-TOOL-2.c fix-round: a resumed leg's blocks are RAW
            // wire-decoded (unlike the first echo's, which this file
            // built), so they take the same walk the batch echo does.
            $blocks = $this->normalizedEchoBlocks($leg['blocks']);
            $continuations++;
        }

        $notice = $this->anthropicSourcesNotice(
            array_keys($sourceSeen),
            $searches,
            $stopReason === self::PAUSE_STOP_REASON,
        );

        if ($notice !== null) {
            $reasoning = $reasoning === '' ? $notice : $reasoning . "\n" . $notice;
        }

        if ($usage === null && $text === '' && $toolCalls === [] && $thinkingBlocks === []) {
            // Nothing answered after the pause; the notice still stands.
            return $notice === null ? null : new CompleteResponse(content: '', reasoning: $notice);
        }

        return new CompleteResponse(
            content: $text,
            reasoning: $reasoning !== '' ? $reasoning : null,
            toolCalls: $toolCalls === [] ? null : $toolCalls,
            tokensUsed: $usage === null ? 0 : $usage->totalTokens,
            costUsd: $usage === null ? 0.0 : $usage->costUsd,
            usage: $usage,
            truncated: in_array($stopReason, self::TRUNCATED_STOP_REASONS, true),
            thinkingBlocks: $thinkingBlocks,
        );
    }

    /**
     * The isError chunk both stream arms yield for a stream that ended before
     * its terminal signal (audit 15a A3) - this class's convention for a
     * failure, carrying {@see ProviderStreamException::prematureEnd()}'s
     * message and TRANSIENT verdict so the two arms and the OpenAI-shaped
     * providers cannot word or classify the cut differently.
     */
    private static function prematureEndChunk(string $prefix): CompleteResponse
    {
        $cut = ProviderStreamException::prematureEnd($prefix);

        return new CompleteResponse(
            content: '',
            isError: true,
            errorMessage: $cut->getMessage(),
            errorTransient: TransientFailure::isTransient($cut),
        );
    }
    /**
     * A truncated tool-call buffer can hold an entire file body, so the
     * fragment quoted back in an error message is bounded - the point is to
     * identify WHICH call broke, not to reproduce it.
     */
    private static function truncate(string $value, int $limit = 120): string
    {
        return strlen($value) <= $limit ? $value : substr($value, 0, $limit) . '…';
    }
    /**
     * USD for one priced side or both, or null when a side that BILLED tokens
     * has no rate on file (audit A15).
     *
     * A side with no tokens needs no rate: the streaming Anthropic arm prices
     * `message_start` as `cost($model, $in, 0)` and `message_delta` as
     * `cost($model, 0, $out)`, and a model with only one declared direction
     * must not turn the other event unpriced over tokens it never carried.
     * Null rather than 0.0 so every caller can set
     * {@see Usage::$unpricedModel} - the accounting itself stays at the 0.0
     * lower bound.
     *
     * Cache tokens are priced at their own rates (audit A15, the cache half;
     * {@see cacheCostPer1kTokens()}): `$cacheReadTokens` and
     * `$cacheWriteTokens` are DISJOINT from `$inputTokens` on every caller -
     * Anthropic's `input_tokens` counts only what follows the last
     * breakpoint, and the Gemini arm subtracts its cached subset before
     * calling. They used to be left out: harmless while this class sent no
     * breakpoints, wrong once it does, since a cached agentic prompt is
     * mostly reads.
     */
    private function cost(
        string $model,
        int $inputTokens,
        int $outputTokens,
        int $cacheReadTokens = 0,
        int $cacheWriteTokens = 0,
    ): ?float {
        $total = 0.0;

        $sides = [
            [$inputTokens, fn (): ?float => $this->costPer1kTokens($model, 'input')],
            [$outputTokens, fn (): ?float => $this->costPer1kTokens($model, 'output')],
            [$cacheReadTokens, fn (): ?float => $this->cacheCostPer1kTokens($model, 'read')],
            [$cacheWriteTokens, fn (): ?float => $this->cacheCostPer1kTokens($model, 'write')],
        ];

        foreach ($sides as [$tokens, $rateOf]) {
            if ($tokens <= 0) {
                continue;
            }

            $rate = $rateOf();
            if ($rate === null) {
                return null;
            }

            $total += $tokens * $rate;
        }

        return $total / 1000;
    }
    // -------------------------------------------------------------------------
    // Error paths: the Google-family JSON error envelope
    // -------------------------------------------------------------------------

    /**
     * Both hosts behind this trait answer HTTP failures with Google's
     * `{"error":{"code":N,"message":"...","status":"NAME"}}` envelope, and
     * the generic transport text ("Client error: POST https://…") hides the
     * one sentence the operator needs. SHARED ON PURPOSE: the native
     * API-key arm and the Vertex arm must not drift into two unwrappers of
     * the same document — {@see \SugarCraft\Code\Providers\GeminiProvider::complete()}
     * and {@see \SugarCraft\Code\Providers\VertexProvider::complete()} are
     * its only two call sites, and `GeminiProviderTest` censuses exactly
     * that (PRV-3 review CRITICAL-2: the helper exists for both or for
     * neither, never as a claim).
     *
     * Duck-typed on `getResponse()` rather than on a Guzzle class: the SDK
     * transport and any future one expose the same PSR-7 shape, and a
     * throwable without a readable JSON envelope costs a null and keeps its
     * own message.
     */
    private static function vertexJsonHttpErrorBody(\Throwable $e): ?string
    {
        if (!method_exists($e, 'getResponse')) {
            return null;
        }
        $response = $e->getResponse();
        if ($response === null || !method_exists($response, 'getBody')) {
            return null;
        }

        $decoded = json_decode((string) $response->getBody(), true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        if (!is_array($error)) {
            return null;
        }

        $message = is_string($error['message'] ?? null) ? trim($error['message']) : '';
        if ($message === '') {
            return null;
        }

        $status = is_string($error['status'] ?? null) && $error['status'] !== ''
            ? ' (' . $error['status'] . ')'
            : '';

        return $message . $status;
    }

    // -------------------------------------------------------------------------
    // Shared SSE framing: both hosts answer a stream request with `data:`
    // lines carrying one Anthropic event document each
    // -------------------------------------------------------------------------

    /**
     * Hard bound on ONE SSE frame — a single line or, while one is still
     * accumulating, the whole unconsumed buffer. 8 KiB is generous against
     * every observed Anthropic/Gemini event (the largest captured frame is a
     * fraction of it) and closes the memory-DoS shape where a hostile proxy
     * or a desynced stream never emits a newline and the accumulator grows
     * without bound. PRV-3 review CRITICAL-1: the read(8192) slice size in
     * the transports is chunk GRANULARITY, not a cap - without this bound a
     * frame may straddle any number of reads.
     */
    public const MAX_SSE_FRAME_BYTES = 8192;

    /**
     * Reassembles a sequence of raw SSE byte chunks into decoded events.
     *
     * A single event can straddle two chunks, so the partial line is carried
     * across in `$buffer`; and the stream is DRAINED at the end, because
     * {@see decodeSseEvents()} only emits on a newline - a server that closes
     * straight after its last `data:` line would otherwise leave that event
     * stranded in the buffer, silently discarded when this generator returns.
     *
     * Bounded: any single frame beyond {@see MAX_SSE_FRAME_BYTES} - terminated
     * or not - raises {@see ProviderException} naming the cap BEFORE any yield
     * of the offending document.
     *
     * @param iterable<int, string> $chunks
     * @return \Generator<int, array<string, mixed>>
     */
    private static function decodeSseStream(iterable $chunks): \Generator
    {
        // Unbounded Reader on purpose: the bound is THIS wire's refuse policy,
        // checked below with the exact byte counts its message quotes (a
        // capped Reader would drop silently and could not name them).
        $lines = new Reader();

        foreach ($chunks as $chunk) {
            yield from self::decodeSseEvents($chunk, $lines);
        }

        yield from self::flushSseBuffer($lines);
    }

    /**
     * Splits an Anthropic SSE byte chunk into decoded events, carrying any
     * partial trailing line over in `$lines` (sugar-async's JsonLines Reader —
     * moved there by P3-10, consumer re-pointed by C1; rider R17a) for the
     * next chunk.
     *
     * The `event:` lines are ignored on purpose - the payload repeats the
     * event name in its own `type` field, which is what
     * {@see parseAnthropicChunk()} dispatches on.
     *
     * The `data:` extraction itself rides {@see SseData::value()} (cc-3,
     * 2026-12-12) — the same reader the two OpenAI-compat frame loops use —
     * so no wire keeps its own idea of what a data line is.
     *
     * KNOWN LIMITATION: the SSE spec allows one event to carry several `data:`
     * lines that the client concatenates with "\n". This decoder treats every
     * `data:` line as a complete payload of its own, so such an event would be
     * dropped as undecodable JSON. Anthropic never emits multi-line `data:` -
     * each event is a single JSON document on one line - so nothing today hits
     * it, and folding lines would need an event-boundary state machine
     * (blank-line delimited) rather than the line loop below.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private static function decodeSseEvents(string $chunk, Reader $lines): \Generator
    {
        foreach ($lines->feed($chunk) as $line) {

            // The bound is measured on the WIRE line, CR included - a frame
            // is refused for what it cost the accumulator, not for what
            // survives trim(). Checked before any dispatch or yield: the
            // offending document must never reach a parser (CRITICAL-1).
            if (strlen($line) > self::MAX_SSE_FRAME_BYTES) {
                throw new ProviderException(
                    'SSE frame exceeds the ' . self::MAX_SSE_FRAME_BYTES . '-byte bound ('
                    . strlen($line) . ' bytes before the line terminator).'
                );
            }

            $line = trim($line);

            // cc-3 (2026-12-12): the extraction rides the SAME SseData::value()
            // the two OpenAI-compat frame loops use, so what counts as a data
            // line is decided in one place across every wire. The line is
            // already trim()ed, so value() sees the spec form; the only
            // difference from the hand-rolled substr here is how many leading
            // spaces survive into the payload - json_decode ignores
            // surrounding whitespace, so the decoded event set is identical.
            $payload = SseData::value($line);
            if ($payload === null || $payload === '' || $payload === '[DONE]') {
                continue;
            }

            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                yield $decoded;
            }
        }

        // No newline in sight and the accumulator is already over the bound:
        // the frame that will never terminate must not grow memory past it
        // either - refuse NOW, mid-stream, not when the newline eventually
        // (never) arrives.
        if ($lines->pendingBytes() > self::MAX_SSE_FRAME_BYTES) {
            throw new ProviderException(
                'SSE frame exceeds the ' . self::MAX_SSE_FRAME_BYTES . '-byte bound ('
                . $lines->pendingBytes() . ' bytes accumulated without a line terminator).'
            );
        }
    }

    /**
     * End-of-stream drain for {@see decodeSseEvents()}.
     *
     * A well-behaved SSE server terminates its last event with "\n\n", but
     * nothing guarantees it - a connection closed straight after the final
     * `data:` line leaves that event sitting unread in `$buffer`. Terminating
     * the residue and re-entering the same decoder is deliberate: the trailing
     * event then goes through the identical `data:` / `[DONE]` / JSON handling
     * as every other, rather than a second parallel parse.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private static function flushSseBuffer(Reader $lines): \Generator
    {
        yield from self::decodeSseEvents("\n", $lines);
    }
    // -------------------------------------------------------------------------
    // Per-host hooks the shared wire delegates to (see trait docblock)
    // -------------------------------------------------------------------------

    /**
     * The body keys that are the host's own, merged before the shared fields
     * so they lead the document (key order is load-bearing for the goldens
     * that pin the transmitted bytes).
     *
     * @return array<string, mixed>
     */
    abstract protected function anthropicWireBodyPrelude(CompleteRequest $request): array;

    /** The transport name quoted in unary (non-streamed) diagnostics. */
    abstract protected function anthropicWireUnaryLabel(): string;

    /** The transport name quoted in streamed diagnostics. */
    abstract protected function anthropicWireStreamLabel(): string;
}
