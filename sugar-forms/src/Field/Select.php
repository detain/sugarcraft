<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Field;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\TimeoutException;
use SugarCraft\Forms\Util\RenderSafe;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Forms\HasThemeChrome;
use SugarCraft\Forms\Lang;
use SugarCraft\Forms\HasHydration;
use SugarCraft\Forms\Theme;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\FormSuggestionsReadyMsg;
use SugarCraft\Core\WorkerPool;
use SugarCraft\Forms\Field;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Forms\CarriesNonCtorState;
use SugarCraft\Forms\HasDynamicLabels;
use SugarCraft\Forms\HasHideFunc;
use SugarCraft\Forms\HasReadonly;
use SugarCraft\Forms\ItemList\ItemList;
use SugarCraft\Forms\ItemList\StringItem;

/**
 * Single-choice picker. Wraps {@see ItemList}; the field's value is the
 * highlighted item's title (or null when empty).
 */
final class Select implements \SugarCraft\Forms\Field, \SugarCraft\Forms\Hydratable
{
    use HasThemeChrome;
    use HasHydration;
    use HasValidation;

    use HasHideFunc;
    use HasDynamicLabels;
    use HasReadonly;
    use CarriesNonCtorState;

    /** @var list<string> */
    private array $fuzzyCandidates = [];

    /** @var string */
    private string $fuzzyFilterText = '';

    /** @var callable|null Async suggestions fetcher: receives filter text, returns PromiseInterface<list<string>> */
    private $asyncSuggestionsFetcher = null;

    /** @var int Debounce delay in ms for async suggestions */
    private int $asyncSuggestionsDebounceMs = 150;

    /** @var int Monotonic count of scheduled async fetches along this snapshot chain. Advanced only on the rebuilt instance by withPendingAsyncCancellation(), never in place on the snapshot update() ran on. Read as follows (Input.php carries the identical note): every flight stamps its generation onto the settling FormSuggestionsReadyMsg and the ready handler drops arrivals whose seq no longer matches. */
    private int $pendingAsyncSeq = 0;

    /** @var CancellationSource|null Cancellation source for the pending async operation */
    private ?CancellationSource $pendingAsyncCancellation = null;

    /** @var string Current filter text at the time async was scheduled */
    private string $pendingAsyncFilterText = '';

    /** @var float|null (F2/6.5 era) wall-clock ceiling in seconds per debounced async fetch; null = no added timeout */
    private ?float $asyncSuggestionsFetchTimeoutSeconds = null;

    /**
     * F2/2.2: the fuzzy filter path used to scatter
     * `new SmithWatermanMatcher()` across every apply site; the widget now
     * instantiates it at exactly ONE site — this constructor. Select is
     * immutable, so every mutate() rebuilds a sibling and the ctor seeds a
     * fresh matcher; the matcher is stateless apart from a lazily built
     * fallback scorer, so per-instance construction stays cheap and output
     * byte-identical. The census pins the single SITE, not instance reuse
     * across keystrokes (the survives-keystrokes wording was measured
     * false and the matcher was deliberately NOT made static).
     */
    private readonly SmithWatermanMatcher $matcher;

    private function __construct(
        public readonly string $key,
        public readonly ItemList $list,
        public readonly string $title,
        public readonly string $description,
        array $fuzzyCandidates = [],
        ?callable $asyncSuggestionsFetcher = null,
        int $asyncSuggestionsDebounceMs = 150,
        int $pendingAsyncSeq = 0,
        ?CancellationSource $pendingAsyncCancellation = null,
        string $pendingAsyncFilterText = '',
        public readonly ?string $enumClass = null,
        ?float $asyncSuggestionsFetchTimeoutSeconds = null,
    ) {
        $this->matcher = new SmithWatermanMatcher();
        $this->fuzzyCandidates = $fuzzyCandidates;
        $this->asyncSuggestionsFetcher = $asyncSuggestionsFetcher;
        $this->asyncSuggestionsDebounceMs = $asyncSuggestionsDebounceMs;
        $this->pendingAsyncSeq = $pendingAsyncSeq;
        $this->pendingAsyncCancellation = $pendingAsyncCancellation;
        $this->pendingAsyncFilterText = $pendingAsyncFilterText;
        $this->asyncSuggestionsFetchTimeoutSeconds = $asyncSuggestionsFetchTimeoutSeconds;
    }

    /**
     * @param array<string>|string ...$options RadioPills-shaped options: one
     * List or bare strings (
     * copy-paste parity across the
     * three picker fields)
     */
    public static function new(string $key, array|string ...$options): self
    {
        $flat = count($options) === 1 && is_array($options[0]) ? array_values($options[0]) : array_map(strval(...), $options);
        $items = array_map(static fn(string $o) => new StringItem($o), $flat);

        return new self(
            key:                       $key,
            list:                      ItemList::new($items, 60, 5)->withShowDescription(false),
            title:                     '',
            description:               '',
            fuzzyCandidates:           [],
            asyncSuggestionsFetcher:  null,
            asyncSuggestionsDebounceMs: 150,
            pendingAsyncSeq:           0,
            pendingAsyncCancellation:  null,
            pendingAsyncFilterText:   '',
        );
    }

    public function withOptions(string ...$options): self
    {
        $items = array_map(static fn(string $o) => new StringItem($o), $options);
        return $this->mutate(list: $this->list->withItems($items));
    }

    /**
     * Provide a candidate pool that is filtered and ranked by fuzzy
     * substring match (Smith-Waterman scoring) against the user's
     * filter keystrokes. The suggestion list ranks by score; user picks
     * via arrow keys. Mirrors no upstream symbol: huh has no fuzzy surface
     * (SugarCraft extension, modelled on prompt-toolkit's FuzzyWordCompleter —
     * see the research doc §2.3, docs/research/libraries/sugar-forms-huh-research.md).
     *
     * @param list<string> $candidates
     */
    public function withFuzzySuggestions(array $candidates): self
    {
        $items = array_map(static fn(string $o) => new StringItem($o), $candidates);
        return $this->mutate(
            list: $this->list->withItems($items),
            fuzzyCandidates: $candidates,
        );
    }

    /**
     * Async suggestions via a callable that returns a Promise.
     * Debounces for $debounceMs after each filter keystroke, then calls the fetcher.
     * The fetcher receives the current filter text and returns a promise of suggestions.
     * Mirrors no upstream symbol: huh has no async suggestion surface
     * (SugarCraft extension; the cancellation shape follows inquirer.js's
     * AbortSignal pattern — see the research doc §2.3).
     *
     * WORKER POOL STATUS: the fetch runs on the MAIN event loop —
     * {@see scheduleAsyncSuggestions()} debounces via {@see Loop::addTimer()}
     * and invokes the fetcher in-loop; nothing is offloaded. The
     * {@see WorkerPool} parameter is accepted for signature parity with the
     * planned offload path and is DISCARDED here (Select does not even store
     * it; Input stores the same dead parameter). Wiring real offloading is
     * deferred to a follow-up async lane with no tracked plan file yet —
     * until then passing a pool has NO effect, and fetchers that block will
     * block the loop.
     *
     * TRUST BOUNDARY: $fetcher runs in-loop (from the debounce timer's
     * callback, through {@see AsyncFetcher::runAndSettle()}), so it MUST
     * return a promise backed by loop-friendly I/O — an async client
     * resolving off socket/stream handles. A synchronous call (file I/O,
     * curl, a blocking DB query) blocks the whole loop for its duration,
     * and $fetchTimeoutSeconds cannot save it:
     * {@see AsyncOps::withTimeout()} races the RETURNED promise only, and
     * a blocking fetcher never gets as far as returning one. WORKER POOL
     * STATUS above is why there is no offload to fall back on yet.
     *
     * @param callable(string):PromiseInterface<list<string>> $fetcher Receives filter text, returns promise of suggestions; MUST be backed by loop-friendly I/O — see TRUST BOUNDARY above
     * @param int $debounceMs Milliseconds to wait after last keystroke before fetching (default 150)
     * @param WorkerPool|null $workerPool RESERVED — accepted, never consulted; see WORKER POOL STATUS above
     * @param float|null $fetchTimeoutSeconds (F2/6.5): when set, each in-flight
     * fetch is raced against this wall-clock ceiling (seconds) via
     * {@see AsyncOps::withTimeout()}; a breach rejects with
     * {@see TimeoutException}. Default null awaits with NO added timeout —
     * identical to the pre-ceiling (untimed) behavior. The ceiling races
     * the returned promise only — it cannot interrupt a fetcher that
     * blocks before returning one (TRUST BOUNDARY above).
     * ASYNC DESIGN: see Input::withAsyncSuggestions() for the
     * notes (single-resolve fetch, quiet supersession via null-resolution
     * 6.6, opt-in $fetchTimeoutSeconds 6.5, acceptable debounce timers 6.4).
     */
    public function withAsyncSuggestions(callable $fetcher, int $debounceMs = 150, ?WorkerPool $workerPool = null, ?float $fetchTimeoutSeconds = null): self
    {
        // Config-door validation, identical to the Input twin.
        AsyncFetcher::validateConfig($this->key, $debounceMs, $fetchTimeoutSeconds);

        return $this->carryNonCtorState(new self(
            key:                       $this->key,
            list:                      $this->list,
            title:                     $this->title,
            description:               $this->description,
            fuzzyCandidates:           $this->fuzzyCandidates,
            asyncSuggestionsFetcher:   $fetcher,
            asyncSuggestionsDebounceMs: $debounceMs,
            pendingAsyncSeq:           $this->pendingAsyncSeq,
            pendingAsyncCancellation:  $this->pendingAsyncCancellation,
            pendingAsyncFilterText:    $this->pendingAsyncFilterText,
            // sibling: enumClass is ctor state these two rebuild sites used
            // to drop back to null; thread it (measured: Select::async() on an
            // enum Select silently erased the enum cast before this fix).
            enumClass:                 $this->enumClass,
            asyncSuggestionsFetchTimeoutSeconds: $fetchTimeoutSeconds,
        ));
    }

    /**
     * Short-form alias for withAsyncSuggestions.
     */
    public function async(callable $fetcher, int $debounceMs = 150, ?WorkerPool $workerPool = null, ?float $fetchTimeoutSeconds = null): self
    {
        return $this->withAsyncSuggestions($fetcher, $debounceMs, $workerPool, $fetchTimeoutSeconds);
    }

    public function withTitle(string $t): self        { return $this->mutate(title: $t); }
    public function withDescription(string $d): self  { return $this->mutate(description: $d); }
    public function withHeight(int $h): self          { return $this->mutate(list: $this->list->setSize($this->list->width, max(1, $h))); }

    /**
     * Opt the dropdown into a strict LINES page budget instead of the
     * Item-count `height`: with descriptions on,
     * item-count height can paint up to twice the lines it nominally
     * budgets). 0 restores item-count windowing.
     */
    public function withVisibleLines(int $lines): self
    {
        return $this->mutate(list: $this->list->withVisibleLines(max(0, $lines)));
    }

    /**
     * Clip list lines to this cell budget (ItemList honours it in view —
     * 's per-line clip). The height slot rides through untouched.
     */
    public function withWidth(int $w): self           { return $this->mutate(list: $this->list->setSize(max(1, $w), $this->list->height)); }

    /**
     * Pre-select an option by its 0-based index. Negative indices clamp
     * to 0; the inner {@see ItemList} clamps the upper bound. Handy for
     * showing a form's current value before the user touches it.
     */
    public function withSelectedIndex(int $index): self
    {
        return $this->mutate(list: $this->list->select(max(0, $index)));
    }

    /**
     * Pre-select the option whose value matches `$value`. When the value
     * is not among the field's options the selection is left unchanged.
     * Delegates to {@see withSelectedIndex()} once the index is resolved.
     */
    public function withSelected(string $value): self
    {
        foreach ($this->list->items() as $i => $item) {
            if ($item->title() === $value) {
                return $this->withSelectedIndex($i);
            }
        }
        return $this;
    }

    /**
     * When a backed enum class is provided, the selected value is projected
     * to the enum via `EnumClass::tryFrom($stringValue)` (unmappable titles
     * read null — see value()). The option titles
     * must match the enum case values exactly. Mirrors no upstream symbol: huh has
     * no enum option mode (SugarCraft-native, modeled on tty-prompt enum_select
     * per docs/research/libraries/sugar-forms-huh-research.md §3.6).
     *
     * @param class-string<\BackedEnum> $enumClass
     */
    public function withEnum(string $enumClass): self
    {
        return $this->mutate(enumClass: $enumClass);
    }

    // Short-form aliases.
    public function title(string $t): self                { return $this->withTitle($t); }
    public function desc(string $d): self                 { return $this->withDescription($d); }
    public function height(int $h): self                  { return $this->withHeight($h); }
    public function width(int $w): self                   { return $this->withWidth($w); }
    public function options(string ...$options): self    { return $this->withOptions(...$options); }
    public function fuzzy(array $candidates): self         { return $this->withFuzzySuggestions($candidates); }
    public function enum(string $enumClass): self         { return $this->withEnum($enumClass); }
    public function selected(string $v): self               { return $this->withSelected($v); }
    public function selectedIndex(int $index): self         { return $this->withSelectedIndex($index); }
    public function visibleLines(int $lines): self          { return $this->withVisibleLines($lines); }

    /**
     * Attach the cancellation source of a NEWLY scheduled async fetch. The
     * returned instance also carries the advanced schedule sequence — the
     * increment rides this rebuild instead of writing to the snapshot
     * update() was called on, so an already-handed-out instance never
     * changes underneath its holder.
     *
     * This is the single arm door, so it is also where the list's
     * sugar-forms-STEP-19 (sugar-forms-015) searching row is armed: a new
     * flight is pending by definition here, and the frame must say
     * `list.searching` instead of lying with `list.no_matches` while the
     * provider round-trip is in flight. The ready handler clears it when the
     * matching generation settles.
     *
     * @internal
     */
    public function withPendingAsyncCancellation(CancellationSource $cancellationSource): self
    {
        return $this->carryNonCtorState(new self(
            key:                       $this->key,
            list:                      $this->list->withSearching(true),
            title:                     $this->title,
            description:               $this->description,
            fuzzyCandidates:           $this->fuzzyCandidates,
            asyncSuggestionsFetcher:  $this->asyncSuggestionsFetcher,
            asyncSuggestionsDebounceMs: $this->asyncSuggestionsDebounceMs,
            pendingAsyncSeq:           $this->pendingAsyncSeq + 1,
            pendingAsyncCancellation:  $cancellationSource,
            pendingAsyncFilterText:    $this->pendingAsyncFilterText,
            enumClass: $this->enumClass, // sibling carry (see withAsyncSuggestions)
            asyncSuggestionsFetchTimeoutSeconds: $this->asyncSuggestionsFetchTimeoutSeconds,
        ));
    }

    public function key(): string  { return $this->key; }
    /**
     * Enum mode projects through {@see \BackedEnum::tryFrom()}, NOT from():
     * an option title that drifted off the enum (the pool was re-armed with
     * a subset, the enum gained/renamed cases) projects to null so the
     * frame path `Form::values()` never explodes. The
     * option titles are expected to match enum case values exactly; a null
     * read IS the divergence signal, and hydrate surfaces the absent-value
     * note via {@see Form::$hydrateNotes}.
     */
    public function value(): mixed
    {
        $sel = $this->list->selectedItem();
        $value = $sel?->title();
        if ($value === null || $this->enumClass === null) {
            return $value;
        }
        return $this->enumClass::tryFrom($value);
    }

    public function focus(): array
    {
        [$l, $cmd] = $this->list->focus();
        return [$this->mutate(list: $l), $cmd];
    }

    public function blur(): Field
    {
        return $this->mutate(list: $this->list->blur());
    }

    public function update(Msg $msg): array
    {
        // Handle async suggestions result. Guarded for read-only: a picker's
        // value IS its highlighted entry, so replacing the candidate list here
        // re-points selectedItem() and drifts the reported value — exactly the
        // buffer freeze the 5.10 ruling enforces. A fetch armed while editable
        // (or a misrouted fieldKey) must not move a frozen picker's value when
        // it lands after the field went read-only (review follow-up).
        if ($msg instanceof FormSuggestionsReadyMsg && $msg->fieldKey === $this->key) {
            // Gates (identical to the Input twin): superseded
            // generation or unfocused field DISCARDS the arrival.
            if ($msg->seq !== $this->pendingAsyncSeq || !$this->isFocused()) {
                return [$this, null];
            }
            if ($this->isReadonly()) {
                return [$this, null];
            }
            $items = array_map(
                static fn(string $o) => new StringItem($o),
                $msg->suggestions,
            );
            // sugar-forms-STEP-19 (sugar-forms-015): the generation this
            // field armed has settled — the empty row goes back to telling
            // the truth (list.no_matches / list.no_items).
            $next = $this->mutate(list: $this->list->withItems($items)->withSearching(false));
            return [$next, null];
        }

        // Read-only: refuse the mutating message set — keys stay refused
        // except the sanctioned cursor motion, and the paste / editor
        // envelopes (never navigation) are refused at the field door too
        // (audit). Mouse stays through: picker cursor placement is
        // navigation by the 5.10 ruling.
        if ($this->isReadonly() && self::isReadonlyMutatingMsg($msg) && !self::isReadonlyNavigationKey($msg)) {
            return [$this, null];
        }

        [$l, $cmd] = $this->list->update($msg);

        // Apply fuzzy filtering when we have fuzzy candidates and list is in filtering mode.
        if ($this->fuzzyCandidates !== [] && $l->isFiltering()) {
            $filterText = $l->filterText;
            if ($filterText === '') {
                // No filter text - show all candidates in original order
                $items = array_map(
                    static fn(string $o) => new StringItem($o),
                    $this->fuzzyCandidates,
                );
                $l = $l->withItems($items);
            } else {
                // Apply fuzzy ranking via sugar-fuzzy's SmithWatermanMatcher.
                $results = $this->matcher->matchAll($filterText, $this->fuzzyCandidates);
                if ($results !== []) {
                    $ranked = array_map(static fn($r) => $r->haystack, $results);
                    $items = array_map(static fn(string $o) => new StringItem($o), $ranked);
                    $l = $l->withItems($items);
                }
            }
        }

        $next = $this->mutate(list: $l);

        // Schedule async suggestions with debounce when filter text changes and is not empty
        // Cancel any previously pending operation so only the latest keystroke fires
        if ($this->asyncSuggestionsFetcher !== null
            && $l->isFiltering()
            && $l->filterText !== ''
            && $l->filterText !== $this->list->filterText
        ) {
            // Cancel previous pending async
            $this->pendingAsyncCancellation?->cancel();
            // Create a new cancellation source and store it on $next
            $next = $next->withPendingAsyncCancellation(CancellationSource::new());
            $asyncCmd = $this->scheduleAsyncSuggestions($next, $l->filterText);
            if ($cmd !== null) {
                // Both the inner Cmd and the debounced fetch Cmd must run.
                return [$next, Cmd::batch($cmd, $asyncCmd)];
            }
            return [$next, $asyncCmd];
        }

        return [$next, $cmd];
    }

    /**
     * Schedule async suggestions fetch with debounce.
     * Returns a Cmd that will perform the debounce and return AsyncCmd.
     * Uses CancellationSource to cancel the previous pending operation when
     * the user types again before the debounce window elapses.
     *
     * @param self $field The field instance to use for getting current input value
     * @param string $filterText The filter text at scheduling time
     * @return \Closure|null Returns a Cmd closure, or null if no async suggestions
     */
    private function scheduleAsyncSuggestions(self $field, string $filterText): ?\Closure
    {
        // Use the cancellation source already stored on $field (passed from update()).
        // This is the CancellationSource that gets cancelled on subsequent keystrokes,
        // ensuring rapid keystrokes cancel previous pending async operations.
        $cancellationSource = $field->pendingAsyncCancellation;
        $fetcher = $this->asyncSuggestionsFetcher;
        $debounceMs = $this->asyncSuggestionsDebounceMs;
        $timeoutSeconds = $this->asyncSuggestionsFetchTimeoutSeconds;
        $fieldKey = $this->key;

        // Store the filter text at time of scheduling for sequence tracking
        $scheduledFilterText = $filterText;

        $seq = $field->pendingAsyncSeq; // the POST-increment snapshot

        return function () use ($fetcher, $debounceMs, $timeoutSeconds, $fieldKey, $scheduledFilterText, $cancellationSource, $seq): \SugarCraft\Core\AsyncCmd {
            $deferred = new Deferred();
            $token = $cancellationSource->token();

            // F2/6.6: cancellation resolves with NULL (the
            // consumer program discards null resolutions) instead of rejecting
            // see the identical fix in Input::scheduleAsyncSuggestions().
            $token->onCancel(static function () use ($deferred): void {
                $deferred->resolve(null);
            });

            // Schedule the debounce timer
            Loop::addTimer($debounceMs / 1000.0, function () use ($fetcher, $fieldKey, $deferred, $token, $scheduledFilterText, $timeoutSeconds, $seq): void {
                // Check if cancelled before proceeding
                if ($token->isCancelled()) {
                    return;
                }

                // Call the fetcher through the shared guard — the exact
                // shape HasAsyncValidation::validateAsync() runs: host
                // failures surface as a rejected deferred, never as a
                // Loop-unwinding throw or an unconsumed TypeError (;
                // one definition with the Input twin).
                AsyncFetcher::runAndSettle($fetcher, $scheduledFilterText, $fieldKey, $timeoutSeconds, $deferred, $seq);
            });

            return new \SugarCraft\Core\AsyncCmd($deferred->promise());
        };
    }

    public function view(bool $showErrors = true, ?Theme $theme = null): string
    {
        $lines = [];
        $title = $this->resolveTitle($this->title);
        $desc  = $this->resolveDescription($this->description);
        // A focused Select gains the caret glyph
        // through the theme prompt slot — focus used to paint no mark at
        // all on the collapsed/expanded title row. Unthemed keeps the
        // legacy plain bytes.
        $caret = ($theme !== null && $this->list->focused) ? $theme->prompt->render('❯ ') : '';
        if ($title !== '') { $lines[] = $caret . $this->themedTitle($title, $theme) . $this->readonlyTitleSuffix(); }
        if ($desc  !== '') { $lines[] = RenderSafe::clean($desc); }
        $lines[] = $this->list->view($theme);
        foreach ($this->validationErrorLines($showErrors, $theme) as $errorLine) {
            $lines[] = $errorLine;
        }
        return implode("\n", $lines);
    }

    public function isFocused(): bool         { return $this->list->focused; }
    /**
     * NOTE (accessor era, 2026-10-24): this getTitle() read cannot lose its
     * get* prefix — the bare title() slot is a live fluent setter defined
     * above, and PHP admits one method per name. Treated as the documented
     * legal exception (sugar-style precedent); owner-pending and rostered in
     * tests/AccessorDeprecationTest.php until a vocabulary ruling lands.
     */
    public function getTitle(): string        { return $this->resolveTitle($this->title); }
    /** Static description, same shape as {@see getTitle()}. */
    public function description(): string  { return $this->resolveDescription($this->description); }
    /**
     * @deprecated Use the bare {@see self::description()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getDescription(): string { return $this->description(); }

    /**
     * Validation arrived with: the rule judges the
     * selected option string (null on an empty list) via {@see
     * HasValidation}. The old "can never hold an error" doctrine was the
     * matrix hole this closes — the highlighted entry is a legal CHOICE
     * but no longer the end of the story: hosts may require a category of
     * option the list itself cannot express. The whole validation surface —
     * withValidator, validator, error, revalidate — arrives via
     * {@see HasValidation}.
     */
    /**
     * @deprecated Use the bare {@see self::error()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getError(): ?string { return $this->error(); }
    public function skippable(): bool         { return false; }

    /**
     * In filter mode the inner ItemList uses Enter to leave the filter
     * and Escape to clear it; both must be consumed locally so the Form
     * doesn't advance/abort while the user is filtering. Up / Down also
     * belong to the list — without consuming them the form would steal
     * arrow keys for between-field navigation.
     */
    public function consumes(Msg $msg): bool
    {
        // (a) family: the async-resolution envelope is
        // special-handled by update(), so the claim must be honest here.
        if ($msg instanceof FormSuggestionsReadyMsg) {
            return $msg->fieldKey === $this->key;
        }
        if (!$this->list->focused || !$msg instanceof KeyMsg) {
            return false;
        }
        if ($msg->type === KeyType::Up || $msg->type === KeyType::Down) {
            return true;
        }
        if ($this->list->isFiltering()) {
            return $msg->type === KeyType::Enter || $msg->type === KeyType::Escape;
        }
        return false;
    }

    /**
     * {@inheritdoc} — accepts a stringable option value. An
     * Absent option declines the restore via the notes channel
     * instead of throwing.
     */
    public function hydrateValue(mixed $raw, array &$notes = []): static
    {
        $v      = $this->snapshotString($raw);
        $chosen = $this->withSelected($v);
        if ($chosen === $this) {
            // withSelected() declines an absent value (documented public
            // no-op); the snapshot restore must not diverge silently — tell it.
            $notes[$this->key()] = Lang::t('form.hydrate_not_in_options', ['key' => $this->key(), 'value' => $v]);
        }
        return $chosen;
    }

    private function mutate(?ItemList $list = null, ?string $title = null, ?string $description = null, ?string $enumClass = null, ?array $fuzzyCandidates = null, bool $fuzzyCandidatesSet = false): self
    {
        return $this->validationRide($this->carryNonCtorState(new self(
            key:                       $this->key,
            list:                      $list        ?? $this->list,
            title:                     $title       ?? $this->title,
            description:               $description ?? $this->description,
            fuzzyCandidates:           $fuzzyCandidatesSet ? $fuzzyCandidates : $this->fuzzyCandidates,
            asyncSuggestionsFetcher:  $this->asyncSuggestionsFetcher,
            asyncSuggestionsDebounceMs: $this->asyncSuggestionsDebounceMs,
            pendingAsyncSeq:           $this->pendingAsyncSeq,
            pendingAsyncCancellation:  $this->pendingAsyncCancellation,
            pendingAsyncFilterText:    $this->pendingAsyncFilterText,
            asyncSuggestionsFetchTimeoutSeconds: $this->asyncSuggestionsFetchTimeoutSeconds,
            enumClass:                 $enumClass  ?? $this->enumClass,
        )));
    }
}