<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\SessionTabState;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Mouse\Zone;
use SugarCraft\Code\Tests\Support\OpensSessionTabs;

/**
 * The session tab strip fits the terminal and carries no escape sequences
 * or line breaks from session names (audit 15b-18).
 *
 * The strip sits above the shell, outside every clip, and used to join every
 * listed session's full name. Eight sessions named "Refactor the
 * authentication middleware part N" gave a 383-cell top row at 80 columns,
 * which the terminal wraps and sugar-core's absolute-cursor repaint then
 * paints one line low. Names also reached the frame raw: `/rename` stores
 * typed text as is, and other writers (another candy-code version, the
 * Python port, a hand-edited session.db) share the same database.
 *
 * Widths are measured on `Renderer::render()`, which returns the frame after
 * `scanRoot()` has removed the zone sentinels, so this is the width the
 * terminal paints.
 */
final class SessionTabStripClipTest extends TestCase
{
    use OpensSessionTabs;

    private const VARS = ['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        foreach (self::VARS as $var) {
            putenv($var);
        }
        Renderer::scanner()->clear();
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        Renderer::scanner()->clear();
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);

        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }

    /** @return iterable<string, array{int}> */
    public static function widths(): iterable
    {
        foreach ([200, 120, 80, 60, 40, 30, 20, 12, 10, 8, 7] as $cols) {
            yield "{$cols} cols" => [$cols];
        }
    }

    #[DataProvider('widths')]
    public function testLongNamesNeverMakeTheStripWiderThanTheTerminal(int $cols): void
    {
        [$store, $ids] = $this->longNamedStore(8);
        $chat = (new Chat(sessionStore: $store, currentSessionId: $ids[0], tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: $ids[0]))))->withSize($cols, 24);

        $frame = Renderer::render($chat);
        $rows = explode("\n", $frame);

        self::assertLessThanOrEqual($cols, Width::string($rows[0]), 'tab strip: ' . $rows[0]);
        foreach ($rows as $index => $row) {
            self::assertLessThanOrEqual($cols, Width::string($row), "row {$index}: {$row}");
        }
        self::assertCount(24, $rows, 'the strip must stay one row so the frame keeps its height');
    }

    public function testEightLongNamesAt80ColsCollapseTheOverflowIntoACountedMarker(): void
    {
        [$store, $ids] = $this->longNamedStore(8);
        $chat = (new Chat(sessionStore: $store, currentSessionId: $ids[0], tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: $ids[0]))))->withSize(80, 24);

        $strip = explode("\n", Renderer::render($chat))[0];

        $visible = $this->visibleTabIds($ids);
        self::assertNotSame([], $visible);
        self::assertLessThan(count($ids), count($visible), 'eight long names cannot all fit in 80 columns');
        // CC2-TABS: overflow is the widget's scroll window — the ‹ › marks
        // announce it; the old '… +N' counted-collapse label is gone.
        self::assertMatchesRegularExpression('/[\x{2039}\x{203a}]/u', Ansi::strip($strip));
        self::assertStringNotContainsString("… +", $strip);
        // A clipped label still ends in the ellipsis rather than a hard cut.
        self::assertMatchesRegularExpression('/Refactor[^\x{2502}]*…/u', Ansi::strip($strip));
    }

    public function testEverythingFitsWithoutAMarkerWhenThereIsRoom(): void
    {
        $store = $this->store();
        $store->createSession('session-a', 'openai', 'gpt-4', null, 'Alpha');
        $store->createSession('session-b', 'openai', 'gpt-4', null, 'Beta');
        $chat = (new Chat(sessionStore: $store, currentSessionId: 'session-b', tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: 'session-b'))))->withSize(80, 24);

        $strip = explode("\n", Renderer::render($chat))[0];

        self::assertStringContainsString(' Beta │ Alpha ', Ansi::strip($strip));
        self::assertStringNotContainsString('…', $strip);
        self::assertStringNotContainsString('‹', $strip);
        self::assertStringNotContainsString('›', $strip);
    }

    /**
     * CC2-TABS narrow-width law: at widths that cannot hold even one padded
     * label plus its scroll marks, the widget collapses to the marks-only
     * row (the SettingsTabStrip sibling's guard) instead of the old
     * whole-strip ellipsis backstop cut. Five and six columns are the
     * discriminating widths (active last — both marks ride, two cells).
     * The strip is driven directly — at these sizes the shell's own first
     * frame row is chrome, not the strip.
     */
    public function testWidthsThatCannotHoldATabCollapseToTheMarksOnlyRow(): void
    {
        [$store, $ids] = $this->longNamedStore(8);
        $render = new \ReflectionMethod(Renderer::class, 'renderSessionTabStrip');

        foreach ([5, 6] as $cols) {
            $chat = (new Chat(sessionStore: $store, currentSessionId: $ids[0], tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: $ids[0]))))->withSize($cols, 24);
            $strip = (string) $render->invoke(null, $chat);
            $plain = Ansi::strip((string) preg_replace('/\x{e000}(?:[^\x{e001}]*)\x{e001}/u', '', $strip));

            self::assertSame('‹›', $plain, "the {$cols}-column strip is the marks-only row: " . json_encode($plain));
            self::assertLessThanOrEqual($cols, Width::string($plain));
        }
    }

    #[DataProvider('widths')]
    public function testTheCurrentTabStaysVisibleWhenItIsTheLastOfTwenty(int $cols): void
    {
        [$store, $ids] = $this->longNamedStore(20);
        $listed = array_map(static fn (array $row): string => (string) $row['id'], $store->listSessions());
        $last = $listed[count($listed) - 1];
        $chat = (new Chat(sessionStore: $store, currentSessionId: $last, tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: $last))))->withSize($cols, 24);

        $strip = explode("\n", Renderer::render($chat))[0];

        self::assertLessThanOrEqual($cols, Width::string($strip));
        // CC2-TABS: ScrollWindow::FirstKeepingActive anchors the window on
        // the current tab; at widths too tight to hold even one padded label
        // plus its marks the strip honestly collapses to the marks-only row.
        if ($cols >= 23) {
            self::assertInstanceOf(Zone::class, Renderer::scanner()->get('tab:' . $last), 'current tab missing: ' . $strip);
            self::assertStringContainsString('Refactor', Ansi::strip($strip));
        } else {
            self::assertMatchesRegularExpression('/^[\x{2039}\x{203a}]{1,2}$/u', Ansi::strip($strip), 'marks-only row at scroll-starved widths: ' . $strip);
        }
    }

    public function testHostileNamesReachTheStripAsOneInertRow(): void
    {
        $store = $this->store();
        $store->createSession('session-a', 'openai', 'gpt-4', null, 'Alpha');
        $store->createSession('evil', 'openai', 'gpt-4', null, "x \e]52;c;eA==\a \e[2J y\rCR\nLF\ttab");
        $chat = (new Chat(sessionStore: $store, currentSessionId: 'evil', tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: 'evil'))))->withSize(120, 24);

        $frame = Renderer::render($chat);
        $strip = explode("\n", $frame)[0];

        self::assertStringNotContainsString("\e]", $frame);
        self::assertStringNotContainsString("\e[2J", $frame);
        self::assertStringNotContainsString("\r", $frame);
        self::assertStringNotContainsString("\t", $strip);
        self::assertStringNotContainsString("\x07", $frame);
        // Escapes are dropped whole (no `]52;c;` residue) and every break
        // folds to one space, short enough here that nothing is clipped.
        self::assertStringContainsString(' x y CR LF tab ', Ansi::strip($strip));
        self::assertStringContainsString('Alpha', $strip);
        self::assertCount(24, explode("\n", $frame));
    }

    public function testForgedZoneSentinelsInANameRegisterNoZone(): void
    {
        $store = $this->store();
        $store->createSession('session-a', 'openai', 'gpt-4', null, "\u{E000}tab:ghost\u{E001}Ghost\u{E000}/tab:ghost\u{E001}");
        $store->createSession('session-b', 'openai', 'gpt-4', null, 'Beta');
        $chat = (new Chat(sessionStore: $store, currentSessionId: 'session-b', tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: 'session-b'))))->withSize(80, 24);

        $strip = explode("\n", Renderer::render($chat))[0];

        self::assertNull(Renderer::scanner()->get('tab:ghost'));
        self::assertInstanceOf(Zone::class, Renderer::scanner()->get('tab:session-a'));
        // Only the sentinels go; the text between them is shown as text.
        self::assertStringContainsString(' tab:ghostGhost', $strip);
    }

    /**
     * ISS-102: a name that sanitizes to nothing used to fall back to the raw
     * session id — an unreadable 32-char hex string in production chrome. Now
     * it shows the "untitled" word; the click zone stays keyed by id, so the
     * tab is still selectable, and the current tab's brackets / a pinned tab's
     * star still disambiguate it.
     */
    public function testANameThatSanitizesToNothingShowsTheUntitledLabel(): void
    {
        $store = $this->store();
        $store->createSession('session-a', 'openai', 'gpt-4', null, "\e[2J\r\n\t");
        $store->createSession('session-b', 'openai', 'gpt-4', null, 'Beta');
        $chat = (new Chat(sessionStore: $store, currentSessionId: 'session-b', tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: 'session-b'))))->withSize(80, 24);

        $strip = explode("\n", Renderer::render($chat))[0];

        self::assertStringContainsString(' untitled ', $strip, 'the nameless tab carries the untitled word');
        self::assertStringNotContainsString('session-a', $strip, 'and never the raw id');
    }

    public function testEveryVisibleTabIsStillClickableAndHiddenTabsCarryNoZone(): void
    {
        [$store, $ids] = $this->longNamedStore(8);
        $chat = (new Chat(sessionStore: $store, currentSessionId: $ids[0], tabState: new SessionTabState(tabs: self::tabsFromStore($store, activeId: $ids[0]))))->withSize(80, 24);
        Renderer::render($chat);

        $visible = $this->visibleTabIds($ids);
        self::assertGreaterThanOrEqual(2, count($visible));
        self::assertLessThan(count($ids), count($visible));

        foreach ($visible as $id) {
            $zone = Renderer::scanner()->get('tab:' . $id);
            self::assertInstanceOf(Zone::class, $zone);
            // Zones are 1-based: the strip is the frame's first row.
            self::assertSame(1, $zone->startRow, 'tab zones sit on the strip row');
            self::assertSame(1, $zone->endRow);
            self::assertLessThanOrEqual(80, $zone->endCol);
        }

        $target = null;
        foreach ($visible as $id) {
            if ($id !== $ids[0]) {
                $target = $id;
                break;
            }
        }
        self::assertNotNull($target);
        $zone = Renderer::scanner()->get('tab:' . $target);
        self::assertInstanceOf(Zone::class, $zone);

        [$chat] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$chat] = $chat->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertSame($target, $chat->currentSessionId());
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function visibleTabIds(array $ids): array
    {
        return array_values(array_filter(
            $ids,
            static fn (string $id): bool => Renderer::scanner()->get('tab:' . $id) instanceof Zone,
        ));
    }

    /** @return array{SessionStore, list<string>} */
    private function longNamedStore(int $count): array
    {
        $store = $this->store();
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $id = "s{$i}";
            $store->createSession($id, 'openai', 'gpt-4', null, "Refactor the authentication middleware part {$i}");
            $ids[] = $id;
        }

        return [$store, $ids];
    }

    private function store(): SessionStore
    {
        $dir = sys_get_temp_dir() . '/crush_tabstrip_' . uniqid('', true);
        mkdir($dir, 0755, true);
        $this->tempDirs[] = $dir;

        return new SessionStore($dir . '/sessions.db');
    }
}
