<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests\Render;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Input\MarkdownInput;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\ParserBundle;
use SugarCraft\Markdown\Render\ParagraphBatch;
use SugarCraft\Markdown\Renderer;

/**
 * The plain-paragraph batch parse (sugar-markdown-002).
 *
 * The batch is a second producer of league's own tree, so the only claim that
 * matters is that the two agree: for every document the batch accepts, the
 * tree it builds must be the tree league's parser builds, node for node, line
 * number for line number — the renderer downstream cannot tell the two apart.
 * Every case below is asserted that way, against the live parser on the shared
 * bundle, and the refusals are pinned by name so a widening of the alphabet
 * has to be a decision rather than an accident.
 */
final class ParagraphBatchTest extends TestCase
{
    private Renderer $renderer;

    private ParagraphBatch $batch;

    private \League\CommonMark\Parser\MarkdownParser $league;

    protected function setUp(): void
    {
        $this->renderer = Renderer::ansi();
        // One render assembles the family's Environment; the batch and the
        // parser under test must be reading the same one.
        $this->renderer->render('seed');

        $bundle = (new \ReflectionProperty(Renderer::class, 'bundle'))->getValue($this->renderer);
        $this->batch  = new ParagraphBatch($bundle->environment);
        $this->league = $bundle->parser;
    }

    public function testEmptyAndBlankDocumentsFallBack(): void
    {
        // Nothing to batch: league already answers these as an empty document.
        foreach (['', "\n", "\n\n\n", "   \n \t \n"] as $doc) {
            $this->assertNull($this->batch->parse($doc), json_encode($doc));
        }
    }

    public function testPlainParagraphDocumentsAreAccepted(): void
    {
        $accepted = [
            "para\n\n",
            "one\n\ntwo\n",
            "wrapped line\ncontinued here\n\nnext\n",
            "  leading spaces are stripped\n\nmore\n",
            "three spaces\n   and this continuation line\n\nnext\n",
        ];
        foreach ($accepted as $doc) {
            $this->assertNotNull($this->batch->parse($doc), json_encode($doc));
        }
    }

    /**
     * Every byte that can open a block, plus the shapes league's extra
     * extensions read as block starts, must send the document to league.
     */
    public function testBlockStartingDocumentsRefuseTheBatch(): void
    {
        $refusals = [
            'atx heading'        => "# head\n\npara\n",
            'indented heading'   => "  # head\n\npara\n",
            'setext equals'      => "para\n===\n",
            'setext dash'        => "para\n---\n",
            'thematic underscore'=> "para\n\n___\n\npara\n",
            'fenced backtick'    => "```\ncode\n```\n",
            'fenced tilde'       => "~~~\ncode\n~~~\n",
            'block quote'        => "> quote\n\npara\n",
            'html block'         => "<div>raw</div>\n\npara\n",
            'bullet list'        => "- one\n- two\n",
            'plus list'          => "+ one\n",
            'star list'          => "* one\n",
            'ordered at start'   => "3. one\n",
            'ordered interrupt'  => "intro\n1. one\n",
            'paren ordered'      => "1) one\n",
            'table delimiter'    => "a | b\n--|--\n",
            'description'        => "term\n: def\n",
            'reference def'      => "[a]: /u\n\nx[a]\n",
            'pipe row'           => "| a | b |\n",
            'indented code'      => "    code\n\npara\n",
            'leading tab'        => "\tpara\n\nq\n",
            'space then tab'     => " \tpara\n\nq\n",
            'colon at start'     => ": not a def\n",
        ];
        foreach ($refusals as $label => $doc) {
            $this->assertNull($this->batch->parse($doc), $label);
        }
    }

    public function testTreesMatchLeagueForAcceptedDocuments(): void
    {
        $cases = [
            "para\n\n",
            "para\n",
            "para",
            "one\ntwo\n\nthree\n",
            "   indented para\n\nmore\n",
            "a\r\n\r\nb\r\n",
            "\xEF\xBB\xBFpara\n\nq\n",
            "para\n \u{00A0}x\n",
            "x\n \n \ny\n",
            "a\nb\nc\n\nd\n",
            "para\n\n   \n\npara2\n",
            "word with spaces   \nnext\n",
            "word with spaces\nnext\n",
            "e\0lu\n\ngas\n",
            "multi byte \u{2713} na\u{EF}\u{BF}\u{BD}ve\n\nsecond\n",
            "m\u{00E9} start\n\nq\n",
            "\u{1F600} emoji led\n\nq\n",
            "1x not a list\n\nq\n",
            "1 . not a list\n\nq\n",
            "2024 was a year\n\nq\n",
            "back \\ slash\n\nq\n",
            "!bang led\n\nq\n",
            "under_score inside\n\nq\n",
            "a **bold** b\n\nplain\n",
            "a [link](/u) b\n",
            "a `code` b\n",
            "a &amp; b\n",
            "visit www.example.com now\n",
            "mail me at a@b.com\n",
            "a\nb\n\nc\nd\n\ne\n",
            "first para that is quite long and has many words in it\nsecond line of it\n\nnext para\n",
        ];
        foreach ($cases as $doc) {
            $mine = $this->batch->parse($doc);
            $this->assertNotNull($mine, json_encode($doc));
            $this->assertSame(
                $this->serialize($this->league->parse($doc)),
                $this->serialize($mine),
                json_encode($doc),
            );
        }
    }

    public function testEveryAsciiByteInEveryLinePositionEitherRefusesOrMatches(): void
    {
        // The alphabet-level proof of the two refusal sets: a byte in the
        // first column, mid-line, or trailing a line must never make the
        // batch answer a tree league would not have built.
        for ($o = 32; $o <= 126; $o++) {
            $c = chr($o);
            foreach (["{$c}abc\n\nq\n", "a{$c}b\n\nq\n", "abc\n{$c}def\n\nq\n", "abc {$c}\n\nq\n", "abc\nq\n\n{$c}\n"] as $doc) {
                $mine = $this->batch->parse($doc);
                if ($mine === null) {
                    continue;
                }
                $this->assertSame(
                    $this->serialize($this->league->parse($doc)),
                    $this->serialize($mine),
                    json_encode($doc),
                );
            }
        }
    }

    public function testSeededFuzzOverAMixedAlphabet(): void
    {
        $alpha = [
            'a', 'b', 'para', 'word', "\n", "\n\n", ' ', '  ', '   ', '#', '*', '-', '.',
            '1.', '[', ']', ':', '|', '`', '~', '>', '<', '!', '@', '_', '/', "\t",
            'http://', 'www.', 'a@b.c', '  ', "\n\n\n",
        ];
        $accepted = 0;
        mt_srand(20261221);
        for ($t = 0; $t < 400; $t++) {
            $doc = '';
            for ($k = 0, $n = mt_rand(1, 30); $k < $n; $k++) {
                $doc .= $alpha[mt_rand(0, count($alpha) - 1)];
            }
            $mine = $this->batch->parse($doc);
            if ($mine === null) {
                continue;
            }
            $accepted++;
            $this->assertSame(
                $this->serialize($this->league->parse($doc)),
                $this->serialize($mine),
                json_encode($doc),
            );
        }
        $this->assertGreaterThan(50, $accepted, 'the fuzz must actually exercise the batch');
    }

    public function testPlainRunChildrenAreTextAndSoftBreaks(): void
    {
        $doc = $this->batch->parse("first line\nsecond line\n\nthird\n");
        $this->assertNotNull($doc);

        $paragraphs = iterator_to_array($doc->children(), false);
        $this->assertCount(2, $paragraphs);

        $children = iterator_to_array($paragraphs[0]->children(), false);
        $this->assertCount(3, $children);
        $this->assertInstanceOf(Text::class, $children[0]);
        $this->assertSame('first line', $children[0]->getLiteral());
        $this->assertInstanceOf(Newline::class, $children[1]);
        $this->assertSame(Newline::SOFTBREAK, $children[1]->getType());
        $this->assertSame('second line', $children[2]->getLiteral());
    }

    public function testTriggeredRunStillGoesThroughTheLeagueEngine(): void
    {
        // A run holding an inline trigger byte must not be written by the
        // inline tier: the emphasis has to come from league's own parser.
        $doc = $this->batch->parse("a **bold** word\n\nplain run\n");
        $this->assertNotNull($doc);

        $first = $doc->firstChild();
        $this->assertNotNull($first);
        $kinds = [];
        foreach ($first->children() as $child) {
            $kinds[] = substr(strrchr(get_class($child), '\\'), 1);
        }
        $this->assertContains('Strong', $kinds, 'league\'s engine must have parsed the emphasis');
        $this->assertSame(
            $this->serialize($this->league->parse("a **bold** word\n\nplain run\n")),
            $this->serialize($doc),
        );
    }

    public function testLineNumbersMatchLeagueForBlankLineRuns(): void
    {
        // padBlankLines() reads a block's start and end line, so the numbers
        // the batch stamps are part of the output contract, not metadata: a
        // run must end on its last content line, never on the blank that
        // closed it.
        $doc = "one\n\n\n\ntwo\n\nthree\n";
        $mine = $this->batch->parse($doc);
        $this->assertNotNull($mine);
        $this->assertSame($this->serialize($this->league->parse($doc)), $this->serialize($mine));

        $spans = [];
        foreach ($mine->children() as $child) {
            $spans[] = $child->getStartLine() . '-' . $child->getEndLine();
        }
        $this->assertSame(['1-1', '5-5', '7-7'], $spans);

        $this->assertSame(
            "one\n\n\n\ntwo\n\nthree",
            $this->renderer->withPreservedNewLines(true)->render($doc),
        );
    }

    public function testStreamAndRenderAgreeOnABatchedDocument(): void
    {
        // Both doors take the batch, and the streaming channel has to stay
        // byte-identical to the one-shot render through it.
        $doc = "first para line one\nline two\n\nsecond para with a [link](/u) inside\n\nthird\n";
        $this->assertNotNull($this->batch->parse($doc));
        $this->assertSame(
            $this->renderer->render($doc),
            implode('', iterator_to_array($this->renderer->stream(str_split($doc, 7)), false)),
        );
    }

    /** Batched or handed back: a listener hears of each parse once, before and after. */
    public function testEveryRenderAnnouncesItsParseOnce(): void
    {
        $events = [];
        $record = static function (object $e) use (&$events): void {
            $events[] = $e::class;
        };
        $renderer = Renderer::ansi();
        $this->listen($renderer, DocumentPreParsedEvent::class, $record);
        $this->listen($renderer, DocumentParsedEvent::class, $record);

        foreach (["plain\n\ntext\n", "# head\n\npara\n", "plain first\n\n- then a list\n", '', "\n\n"] as $doc) {
            $events = [];
            $renderer->render($doc);
            $this->assertSame([DocumentPreParsedEvent::class, DocumentParsedEvent::class], $events, json_encode($doc));
        }
    }

    public function testAListenerMayReplaceTheText(): void
    {
        $text = '';
        $renderer = Renderer::ansi();
        $bundle = $this->listen($renderer, DocumentPreParsedEvent::class, static function (DocumentPreParsedEvent $e) use (&$text): void {
            $e->replaceMarkdown(new MarkdownInput($text));
        });
        $batch = new ParagraphBatch($bundle->environment);

        $text = "other\n\nwords\n";
        $mine = $batch->parse('para');
        $this->assertNotNull($mine);
        $this->assertSame($this->serialize($bundle->parser->parse('para')), $this->serialize($mine));
        foreach (["# other\n", ''] as $text) {
            $this->assertNull($batch->parse('para'), json_encode($text));
        }
    }

    /** Listeners must be in place before the first parse freezes the environment. */
    private function listen(Renderer $renderer, string $event, \Closure $listener): ParserBundle
    {
        (new \ReflectionMethod(Renderer::class, 'parser'))->invoke($renderer);
        $bundle = (new \ReflectionProperty(Renderer::class, 'bundle'))->getValue($renderer);
        $bundle->environment->addEventListener($event, $listener);

        return $bundle;
    }

    /**
     * A structural fingerprint of a parsed document: every node's class, its
     * source line span, its text or break type, and the reference map.
     */
    private function serialize(Document $document): string
    {
        $refs = [];
        foreach ($document->getReferenceMap() as $label => $reference) {
            $refs[] = $label . '=>' . $reference->getDestination();
        }

        return 'REFS{' . implode(',', $refs) . '} END=' . var_export($document->getEndLine(), true)
            . ' ' . $this->node($document);
    }

    private function node(Node $node): string
    {
        $name = substr(strrchr(get_class($node), '\\'), 1);
        if ($node instanceof Text) {
            $name .= '(' . $node->getLiteral() . ')';
        } elseif ($node instanceof Newline) {
            $name .= '{' . $node->getType() . '}';
        }
        if (method_exists($node, 'getStartLine')) {
            $name .= '@' . var_export([$node->getStartLine(), $node->getEndLine()], true);
        }

        $children = [];
        foreach ($node->children() as $child) {
            $children[] = $this->node($child);
        }

        return $name . '[' . implode(' ', $children) . ']';
    }
}
