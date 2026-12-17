<?php

declare(strict_types=1);

namespace SugarCraft\MdView\Tests;

use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Parser\MarkdownParser;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Core\I18n\T;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;
use SugarCraft\MdView\MdViewModel;
use SugarCraft\MdView\ReloadTickMsg;
use SugarCraft\MdView\RenderCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * candy-mdview-STEP-03 (finding 003): the whole-document render memo.
 *
 * Before this step every resize reflow and every watch reload re-parsed the
 * document from scratch with zero memo. The memo keys on the seat's triple
 * (renderer identity = theme + construction flags, width, sha256(content))
 * and sits ON TOP of the STEP-02 budget seam: boundedOutput runs INSIDE
 * memoizedRender, so the cached bytes ARE the bounded bytes.
 *
 * The hit/miss arms are proven with a real parse counter, not timing: a
 * listener on DocumentPreParsedEvent rides the shared ParserBundle, so it
 * sees every parse the renderer family performs — a memo hit must leave the
 * counter untouched.
 */
final class RenderMemoTest extends TestCase
{
    /** @var array<string,string|false> env as found before setUp cleared it */
    private array $savedEnv = [];

    /** @var array<string,string|null> $_SERVER config layers as found */
    private array $savedServer = [];

    private string $savedLocale = 'en';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR', 'TERM', 'COLORTERM',
            'MDVIEW_THEME', 'MDVIEW_WIDTH', 'MDVIEW_PAGER', 'MDVIEW_CONFIG'] as $key) {
            $this->savedEnv[$key]    = getenv($key);
            $this->savedServer[$key] = isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
            putenv($key);
            unset($_SERVER[$key]);
        }
        putenv('MDVIEW_CONFIG=');
        $_SERVER['MDVIEW_CONFIG'] = '';

        $this->savedLocale = T::locale();
        T::setLocale('en');

        // The memo is a process-wide static; every count in this file is
        // exact only from a cleared start.
        $this->clearMemo();
    }

    protected function tearDown(): void
    {
        $this->clearMemo();
        T::setLocale($this->savedLocale);
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        foreach ($this->savedServer as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
        RenderCommand::setColorProbeCallback(null);
        RenderCommand::setTerminalCheckCallback(null);
        RenderCommand::setStdinTtyCallback(null);
        RenderCommand::setPagerDevTtyCallback(null);
        parent::tearDown();
    }

    // --- memo seams ---------------------------------------------------------

    /** @return array<string, array{rendered: string, renderer: Renderer}> */
    private function memo(): array
    {
        return (new ReflectionClass(RenderCommand::class))->getStaticPropertyValue('renderMemo');
    }

    private function clearMemo(): void
    {
        (new ReflectionClass(RenderCommand::class))->setStaticPropertyValue('renderMemo', []);
    }

    /**
     * @param non-empty-string $method
     *
     * @return mixed the static method's return value
     */
    private function invokeStatic(string $method, array $args = []): mixed
    {
        $ref = new ReflectionMethod(RenderCommand::class, $method);
        $ref->setAccessible(true);
        return $ref->invoke(null, ...$args);
    }

    private function memoizedRender(Renderer $renderer, ?int $width, string $raw): string
    {
        return (string) $this->invokeStatic('memoizedRender', [$renderer, $width, $raw]);
    }

    /** The construction execute() pins: plain theme, no wrap, sanitize on, no links. */
    private function baseRenderer(?Theme $theme = null): Renderer
    {
        return (new Renderer($theme ?? Theme::plain()))
            ->withWordWrap(null)
            ->withRawControlChars(false)
            ->withHyperlinks(false);
    }

    /**
     * Count real parses on $renderer's shared ParserBundle: the listener
     * rides the Environment the bundle builds once per family, so derived
     * (withWordWrap) instances count on the same meter.
     *
     * @return \Closure():int current parse count
     */
    private function attachParseCounter(Renderer $renderer): \Closure
    {
        $parserMethod = new ReflectionMethod(Renderer::class, 'parser');
        $parserMethod->setAccessible(true);
        $parser = $parserMethod->invoke($renderer);

        $envProperty = new ReflectionProperty(MarkdownParser::class, 'environment');
        $envProperty->setAccessible(true);
        $environment = $envProperty->getValue($parser);

        $count = 0;
        $environment->addEventListener(DocumentPreParsedEvent::class, static function () use (&$count): void {
            $count++;
        });

        // An arrow fn would snapshot $count by value at creation — this
        // reader must ride the SAME reference the listener increments.
        return static function () use (&$count): int {
            return $count;
        };
    }

    // --- the hit arm: identical triple costs zero extra parses --------------

    public function testSecondIdenticalRenderIsAMemoHitWithZeroExtraParses(): void
    {
        $renderer = $this->baseRenderer();
        $parses   = $this->attachParseCounter($renderer);
        $doc      = "# Memo\n\nA **bold** body and a [link](http://example.com/x).\n";

        $first = $this->memoizedRender($renderer, null, $doc);
        $this->assertSame(1, $parses(), 'the first render parses once');
        $this->assertCount(1, $this->memo());

        $second = $this->memoizedRender($renderer, null, $doc);
        $this->assertSame($first, $second, 'a memo hit must return identical bytes');
        $this->assertSame(1, $parses(), 'the hit arm must NOT re-invoke the parse');
        $this->assertCount(1, $this->memo(), 'a hit must not mint a second entry');
    }

    // --- the three miss arms: any key component change re-renders -----------

    public function testContentChangeMissesAndReRenders(): void
    {
        $renderer = $this->baseRenderer();
        $parses   = $this->attachParseCounter($renderer);
        $docA     = "# A\n\nfirst document\n";
        $docB     = "# B\n\nsecond document\n";

        $this->memoizedRender($renderer, null, $docA);
        $renderedB = $this->memoizedRender($renderer, null, $docB);
        $this->assertSame(2, $parses(), 'a content change must MISS and re-render');
        $this->assertStringContainsString('second document', $renderedB);

        $this->memoizedRender($renderer, null, $docA);
        $this->assertSame(2, $parses(), 'the original content is still the first entry — a hit');
        $this->assertCount(2, $this->memo());
    }

    public function testWidthChangeMissesAndReRenders(): void
    {
        // The CRITICAL over-cache class: a memo that ignores the width
        // dimension would hand a 40-column reflow the no-wrap bytes.
        $renderer = $this->baseRenderer();
        $parses   = $this->attachParseCounter($renderer);
        $doc      = "# Wide\n\n" . str_repeat('lorem ipsum dolor sit amet ', 20) . "\n";

        $unwrapped = $this->memoizedRender($renderer, null, $doc);
        $wrapped   = $this->memoizedRender($renderer, 40, $doc);
        $this->assertSame(2, $parses(), 'a width change must MISS and re-render');
        $this->assertNotSame($unwrapped, $wrapped, 'the two widths must not share bytes');
        $this->assertGreaterThan(substr_count($unwrapped, "\n"), substr_count($wrapped, "\n"), 'the 40-column render must actually wrap');

        $this->memoizedRender($renderer, null, $doc);
        $this->memoizedRender($renderer, 40, $doc);
        $this->assertSame(2, $parses(), 'both widths are memoised independently — repeat calls hit');
        $this->assertCount(2, $this->memo());

        $keys = array_keys($this->memo());
        $this->assertCount(2, $keys);
        $hash = hash('sha256', $doc);
        foreach ($keys as $key) {
            $this->assertStringEndsWith($hash, $key, 'every key carries the content hash');
        }
        $this->assertMatchesRegularExpression('/:off:/', $keys[0], 'the no-wrap leg spells "off" in the key');
        $this->assertMatchesRegularExpression('/:40:/', $keys[1], 'the width leg is a real key component');
    }

    public function testThemeChangeMissesAndReRenders(): void
    {
        // Theme rides the renderer instance identity: plain and ascii are
        // distinct memoised stock objects, so their ids differ and the key
        // differs — the theme dimension is carried without a separate leg.
        $plain = $this->baseRenderer(Theme::plain());
        $ascii = $this->baseRenderer(Theme::ascii());
        $countPlain = $this->attachParseCounter($plain);
        $countAscii = $this->attachParseCounter($ascii);
        $doc = "# Theme\n\n**bold** body text\n";

        $plainBytes = $this->memoizedRender($plain, null, $doc);
        $asciiBytes = $this->memoizedRender($ascii, null, $doc);
        $this->assertSame(1, $countPlain(), 'the plain theme parsed once');
        $this->assertSame(1, $countAscii(), 'the ascii theme is a MISS — its own parse');
        $this->assertNotSame($plainBytes, $asciiBytes, 'the themes must not share bytes');

        $this->memoizedRender($plain, null, $doc);
        $this->assertSame(1, $countPlain(), 'the plain theme re-render hits its own entry');
        $this->assertCount(2, $this->memo());
    }

    // --- the budget seam sits INSIDE the memo (prereq chain law) ------------

    public function testBoundedBytesAreWhatGetsCachedAndAHitNeverReGates(): void
    {
        // A cached raw render that then got re-truncated, or a cached
        // truncated render keyed as if raw, are both defects: the entry must
        // equal the bounded seam's output, and a hit must not re-run it.
        $renderer = $this->baseRenderer();
        $parses   = $this->attachParseCounter($renderer);
        $ceiling  = (new ReflectionClass(RenderCommand::class))->getConstant('MAX_OUTPUT_BYTES');
        $this->assertIsInt($ceiling);

        $raw = str_repeat('a', $ceiling + 1_000_000) . "\n";

        $first = $this->memoizedRender($renderer, null, $raw);
        $this->assertSame(1, $parses(), 'the crossing document parsed once');
        $this->assertStringStartsWith(str_repeat('a', $ceiling), $first);
        $this->assertSame(1, substr_count($first, 'output exceeds'), 'truncated + announced exactly once');

        $entry = $this->memo();
        $this->assertCount(1, $entry);
        $stored = reset($entry);
        $this->assertSame($first, $stored['rendered'], 'the cache stores the BOUNDED bytes, not the raw render');

        $second = $this->memoizedRender($renderer, null, $raw);
        $this->assertSame($first, $second, 'the hit returns the identical bounded bytes');
        $this->assertSame(1, substr_count($second, 'output exceeds'), 'a hit must never re-gate: no second announcement');
        $this->assertSame(1, $parses(), 'the hit costs no parse');
    }

    // --- the LRU bound: documented eviction rule, pinned ---------------------

    public function testLruEvictsTheOldestEntryBeyondTheCapAndAHitRefreshesRecency(): void
    {
        $limit = (new ReflectionClass(RenderCommand::class))->getConstant('RENDER_MEMO_LIMIT');
        $this->assertIsInt($limit);

        $renderer = $this->baseRenderer();
        $parses   = $this->attachParseCounter($renderer);

        $docs = [];
        for ($i = 1; $i <= $limit + 2; $i++) {
            $docs[$i] = "# Doc $i\n\nbody number $i\n";
        }

        // Fill past the cap: docs 1..limit, then limit+1 evicts doc 1.
        for ($i = 1; $i <= $limit; $i++) {
            $this->memoizedRender($renderer, null, $docs[$i]);
        }
        $this->assertCount($limit, $this->memo());
        $this->memoizedRender($renderer, null, $docs[$limit + 1]);
        $this->assertCount($limit, $this->memo(), 'the memo never grows past the cap');
        $this->assertSame($limit + 1, $parses(), 'doc 1 was evicted; every other doc is still an entry');

        // Touching doc 2 refreshes its recency, so the NEXT eviction takes
        // doc 3 (the new oldest), not doc 2.
        $this->memoizedRender($renderer, null, $docs[2]);
        $this->assertSame($limit + 1, $parses(), 'doc 2 was still cached — a hit');
        $this->memoizedRender($renderer, null, $docs[$limit + 2]);
        $this->assertSame($limit + 2, $parses(), 'the eviction took the oldest untouched entry (doc 3)');

        $this->memoizedRender($renderer, null, $docs[2]);
        $this->assertSame($limit + 2, $parses(), 'doc 2 survived precisely because the hit refreshed it');
        $this->memoizedRender($renderer, null, $docs[3]);
        $this->assertSame($limit + 3, $parses(), 'doc 3 is gone — the documented oldest-first rule');
        $this->assertCount($limit, $this->memo());
    }

    // --- per-instance scope: no cross-session bleed --------------------------

    public function testTwoFreshExecutesInOneProcessNeverShareAnEntry(): void
    {
        // The CLI's long-lived-process hazard: a second execute() builds a
        // FRESH base renderer, so its entries key on a different object id —
        // two documents in one process cannot collide, and neither can read
        // the other's bytes.
        $this->clearMemo();
        $docA = "# Alpha\n\nfile A body\n";
        $docB = "# Bravo\n\nfile B body\n";

        $expectedA = $this->baseRenderer()->render($docA);
        $expectedB = $this->baseRenderer()->render($docB);

        [$rcA, $payloadA] = $this->runPrint($docA);
        $this->assertSame(Command::SUCCESS, $rcA);
        $this->assertSame($expectedA, $payloadA);
        $this->assertCount(1, $this->memo(), 'one execute mints exactly one entry');

        [$rcB, $payloadB] = $this->runPrint($docB);
        $this->assertSame(Command::SUCCESS, $rcB);
        $this->assertSame($expectedB, $payloadB, 'the second document must not read A\'s entry');
        $this->assertCount(2, $this->memo(), 'the two sessions hold distinct entries');

        [$rcA2, $payloadA2] = $this->runPrint($docA);
        $this->assertSame(Command::SUCCESS, $rcA2);
        $this->assertSame($expectedA, $payloadA2, 'a re-run of A renders A again, byte-identical');
        $this->assertCount(3, $this->memo(), 'a fresh base is a fresh scope — no cross-run hit, no bleed');
    }

    // --- the watch arm consults the memo --------------------------------------

    public function testWatchReloadOfRevertedContentHitsTheMemo(): void
    {
        $renderer = $this->baseRenderer();
        $parses   = $this->attachParseCounter($renderer);

        $path = tempnam(sys_get_temp_dir(), 'mdview-memo-') . '.md';
        $this->assertNotFalse($path);
        $c1 = "# One\n\nfirst revision\n";
        $c2 = "# Two\n\nsecond revision that is longer\n";
        file_put_contents($path, $c1);

        try {
            $first = $this->memoizedRender($renderer, null, $c1);
            $model = $this->invokeStatic(
                'armPagerWatch',
                [MdViewModel::fromContent($first, 60, 10), $path, $renderer],
            );
            $this->assertTrue($model->isWatching());

            // Revision two: a genuine miss — new bytes, one fresh parse.
            file_put_contents($path, $c2);
            clearstatcache();
            [$detected]   = $model->update(new ReloadTickMsg());
            [$reloaded]   = $detected->update(new ReloadTickMsg());
            $this->assertStringContainsString('second revision', implode("\n", $reloaded->viewport->lines));
            $this->assertSame(2, $parses(), 'changed content misses and re-renders');

            // Back to revision one: the watch arm must find the memo.
            file_put_contents($path, $c1);
            clearstatcache();
            [$detected2]  = $reloaded->update(new ReloadTickMsg());
            [$reverted]   = $detected2->update(new ReloadTickMsg());
            $this->assertSame(2, $parses(), 'reverted content is a memo HIT — no third parse');
            $this->assertStringContainsString('first revision', implode("\n", $reverted->viewport->lines), 'the hit restores the original bytes');
        } finally {
            @unlink($path);
        }
    }

    // --- the wiring itself: every whole-doc arm routes through the memo ------

    public function testEveryWholeDocArmRoutesThroughTheMemo(): void
    {
        // Chain law (house source-scan idiom, cf. STEP-02's seam pin): all
        // three whole-document arms must call memoizedRender — no arm may
        // keep a raw render or a boundedOutput-wrapped render outside it.
        $body = implode('', file((string) (new ReflectionMethod(RenderCommand::class, 'execute'))->getFileName()));

        $this->assertMatchesRegularExpression(
            '/\$rendered = self::memoizedRender\(\$renderer, \$renderer->wrapWidth, \$raw\);/',
            $body,
            'the initial print/pager render must flow through the memo',
        );
        $this->assertMatchesRegularExpression(
            '/static fn \(int \$cols\): string => self::memoizedRender\(\$renderer, max\(1, \$cols\), \$raw\)/',
            $body,
            'the resize-reflow arm must share the memo',
        );
        $this->assertMatchesRegularExpression(
            '/static fn\(string \$markdown\): string => self::memoizedRender\(\$renderer, \$renderer->wrapWidth, \$markdown\)/',
            $body,
            'the watch re-render arm must share the memo',
        );
        $this->assertSame(0, preg_match('/boundedOutput\(\$renderer->/', $body), 'no arm may render outside the memo anymore');

        // The budget sits inside the memo, exactly once: cached bytes are
        // bounded bytes and a hit re-gates nothing.
        $memo = new ReflectionMethod(RenderCommand::class, 'memoizedRender');
        $memo->setAccessible(true);
        $memoBody = implode('', array_slice(
            file((string) $memo->getFileName()),
            $memo->getStartLine() - 1,
            $memo->getEndLine() - $memo->getStartLine() + 1,
        ));
        $this->assertSame(1, substr_count($memoBody, 'self::boundedOutput('), 'the memo wraps the budget seam once, on the miss path');
        $this->assertMatchesRegularExpression('/if \(count\(self::\$renderMemo\) > self::RENDER_MEMO_LIMIT\)/', $memoBody, 'the documented LRU eviction is the one the test pins');
    }

    // --- execute() harness (mirrors RenderOutputBudgetTest) ------------------

    /**
     * @param array<string,mixed> $overrides
     *
     * @return list<array{0:string,1:mixed}>
     */
    private function optionMap(array $overrides = []): array
    {
        $base = [
            'theme-config'      => '',
            'style'             => null,
            'theme'             => 'plain',
            'width'             => 0,
            'pager'             => false,
            'no-hyperlinks'     => false,
            'show-front-matter' => false,
        ];
        $merged = array_merge($base, $overrides);

        return array_map(
            static fn (string $name, mixed $value): array => [$name, $value],
            array_keys($merged),
            $merged,
        );
    }

    /**
     * Run execute() in print mode over $content (a temp file argument) and
     * capture the raw-write payload.
     *
     * @param array<string,mixed> $overrides
     *
     * @return array{0:int,1:string} rc + write payload
     */
    private function runPrint(string $content, array $overrides = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-memo-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $content);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn (string $name): mixed => $name === 'file' ? $tmp : null
            );
            $input->method('getOption')->willReturnMap($this->optionMap($overrides));

            $payload = null;
            $output  = $this->createMock(OutputInterface::class);
            $output->method('write')->willReturnCallback(
                static function ($messages) use (&$payload): void {
                    $payload = (string) $messages;
                }
            );

            $execute = new ReflectionMethod(RenderCommand::class, 'execute');
            $execute->setAccessible(true);
            $rc = $execute->invoke(new RenderCommand(), $input, $output);

            return [$rc, (string) $payload];
        } finally {
            unlink($tmp);
        }
    }
}
