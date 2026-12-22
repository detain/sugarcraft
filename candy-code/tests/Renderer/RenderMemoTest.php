<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\SgrState;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Parser;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Role;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\RenderFrame;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Theme;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Tui\Transcript\FittedBlock;
use SugarCraft\Code\Tui\Transcript\FittedBlockMemo;
use SugarCraft\Code\Tui\Transcript\StepNarration;
use SugarCraft\Code\Tui\Transcript\TranscriptBlockCache;
use SugarCraft\Code\Tui\Transcript\TranscriptLayout;
use SugarCraft\Code\Tui\Transcript\ZoneLabelSearch;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Context\ContextAnchor;
use SugarCraft\Code\Context\HistoryMemo;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\Pruning\PruneEntry;
use SugarCraft\Code\Context\Pruning\PruneKind;
use SugarCraft\Code\Context\Pruning\PruneReason;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Image\ImageLayer;
use SugarCraft\Image\Mosaic;
use SugarCraft\Markdown\Renderer as Markdown;

/**
 * Audit 15b-10: a frame must not cost time proportional to the whole
 * session.
 *
 * Every keystroke, token batch and tick repaints, and {@see Renderer} used
 * to re-render every assistant reply through SugarMarkdown on every frame,
 * tokenize every transcript row byte by byte, sanitize every hidden tool
 * body, and re-parse the whole streaming partial. MEASURED before the fix
 * (120x40): 706 ms per frame at 200 exchanges, 2.1 s per frame for a 200 KB
 * streaming partial.
 *
 * The memos that fixed it are only safe if a warm frame is byte-identical to
 * a cold one, so most of this file pins that, against the original algorithm
 * where there was one: a whole-partial render for streaming, and the shared
 * Parser loop for {@see Renderer::balanceSgr()}.
 */
final class RenderMemoTest extends TestCase
{
    use HomeSandboxTrait;

    private const PARA = "## Heading\n\nSome **bold** text and `code` and a list:\n\n- one\n- two\n\n```php\n"
        . "echo \$x;\necho \$y;\n```\n";

    private string $homeSandbox = '';

    protected function setUp(): void
    {
        $this->homeSandbox = $this->useHomeSandbox(
            sys_get_temp_dir() . '/render_memo_home_' . uniqid('', true),
        );
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        Renderer::clearZones();
        self::clearMemos();
    }

    protected function tearDown(): void
    {
        Renderer::setTranscriptWindow(true);
        Renderer::setTranscriptWindowCheck(self::windowCheckDefault());
        Renderer::setFocusedToolRowKeys([]);
        self::clearMemos();
        Renderer::clearZones();
        $this->restoreHomeSandbox();
        @rmdir($this->homeSandbox);

        parent::tearDown();
    }

    // =====================================================================
    // Settled history
    // =====================================================================

    public function testAnUnchangedSecondFrameReadsEveryReplyFromTheMemo(): void
    {
        $chat = self::markdownChat(300);
        Renderer::render($chat);

        $memo = new ReflectionProperty(Renderer::class, 'markdownMemo');
        $entries = $memo->getValue();
        self::assertCount(300, $entries, 'one memo entry per distinct reply');

        // Poisoned: if the second frame rendered any reply again instead of
        // reading it back, the newest rows would show SugarMarkdown output, not
        // the marker.
        $i = 0;
        foreach ($entries as $key => $_) {
            $entries[$key] = 'MEMO-HIT-' . $i++;
        }
        $memo->setValue(null, $entries);
        // The block cache sits above this memo; without it the next frame reads the memo.
        self::dropBlockCache();

        $frame = Renderer::render($chat);
        self::assertStringContainsString('MEMO-HIT-299', $frame);
        self::assertStringNotContainsString('Heading', $frame);
        self::assertCount(300, $memo->getValue(), 'a warm frame renders no reply again');
    }

    public function testAWarmFrameIsMuchCheaperThanAColdOne(): void
    {
        // The window guard paints each frame whole as well: not what is counted.
        Renderer::setTranscriptWindowCheck(false);
        $chat = self::markdownChat(300);

        $coldFrame = Renderer::render($chat);
        $cold = Renderer::transcriptWindowStats();

        $warmFrame = Renderer::render($chat);
        $warm = Renderer::transcriptWindowStats();

        self::assertSame($coldFrame, $warmFrame, 'the warm frame did not answer byte-identically');

        // MEASURED on the 8.3 dev host: cold 630 ms, warm 38 ms, a ratio of
        // 16; before the memo the ratio was 1.1 (1068 ms cold, 965 ms warm).
        // The same claim, counted: a cold pass renders every settled block; a
        // warm pass renders none and takes the whole layout from the memo.
        // Counters hold on a loaded runner where a millisecond ratio flaked —
        // this file asserts work done, not time taken.
        self::assertGreaterThan(0, $cold['rendered'], 'the cold frame rendered no block');
        self::assertSame(0, $warm['rendered'], 'the warm frame re-rendered blocks the memo serves');
        self::assertSame(0, $warm['refitted'], 'the warm frame refitted blocks the memo kept');
        self::assertSame(0, $warm['visited'], 'the warm window pass re-visited blocks it should reuse');
        self::assertSame($cold['blocks'], $warm['reused'], 'the warm frame did not reuse every settled block');
    }

    /**
     * Theme, width and expansion change a block's bytes, which the fitted-block
     * memo is keyed on. The variants cover what is NOT in the bytes: a narrow
     * pane where tool-row heads are over-wide (cut, not wrapped), a focus move
     * that changes the frame's set of heads between two frames, and a scrolled
     * window.
     *
     * @return iterable<string, array{0: string, 1: int, 2: bool, 3: string}>
     */
    public static function frameProvider(): iterable
    {
        foreach (['dark', 'light', 'dracula', 'ansi'] as $theme) {
            foreach ([40, 120] as $cols) {
                yield "{$theme} {$cols} collapsed" => [$theme, $cols, false, ''];
                yield "{$theme} {$cols} expanded" => [$theme, $cols, true, ''];
            }
        }
        foreach ([false, true] as $expand) {
            $fold = $expand ? 'expanded' : 'collapsed';
            yield "dark 24 {$fold}" => ['dark', 24, $expand, ''];
            yield "dark 24 {$fold} refocused" => ['dark', 24, $expand, 'refocus'];
            yield "dark 120 {$fold} refocused" => ['dark', 120, $expand, 'refocus'];
            yield "dracula 40 {$fold} scrolled" => ['dracula', 40, $expand, 'scroll'];
        }
    }

    /** @dataProvider frameProvider */
    public function testAWarmFrameIsByteIdenticalToAColdOne(string $theme, int $cols, bool $expand, string $variant = ''): void
    {
        $chat = self::mixedChat($cols, 60)->withThemeName($theme);
        if ($expand) {
            $chat = $chat->toggleToolOutput('t1')->toggleToolOutput('t3');
        }
        if ($variant === 'scroll') {
            $chat = $chat->withScrollOffset(15);
        }

        try {
            if ($variant === 'refocus') {
                // The warm frame below reads blocks fitted under another
                // frame's set of tool-row heads.
                Renderer::setFocusedToolRowKeys(['t1', 'group.t1']);
                Renderer::render($chat);
                Renderer::setFocusedToolRowKeys(['t3', 'group.t3']);
            }

            $cold = Renderer::render($chat);
            $warm = Renderer::render($chat);
            self::assertSame($cold, $warm);

            self::clearMemos();
            self::assertSame($cold, Renderer::render($chat), 'a frame from cleared memos matches');
        } finally {
            Renderer::setFocusedToolRowKeys([]);
        }
    }

    public function testAThemeSwitchDoesNotServeTheOldThemesBodies(): void
    {
        $dark = self::mixedChat(100, 40)->withThemeName('dark');
        $dracula = $dark->withThemeName('dracula');

        Renderer::render($dark);
        $afterDark = Renderer::render($dracula);

        self::clearMemos();
        self::assertSame(Renderer::render($dracula), $afterDark);
    }

    public function testAResizeDoesNotServeTheOldWidthsBodies(): void
    {
        $wide = self::mixedChat(140, 40);
        $narrow = $wide->withSize(44, 40);

        Renderer::render($wide);
        $afterWide = Renderer::render($narrow);

        self::clearMemos();
        self::assertSame(Renderer::render($narrow), $afterWide);
    }

    public function testAFrameAppendedBelowStepNarrationMatchesAColdOne(): void
    {
        // The windowed walk reads positions off the painted rows. A turn's
        // prose sits on hidden step records the painter shows, so the frame
        // after an append must reuse exactly the blocks a cold frame paints.
        $step = static fn(string $prose, string $id, string $call): Message => Message::assistant($prose, null, 'why ' . $call)
            ->withToolCalls([new ToolCall('Write', [], $call)])
            ->withStepId($id)
            ->withUserVisible(false);
        $tool = static fn(string $call, string $id): Message => Message::assistant('')
            ->withToolResults([ToolResult::ok('Write', 'wrote ' . $call, $call)])
            ->withReasoning('why ' . $call)
            ->withStepId($id);
        $history = [
            Message::user('write the files'),
            $step('First the config.', 's_m_1', 'w1'),
            $tool('w1', 's_m_1'),
            $tool('w1b', 's_m_1'),
            $step('Now the sources.', 's_m_2', 'w2'),
            $tool('w2', 's_m_2'),
            Message::assistant('Done.')->withStepId('s_m_3'),
        ];
        $before = (new Chat(history: $history))->withSize(120, 40);
        $grown = (new Chat(history: [
            ...$history,
            Message::user('one more'),
            StepNarration::liveRow('Looking again.'),
            Message::assistant('')->withToolResults([ToolResult::ok('Read', 'read', 'r1')]),
        ]))->withSize(120, 40);

        Renderer::render($before);
        $warm = Renderer::render($grown);

        self::clearMemos();
        self::assertSame(Renderer::render($grown), $warm);
        self::assertStringContainsString('Now the sources.', Ansi::strip($warm));
    }

    // =====================================================================
    // Hidden tool bodies
    // =====================================================================

    public function testAHiddenToolBodyCountsTheRowsOfItsSanitizedText(): void
    {
        // CRLF is one break and a lone CR becomes one, exactly as
        // Sanitize::untrustedForDisplay() maps them, so this body has 4 rows.
        $chat = (new Chat(history: [
            Message::assistant('')->withToolResults([ToolResult::ok('Bash', "a\r\nb\rc\x1b[31m\nd", 't1')]),
            // Nothing survives the sanitizer, so no hint row at all.
            Message::assistant('')->withToolResults([ToolResult::ok('Bash', "\x1b[2J\x07", 't2')]),
        ]))->withSize(100, 30)->toggleToolOutput('group.t1');

        $frame = Renderer::render($chat);
        self::assertSame(1, substr_count($frame, '4 lines hidden'));
        self::assertSame(1, substr_count($frame, 'lines hidden') + substr_count($frame, 'line hidden'));
        self::assertSame($frame, Renderer::render($chat));

        $memo = (new ReflectionProperty(Renderer::class, 'hiddenBodyMemo'))->getValue();
        self::assertSame([4, 0], array_values($memo));
    }

    // =====================================================================
    // The streaming partial
    // =====================================================================

    public function testAStreamingPartialMatchesAWholeRenderAtEveryPrefix(): void
    {
        $doc = self::streamingCorpus();
        $theme = Theme::byName('dark');

        foreach ([40, 100] as $width) {
            self::clearMemos();
            // Odd step so cuts land mid-line, mid-fence, mid-escape-like text.
            for ($len = 1; $len <= strlen($doc); $len += 7) {
                $partial = substr($doc, 0, $len);
                self::assertSame(
                    self::wholeStreamingRender($partial, $theme, $width),
                    self::streamingTurn($partial, $theme, $width),
                    "width {$width}, prefix {$len}",
                );
            }
            self::assertSame(
                self::wholeStreamingRender($doc, $theme, $width),
                self::streamingTurn($doc, $theme, $width),
            );
        }

        // The incremental path really ran: closed sections were kept.
        $memo = (new ReflectionProperty(Renderer::class, 'streamMemo'))->getValue();
        self::assertIsArray($memo);
        self::assertNotSame('', $memo['bodies']);
    }

    public function testAPartialThatIsNotAContinuationStartsOver(): void
    {
        $theme = Theme::byName('dark');
        $a = self::streamingCorpus();
        $b = "# Another reply\n\nWith *other* text.\n\n## Part two\n\n- x\n";

        self::streamingTurn($a, $theme, 80);
        self::assertSame(self::wholeStreamingRender($b, $theme, 80), self::streamingTurn($b, $theme, 80));
        // A shorter partial (a retry) is not a continuation either.
        $short = substr($a, 0, 50);
        self::assertSame(self::wholeStreamingRender($short, $theme, 80), self::streamingTurn($short, $theme, 80));
        // Neither is the same text under another theme.
        $light = Theme::byName('light');
        self::assertSame(self::wholeStreamingRender($a, $light, 80), self::streamingTurn($a, $light, 80));
    }

    public function testALinkReferenceDefinitionResolvesWithoutAWholeRender(): void
    {
        // A definition applies to the whole document, so the `[foo]` before
        // it must still become a link. Audit 15b-30: sugar-markdown now carries
        // definitions across sections, so the partial is no longer rendered
        // whole to get that right.
        $theme = Theme::byName('dark');
        $partial = "see [foo] now\n\n# H\n\n[foo]: http://example.com/x\n\n# I\n\ntail\n";

        $turn = self::streamingTurn($partial, $theme, 80);
        self::assertSame(self::wholeStreamingRender($partial, $theme, 80), $turn);
        self::assertStringContainsString("\x1b]8;;http://example.com/x", $turn);

        $memo = (new ReflectionProperty(Renderer::class, 'streamMemo'))->getValue();
        self::assertIsArray($memo, 'the incremental path ran');
        self::assertStringContainsString("\x1b]8;;http://example.com/x", $memo['bodies']);
    }

    public function testHeadingsStraightAfterAFenceStillStreamIncrementally(): void
    {
        // Audit 15b-31: PARA puts its next "## Heading" right under the
        // closing fence. That was no section boundary, so this partial was
        // one open tail rendered whole on every frame.
        $theme = Theme::byName('dark');
        $partial = str_repeat(self::PARA, 20);

        self::assertSame(self::wholeStreamingRender($partial, $theme, 80), self::streamingTurn($partial, $theme, 80));

        $memo = (new ReflectionProperty(Renderer::class, 'streamMemo'))->getValue();
        self::assertIsArray($memo);
        self::assertGreaterThan(
            strlen($partial),
            strlen($memo['bodies']),
            'all but the last section are kept rendered',
        );
    }

    public function testAnUnterminatedHeadingKeepsTheTextBeforeIt(): void
    {
        $theme = Theme::byName('dark');
        $partial = "Intro paragraph\n\n# F";

        $turn = self::streamingTurn($partial, $theme, 80);
        self::assertSame(self::wholeStreamingRender($partial, $theme, 80), $turn);
        self::assertStringContainsString('Intro paragraph', $turn);
    }

    public function testTheStreamingFrameStaysTheSameAcrossRepaints(): void
    {
        $mutate = new ReflectionMethod(Chat::class, 'mutate');
        $chat = $mutate->invoke(
            (new Chat(history: [Message::user('go')]))->withSize(100, 40),
            ['inFlight' => true, 'streamingText' => self::streamingCorpus()],
        );

        $first = Renderer::render($chat);
        self::assertSame($first, Renderer::render($chat));
        self::clearMemos();
        self::assertSame($first, Renderer::render($chat));
    }

    /**
     * cl-4 FIX-B: between token batches the 30 fps repaint reaches
     * streamingMarkdown() with an UNCHANGED partial, and the open tail used
     * to be parsed and rendered again on every one of those idle frames
     * (34 ms each at a 32 KB code fence). The preview cache must answer the
     * idle frame from the bytes it already rendered - and must NOT answer a
     * grown one from the stale cache.
     */
    public function testAnIdleRepaintServesTheOpenTailFromThePreviewCache(): void
    {
        $theme = Theme::byName('dark');
        $partial = substr(self::streamingCorpus(), 0, 400);

        $first = self::streamingTurn($partial, $theme, 80);

        $memoProp = new ReflectionProperty(Renderer::class, 'streamMemo');
        $memo = $memoProp->getValue();
        self::assertIsArray($memo);
        self::assertNotNull($memo['preview'], 'a rendered frame caches its tail preview');
        self::assertSame($partial, $memo['preview']['src']);

        // Poisoned: an idle frame that re-rendered the tail instead of reading
        // the cache could not print the marker. The frame's contract is
        // label . "\n" . rtrim(bodies . tail), so that is what the poisoned
        // state must produce - and only from the cache, never a fresh render.
        $bodies = $memo['bodies'];
        $memo['preview']['out'] = 'PREVIEW-HIT';
        $memoProp->setValue(null, $memo);

        $labelLine = substr($first, 0, strpos($first, "\n") + 1);
        self::assertSame(
            $labelLine . rtrim($bodies . 'PREVIEW-HIT'),
            self::streamingTurn($partial, $theme, 80),
        );

        // A grown partial must NOT read the stale cache: byte-identical to a
        // whole render, exactly as an uncached frame would be.
        $grown = substr(self::streamingCorpus(), 0, 900);
        self::assertSame(self::wholeStreamingRender($grown, $theme, 80), self::streamingTurn($grown, $theme, 80));
        $memo = $memoProp->getValue();
        self::assertSame($grown, $memo['preview']['src'], 'the preview was recomputed and re-cached');
    }

    /**
     * The same scaling law the brief asked for (8x content, <=3x time),
     * counted rather than timed: idle repaint frames of an open-tail reply
     * do no counted work at all, and the same at either fence size. Growth
     * frames of a single unclosed fence stay whole-tail renders: a later line
     * can re-tokenise the ones above it, so a splice would not be
     * byte-identical.
     * Counted work, the house shape of
     * {@see self::testAWarmFrameIsMuchCheaperThanAColdOne()}.
     */
    public function testIdleRepaintCostStaysBoundedAsTheOpenFenceGrows(): void
    {
        // The window guard paints each frame whole as well: not what is counted.
        Renderer::setTranscriptWindowCheck(false);
        $mutate = new ReflectionMethod(Chat::class, 'mutate');
        $line = "echo \$value; // padded line of code here\n";

        $cost = static function (int $bytes) use ($mutate, $line): int {
            self::clearMemos();
            $doc = substr("```php\n" . str_repeat($line, intdiv($bytes, strlen($line)) + 1), 0, $bytes);
            $chat = $mutate->invoke(
                (new Chat(history: [Message::user('go')]))->withSize(100, 40),
                ['inFlight' => true, 'streamingText' => $doc],
            );
            Renderer::render($chat); // fills the preview cache at this exact partial
            Renderer::render($chat);
            $stats = Renderer::transcriptWindowStats();

            return $stats['visited'] + $stats['refitted'] + $stats['rendered'];
        };

        $small = $cost(2000);
        $large = $cost(16000);

        // The 8x-content bound, counted: an idle repaint of an unchanged open
        // fence visits, refits and renders NOTHING (the stream memo serves the
        // frame), and a 16 KB fence costs exactly what a 2 KB one costs.
        self::assertSame(0, $small, 'an idle repaint re-counted work the stream memo serves (2 KB fence)');
        self::assertSame($small, $large, 'idle repaint counted work differs by fence size (16 KB vs 2 KB)');
    }

    /**
     * m53 (B-42): the delta reaches the stream in ONE whole-chunk push, so
     * growth jumps whose single delta spans many newlines must still answer
     * byte-identically to a whole render — the shape the deleted per-line
     * preg_split() loop used to slice up before feeding the scanner.
     */
    public function testADeltaSpanningManyNewlinesStillMatchesTheWholeRender(): void
    {
        $doc = self::streamingCorpus();
        $full = strlen($doc);
        $theme = Theme::byName('dark');

        foreach ([40, 80, 100] as $width) {
            self::clearMemos();
            // Jumps, not steps: every delta after the first crosses several
            // newlines, and the last jump carries the document's tail, which
            // has no trailing newline.
            foreach ([intdiv($full, 4), intdiv($full, 2), intdiv(3 * $full, 4), $full] as $len) {
                $partial = substr($doc, 0, $len);
                self::assertSame(
                    self::wholeStreamingRender($partial, $theme, $width),
                    self::streamingTurn($partial, $theme, $width),
                    sprintf('width %d, jump to %d', $width, $len),
                );
            }
        }

        $memo = (new ReflectionProperty(Renderer::class, 'streamMemo'))->getValue();
        self::assertIsArray($memo);
        self::assertSame($doc, $memo['consumed'], 'the whole document arrived through whole-chunk pushes');
    }

    /**
     * m53 (B-42) source-shape pin, in the program's prose-drift genre:
     * streamingMarkdown() must never reintroduce the per-line preg_split()
     * workaround — it predated the linear scanner cursor (sugar-markdown
     * 3574957df, 2026-11-03) and re-slices every delta for no reason.
     */
    public function testStreamingMarkdownPushesEachDeltaWithoutSplittingItPerLine(): void
    {
        $method = new ReflectionMethod(Renderer::class, 'streamingMarkdown');
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);
        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        self::assertStringNotContainsString('preg_split', $body, 'the stale per-line split must not come back');
        self::assertSame(
            1,
            substr_count($body, "\$memo['stream']->push(\$delta)"),
            'the delta reaches the stream in exactly one whole-chunk push',
        );
    }

    // =====================================================================
    // balanceSgr()
    // =====================================================================

    public function testBalanceSgrMatchesTheSharedParserAlgorithm(): void
    {
        $pieces = [
            'plain text',
            '',
            "\x1b[1mbold opens and stays open",
            'continuation row',
            "\x1b[0m reset",
            "\x1b[38;2;1;2;3mfg\x1b[39m done",
            "\x1b]8;;https://example.com/x\x1b\\link opens",
            "still inside\x1b]8;;\x1b\\ closed",
            "\x1b[4m\x1b[58;5;3munderline colour",
            "\x1b[24m\x1b[59m off",
            "\x1b[3mitalic \x1b[",            // ends inside an unfinished CSI
            '31mred finished on the next row',
            "\x1b]8;;http://cut",            // ends inside an unfinished OSC
            'more url',
            "\x1b\\ terminated",
            "文字 \x1b[7mreverse",
            "\x1b[m",
        ];
        $balance = new ReflectionMethod(Renderer::class, 'balanceSgr');

        mt_srand(15010);
        for ($round = 0; $round < 200; $round++) {
            $rows = [];
            $n = mt_rand(1, 12);
            for ($i = 0; $i < $n; $i++) {
                $rows[] = $pieces[mt_rand(0, count($pieces) - 1)];
            }
            $expected = self::referenceBalanceSgr($rows);
            self::assertSame($expected, $balance->invoke(null, $rows)[0], 'cold, round ' . $round);
            self::assertSame($expected, $balance->invoke(null, $rows)[0], 'warm, round ' . $round);
        }
    }

    // =====================================================================
    // M-10 settled plain rows (user prompts, notices, system lines)
    // =====================================================================

    private static function plainRowChat(int $cols = 120, int $rows = 40): Chat
    {
        return (new Chat(history: [
            Message::user('hello there'),
            Message::assistant('a settled reply'),
            Message::system('a note'),
            Message::notice('a notice'),
        ]))->withSize($cols, $rows);
    }

    public function testASettledPlainRowIsRenderedOnceAndServedFromTheMemo(): void
    {
        $chat = self::plainRowChat();

        $first = Renderer::render($chat);
        self::assertSame($first, Renderer::render($chat), 'a warm frame is byte-identical');

        $memo = new ReflectionProperty(Renderer::class, 'historyBlockMemo');
        $entries = $memo->getValue();
        self::assertCount(3, $entries, 'one entry per plain row; the assistant reply stays out');
        $kinds = array_map(static fn(string $key): string => explode(':', $key)[0], array_keys($entries));
        sort($kinds);
        self::assertSame(['0', '1', '2'], array_values(array_unique($kinds)), 'user, notice and system kinds are each keyed');

        // Poisoned: if the next frame re-rendered any plain row instead of
        // reading it back, its bytes would show the sanitizer's output, not
        // the marker.
        $i = 0;
        foreach ($entries as $key => $_) {
            $entries[$key] = 'PLAIN-HIT-' . $i++;
        }
        $memo->setValue(null, $entries);
        // The block cache sits above this memo; without it the next frame reads the memo.
        self::dropBlockCache();

        $warm = Renderer::render($chat);
        foreach ([0, 1, 2] as $n) {
            self::assertStringContainsString('PLAIN-HIT-' . $n, $warm, 'plain row ' . $n . ' was served, not re-rendered');
        }
        self::assertCount(3, $memo->getValue(), 'a warm frame renders no plain row again');
        self::assertStringContainsString('a settled reply', $warm, 'the assistant row still renders every frame');
    }

    public function testThePlainMemoBustsOnThemeObjectIdentity(): void
    {
        $chat = self::plainRowChat();
        Renderer::render($chat);

        $memo = new ReflectionProperty(Renderer::class, 'historyBlockMemo');
        $entries = $memo->getValue();
        self::assertCount(3, $entries);
        foreach ($entries as $key => $_) {
            $entries[$key] = 'PLAIN-HIT';
        }
        $memo->setValue(null, $entries);

        $frame = Renderer::render($chat->withThemeName('dracula'));
        self::assertStringNotContainsString('PLAIN-HIT', $frame, 'a theme switch must not serve the old theme rows');
        self::assertCount(3, $memo->getValue(), 'the memo was emptied and refilled for the new theme');
        self::assertStringNotContainsString('PLAIN-HIT', Renderer::render($chat));
    }

    public function testThePlainMemoKeyCarriesThePaneWidth(): void
    {
        Renderer::render(self::plainRowChat(120, 40));
        Renderer::render(self::plainRowChat(44, 40));

        $keys = array_keys((new ReflectionProperty(Renderer::class, 'historyBlockMemo'))->getValue());
        self::assertCount(3, array_filter($keys, static fn(string $k): bool => str_contains($k, ':120:')));
        self::assertCount(3, array_filter($keys, static fn(string $k): bool => str_contains($k, ':44:')),
            'a resize costs fresh keys instead of serving another width\'s bytes');
    }

    public function testThePlainMemoKeyCarriesTheCompactedFlag(): void
    {
        $block = new ReflectionMethod(Renderer::class, 'settledHistoryBlock');
        $theme = Theme::byName('dark');
        $msg = Message::user('above the boundary');

        $block->invoke(null, 0, $msg, $theme, 120, false, 'you');
        $condensed = $block->invoke(null, 0, $msg, $theme, 120, true, 'YOU-COMPACTED');

        self::assertStringContainsString('YOU-COMPACTED', $condensed,
            'a row that crosses a compaction boundary re-renders under the condensed label');
        $keys = array_keys((new ReflectionProperty(Renderer::class, 'historyBlockMemo'))->getValue());
        self::assertCount(2, $keys, 'the flag keeps its own entry');
        $bits = array_map(static fn(string $k): string => explode(':', $k)[2], $keys);
        sort($bits);
        self::assertSame(['0', '1'], $bits);
    }

    public function testThePlainMemoKeyCarriesTheLocale(): void
    {
        $en = T::locale();
        try {
            Renderer::render(self::plainRowChat());
            T::setLocale('de');
            Renderer::render(self::plainRowChat());
        } finally {
            T::setLocale($en);
        }

        $keys = array_keys((new ReflectionProperty(Renderer::class, 'historyBlockMemo'))->getValue());
        self::assertCount(3, array_filter($keys, static fn(string $k): bool => str_ends_with($k, ':de')),
            'the re-labelled rows cost their own entries');
        self::assertCount(6, $keys, 'the English entries stay, but are never served under another locale');
    }

    public function testAUserRowKeysApartByItsAttachments(): void
    {
        $png = new Message(Role::User, 'ship it', 1700000000, [new Attachment('/tmp/deep/a.png', AttachmentType::Image)]);
        $doc = new Message(Role::User, 'ship it', 1700000001, [new Attachment('/tmp/deep/b.txt', AttachmentType::File)]);
        $none = Message::user('ship it');
        $chat = (new Chat(history: [$png, $doc, $none]))->withSize(120, 40);

        $frame = Renderer::render($chat);
        self::assertStringContainsString('🖼 a.png', $frame);
        self::assertStringContainsString('b.txt', $frame);
        $memo = (new ReflectionProperty(Renderer::class, 'historyBlockMemo'))->getValue();
        self::assertCount(3, $memo, 'same bytes, three digests: two chips and a bare row');

        // A warm frame keeps each row's own chip - a collapsed key would
        // serve the first attachment's chip on every row.
        self::assertSame($frame, Renderer::render($chat));
    }

    public function testContextRowsNeverEnterThePlainMemo(): void
    {
        $chat = self::mixedChat(120, 24);
        $cold = Renderer::render($chat);
        self::assertSame($cold, Renderer::render($chat));

        $memo = new ReflectionProperty(Renderer::class, 'historyBlockMemo');
        $entries = $memo->getValue();
        // mixedChat repeats one user prompt and one system note four times
        // each: two settled keys. Its assistant, tool and diff rows stay
        // rebuilt every frame.
        self::assertCount(2, $entries);
        $kinds = array_map(static fn(string $key): string => explode(':', $key)[0], array_keys($entries));
        sort($kinds);
        self::assertSame(['0', '2'], $kinds, 'only the user and system kinds appear');
        self::assertSame($cold, Renderer::render($chat), 'a warm mixed frame is byte-identical');
        self::assertCount(2, $memo->getValue(), 'a warm frame never grew the memo with tool rows');
    }

    public function testARepeatedPlainRowIsServedFromTheOneEntry(): void
    {
        $chat = (new Chat(history: [
            Message::user('same prompt'),
            Message::system('same note'),
            Message::user('same prompt'),
            Message::system('same note'),
        ]))->withSize(120, 40);

        Renderer::render($chat);
        $memo = new ReflectionProperty(Renderer::class, 'historyBlockMemo');
        $entries = $memo->getValue();
        self::assertCount(2, $entries, 'identical repeats share one entry each');

        $keys = array_keys($entries);
        $entries[$keys[0]] = 'PLAIN-A';
        $entries[$keys[1]] = 'PLAIN-B';
        $memo->setValue(null, $entries);
        // The block cache sits above this memo; without it the next frame reads the memo.
        self::dropBlockCache();

        $warm = Renderer::render($chat);
        self::assertSame(2, substr_count($warm, 'PLAIN-A'), 'both repeats are served from the one entry');
        self::assertSame(2, substr_count($warm, 'PLAIN-B'));
        self::assertCount(2, $memo->getValue());
    }

    public function testThePlainMemoStaysBounded(): void
    {
        $cap = (new ReflectionClassConstant(Renderer::class, 'MARKDOWN_MEMO_MAX'))->getValue();
        $block = new ReflectionMethod(Renderer::class, 'settledHistoryBlock');
        $theme = Theme::byName('dark');
        $memo = new ReflectionProperty(Renderer::class, 'historyBlockMemo');

        // Warm the theme reference first, so the injected junk is not emptied
        // by the guard on the next call.
        $block->invoke(null, 2, Message::system('warm the theme ref'), $theme, 120, false);
        $junk = [];
        for ($i = 0; $i < $cap; $i++) {
            $junk['junk-' . $i] = 'x';
        }
        $memo->setValue(null, $junk);

        $block->invoke(null, 2, Message::system('one past the cap'), $theme, 120, false);
        self::assertCount($cap, $memo->getValue(), 'storing past the bound evicts least-recently-used first');
        self::assertArrayNotHasKey('junk-0', $memo->getValue(), 'the oldest entry made room');
    }

    public function testThePlainArmsReadNothingLive(): void
    {
        // Structural census behind the narrow-memo claim: the settled helper's
        // own body must never read live context state. The ambient reads it
        // DOES make (Lang::t, T::locale, the attachment digest) are all
        // pinned into the key.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Renderer.php');
        $start = strpos($source, 'private static function settledHistoryBlock(');
        self::assertIsInt($start);
        $body = substr($source, $start, (int) strpos($source, "\n    }\n", $start) - $start);
        foreach (['getenv', 'ScreenReaderMode', '$expanded', '$frame', '$ledger', '$agents', '$images', '$mosaic', 'UiSettings'] as $live) {
            self::assertStringNotContainsString($live, $body, 'the settled plain arm must stay context-free: ' . $live);
        }
    }

    // =====================================================================
    // Fitted blocks (fitToPane() and FittedBlockMemo)
    // =====================================================================

    public function testFittingBlockByBlockMatchesFittingTheJoinedBody(): void
    {
        // The pieces cover what the memo cannot see in a block's bytes: a
        // style left open into the next block, an escape cut off at the end of
        // a block, over-wide rows, and over-wide rows that carry the head of a
        // tool row painted by ANOTHER block.
        $head = "\x1b[3mBash ls -la\x1b[23m";
        $other = "\x1b[3mRead x.php\x1b[23m";
        $wide = str_repeat('wide words for wrapping ', 6);
        $pieces = [
            'plain text',
            '',
            "\x1b[1mbold opens and stays open",
            "\x1b[0m reset",
            $head . ' ' . $wide,
            $other . ' ' . $wide,
            'quoted ' . $head . ' inside ' . $wide,
            $wide,
            "\x1b]8;;https://example.com/x\x1b\\link " . $wide,
            "\x1b[3mitalic \x1b[",
            '31mred finished on the next row',
            "文字 \x1b[7mreverse " . $wide,
        ];
        // The reference is the whole body as ONE block that is never
        // memoized: the algorithm as it was before blocks were fitted apart.
        $fit = new ReflectionMethod(Renderer::class, 'fitToPane');
        $headSets = [[], [$head], [$head, $other], [$other], ['wide words']];

        mt_srand(10010);
        $blockSets = [];
        for ($set = 0; $set < 12; $set++) {
            $blocks = [];
            $n = mt_rand(1, 8);
            for ($b = 0; $b < $n; $b++) {
                $rows = [];
                $m = mt_rand(1, 4);
                for ($r = 0; $r < $m; $r++) {
                    $rows[] = $pieces[mt_rand(0, count($pieces) - 1)];
                }
                $blocks[] = implode("\n", $rows);
            }
            $blockSets[] = $blocks;
        }
        // The same blocks again and again under changing heads: most frames
        // read the memo filled by an earlier one.
        foreach ([40, 40, 72] as $width) {
            foreach ($headSets as $heads) {
                foreach ($blockSets as $i => $blocks) {
                    $frame = RenderFrame::new();
                    foreach ($heads as $h) {
                        $frame->recordToolRowHead($h);
                    }
                    $expected = $fit->invoke(null, [implode("\n\n", $blocks)], $width, $frame);
                    $settled = mt_rand(0, count($blocks));
                    self::assertSame(
                        $expected,
                        $fit->invoke(null, $blocks, $width, $frame, $settled),
                        "set {$i}, width {$width}, heads " . count($heads),
                    );
                }
            }
        }
        self::assertGreaterThan(0, self::fittedMemo()->count(), 'blocks that start in the default state were kept');
    }

    public function testAToolRowHeadIsReCheckedAfterTheHeadRegistryResets(): void
    {
        $head = "\x1b[3mBash ls\x1b[23m";
        $block = $head . ' ' . str_repeat('x', 80);
        // The reference is the whole body as ONE block that is never
        // memoized: the algorithm as it was before blocks were fitted apart.
        $fit = new ReflectionMethod(Renderer::class, 'fitToPane');

        $withHead = RenderFrame::new();
        $withHead->recordToolRowHead($head);
        $cut = $fit->invoke(null, [$block], 40, $withHead, 1);
        self::assertSame($fit->invoke(null, [$block], 40, $withHead), $cut);

        // More distinct heads than the registry keeps, then a frame with only
        // a few: the registry starts over and renumbers every head.
        $crowd = RenderFrame::new();
        for ($i = 0; $i < 5000; $i++) {
            $crowd->recordToolRowHead('head-' . $i);
        }
        $fit->invoke(null, ['unrelated'], 40, $crowd, 1);
        $without = RenderFrame::new();
        $without->recordToolRowHead('head-1');
        $wrapped = $fit->invoke(null, [$block], 40, $without, 1);
        self::assertSame($fit->invoke(null, [$block], 40, $without), $wrapped);
        self::assertNotSame($cut, $wrapped, 'without its head the row wraps instead of being cut');

        self::assertSame($cut, $fit->invoke(null, [$block], 40, $withHead, 1));
    }

    public function testAWarmFrameFitsNoSettledBlockAgain(): void
    {
        $chat = self::markdownChat(40);
        $frame = Renderer::render($chat);
        $memo = self::fittedMemo();
        self::assertGreaterThan(0, $memo->count());

        // Poisoned: a block fitted again instead of read back would show its
        // real rows, not the marker.
        $entries = new ReflectionProperty(FittedBlockMemo::class, 'entries');
        $poisoned = [];
        foreach ($entries->getValue($memo) as $key => $entry) {
            $entry['fitted'] = new FittedBlock('FIT-HIT', 1, $entry['fitted']->exit);
            $poisoned[$key] = $entry;
        }
        $entries->setValue($memo, $poisoned);
        // The block cache's layout sits above this memo; without it the next
        // frame walks every block and reads the memo.
        self::dropBlockCache();

        $warm = Renderer::render($chat);
        self::assertStringContainsString('FIT-HIT', $warm);
        self::assertStringNotContainsString('Answer 39', $warm);
        self::assertNotSame($frame, $warm);
    }

    public function testTheFittedMemoReportsWhatItKeeps(): void
    {
        $memo = new FittedBlockMemo();
        $memo->beginFrame(['HEAD']);
        self::assertSame([], $memo->headMatches('no head here'));
        $matches = $memo->headMatches('row with HEAD in it');
        self::assertSame([0], $matches);
        self::assertTrue($memo->live($matches));
        self::assertFalse($memo->live([]));
        self::assertNull($memo->lookup('block', 10));

        $fitted = new FittedBlock("a\nb", 2, SgrState::initial());
        $memo->store('block', 10, $fitted, [['row with HEAD in it', $matches]]);
        self::assertSame($fitted, $memo->lookup('block', 10));
        self::assertNull($memo->lookup('block', 11), 'the width is part of the key');
        self::assertSame(1, $memo->count());
        self::assertGreaterThan(strlen("a\nb"), $memo->bytes());

        // The head is gone from the next frame, so the row would now wrap
        // rather than be cut: the entry no longer holds and is dropped.
        $memo->beginFrame(['OTHER']);
        self::assertNull($memo->lookup('block', 10));
        self::assertSame(0, $memo->count());
        self::assertSame(0, $memo->bytes());
    }

    public function testTheFittedMemoIsBoundedByCount(): void
    {
        $memo = new FittedBlockMemo();
        $memo->beginFrame([]);
        $state = SgrState::initial();
        for ($i = 0; $i < FittedBlockMemo::MAX_ENTRIES + 10; $i++) {
            $memo->store('block ' . $i, 40, new FittedBlock('fitted ' . $i, 1, $state), []);
        }
        self::assertSame(FittedBlockMemo::MAX_ENTRIES, $memo->count());
        self::assertNull($memo->lookup('block 0', 40), 'the least recently used entry made room');
        self::assertNotNull($memo->lookup('block ' . (FittedBlockMemo::MAX_ENTRIES + 9), 40));
    }

    public function testTheFittedMemoIsBoundedByBytes(): void
    {
        $memo = new FittedBlockMemo();
        $memo->beginFrame([]);
        $state = SgrState::initial();
        $third = intdiv(FittedBlockMemo::MAX_BYTES, 3);
        for ($i = 0; $i < 4; $i++) {
            $memo->store('block ' . $i, 40, new FittedBlock(str_repeat('x', $third), 1, $state), []);
            self::assertLessThanOrEqual(FittedBlockMemo::MAX_BYTES, $memo->bytes());
        }
        self::assertNull($memo->lookup('block 0', 40), 'the oldest entry was evicted for bytes');
        self::assertNotNull($memo->lookup('block 3', 40));

        // One block larger than half the budget is never kept.
        $memo->store('huge', 40, new FittedBlock(str_repeat('x', (FittedBlockMemo::MAX_BYTES >> 1) + 1), 1, $state), []);
        self::assertNull($memo->lookup('huge', 40));
    }

    // =====================================================================
    // Windowed transcript (blocks above the viewport are not rendered)
    // =====================================================================

    /** @return iterable<string, array{0: string, 1: int, 2: bool}> */
    public static function windowProvider(): iterable
    {
        foreach (['dark', 'light', 'dracula', 'ansi'] as $theme) {
            foreach ([24, 40, 120] as $cols) {
                yield "{$theme} {$cols} collapsed" => [$theme, $cols, false];
                yield "{$theme} {$cols} expanded" => [$theme, $cols, true];
            }
        }
    }

    /**
     * The window guard paints every frame twice, windowed and whole, and
     * throws when the bytes, the picture layer, the click zones, the scroll
     * ceiling or the selectable text differ. The fixture has pictures above
     * and inside the window (their marker ids are handed out in order), a
     * compaction boundary, and is painted at every scroll offset that
     * matters: pinned to the bottom, a little up, near and at the top, and
     * past it.
     *
     * @dataProvider windowProvider
     */
    public function testAWindowedFrameIsByteIdenticalToTheWholeRender(string $theme, int $cols, bool $expand): void
    {
        $chat = self::windowChat($cols)->withThemeName($theme);
        if ($expand) {
            $chat = $chat->toggleToolOutput('t1')->toggleToolOutput('t3');
        }
        Renderer::setTranscriptWindowCheck(true);

        $whole = self::wholeFrame($chat);
        $top = Renderer::maxScrollOffset();
        self::assertGreaterThan(100, $top, 'the fixture overflows the viewport by far');

        $windowed = 0;
        foreach ([0, 3, 40, $top - 1, $top, $top + 1, 1_000_000] as $offset) {
            $scrolled = $chat->withScrollOffset($offset);
            $view = Renderer::renderView($scrolled);
            if (Renderer::transcriptWindowStats()['skippedLines'] > 0) {
                $windowed++;
            }
            self::assertSame(self::wholeFrame($scrolled), $view->body, "offset {$offset}");
        }
        self::assertSame($whole, Renderer::render($chat));
        self::assertGreaterThanOrEqual(3, $windowed, 'the window left rows out at the lower offsets');
    }

    /**
     * A kept block is served only while every input its render read still
     * answers the same: each step changes one input, mostly of rows far
     * above the viewport, and the guard compares the frame with the whole
     * render.
     */
    public function testAWindowedFrameFollowsEveryInputOfAKeptBlock(): void
    {
        Renderer::setTranscriptWindowCheck(true);
        $chat = self::windowChat(80);
        Renderer::render($chat);

        $steps = [
            'expand a row above the window' => static fn(Chat $c): Chat => $c->toggleToolOutput('t1'),
            'collapse it again' => static fn(Chat $c): Chat => $c->toggleToolOutput('t1'),
            'open a folded run above the window' => static fn(Chat $c): Chat => $c->toggleToolOutput('group.t1'),
            'expand a row inside it' => static fn(Chat $c): Chat => $c->toggleToolOutput('t1'),
            'theme' => static fn(Chat $c): Chat => $c->withThemeName('dracula'),
            'narrower' => static fn(Chat $c): Chat => $c->withSize(36, 30),
            'shorter' => static fn(Chat $c): Chat => $c->withSize(36, 12),
            'a new thought moves the Ctrl+O target' => static fn(Chat $c): Chat => new Chat(
                history: [...$c->history, Message::assistant('later', reasoning: 'a new thought')],
                rows: 12,
                cols: 36,
            ),
            'scrolled to the top' => static fn(Chat $c): Chat => $c->withScrollOffset(1_000_000),
        ];
        foreach ($steps as $step => $change) {
            $chat = $change($chat);
            Renderer::render($chat);
            Renderer::render($chat);
            self::assertSame(self::wholeFrame($chat), Renderer::render($chat), $step);
        }

        // The row cursor's highlight is a frame input, not chat state.
        foreach ([['t1', 'group.t1'], ['t3'], []] as $keys) {
            Renderer::setFocusedToolRowKeys($keys);
            Renderer::render($chat->withScrollOffset(0));
            self::assertSame(self::wholeFrame($chat->withScrollOffset(0)), Renderer::render($chat->withScrollOffset(0)), 'focus ' . implode(',', $keys));
        }
    }

    /**
     * The two inputs a block can read that live outside the chat's own
     * state: the context ledger's badge, re-asked on every frame, and a
     * delegated run under a Task row, which keeps that row out of the cache.
     */
    public function testAKeptBlockIsCheckedAgainstTheLedgerAndTheLiveRuns(): void
    {
        // A reply between the two calls keeps them out of one folded run.
        $history = [
            Message::user('go'),
            Message::assistant('')->withToolResults([ToolResult::ok('Read', 'body', 'p1')]),
            Message::assistant('between'),
            Message::assistant('')->withToolResults([ToolResult::ok('Task', 'report', 'task1')]),
        ];
        $pruned = ContextLedger::new()->withPrune(new PruneEntry('p1', PruneKind::Output, PruneReason::Done, PruneAuthor::Model, 10));
        $runs = AgentLiveRegistry::new(static fn(): float => 1000.0);
        $runs->apply(new SubAgentActivity('finished', 'run_a', 'explore', '', 2, 'the report', parentCallId: 'task1', stats: ['tools' => 2, 'tokensIn' => 400, 'tokensOut' => 100, 'startedAt' => 990.0], outcome: 'complete'));
        $cache = new TranscriptBlockCache();

        foreach ([[null, null], [$pruned, null], [null, null], [$pruned, $runs], [null, $runs], [null, null]] as $i => [$ledger, $agents]) {
            $kept = self::historyBlocks($history, $ledger, $agents, $cache);
            self::assertSame(self::historyBlocks($history, $ledger, $agents, null), $kept, "step {$i}");
            self::assertSame($ledger !== null, str_contains($kept[1], '⊟'), "step {$i}: the badge follows the ledger");
        }
        $agents = AgentLiveRegistry::new(static fn(): float => 1000.0);
        self::historyBlocks($history, null, $agents, $cache);
        self::assertNotNull($cache->get($history[3], 't'), 'a Task row with no run under it is kept');
        self::historyBlocks($history, null, $runs, $cache);
        $settled = $cache->get($history[3], 't');
        self::assertNotNull($settled, 'a Task row whose run has settled is kept, keyed on the run state');

        // The settled row is served while the run's state stands, whatever
        // the registry's clock does, and painted again when a run moves.
        $runs->advance();
        self::historyBlocks($history, null, $runs, $cache);
        self::assertSame($settled, $cache->get($history[3], 't'), 'a clock tick serves the kept row');
        $runs->apply(new SubAgentActivity('started', 'run_b', 'explore', '', 0, '', parentCallId: 'task1', stats: ['startedAt' => 999.0]));
        $moved = self::historyBlocks($history, null, $runs, $cache);
        self::assertNotSame($settled, $cache->get($history[3], 't'), 'a new run under the call paints the row again');
        self::assertSame(self::historyBlocks($history, null, $runs, null), $moved);
    }

    /**
     * A finished run with no finish time would be timed from the registry's
     * clock, so a row drawing it cannot be kept; unfinished runs are not
     * drawn on a settled row at all, so they never make it volatile.
     */
    public function testASettledRunTimedFromTheClockIsNotKept(): void
    {
        $runs = AgentLiveRegistry::new(static fn(): float => 1000.0);
        $runs->apply(new SubAgentActivity('started', 'run_a', 'explore', '', 1, '', parentCallId: 'task1', stats: ['startedAt' => 990.0]));
        $running = $runs->get('run_a');
        self::assertNotNull($running);
        $unstamped = (new ReflectionMethod($running, 'mutate'))->invoke($running, ['status' => \SugarCraft\Code\Agents\Live\AgentLiveState::STATUS_FINISHED, 'finishedAt' => null]);
        $clock = new ReflectionMethod(Renderer::class, 'settledRunsReadTheClock');

        self::assertFalse($clock->invoke(null, [$running], null), 'an unfinished run is not drawn on a settled row');
        self::assertTrue($clock->invoke(null, [$unstamped], null));
        self::assertFalse($clock->invoke(null, [$unstamped], 3.0), "the row's own duration times its only run");
        self::assertTrue($clock->invoke(null, [$unstamped, $running], 3.0), 'two runs are each timed by their state');

        $history = [Message::user('go'), Message::assistant('')->withToolResults([ToolResult::ok('Task', 'report', 'task1')])];
        $cache = new TranscriptBlockCache();
        self::historyBlocks($history, null, $runs, $cache);
        self::assertNotNull($cache->get($history[1], 't'), 'a run still going is not drawn on the settled row, so the row is kept');
    }

    /**
     * The point of the window: a frame of a long session does no more work
     * than a frame of a short one. A warm frame visits no block at all; a
     * frame with a running call at the end visits only that row; a frame
     * that appends a row visits the new row and the run it joins. Work
     * counters, not milliseconds (blocks visited, blocks fitted again, rows
     * the click-zone search read), plus a whole-frame comparison of the rows
     * the window skips: a bound the counters can prove where milliseconds
     * flaked under co-shard load.
     */
    public function testAWarmWindowedFrameDoesTheSameWorkAtAnySessionLength(): void
    {
        // The guard paints each frame whole as well, which would swamp the
        // counters this test reads.
        Renderer::setTranscriptWindowCheck(false);
        $work = static function (Chat $chat, ?Chat $next = null): array {
            Renderer::render($chat);
            Renderer::render($next ?? $chat);
            $stats = Renderer::transcriptWindowStats();

            return $stats + ['work' => $stats['visited'] + $stats['refitted'] + $stats['scannedRows']];
        };
        $stats = [];
        foreach ([200, 4000] as $rows) {
            foreach (['long' => self::longChat($rows), 'tools' => self::toolChat($rows)] as $kind => $chat) {
                $stats["{$kind} warm"][$rows] = $work($chat);
                $with = static fn(array $tail): Chat => (new Chat(history: [...$chat->history, ...$tail]))->withSize(240, 60);
                $running = $with([Message::toolRunning(new ToolCall('Bash', ['command' => 'sleep 9'], 'run1'))]);
                $stats["{$kind} running"][$rows] = $work($running);
                $stats["{$kind} append"][$rows] = $work($chat, $with([Message::assistant('a fresh reply')]));
                $stats["{$kind} settle"][$rows] = $work($running, $with([Message::assistant('')->withToolResults([ToolResult::ok('Bash', 'done', 'run1')])]));
            }
        }

        foreach ($stats as $frame => [200 => $short, 4000 => $long]) {
            self::assertSame(0, $long['rendered'] - $short['rendered'], "{$frame}: the same blocks are painted");
            self::assertLessThanOrEqual(2 * max(1, $short['work']), $long['work'], "{$frame}: " . json_encode([$short, $long]));
            self::assertGreaterThan(10 * $short['skippedLines'], $long['skippedLines'], "{$frame}: rows above the window are left out");
            self::assertLessThanOrEqual(2 * $short['windowLines'], $long['windowLines'], "{$frame}: the window is as tall at 4,000 rows as at 200");
            self::assertGreaterThan(0.9 * $long['blocks'], $long['reused'], "{$frame}: the blocks above are taken from the last frame");
        }
        self::assertSame(0, $stats['long warm'][4000]['visited'], 'a warm frame visits no block');

        // MEASURED on the 8.3 dev host at 240x60: the whole-frame pass lays
        // 9,066 body rows and skips none; the warm windowed frame reads 122
        // and skips 8,944. A screen of rows read against the whole session,
        // counted - bounded by construction at any runner load, where the
        // millisecond version of this comparison raced and flaked.
        $chat = self::longChat(4000);
        $rows = static function (bool $window) use ($chat): array {
            Renderer::setTranscriptWindow($window);
            Renderer::render($chat);

            return Renderer::transcriptWindowStats();
        };
        $whole = $rows(false);
        $windowed = $rows(true);
        self::assertSame(0, $whole['skippedLines'], 'the whole-frame pass skipped rows it must paint itself');
        self::assertGreaterThan(0, $windowed['windowLines'], 'the windowed frame read no rows at all');
        self::assertGreaterThan(0, $windowed['skippedLines'], 'the windowed frame skipped none of the transcript');
        self::assertGreaterThan(
            10 * $windowed['windowLines'],
            $whole['windowLines'],
            'windowing does not bound the frame to a screen of rows',
        );
        Renderer::setTranscriptWindow(true);
    }

    /**
     * The band's width moves and comes back all day (the live-agent column
     * opens and closes, a pane docks and undocks, a divider is dragged back),
     * and each move used to refit the whole session. A width seen lately
     * keeps its layout: coming back to it visits and refits no block, and a
     * row appended meanwhile is the only work. The window guard checks every
     * frame against the whole render, so the kept layout cannot drift.
     */
    public function testAWidthSeenLatelyRefitsNoBlockWhenTheBandComesBack(): void
    {
        Renderer::setTranscriptWindowCheck(true);
        $chat = self::longChat(400);
        $at = static function (Chat $chat, int $cols): array {
            Renderer::render($chat->withSize($cols, 60));

            return Renderer::transcriptWindowStats();
        };

        $at($chat, 240);
        $narrow = $at($chat, 200);
        self::assertGreaterThan(100, $narrow['visited'], 'a width never seen walks every block');
        $back = $at($chat, 240);
        self::assertSame([0, 0, 0], [$back['visited'], $back['refitted'], $back['rendered']], 'back to a width seen lately: nothing is visited, fitted or painted');

        $grown = (new Chat(history: [...$chat->history, Message::assistant('a reply that landed while narrow')]))->withSize(240, 60);
        $at($grown, 200);
        $back = $at($grown, 240);
        self::assertSame(1, $back['visited'], 'only the row that landed meanwhile is new to the wide layout');
        self::assertLessThanOrEqual(1, $back['refitted']);

        foreach ([200, 180, 160] as $cols) {
            $at($grown, $cols);
        }
        self::assertGreaterThan(100, $at($grown, 240)['visited'], 'a width pushed out by ' . TranscriptBlockCache::LAYOUTS_KEPT . ' others is walked afresh');
    }

    /**
     * The click-zone search is global: a label missing from its own block
     * runs on into later blocks, and the zones after it start where the last
     * claim left off, possibly above their own block. Here two rows share a
     * call key (no id, the same tool), so the second records no zone and its
     * row, identical to the first, is claimed by the next zone with the same
     * label, which sits in the window far below. And at a narrow width the
     * heads are cut, so their labels are found nowhere. A search that starts
     * at the window claims other rows; the guard compares the zones and the
     * three registries with the whole render at every scroll offset.
     */
    public function testAWindowedFrameClaimsTheRowsAWholeSearchClaims(): void
    {
        Renderer::setTranscriptWindowCheck(true);
        $history = [Message::user('go')];
        $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Read', 'body one')]);
        $history[] = Message::assistant('text between');
        $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Read', 'body two')]);
        for ($i = 0; $i < 60; $i++) {
            $history[] = Message::assistant("filler reply {$i}\n\nmore text");
            if ($i % 7 === 0) {
                $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Grep', "hit {$i}", "g{$i}")->withDescription(str_repeat('a long description ', 6))]);
            }
        }
        $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Read', 'body three', 'r3')]);
        $history[] = Message::assistant('end');

        foreach ([100, 30, 16] as $cols) {
            $chat = (new Chat(history: $history))->withSize($cols, 20);
            foreach ([0, 5, 40, 1_000_000] as $offset) {
                $scrolled = $chat->withScrollOffset($offset);
                Renderer::render($scrolled);
                self::assertSame(self::wholeFrame($scrolled), Renderer::render($scrolled), "{$cols} cols, offset {$offset}");
            }
        }
    }

    /**
     * Each way a frame can change what lies above the window, painted with
     * the guard on after a frame that laid the transcript out: a row
     * appended to the activity run whose summary sits far above, a pending
     * call settling into that run, a new run taking the Ctrl+O group, a
     * ledger badge, a run settling under a Task row, a row cursor and a
     * picture above the window.
     */
    public function testALaidOutFrameFollowsEveryChangeAboveTheWindow(): void
    {
        Renderer::setTranscriptWindowCheck(true);
        $base = self::windowChat(80)->history;
        $run = [
            Message::assistant('')->withToolResults([ToolResult::ok('Read', 'a', 'ra')]),
            Message::assistant('')->withToolResults([ToolResult::ok('Read', 'b', 'rb')]),
        ];
        $pending = Message::toolRunning(new ToolCall('Bash', ['command' => 'make'], 'rc'));
        $settled = Message::assistant('')->withToolResults([ToolResult::ok('Bash', 'built', 'rc')]);
        $task = Message::assistant('')->withToolResults([ToolResult::ok('Task', 'report', 'task9')]);
        // Every Chat below is a new one, and a new one's spinner starts at the
        // time of day. The pending call shows it, so all of them share a clock
        // that stands still.
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, static fn(): float => 1000.0);
        $chat = static fn(array $history): Chat => new Chat(history: $history, rows: 30, cols: 80, expanded: ['img1' => true, 'img2' => true], liveToolEvents: $inbox, mosaic: Mosaic::sixel());
        $ledger = ContextLedger::new()->withPrune(new PruneEntry('t2', PruneKind::Output, PruneReason::Done, PruneAuthor::Model, 10));
        $agents = AgentLiveRegistry::new(static fn(): float => 1000.0);

        $frames = [
            'a run above' => [...$base, ...$run, $task],
            'a call starts in it' => [...$base, ...$run, $pending, $task],
            'the call settles' => [...$base, ...$run, $settled, $task],
            'a reply below' => [...$base, ...$run, $settled, $task, Message::assistant('more')],
            'a new run takes Ctrl+O' => [...$base, ...$run, $settled, $task, Message::assistant('more'), ...$run],
        ];
        foreach ($frames as $step => $history) {
            Renderer::render($chat($history));
            self::assertSame(self::wholeFrame($chat($history)), Renderer::render($chat($history)), $step);
        }

        $history = end($frames);
        foreach ([['t1', 'group.t1'], ['t3'], []] as $keys) {
            Renderer::setFocusedToolRowKeys($keys);
            Renderer::render($chat($history));
            self::assertSame(self::wholeFrame($chat($history)), Renderer::render($chat($history)), 'focus ' . implode(',', $keys));
        }
        Renderer::setFocusedToolRowKeys([]);

        // The ledger and the live runs, through the block renderer the frame
        // uses, against a whole render of the same rows.
        $cache = new TranscriptBlockCache();
        foreach ([[null, null], [$ledger, null], [$ledger, $agents], [null, $agents]] as $i => [$withLedger, $withAgents]) {
            if ($i === 2) {
                $agents->apply(new SubAgentActivity('finished', 'run_t', 'explore', '', 2, 'the report', parentCallId: 'task9', stats: ['tools' => 1, 'startedAt' => 990.0], outcome: 'complete'));
            }
            $kept = self::historyBlocks($history, $withLedger, $withAgents, $cache);
            self::assertSame(self::historyBlocks($history, $withLedger, $withAgents, null), $kept, "ledger/agents step {$i}");
        }
    }

    /**
     * Only the newest of the "N startup warnings" rows is painted, so taking
     * it away brings back an older one, however far up, and the other way
     * round; both may stand inside an activity run.
     */
    public function testAnOlderRowComesBackWhenTheOneThatHidItIsCut(): void
    {
        Renderer::setTranscriptWindowCheck(true);
        $summary = static fn (int $count): Message => Message::notice(\SugarCraft\Code\Support\LaunchWarningSummary::summaryText($count));
        $call = static fn (string $id): Message => Message::assistant('')->withToolResults([ToolResult::ok('Bash', "out {$id}", $id)]);
        $rows = [Message::user('one'), $call('a1'), $call('a2'), $summary(4), $call('a3'), $call('a4'), Message::user('two'), $call('b1'), $summary(7), $call('b2'), Message::assistant('done')];
        $painted = static fn (array $history): string => Renderer::render((new Chat(history: $history))->withSize(100, 40));

        foreach ([11, 8, 11, 9, 7, 9, 4, 11, 3] as $length) {
            $view = $painted(\array_slice($rows, 0, $length));
            self::assertSame($length >= 9, str_contains($view, '7 startup warnings'), "{$length} rows");
            self::assertSame($length >= 4 && $length < 9, str_contains($view, '4 startup warnings'), "{$length} rows");
        }
    }

    /**
     * The incremental zone search against a plain one over many edits: rows
     * appended, rows changed at the end and in the middle, zones appended and
     * dropped, labels that match nothing, repeat, or sit in other rows.
     */
    public function testTheZoneSearchMatchesAPlainSearchAfterEveryEdit(): void
    {
        mt_srand(7);
        $search = new ZoneLabelSearch();
        $agents = new ZoneLabelSearch();
        $rows = [];
        $labels = [];
        $ids = [];
        $sameRows = 0;
        $sameZones = 0;
        for ($step = 0; $step < 300; $step++) {
            $edit = mt_rand(0, 5);
            if ($edit <= 2 || $rows === []) {
                for ($k = mt_rand(1, 6); $k > 0; $k--) {
                    $rows[] = 'row ' . mt_rand(0, 9) . (mt_rand(0, 3) === 0 ? ' L' . mt_rand(0, 4) : '');
                }
                if (mt_rand(0, 1) === 1) {
                    $labels[] = 'L' . mt_rand(0, 5);
                    $ids[] = 'id' . mt_rand(0, 3);
                }
            } elseif ($edit === 3) {
                $at = mt_rand(0, \count($rows) - 1);
                $rows[$at] = 'changed ' . mt_rand(0, 9) . ' L' . mt_rand(0, 5);
                $sameRows = min($sameRows, $at);
            } elseif ($edit === 4 && $labels !== []) {
                array_pop($labels);
                array_pop($ids);
                $sameZones = min($sameZones, \count($labels));
            } else {
                $rows = \array_slice($rows, 0, max(0, \count($rows) - mt_rand(1, 3)));
                $sameRows = min($sameRows, \count($rows));
            }
            $sameRows = min($sameRows, \count($rows));
            $matches = static fn(int $row, string $label): bool => str_contains($rows[$row], $label);
            $search->run($labels, null, $matches, \count($rows), $sameZones, $sameRows);
            $agents->run($labels, $ids, $matches, \count($rows), $sameZones, $sameRows);
            self::assertSame(self::plainZoneSearch($rows, $labels, null), $search->claims(), "step {$step}");
            self::assertSame(self::plainZoneSearch($rows, $labels, $ids), $agents->claims(), "step {$step}, with ids");
            $window = intdiv(\count($rows), 2);
            self::assertSame(array_filter(self::plainZoneSearch($rows, $labels, null), static fn(int $row): bool => $row >= $window, ARRAY_FILTER_USE_KEY), $search->claims($window));
            foreach (self::plainZoneSearch($rows, $labels, null) as $row => $zone) {
                self::assertSame($zone, $search->claimant($row));
            }
            $sameRows = \count($rows);
            $sameZones = \count($labels);
        }

        $search->reset();
        $search->run(['L1'], null, static fn(int $row, string $label): bool => $row === 3, 5, 1, 5);
        self::assertSame([3 => 0], $search->claims(), 'a reset search reads every row again');
        self::assertSame(4, $search->scanned());
        self::assertSame(3, $search->firstChangedClaim());
    }

    /**
     * The status bar's context, pruned and cache readouts each answered by
     * walking the whole history, several times a frame (MEASURED on the 8.3
     * dev host at 160x50 with a ledger: 25 ms of bar per frame at 4,000 rows,
     * 0.14 ms after). Every such walk now goes through {@see HistoryMemo}, so a
     * warm frame computes nothing over the history at any session length. The
     * fixture is the worst case: an anchor whose row left the history (searched
     * to its start), a ledger (its sync walks every row) and no cache carrier.
     */
    public function testAWarmStatusBarWalksNoHistoryAtAnySessionLength(): void
    {
        foreach ([200, 4000] as $rows) {
            $chat = self::statusChat(self::statusHistory($rows), new ContextAnchor(50_000, 100, Message::user('a row long gone')));
            HistoryMemo::forget();
            $before = HistoryMemo::computed();
            $cold = self::statusBar($chat);
            self::assertGreaterThan($before, HistoryMemo::computed(), "{$rows} rows: the cold bar computes its figures");

            $before = HistoryMemo::computed();
            Renderer::render($chat);
            self::assertSame($cold, self::statusBar($chat), "{$rows} rows: the warm bar reads the same");
            self::assertSame($before, HistoryMemo::computed(), "{$rows} rows: a warm frame computes nothing over the history");
        }
    }

    /**
     * The figures are kept per history ARRAY, so every way a history changes
     * hands over a different one: each case's warm bar must read exactly what
     * a bar computed from nothing reads. The cases that keep the row count
     * (a row replaced in place) or the last row are the ones a count-or-tail
     * key would have missed.
     */
    public function testTheStatusBarFollowsEveryChangeToTheHistory(): void
    {
        $history = self::statusHistory(60);
        $anchor = new ContextAnchor(50_000, 100, $history[40]);
        $ledger = ContextLedger::new()->withPrune(new PruneEntry('b3', PruneKind::Output, PruneReason::Done, PruneAuthor::Model, 7_000));
        $base = self::statusChat($history, $anchor, $ledger);
        $billed = Message::assistant('billed', 1_000)->withUsage(Usage::new(9_000, 0.01, 1_000, 200, 3_000, 0));
        $replaced = $history;
        $replaced[10] = Message::user(str_repeat('a much longer prompt ', 4_000));
        $carrier = [...\array_slice($history, 0, 50), $billed, ...\array_slice($history, 51)];
        $cases = [
            'unchanged' => $base,
            'appended' => self::statusChat([...$history, Message::assistant(str_repeat('more ', 8_000))], $anchor, $ledger),
            'replaced in place' => self::statusChat($replaced, $anchor, $ledger),
            'a cache carrier in place' => self::statusChat($carrier, $anchor, $ledger),
            'rewound past the anchor and the pruned row' => self::statusChat(\array_slice($history, 0, 8), $anchor, $ledger),
            'compacted' => self::statusChat([Message::system('summary'), ...\array_slice($history, 45)], $anchor, $ledger),
            'another ledger' => self::statusChat($history, $anchor, ContextLedger::new()),
            'another anchor' => self::statusChat($history, new ContextAnchor(90_000, 100, $history[59]), $ledger),
            'another session' => self::statusChat(self::statusHistory(30), null, null),
        ];

        $bars = [];
        foreach ($cases as $case => $chat) {
            HistoryMemo::forget();
            $cold = self::statusBar($chat);
            HistoryMemo::forget();
            self::statusBar($base);
            self::assertSame($cold, self::statusBar($chat), "{$case}: the bar after the change reads as a cold one");
            $bars[$case] = $cold;
        }
        self::assertCount(\count($cases), array_unique($bars), 'every case moves a figure on the bar: ' . json_encode($bars));
    }

    public function testTheBlockCacheOwnsOneLayout(): void
    {
        $cache = new TranscriptBlockCache();
        $layout = $cache->layout();
        self::assertSame($layout, $cache->layout());
        self::assertNotSame($layout, (new TranscriptBlockCache())->layout(), 'a fresh cache starts from a fresh walk');
        self::assertSame(0, $layout->count());

        $chat = self::longChat(200);
        Renderer::render($chat);
        $layout = self::blockCache()->layout();
        self::assertInstanceOf(TranscriptLayout::class, $layout);
        self::assertTrue($layout->valid);
        self::assertSame(Renderer::transcriptWindowStats()['blocks'], $layout->count());
        $layout->invalidate();
        self::assertFalse($layout->valid);
        Renderer::render($chat);
        self::assertSame($layout->count(), Renderer::transcriptWindowStats()['visited'], 'an invalid layout walks every block');
    }

    public function testAFrameRestoresItsTranscriptRegistries(): void
    {
        $frame = RenderFrame::new();
        $frame->recordToolRowHead('later');
        $frame->recordToolCallZone('z', 'later');
        $frame->restoreTranscriptRegistries(['h1', 'h2'], ['a' => ['id' => 'a', 'label' => 'A']], [['id' => 'run', 'label' => 'R']]);
        self::assertSame(['h1', 'h2'], $frame->toolRowHeads());
        self::assertSame(['a' => ['id' => 'a', 'label' => 'A']], $frame->toolCallZones());
        self::assertSame([['id' => 'run', 'label' => 'R']], $frame->agentLineZones());
        $frame->recordToolCallZone('a', 'again');
        self::assertSame([1, 1], $frame->zoneCounts(), 'a restored zone still wins over a later one');
    }

    public function testTheFittedMemoSkipsAFrameWithTheSameHeads(): void
    {
        $memo = new FittedBlockMemo();
        $memo->beginFrame(['H1', 'H2']);
        $generation = new ReflectionProperty(FittedBlockMemo::class, 'generation');
        $before = $generation->getValue($memo);
        $memo->beginFrame(['H1', 'H2']);
        self::assertSame($before, $generation->getValue($memo));
        $memo->beginFrame(['H2']);
        self::assertSame($before + 1, $generation->getValue($memo));
        self::assertFalse($memo->live($memo->headMatches('row with H1')));
        self::assertTrue((new FittedBlock('x', 1, SgrState::initial(), true))->headSensitive);
    }

    public function testAFrameReplaysTheWritesItCaptured(): void
    {
        $painted = RenderFrame::new();
        $painted->recordToolCallZone('a', 'first a');
        $painted->beginCapture();
        $painted->recordToolRowHead('head');
        $painted->recordToolCallZone('a', 'second a');
        $painted->recordToolCallZone('b', 'b');
        $painted->recordAgentLineZone(['id' => 'run', 'label' => 'line']);
        $writes = $painted->endCapture();
        self::assertCount(4, $writes, 'a write first-wins drops is still captured');

        $replayed = RenderFrame::new();
        $replayed->recordToolCallZone('a', 'first a');
        $replayed->replay($writes);
        self::assertSame($painted->toolRowHeads(), $replayed->toolRowHeads());
        self::assertSame($painted->toolCallZones(), $replayed->toolCallZones());
        self::assertSame($painted->agentLineZones(), $replayed->agentLineZones());
        self::assertSame([2, 1], $replayed->zoneCounts());
        self::assertSame([], $replayed->endCapture(), 'nothing captures until asked');
    }

    /** The frame painted the way every frame was before the window. */
    private static function wholeFrame(Chat $chat): string
    {
        Renderer::setTranscriptWindow(false);
        try {
            return Renderer::render($chat);
        } finally {
            Renderer::setTranscriptWindow(true);
        }
    }

    /**
     * @param list<Message> $history
     * @return list<string>
     */
    private static function historyBlocks(array $history, ?ContextLedger $ledger, ?AgentLiveRegistry $agents, ?TranscriptBlockCache $cache): array
    {
        $marks = null;
        $args = [$history, Theme::dark(), 80, [], new ImageLayer(), null, 30, $agents, $ledger, null, RenderFrame::new(), $cache, &$marks];

        return (new ReflectionMethod(Renderer::class, 'renderHistory'))->invokeArgs(null, $args);
    }

    /**
     * {@see mixedChat()}'s rows several times over, with a picture near the
     * top and one near the bottom and a compaction boundary between them.
     */
    private static function windowChat(int $cols): Chat
    {
        $picture = static function (string $id): Message {
            $gd = imagecreatetruecolor(20, 10);
            imagefilledrectangle($gd, 0, 0, 19, 9, (int) imagecolorallocate($gd, 200, 30, 30 + \strlen($id)));
            ob_start();
            imagepng($gd);

            return Message::assistant('')->withToolResults([new ToolResult(name: 'Doctor', result: 'report', id: $id, imageBytes: (string) ob_get_clean())]);
        };
        $rows = [$picture('img1')];
        for ($i = 0; $i < 3; $i++) {
            foreach (self::mixedChat($cols, 30)->history as $msg) {
                $rows[] = $msg;
            }
            if ($i === 1) {
                $rows[] = Message::notice(Chat::COMPACTION_BOUNDARY);
            }
        }
        $rows[] = $picture('img2');
        $rows[] = Message::assistant('the newest reply');

        return new Chat(history: $rows, rows: 30, cols: $cols, expanded: ['img1' => true, 'img2' => true], mosaic: Mosaic::sixel());
    }

    /** A session of $rows rows of every common kind, at 240x60. */
    private static function longChat(int $rows): Chat
    {
        $history = [];
        for ($i = 0; \count($history) < $rows; $i++) {
            $history[] = Message::user("question {$i} " . str_repeat('lorem ipsum ', 10));
            $history[] = Message::assistant("Answer {$i}\n\n" . self::PARA, reasoning: $i % 3 === 0 ? "thinking {$i}" : null);
            $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Bash', str_repeat("out line {$i}\n", 20), "b{$i}")->withDescription("ls {$i}")]);
            $history[] = Message::assistant('')->withToolResults([ToolResult::ok('Read', str_repeat("file line\n", 40), "r{$i}")]);
            $history[] = Message::system("note {$i}");
        }

        return (new Chat(history: \array_slice($history, 0, $rows)))->withSize(240, 60);
    }

    /** A session of $rows rows, two thirds of them error and diff tool rows, at 240x60. */
    private static function toolChat(int $rows): Chat
    {
        $history = [];
        for ($i = 0; \count($history) < $rows; $i++) {
            $history[] = Message::user("q {$i}");
            $history[] = Message::assistant('')->withToolResults([ToolResult::error('Bash', "boom {$i}\nline two", "e{$i}")]);
            $history[] = Message::assistant('')->withToolResults([new ToolResult(name: 'Edit', result: 'edited', id: "d{$i}", diff: "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n-old {$i}\n+new {$i}\n same\n")]);
            $history[] = Message::assistant("reply {$i}");
        }

        return (new Chat(history: \array_slice($history, 0, $rows)))->withSize(240, 60);
    }

    /**
     * {@see \SugarCraft\Code\Renderer::markToolCalls()}'s search over every row, as row => zone index.
     *
     * @param list<string>      $rows
     * @param list<string>      $labels
     * @param list<string>|null $ids
     * @return array<int, int>
     */
    private static function plainZoneSearch(array $rows, array $labels, ?array $ids): array
    {
        $claims = [];
        $from = 0;
        $claimed = [];
        foreach ($labels as $j => $label) {
            if ($ids !== null && isset($claimed[$ids[$j]])) {
                continue;
            }
            for ($i = $from, $n = \count($rows); $i < $n; $i++) {
                if (str_contains($rows[$i], $label)) {
                    $claims[$i] = $j;
                    $from = $i + 1;
                    if ($ids !== null) {
                        $claimed[$ids[$j]] = true;
                    }

                    break;
                }
            }
        }
        krsort($claims);

        return $claims;
    }

    private static function blockCache(): TranscriptBlockCache
    {
        $cache = (new ReflectionProperty(Renderer::class, 'blockCache'))->getValue();
        self::assertInstanceOf(TranscriptBlockCache::class, $cache);

        return $cache;
    }

    private static function fittedMemo(): FittedBlockMemo
    {
        $memo = (new ReflectionProperty(Renderer::class, 'fittedBlockMemo'))->getValue();
        self::assertInstanceOf(FittedBlockMemo::class, $memo);

        return $memo;
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /** Whether the bootstrap switched the window guard on for the whole run. */
    private static function windowCheckDefault(): bool
    {
        return getenv('CANDY_CODE_TRANSCRIPT_WINDOW_CHECK') === '1';
    }

    /** @return list<Message> rows with tool calls, results and no cache carrier */
    private static function statusHistory(int $rows): array
    {
        $history = [];
        for ($i = 0; \count($history) < $rows; $i++) {
            $history[] = Message::user("go {$i} " . str_repeat('lorem ipsum ', 10), 1_000);
            $history[] = Message::assistant("reply {$i}", 1_000);
            $history[] = Message::assistant('', 1_000)
                ->withToolCalls([new ToolCall('Bash', ['command' => "ls {$i}"], "b{$i}")])
                ->withToolResults([ToolResult::ok('Bash', "line\nline\n", "b{$i}")]);
        }

        return \array_slice($history, 0, $rows);
    }

    /** @param list<Message> $history */
    private static function statusChat(array $history, ?ContextAnchor $anchor, ?ContextLedger $ledger = null): Chat
    {
        $chat = (new Chat(history: $history, contextAnchor: $anchor))->withSize(200, 50);
        if ($ledger !== null) {
            (new ReflectionMethod(Chat::class, 'turnRunner'))->invoke($chat)->saveLedger(null, null, $ledger);
        }

        return $chat;
    }

    /** The bar alone, its cache age read against a fixed clock. */
    private static function statusBar(Chat $chat): string
    {
        return (new ReflectionMethod(Renderer::class, 'renderStatusBar'))->invoke(null, $chat, RenderFrame::new(), 2_000.0);
    }

    private static function clearMemos(): void
    {
        foreach (['markdownMemo' => [], 'markdownMemoTheme' => null, 'streamMemo' => null, 'styleTokenMemo' => [], 'hiddenBodyMemo' => [], 'historyBlockMemo' => [], 'historyBlockMemoTheme' => null, 'fittedBlockMemo' => null, 'blockCache' => null] as $name => $empty) {
            (new ReflectionProperty(Renderer::class, $name))->setValue(null, $empty);
        }
    }

    private static function dropBlockCache(): void
    {
        (new ReflectionProperty(Renderer::class, 'blockCache'))->setValue(null, null);
    }

    private static function markdownChat(int $exchanges): Chat
    {
        $history = [];
        for ($i = 0; $i < $exchanges; $i++) {
            $history[] = Message::user("question {$i}");
            $history[] = Message::assistant("Answer {$i}\n\n" . self::PARA);
        }

        return (new Chat(history: $history))->withSize(120, 40);
    }

    /**
     * Every kind of row the transcript has, repeated so the transcript
     * overflows the viewport and the scroll window matters.
     */
    private static function mixedChat(int $cols, int $rows): Chat
    {
        $wide = str_repeat('a **bold run that spans the wrap** and `code` ', 8);
        $history = [
            Message::user("first \x1b[31mquestion\x1b[0m"),
            Message::assistant("# Title\n\n" . $wide . "\n\n| a | b |\n|---|---|\n| 文字 | 👍🏽 |\n\n> quoted\n\n[link](https://example.com/x)"),
            Message::assistant('reply with a thought', reasoning: "step one\n\nstep two"),
            Message::assistant('')->withToolResults([ToolResult::ok('Bash', str_repeat("out line\n", 30), 't1')->withDescription('ls -la')]),
            Message::assistant('')->withToolResults([ToolResult::error('Read', "no such file\r\nsecond", 't2')]),
            Message::assistant('')->withToolResults([new ToolResult(
                name: 'Edit',
                result: 'edited',
                id: 't3',
                diff: "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n-old\n+new\n same\n",
            )]),
            Message::system('note'),
        ];
        $all = [];
        for ($i = 0; $i < 4; $i++) {
            foreach ($history as $msg) {
                $all[] = $msg;
            }
            $all[] = Message::assistant("Reply {$i}\n\n" . self::PARA);
        }

        return (new Chat(history: $all))->withSize($cols, $rows);
    }

    private static function streamingCorpus(): string
    {
        return "Intro paragraph with **bold** and a [link](https://example.com/a).\n\n"
            . "# First\n\nSome text\nwrapped over lines.\n\n"
            . "```php\n# not a heading inside a fence\n\n# still not\n```\n\n"
            . "## Second\n\n- item one\n- item two\n\n  continued item\n\n"
            . "# After a list\n\n> quote line\n> more\n\n"
            . "# After a quote\n\n| a | b |\n|---|---|\n| 1 | 2 |\n"
            . "| long | many words in **one cell that** do not fit a narrow pane 文字 and `more` besides, so it wraps |\n\n"
            . "<div>\n\n# inside html?\n\n</div>\n\n"
            . "# CJK 文字\n\n文字文字文字 " . str_repeat('word ', 30) . "\n\n"
            . "    indented code\n\n# Refs\n\nSee [the ref] and ![an image][ref] and [missing].\n\n"
            . "```\nfenced\n```\n## Glued under a fence\n\n[the ref]: https://example.com/r\n[REF]: https://example.com/i\n\n"
            . "# Last\n\n~~~\nfence ~~~ with tildes\n~~~\n\nTail text";
    }

    private static function streamingTurn(string $partial, Theme $theme, int $width): string
    {
        return (new ReflectionMethod(Renderer::class, 'renderStreamingTurn'))->invoke(null, $partial, $theme, $width);
    }

    /** What renderStreamingTurn() produced before 15b-10: one whole render per frame. */
    private static function wholeStreamingRender(string $partial, Theme $theme, int $width): string
    {
        $label = \SugarCraft\Style\Style::new()->foreground($theme->assistantLabel)->bold()->render('assistant');
        $raw = Sanitize::stripZoneSentinels($partial);

        try {
            $body = rtrim((new Markdown($theme->markdown, wrapWidth: $width, tableColumnWrap: true))->render($raw));
        } catch (\Throwable) {
            // A partial cut inside a UTF-8 sequence: CommonMark rejects it.
            $body = (new ReflectionMethod(Renderer::class, 'untrusted'))->invoke(null, $raw);
        }

        return $label . "\n" . $body;
    }

    /**
     * {@see Renderer::balanceSgr()} as it was before 15b-10.
     *
     * @param list<string> $rows
     * @return list<string>
     */
    private static function referenceBalanceSgr(array $rows): array
    {
        $parser = new Parser();
        $state = SgrState::initial();
        $out = [];
        foreach ($rows as $row) {
            $prefix = $state->rowOpen();
            foreach ($parser->parse($row) as $token) {
                $state->apply($token);
            }
            $out[] = $prefix . $row . $state->rowClose();
        }

        return $out;
    }
}
