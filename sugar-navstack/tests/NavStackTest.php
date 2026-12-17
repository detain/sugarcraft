<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use SugarCraft\NavStack\{Breadcrumb, NavStack, NavigationItem, Shell};
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Scanner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NavStackTest extends TestCase
{
    public function testPushAndPop(): void
    {
        $s = new NavStack();
        $s->push('Home');
        $s->push('Settings');

        $this->assertSame(2, $s->depth());
        $this->assertSame('Settings', $s->current()->title);

        $popped = $s->pop();
        $this->assertSame('Settings', $popped->title);
        $this->assertSame(1, $s->depth());
        $this->assertSame('Home', $s->current()->title);
    }

    public function testPopEmptyReturnsNull(): void
    {
        $s = new NavStack();
        $this->assertNull($s->pop());
    }

    public function testParent(): void
    {
        $s = new NavStack();
        $s->push('Home');
        $s->push('Settings');
        $s->push('Display');

        $this->assertSame('Settings', $s->parent()->title);
    }

    public function testParentOnEmptyOrSingle(): void
    {
        $s = new NavStack();
        $this->assertNull($s->parent());

        $s->push('Only');
        $this->assertNull($s->parent());
    }

    public function testIsEmpty(): void
    {
        $s = new NavStack();
        $this->assertTrue($s->isEmpty());

        $s->push('Item');
        $this->assertFalse($s->isEmpty());
    }

    public function testClear(): void
    {
        $s = new NavStack();
        $s->push('a')->push('b');
        $s->clear();
        $this->assertTrue($s->isEmpty());
    }

    public function testItemsReturnsAllItems(): void
    {
        $s = new NavStack();
        $s->push('a')->push('b')->push('c');
        $items = $s->items();

        $this->assertCount(3, $items);
        $this->assertSame('a', $items[0]->title);
        $this->assertSame('c', $items[2]->title);
    }

    public function testUpdateTop(): void
    {
        $s = new NavStack();
        $s->push('Settings', ['theme' => 'dark']);
        $s->push('Display', ['contrast' => 'high']);

        $s->updateTop(['contrast' => 'low', 'brightness' => 80]);
        $this->assertSame('Display', $s->current()->title);
        $this->assertSame('low', $s->current()->data['contrast']);
        $this->assertSame(80, $s->current()->data['brightness']);
    }

    public function testUpdateTopOnEmptyStackIsNoOp(): void
    {
        $s = new NavStack();
        $result = $s->updateTop(['key' => 'value']);
        // Must not throw, must return $this, and stack must remain empty
        $this->assertSame($s, $result);
        $this->assertTrue($s->isEmpty());
    }

    public function testNavigationItemData(): void
    {
        $item = new NavigationItem('Settings', ['key' => 'value']);
        $this->assertSame('Settings', $item->title);
        $this->assertSame('value', $item->data['key']);
    }

    public function testBreadcrumbRender(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display');

        $bc = new Breadcrumb();
        $result = $bc->render($s);

        $this->assertSame('Home › Settings › Display', $result);
    }

    public function testBreadcrumbCustomSeparator(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $bc = (new Breadcrumb())->setSeparator(' / ');
        $this->assertSame('Home / Settings', $bc->render($s));
    }

    public function testBreadcrumbTruncate(): void
    {
        $s = new NavStack();
        $s->push('Very Long Root Navigation Item')
          ->push('Medium Length Parent Item')
          ->push('Current Page Title');

        $bc = (new Breadcrumb())->setMaxWidth(30);
        $result = $bc->render($s);

        // Cell-width (grapheme) oracle — strlen misleads on multibyte
        // separators and ellipsis bytes.
        $this->assertLessThanOrEqual(30, Width::string($result));
        $this->assertStringContainsString('Current Page Title', $result);
        // The survivor is stack index 2 (the two older crumbs were elided)
        $this->assertSame([2], $bc->visibleIndices());
    }

    public function testBreadcrumbEmptyStack(): void
    {
        $s = new NavStack();
        $bc = new Breadcrumb();
        $this->assertSame('', $bc->render($s));
    }

    public function testBreadcrumbTruncateWithTruncator(): void
    {
        $bc = (new Breadcrumb())->setTruncator('…')->setMaxWidth(20);
        $titles = ['Root', 'Parent', 'Child', 'CurrentItem'];
        $result = $bc->renderTitles($titles);

        $this->assertStringContainsString('…', $result);
    }

    public function testBreadcrumbCustomItemRenderer(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $bc = (new Breadcrumb())->setItemRenderer(
            fn($item, $i) => "[{$i}] {$item->title}"
        );

        $this->assertSame('[0] Home › [1] Settings', $bc->render($s));
    }

    public function testShellPushPop(): void
    {
        $shell = Shell::new()
            ->withPush('Home')
            ->withPush('Settings')
            ->withPush('Display');

        $this->assertSame('Display', $shell->stack->current()->title);
        $this->assertSame(3, $shell->stack->depth());

        $popped = $shell->stack->pop();
        $this->assertSame('Display', $popped->title);
    }

    public function testShellBreadcrumbRendering(): void
    {
        $shell = Shell::new((new Breadcrumb())->setSeparator(' > '))
            ->withPush('Root')
            ->withPush('Child');

        $this->assertSame('Root > Child', $shell->renderBreadcrumb());
    }

    public function testViewWithItems(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display');

        $this->assertSame('Home › Settings › Display', $s->view());
    }

    public function testViewWithCustomSeparator(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $this->assertSame('Home / Settings', $s->view(' / '));
    }

    public function testViewWithEmptyStack(): void
    {
        $s = new NavStack();
        $this->assertSame('', $s->view());
    }

    public function testViewSanitizesControlSequenceInjection(): void
    {
        // A directory segment (Shell::pushDirectory) or URL-decoded segment
        // (Url::parse) is user-controlled and may smuggle an ANSI SGR sequence,
        // a raw NUL, and a newline into a title.
        $s = new NavStack();
        $s->push('Home');
        $s->push("Ev\x1b[31mil\x00\nName");

        $view = $s->view();

        // Nothing that could desync the terminal / frame-diff renderer survives.
        $this->assertStringNotContainsString("\x1b", $view);
        $this->assertStringNotContainsString("\x00", $view);
        $this->assertStringNotContainsString("\n", $view);
        // The escape sequence is stripped whole (params included), not just ESC.
        $this->assertStringNotContainsString('[31m', $view);
        // Printable text is preserved.
        $this->assertStringContainsString('Home', $view);
        $this->assertStringContainsString('Evil', $view);
    }

    public function testFilterMatchingTitle(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display')->push('Sound');

        $filtered = $s->filtered('dis');
        $this->assertSame(1, $filtered->depth());
        $this->assertSame('Display', $filtered->items()[0]->title);
    }

    public function testFilterMatchingData(): void
    {
        $s = new NavStack();
        $s->push('Home', '/home');
        $s->push('Settings', '/settings/display');
        $s->push('Display', '/settings/display/resolution');

        $filtered = $s->filtered('/display');
        $this->assertSame(2, $filtered->depth());
    }

    public function testFilterNonMatching(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $filtered = $s->filtered('nonexistent');
        $this->assertSame(0, $filtered->depth());
    }

    public function testFilterCaseInsensitive(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display');

        $filtered = $s->filtered('SET');
        $this->assertSame(1, $filtered->depth());
        $this->assertSame('Settings', $filtered->items()[0]->title);
    }

    public function testFilterWithArrayDataDoesNotFatal(): void
    {
        // The example pattern stores an array as item data. filter() walks
        // array payloads by VALUE, so no whole-array (string) cast ever
        // happens (that would warn/fatal under strict types + failOnWarning).
        $s = new NavStack();
        $s->push('Dashboard', ['route' => '/dash', 'id' => 7]); // array data
        $s->push('Reports', '/reports');                        // scalar data

        // 'dash' matches the 'Dashboard' title (and its 'route' value).
        $filtered = $s->filtered('dash');
        $this->assertSame(1, $filtered->depth());
        $this->assertSame('Dashboard', $filtered->items()[0]->title);

        // A term that only appears in scalar data still matches (regression:
        // the walk must not disable scalar-data matching).
        $this->assertSame(1, $s->filtered('reports')->depth());
    }

    public function testFilterMatchesNestedScalarValuesInsideArrayData(): void
    {
        // Documented contract: "title or data matching" covers the example
        // pattern of per-level payload arrays at ANY depth.
        $s = new NavStack();
        $s->push('Home', ['section' => ['term' => 'zzz']]);
        $s->push('Else', ['section' => 'other']);
        $s->push('Numeric', ['id' => 42]);

        $this->assertSame(1, $s->filtered('zzz')->depth());
        $this->assertSame('Home', $s->filtered('zzz')->items()[0]->title);
        // Ints are stringified for the scan.
        $this->assertSame(1, $s->filtered('42')->depth());
        // Nothing matches: no fatal, empty result.
        $this->assertSame(0, $s->filtered('nothing-here')->depth());
    }

    public function testFilterMatchesStringableData(): void
    {
        $stringable = new class {
            public function __toString(): string
            {
                return '/settings/display';
            }
        };
        $s = new NavStack();
        $s->push('Settings', $stringable);

        $this->assertSame(1, $s->filtered('display')->depth());
    }

    public function testPushDirectory(): void
    {
        $shell = Shell::new();
        $shell = $shell->pushDirectory('/home/user/projects/sugarcraft/src');

        $this->assertSame(5, $shell->stack->depth());
        $this->assertSame('home', $shell->stack->items()[0]->title);
        $this->assertSame('/home', $shell->stack->items()[0]->data);
        $this->assertSame('src', $shell->stack->items()[4]->title);
        $this->assertSame('/home/user/projects/sugarcraft/src', $shell->stack->items()[4]->data);
    }

    public function testPushDirectoryEmpty(): void
    {
        $shell = Shell::new();
        $shell = $shell->pushDirectory('');

        $this->assertSame(0, $shell->stack->depth());
    }

    public function testPushDirectoryNoLeadingSlash(): void
    {
        $shell = Shell::new();
        $shell = $shell->pushDirectory('home/user/projects');

        $this->assertSame(3, $shell->stack->depth());
        $this->assertSame('home', $shell->stack->items()[0]->title);
        $this->assertSame('/home', $shell->stack->items()[0]->data);
    }

    // ─── ::new() factory ───────────────────────────────────────────────────────

    public function testNewFactory(): void
    {
        $s = NavStack::new();
        $s->push('Home');
        $this->assertSame(1, $s->depth());
        $this->assertFalse($s->isEmpty());
    }

    // ─── canPop / popTo ────────────────────────────────────────────────────────

    public function testCanPop(): void
    {
        $s = NavStack::new();
        $this->assertFalse($s->canPop()); // 0 items

        $s->push('Only');
        $this->assertFalse($s->canPop()); // 1 item (root)

        $s->push('Child');
        $this->assertTrue($s->canPop()); // 2 items

        $s->push('Grandchild');
        $this->assertTrue($s->canPop()); // 3 items
    }

    public function testPopToTruncatesStack(): void
    {
        $s = NavStack::new();
        $s->push('Home')->push('Settings')->push('Display')->push('Resolution');

        // popTo(1) keeps items[0..1] → 2 items oldest-first
        $result = $s->popTo(1);
        $this->assertSame($s, $result); // mutates and returns $this
        $this->assertSame(2, $s->depth());
        $this->assertSame('Home', $s->items()[0]->title);
        $this->assertSame('Settings', $s->items()[1]->title);
    }

    public function testPopToClampsOversizeAndRefusesNegatives(): void
    {
        $s = NavStack::new();
        $s->push('Home')->push('Settings');

        // popTo(99) clamps to current depth (2) — silent, harmless.
        $s->popTo(99);
        $this->assertSame(2, $s->depth());

        // NS-03: a negative index THROWS instead of wiping the stack
        // (the old clamp-to-EMPTY punished the 1-based off-by-one).
        // Disclosed pin flip: testPopToClampsOutOfRange's negative leg.
        try {
            $s->popTo(-5);
            $this->fail('negative popTo index accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('popToRoot()', $e->getMessage());
        }
        $this->assertSame(2, $s->depth(), 'refusal leaves the stack intact');

        // The spelled-intent door keeps only the root:
        $s->popToRoot();
        $this->assertSame(1, $s->depth());
        $this->assertSame('Home', $s->current()?->title);
    }

    public function testShellWithPopOnEmptyStackIsNoOp(): void
    {
        $shell = Shell::new();
        $this->assertSame(0, $shell->stack->depth());

        $popped = $shell->withPop();
        // withPop on empty stack creates a new NavStack but it's still empty
        $this->assertSame(0, $popped->stack->depth());
    }

    // ─── Shell default breadcrumb construction ─────────────────────────────────

    public function testShellNewWithoutBreadcrumbUsesDefault(): void
    {
        // Shell::new() uses new Breadcrumb() as default
        // The default separator is ' › '
        $shell = Shell::new();
        $shell->stack->push('Home')->push('Settings');

        $rendered = $shell->renderBreadcrumb();
        $this->assertSame('Home › Settings', $rendered);
    }

    // ─── setItems() element-type refusal (NS-14) ───────────────────────────────

    public function testSetItemsRefusesNonObjectShapesWithTheDocumentedException(): void
    {
        // get_class(null) / get_class(array) raise TypeError, so the documented
        // InvalidArgumentException must derive the name via get_debug_type() for
        // EVERY shape — including the nested list and assoc array elements.
        $stack = new NavStack();

        foreach (
            [
                'null' => [null, 'null at key 0'],
                'list' => [['a', 'b'], 'array at key 0'],
                'assoc' => [['k' => 'v'], 'array at key 0'],
                'object' => [new \stdClass(), 'stdClass at key 0'],
            ] as $label => [$element, $needle]
        ) {
            try {
                $stack->setItems([$element]);
                self::fail("{$label} element accepted");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($needle, $e->getMessage());
            }
        }

        // A genuinely valid list still passes untouched (green control).
        $stack->setItems([new NavigationItem('Home'), new NavigationItem('Settings')]);
        $this->assertSame(2, $stack->depth());
    }

    // ─── NS-09: filtered() rename + Unicode fold ─────────────────────────────

    public function testDeprecatedFilterForwarderIsBehaviorIdentical(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display');

        // The forwarder must agree with filtered() on the SAME fresh-stack
        // result (order + renumbering included), not merely its depth.
        $viaNew = $s->filtered('dis');
        $viaOld = $s->filter('dis');
        $this->assertSame(
            \array_map(static fn ($i): string => $i->title, $viaNew->items()),
            \array_map(static fn ($i): string => $i->title, $viaOld->items()),
        );
        $this->assertNotSame($s, $viaOld, 'forwarder still returns a fresh stack');
    }

    public function testFilteredFoldsMultibyteCaseInTitlesAndPayloads(): void
    {
        // The retired stripos fold matched É/é only byte-identically; the
        // mb_stripos fold matches across case, in TITLES and payload strings.
        $s = new NavStack();
        $s->push('Café Résumé');
        $s->push('Plain', ['route' => '/ÉDITEUR']);

        $this->assertSame(1, $s->filtered('café')->depth());
        $this->assertSame('Café Résumé', $s->filtered('CAFÉ')->items()[0]->title);
        $this->assertSame('Café Résumé', $s->filtered('é résumé')->items()[0]->title);
        $this->assertSame(1, $s->filtered('éditeur')->depth(), 'payload leg folds too');

        // Byte-window safety: a query that is a strict byte-prefix of a
        // multibyte sequence must not half-match through it.
        $this->assertSame(0, $s->filtered("\xC3\xA")->depth());
    }

    // ─── NS-08: the mutation ledger ──────────────────────────────────────────

    public function testGenerationBumpsOnEveryRealMutationOnly(): void
    {
        $s = new NavStack();
        $g0 = $s->generation();
        $s->push('Home');
        $this->assertSame($g0 + 1, $s->generation());
        $s->pop();
        $this->assertSame($g0 + 2, $s->generation());
        // NO-OP mutators must NOT bump (empty pop, empty updateTop):
        $this->assertNull($s->pop());
        $s->updateTop('ignored');
        $this->assertSame($g0 + 2, $s->generation());
        $s->push('A')->push('B');
        $s->setItems([]);
        $this->assertSame($g0 + 5, $s->generation(), 'setItems bumps on a REAL change');
        $s->push('C');
        $s->clear();
        $this->assertSame($g0 + 7, $s->generation(), 'push + real clear');
        $s->popToRoot(); // already empty: the clamp no-ops and does NOT bump
        $this->assertSame($g0 + 7, $s->generation());
        $s->push('D');
        $s->popTo(99); // oversized clamp removes nothing: no bump
        $this->assertSame($g0 + 8, $s->generation());
    }

    public function testFilteredCopySeedsParentGenerationPlusOne(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('QA');
        $this->assertSame(2, $s->generation());
        $this->assertSame(3, $s->filtered('QA')->generation());
        // Siblings of the SAME parent seed identically (parent+1); the
        // WEAK-REFERENCE identity axis in Breadcrumb refuses cross-sibling
        // dispatch, and a second filter chain bumps again at depth.
        $this->assertSame(3, $s->filtered('')->generation());
        $this->assertSame(4, $s->filtered('QA')->filtered('')->generation());
    }

    public function testSetItemsIdenticalListIsLedgerNoOp(): void
    {
        // DD-03 (sugar-navstack-023): setItems obeys the same generation-
        // ledger law pop/popTo/updateTop/clear obey — the no-op arms do
        // not bump, real changes do.
        $s = new NavStack();
        $g = $s->generation();
        $this->assertSame($s, $s->setItems([]), 'no-op still returns $this');
        $this->assertSame($g, $s->generation(), 'empty->empty does not bump');

        $s->push('Home')->push('Settings');
        $g = $s->generation();
        $s->setItems($s->items());
        $this->assertSame($g, $s->generation(), 're-installing the identical list does not bump');

        // The comparison is identity, not title equality (the same strict
        // `!==` clear() uses): re-minted byte-equal items are DIFFERENT
        // instances — a real change, and one identity checks on the top
        // item would notice (updateTop docblock).
        $s->setItems([new NavigationItem('Home'), new NavigationItem('Settings')]);
        $this->assertSame($g + 1, $s->generation(), 're-minted equal items bump');

        // And a genuinely different list bumps:
        $s->setItems([new NavigationItem('Home')]);
        $this->assertSame($g + 2, $s->generation());
    }

    public function testReconcileTickKeepsInFlightHitItemAlive(): void
    {
        // The finding's host scenario: a persisted stack reconciled via
        // periodic setItems() used to trip every in-flight hitItem() with
        // "not the generation this breadcrumb rendered" each tick.
        $stack = new NavStack();
        $stack->push('Home')->push('Settings');
        $bc = (new Breadcrumb())->withScanner(new Scanner());
        $bc->scan($bc->render($stack), 10_000);

        // Shell-style copy seeding: empty -> items is a REAL change, so the
        // seed bumps once; later identical ticks are ledger no-ops.
        $copy = new NavStack();
        $copy->setItems($stack->items());
        $this->assertSame(1, $copy->generation(), 'first seed bumps');
        $copy->setItems($stack->items());
        $this->assertSame(1, $copy->generation(), 'reconcile ticks after the first do not');

        // Reconcile the rendered stack itself, then dispatch: the click
        // still resolves instead of throwing on a phantom mutation.
        $stack->setItems($stack->items());
        $this->assertSame('Home', $bc->hitItem($stack, 1, 1)?->title);

        // The ledger still WORKS for a real reconcile change: a different
        // list trips the cross-generation guard exactly as before.
        $stack->setItems([new NavigationItem('Home')]);
        $this->expectException(\LogicException::class);
        $bc->hitItem($stack, 1, 1);
    }

    // ─── NS-12: safeTitle — the published display facade ─────────────────────

    public function testSafeTitleIsByteIdenticalToTheSurfaceSweep(): void
    {
        $hostile = "Ho\x1b[31mm\u{E000}u\r\n\u{200E}x";

        // view() runs the library's own sweep over each title; the facade
        // must produce the SAME bytes (no forked sanitizer).
        $stack = new NavStack();
        $stack->push($hostile);
        $this->assertSame($stack->view(), NavStack::safeTitle($stack->current()->title));

        // Exact bytes so a facade fork or sweep-order change goes red:
        // ANSI + U+E000 stripped, the U+200E LRM bidi control stripped, and
        // CR/LF collapsed to ONE space (TitleSanitizer docblock).
        $this->assertSame('Homu x', NavStack::safeTitle($hostile));

        // And the breadcrumb default path agrees through the facade:
        $bc = new \SugarCraft\NavStack\Breadcrumb();
        $one = new NavStack();
        $one->push("a\x1b[0mb\u{E001}");
        $this->assertSame($bc->render($one), NavStack::safeTitle($one->current()->title));
    }

    public function testSafeTitleAdmitsDegenerateResultsWithoutThrowing(): void
    {
        // The constructor REFUSES sanitize-to-empty titles at the front door;
        // the facade is a sweep over arbitrary strings — whitespace-only and
        // empty output are legitimate (display-safe) answers, not errors.
        $this->assertSame(' ', NavStack::safeTitle("\x1b[31m\u{E000}\r"));
        $this->assertSame('', NavStack::safeTitle(''));
    }

    public function testTitleSanitizerRemainsInternalWhileTheFacadeIsPublic(): void
    {
        // The README's claim, pinned structurally: the docblock of
        // TitleSanitizer keeps @internal (no accidental promotion), and
        // NavStack::safeTitle is the public door.
        $doc = (new \ReflectionClass(\SugarCraft\NavStack\TitleSanitizer::class))->getDocComment();
        $this->assertIsString($doc);
        $this->assertStringContainsString('@internal', (string) $doc);

        $method = new \ReflectionMethod(NavStack::class, 'safeTitle');
        $this->assertTrue($method->isPublic());
        $this->assertTrue($method->isStatic());
    }

    // ---- NS-30: view($separator) control gate ----

    public function testViewRefusesControlSeparator(): void
    {
        $stack = new NavStack();
        $stack->push('Home');
        $stack->push('Settings');

        $this->expectException(\InvalidArgumentException::class);
        $stack->view("\r\n");
    }

    public function testViewRefusesUnbalancedStylingSeparator(): void
    {
        $stack = new NavStack();
        $stack->push('Home');
        $stack->push('Settings');

        $this->expectException(\InvalidArgumentException::class);
        $stack->view("\x1b[31m");
    }

    public function testViewStripsZoneSentinelsAndJoinsFlatOnEmpty(): void
    {
        $stack = new NavStack();
        $stack->push('Home');
        $stack->push('Settings');

        // Sentinels are stripped, not refused: the residue is what joins.
        self::assertSame('HomeSettings', $stack->view("\u{E000}\u{E001}"));
        self::assertSame('Home | Settings', $stack->view(" \u{E000}|\u{E001} "));
        self::assertSame('HomeSettings', $stack->view(''));
        self::assertSame('Home › Settings', $stack->view());
    }

    public function testViewRefusesUtf8EncodedC1Separator(): void
    {
        // sugar-navstack-007: the gate covered C0/DEL but not the
        // UTF-8-encoded C1 range the titles sweep (Sanitize::
        // untrustedForMarkedFrames) removes — U+009B is the 8-bit CSI
        // introducer, so the old regex let "\u{9B}[31m" ride the gutter
        // raw and the `[31m` tail leaked an unbalanced red on decoding
        // terminals. The ESC form already throws (above); now the 8-bit
        // spelling must too.
        $stack = new NavStack();
        $stack->push('Home');
        $stack->push('Settings');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('view() separator must be control-free');
        $stack->view("\u{9B}[31m");
    }

    public function testViewRefusesControlSeparatorOnEmptyStack(): void
    {
        // sugar-navstack-042: validation used to sit BELOW the empty-stack
        // early return, so a host validating its configured separator on a
        // cold stack got '' for a hostile gutter and a surprise throw the
        // moment a crumb existed. The gate is hoisted above the return: the
        // refusal is a property of the separator, not of the stack.
        $empty = new NavStack();

        $this->expectException(\InvalidArgumentException::class);
        $empty->view("\r\n");
    }
}
