<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use SugarCraft\AnsiParser\Parser\CsiHandler;
use SugarCraft\AnsiParser\Parser\DebugHandler;
use SugarCraft\AnsiParser\Parser\HandlerAdapter;
use SugarCraft\AnsiParser\Parser\NullHandler;
use SugarCraft\AnsiParser\Parser\OscHandler;
use SugarCraft\AnsiParser\Parser\RecordingOscHandler;
use SugarCraft\AnsiParser\Parser\Parser;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the full hyperlink parsing chain, including the
 * private parseHyperlinkId method in HandlerAdapter (tested indirectly).
 */
final class HyperlinkParsingTest extends TestCase
{
    private DebugHandler $debug;

    protected function setUp(): void
    {
        $this->debug = new DebugHandler();
    }

    public function testHyperlinkIdExtractedFromIdPair(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;id=my-anchor;https://example.com\x07");

        $this->assertSame('https://example.com', $oscImpl->hyperlinkUri());
        $this->assertSame('my-anchor', $oscImpl->hyperlinkId());
    }

    public function testHyperlinkIdWithColonInValue(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        // URI contains colons which should NOT be split as param separators
        $parser->feed("\x1b]8;id=anchor;https://example.com/path:with:colons\x07");

        $this->assertSame('https://example.com/path:with:colons', $oscImpl->hyperlinkUri());
        $this->assertSame('anchor', $oscImpl->hyperlinkId());
    }

    public function testHyperlinkIdTakesFirstIdWhenMultiplePresent(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        // OSC 8 with id= appearing twice in the params field (colon-separated list).
        // parseHyperlinkId iterates left-to-right and returns the first match.
        // Params field: "id=first:id=second" (colon is the list separator per VT500 spec)
        $parser->feed("\x1b]8;id=first:id=second;https://example.com\x07");

        $this->assertSame('https://example.com', $oscImpl->hyperlinkUri());
        $this->assertSame('first', $oscImpl->hyperlinkId());
    }

    public function testHyperlinkIdIsEmptyWhenNoIdParam(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;;https://example.com\x07");

        $this->assertSame('https://example.com', $oscImpl->hyperlinkUri());
        $this->assertSame('', $oscImpl->hyperlinkId());
    }

    public function testHyperlinkIdWithEmptyParamsField(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        // OSC 8 with empty params field (just semicolons): ESC ] 8 ; ; uri ST
        $parser->feed("\x1b]8;;https://example.com\x07");

        $this->assertSame('', $oscImpl->hyperlinkId());
    }

    public function testHyperlinkIdWithOnlyIdNoUri(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        // With no URI after second semicolon, it's treated as closing
        $parser->feed("\x1b]8;id=test;\x07");

        // Empty URI closes the link; id is still stored during parse
        $this->assertSame('', $oscImpl->hyperlinkUri());
    }

    public function testHyperlinkCloseWithEmptyUriAndId(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;id=first;https://example.com\x07");
        $parser->feed("\x1b]8;;\x07"); // close

        $this->assertSame('', $oscImpl->hyperlinkUri());
        $this->assertSame('', $oscImpl->hyperlinkId());
    }

    public function testHyperlinkIdWithSpecialCharacters(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        // IDs can contain most characters
        $parser->feed("\x1b]8;id=anchor_123;https://example.com\x07");

        $this->assertSame('anchor_123', $oscImpl->hyperlinkId());
    }

    public function testOscTitleStripsCommandPrefix(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]2;My Window Title\x07");

        // The "2;" command prefix should be stripped, leaving just the title
        $this->assertSame('My Window Title', $oscImpl->lastTitle());
    }

    public function testOscTitleClearWithEmptyPayload(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]2;\x07"); // OSC 2 with empty payload clears title

        $this->assertSame('', $oscImpl->lastTitle());
    }

    public function testDebugHandlerLogsOscForHyperlink(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;id=anchor;https://example.com\x07");

        // RecordingOscHandler stores the hyperlink; use a DebugHandler to log the raw OSC
        $debugAdapter = new HandlerAdapter(
            $this->createStub(CsiHandler::class),
            new class ($this->debug) implements OscHandler {
                public function __construct(private DebugHandler $log) {}
                public function title(string $title): void { $this->log->oscDispatch("2;$title"); }
                public function hyperlink(string $uri, string $id): void { $this->log->oscDispatch("8;id=$id;$uri"); }
            }
        );
        $debugParser = new Parser($debugAdapter);
        $debugParser->feed("\x1b]8;id=anchor;https://example.com\x07");

        $oscs = $this->debug->filter('osc');
        $this->assertCount(1, $oscs);
        $this->assertSame('8;id=anchor;https://example.com', $oscs[0]['detail']);
    }

    public function testFullSequencePrintsThenHyperlink(): void
    {
        $oscImpl = new RecordingOscHandler();
        $csiImpl = new class implements CsiHandler {
            public function printable(string $rune): void {}
            public function cuu(int $count): void {}
            public function cud(int $count): void {}
            public function cuf(int $count): void {}
            public function cub(int $count): void {}
            public function cup(int $row, int $col): void {}
            public function hvp(int $row, int $col): void {}
            public function sgr(array $params): void {}
            public function ed(int $mode): void {}
            public function el(int $mode): void {}
            public function decset(int $mode, int $prefix): void {}
            public function decrst(int $mode, int $prefix): void {}
            public function decstbm(int $top, int $bottom): void {}
            public function tbc(int $mode): void {}
            public function cht(int $count = 1): void {}
            public function cbt(int $count = 1): void {}
            public function cr(): void {}
            public function lf(): void {}
            public function su(int $count = 1): void {}
            public function sd(int $count = 1): void {}
            public function il(int $count = 1): void {}
            public function dl(int $count = 1): void {}
            public function ich(int $count = 1): void {}
            public function dch(int $count = 1): void {}
            public function rep(int $count = 1): void {}
            public function scosc(): void {}
            public function scorc(): void {}
            public function gridRows(): int { return 24; }
            public function gridCols(): int { return 80; }
        };
        $adapter = new HandlerAdapter($csiImpl, $oscImpl);
        $parser = new Parser($adapter);

        // Print some text, open hyperlink, print link text, close hyperlink
        $parser->feed("Text ");
        $parser->feed("\x1b]8;id=link;https://example.com\x07");
        $parser->feed("click here");

        // After opening, URI should be set
        $this->assertSame('https://example.com', $oscImpl->hyperlinkUri());
        $this->assertSame('link', $oscImpl->hyperlinkId());

        // Close the hyperlink with empty URI
        $parser->feed("\x1b]8;;\x07");

        // After closing, both should be empty
        $this->assertSame('', $oscImpl->hyperlinkUri());
        $this->assertSame('', $oscImpl->hyperlinkId());
    }
    public function testCloseSequenceThroughParserClearsTheId(): void
    {
        // End-to-end: open with an id, close with a param-
        // carrying terminator ('ESC]8;id=x;ST'); both accessors must be
        // empty afterwards, matching the class doc.
        $oscImpl = new RecordingOscHandler();
        // NullHandler fallback: an ESC-backslash ST lands its backslash as
        // an ESC dispatch (the sap-07 contract), which a bare adapter would
        // now announce once via the sugar-ansi-parser-032 notice.
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl, new NullHandler());
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;id=x;https://example.com\x1b\\");
        $this->assertSame('https://example.com', $oscImpl->hyperlinkUri());
        $this->assertSame('x', $oscImpl->hyperlinkId());

        $parser->feed("\x1b]8;id=x;\x1b\\");

        $this->assertSame('', $oscImpl->hyperlinkUri(), 'empty URI closes the hyperlink');
        $this->assertSame('', $oscImpl->hyperlinkId(), 'the id resets with the link');
    }

    /**
     * The params field may carry other key=value pairs before id=; the hunt
     * must skip them and take the id pair wherever it sits. (Folded from the
     * retired CoverageMaximizerTest.)
     */
    public function testHyperlinkIdFoundAfterForeignPairInParams(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;foo=bar:id=myid;https://example.com\x07");

        $this->assertSame('myid', $oscImpl->hyperlinkId(), 'id pair found after a non-id pair');
    }

    /**
     * An id= pair with an empty value is still an id pair: the accessor reads
     * '' (not null-fallback, not the untouched default). (Folded from the
     * retired maximizer.)
     */
    public function testHyperlinkIdWithEmptyIdValue(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;id=;https://example.com\x07");

        $this->assertSame('', $oscImpl->hyperlinkId());
    }

    /**
     * '=' inside the URI field is data, never a pair separator: the id hunt
     * must not consume the URI, and the URI must stay byte-exact. (Folded
     * from the retired maximizer.)
     */
    public function testHyperlinkUriMayContainEqualsSigns(): void
    {
        $oscImpl = new RecordingOscHandler();
        $adapter = new HandlerAdapter($this->createStub(CsiHandler::class), $oscImpl);
        $parser  = new Parser($adapter);

        $parser->feed("\x1b]8;id=link;https://example.com/path?foo=bar\x07");

        $this->assertSame('https://example.com/path?foo=bar', $oscImpl->hyperlinkUri());
        $this->assertSame('link', $oscImpl->hyperlinkId());
    }
}
