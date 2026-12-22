<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\SessionRenamedMsg;
use SugarCraft\Code\App\SessionTitledMsg;
use SugarCraft\Code\App\Tabs\OpenTabMsg;
use SugarCraft\Code\App\Tabs\TabScopedMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\SessionsPane;
use SugarCraft\Code\Tui\SessionName;
use SugarCraft\Code\Tui\SessionTab;
use SugarCraft\Code\Tui\Window\WindowList;
use SugarCraft\Code\Tui\Window\WindowStrip;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * One session, one name: the tab strip and the Sessions pane read it from the
 * session's own Chat, so a rename or an automatic title shows on both in the
 * update that made it, and a session nobody named has the same word on both.
 */
final class SessionNameSurfacesTest extends TestCase
{
    private SessionStore $store;

    protected function setUp(): void
    {
        $this->store = new SessionStore(':memory:');
        $this->store->createSession('s1', 'p', 'm');
        $this->store->createSession('s2', 'p', 'm', null, 'Second');
    }

    /** Two tabs, s1 (unnamed) parked and s2 in front. */
    private function app(): App
    {
        $chat = fn (?string $id): Chat => new Chat(
            backend: new EchoBackend(),
            sessionStore: $this->store,
            currentSessionId: $id,
            currentSessionName: $id === null ? null : ($this->store->getSession($id)['name'] ?? null),
        );
        [$app] = App::new($this->createMock(ProviderInterface::class), 'test-model')
            ->withChat($chat('s1'))
            ->withTabFactory($chat)
            ->update(new WindowSizeMsg(120, 40));
        [$app] = $app->update(new OpenTabMsg('s2'));

        return $app;
    }

    /** @param array<string, string> $names tab key → name, on every surface that lists tabs */
    private static function assertNames(array $names, App $app, string $why): void
    {
        $list = $app->windowList();
        self::assertInstanceOf(WindowList::class, $list);
        $strip = Ansi::strip(WindowStrip::render($list, Theme::dark(), 160, false));
        $pane = Ansi::strip(SessionsPane::renderModel($list, Theme::dark(), 60, 20));
        foreach ($names as $key => $name) {
            self::assertSame($name, $list->find($key)?->ref->label, $why);
            self::assertStringContainsString($name, $strip, $why . ' (strip)');
            self::assertStringContainsString($name, $pane, $why . ' (pane)');
        }
    }

    public function testRenameShowsOnEverySurfaceInTheSameUpdate(): void
    {
        $app = $this->app();
        self::assertNames(['tab-1' => Lang::t('tabs.name_new'), 'tab-2' => 'Second'], $app, 'as opened');

        foreach (str_split('/rename Fix greeting bug') as $char) {
            [$app] = $app->update($char === ' ' ? new KeyMsg(KeyType::Space, ' ') : new KeyMsg(KeyType::Char, $char));
        }
        [$app] = $app->update(new KeyMsg(KeyType::Enter));

        self::assertSame('Fix greeting bug', $app->chat?->currentSessionName(), 'fixture: the command ran');
        self::assertNames(['tab-2' => 'Fix greeting bug'], $app, 'after /rename');
    }

    public function testAnAutomaticTitleNamesAParkedTab(): void
    {
        [$app] = $this->app()->update(new TabScopedMsg('tab-1', new SessionTitledMsg('s1', 'Login bug')));

        self::assertNames(['tab-1' => 'Login bug', 'tab-2' => 'Second'], $app, 'after the title landed');
    }

    public function testARenameFromAnotherWindowReachesTheTabThatRunsTheSession(): void
    {
        [$app] = $this->app()->update(new SessionRenamedMsg('s1', 'Named elsewhere'));
        self::assertNames(['tab-1' => 'Named elsewhere', 'tab-2' => 'Second'], $app, 'parked');

        // Sent by a tab that has been parked since: the news is for the deck.
        [$app] = $app->update(new TabScopedMsg('tab-1', new SessionRenamedMsg('s2', 'Front')));
        self::assertNames(['tab-1' => 'Named elsewhere', 'tab-2' => 'Front'], $app, 'foreground');

        [$app] = $app->update(new SessionRenamedMsg('s1', null));
        self::assertNames(['tab-1' => Lang::t('tabs.name_new'), 'tab-2' => 'Front'], $app, 'cleared');

        [$same] = $app->update(new SessionRenamedMsg('unknown', 'x'));
        self::assertSame($app->deck, $same->deck, 'a session no tab runs changes nothing');
    }

    public function testOnlyADeckIsToldAndOnlyAboutAnotherSession(): void
    {
        $chat = new Chat(sessionStore: $this->store, currentSessionId: 's1');
        self::assertNull(SessionRenamedMsg::tell($chat, 's2', 'x'), 'no other tabs to tell');

        $hosted = $chat->withTabHosted(true);
        self::assertNull(SessionRenamedMsg::tell($hosted, 's1', 'x'), 'its own name is already on its model');
        $msg = SessionRenamedMsg::tell($hosted, 's2', 'x')?->__invoke();
        self::assertInstanceOf(SessionRenamedMsg::class, $msg);
        self::assertSame(['s2', 'x'], [$msg->sessionId, $msg->name]);
    }

    public function testTheFallbackAndTheSource(): void
    {
        $tab = new SessionTab(id: 't', sessionName: 'opened as');
        self::assertSame('opened as', SessionName::ofTab(null, $tab), 'no chat behind the tab yet');
        self::assertSame(Lang::t('tabs.name_new'), SessionName::ofTab(new Chat(), $tab), 'the chat is the source, not the copy');
        self::assertSame(Lang::t('tabs.name_new'), SessionName::shown("\e[2J\n"), 'a name that sanitizes to nothing');
        self::assertSame('Fix', SessionName::shown("Fix\u{E000}"));
    }
}
