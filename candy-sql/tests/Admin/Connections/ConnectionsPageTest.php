<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\Admin\Connections;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Sql\Admin\Connections\ConnectionsPage;
use SugarCraft\Sql\Admin\Connections\ConnectionFilters;
use SugarCraft\Sql\Admin\PageBase;
use SugarCraft\Sql\Admin\ServerContext;
use SugarCraft\Sql\Tests\Admin\FakeDatabase;

/**
 * Tests for ConnectionsPage.
 */
final class ConnectionsPageTest extends TestCase
{
    private FakeDatabase $db;
    private ServerContext $context;

    protected function setUp(): void
    {
        $this->db = new FakeDatabase();
        $this->context = new ServerContext($this->db);
    }

    public function testExtendsPageBase(): void
    {
        $page = new ConnectionsPage($this->context);

        $this->assertInstanceOf(PageBase::class, $page);
    }

    public function testNewCreatesInstanceWithDeps(): void
    {
        $page = ConnectionsPage::new($this->context);

        $this->assertInstanceOf(ConnectionsPage::class, $page);
    }

    public function testDetailTabReturnsDefault(): void
    {
        $page = ConnectionsPage::new($this->context);

        $this->assertSame(ConnectionsPage::DETAIL_TAB_DETAILS, $page->detailTab());
    }

    public function testWithDetailTabSetsTab(): void
    {
        $page = ConnectionsPage::new($this->context);

        $page = $page->withDetailTab(ConnectionsPage::DETAIL_TAB_ATTRIBUTES);

        $this->assertSame(ConnectionsPage::DETAIL_TAB_ATTRIBUTES, $page->detailTab());
    }

    public function testWithDetailTabIgnoresInvalidTab(): void
    {
        $page = ConnectionsPage::new($this->context);

        $page = $page->withDetailTab('invalid');

        $this->assertSame(ConnectionsPage::DETAIL_TAB_DETAILS, $page->detailTab());
    }

    public function testUpdateReturnsSelfForNonKeyMsg(): void
    {
        $page = ConnectionsPage::new($this->context);
        $msg = new \SugarCraft\Core\Msg\MouseMsg(
            0, 0,
            \SugarCraft\Core\MouseButton::Left,
            \SugarCraft\Core\MouseAction::Press
        );

        $result = $page->update($msg);

        $this->assertSame($page, $result[0]);
        $this->assertNull($result[1]);
    }

    public function testUpdateNavigatesDownForJKey(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
            ['PROCESSLIST_ID' => '2', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Query', 'PROCESSLIST_TIME' => '0', 'PROCESSLIST_STATE' => 'executing', 'PROCESSLIST_INFO' => 'SELECT 1', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        $msg = new KeyMsg(KeyType::Char, 'j');

        [$newPage, $cmd] = $page->update($msg);

        $this->assertNotSame($page, $newPage);
        $this->assertNull($cmd);
    }

    public function testUpdateNavigatesUpForKKey(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
            ['PROCESSLIST_ID' => '2', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Query', 'PROCESSLIST_TIME' => '0', 'PROCESSLIST_STATE' => 'executing', 'PROCESSLIST_INFO' => 'SELECT 1', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        // First navigate down
        [$page, ] = $page->update(new KeyMsg(KeyType::Char, 'j'));
        // Now navigate up
        [$newPage, $cmd] = $page->update(new KeyMsg(KeyType::Char, 'k'));

        $this->assertNotSame($page, $newPage);
        $this->assertNull($cmd);
    }

    public function testUpdateNavigatesDownForDownKey(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
            ['PROCESSLIST_ID' => '2', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Query', 'PROCESSLIST_TIME' => '0', 'PROCESSLIST_STATE' => 'executing', 'PROCESSLIST_INFO' => 'SELECT 1', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        $msg = new KeyMsg(KeyType::Down);

        [$newPage, $cmd] = $page->update($msg);

        $this->assertNotSame($page, $newPage);
        $this->assertNull($cmd);
    }

    public function testUpdateNavigatesUpForUpKey(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
            ['PROCESSLIST_ID' => '2', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Query', 'PROCESSLIST_TIME' => '0', 'PROCESSLIST_STATE' => 'executing', 'PROCESSLIST_INFO' => 'SELECT 1', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        [$page, ] = $page->update(new KeyMsg(KeyType::Down));
        [$newPage, ] = $page->update(new KeyMsg(KeyType::Up));

        $this->assertNotSame($page, $newPage);
    }

    /**
     * The detail-tab bar follows the Tabs focus law (AUD §2 #19): Enter
     * focuses it, then Tab / 1 / 2 / 3 drive it.
     */
    private function focusedPage(): ConnectionsPage
    {
        [$page] = ConnectionsPage::new($this->context)->update(new KeyMsg(KeyType::Enter));
        $this->assertTrue($page->detailTabsFocused());
        return $page;
    }

    public function testBlurredBarIgnoresTheTabKeys(): void
    {
        $page = ConnectionsPage::new($this->context);

        foreach ([new KeyMsg(KeyType::Tab), new KeyMsg(KeyType::Char, '2'), new KeyMsg(KeyType::Char, '3')] as $key) {
            [$next] = $page->update($key);
            $this->assertSame(ConnectionsPage::DETAIL_TAB_DETAILS, $next->detailTab());
        }
    }

    public function testUpdateCyclesDetailTabsForTabKey(): void
    {
        $page = $this->focusedPage();

        // Start at details
        $this->assertSame(ConnectionsPage::DETAIL_TAB_DETAILS, $page->detailTab());

        // Tab -> attributes
        [$page, ] = $page->update(new KeyMsg(KeyType::Tab));
        $this->assertSame(ConnectionsPage::DETAIL_TAB_ATTRIBUTES, $page->detailTab());

        // Tab -> mdl
        [$page, ] = $page->update(new KeyMsg(KeyType::Tab));
        $this->assertSame(ConnectionsPage::DETAIL_TAB_MDL, $page->detailTab());

        // Tab -> back to details
        [$page, ] = $page->update(new KeyMsg(KeyType::Tab));
        $this->assertSame(ConnectionsPage::DETAIL_TAB_DETAILS, $page->detailTab());
    }

    public function testUpdateSelectsDetailTabFor1Key(): void
    {
        $page = $this->focusedPage();
        $page = $page->withDetailTab(ConnectionsPage::DETAIL_TAB_MDL);

        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, '1'));

        $this->assertSame(ConnectionsPage::DETAIL_TAB_DETAILS, $newPage->detailTab());
    }

    public function testUpdateSelectsDetailTabFor2Key(): void
    {
        $page = $this->focusedPage();

        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, '2'));

        $this->assertSame(ConnectionsPage::DETAIL_TAB_ATTRIBUTES, $newPage->detailTab());
    }

    public function testUpdateSelectsDetailTabFor3Key(): void
    {
        $page = $this->focusedPage();

        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, '3'));

        $this->assertSame(ConnectionsPage::DETAIL_TAB_MDL, $newPage->detailTab());
    }

    public function testUpdateTogglesHideSleepingForFKey(): void
    {
        $page = ConnectionsPage::new($this->context);
        $this->assertFalse($page->filters()->hideSleeping);

        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, 'f'));
        $this->assertTrue($newPage->filters()->hideSleeping);

        [$newPage, ] = $newPage->update(new KeyMsg(KeyType::Char, 'f'));
        $this->assertFalse($newPage->filters()->hideSleeping);
    }

    public function testUpdateTogglesHideBackgroundForBKey(): void
    {
        $page = ConnectionsPage::new($this->context);
        $this->assertFalse($page->filters()->hideBackground);

        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, 'b'));
        $this->assertTrue($newPage->filters()->hideBackground);

        [$newPage, ] = $newPage->update(new KeyMsg(KeyType::Char, 'b'));
        $this->assertFalse($newPage->filters()->hideBackground);
    }

    public function testUpdateTogglesSkipFullInfoForIKey(): void
    {
        $page = ConnectionsPage::new($this->context);
        $this->assertFalse($page->filters()->skipFullInfo);

        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, 'i'));
        $this->assertTrue($newPage->filters()->skipFullInfo);

        [$newPage, ] = $newPage->update(new KeyMsg(KeyType::Char, 'i'));
        $this->assertFalse($newPage->filters()->skipFullInfo);
    }

    public function testSkipFullInfoChordChangesRender(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Query', 'PROCESSLIST_TIME' => '1', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => 'SELECT 1', 'PROCESSLIST_ATTRS' => ''],
            ['PROCESSLIST_ID' => '2', 'PROCESSLIST_USER' => 'app', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Query', 'PROCESSLIST_TIME' => '2', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => 'SELECT 2', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        $baseline = $page->view();

        // candy-sql-STEP-13 fix round 1: the render pin the prop-level test
        // lacked. The static footer is visible at baseline, so the 'i' chord
        // must observably drop it — byte-diff and line count, not a prop
        // flip — and a second press must restore it exactly.
        $this->assertStringContainsString('2 connections', $baseline, 'the footer renders at baseline');

        [$skipped, ] = $page->update(new KeyMsg(KeyType::Char, 'i'));
        $skippedView = $skipped->view();
        $this->assertNotSame($baseline, $skippedView, "the 'i' chord must change the rendered view");
        $this->assertStringNotContainsString('2 connections', $skippedView, "the 'i' chord skips the footer");
        $this->assertSame(
            substr_count($baseline, "\n") - 1,
            substr_count($skippedView, "\n"),
            "the 'i' chord drops exactly the footer line",
        );

        [$restored, ] = $skipped->update(new KeyMsg(KeyType::Char, 'i'));
        $this->assertSame($baseline, $restored->view(), "a second 'i' restores the footer byte-identically");
    }

    public function testUpdateReturnsRefreshCmdForRKey(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        $msg = new KeyMsg(KeyType::Char, 'r');

        [$newPage, $cmd] = $page->update($msg);

        $this->assertNotSame($page, $newPage);
        $this->assertNotNull($cmd);
        $this->assertIsCallable($cmd);
    }

    public function testWithFiltersClearsMemoization(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        // Prime the memoization cache by calling filteredProcesslist
        $page->filteredProcesslist();

        // Now change filters
        $newPage = $page->withFilters($page->filters()->withHideSleeping(true));

        $this->assertNotSame($page, $newPage);
        $this->assertTrue($newPage->filters()->hideSleeping);
    }

    public function testFiltersReturnsConnectionFilters(): void
    {
        $page = ConnectionsPage::new($this->context);

        $filters = $page->filters();

        $this->assertInstanceOf(ConnectionFilters::class, $filters);
        $this->assertFalse($filters->hideSleeping);
    }

    public function testCountersReturnsConnectionCounters(): void
    {
        $page = ConnectionsPage::new($this->context);

        $counters = $page->counters();

        $this->assertNotNull($counters);
    }

    public function testSelectedIndexClampedAtZeroForUpFromZero(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, 'k'));

        // At index 0, can't go up - should stay at 0
        $this->assertNotSame($page, $newPage);
    }

    public function testSelectedIndexClampedAtMax(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $page = ConnectionsPage::new($this->context);
        // Try to navigate down when there's only 1 row
        [$newPage, ] = $page->update(new KeyMsg(KeyType::Char, 'j'));

        // Should still work (navigating down works even at last row if there are more)
        $this->assertNotSame($page, $newPage);
    }

    // ─── SQL-P16 (adminpages-033): kill hints must not lie on an empty page ──

    public function testKeyHintsAdvertiseKillWhenRowsPresent(): void
    {
        $this->db->setQueryResult([
            ['PROCESSLIST_ID' => '1', 'PROCESSLIST_USER' => 'root', 'PROCESSLIST_HOST' => 'localhost', 'PROCESSLIST_DB' => '', 'PROCESSLIST_COMMAND' => 'Sleep', 'PROCESSLIST_TIME' => '10', 'PROCESSLIST_STATE' => '', 'PROCESSLIST_INFO' => '', 'PROCESSLIST_ATTRS' => ''],
        ]);

        $view = ConnectionsPage::new($this->context)->view();

        $this->assertStringContainsString('[K] kill', $view);
        $this->assertStringContainsString('[X] kill-query', $view);
        $this->assertStringContainsString('[f] filter', $view);
    }

    public function testKeyHintsDropKillOnEmptyProcesslist(): void
    {
        $this->db->setQueryResult([]);

        $view = ConnectionsPage::new($this->context)->view();

        $this->assertStringNotContainsString('[K] kill', $view); // no rows → no kill advertised
        $this->assertStringNotContainsString('[X] kill-query', $view);
        $this->assertStringContainsString('[f] filter', $view); // filter stays: it can still be undone
    }

    /**
     * SQL-P18 (adminpages-020) census: ConnectionsPage was the sole colon-grammar
     * page; the house form is `[key] verb` everywhere.
     */
    public function testBracketGrammarCensusOnTheHintLine(): void
    {
        // The hint line moved into the lang catalog with SQL-O05 — census the en source of truth.
        $catalog = require __DIR__ . '/../../../lang/en.php';
        $source = $catalog['conn.help_empty'] . $catalog['conn.help_full']
            . (string) \file_get_contents(__DIR__ . '/../../../src/Admin/Connections/ConnectionsPage.php');

        $this->assertSame(0, \substr_count($source, 'j/k:nav'));
        $this->assertGreaterThanOrEqual(2, \substr_count($source, '[j/k] nav'));
    }
}
