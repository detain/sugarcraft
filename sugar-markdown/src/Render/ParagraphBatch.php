<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Render;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Input\MarkdownInput;
use League\CommonMark\Input\MarkdownInputInterface;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\InlineParserEngine;
use League\CommonMark\Reference\MemoryLimitedReferenceMap;
use League\CommonMark\Reference\ReferenceMap;

/**
 * Batched parse of a document that is nothing but plain paragraphs.
 *
 * The paragraph flood (sugar-markdown-002) costs ~67 µs per block at the tip,
 * and the cost is per block, not per byte: the same bytes written as one line
 * render 10–40× faster. {@see \SugarCraft\Markdown\Renderer::render()} already
 * feeds a whole document to ONE league parse, so the flood's price is not
 * repeated parsing — it is league's per-line machinery, which runs once per
 * line whether or not the line opens anything: a fresh Cursor per line, a
 * clone of it per active block parser, all ten block-start parsers tried per
 * line, a ParagraphParser allocated and closed per paragraph, and an inline
 * pass that scans the content for every parser's trigger byte. Measured on a
 * 125,000-paragraph flood: 21.3 µs/block for the line loop and 15.3 µs/block
 * for the inline pass, against 1.9 µs/block to finalize and 9.3 µs/block for
 * the ANSI render itself.
 *
 * A document whose lines can open no block does not need that machinery. This
 * class recognises the shape and builds the same {@see Document} tree
 * directly: one {@see Paragraph} per blank-line-separated run, with the line
 * numbers league stamps and the inline children league's engine would have
 * produced. The runs are the batch — consecutive paragraph sections are
 * settled by one line scan instead of by a state machine that re-derives them
 * line by line.
 *
 * Two tiers, because the two halves of league's cost have different provable
 * bounds:
 *
 *  - **Block tier** (every accepted run): the tree is built here, so the
 *    per-line block machinery never runs. Each run's content still goes
 *    through league's own {@see InlineParserEngine}, so every inline rule —
 *    emphasis, links, code spans, autolinks, entities, escapes, hard breaks —
 *    stays league's, byte for byte.
 *  - **Inline tier** (a run no inline parser can bite): the children are
 *    built here too — one {@see Text} per source line, joined by soft-break
 *    {@see Newline}s, which is exactly the fall-through league's engine emits
 *    for such a run. The refusal alphabet is the union of bytes every inline
 *    parser registered in the environment must match on, so a run holding
 *    none of them cannot be matched by any of them.
 *
 * Eligibility is all-or-nothing over the document: the first line that could
 * open a block, or that carries a byte this class cannot reason about, answers
 * null and the caller hands the document to league unchanged. That keeps the
 * guard cheap to audit — the question is only ever "could this line start a
 * block?", answered from the column-0 byte — and a mixed document never
 * half-batches. The flood is the shape that answers non-null; ordinary
 * headed, listed and fenced documents keep the path they have always taken.
 *
 * The tree is built on the environment the shared parser was assembled from,
 * and the two document events league dispatches per parse are dispatched here
 * as well, so an extension whose listener seeds the reference map or
 * post-processes blocks sees this parse the way it sees any other. A document
 * that is handed back is announced by league alone: a listener may count on
 * one event per parse.
 *
 * @internal Owned by {@see \SugarCraft\Markdown\Renderer}; the document is
 *           league/commonmark's and may change with it.
 */
final class ParagraphBatch
{
    /**
     * Bytes that open a block when they lead a line (after up to three spaces
     * of indentation), covering every block-start parser the environment
     * registers: `#` ATX headings, `=` and `-` setext underlines, `-` `_` `*`
     * thematic breaks and bullets, `+` bullets, `` ` `` and `~` code fences,
     * `>` block quotes, `<` raw HTML, and the two the extra extensions read as
     * block starts: `|` and `:` (a GFM table delimiter row needs one of `-`,
     * `:` or `|`; a description-list definition needs `:`). `[` is not a block
     * start but it is refused with them: a line leading with it can be a link
     * reference definition, which league lifts out of the paragraph and into
     * the document's reference map — the one case here that changes the tree
     * rather than only the text.
     *
     * `\` and `!` are deliberately absent: neither can lead a block (an escape
     * and an image need a partner byte the inline tier refuses anyway), and
     * lines leading with them are ordinary paragraphs.
     *
     * Keyed by byte because only the byte a line starts on can open a block:
     * the test is one lookup, not a scan of the line.
     *
     * @var array<string, bool>
     */
    private const LINE_START_MARKERS = [
        '#' => true, '>' => true, '<' => true, '`' => true, ':' => true,
        '~' => true, '*' => true, '+' => true, '-' => true, '=' => true,
        '_' => true, '|' => true, '[' => true,
    ];

    /**
     * Bytes that must appear in an inline match for at least one parser the
     * environment registers: the code-span backtick, the escape backslash, the
     * entity ampersand, the HTML/autolink angle bracket, the two brackets
     * (link, image, task marker), the email `@`, the three emphasis
     * delimiters, and the `.` `:` `/` every bare-URL autolink literal
     * (`www.`, `http://`, `https://`, `ftp://`) is built from. A line holding
     * none of them matches no parser, so the engine adds its text as plain
     * runs — which is what the inline tier writes directly. `!` is covered by
     * `[`: the image parser's match is `![`.
     */
    private const INLINE_TRIGGERS = '`\\&<>[]@*_~.:/';

    /**
     * Bytes PHP's `trim()` strips that a stripped body could still start or
     * end on, keyed by byte so the test is a lookup and not a slice.
     *
     * @var array<string, bool>
     */
    private const TRIM_EDGE_BYTES = [' ' => true, "\t" => true, "\x0B" => true];

    public function __construct(private readonly Environment $environment)
    {
    }

    /**
     * The document league's parser would have built, or null when this is not
     * a batch of plain paragraphs and the caller must use the real parser.
     */
    public function parse(string $markdown): ?Document
    {
        // The same input object league builds: it enforces the UTF-8 law and
        // drops a leading BOM, so the lines classified here are the lines the
        // parser would have read.
        $input = new MarkdownInput($markdown);

        // Decided before the event goes out: league announces the parse itself
        // when it gets the document, and one parse is one event.
        if (! self::accepts($input)) {
            return null;
        }

        $document = new Document(new ReferenceMap());
        $pre      = new DocumentPreParsedEvent($document, $input);
        $this->environment->dispatch($pre);
        if ($pre->getMarkdown() !== $input && ! self::accepts($pre->getMarkdown())) {
            // A listener put another text in place, and it is not plain. No
            // listener of ours does; the caller's parse announces it again.
            return null;
        }

        // league substitutes a NUL per line before it reads one; the sweep is
        // byte-local, so the document-wide test below decides for every line.
        $hasNul = \str_contains($markdown, "\0");

        // One run is open at a time and only its own lines are held, so the
        // batch's working set is a paragraph, never the document: staging
        // every run first would keep a second copy of the input alive
        // alongside the tree it is there to build.
        $engine  = null;
        $first   = 0;
        $last    = 0;
        $docLast = 0;
        $plain   = true;
        $lines   = [];

        foreach ($pre->getMarkdown()->getLines() as $number => $line) {
            $docLast = $number;

            $body = ($line[0] ?? ' ') === ' ' ? \ltrim($line, ' ') : $line;
            if ($body === '') {
                // league's cursor calls this blank, and a blank line closes
                // the open run.
                if ($lines !== []) {
                    $this->flush($document, $lines, $first, $last, $plain, $engine, \strlen($markdown));
                    $lines = [];
                }
                continue;
            }
            if ($hasNul && \str_contains($body, "\0")) {
                $body = \str_replace("\0", "\u{FFFD}", $body);
            }

            if ($lines === []) {
                $first = $number;
                $plain = self::plainLine($body);
            } elseif ($plain && ! self::plainLine($body)) {
                $plain = false;
            }
            // The run's end line is the last CONTENT line, never a blank:
            // league closes a paragraph on the line before the blank one.
            $last    = $number;
            $lines[] = $body;
        }

        if ($lines !== []) {
            $this->flush($document, $lines, $first, $last, $plain, $engine, \strlen($markdown));
        }

        // league stamps the document's end line when it closes the root
        // parser at the last line number it read; its start line stays unset.
        $document->setEndLine($docLast);
        $this->environment->dispatch(new DocumentParsedEvent($document));

        return $document;
    }

    /**
     * Whether every line belongs to a plain paragraph or is blank, and at
     * least one is not blank.
     */
    private static function accepts(MarkdownInputInterface $input): bool
    {
        $any  = false;
        $open = false;
        foreach ($input->getLines() as $line) {
            if (($line[0] ?? ' ') === ' ' || $line[0] === "\t") {
                $spaces = \strspn($line, ' ');
                if (\strspn($line, " \t") !== $spaces) {
                    return false; // a tab inside the leading whitespace
                }
                if ($spaces === \strlen($line)) {
                    $open = false;
                    continue;
                }
                if (! $open && $spaces >= 4) {
                    return false; // four spaces open an indented code block
                }
                $lead = $line[$spaces];
            } else {
                // The common shape: no leading whitespace at all.
                $spaces = 0;
                $lead   = $line[0];
            }

            if (isset(self::LINE_START_MARKERS[$lead])) {
                return false;
            }
            if ($lead >= '0' && $lead <= '9'
                && \preg_match('/\G[0-9]{1,9}[.)]/', $line, $match, 0, $spaces) === 1) {
                // An ordered list marker: at a run's start any number opens
                // the list, and mid-paragraph league lets "1." interrupt it.
                return false;
            }
            $any = $open = true;
        }

        return $any;
    }

    /**
     * Append one run's paragraph to $document: the children the inline tier
     * writes directly, or the whole run through league's engine.
     *
     * @param list<string>         $lines  the run's lines, leading whitespace stripped
     * @param ?InlineParserEngine  $engine the parse's shared engine, built on first use
     */
    private function flush(
        Document $document,
        array $lines,
        int $first,
        int $last,
        bool $plain,
        ?InlineParserEngine &$engine,
        int $inputSize,
    ): void {
        $paragraph = new Paragraph();
        $paragraph->setStartLine($first);
        $paragraph->setEndLine($last);
        $document->appendChild($paragraph);

        if ($plain) {
            $at = 0;
            foreach ($lines as $line) {
                if ($at++ > 0) {
                    $paragraph->appendChild(new Newline(Newline::SOFTBREAK));
                }
                $paragraph->appendChild(new Text($line));
            }

            return;
        }

        // Block tier: league's own engine, on the string league would have
        // handed it. One engine per parse, as processInlines builds one.
        $engine ??= new InlineParserEngine(
            $this->environment,
            new MemoryLimitedReferenceMap($document->getReferenceMap(), $inputSize),
        );
        $engine->parse(\implode("\n", $lines), $paragraph);
    }

    /**
     * True when this line can trigger no inline parser and carries no
     * whitespace at either edge, so it is one plain {@see Text} node.
     *
     * The line arrives already stripped of its leading spaces and tabs, so the
     * edge test is about the trailing run — a hard break lives in two trailing
     * spaces, and a single one is dropped by league's trim — and about anything
     * the trim set holds that space and tab are not.
     */
    private static function plainLine(string $body): bool
    {
        return \strpbrk($body, self::INLINE_TRIGGERS) === false
            && ! isset(self::TRIM_EDGE_BYTES[$body[0]])
            && ! isset(self::TRIM_EDGE_BYTES[$body[\strlen($body) - 1]]);
    }
}
