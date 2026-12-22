<?php

declare(strict_types=1);

namespace SugarCraft\Markdown;

use SugarCraft\Markdown\Render\AutolinkMarker;
use SugarCraft\Markdown\Render\BlockContext;
use SugarCraft\Markdown\Render\BlockKind;
use SugarCraft\Markdown\Render\BlockStack;
use SugarCraft\Markdown\Render\ParagraphBatch;
use SugarCraft\Markdown\Render\SectionStream;
use SugarCraft\Markdown\Style\StyleCascade;
use SugarCraft\Markdown\Style\StyleSheet;
use SugarCraft\Core\SgrState;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Style\Table\Table as StyleTable;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\Autolink\EmailAutolinkParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\Table as MdTable;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Extension\DescriptionList\Node\DescriptionList as MdDescriptionList;
use League\CommonMark\Extension\DescriptionList\DescriptionListExtension;
use League\CommonMark\Extension\DescriptionList\Node\Description;
use League\CommonMark\Extension\DescriptionList\Node\DescriptionTerm;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Reference\ReferenceInterface;
use League\CommonMark\Reference\ReferenceMapInterface;

/**
 * Markdown → ANSI renderer. Parses input with `league/commonmark` and
 * walks the resulting AST, producing styled strings via the {@see Theme}.
 *
 * Block-level nodes return text that already ends in trailing newlines;
 * inline nodes return inline fragments. Unknown node types fall back to
 * concatenating their children — graceful degradation for any extension
 * the renderer doesn't know about.
 */
final class Renderer
{
    private const EMOJI_SHORTCODE_PATTERN = '/:([a-z0-9_+-]+):/i';

    /**
     * Curated emoji layer — merged OVER {@see GithubEmoji::MAP} in
     * {@see expandEmojiShortcodes()}, so these bytes stay whatever they
     * have always been even where GitHub maps the same code differently
     * (:email:/:phone: here are receiver glyphs, GitHub's are envelopes
     * and telephones; :heart:/:warning: carry the emoji presentation
     * selector U+FE0F). Every key MUST match EMOJI_SHORTCODE_PATTERN's
     * capture class — a key with stray whitespace is dead code (the
     * leading-space ` headphones` slip that once shipped proved it;
     * EmojiParityTest censuses the shape so it cannot return).
     */
    private const HOUSE_EMOJI = [
        'smile'      => '😄', 'grin'       => '😁',
        'heart'      => '❤️', 'fire'       => '🔥',
        'rocket'     => '🚀', 'star'       => '⭐',
        'thumbsup'   => '👍', 'thumbsdown' => '👎',
        'check'      => '✅', 'x'          => '❌',
        'warning'    => '⚠️', 'info'       => 'ℹ️',
        'tada'       => '🎉', 'sparkles'   => '✨',
        'candy'      => '🍬', 'sugar'      => '🍭',
        'honey'      => '🍯',
        'clap'       => '👏', 'eyes'       => '👀',
        'tongue'     => '👅', 'wink'       => '😉',
        'sob'        => '😭', 'sleeping'   => '😴',
        'zzz'        => '💤', 'headphones' => '🎧',
        'mail'       => '📧', 'email'      => '📧',
        'phone'      => '📞', 'camera'     => '📷',
        'gift'       => '🎁', 'pencil'     => '📝',
        'hammer'     => '🔨', 'wrench'     => '🔧',
        'bug'        => '🐛', 'dragon'     => '🐉',
        'koala'      => '🐨', 'tiger'      => '🐯',
        'rabbit'     => '🐰', 'snake'      => '🐍',
    ];

    public readonly Theme $theme;
    /**
     * The CommonMark parser and the seed the parse in flight reads, built
     * lazily on first {@see render()}. Shared by every renderer that
     * {@see mutate()} derives from this one, so the chainable `with*()`
     * builders never rebuild the parser/Environment: only the first render
     * in a family pays that cost.
     */
    private ParserBundle $bundle;

    /**
     * Per-stock-theme render bundles for {@see renderMarkdown()}
     * (SM-S53), keyed by the stock Theme instance's object id — the ids
     * can never be recycled because Theme's stock memo holds the objects.
     *
     * @var array<int, self>
     */
    private static array $stockRenderers = [];

    /**
     * Upper bound on {@see cached()} entries. A frame loop asks for one or
     * two (theme, width) pairs; the bound only stops a process that keeps
     * minting custom themes from holding every one of them alive.
     */
    private const CACHE_LIMIT = 32;

    /**
     * The renderers {@see cached()} handed out, keyed by theme identity and
     * width, oldest first. Each entry holds its theme, so the object id in
     * its key cannot be recycled while the entry exists.
     *
     * @var array<string, self>
     */
    private static array $cache = [];

    /**
     * The options in effect, readable after construction (SM-S12): the
     * constructor is their single gate (SM-S50: a non-positive wrapWidth
     * is refused, not normalised) and every `with*()` builder rebuilds
     * through it, so these properties answer "what will this renderer
     * actually do".
     * They are public readonly instead of bare accessors because the
     * short-form builder aliases already occupy the bare names
     * (`wordWrap()`, `sanitize()`, … are setters), and PHP method names
     * are case-insensitive regardless.
     */
    public readonly ?int $wrapWidth;
    public readonly bool $emitHyperlinks;
    public readonly ?string $baseUrl;
    public readonly bool $tableWrap;
    public readonly bool $inlineTableLinks;
    public readonly bool $tableColumnBudget;

    /** Share the width out over a table's columns and wrap inside them ({@see withTableColumnWrap()}). */
    public readonly bool $tableColumnWrap;

    /** Clip rendered fence lines at the available width ({@see withFenceColumnBudget()}). */
    public readonly bool $fenceColumnBudget;
    public readonly bool $preservedNewLines;
    public readonly bool $expandEmoji;
    public readonly bool $sanitize;

    /** Prefix fence lines with a padded, measurable line-number gutter ({@see withLineNumbers()}). */
    public readonly bool $lineNumbers;

    /**
     * Heading IDs whose sections render folded ({@see withFolds()}), in the
     * order given. Empty when nothing folds.
     *
     * @var list<string>
     */
    public readonly array $folds;
    private readonly bool $textIsPlain;
    private bool $inTableCell = false;

    /**
     * The theme's `headingCase` while a heading's inline content renders,
     * null elsewhere. Applied per Text node by {@see renderText()}, before
     * styling, so the transform never reaches SGR or OSC-8 bytes.
     */
    private ?string $textCase = null;

    /**
     * The source lines of the document {@see render()} is rendering when
     * {@see withPreservedNewLines()} is on, null otherwise. Read by
     * {@see renderChildren()} to restore the blank lines between blocks.
     *
     * @var list<string>|null
     */
    private ?array $sourceLines = null;

    /** Active block context stack for indent/width computation. */
    private ?BlockStack $blockStack = null;

    /** Cascading stylesheet for per-depth block styling. */
    private ?StyleSheet $styleSheet = null;

    /**
     * Cascaded style already built per "BlockKind name:depth", paired with
     * the parent style that answer was built against — see
     * {@see cascadeFor()}. Empty until the first block of a render needs one.
     *
     * @var array<string, array{Style, Style}> kind:depth => [parent, cascaded]
     */
    private array $cascadeMemo = [];

    /** The sheet {@see $cascadeMemo} was built against, null before the first. */
    private ?StyleSheet $cascadeMemoSheet = null;

    /** Ceiling on {@see $cellMemo}; a fuller memo starts over. */
    private const CELL_MEMO_LIMIT = 2048;

    /** Longest cell source {@see $cellMemo} keeps, so its size stays bounded in bytes too. */
    private const CELL_MEMO_MAX_BYTES = 2048;

    /**
     * Cells {@see wrapCell()} has wrapped, keyed by everything the result
     * depends on besides the theme, which is fixed for this instance. A table
     * that is still arriving is rendered again for every chunk; its finished
     * cells are answered from here, so a chunk pays for the cell it changed.
     *
     * @var array<string, string>
     */
    private array $cellMemo = [];

    /** Caller cascade supplied by {@see withStyleSheet()}; null = fresh base per render (unset or cleared). */
    private readonly ?StyleSheet $styleSheetOverride;

    /**
     * Ceiling on one emphasis-delimiter run (`*` or `_`) accepted by
     * {@see render()}. league/commonmark 2.10.12's delimiter/emphasis stack
     * dies with an UNCAUGHT-ABLE SIGSEGV (rc=139, no PHP exception, core
     * dumped) on a long enough matched opener/closer flood, so the only
     * in-lib defence is a pre-parse refusal (sugar-markdown-001). The
     * number is the measured safe envelope at this tip: a matched
     * `*`-sandwich of 32000 runs renders cleanly (rc=0) and 32768 crashes,
     * so the ceiling sits at the top of what was proven to survive —
     * comfortably above the ≤30k adversarial band and above the
     * candy-mdview DocumentGate door (4096), which this floor backs up
     * rather than undercuts. A run of 32k identical delimiters has zero
     * legitimate document use; refusing it costs nothing real.
     */
    public const MAX_DELIMITER_RUN = 32_000;

    public function __construct(
        ?Theme $theme = null,
        ?int $wrapWidth = null,
        bool $emitHyperlinks = true,
        ?string $baseUrl = null,
        bool $tableWrap = false,
        bool $inlineTableLinks = true,
        bool $tableColumnBudget = false,
        bool $preservedNewLines = false,
        bool $expandEmoji = false,
        bool $sanitize = true,
        bool $fenceColumnBudget = false,
        ?StyleSheet $styleSheetOverride = null,
        bool $lineNumbers = false,
        array $folds = [],
        bool $tableColumnWrap = false,
    ) {
        $this->theme = $theme ?? Theme::ansi();
        $this->bundle = new ParserBundle();
        // SM-S50: a zero/negative width is not "off" — off is null. Fail
        // fast at the boundary instead of silently normalising a bug away.
        if ($wrapWidth !== null && $wrapWidth <= 0) {
            throw new \InvalidArgumentException(
                'word wrap width must be a positive column count, or null to disable wrapping; got ' . $wrapWidth
            );
        }
        $this->wrapWidth = $wrapWidth;
        $this->emitHyperlinks = $emitHyperlinks;
        $this->baseUrl = $baseUrl;
        $this->tableWrap = $tableWrap;
        $this->inlineTableLinks = $inlineTableLinks;
        $this->tableColumnBudget = $tableColumnBudget;
        $this->tableColumnWrap = $tableColumnWrap;
        $this->preservedNewLines = $preservedNewLines;
        $this->expandEmoji = $expandEmoji;
        $this->sanitize = $sanitize;
        $this->fenceColumnBudget = $fenceColumnBudget;
        $this->styleSheetOverride = $styleSheetOverride;
        $this->lineNumbers = $lineNumbers;
        // sugar-markdown-010: fold IDs reach array_flip() in renderChildren(),
        // which warns and silently drops anything it cannot flip (null, array,
        // float, object). Fail fast at the boundary, the same door style as
        // $wrapWidth above, so every entry path — direct construction and
        // every with*() routed through mutate() — is covered, not just the
        // setter. The message names the element's type and index, never its
        // value: fold IDs are caller-supplied text.
        foreach ($folds as $foldIndex => $foldId) {
            if (!is_string($foldId)) {
                throw new \InvalidArgumentException(
                    'fold heading ID must be a string; got ' . gettype($foldId) . ' at index ' . $foldIndex
                );
            }
        }
        $this->folds = array_values(array_unique($folds));
        $this->textIsPlain = $this->theme->text === null || $this->isPlainStyle($this->theme->text);
    }

    /**
     * Lazily build (and memoise, on the shared {@see ParserBundle}) the
     * CommonMark parser. Deferring construction out of `__construct()` means
     * the `with*()` builders do not assemble the Environment + extension set
     * on every call; the parser is assembled once per family, on its first
     * render. Extension set is identical to the previous eager build, so
     * render output is byte-for-byte unchanged.
     */
    private function parser(): MarkdownParser
    {
        $bundle = $this->bundle;
        if ($bundle->parser === null) {
            $env = new Environment();
            $env->addExtension(new CommonMarkCoreExtension());
            $env->addExtension(new TableExtension());
            $env->addExtension(new TaskListExtension());
            $env->addExtension(new StrikethroughExtension());
            $env->addExtension(new AutolinkExtension());
            $env->addExtension(new DescriptionListExtension());
            // Tag autolinks so renderLink() can tell `<a@b.c>` from
            // `[a@b.c](mailto:a@b.c)` — the parser builds both as the same
            // Link. One priority above each wrapped parser so it runs first.
            $env->addInlineParser(new AutolinkMarker(new AutolinkParser()), 51);
            $env->addInlineParser(new AutolinkMarker(new EmailAutolinkParser()), 1);
            // Fires once per parse, before any line is read, on the fresh
            // map the parse resolves references against. Seeded entries go
            // in first, so the section's own duplicates lose to them, which
            // is CommonMark's first-definition-wins across the whole document.
            // It closes over the bundle, not $this: the parser is shared by
            // derived renderers, and each must see the seed it set.
            $env->addEventListener(DocumentPreParsedEvent::class, function (DocumentPreParsedEvent $event) use ($bundle): void {
                if ($bundle->seedReferences === null) {
                    return;
                }
                $map = $event->getDocument()->getReferenceMap();
                foreach ($bundle->seedReferences as $reference) {
                    if (!$map->contains($reference->getLabel())) {
                        $map->add($reference);
                    }
                }
            });
            $bundle->parser      = new MarkdownParser($env);
            $bundle->environment = $env;
        }
        return $bundle->parser;
    }

    /**
     * Parse a whole document, batching it through
     * {@see \SugarCraft\Markdown\Render\ParagraphBatch} when it is nothing
     * but plain paragraphs.
     *
     * Both document doors go through here — {@see render()} and
     * {@see parseSection()} — so the streaming family and the one-shot render
     * take the same answer for the same bytes, which is what keeps
     * `stream() === render()` byte-exact under the fast path. The batch
     * returns null for anything it cannot prove plain, and league parses it as
     * it always has; an accepted flood skips league's per-line block machinery
     * (sugar-markdown-002).
     */
    private function parseBatched(string $markdown): Document
    {
        $bundle = $this->bundle;
        if ($bundle->paragraphBatch === null) {
            $this->parser();
            $bundle->paragraphBatch = new ParagraphBatch($bundle->environment);
        }

        return $bundle->paragraphBatch->parse($markdown) ?? $this->parser()->parse($markdown);
    }

    public static function ansi(): self
    {
        return new self(Theme::ansi());
    }
    public static function plain(): self
    {
        return new self(Theme::plain());
    }
    public static function ascii(): self
    {
        return new self(Theme::ascii());
    }
    public static function notty(): self
    {
        return new self(Theme::notty());
    }
    public static function dark(): self
    {
        return new self(Theme::dark());
    }
    public static function light(): self
    {
        return new self(Theme::light());
    }
    public static function dracula(): self
    {
        return new self(Theme::dracula());
    }
    public static function tokyoNight(): self
    {
        return new self(Theme::tokyoNight());
    }
    public static function pink(): self
    {
        return new self(Theme::pink());
    }

    /**
     * Top-level convenience: render Markdown with a one-shot
     * `Renderer` instance and return the ANSI string. Mirrors
     * glamour's package-level `Render` function.
     *
     * Pass a Theme to pick a stock or custom theme; default ansi.
     * For repeated rendering with the same theme, build a Renderer
     * directly and reuse it (the parser is cached per instance).
     * Stock themes are memoised instances ({@see Theme::isStock()}), so
     * their render bundle — Environment, extension set, parsed
     * references — is built once and reused by every call (SM-S53);
     * custom themes get the historic one-shot instance.
     *
     * The output carries the {@see render()} trailing-newline law: never
     * a final "\n" — and that law's space caveat applies here too, so a
     * caller wanting whitespace-free bytes still rtrims.
     */
    public static function renderMarkdown(string $markdown, ?Theme $theme = null): string
    {
        $theme ??= Theme::ansi();
        if (!Theme::isStock($theme)) {
            return (new self($theme))->render($markdown);
        }
        // Safe id key: the stock memo in Theme pins a strong reference to
        // this object for the process lifetime, so its id is never recycled
        // behind our back.
        $renderer = self::$stockRenderers[spl_object_id($theme)] ??= new self($theme);
        return $renderer->render($markdown);
    }

    /**
     * The shared renderer for $theme at $width columns, built on first use
     * and returned as the same instance after that. A caller that renders on
     * every frame (a TUI pane, a chat transcript) gets one parser, one
     * Environment and one stylesheet for the whole session instead of paying
     * for them per frame (rank 39). Null $theme means {@see Theme::ansi()};
     * null $width means no wrapping. $tableColumnWrap is
     * {@see withTableColumnWrap()}; deriving it from a shared renderer instead
     * would build a new renderer on every frame.
     *
     * Entries are keyed by the theme object's identity, so two equal themes
     * that are distinct objects get distinct renderers. Only the most recent
     * {@see CACHE_LIMIT} pairs are kept; an evicted renderer stays valid for
     * whoever still holds it.
     */
    public static function cached(?Theme $theme = null, ?int $width = null, bool $tableColumnWrap = false): self
    {
        $theme ??= Theme::ansi();
        $key = spl_object_id($theme) . ':' . ($width ?? 'off') . ($tableColumnWrap ? ':wrap' : '');
        if (isset(self::$cache[$key])) {
            // Refresh recency: move the entry to the end of the array.
            $renderer = self::$cache[$key];
            unset(self::$cache[$key]);
            self::$cache[$key] = $renderer;

            return $renderer;
        }
        $renderer = new self($theme, $width, tableColumnWrap: $tableColumnWrap);
        self::$cache[$key] = $renderer;
        if (count(self::$cache) > self::CACHE_LIMIT) {
            array_shift(self::$cache);
        }

        return $renderer;
    }

    /**
     * Render Markdown and write the ANSI output straight to a stream
     * (default {@see STDOUT}). Mirrors charmbracelet/glamour's package-level
     * `Write` function.
     *
     * Returns the number of bytes written — equal to the rendered length on
     * success. Fails loud: a non-resource or read-only stream throws before
     * any rendering work happens, and a failed or short write throws once
     * the write is attempted.
     *
     * The bytes that land are exactly {@see render()}'s — the
     * trailing-newline law holds at this door too: never a final "\n",
     * with the same space caveat as {@see render()}'s law binding here.
     *
     * @param resource|mixed $output Writable stream resource; default STDOUT.
     * @return int Bytes written.
     */
    public function write(string $markdown, mixed $output = STDOUT): int
    {
        if (!is_resource($output)) {
            throw new \InvalidArgumentException(Lang::t('renderer.stream_invalid'));
        }
        $mode = (string) (stream_get_meta_data($output)['mode'] ?? '');
        if (!preg_match(StreamSink::WRITABLE_MODE_PATTERN, $mode)) {
            throw new \InvalidArgumentException(Lang::t('renderer.stream_not_writable', ['mode' => $mode]));
        }
        $rendered = $this->render($markdown);
        $written  = @fwrite($output, $rendered);
        if ($written === false || $written < strlen($rendered)) {
            throw new \RuntimeException(Lang::t('renderer.write_failed', ['bytes' => strlen($rendered)]));
        }
        return $written;
    }

    /**
     * Incremental render channel: consumes Markdown input as a
     * stream of string chunks and yields styled ANSI chunks as complete
     * top-level block sections finish — the sugar-ecosystem port of
     * glamour's render-then-print block-by-block intent, so a caller can
     * forward bytes while the tail of the document is still arriving.
     *
     * Lawful invariant, pinned by tests: chunk boundaries never influence
     * output. For every split of the same input bytes into string chunks,
     *   implode('', iterator_to_array($r->stream($chunks))) === $r->render($bytes)
     * holds byte-for-byte.
     *
     * The trailing-newline law of {@see render()} rides the whole
     * concatenation in every regime — the deferred single-chunk path
     * delivers the theme's own tail bytes verbatim, the incremental
     * path drops the final newline run exactly as render() does — so
     * the concatenation never ends in "\n"; that law's space caveat
     * binds the joined bytes just as it binds render()'s output.
     *
     * Input is buffered only until the next PROVABLE top-level boundary:
     * a column-0 ATX heading outside fenced and raw-HTML blocks, either
     * preceded by a blank line and not directly following a blockquote,
     * indented-code, or table row (defensive refusals — such a
     * heading can never be absorbed across the cut, but the hold keeps the
     * contract airtight against parser subtleties), or straight after a
     * closing code fence. The parser confirms every such boundary before a
     * section is rendered on its own ({@see SectionStream}).
     *
     * Link reference definitions apply to the whole document, so they are
     * carried across sections: a section is rendered against every
     * definition before it, and a section with a bracket the parser could
     * not resolve is held back until a later definition resolves it or the
     * document ends. Documents without a boundary, and
     * renderers whose document-scope post-processing is global by nature
     * (block prefix/suffix, indent, margin, preservedNewLines), emit a
     * single final chunk — still byte-identical to {@see render()}.
     *
     * Pure channel: no timers, no I/O handles, no ReactPHP. Each
     * yielded chunk is a plain string of composed SGR bytes; consuming the
     * generator lazily also makes the input iterable pull-on-demand, so a
     * caller feeding an unbounded source never has to materialise the
     * input. What is materialised is the open section itself: the scanner
     * caps one at {@see SectionScanner::MAX_SECTION_BYTES} (1 MiB), so
     * bytes up to a provable boundary stream through, while a single
     * boundary-less blob is re-joined section by section until its section
     * finalises (SM-S03).
     *
     * @param iterable<string> $chunks
     * @return \Generator<int, string>
     */
    public function stream(iterable $chunks): \Generator
    {
        if ($this->defersStreaming()) {
            $whole = '';
            foreach ($chunks as $chunk) {
                $whole .= self::requireChunk($chunk);
            }
            yield $this->render($whole);
            return;
        }

        $pending = '';
        foreach ($this->sectionBodies($chunks) as $body) {
            $head = rtrim($body, "\n");
            if ($head === '') {
                // A body with nothing but newlines joins the run held back.
                $pending .= $body;
                continue;
            }
            if ($pending !== '') {
                yield $pending;
            }
            yield $head;
            $pending = substr($body, strlen($head));
        }
        // The last held newline run is deliberately dropped: render() rtrims
        // trailing "\n" once at document end, and this reproduces that
        // exactly — every interior run is re-emitted with the next section's
        // head, so the concatenation equals render() byte for byte.
    }

    /**
     * True when this renderer's document-scope post-processing (block
     * prefix/suffix, indent, margin, preservedNewLines) is global by nature,
     * forcing the streaming family ({@see stream()}, {@see Writer}) to
     * buffer the whole document into its final chunk. Single source of the
     * law so both channels can never diverge on the predicate.
     */
    public function defersStreaming(): bool
    {
        return $this->theme->documentBlockPrefix !== ''
            || $this->theme->documentBlockSuffix !== ''
            || $this->theme->documentIndent > 0
            || $this->theme->documentMargin > 0
            || $this->preservedNewLines;
    }

    /**
     * Write-side counterpart of {@see stream()}: an object channel that
     * accepts Markdown chunks through {@see Writer::feed()} and pushes every
     * newly proven section into the sink immediately (write-through flush
     * law). Shares the section stream and deferral predicate with
     * this channel, so feed()/close() output equals stream() output for the
     * same bytes.
     */
    public function writer(StreamSink $sink): Writer
    {
        return new Writer($this, $sink);
    }

    /**
     * The rendered bodies of the input's sections, in order, through one
     * {@see SectionStream}. Its state depends only on the assembled bytes,
     * never on where a chunk ended — which is what makes chunk-split
     * invariance a structural property rather than a hopeful one.
     *
     * @param iterable<string> $chunks
     * @return \Generator<string> raw section bodies, without render()'s document-scope post-processing
     */
    private function sectionBodies(iterable $chunks): \Generator
    {
        $sections = new SectionStream($this);
        foreach ($chunks as $chunk) {
            foreach ($sections->push(self::requireChunk($chunk)) as $body) {
                yield $body;
            }
        }
        foreach ($sections->finish() as $body) {
            yield $body;
        }
    }

    /**
     * Render one section to its raw ANSI body WITHOUT the document-scope
     * post-processing of {@see render()}: no rtrim, block prefix/suffix,
     * indent, or margin — those wrap the assembled stream exactly once (and
     * when they are configured at all, stream() falls back to buffering).
     *
     * The section is rendered on its own: a reference-style link whose
     * definition lives in another section stays literal text. The stream
     * family carries definitions across sections through
     * {@see SectionStream}, which renders with {@see parseSection()} and
     * {@see renderParsedSection()}.
     */
    public function renderSection(string $section): string
    {
        return $this->renderParsedSection($this->parseSection($section));
    }

    /**
     * Parse one section, prepared exactly as {@see render()} prepares a whole
     * document (sanitizing), with $seed's link reference definitions
     * known before the section's own. Every step of that preparation is
     * byte-local and never crosses a newline, so per-section preparation
     * keeps `stream() === render()`.
     *
     * @internal the stream family's primitive ({@see SectionStream}); the
     *           document is league/commonmark's and may change with it.
     */
    public function parseSection(string $section, ?ReferenceMapInterface $seed = null): Document
    {
        // Unconditional encoding repair — the same law as render(): CommonMark
        // throws on invalid UTF-8 whatever sanitize says, and stream() must
        // stay byte-identical to render() for the same bytes.
        $section = self::scrubForParse($section);
        // The same refusal as render(): stream() is lawfully byte-identical
        // to render() on accepted input, and a flood the whole-document door
        // refuses is present verbatim inside whichever section carries it,
        // so refusing here keeps the crash out of the streaming channel
        // without ever refusing a document render() would have rendered.
        self::refuseDelimiterFlood($section);
        // Post-parse expansion (renderText) is byte-local to a text run, so
        // the stream channel and the whole-document channel see the same
        // nodes and stay byte-identical.

        $this->bundle->seedReferences = $seed === null ? null : self::narrowSeed($section, $seed);
        try {
            return $this->parseBatched($section);
        } finally {
            $this->bundle->seedReferences = null;
        }
    }

    /**
     * Narrow a seed map to the entries this section's text could resolve.
     *
     * Every reference lookup the parser performs is keyed by a bracket span
     * from the section's own raw text, normalized exactly the way
     * {@see ReferenceMap::get()} normalizes its argument — so copying only
     * spans the map answers gives byte-identical parses while the seeding
     * loop drops from O(defs) to O(spans) per section (SM-S07: the 6.7 s
     * residual of a streamed 1,600-definition document was this loop, once
     * per section, dominating every parse).
     *
     * @return list<ReferenceInterface>
     */
    private static function narrowSeed(string $section, ReferenceMapInterface $seed): array
    {
        $spans = self::bracketSpans($section);
        if ($spans === null) {
            // Deliberately unfiltered (pathological bracket density, or a
            // scanner failure): full seeding keeps bytes, costs the old O(D).
            return \iterator_to_array($seed, false);
        }
        $found = [];
        foreach ($spans as $span) {
            $reference = $seed->get($span);
            if ($reference !== null) {
                $found[$reference->getLabel()] = $reference;
            }
        }
        return \array_values($found);
    }

    /**
     * Every bracket span in the section's raw text, as candidate labels.
     *
     * One regex pass over the bytes (innermost spans only — a label can
     * never hold an unescaped bracket, so `[[a]: /u` yields the label `a`,
     * never the outer `[a`). Code spans and autolinks also yield spans,
     * which only ever over-matches: a label the parser will not look up is
     * copied harmlessly.
     *
     * @return list<string>|null null when the text emits more candidate
     *                           spans than the guard allows or the scan
     *                           fails — callers must seed the full map
     */
    private static function bracketSpans(string $section): ?array
    {
        $spans = [];
        $offset = 0;
        while (\preg_match('/\[((?:[^\\\\\[\]]|\\\\.)*)\]/s', $section, $match, \PREG_OFFSET_CAPTURE, $offset)) {
            $span = $match[1][0];
            if ($span !== '' && \trim($span) !== '' && \mb_strlen($span) <= 999 && !isset($spans[$span])) {
                $spans[$span] = $span;
                if (\count($spans) > 4096) {
                    return null;
                }
            }
            $offset = $match[0][1] + \strlen($match[0][0]);
        }
        return \array_values($spans);
    }

    /**
     * Render a document {@see parseSection()} built, as {@see renderSection()}
     * does.
     *
     * A throwaway copy renders each section so every section starts from a
     * fresh Document block context and the instance's own block state
     * (which {@see render()} resets per call) is never touched by the
     * stream channel.
     *
     * @internal the stream family's primitive ({@see SectionStream}).
     */
    public function renderParsedSection(Document $document): string
    {
        $sub = $this->mutate();
        $sub->blockStack = new BlockStack();
        $sub->styleSheet = $this->styleSheetOverride ?? StyleSheet::base();
        $sub->blockStack->push(new BlockContext(
            BlockKind::Document,
            depth: 0,
            accumulatedIndent: 0,
            cascadedStyle: $sub->theme->paragraph ?? Style::new(),
        ));

        return $sub->renderChildren($document);
    }

    private static function requireChunk(mixed $chunk): string
    {
        if (!is_string($chunk)) {
            throw new \InvalidArgumentException(Lang::t('renderer.chunk_invalid'));
        }
        return $chunk;
    }

    /**
     * Build a Renderer whose theme is selected by the `GLAMOUR_STYLE`
     * environment variable. Unset or unrecognised falls back to
     * `$default` — and to {@see Theme::ansi()} when no default was
     * supplied (SM-S33: the caller's fallback was previously forced to
     * be ansi, which could not be expressed through this door).
     * Mirrors charmbracelet/glamour.RenderWithEnvironmentConfig.
     *
     * The full answer range — and the law that the environment is read
     * at call time, per call — is {@see Theme::fromEnvironment()}'s to
     * state; re-use that door rather than re-implementing the ladder
     * beside this factory.
     */
    public static function fromEnvironment(?Theme $default = null): self
    {
        return new self(Theme::fromEnvironment($default));
    }

    public function withTheme(Theme $theme): self
    {
        return $this->mutate(theme: $theme);
    }

    /**
     * Wrap paragraph + blockquote + list-item bodies at `$cols` cells.
     * Headings, code blocks and tables are never wrapped (they carry
     * their own width semantics; heading passthrough matches glamour).
     * Pass null to disable wrapping; 0 or a negative count throws.
     *
     * Mirrors charmbracelet/glamour.WithWordWrap.
     */
    public function withWordWrap(?int $cols): self
    {
        return $this->mutate(wrapWidth: $cols, wrapWidthSet: true);
    }

    /**
     * Emit OSC 8 hyperlink escapes for `[text](url)` links so terminals
     * that support it render the text as a real clickable link. When
     * disabled (or the terminal doesn't support OSC 8), links degrade
     * to styled text plus a trailing ` (url)` suffix. Default: enabled.
     */
    public function withHyperlinks(bool $on = true): self
    {
        return $this->mutate(emitHyperlinks: $on);
    }

    /**
     * Base URL prefixed onto relative `[text](path)` link / image targets.
     * URLs that already have a scheme (http://, https://, mailto:, …)
     * pass through unchanged. Mirrors charmbracelet/glamour.WithBaseURL.
     */
    public function withBaseURL(?string $url): self
    {
        $url = $url === null || $url === '' ? null : rtrim($url, '/') . '/';
        return $this->mutate(baseUrl: $url, baseUrlSet: true);
    }

    /**
     * Wrap text inside table cells at the renderer's word-wrap width.
     * Default off (cells render unwrapped, matching glamour's default).
     * Mirrors charmbracelet/glamour.WithTableWrap.
     *
     * NOTE: this wraps EACH CELL at the full `wrapWidth`, so it does
     * not bound the table itself — a three-column table can still render
     * roughly three times pane-wide with its border rows wrapping. For a
     * width-bounded table use {@see withTableColumnWrap()}, which keeps all
     * of the text, or {@see withTableColumnBudget()}, which clips it.
     */
    public function withTableWrap(bool $on = true): self
    {
        return $this->mutate(tableWrap: $on);
    }

    /**
     * Whether links inside table cells render as inline `[text](url)`
     * pairs (default — terse, scannable) or as full hyperlinks. When
     * false, table cells suppress the trailing `(url)` and OSC-8 envelope
     * since they bloat narrow columns — which discards the destination
     * ENTIRELY: probe `| [x](https://e.com) |` with the flag off and every
     * byte of the URL is gone from the output (no visible text, no
     * envelope), not demoted to plain text. Glamour instead collects the
     * destinations below the table as a footnote-style appendix; adopting
     * that here is the owner-gated behaviour alternative (table bytes
     * shift, a theme slot is needed), so the loss stands on the port's own
     * terms — dated note 2026-11 (sugar-markdown-079).
     * Mirrors charmbracelet/glamour.WithInlineTableLinks.
     */
    public function withInlineTableLinks(bool $on = true): self
    {
        return $this->mutate(inlineTableLinks: $on);
    }

    /**
     * Bound a table's TOTAL rendered width by giving every column its share
     * of the renderer's word-wrap width. Natural column contents are
     * scaled down proportionally, floor one cell per column, until padding,
     * border rules and all columns together fit `withWordWrap($cols)`; each
     * cell is then CLIPPED to its column budget. Default off — legacy
     * `withTableWrap` per-cell full-width reflow is untouched.
     *
     * When both are on, the budget wins over the wrap: that wrap folds each
     * cell at the full wrap width, which does nothing for a cell already
     * clipped to its column. To keep the text instead of clipping it, use
     * {@see withTableColumnWrap()}, which wins over both. Clipping keeps one
     * physical line per cell, which is exactly
     * the shape a horizontal-scroll follow-up wants — a genuinely wide
     * table keeps bounded geometry in sugar-markdown and regains the clipped
     * bytes by scrolling in the consumer, not by reflow. A budget-clipped
     * table never needs a block-clip on such a follow-up; the clip
     * remains only for blocks (fences) this API cannot shrink.
     */
    public function withTableColumnBudget(bool $on = true): self
    {
        return $this->mutate(tableColumnBudget: $on);
    }

    /**
     * Fit a table into the word-wrap width without losing text: share the
     * width out over the columns, wrap each cell inside its own column, and
     * let the row grow taller. Default off. Wins over {@see withTableWrap()}
     * and {@see withTableColumnBudget()}; without a wrap width it does
     * nothing. No single upstream mirror: glamour's WithTableWrap wraps
     * through lipgloss' table resizer, which sizes columns its own way.
     *
     * Every column that fits in an equal share keeps its natural width, and
     * the columns that do not split what is left evenly. A column that had to
     * be cut is always drawn at its full share. Together these keep a table
     * still while it streams in: once a column has reached its share, more
     * text in it adds lines below and moves nothing beside or above it.
     *
     * The borders and one cell per column (two where a column holds wide
     * characters) are a floor. A table with so many columns that the floor
     * alone is wider than the pane still renders wider than the pane.
     */
    public function withTableColumnWrap(bool $on = true): self
    {
        return $this->mutate(tableColumnWrap: $on);
    }

    /**
     * Clip fenced-code lines to the renderer's word-wrap width (the fence
     * half of the bounded-geometry pair). {@see withTableColumnBudget()}
     * bounds the one block kind
     * whose geometry it can shrink by redistributing columns; a fence has no
     * columns to shrink, so its long lines simply overflow the pane today.
     * This is the block-clip the table budget leaves for fences: with the option
     * on (default OFF — every existing byte snapshot holds), each rendered
     * fence line is {@see Width::truncateAnsi()}-clipped at the current
     * block stack's available width, on both the plain code-block and the
     * syntax-highlighted paths. Content clipped here is the consumer's
     * scroll/pager territory, exactly the bounded-geometry-now /
     * full-content-later trade the column budget makes for tables. Indented code blocks are
     * NOT touched — the entry scopes the FENCED half only.
     */
    public function withFenceColumnBudget(bool $on = true): self
    {
        return $this->mutate(fenceColumnBudget: $on);
    }

    /**
     * Prefix every line of a SYNTAX-HIGHLIGHTED fence with its 1-based
     * number in a padded gutter (default OFF — every existing byte
     * snapshot holds). Mirrors glamour's code-block `line_number`
     * decoration; the gutter number rides the theme's muted `comment`
     * slot and joins the code with {@see SyntaxHighlighter::GUTTER_SEPARATOR}
     * — a measurable 1-cell box rule plus a space, never a bare tab
     * (2026-11, SM-S34: candy-code's DiffGutter documents why a tab
     * cannot survive a width-measured frame). The gutter interacts with
     * {@see withFenceColumnBudget()}: numbers consume the budget — with
     * both on, a clip can start eating the gutter itself once the number
     * column exceeds the available width, so pair the flag with a wrap
     * width that leaves room for it.
     */
    public function withLineNumbers(bool $on = true): self
    {
        return $this->mutate(lineNumbers: $on);
    }

    /**
     * Use a caller-supplied block cascade instead of {@see StyleSheet::base()}
     * (M7). The sheet styles whole block kinds per nesting depth; the renderer
     * seeds it fresh at each channel entry, so the default (null) keeps every
     * existing byte. Pass null to clear a previously set override back to the
     * base cascade (sugar-markdown-033: the parameter used to be non-nullable,
     * so once an override was set the only way back was a fresh renderer —
     * null is the same disable door {@see withWordWrap()} uses).
     * Mirrors charmbracelet/glamour's cascade option (element style maps).
     */
    public function withStyleSheet(?StyleSheet $sheet): self
    {
        return $this->mutate(styleSheetOverride: $sheet, styleSheetOverrideSet: true);
    }

    /**
     * Fold the sections under the top-level headings named by $headingIds.
     * A folded heading renders its own line, then a fold marker, and the
     * blocks after it are hidden up to the next heading of any level. The
     * hidden blocks are the body only: a heading nested under a folded one
     * is a heading of its own and shows, so the fold never has to know about
     * sections the stream family renders separately.
     *
     * IDs are the values {@see headingId()} returns for the heading's rendered
     * text, the text a reader sees (with emoji expansion on, `:rocket: Launch`
     * is "launch", not "rocket-launch"). A caller deriving IDs from source
     * markdown must expand the same way first. An ID that matches no heading is ignored. Pass an empty list to unfold
     * everything; the returned renderer carries the list given, without repeats. Every entry must be a string: a
     * non-string element throws \InvalidArgumentException naming the element's index and type.
     *
     * @param list<string> $headingIds
     */
    public function withFolds(array $headingIds): self
    {
        return $this->mutate(folds: $headingIds);
    }

    /**
     * The fold ID for a heading whose visible text is $text: lowercase, each
     * run of characters that are neither letters nor digits becomes a single
     * hyphen, and the hyphens at both ends are trimmed. Two headings with the
     * same text share an ID, so folding that ID folds both.
     */
    public static function headingId(string $text): string
    {
        $slug = preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower($text)) ?? '';

        return trim($slug, '-');
    }

    /**
     * Preserve consecutive blank lines in source markdown. By default
     * CommonMark collapses runs of blank lines; with this on, every run of
     * blank lines between two blocks survives into {@see render()}'s output
     * at the position it held in the source (runs between the items of a
     * list excepted: lists render tight — a dated port decision, see
     * {@see renderList()}). Mirrors
     * charmbracelet/glamour.WithPreservedNewLines. The stream family buffers while it is on
     * ({@see defersStreaming()}).
     */
    public function withPreservedNewLines(bool $on = true): self
    {
        return $this->mutate(preservedNewLines: $on);
    }

    /**
     * Pick a stock theme by name. Mirrors charmbracelet/glamour.WithStandardStyle.
     * Accepts every name {@see Theme::byName()}
     * recognises (the roster is {@see Theme::names()}, alias spellings
     * included); unknown names throw `InvalidArgumentException`
     * listing the valid ones.
     */
    public function withStandardStyle(string $name): self
    {
        return $this->mutate(theme: Theme::requireName($name));
    }

    /**
     * Expand `:smile:`-style emoji shortcodes in rendered text, AFTER
     * parsing: code spans, fenced code and link destinations keep the
     * source bytes (M1). Default off; on, every `:shortcode:` token in
     * text rewrites through the built-in map. Unknown shortcodes pass
     * through verbatim. Stream and render channels stay byte-identical
     * because the substitution is byte-local to a text run.
     *
     * Mirrors charmbracelet/glamour.WithEmoji.
     */
    public function withEmoji(bool $on = true): self
    {
        return $this->mutate(expandEmoji: $on);
    }

    /**
     * The LOUD flag for the control-byte sweep: raw source controls pass
     * through untouched, so every text byte of the document re-opens the
     * ESC / CSI / OSC path to the terminal — a code span may inject an
     * OSC-8 hyperlink or a window-title bait verbatim (FUZZ-03: hostile
     * corpora probe exactly this). Only for trusted input where controls
     * are the payload (e.g. re-emitting captured ANSI art).
     *
     * This is the canonical door for the sanitize flag:
     * {@see withSanitize()} is its documented alias and delegates here,
     * so the pair can never disagree. Chaining the two spellings is
     * last-call-wins — the final call answers the flag, with no merge of
     * the two intents and no silent reversal of an earlier call.
     *
     * Raw HTML nodes and link/image URLs stay control-stripped regardless
     * of this flag — those channels emit source bytes verbatim, so the
     * door is never re-opened on the always-hardened edges.
     */
    public function withRawControlChars(bool $on = true): self
    {
        return $this->mutate(sanitize: !$on);
    }

    /**
     * Strip C0 / ESC control bytes from source-derived text before
     * emitting it — the safe default. Documented alias of
     * {@see withRawControlChars()} read the other way: the body
     * delegates, so `withSanitize($on)` is exactly
     * `withRawControlChars(!$on)` and the two spellings can never drift
     * apart. Pass `false` and you are asking for raw ESC/CSI/OSC
     * re-entry, so prefer the loud name at the call site when you
     * genuinely mean it.
     */
    public function withSanitize(bool $on = true): self
    {
        return $this->withRawControlChars(!$on);
    }

    // Short-form alias.
    public function rawControlChars(bool $on = true): self
    {
        return $this->withRawControlChars($on);
    }

    // Short-form alias.
    public function sanitize(bool $on = true): self
    {
        return $this->withSanitize($on);
    }

    // Short-form aliases.
    public function theme(Theme $theme): self
    {
        return $this->withTheme($theme);
    }
    public function wordWrap(?int $cols): self
    {
        return $this->withWordWrap($cols);
    }
    public function hyperlinks(bool $on = true): self
    {
        return $this->withHyperlinks($on);
    }
    public function baseURL(?string $url): self
    {
        return $this->withBaseURL($url);
    }
    public function tableWrap(bool $on = true): self
    {
        return $this->withTableWrap($on);
    }
    public function inlineTableLinks(bool $on = true): self
    {
        return $this->withInlineTableLinks($on);
    }
    public function tableColumnBudget(bool $on = true): self
    {
        return $this->withTableColumnBudget($on);
    }

    public function tableColumnWrap(bool $on = true): self
    {
        return $this->withTableColumnWrap($on);
    }

    public function fenceColumnBudget(bool $on = true): self
    {
        return $this->withFenceColumnBudget($on);
    }
    public function lineNumbers(bool $on = true): self
    {
        return $this->withLineNumbers($on);
    }
    public function preservedNewLines(bool $on = true): self
    {
        return $this->withPreservedNewLines($on);
    }
    public function emoji(bool $on = true): self
    {
        return $this->withEmoji($on);
    }
    public function standardStyle(string $name): self
    {
        return $this->withStandardStyle($name);
    }
    public function styleSheet(?StyleSheet $sheet): self
    {
        return $this->withStyleSheet($sheet);
    }
    public function folds(array $headingIds): self
    {
        return $this->withFolds($headingIds);
    }

    /**
     * @internal mutate-with-overrides for chainable builders.
     *
     * S-X06 dated exemption (2026-12-17): this carrier hand-builds
     * `new self(...)` with its fourteen positional inputs rather than
     * adopting {@see \SugarCraft\Core\Concerns\Mutable}. Trait adoption is
     * not clean here, and the ruling's own carve-out names the reason — a
     * class-local mutate() is the sanctioned form where an input is a
     * lazily-filled memo: the parser bundle ($bundle) is shared across the
     * whole `with*()` family and re-seated by hand after construction, and
     * the render-mutable state ($blockStack, $styleSheet, $sourceLines,
     * $textCase, $inTableCell, $textIsPlain, $cascadeMemo, $cascadeMemoSheet)
     * is not constructor input, so the trait's get_object_vars() splat would
     * pass every one of those as
     * a named argument and fatal on the unknown parameter. Every with*() on
     * this class already routes through this one mutate(), which is what
     * the S-X06 wither sweep checks.
     */
    private function mutate(
        ?Theme $theme = null,
        ?int $wrapWidth = null,
        bool $wrapWidthSet = false,
        ?bool $emitHyperlinks = null,
        ?string $baseUrl = null,
        bool $baseUrlSet = false,
        ?bool $tableWrap = null,
        ?bool $inlineTableLinks = null,
        ?bool $tableColumnBudget = null,
        ?bool $preservedNewLines = null,
        ?bool $expandEmoji = null,
        ?bool $sanitize = null,
        ?bool $fenceColumnBudget = null,
        ?StyleSheet $styleSheetOverride = null,
        bool $styleSheetOverrideSet = false,
        ?bool $lineNumbers = null,
        ?array $folds = null,
        ?bool $tableColumnWrap = null,
    ): self {
        $derived = new self(
            $theme            ?? $this->theme,
            $wrapWidthSet ? $wrapWidth : $this->wrapWidth,
            $emitHyperlinks   ?? $this->emitHyperlinks,
            $baseUrlSet ? $baseUrl : $this->baseUrl,
            $tableWrap        ?? $this->tableWrap,
            $inlineTableLinks ?? $this->inlineTableLinks,
            $tableColumnBudget ?? $this->tableColumnBudget,
            $preservedNewLines ?? $this->preservedNewLines,
            $expandEmoji      ?? $this->expandEmoji,
            $sanitize         ?? $this->sanitize,
            $fenceColumnBudget ?? $this->fenceColumnBudget,
            $styleSheetOverrideSet ? $styleSheetOverride : $this->styleSheetOverride,
            $lineNumbers      ?? $this->lineNumbers,
            $folds            ?? $this->folds,
            $tableColumnWrap  ?? $this->tableColumnWrap,
        );
        // The parser depends on nothing a builder can change, so the derived
        // renderer reuses this family's parser instead of building its own.
        $derived->bundle = $this->bundle;

        return $derived;
    }

    /**
     * Render a whole Markdown document to composed ANSI bytes.
     *
     * Trailing-newline law: the output never ends the whole document in
     * "\n" — the final newline run is dropped at document end — so a
     * consumer guarding only against a stray final newline may drop its
     * defensive rtrim. The law stops at newlines: trailing spaces the
     * renderer itself emits — a blockquote rectangle's padding, a
     * CommonMark hard-break run — survive to the last byte when such a
     * line ends the document, so a caller wanting no trailing whitespace
     * at all must still rtrim(). The one exception that re-adds a
     * newline is theme decoration landing AFTER the trim ({@see
     * Theme::$documentMargin}, or a {@see Theme::$documentBlockSuffix}
     * of its own): under such a theme the last bytes are the theme's,
     * and a bare rtrim() would shave real content.
     */
    public function render(string $markdown): string
    {
        // Encoding repair runs regardless of sanitize: CommonMark refuses to
        // parse invalid UTF-8 with an UnexpectedEncodingException, and a
        // sanitize-off caller asking for raw-HTML passthrough never asked to
        // trade a crash for it. scrubForParse only touches bytes that cannot
        // form valid UTF-8; the control-stripping sweep (stripControls) is
        // what sanitize gates, and it stays gated.
        $markdown = self::scrubForParse($markdown);
        // Delimiter-flood refusal (sugar-markdown-001): the run the parser
        // actually sees is the scrubbed one — stripLoneC1 can weld two runs
        // across a lone C1 byte — so the scan must sit AFTER the repair and
        // BEFORE the parse. The crash it prevents is a SIGSEGV inside
        // league/commonmark's delimiter stack: uncatchable, so no
        // downstream sanitizer can rescue a parse already begun.
        self::refuseDelimiterFlood($markdown);
        // Expansion runs post-parse in renderText: the parser sees the
        // source bytes as written, so shortcodes inside code spans, fenced
        // blocks and link destinations stay literal (M1).

        // Fresh block state per render: a reused instance must not keep the
        // previous document's root context (one leaked per call otherwise,
        // inflating every depth-keyed StyleSheet lookup).
        $this->blockStack = new BlockStack();
        $this->styleSheet = $this->styleSheetOverride ?? StyleSheet::base();

        $document = $this->parseBatched($markdown);
        $this->blockStack->push(new BlockContext(
            BlockKind::Document,
            depth: 0,
            accumulatedIndent: 0,
            cascadedStyle: $this->theme->paragraph ?? Style::new(),
        ));

        // The parser numbers lines of exactly this string from 1, ending
        // one at \r\n, \r or \n; every preparation step above is
        // byte-local and never crosses a newline.
        $this->sourceLines = $this->preservedNewLines
            ? (preg_split('/\r\n|\r|\n/', $markdown) ?: [])
            : null;
        try {
            $rendered = $this->renderChildren($document);
        } finally {
            $this->sourceLines = null;
        }
        $rendered = rtrim($rendered, "\n");
        // Block prefix / suffix wrap the entire document body (mirrors
        // glamour's StylePrimitive BlockPrefix / BlockSuffix slots).
        if ($this->theme->documentBlockPrefix !== '') {
            $rendered = $this->theme->documentBlockPrefix . $rendered;
        }
        if ($this->theme->documentBlockSuffix !== '') {
            $rendered .= $this->theme->documentBlockSuffix;
        }
        if ($this->theme->documentIndent > 0) {
            $indent = str_repeat(' ', $this->theme->documentIndent);
            $rendered = $indent . str_replace("\n", "\n" . $indent, $rendered);
        }
        if ($this->theme->documentMargin > 0) {
            $margin = str_repeat("\n", $this->theme->documentMargin);
            $rendered = $margin . $rendered . $margin;
        }
        return $rendered;
    }

    /**
     * Replace `:shortcode:` tokens with their Unicode equivalent. Runs
     * after parsing, on text node content only (M1): the parser sees the
     * source exactly as written, so a shortcode inside a code span, a
     * fenced block or a link destination is never rewritten. Mirrors
     * glamour's `WithEmoji` expansion (charmbracelet/glamour consults the
     * kyokomi/emoji GitHub table; ansi/emoji.go expands after code spans):
     * every GitHub code resolves, with {@see self::HOUSE_EMOJI} winning
     * on collisions. Unknown shortcodes pass through verbatim.
     */
    private static function expandEmojiShortcodes(string $markdown): string
    {
        static $map = self::HOUSE_EMOJI + GithubEmoji::MAP;

        return (string) preg_replace_callback(
            self::EMOJI_SHORTCODE_PATTERN,
            static fn (array $m): string => $map[strtolower($m[1])] ?? $m[0],
            $markdown,
        );
    }

    private function renderNode(Node $node): string
    {
        return match (true) {
            $node instanceof Heading       => $this->renderHeading($node),
            $node instanceof Paragraph     => $this->renderParagraph($node),
            $node instanceof FencedCode    => $this->renderFencedCode($node) . "\n\n",
            $node instanceof IndentedCode  => $this->renderIndent($node),
            $node instanceof BlockQuote    => $this->renderBlockQuote($node),
            $node instanceof ListBlock     => $this->renderList($node),
            $node instanceof ListItem      => $this->renderListItem($node),
            $node instanceof MdTable       => $this->renderTable($node),
            $node instanceof MdDescriptionList => $this->renderDescriptionList($node),
            $node instanceof DescriptionTerm => $this->renderDescriptionTerm($node),
            $node instanceof Description    => $this->renderDescription($node),
            $node instanceof ThematicBreak => $this->theme->rule->render(
                str_repeat($this->theme->horizontalRuleGlyph, $this->ruleLength())
            ) . "\n\n",
            $node instanceof Strong        => Render\LinePainter::paint($this->theme->bold, $this->renderChildren($node)),
            $node instanceof Emphasis      => Render\LinePainter::paint($this->theme->italic, $this->renderChildren($node)),
            $node instanceof Strikethrough => $this->renderStrike($node),
            $node instanceof Code          => $this->renderCode($node),
            $node instanceof Link          => $this->renderLink($node),
            $node instanceof Image         => $this->renderImage($node),
            $node instanceof HtmlBlock     => $this->renderHtmlBlock($node),
            $node instanceof HtmlInline    => $this->renderHtmlSpan($node),
            $node instanceof TaskListItemMarker
                                          => $this->renderTaskMarker($node),
            $node instanceof Text          => $this->renderText($node->getLiteral()),
            $node instanceof Newline       => "\n",
            default                        => $this->renderChildren($node),
        };
    }

    /**
     * The style a block of this kind at this depth renders under: the
     * sheet's style for (kind, depth) cascaded onto the parent's.
     *
     * Memoized per (blockKind, depth) and revalidated against the parent.
     * `Style` is fully immutable, so object identity answers for value
     * equality, and siblings share one parent instance: every top-level
     * paragraph hangs off the same `Theme::$paragraph` object, and every
     * item of one list off the same context style. Without this, a 2 MB
     * mixed document merged a fresh Style per block — 72,674 of them, each
     * a ~40-argument constructor plus the closure `Style::inherit()` builds
     * for the same answer over and over (sugar-markdown-007).
     *
     * Two things make the cache safe rather than merely convenient. Each
     * entry holds its parent style by strong reference, so the identity it
     * compares against cannot be recycled out from under it; and the whole
     * memo is re-seated whenever the sheet changes, because a different
     * sheet can answer a different style for the same pair.
     *
     * One entry per (kind, depth), holding the most recent parent seen
     * there: blocks render in document order, so a run of siblings under one
     * parent is consecutive and costs a single merge, while a parent change
     * replaces the entry. The limits worth stating to a caller are that an
     * alternating parent sequence at one pair thrashes it (never worse than
     * not memoizing), that it lives on the renderer instance so a `with*()`
     * clone starts cold, and that entries are only stored while depth is
     * inside the nesting ceiling the block renderers enforce — which bounds
     * the memo at one entry per (kind, depth), 8 block kinds × 33 depths,
     * however long the document.
     */
    private function cascadeFor(BlockKind $kind, int $depth, Style $parentStyle): Style
    {
        $sheet = $this->styleSheet ?? StyleSheet::base();
        if ($sheet !== $this->cascadeMemoSheet) {
            $this->cascadeMemoSheet = $sheet;
            $this->cascadeMemo = [];
        }

        $key = $kind->name . ':' . $depth;
        $hit = $this->cascadeMemo[$key] ?? null;
        if ($hit !== null && $hit[0] === $parentStyle) {
            return $hit[1];
        }

        $cascaded = StyleCascade::merge($parentStyle, $sheet->for($kind, $depth));
        if ($depth <= self::MAX_NESTED_BLOCK_DEPTH) {
            $this->cascadeMemo[$key] = [$parentStyle, $cascaded];
        }

        return $cascaded;
    }

    /**
     * Thematic break length: the theme's flat `horizontalRuleLength` cells
     * while wrapping is off (the historic byte-for-byte behaviour the
     * goldens pin), capped to the block stack's available width once a wrap
     * width is set, so a 40-cell rule cannot overshoot a narrow document or
     * a deeper nested block (SM-S47).
     */
    private function ruleLength(): int
    {
        $length = max(1, $this->theme->horizontalRuleLength);
        if ($this->wrapWidth === null) {
            return $length;
        }
        return max(1, min($length, $this->blockStack->availableWidth($this->wrapWidth)));
    }

    /**
     * A well-formed UTF-8 sequence of two to four bytes (RFC 3629: no
     * overlongs, no surrogates, nothing past U+10FFFF), spelled byte-wise.
     * {@see stripControls()} skips over these so it can tell a lone 8-bit C1
     * byte from a continuation byte that merely falls in 0x80–0x9F.
     */
    private const UTF8_MULTIBYTE = '[\xC2-\xDF][\x80-\xBF]'
        . '|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
        . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    /**
     * Strip C0 control bytes (except tab / newline), ESC, DEL and the C1
     * controls U+0080–U+009F — both UTF-8-encoded and as lone raw 8-bit
     * bytes — from a source-derived string, then render the invisible bidi
     * and zero-width format characters as `<U+XXXX>` markers. This closes
     * the ANSI-injection vector while preserving legitimate formatting
     * whitespace.
     *
     * The C1 sweep matters because a UTF-8 terminal such as xterm decodes
     * `\xC2\x9B` to U+009B and executes it as CSI — markdown carrying
     * `U+009B 2 J` would clear the screen without a single ESC byte.
     * Only the introducer is removed; the inert tail stays visible.
     *
     * The lone-byte sweep covers the 8-bit spelling: a bare
     * `\x9B` is malformed UTF-8, and a terminal with 8-bit controls enabled
     * runs it as CSI too. A plain `[\x80-\x9F]` class would shred every
     * multi-byte character whose continuation bytes land in that range (→,
     * 👍), so well-formed sequences are matched first and skipped
     * (`(*SKIP)(*FAIL)`), and only a 0x80–0x9F byte left over is removed —
     * the rule sugar-core's `Ansi::strip()` applies for
     * `Sanitize::untrusted()`. It runs BEFORE the C0 sweep on purpose:
     * removing an ASCII byte first could splice `\xC2 \x00 \x9B` into a
     * fresh, well-formed `\xC2\x9B` that the skip would then protect. The
     * other order cannot create one — after the lone-byte sweep every
     * surviving 0x80–0x9F byte continues a lead that sits right before it,
     * and the C0 sweep removes only ASCII bytes and whole `\xC2` pairs.
     *
     * The marker step is sugar-core's
     * `Sanitize::markInvisibleFormatting()`: a U+202E RIGHT-TO-LEFT OVERRIDE
     * in a code block would otherwise paint the rest of the line reversed
     * ("Trojan Source"), and a zero-width space would make two different
     * identifiers look the same. Joiners that are doing their job (the ZWJ
     * inside 👩 + U+200D + 💻) survive.
     *
     * Byte-oriented, NO /u flag: a /u pattern fails (returns null) on any
     * malformed UTF-8 in the document, which would turn the whole strip off.
     * `\xC2` is only ever a lead byte, so the pair match cannot split a valid
     * character — U+00A0 and up, and multi-byte characters whose continuation
     * bytes fall in 0x80–0x9F (→, 😀), pass untouched.
     *
     * House behaviour, not upstream parity (2026-11, sugar-markdown-083):
     * glamour lets text bytes through unswept; the ESC/C0-free render
     * guarantee this port gives its consumers is our own hardening.
     */
    private static function stripControls(string $s): string
    {
        // A byte pattern cannot hit PCRE's UTF-8 failure path, but
        // preg_replace is still typed ?string — fail closed to '' rather
        // than return null.
        $s = self::stripLoneC1($s);
        // Remove C0 controls except \t (0x09) and \n (0x0a); also strip ESC
        // (0x1b), DEL (0x7f) and UTF-8 C1 (\xC2\x80-\xC2\x9F).
        $s = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]|\xC2[\x80-\x9F]/', '', $s) ?? '';

        return Sanitize::markInvisibleFormatting($s);
    }

    /**
     * Remove every 0x80–0x9F byte that is not part of a well-formed UTF-8
     * sequence — a lone 8-bit C1 control such as a bare `\x9B` (CSI) —
     * leaving every valid character, including those whose continuation
     * bytes fall in that range, byte-identical.
     */
    private static function stripLoneC1(string $s): string
    {
        return preg_replace('/(?:' . self::UTF8_MULTIBYTE . ')(*SKIP)(*FAIL)|[\x80-\x9F]/', '', $s) ?? '';
    }

    /**
     * Refuse a document carrying one emphasis-delimiter run longer than
     * {@see self::MAX_DELIMITER_RUN} before the parser ever sees it: a long
     * enough matched run of `*`/`_` kills the whole PHP process with an
     * uncatchable SIGSEGV (rc=139) inside league/commonmark 2.10.12's
     * delimiter/emphasis stack (sugar-markdown-001), so a thrown exception
     * is the only honest refusal left. The scan is scoped to the two
     * delimiters of the recorded crash class — a `~` flood is unproven to
     * crash, and refusing one would make this backstop reject input the
     * candy-mdview host gate already renders. The negative lookbehinds pin
     * every attempt to a run start, which keeps the scan linear even on a
     * document that is one huge near-miss run (without them the engine
     * would rescan each run from every offset inside it).
     *
     * @throws \InvalidArgumentException when a `*` or `_` run exceeds the ceiling
     */
    private static function refuseDelimiterFlood(string $markdown): void
    {
        $exceed = self::MAX_DELIMITER_RUN + 1;
        $run    = '/(?<!\*)\*{' . $exceed . '}|(?<!_)_{' . $exceed . '}/';
        if (preg_match($run, $markdown) === 1) {
            throw new \InvalidArgumentException(
                'Markdown carries an emphasis-delimiter run longer than ' . self::MAX_DELIMITER_RUN
                . ' characters; league/commonmark segfaults on such floods, so the renderer refuses'
                . ' the document before parsing it'
            );
        }
    }

    /**
     * Make raw source safe to hand the CommonMark parser:
     * lone 8-bit C1 bytes are removed ({@see stripLoneC1()}), then any other
     * malformed UTF-8 is repaired to U+FFFD. Applied whether or not
     * sanitising is on — it repairs only bytes that cannot survive a
     * UTF-8 validator, so it is encoding hygiene, not content filtering.
     *
     * Why before the parse and not only in {@see stripControls()}: CommonMark
     * refuses input that is not valid UTF-8 with an
     * `UnexpectedEncodingException`, so markdown carrying one raw `\x9B`
     * never reached the per-node sweep — it threw out of
     * {@see render()} instead. Removing the C1 byte (rather than repairing it
     * to U+FFFD) matches sugar-core's `Sanitize::untrusted()`, so the same
     * text reads the same through both. Every step is byte-local and never
     * crosses a newline, so {@see renderSection()} applying it per section
     * keeps `stream() === render()`.
     */
    private static function scrubForParse(string $s): string
    {
        $s = self::stripLoneC1($s);
        if (mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        $prev = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        } finally {
            // The substitute-character mutation is process-global: an
            // exception from the conversion must not leave the host
            // application answering U+FFFD where it asked for something else.
            mb_substitute_character($prev);
        }

        return $s;
    }

    private function renderText(string $literal): string
    {
        $literal = $this->visibleLiteral($literal);
        if ($this->textCase !== null) {
            $literal = self::applyCase($literal, $this->textCase);
        }
        return $this->textIsPlain ? $literal : $this->theme->text->render($literal);
    }

    private function renderCode(Code $node): string
    {
        $literal = $node->getLiteral();
        if ($this->sanitize) {
            $literal = self::stripControls($literal);
        }
        return $this->theme->code->render($literal);
    }

    private function renderIndent(IndentedCode $node): string
    {
        $literal = rtrim($node->getLiteral(), "\n");
        if ($this->sanitize) {
            $literal = self::stripControls($literal);
        }
        return Render\LinePainter::block($this->theme->codeBlock, $literal, $this->slabWidth()) . "\n\n";
    }

    private function isPlainStyle(Style $s): bool
    {
        return $s->render('x') === 'x';
    }

    private function renderStrike(Strikethrough $node): string
    {
        $body = $this->renderChildren($node);
        $style = $this->theme->strike ?? Style::new()->strikethrough();
        return Render\LinePainter::paint($style, $body);
    }

    private function renderImage(Image $node): string
    {
        $alt = $this->renderChildren($node);
        $url = $this->resolveUrl($node->getUrl());
        $imageStyle = $this->theme->image ?? Style::new()->italic();
        if ($alt === '') {
            $rendered = $imageStyle->render('[image]');
        } else {
            // imageText paints the visible alt-text when set; otherwise
            // fall through to image. Mirrors charmbracelet/glamour.ImageText slot.
            $textStyle = $this->theme->imageText ?? $imageStyle;
            $rendered = Render\LinePainter::paint($textStyle, $alt);
        }
        // An empty destination carries no ' ()' noise (n4); the visible
        // suffix loses the bytes no terminal can render (m3) — the full Cf
        // roster and the C1 pair spelling alike (S09).
        $visible = $url === '' ? '' : ' (' . self::stripInvisibleUrlChars($url) . ')';
        return $rendered . $visible;
    }

    /**
     * Schemes that turn a CLICKABLE OSC-8 target into arbitrary execution
     * the moment a terminal (or the desktop opener behind it) obeys the
     * link. `[x](javascript:alert(1))` inside hostile documentation must
     * never reach an opener as a live target, so the envelope is refused
     * for these schemes: the link text and its `(url)` suffix still
     * render — visible, inert, no silent content loss — only the
     * clickability is denied. Checked on the RESOLVED url (after
     * {@see safeUrl()} strips control bytes, case-insensitively, leading
     * whitespace tolerated), so a `java\x00script:` smuggling attempt
     * cannot reform past the gate. Every other scheme passes through to
     * the terminal's opener unfiltered — see the README's Link safety
     * paragraph and the fleet-wide model in docs/TRUST-BOUNDARY.md.
     *
     * The list is a DENY-list, and that residual is accepted and dated
     * 2026-11 (sugar-markdown-068): a private or application-owned scheme
     * (`event-handler://…`) is not in here, so it still gets a live OSC-8
     * target. That is inert until something opens it — a future desktop
     * or in-app opener would turn each one into a click vector. The
     * closed form is an allow-list behind `withAllowedUrlSchemes()`; it is
     * deliberately not built, because refusing everything but
     * `http(s)`/`mailto` would silently discard links hosts are built on.
     * Stamp: docs/TRUST-BOUNDARY.md §1.
     */
    private const REFUSED_URL_SCHEMES = ['javascript:', 'data:', 'vbscript:'];

    /**
     * Codepoints the terminal cannot show and sugar-core marks invisible
     * (U+00AD soft hyphen, U+180E Mongolian vowel separator, U+200B zero
     * width space, U+2060 word joiner, U+FEFF byte order mark, U+202E
     * right-to-left override), spelt as UTF-8 byte strings. A refused
     * scheme split by one of them (M14) must not survive to an OSC-8
     * target: a client that strips the character before resolving sees
     * `javascript:` where a byte-only probe saw `java<script:`. The same
     * sweep runs over the visible `(url)` suffix (m3) so unrenderable
     * bytes cannot forge text next to a URL.
     *
     * The full Unicode Cf roster (soft hyphen, Arabic letter mark,
     * Mongolian vowel separator, the zero-width marks, all directional
     * overrides and isolates, word joiner and the invisible operators,
     * BOM, interlinear annotation anchors), mirroring sugar-core's
     * `Sanitize::invisibleFormattingMaps()` tiers plus FFF9-FFFB.
     *
     * @var list<string>
     */
    private const INVISIBLE_URL_BYTES = ["\xC2\xAD", "\xD9\x9C", "\xE1\xA0\x8E", "\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xE2\x80\x8E", "\xE2\x80\x8F", "\xE2\x80\xAA", "\xE2\x80\xAB", "\xE2\x80\xAC", "\xE2\x80\xAD", "\xE2\x80\xAE", "\xE2\x81\xA0", "\xE2\x81\xA1", "\xE2\x81\xA2", "\xE2\x81\xA3", "\xE2\x81\xA4", "\xE2\x81\xA6", "\xE2\x81\xA7", "\xE2\x81\xA8", "\xE2\x81\xA9", "\xEF\xBB\xBF", "\xEF\xBF\xB9", "\xEF\xBF\xBA", "\xEF\xBF\xBB"];

    /** True when $url targets a refused executable scheme. */
    private static function refusesUrl(string $url): bool
    {
        if (self::isBenignUrl($url)) {
            // Fast path (SM-S51): a plain-ASCII target that carries none of
            // the bytes the decode battery can act on cannot reform into a
            // different scheme, so one lowercase prefix check settles the
            // same answer the three-probe battery would give — minus about
            // ten allocations per link.
            $lower = strtolower($url);
            foreach (self::REFUSED_URL_SCHEMES as $refused) {
                if (str_starts_with($lower, $refused)) {
                    return true;
                }
            }
            return false;
        }

        foreach (self::schemeProbes($url) as $probe) {
            foreach (self::REFUSED_URL_SCHEMES as $refused) {
                if (str_starts_with($probe, $refused)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the decode battery can do nothing to $url: a benign target
     * carries no percent escape, no entity introducer (`&` / `;`), no
     * space, control byte or DEL (the battery's ltrim/strip legs), and no
     * multi-byte character, so every {@see schemeProbes()} leg collapses to
     * strtolower($url) and the single-check fast path in
     * {@see refusesUrl()} is exact (SM-S51).
     */
    private static function isBenignUrl(string $url): bool
    {
        return strcspn($url, "%&; \x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
            . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F") === strlen($url)
            && !preg_match('/[\x80-\xFF]/', $url);
    }

    /**
     * The lowercase spellings a target can take once a client that strips
     * invisible characters or decodes entities resolves it: the url as
     * emitted, its percent-decoded form with U+FFFD replacements, control
     * bytes and DEL removed, and that form's HTML-entity decoding. CommonMark percent-encodes a raw NUL (and the `&#0;` entity
     * spelling) into %EF%BF%BD, so checking only the emitted text would let
     * `java%EF%BF%BDscript:` reform into a live scheme inside the opener.
     * Over-refusing exotic percent-escaped schemes (e.g. `%6Aavascript:`)
     * is the accepted side of the trade: no real link spells its scheme
     * that way, and a false refusal costs a click, never safety.
     *
     * @return list<string>
     */
    private static function schemeProbes(string $url): array
    {
        $raw = strtolower(self::stripInvisibleUrlChars(ltrim($url, " \t\n\r\0\x0b\x0c")));

        $decoded = rawurldecode($url);
        $decoded = preg_replace('/[\x00-\x1f\x7f]/', '', $decoded) ?? '';
        $decoded = strtolower(str_replace("\xEF\xBF\xBD", '', self::stripInvisibleUrlChars($decoded)));

        // A client that decodes entities before opening sees this spelling;
        // probing it over-refuses exotic entity-games, the accepted side of
        // the trade (fail-closed).
        $entity = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5);
        $entity = strtolower(self::stripInvisibleUrlChars($entity));

        return array_values(array_unique([$raw, $decoded, $entity]));
    }

    /**
     * Remove every character that renders nothing: the {@see
     * INVISIBLE_URL_BYTES} Cf roster, and the C1 controls as their exact
     * UTF-8 pair spelling (`\xC2[\x80-\x9F]`). The C1 pass is pair-only on
     * purpose — a byte-mode strip of \x80-\x9F would corrupt the
     * continuation bytes of legitimate multi-byte text (CJK, emoji).
     * Percent-encoded forms reach the sweep already decoded through
     * {@see schemeProbes()}'s rawurldecode leg.
     */
    private static function stripInvisibleUrlChars(string $url): string
    {
        return preg_replace('/\xC2[\x80-\x9F]/', '', str_replace(self::INVISIBLE_URL_BYTES, '', $url)) ?? $url;
    }

    /**
     * Apply {@see withBaseURL()} to a relative link / image target.
     * Absolute URLs (any scheme, or `//host/...`) pass through unchanged.
     * URLs always have control bytes stripped before return — C0 / DEL /
     * ESC / BEL can break the OSC-8 envelope so they are removed
     * unconditionally (URLs never legitimately contain them).
     */
    private function resolveUrl(string $url): string
    {
        if ($this->baseUrl === null || $url === '') {
            return self::safeUrl($url);
        }
        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:|//)#i', $url) || str_starts_with($url, '#')) {
            // Has scheme, protocol-relative, or fragment-only — leave alone.
            return self::safeUrl($url);
        }
        return self::safeUrl($this->baseUrl . ltrim($url, '/'));
    }

    /**
     * Strip C0 controls, DEL, ESC and BEL from a URL. These bytes cannot
     * appear in a well-formed URI and would break the OSC-8 hyperlink envelope or
     * inject spurious control sequences into the terminal. Applied
     * unconditionally in resolveUrl for defence-in-depth.
     *
     * House hardening, not upstream parity (2026-11, sugar-markdown-083):
     * glamour neither scheme-blacklists nor strips destination controls, so
     * this is our own addition rather than a mirror of glamour behaviour.
     */
    private static function safeUrl(string $url): string
    {
        // Remove C0 controls + DEL + ESC + BEL.
        // A PCRE failure must refuse the URL (empty destination), not
        // crash the frame: fail closed like the defensive siblings above.
        return preg_replace('/[\x00-\x1f\x7f]/', '', $url) ?? '';
    }

    private function renderHtmlBlock(HtmlBlock $node): string
    {
        // Raw HTML is emitted verbatim into the terminal, so it is the most
        // direct terminal-injection vector. Strip C0/ESC UNCONDITIONALLY —
        // per-node granularity, decoupled from withSanitize(false), which
        // only governs the general text pipeline. A caller disabling the
        // sanitizer to preserve intentional controls in trusted text must
        // never thereby re-open a raw-HTML escape channel.
        $literal = self::stripControls(rtrim($node->getLiteral(), "\n"));
        $style = $this->theme->htmlBlock ?? Style::new();
        return $style->render($literal) . "\n\n";
    }

    private function renderHtmlSpan(HtmlInline $node): string
    {
        // See renderHtmlBlock: raw inline HTML is always control-stripped,
        // independent of the withSanitize() toggle.
        $literal = self::stripControls($node->getLiteral());
        $style = $this->theme->htmlSpan ?? Style::new();
        return Render\LinePainter::paint($style, $literal);
    }

    private function renderParagraph(Paragraph $node): string
    {
        // Push Paragraph context onto the stack.
        $parentCtx = $this->blockStack->peek();
        $depth = $this->blockStack->depth();
        $parentStyle = $parentCtx?->cascadedStyle ?? ($this->theme->paragraph ?? Style::new());
        $cascadedStyle = $this->cascadeFor(BlockKind::Paragraph, $depth, $parentStyle);

        // A paragraph prefixes nothing; the stack sums every context's own
        // indent, so copying the parent's here would charge it twice.
        $newCtx = new BlockContext(
            BlockKind::Paragraph,
            depth: $depth + 1,
            accumulatedIndent: 0,
            cascadedStyle: $cascadedStyle,
        );
        $this->blockStack->push($newCtx);

        try {
            $body = $this->renderChildren($node);
            if ($this->wrapWidth !== null) {
                $avail = $this->blockStack->availableWidth($this->wrapWidth);
                $body = Render\TokenWrap::wrap($body, $avail);
            }
            $body = $this->theme->paragraphPrefix . $body . $this->theme->paragraphSuffix;
            return $cascadedStyle->render($body) . "\n\n";
        } finally {
            $this->blockStack->pop();
        }
    }

    private function renderChildren(Node $parent): string
    {
        // Folds apply to the top level only: a heading inside a quote or a
        // list is never a section boundary, so it can never fold.
        $folds = $parent instanceof Document && $this->folds !== []
            ? array_flip($this->folds)
            : null;
        $hiding = false;
        $parts = [];
        foreach ($parent->children() as $child) {
            if ($folds !== null) {
                if ($child instanceof Heading) {
                    $hiding = isset($folds[$this->foldIdOf($child)]);
                } elseif ($hiding) {
                    continue;
                }
            }
            $part = $this->renderNode($child);
            // A folded heading's next block is hidden, so its blank lines
            // are not padded against it.
            if ($this->sourceLines !== null && $child instanceof AbstractBlock && !$hiding) {
                $next = $child->next();
                if ($next instanceof AbstractBlock) {
                    $part = $this->padBlankLines($part, $child, $next);
                }
            }
            if ($hiding && $child instanceof Heading) {
                $part .= Lang::t('fold.marker') . "\n\n";
            }
            $parts[] = $part;
        }
        return implode('', $parts);
    }

    /**
     * The {@see headingId()} of a heading's visible text (code spans and image
     * alt text included). The text is what renders, not the source: with
     * expandEmoji on, `:rocket: Launch` folds as `launch`, the way the reader
     * sees it, so a caller deriving the ID from the visible heading finds it.
     */
    private function foldIdOf(Heading $heading): string
    {
        return self::headingId($this->plainText($heading));
    }

    private function plainText(Node $node): string
    {
        $text = '';
        foreach ($node->children() as $child) {
            if ($child instanceof Text) {
                $text .= $this->visibleLiteral($child->getLiteral());
            } elseif ($child instanceof Code) {
                // renderCode() expands no shortcodes: a code span shows as written.
                $text .= $this->sanitize ? self::stripControls($child->getLiteral()) : $child->getLiteral();
            } elseif ($child instanceof Newline) {
                // A break shows as a line end, which a reader takes as a word gap.
                $text .= ' ';
            } elseif ($child instanceof HtmlInline) {
                // renderHtmlSpan() shows raw inline HTML as written, tags included.
                $text .= self::stripControls($child->getLiteral());
            } else {
                $text .= $this->plainText($child);
            }
        }

        return $text;
    }

    /**
     * A text literal as {@see renderText()} shows it: control bytes swept under
     * sanitize, shortcodes expanded under expandEmoji. The parser already decided
     * what is code, what is a destination and what is text; expansion rewrites
     * only text (M1), and the map's values are trusted house constants.
     */
    private function visibleLiteral(string $literal): string
    {
        if ($this->sanitize) {
            $literal = self::stripControls($literal);
        }
        if ($this->expandEmoji) {
            $literal = self::expandEmojiShortcodes($literal);
        }

        return $literal;
    }

    /**
     * {@see withPreservedNewLines()}: grow the blank lines a rendered block
     * ends with to the longest run of blank lines between it and the next
     * block in the source. CommonMark keeps no blank lines in the tree, but
     * every block carries its source lines, so each run is restored where it
     * stood. Only ever adds: a block already followed by enough blank lines
     * is left alone. (A run inside a list item does not survive: a list
     * renders its items tight — the dated port decision stamped at
     * {@see renderList()}.)
     */
    private function padBlankLines(string $rendered, AbstractBlock $block, AbstractBlock $next): string
    {
        $from = $block->getEndLine();
        $to = $next->getStartLine();
        if ($from === null || $to === null) {
            return $rendered;
        }
        $longest = 0;
        $run = 0;
        // Lines are 1-based; the gap is the lines strictly between the two.
        // Inside a blockquote a blank line still carries its `>` markers.
        for ($line = $from + 1; $line < $to; $line++) {
            $text = (string) preg_replace('/^(?:[ \t]{0,3}>[ \t]?)+/', '', $this->sourceLines[$line - 1] ?? '');
            $run = trim($text, " \t") === '' ? $run + 1 : 0;
            $longest = max($longest, $run);
        }
        $have = max(0, strlen($rendered) - strlen(rtrim($rendered, "\n")) - 1);

        return $longest > $have ? $rendered . str_repeat("\n", $longest - $have) : $rendered;
    }

    private function renderFencedCode(FencedCode $node): string
    {
        $body = rtrim($node->getLiteral(), "\n");
        if ($this->sanitize) {
            $body = self::stripControls($body);
        }
        $lang = trim($node->getInfo() ?? '');
        // No language hint → emit as plain code-block. With a hint,
        // route through the syntax highlighter; unknown languages
        // also fall through to the plain code-block style.
        $rendered = $lang === ''
            ? Render\LinePainter::block($this->theme->codeBlock, $body, $this->slabWidth())
            : SyntaxHighlighter::highlight($body, $lang, $this->theme, $this->lineNumbers, $this->slabWidth());

        return $this->clipFenceToWidth($rendered);
    }

    /** How far a code block's background may be filled: the text room of the current block. */
    private function slabWidth(): ?int
    {
        return $this->wrapWidth === null ? null : $this->blockStack->availableWidth($this->wrapWidth);
    }

    /**
     * Fence clipping: with the option on, every physical line of a rendered
     * fence — plain or highlighted, theme decoration included — is clipped
     * so no line exceeds the available width. Off (default) is identity.
     */
    private function clipFenceToWidth(string $rendered): string
    {
        if (!$this->fenceColumnBudget || $this->wrapWidth === null) {
            return $rendered;
        }
        $avail = $this->blockStack->availableWidth($this->wrapWidth);

        return implode("\n", array_map(
            static fn (string $line): string => Width::truncateAnsi($line, $avail),
            explode("\n", $rendered),
        ));
    }

    private function renderHeading(Heading $h): string
    {
        // Push Heading context onto the stack.
        $parentCtx = $this->blockStack->peek();
        $depth = $this->blockStack->depth();
        $parentStyle = $parentCtx?->cascadedStyle ?? ($this->theme->paragraph ?? Style::new());
        $cascadedStyle = $this->cascadeFor(BlockKind::Heading, $depth, $parentStyle);

        $newCtx = new BlockContext(
            BlockKind::Heading,
            depth: $depth + 1,
            accumulatedIndent: 0,
            cascadedStyle: $cascadedStyle,
        );
        $this->blockStack->push($newCtx);

        try {
            $style = match ($h->getLevel()) {
                1       => $this->theme->heading1,
                2       => $this->theme->heading2,
                3       => $this->theme->heading3,
                4       => $this->theme->heading4,
                5       => $this->theme->heading5,
                default => $this->theme->heading6,
            };
            $prefix = $this->theme->headingPrefix
                ?? (str_repeat('#', $h->getLevel()) . ' ');
            $suffix = (string) $this->theme->headingSuffix;
            $outerCase = $this->textCase;
            $this->textCase = strtolower($this->theme->headingCase) === 'none' ? null : $this->theme->headingCase;
            try {
                $body = $this->renderChildren($h);
            } finally {
                $this->textCase = $outerCase;
            }
            return $style->render($prefix . $body . $suffix) . "\n\n";
        } finally {
            $this->blockStack->pop();
        }
    }

    /**
     * Apply a heading's case transform to one Text node's literal.
     *
     * Mirrors charmbracelet/glamour's `Upper` / `Lower` / `Title` flags collapsed
     * into a single `case` selector. `none` (default) is identity;
     * unknown selectors fall through to identity. It runs on source text
     * only, never on rendered output: code spans, link URLs (including an
     * autolink's visible URL text, see renderLink()) and the escape
     * bytes of inline styling keep their case. Title case therefore starts
     * a word at every Text node, as glamour's per-element transform does.
     */
    private static function applyCase(string $text, string $case): string
    {
        return match (strtolower($case)) {
            'upper' => mb_strtoupper($text, 'UTF-8'),
            'lower' => mb_strtolower($text, 'UTF-8'),
            'title' => mb_convert_case($text, MB_CASE_TITLE, 'UTF-8'),
            default => $text,
        };
    }

    /**
     * Hard ceiling on nested block nesting (blockquote + list levels).
     * Deeper blocks render their content with NO added decoration: the
     * quote bar, list markers and per-level re-wrap stop, the bytes of the
     * text itself survive. This is the hostile-document bound — re-wrapping
     * the accumulated child at every quote level doubled output (and time)
     * per level once the width floor was reached, so 2^depth growth was a
     * one-line DoS against any untrusted README. The parser itself caps
     * nesting at 1000; the render ceiling is far lower because a bar
     * column past this depth is unreadable anyway. CommonMark and glamour
     * impose no such cap; this divergence is deliberate and disclosed.
     */
    public const MAX_NESTED_BLOCK_DEPTH = 32;

    /**
     * A quote re-wrap below this many usable cells is skipped: the wrapped
     * lines can no longer hold a word plus the bar, so every extra level
     * would merely double the line count. Overflowing lines are finite and
     * the depth cap bounds their growth.
     */
    private const MIN_QUOTE_WRAP_CELLS = 4;

    private function renderBlockQuote(BlockQuote $q): string
    {
        // Past the nesting ceiling the quote flattens: content renders,
        // decoration and re-wrap stop (see MAX_NESTED_BLOCK_DEPTH).
        if ($this->blockStack->depth() >= self::MAX_NESTED_BLOCK_DEPTH) {
            return $this->renderChildren($q);
        }

        // Push BlockQuote context onto the stack.
        $parentCtx = $this->blockStack->peek();
        $depth = $this->blockStack->depth();
        $parentStyle = $parentCtx?->cascadedStyle ?? ($this->theme->paragraph ?? Style::new());
        $cascadedStyle = $this->cascadeFor(BlockKind::BlockQuote, $depth, $parentStyle);

        // The stack charges every BlockQuote a 2-cell margin, which is the
        // whole bar column (Theme::$blockquoteGlyph plus one space, `▎ `
        // by default), so the quote's own indent share is 0.
        // Charging the bar as indent on top of the margin wrapped quoted
        // text 2 cells short of the width it is given; glamour likewise
        // charges a quote only its indent, never a margin.
        $newCtx = new BlockContext(
            BlockKind::BlockQuote,
            depth: $depth + 1,
            accumulatedIndent: 0,
            cascadedStyle: $cascadedStyle,
        );
        $this->blockStack->push($newCtx);

        try {
            $inner = rtrim($this->renderChildren($q), "\n");
            if ($this->wrapWidth !== null) {
                $avail = $this->blockStack->availableWidth($this->wrapWidth);
                if ($avail >= self::MIN_QUOTE_WRAP_CELLS) {
                    $inner = Render\TokenWrap::wrap($inner, $avail);
                }
            }
            $lines = explode("\n", $inner);
            $out   = [];
            foreach ($lines as $line) {
                $out[] = $cascadedStyle->render($this->theme->blockquoteGlyph . ' ' . $line);
            }
            return implode("\n", $out) . "\n\n";
        } finally {
            $this->blockStack->pop();
        }
    }

    /**
     * Render a list item's blocks inside its own context, so everything in
     * it wraps at the width left after the marker column {@see renderList()}
     * prefixes to its lines. $markerWidth is that column in cells (0 for an
     * item rendered outside a list). The stack charges every ListItem a
     * 2-cell margin — the stock `• ` column — so the item's own indent is
     * the rest of the column.
     */
    private function renderListItem(ListItem $item, int $markerWidth = 0): string
    {
        // Past the nesting ceiling the item flattens too: content renders,
        // margin and indent stops (see MAX_NESTED_BLOCK_DEPTH — without
        // this leg the flattened-list children kept stacking margin
        // contexts and the wrap width collapsed cell by cell past the
        // advertised cap, SM-S08).
        if ($this->blockStack->depth() >= self::MAX_NESTED_BLOCK_DEPTH) {
            return $this->renderChildren($item);
        }

        $parentCtx = $this->blockStack->peek();
        $depth = $this->blockStack->depth();
        $parentStyle = $parentCtx?->cascadedStyle ?? ($this->theme->paragraph ?? Style::new());
        $cascadedStyle = $this->cascadeFor(BlockKind::ListItem, $depth, $parentStyle);

        $newCtx = new BlockContext(
            BlockKind::ListItem,
            depth: $depth + 1,
            accumulatedIndent: max(0, $markerWidth - 2),
            cascadedStyle: $cascadedStyle,
        );
        $this->blockStack->push($newCtx);

        try {
            return $this->renderChildren($item);
        } finally {
            $this->blockStack->pop();
        }
    }

    /**
     * Lists ALWAYS render tight — items stack with no blank lines even when
     * the source carries them (a "loose" list by CommonMark's definition,
     * probed byte-equal for both `preservedNewLines` states). Port decision
     * stamped 2026-11 (sugar-markdown-078): CommonMark, goldmark and glamour
     * all honour loose spacing, but replicating it here would shift bytes
     * across the whole golden corpus and every consumer snapshot built on
     * tight output; {@see withPreservedNewLines()} therefore deliberately
     * does not extend into list interiors ({@see padBlankLines()}). Honouring
     * loose spacing stays owner-gated (behaviour change + golden churn via
     * UPDATE_GOLDENS), not taken in a hygiene pass.
     */
    private function renderList(ListBlock $list): string
    {
        // Past the nesting ceiling the list flattens: item content renders,
        // markers and indent stops (see MAX_NESTED_BLOCK_DEPTH).
        if ($this->blockStack->depth() >= self::MAX_NESTED_BLOCK_DEPTH) {
            return $this->renderChildren($list);
        }

        // Push List context onto the stack.
        $parentCtx = $this->blockStack->peek();
        $depth = $this->blockStack->depth();
        $parentStyle = $parentCtx?->cascadedStyle ?? ($this->theme->paragraph ?? Style::new());
        $cascadedStyle = $this->cascadeFor(BlockKind::List, $depth, $parentStyle);

        $newCtx = new BlockContext(
            BlockKind::List,
            depth: $depth + 1,
            accumulatedIndent: 0,
            cascadedStyle: $cascadedStyle,
        );
        $this->blockStack->push($newCtx);

        try {
            $data    = $list->getListData();
            $ordered = $data->type === ListBlock::TYPE_ORDERED;
            $start   = (int) ($data->start ?? 1);
            // Distinct ordered / unordered marker styles when supplied;
            // both fall through to the catch-all `listMarker`.
            $marker  = $ordered
                ? ($this->theme->orderedListMarker   ?? $this->theme->listMarker)
                : ($this->theme->unorderedListMarker ?? $this->theme->listMarker);
            $orderedFmt = $this->theme->orderedListMarkerFormat;
            $unorderedGlyph = $this->theme->unorderedListMarkerGlyph;
            $levelIndent = max(0, $this->theme->listLevelIndent);

            $result = [];
            $i   = $start;
            foreach ($list->children() as $item) {
                $bullet = $ordered ? sprintf($orderedFmt, $i) : $unorderedGlyph;
                // Continuation indent: max of the bullet's cell width + 1
                // and the theme's listLevelIndent (default 0: the bullet
                // column alone), so nested lists indent uniformly per theme.
                // Known before the body renders, so the body wraps at the
                // width this column leaves (the first line's `bullet ` is
                // never wider than it).
                $indentN = max(Width::string($bullet) + 1, $levelIndent);
                $indent  = str_repeat(' ', $indentN);
                $body   = rtrim($this->renderListItem($item, $indentN), "\n");
                // Paragraphs inside list items emit a trailing blank line for
                // top-level separation; collapse those runs so nested lists
                // sit directly under their parent rather than after a gap.
                $body = (string) preg_replace('/\n{2,}/', "\n", $body);

                $lines  = explode("\n", $body);
                $first  = array_shift($lines) ?? '';

                // CommonMark softbreaks leave trailing whitespace on the
                // preceding Text node; rtrim every emitted line so item
                // bodies don't accumulate stray spaces.
                $result[] = $marker->render($bullet) . ' ' . rtrim($first);
                foreach ($lines as $line) {
                    $line = rtrim($line);
                    $result[] = ($line === '' ? '' : $indent . $line);
                }
                $i++;
            }
            return implode("\n", $result) . "\n";
        } finally {
            $this->blockStack->pop();
        }
    }

    private function renderLink(Link $l): string
    {
        $text = $this->renderChildren($l);
        $url  = $this->resolveUrl($l->getUrl());
        $linkText = $this->theme->linkText ?? $this->theme->link;

        $insideTable = $this->inTableCell;
        // An empty destination is no target: no OSC-8 envelope, no
        // ` ()` noise (n4).
        // With `inlineTableLinks` off, the table cell loses the `(url)`
        // suffix AND the envelope — the destination is discarded whole,
        // not relocated (loss stamp: withInlineTableLinks() docblock,
        // sugar-markdown-079).
        $hyperlinks  = $this->emitHyperlinks
            && $url !== ''
            && !self::refusesUrl($url)
            && !($insideTable && !$this->inlineTableLinks);
        $showSuffix  = !$insideTable || $this->inlineTableLinks;

        // glamour shows an email autolink as its address alone, hyperlinked
        // to the mailto: URL in the link-text style, never with a
        // `(mailto:...)` suffix: the URL only repeats the visible address.
        // An explicit `[a@b.c](mailto:a@b.c)` stays a labelled link there.
        if ($l->data->get(AutolinkMarker::DATA_KEY, false) === true
            && $text !== '' && $text !== $url
            && str_starts_with(strtolower($url), 'mailto:')
        ) {
            $styledText = Render\LinePainter::paint($linkText, $text);
            return $hyperlinks ? Ansi::hyperlink($url, $styledText) : $styledText;
        }

        $isAutolink = $text === '' || $text === $url;
        if (!$isAutolink && $this->textCase !== null) {
            // A heading's case transform has already reached the link text,
            // so `HTTPS://EX.COM/A` no longer equals its own URL. Decide
            // autolink-ness from the raw child literal instead of calling
            // renderChildren() a second time with case suspended (SM-S41:
            // the re-run paid the sanitize + emoji + style battery again on
            // every heading link). A CommonMark autolink carries exactly one
            // Text child whose decoded literal is the destination.
            $child = $l->firstChild();
            $isAutolink = $child instanceof Text && $child->next() === null
                && $child->getLiteral() === $url;
        }

        if ($isAutolink) {
            // Autolink case: bare URL rendered as link text.
            // Prefer the dedicated autolink slot; fall back to link style.
            $style = $this->theme->autolink ?? $this->theme->link;
            $rendered = $style->render($url);
            return $hyperlinks
                ? Ansi::hyperlink($url, $rendered)
                : $rendered;
        }

        $styledText = Render\LinePainter::paint($linkText, $text);
        // Refused and accepted targets share one visible spelling, minus the
        // invisible bytes (m3); empty destinations stay silent (n4).
        $visible = $url === '' ? '' : ' (' . str_replace(self::INVISIBLE_URL_BYTES, '', $url) . ')';
        if ($hyperlinks) {
            return $showSuffix
                ? Ansi::hyperlink($url, $styledText) . $visible
                : Ansi::hyperlink($url, $styledText);
        }
        return $showSuffix ? $styledText . $visible : $styledText;
    }

    /**
     * GitHub-flavoured Markdown tables → the sugar-style table renderer
     * (`SugarCraft\Style\Table\Table`) with a rounded border. The first
     * TableSection (THEAD) becomes the headers; rows
     * inside the second section (TBODY) become body rows. Cell content
     * is rendered with the inline pipeline so emphasis / code / links
     * still pick up their styles.
     */
    private function renderTable(MdTable $table): string
    {
        // Pass 1 renders every cell's inline pipeline RAW; wrap and cell
        // style move to pass 2 so the column budget can be computed
        // from natural content widths first. The default path (budget off)
        // keeps the historic order — wrap@wrapWidth, then style — byte
        // for byte.
        $sections = [];
        $aligns   = [];
        foreach ($table->children() as $section) {
            if (!$section instanceof TableSection) {
                continue;
            }
            $isHeader = $section->isHead();
            foreach ($section->children() as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $raw = [];
                foreach ($row->children() as $cell) {
                    if (!$cell instanceof TableCell) {
                        continue;
                    }
                    $this->inTableCell = true;
                    try {
                        $raw[] = rtrim($this->renderChildren($cell));
                    } finally {
                        $this->inTableCell = false;
                    }
                    // GFM alignment is a column property: league's table
                    // extension copies the delimiter row's directive onto
                    // every cell of its column, so first-seen wins
                    // (sugar-markdown-004).
                    $aligns[count($raw) - 1] ??= $cell->getAlign();
                }
                $sections[] = [$raw, $isHeader];
            }
        }

        $wrapInColumns = $this->tableColumnWrap && $this->wrapWidth !== null && $sections !== [];
        $budgets = match (true) {
            $wrapInColumns => $this->tableColumnShares($sections),
            $this->tableColumnBudget && $this->wrapWidth !== null && $sections !== []
                => $this->tableColumnBudgets($sections),
            default => null,
        };

        $headers = [];
        $rows    = [];
        foreach ($sections as [$cells, $isHeader]) {
            // Apply per-cell theme style (header vs body) when set.
            $cellStyle = $isHeader
                ? $this->theme->tableHeader
                : $this->theme->tableCell;
            foreach ($cells as $i => $body) {
                if ($wrapInColumns) {
                    $cells[$i] = $this->wrapCell($body, $budgets[$i], $isHeader, $aligns[$i] ?? null);
                    continue;
                }
                if ($budgets !== null) {
                    // Budget clips at the column width — a wrapped cell
                    // would inflate the table's column metrics past any
                    // budget anyway, and the chosen trade is bounded
                    // geometry now, full content via scrolling later.
                    $body = Width::truncateAnsi($body, $budgets[$i]);
                } elseif ($this->tableWrap && $this->wrapWidth !== null) {
                    $body = Render\TokenWrap::wrap($body, $this->wrapWidth);
                }
                if ($cellStyle !== null) {
                    $body = $cellStyle->render($body);
                }
                $cells[$i] = $body;
            }
            if ($isHeader) {
                $headers = $cells;
            } else {
                $rows[] = $cells;
            }
        }
        // GFM column alignment (sugar-markdown-004): sugar-style's Table
        // aligns every column left, so a right/center directive must be
        // baked into the cell text before the table is built. The column
        // width mirrors Table::render()'s own measure — the max display
        // width of the exact cells about to be handed over — and the pad
        // reuses that renderer's display-width arithmetic (Width::padLeft
        // / padCenter, ANSI-skipping, odd gap to the right), so the grid
        // geometry is untouched and styled runs keep their bytes: the
        // spaces land outside the SGR sequence, never inside a cell.
        // A document with no alignment markers never enters this branch.
        // Wrapped cells are aligned already: each was fitted to a known width.
        if (!$wrapInColumns && (in_array(TableCell::ALIGN_RIGHT, $aligns, true)
            || in_array(TableCell::ALIGN_CENTER, $aligns, true))
        ) {
            $widths = [];
            foreach ([...$rows, $headers] as $cells) {
                foreach ($cells as $i => $body) {
                    foreach (explode("\n", $body) as $line) {
                        $widths[$i] = max($widths[$i] ?? 0, Width::string($line));
                    }
                }
            }
            foreach ($rows as $r => $cells) {
                foreach ($cells as $i => $body) {
                    $rows[$r][$i] = $this->padAlignedCell($body, $widths[$i], $aligns[$i] ?? null);
                }
            }
            foreach ($headers as $i => $body) {
                $headers[$i] = $this->padAlignedCell($body, $widths[$i], $aligns[$i] ?? null);
            }
        }
        $st = StyleTable::new()->border($this->buildTableBorder());
        if ($headers !== []) {
            $st = $st->headers(...$headers);
        }
        foreach ($rows as $r) {
            $st = $st->row(...$r);
        }
        return $st->render() . "\n\n";
    }

    /**
     * Pad one cell body out to its column width for the column's GFM
     * alignment directive. `left` and null keep the historic shape —
     * sugar-style's Table already pads every column left, so only
     * right/center need baking into the text. Multi-line bodies (the
     * withTableWrap path) pad per physical line, mirroring the
     * Table::align() arithmetic that the odd centering gap goes right.
     */
    private function padAlignedCell(string $body, int $width, ?string $align): string
    {
        $pad = match ($align) {
            TableCell::ALIGN_RIGHT => static fn (string $line): string => Width::padLeft($line, $width),
            TableCell::ALIGN_CENTER => static fn (string $line): string => Width::padCenter($line, $width),
            default => null,
        };
        if ($pad === null) {
            return $body;
        }
        return implode("\n", array_map($pad, explode("\n", $body)));
    }

    /**
     * One cell wrapped inside its column: at most $width cells per line, all
     * text kept, every line self-contained, and aligned as the column asks.
     * The first line is padded to the full width, which holds the column at
     * its share whatever the wrapped lines happen to measure.
     */
    private function wrapCell(string $body, int $width, bool $isHeader, ?string $align): string
    {
        $key = $width . ($isHeader ? 'h' : 'b') . $align . ':' . $body;
        if (isset($this->cellMemo[$key])) {
            return $this->cellMemo[$key];
        }

        $style = $isHeader ? $this->theme->tableHeader : $this->theme->tableCell;
        $lines = SgrState::balanceRows(explode("\n", Render\TokenWrap::wrap($body, $width)));
        if ($style !== null) {
            $lines = array_map(static fn (string $line): string => Render\LinePainter::paint($style, $line), $lines);
        }
        $lines[0] = match ($align) {
            TableCell::ALIGN_RIGHT, TableCell::ALIGN_CENTER => $lines[0],
            default => Width::padRight($lines[0], $width),
        };

        $cell = $this->padAlignedCell(implode("\n", $lines), $width, $align);
        if (strlen($body) <= self::CELL_MEMO_MAX_BYTES) {
            if (count($this->cellMemo) >= self::CELL_MEMO_LIMIT) {
                $this->cellMemo = [];
            }
            $this->cellMemo[$key] = $cell;
        }

        return $cell;
    }

    /**
     * Content widths for {@see withTableColumnWrap()}. A column whose natural
     * width is at most an equal share of the room keeps it; the others split
     * the rest evenly, the first of them taking the odd cells. Narrowest
     * first, so that what a narrow column leaves over reaches the wide ones.
     *
     * Not proportional like {@see tableColumnBudgets()}: there, one long cell
     * squeezes a two-character column to nothing, and every character that
     * streams into any cell moves every column.
     *
     * @param list<array{0: list<string>, 1: bool}> $sections raw cell text per row
     * @return array<int, int> one width per column
     */
    private function tableColumnShares(array $sections): array
    {
        $natural = [];
        $floor = [];
        foreach ($sections as [$cells]) {
            foreach ($cells as $i => $cell) {
                foreach (explode("\n", $cell) as $line) {
                    $natural[$i] = max($natural[$i] ?? 0, Width::string($line));
                }
                // One cell cannot hold a wide character, so a column that may
                // carry one never goes below two.
                $floor[$i] = max($floor[$i] ?? 1, preg_match('/[^\x00-\x7f]/', $cell) === 1 ? 2 : 1);
            }
        }
        $columns = count($natural);
        // The same frame tableColumnBudgets() charges, against the room this
        // block really has inside a quote or a list.
        $room = $this->blockStack->availableWidth($this->wrapWidth) - (3 * $columns + 1);

        asort($natural);
        $shares = [];
        $left = $columns;
        foreach ($natural as $i => $width) {
            $share = intdiv(max(0, $room), $left);
            if ($width > $share) {
                break;
            }
            $shares[$i] = $width;
            $room -= $width;
            $left--;
        }
        $odd = $left > 0 ? max(0, $room) % $left : 0;
        for ($i = 0; $i < $columns; $i++) {
            if (!isset($shares[$i])) {
                $shares[$i] = max($floor[$i], intdiv(max(0, $room), $left) + ($odd-- > 0 ? 1 : 0));
            }
        }

        return $shares;
    }

    /**
     * Per-column CONTENT budgets (cells only — padding and border rules
     * excluded) such that a bordered table never renders wider than the
     * renderer's wrap width. The shrink mirrors
     * `SugarCraft\Style\Table\Table::render()`'s width-cap math —
     * proportional scale, floor 1 cell per column — so the
     * two mechanisms agree whenever both could apply.
     *
     * @param list<array{0: list<string>, 1: bool}> $sections raw cell text per row
     * @return list<int> one budget per column (ragged rows: widest row wins)
     */
    private function tableColumnBudgets(array $sections): array
    {
        $colCount = 0;
        foreach ($sections as [$cells]) {
            $colCount = max($colCount, count($cells));
        }
        $natural = array_fill(0, $colCount, 0);
        foreach ($sections as [$cells]) {
            foreach ($cells as $i => $cell) {
                $natural[$i] = max($natural[$i], Width::of($cell));
            }
        }
        // buildTableBorder() is always-on here: left + right rule, a rule
        // between every pair of columns, one space of padding each side.
        $overhead = 2 * $colCount + ($colCount + 1);
        $available = max($colCount, $this->wrapWidth - $overhead);
        $total = array_sum($natural);
        $scale = $total > 0 ? $available / $total : 1.0;
        $budgets = [];
        for ($i = 0; $i < $colCount; $i++) {
            // Never budget wider than the content — shrink only.
            $budgets[$i] = min($natural[$i], max(1, (int) floor($natural[$i] * $scale)));
        }
        return $budgets;
    }

    /**
     * Build a Border using theme table-separator glyphs but preserving
     * the rounded corner style from Border::rounded().
     */
    private function buildTableBorder(): Border
    {
        $r = Border::rounded();
        return new Border(
            $r->top,
            $r->bottom,
            $r->left,
            $r->right,
            $r->topLeft,
            $r->topRight,
            $r->bottomLeft,
            $r->bottomRight,
            // Override interior separators from theme glyphs.
            middleLeft: $this->theme->tableColumnSeparator,
            middleRight: $this->theme->tableColumnSeparator,
            middle: $this->theme->tableCenterSeparator,
            middleTop: $this->theme->tableRowSeparator,
            middleBottom: $this->theme->tableRowSeparator,
        );
    }

    private function renderDescriptionList(MdDescriptionList $list): string
    {
        $inner = $this->renderChildren($list);
        $style = $this->theme->definitionList;
        return $style !== null ? $style->render($inner) : $inner;
    }

    private function renderDescriptionTerm(DescriptionTerm $term): string
    {
        $body = $this->renderChildren($term);
        $style = $this->theme->definitionTerm ?? Style::new();
        // The term occupies its own line: the description follows on the
        // next, the two-row shape README advertises (M20).
        return $style->render($body) . "\n";
    }

    private function renderDescription(Description $desc): string
    {
        $body = $this->renderChildren($desc);
        $style = $this->theme->definitionDescription ?? Style::new();
        return $style->render($body) . "\n\n";
    }

    /**
     * Replace TaskListItemMarker (`[x]` / `[ ]`) with the matching glyph,
     * styled as a list marker. CommonMark parses the marker's trailing
     * space as part of the next Text node, so we don't add one here —
     * adding one would produce a double space before the body.
     */
    private function renderTaskMarker(TaskListItemMarker $marker): string
    {
        $glyph = $marker->isChecked()
            ? $this->theme->taskTickedGlyph
            : $this->theme->taskUntickedGlyph;
        return $this->theme->listMarker->render($glyph);
    }
}
