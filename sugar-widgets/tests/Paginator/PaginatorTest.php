<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Paginator;

use SugarCraft\Widgets\Paginator\Paginator;
use SugarCraft\Widgets\Paginator\Type;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Style\Style;
use PHPUnit\Framework\TestCase;

final class PaginatorTest extends TestCase
{
    public function testInitialState(): void
    {
        $p = Paginator::new();
        $this->assertSame(0, $p->page);
        $this->assertSame(10, $p->perPage);
        $this->assertSame(0, $p->totalItems);
        $this->assertSame(0, $p->totalPages());
        $this->assertTrue($p->onFirstPage());
        $this->assertTrue($p->onLastPage());
    }

    public function testTotalPagesRoundsUp(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(25);
        $this->assertSame(3, $p->totalPages());
    }

    public function testNextAndPrevPage(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(30);
        $this->assertSame(0, $p->page);
        $p = $p->nextPage();
        $this->assertSame(1, $p->page);
        $p = $p->nextPage();
        $this->assertSame(2, $p->page);
        $p = $p->nextPage(); // can't go past last
        $this->assertSame(2, $p->page);
        $this->assertTrue($p->onLastPage());
        $p = $p->prevPage();
        $this->assertSame(1, $p->page);
    }

    public function testSliceBounds(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(25);
        $this->assertSame([0, 10], $p->sliceBounds());
        $this->assertSame([10, 20], $p->nextPage()->sliceBounds());
        $this->assertSame([20, 25], $p->withPage(2)->sliceBounds()); // last page short
    }

    public function testSliceBoundsZeroItems(): void
    {
        $this->assertSame([0, 0], Paginator::new()->sliceBounds());
    }

    public function testDotsView(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(30); // 3 pages
        $this->assertSame('● ○ ○', $p->view());
        $this->assertSame('○ ● ○', $p->nextPage()->view());
        $this->assertSame('○ ○ ●', $p->withPage(2)->view());
    }

    public function testArabicView(): void
    {
        $p = Paginator::new()
            ->withPerPage(10)
            ->withTotalItems(40)
            ->withType(Type::Arabic);
        $this->assertSame('1/4', $p->view());
        $this->assertSame('2/4', $p->nextPage()->view());
    }

    public function testCustomDots(): void
    {
        $p = Paginator::new()
            ->withPerPage(10)
            ->withTotalItems(20)
            ->withDots('*', '-');
        $this->assertSame('* -', $p->view());
    }

    public function testKeyRightAdvances(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(20)->focus();
        [$next, ] = $p->update(new KeyMsg(KeyType::Right));
        $this->assertSame(1, $next->page);
    }

    public function testKeyHViaVim(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(20)->withPage(1)->focus();
        [$next, ] = $p->update(new KeyMsg(KeyType::Char, 'h'));
        $this->assertSame(0, $next->page);
    }

    public function testTotalItemsDecreaseClampsPage(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(50)->withPage(4);
        $p = $p->withTotalItems(15); // now only 2 pages
        $this->assertSame(1, $p->page);
    }

    public function testItemsOnPageStandardPage(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(25);
        $this->assertSame(10, $p->itemsOnPage());
    }

    public function testItemsOnPageLastPagePartial(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(25)->withPage(2);
        $this->assertSame(5, $p->itemsOnPage());
    }

    public function testItemsOnPageEmpty(): void
    {
        $p = Paginator::new();
        $this->assertSame(0, $p->itemsOnPage());
    }

    public function testSetTotalPagesPinsTotal(): void
    {
        $p = Paginator::new()->withPerPage(10)->setTotalPages(7);
        $this->assertSame(7, $p->totalPages());
    }

    public function testWithArabicFormatCustom(): void
    {
        $p = Paginator::new()
            ->withPerPage(10)
            ->withTotalItems(30)
            ->withType(Type::Arabic)
            ->withArabicFormat('Page %d of %d');
        $this->assertSame('Page 1 of 3', $p->view());
    }

    public function testArabicFormatDefault(): void
    {
        $p = Paginator::new()
            ->withPerPage(10)
            ->withTotalItems(30)
            ->withType(Type::Arabic);
        $this->assertSame('1/3', $p->view());
    }

    public function testFirstPageHelper(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(30)->withPage(2);
        $p2 = $p->firstPage();
        $this->assertSame(0, $p2->page);
        // Original unaffected.
        $this->assertSame(2, $p->page);
    }

    public function testLastPageHelper(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(30);
        $p2 = $p->lastPage();
        $this->assertSame(2, $p2->page); // 30 items / 10 per page = 3 pages (0,1,2)
    }

    public function testKeyHomeGoesToFirstPage(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(30)->withPage(2)->focus();
        [$next, ] = $p->update(new KeyMsg(KeyType::Home));
        $this->assertSame(0, $next->page);
    }

    public function testKeyEndGoesToLastPage(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(30)->focus();
        [$next, ] = $p->update(new KeyMsg(KeyType::End));
        $this->assertSame(2, $next->page);
    }

    public function testArabicFormatGrammarAcceptsFamilyRejectsPayloads(): void
    {
        // W-38/sugar-widgets-060: the M21 arity trial alone admitted
        // '%c/%c' (raw control bytes at page 27) and '%.999d' (runaway
        // width); the digit-family grammar now refuses both AT INGRESS.
        foreach (['%c/%c', '%.999d/%d', '%s/%s', '%x/%x', '%1$d/%2$d'] as $bad) {
            try {
                Paginator::new()->withArabicFormat($bad);
                $this->fail("grammar must refuse {$bad} at the setter");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('two %d placeholders', $e->getMessage());
            }
        }
        $legal = Paginator::new()->withPerPage(10)->withTotalItems(270)
            ->withType(Type::Arabic)->withPage(26)
            ->withArabicFormat('%d / %d');
        $view = $legal->view();
        $this->assertSame('27 / 27', $view);
        $this->assertSame(0, preg_match('/\x1b|[\x00-\x08]/', $view), 'page-27 render carries zero control bytes');
        $this->assertSame('Page 27 of 27', $legal->withArabicFormat('Page %d of %d')->view());
    }

    // ─── W-42 focus concept ─────────────────────────────────────────

    public function testBlurredPaginatorLeavesEveryNavKeyInert(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(250)->blur();
        foreach (
            [KeyType::Right, KeyType::Left, KeyType::PageUp, KeyType::PageDown,
             KeyType::Home, KeyType::End] as $type
        ) {
            [$next, $cmd] = $p->update(new KeyMsg($type));
            $this->assertSame($p, $next, $type->name . ' inert while blurred');
            $this->assertNull($cmd);
        }
        foreach (['l', 'h'] as $rune) {
            [$next, $cmd] = $p->update(new KeyMsg(KeyType::Char, $rune));
            $this->assertSame($p, $next);
            $this->assertNull($cmd);
        }
    }

    public function testDefaultIsBlurredAndFocusRoutesKeys(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(250);
        // W-42: family parity — blurred by default, keys flow back untouched.
        $this->assertFalse($p->focused);
        [$same, $cmd] = $p->update(new KeyMsg(KeyType::Right));
        $this->assertSame($p, $same);
        $this->assertNull($cmd);
        [$moved, ] = $p->focus()->update(new KeyMsg(KeyType::Right));
        $this->assertSame(1, $moved->page, 'focus() restores routing');
        $blurred = $moved->blur();
        [$still, ] = $blurred->update(new KeyMsg(KeyType::Right));
        $this->assertSame($blurred, $still);
    }

    public function testFocusBlurArePureIdempotentValueVerbs(): void
    {
        $b = Paginator::new();
        $this->assertFalse($b->focused);
        $this->assertSame($b, $b->blur(), 'already blurred: identity');
        $p = $b->focus();
        $this->assertNotSame($b, $p);
        $this->assertTrue($p->focused);
        $this->assertSame($p, $p->focus(), 'already focused: identity');
        $this->assertFalse($p->blur()->focused);
    }

    public function testFocusedViewCarriesTheAffordance(): void
    {
        $p = Paginator::new()->withPerPage(10)->withTotalItems(25);
        $blurred = $p->view();
        $focused = $p->focus()->view();
        $this->assertSame('● ○ ○', $blurred, 'blurred stays plain');
        $this->assertSame(Style::new()->underline()->render('●') . ' ○ ○', $focused, 'the active dot gains the underline (W-15/063)');
        $this->assertNotSame($blurred, $focused, 'focus flips the frame bytes');

        $arabic = $p->withType(Type::Arabic);
        $this->assertSame('1/3', $arabic->view());
        $this->assertSame(Style::new()->underline()->render('1/3'), $arabic->focus()->view(), 'the Arabic counter carries it too');

        $this->assertSame($blurred, $p->focus()->withFocusStyle(Style::new())->view(), 'an empty style opts out');
        $this->assertSame($focused, $p->focus()->withFocusStyle(null)->view(), 'null restores the default underline');
    }
}
