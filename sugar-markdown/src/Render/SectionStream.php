<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Render;

use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Normalizer\TextNormalizer;
use League\CommonMark\Reference\ReferenceMap;
use SugarCraft\Markdown\Renderer;

/**
 * Incremental section renderer shared by the streaming family
 * ({@see Renderer::stream()}, {@see \SugarCraft\Markdown\Writer}) and by any
 * caller that keeps a growing document's rendering between frames.
 *
 * Feed Markdown with {@see push()}; it answers the rendered body of every
 * section that is final, in document order. {@see finish()} declares
 * end-of-document and answers the rest. The bodies concatenated equal
 * `$renderer->render($document)` before that method's document-scope
 * post-processing (rtrim, affixes, indent, margin), for every chunk split.
 *
 * Two things a section rendered on its own can get wrong, and how this
 * class keeps them out:
 *  - **The boundary.** {@see SectionScanner} reads lines, not block
 *    structure, so its boundaries are proposals. Each one is confirmed by
 *    parsing the section together with the heading line that would start
 *    the next: only when the parser makes that line a top-level heading are
 *    all blocks before it closed, so the next section starts from the same
 *    state the whole document would be in. A refused proposal is merged
 *    into the following section — and once the refused prefix itself
 *    exceeds {@see MAX_UNCONFIRMED_BYTES}, the stream stops probing and
 *    every later byte joins the closing tail that finish() parses once
 *    (SM-S52, mirroring the defersStreaming() regime).
 *  - **Link reference definitions**. A definition applies to
 *    the whole document. Every section is parsed with the definitions of
 *    the sections before it, so a reference to an earlier definition
 *    resolves. A section whose text still holds an unresolved `[...]` pair
 *    could change if a later section defines its label (`array[0]` becomes
 *    a link once `[0]: /u` arrives), so it is held back, not answered, until
 *    a later definition resolves it or the document ends. A `]` with no `[`
 *    before it in the same block can never become a link and holds nothing.
 *    The first definition of a label wins, as in CommonMark.
 *
 * A confirmed section that still carries an unresolved pair is rendered
 * against the definitions known when it was confirmed, then held: its entry
 * stores the normalized labels its pairs could take ({@see $queue}), and it
 * is re-parsed and re-rendered only when a definition names one of them.
 * A definition event therefore costs O(1) for every held section it cannot
 * resolve, and one section's re-renders are bounded by the definitions
 * naming its own labels — not by the document's definition count, and not
 * by the number of chunks. (A pair whose `[` and `]` sit in different text
 * runs carries a label the parsed tree no longer shows verbatim, so such an
 * entry stays pessimistic and re-renders on every definition event.) The
 * open tail alone is parsed afresh per frame. {@see preview()} therefore
 * replays the held sections exactly as the full stream would (M4) — and
 * since SM-S15 the scanner's open section is a line list, not one grown
 * string, so previewing per frame no longer forces a whole-buffer copy on
 * either side of the clone.
 *
 * Since SMD-S02 the preview answer is incremental: the rendered bodies of
 * everything already queued are concatenated into one cached block as each
 * section is confirmed, so a per-frame {@see preview()} costs O(new bytes)
 * — it re-parses only the open tail and checks that tail's pending
 * definitions against the held entries' watch labels. A frame whose tail
 * carries no definition a held section is waiting for replays the cache
 * with no queue walk at all; a frame that does resolve a held section falls
 * back to the full clone+finish replay, which is the rare, bounded event.
 * The same step drops a confirmed section's source bytes the moment they
 * are no longer needed (only a held entry's source is ever retained, for
 * its re-parse) and caps the retained-source total at
 * {@see MAX_RETAINED_BYTES}, folding later bytes into the closing tail past
 * the cap exactly as the unconfirmed cap does — so the stream's resident
 * set tracks the sections it is *holding*, not the length of the document
 * it has streamed.
 */
final class SectionStream
{
    /** Beyond this many distinct candidate labels an entry is treated as wild. */
    private const MAX_WATCH_LABELS = 256;

    /**
     * Beyond this many refused bytes the stream stops probing boundaries and
     * folds every later byte into the closing tail, which {@see finish()}
     * parses once — the streaming counterpart of the {@see Renderer}
     * `defersStreaming()` regime (SM-S52). Refused prefixes stay bounded
     * work, not O(refusals²) parse bytes; no in-repo trigger reaches this
     * cap today (PERF-SM-07 probed linear), so it is the unbounded-in-code
     * stamp, kept deliberately generous.
     */
    private const MAX_UNCONFIRMED_BYTES = 1048576;

    /**
     * Beyond this many retained source bytes (the re-parse copies held by
     * unresolved sections) the stream stops confirming new boundaries and
     * folds every later byte into the closing tail — the retained-bytes
     * mirror of {@see MAX_UNCONFIRMED_BYTES} (SMD-S02). Without it one stuck
     * watch label near the head pins a copy of every source behind it for
     * the life of the stream; with it the resident set is bounded by the cap
     * plus the bodies still queued for order, and the deferred tail parses
     * once at finish(). Kept at the same generous figure as its sibling.
     */
    private const MAX_RETAINED_BYTES = 1048576;

    /** CommonMark label normalization, the same steps the reference map keys by. */
    private static TextNormalizer $normalizer;

    private SectionScanner $scanner;

    /** Every definition of the confirmed sections so far, first per label. */
    private ReferenceMap $known;

    /**
     * The normalized labels {@see $known} holds, in the order learned —
     * the watermark slice an entry has not been rendered against yet.
     *
     * @var list<string>
     */
    private array $learned = [];

    /** Source of sections whose proposed end the parser refused, waiting to lead the next one. */
    private string $unconfirmed = '';

    /** Complete lines in {@see $unconfirmed} — the probe's line base, carried so confirm() never recounts it (SM-S52). */
    private int $unconfirmedLines = 0;

    /** The refused prefix blew {@see MAX_UNCONFIRMED_BYTES}: every later byte joins the closing tail, parsed once at finish(). */
    private bool $deferredTail = false;

    /**
     * Source bytes still retained by queued entries for a possible re-parse
     * — the held entries only (SMD-S02). A confirmed section that resolved
     * with no unresolved pair never re-parses, so its source is dropped at
     * confirm(); a held one drops its source the instant a definition frees
     * it. Past {@see MAX_RETAINED_BYTES} the stream stops probing and folds
     * later bytes onto the closing tail.
     */
    private int $retainedBytes = 0;

    /**
     * Concatenation of every queued entry's body, in document order, kept
     * current as sections are confirmed and re-rendered (SMD-S02). The
     * per-frame {@see preview()} fast path replays this block plus the open
     * tail with no queue walk; it is rebuilt in one pass only when the
     * leading run is released or a held body changes, both of which are
     * bounded events.
     */
    private string $previewCache = '';

    /** {@see $previewCache} no longer matches {@see $queue}; rebuild on the next preview. */
    private bool $previewDirty = false;

    /**
     * Confirmed sections not answered yet: a held one and every section
     * after it, which must wait so bodies leave in order. Every entry carries
     * its rendered body; `defs` is how many definitions had been learned when
     * that body was rendered, and `watch` the normalized labels of the pairs
     * still unresolved in it (null: the entry cannot narrow its interest,
     * every new definition may change it). A held body stays valid across
     * definition events none of its labels appear in ({@see $known} only
     * grows, so its watermark just moves). `source` is kept only while the
     * entry is held (its re-parse input); a resolved entry frees it (SMD-S02).
     *
     * @var list<array{source: string, body: string, held: bool, defs: int, watch: list<string>|null}>
     */
    private array $queue = [];

    public function __construct(private readonly Renderer $renderer)
    {
        $this->scanner = new SectionScanner();
        $this->known = new ReferenceMap();
        self::$normalizer ??= new TextNormalizer();
    }

    public function __clone()
    {
        $this->scanner = clone $this->scanner;
        $this->known = clone $this->known;
    }

    /**
     * Absorb one chunk; answer the bodies of the sections it made final.
     *
     * @return list<string>
     */
    public function push(string $chunk): array
    {
        $closed = $this->scanner->push($chunk);
        if ($closed === []) {
            return [];
        }

        $definitions = \count($this->known);
        if ($this->deferredTail) {
            // SM-S52: past the cap there is nothing to arbitrate per frame —
            // the bytes join the closing tail and finish() parses it once.
            $blob = implode('', $closed);
            $this->unconfirmed .= $blob;
            $this->unconfirmedLines += self::countLines($blob);

            return $this->release();
        }
        foreach ($closed as $i => $section) {
            $next = $closed[$i + 1] ?? $this->scanner->openSection();
            $nl = strpos($next, "\n");
            $this->confirm(
                $this->unconfirmed . $section,
                $nl === false ? $next : substr($next, 0, $nl + 1),
                $this->unconfirmedLines + self::countLines($section),
            );
        }
        if (\count($this->known) > $definitions) {
            $this->retryHeld();
        }

        return $this->release();
    }

    /**
     * End of document: answer every body not answered yet. Held sections are
     * rendered with every definition the document has. Terminal: a stream
     * is not fed after this.
     *
     * @return list<string>
     */
    public function finish(): array
    {
        $tail = $this->unconfirmed . ($this->scanner->finish() ?? '');
        $this->unconfirmed = '';
        if (trim($tail) !== '') {
            // Parsed first: its definitions apply to the held sections too.
            $document = $this->renderer->parseSection($tail, $this->known);
            $this->learn($document);
            // No definition can arrive after the document ends: the tail's
            // unresolved pairs stay literal, its body is final as rendered.
            $this->queue[] = [
                'source' => '',
                'body' => $this->renderer->renderParsedSection($document),
                'held' => false,
                'defs' => \count($this->learned),
                'watch' => [],
            ];
        }

        // Definitions learned from the tail can still resolve held entries.
        $this->retryHeld();

        $bodies = [];
        foreach ($this->queue as $entry) {
            $bodies[] = $entry['body'];
        }
        $this->queue = [];
        $this->previewCache = '';
        $this->previewDirty = false;
        $this->retainedBytes = 0;

        return $bodies;
    }

    /**
     * What {@see finish()} would answer right now, without disturbing this
     * stream: the frames of a growing reply concatenate their released
     * bodies with this preview and byte-match a full render of everything
     * fed so far. The answer is incremental (SMD-S02): the queued bodies are
     * one cached block ({@see $previewCache}) and a frame re-parses only the
     * open tail, so per-frame cost is O(new bytes), not O(document) — the
     * whole-queue clone+finish replay (M4) runs only on the rare frame whose
     * tail carries a definition a held section is waiting for, and it is the
     * same code the real finish runs, so the channels cannot drift.
     *
     * @return list<string> the previewed bytes, as one or two blocks whose
     *                      concatenation equals what finish() would answer
     */
    public function preview(): array
    {
        // The open tail is the only part that can have grown since the last
        // frame; clone just the scanner so finish() on it never disturbs the
        // real stream's line state.
        $scanner = clone $this->scanner;
        $tail = $this->unconfirmed . ($scanner->finish() ?? '');
        if (trim($tail) === '') {
            // Nothing open: the cache alone is the answer.
            return $this->cacheBodies();
        }

        $document = $this->renderer->parseSection($tail, $this->known);
        // The tail's own definitions, before any of them reach $this->known:
        // a held entry is only still correct if none of them names its watch.
        $pending = [];
        foreach ($document->getReferenceMap() as $normalizedLabel => $reference) {
            if (!$this->known->contains($reference->getLabel())) {
                $pending[] = (string) $normalizedLabel;
            }
        }
        if ($pending !== [] && $this->anyHeldWaitsOn($pending)) {
            // The tail resolves a held section: replay the whole answer as
            // finish() would (M4). Bounded — one per definition event that
            // actually touches a held entry.
            return (clone $this)->finish();
        }

        if ($this->previewDirty) {
            $this->rebuildCache();
        }
        $body = $this->renderer->renderParsedSection($document);

        return $this->cacheBodies($body);
    }

    /**
     * Confirm the proposed boundary after $source (the next section starts
     * with $headingLine, and $sourceLines is how many complete lines
     * $source already holds) and queue $source as a section, or keep it to
     * lead the next one.
     */
    private function confirm(string $source, string $headingLine, int $sourceLines): void
    {
        // SM-S03 refusals the parser could only echo, proven from bytes:
        //  - a mid-line provisional cut: $source has no line ending, so
        //    $headingLine continues its last line and can never open a
        //    column-0 ATX heading;
        //  - a next-section head that is not ATX-shaped at all: the probe's
        //    only candidate heading line is $headingLine.
        // Skipping the parse keeps capped-blob re-joins O(1); when either
        // test is inconclusive the full probe below arbitrates as always.
        if ($headingLine !== '' && (!str_ends_with($source, "\n")
            || preg_match('/^ {0,3}#{1,6}([ \t]|$)/', $headingLine) !== 1)) {
            $this->refuse($source, $sourceLines);

            return;
        }
        $probe = $source . $headingLine;
        // The parser numbers lines from 1 and ends one at \r\n, \r or \n;
        // the prefix's share arrives carried, not recounted (SM-S52).
        $lines = $sourceLines + self::countLines($headingLine);
        if (!str_ends_with($probe, "\n")) {
            $probe .= "\n";
            $lines++;
        }
        $document = $this->renderer->parseSection($probe, $this->known);
        $heading = $document->lastChild();
        if (!$heading instanceof Heading || $heading->getStartLine() !== $lines) {
            $this->refuse($source, $sourceLines);

            return;
        }
        $this->unconfirmed = '';
        $this->unconfirmedLines = 0;
        $heading->detach();
        $this->learn($document);
        $labels = self::unresolvedLabels($document);
        $held = $labels !== [];
        // A resolved section never re-parses, so its source is not retained
        // (SMD-S02); a held one keeps it as its re-parse input, counted so the
        // retained cap can see it.
        if ($held) {
            $this->retainedBytes += strlen($source);
        }
        $this->queue[] = [
            'source' => $held ? $source : '',
            'body' => $this->renderer->renderParsedSection($document),
            'held' => $held,
            'defs' => \count($this->learned),
            'watch' => $labels,
        ];
        if (!$this->previewDirty) {
            // The cache is the concatenation of every queued body: a fresh
            // entry is one append, no walk (SMD-S02).
            $this->previewCache .= $this->queue[count($this->queue) - 1]['body'];
        }
        if (!$this->deferredTail && $this->retainedBytes > self::MAX_RETAINED_BYTES) {
            // SMD-S02: one stuck watch label would otherwise pin a source
            // copy of everything queued behind it. Past the retained cap the
            // arbitration stops and the bytes just accumulate onto the tail
            // finish() parses once — the same regime as the unconfirmed cap.
            $this->deferredTail = true;
        }
    }

    /** Keep a refused proposal to lead the next section, arming the deferred tail past the byte cap. */
    private function refuse(string $source, int $sourceLines): void
    {
        $this->unconfirmed = $source;
        $this->unconfirmedLines = $sourceLines;
        if (!$this->deferredTail && strlen($source) > self::MAX_UNCONFIRMED_BYTES) {
            // SM-S52: k refused re-probes cost O(k²) parse bytes; past the
            // cap the arbitration stops and the bytes just accumulate onto
            // the tail finish() parses once — the defersStreaming() regime,
            // linear by construction and unfired in practice.
            $this->deferredTail = true;
        }
    }

    /** Complete lines in $text, the parser's counting rule: a line ends at \r\n, \r or \n. */
    private static function countLines(string $text): int
    {
        return preg_match_all('/\r\n|\r|\n/', $text) ?: 0;
    }

    /**
     * Definitions were learned: re-render every held section a newly learned
     * label can actually resolve, releasing the ones they resolved and
     * refreshing the rest. Entries none of the new labels appear in keep
     * their cached body; only their watermark moves, so unrelated
     * definitions cost O(1) per held section.
     */
    private function retryHeld(): void
    {
        $defs = \count($this->learned);
        $changed = false;
        foreach ($this->queue as $i => $entry) {
            if (!$entry['held'] || $entry['defs'] === $defs) {
                continue;
            }
            $fresh = \array_slice($this->learned, $entry['defs'], $defs - $entry['defs']);
            if ($entry['watch'] !== null && \array_intersect($entry['watch'], $fresh) === []) {
                $this->queue[$i]['defs'] = $defs;

                continue;
            }
            $document = $this->renderer->parseSection($entry['source'], $this->known);
            $labels = self::unresolvedLabels($document);
            $stillHeld = $labels !== [];
            if (!$stillHeld) {
                // Resolved: its source is never re-parsed again, so free it
                // now (SMD-S02).
                $this->retainedBytes -= strlen($entry['source']);
            }
            $this->queue[$i] = [
                'source' => $stillHeld ? $entry['source'] : '',
                'body' => $this->renderer->renderParsedSection($document),
                'held' => $stillHeld,
                'defs' => $defs,
                'watch' => $labels,
            ];
            $changed = true;
        }
        if ($changed) {
            // A body in the middle of the block changed; the cache is no
            // longer the concatenation of the current bodies.
            $this->previewDirty = true;
        }
    }

    /**
     * Take the leading run of rendered sections off the queue.
     *
     * @return list<string>
     */
    private function release(): array
    {
        $bodies = [];
        while ($this->queue !== [] && !$this->queue[0]['held']) {
            $entry = array_shift($this->queue);
            // The entry leaves for good: its source (already '' unless it was
            // held) and our copy of its body are dropped here, so a drained
            // section stops costing resident bytes (SMD-S02).
            if ($entry['held']) {
                $this->retainedBytes -= strlen($entry['source']);
            }
            $bodies[] = $entry['body'];
        }
        if ($bodies !== []) {
            // The block's head moved: the cache no longer starts at the queue
            // head. Rebuild lazily on the next preview.
            $this->previewDirty = true;
            if ($this->queue === []) {
                $this->previewCache = '';
                $this->previewDirty = false;
            }
        }

        return $bodies;
    }

    /**
     * The cached block as a preview list, optionally with a fresh tail body
     * appended. Empty parts drop so an all-blank frame answers `[]` exactly
     * as finish() would.
     *
     * @return list<string>
     */
    private function cacheBodies(string $tailBody = ''): array
    {
        if ($this->previewDirty) {
            $this->rebuildCache();
        }
        $out = [];
        if ($this->previewCache !== '') {
            $out[] = $this->previewCache;
        }
        if ($tailBody !== '') {
            $out[] = $tailBody;
        }

        return $out;
    }

    /** Re-derive {@see $previewCache} as the concatenation of every queued body. */
    private function rebuildCache(): void
    {
        $this->previewCache = '';
        foreach ($this->queue as $entry) {
            $this->previewCache .= $entry['body'];
        }
        $this->previewDirty = false;
    }

    /** True when some held entry would change if a definition named one of $labels. */
    private function anyHeldWaitsOn(array $labels): bool
    {
        foreach ($this->queue as $entry) {
            if (!$entry['held']) {
                continue;
            }
            // A wild entry (null watch) re-renders on every definition, so
            // any pending label can change it.
            if ($entry['watch'] === null || \array_intersect($entry['watch'], $labels) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Add the definitions $document met that no earlier section made. */
    private function learn(Document $document): void
    {
        foreach ($document->getReferenceMap() as $normalizedLabel => $reference) {
            if (!$this->known->contains($reference->getLabel())) {
                $this->known->add($reference);
                // The map keys by the normalized label, the same spelling
                // an unresolved candidate is normalized to.
                $this->learned[] = (string) $normalizedLabel;
            }
        }
    }

    /**
     * The normalized labels a later definition could still turn into a link
     * inside this document: every still-unresolved `[...]` pair the parser
     * left as text — the only shape a definition can change. A bracket it
     * resolved became a link or image, a code span or block is not Text, and
     * a task-list marker is its own node. Brackets pair only inside one
     * block's inline content, so a `]` with no `[` before it in its block
     * (`x]`, `1) item]`) can never become a link.
     *
     * Returns null when some pair cannot be narrowed: its `[` and `]` sit in
     * different text runs, and the raw source of the label between them (any
     * inline markup verbatim) is not recoverable from the tree — such an
     * entry re-renders on every definition event, and beyond
     * {@see MAX_WATCH_LABELS} candidates an entry opts into the same
     * pessimism rather than pay a quadratic scan. Over-matching (an escaped
     * `\[`, a pair holding a link) only holds a section longer; missing a
     * candidate would change bytes, so nothing here under-matches.
     *
     * @return list<string>|null empty: nothing is held
     */
    private static function unresolvedLabels(Document $document): ?array
    {
        /** @var \SplObjectStorage<AbstractBlock, true> $opened blocks whose last text run ended inside a `[` */
        $opened = new \SplObjectStorage();
        /** @var array<string, true> $labels normalized candidate labels, deduplicated */
        $labels = [];
        foreach ($document->iterator() as $node) {
            if (!$node instanceof Text) {
                continue;
            }
            $literal = $node->getLiteral();
            if (!str_contains($literal, '[') && !str_contains($literal, ']')) {
                continue;
            }
            $block = self::blockOf($node) ?? $document;
            $pending = $opened->contains($block);
            /** @var list<int> $stack unmatched `[` offsets in this literal */
            $stack = [];
            $length = strlen($literal);
            for ($p = 0; $p < $length; $p++) {
                $byte = $literal[$p];
                if ($byte === '[') {
                    $stack[] = $p;
                    continue;
                }
                if ($byte !== ']') {
                    continue;
                }
                if ($stack !== []) {
                    $open = (int) array_pop($stack);
                    $label = self::$normalizer->normalize(substr($literal, $open + 1, $p - $open - 1));
                    if (!isset($labels[$label])) {
                        if (\count($labels) >= self::MAX_WATCH_LABELS) {
                            return null;
                        }
                        $labels[$label] = true;
                    }
                    continue;
                }
                if ($pending) {
                    // Closes a `[` from an earlier text run: the raw label
                    // spans markup this scan cannot see. Wild.
                    return null;
                }
            }
            if ($stack !== []) {
                $opened->attach($block, true);
            } elseif ($pending) {
                $opened->detach($block);
            }
        }

        return array_map('strval', array_keys($labels));
    }

    /** The block whose inline content holds $node. */
    private static function blockOf(Node $node): ?AbstractBlock
    {
        $parent = $node->parent();
        while ($parent !== null && !$parent instanceof AbstractBlock) {
            $parent = $parent->parent();
        }

        return $parent;
    }
}
