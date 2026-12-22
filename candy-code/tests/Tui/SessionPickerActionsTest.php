<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\SessionTabState;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Tui\SessionTab;
use SugarCraft\Code\Tui\SessionTabs;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\SessionPicker;
use SugarCraft\Mouse\Zone;

/**
 * The session picker's row actions, carried out through Chat against a real
 * store (Appendix P §3.2): inline rename, the two-press delete and what it
 * does to children, pin, fork, archive / unarchive, the children toggle, the
 * Space preview, the branch filter's cached branch, and the mouse cluster.
 *
 * Fixture: three sessions created oldest first, so the list (newest first)
 * reads s3, s2, s1 and the current session s1 is the LAST row — the
 * highlighted row 0 is always someone else's.
 *
 * @internal
 */
final class SessionPickerActionsTest extends TestCase
{
    private SessionStore $store;

    protected function setUp(): void
    {
        $this->store = new SessionStore(':memory:');
        foreach (['s1' => 'First', 's2' => 'Second', 's3' => 'Third'] as $id => $name) {
            $this->store->createSession($id, 'p', 'm', null, $name);
        }
        // Process-wide click state: the zone scan and the press tracker.
        Renderer::scanner()->clear();
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    /** @param ?string $first the row expected highlighted on open; null skips the check */
    private function open(?Chat $chat = null, ?string $first = 's3'): Chat
    {
        $chat ??= (new Chat(history: [Message::user('hi')], backend: new EchoBackend(), sessionStore: $this->store, currentSessionId: 's1'))
            ->withSize(100, 30);
        [$open] = $chat->update(new KeyMsg(KeyType::Char, 'r', ctrl: true));
        $this->assertNotNull($open->sessionPicker(), 'fixture: Ctrl+R opens the picker');
        if ($first !== null) {
            $this->assertSame($first, $open->sessionPicker()->selectedSession()['sessionId'] ?? null, "fixture: {$first} is highlighted");
        }

        return $open;
    }

    /** @param list<KeyMsg|string> $keys */
    private function press(Chat $chat, array $keys): Chat
    {
        foreach ($keys as $key) {
            [$chat] = $chat->update(\is_string($key) ? self::key($key) : $key);
        }

        return $chat;
    }

    private static function key(string $name): KeyMsg
    {
        return match ($name) {
            'enter' => new KeyMsg(KeyType::Enter),
            'escape' => new KeyMsg(KeyType::Escape),
            'down' => new KeyMsg(KeyType::Down),
            'tab' => new KeyMsg(KeyType::Tab),
            'space' => new KeyMsg(KeyType::Space, ' '),
            'backspace' => new KeyMsg(KeyType::Backspace),
            default => new KeyMsg(KeyType::Char, $name),
        };
    }

    /** @return list<string> */
    private static function ids(Chat $chat): array
    {
        return array_column($chat->sessionPicker()?->filteredSessions() ?? [], 'sessionId');
    }

    // ── rename ───────────────────────────────────────────────────────────

    public function testInlineRenameSavesAUserTitleAndKeepsTheListOpen(): void
    {
        $renaming = $this->press($this->open(), ['r']);
        $this->assertSame(['id' => 's3', 'title' => 'Third'], $renaming->sessionPicker()?->renameTarget(), 'prefilled with the title');

        $saved = $this->press($renaming, ['backspace', 'backspace', 'backspace', 'backspace', 'backspace', 'N', 'e', 'w', 'enter']);

        $row = $this->store->getSession('s3');
        $this->assertSame('New', $row['name']);
        $this->assertSame('user', $row['title_source'], 'the auto-titler may not overwrite it');
        $this->assertNotNull($saved->sessionPicker(), 'the list stays up');
        $this->assertFalse($saved->sessionPicker()->isRenaming());
        $this->assertSame('New', $saved->sessionPicker()->selectedSession()['sessionName'] ?? null, 'the highlight follows the renamed row');
    }

    public function testEscCancelsTheRename(): void
    {
        $cancelled = $this->press($this->open(), ['r', 'x', 'escape']);

        $this->assertSame('Third', $this->store->getSession('s3')['name']);
        $this->assertFalse($cancelled->sessionPicker()?->isRenaming());
        $this->assertNotNull($cancelled->sessionPicker(), 'Esc leaves the rename, not the list');
    }

    public function testABlankTitleOnAnotherRowClearsItsNameBackToAutomatic(): void
    {
        $cleared = $this->press($this->open(), ['r', 'backspace', 'backspace', 'backspace', 'backspace', 'backspace', 'enter']);

        $row = $this->store->getSession('s3');
        $this->assertNull($row['name'], 'unnamed again, never a blank user title');
        $this->assertNull($row['title_source'], 'so the auto-titler may name it');
        $this->assertStringContainsString('Session name cleared', (string) $cleared->sessionPicker()?->notice());
    }

    public function testABlankTitleOnTheCurrentSessionAsksForARegeneratedName(): void
    {
        $onCurrent = $this->press($this->open(), ['down', 'down']);
        $this->assertSame('s1', $onCurrent->sessionPicker()?->selectedSession()['sessionId'] ?? null);

        // No title model in this fixture: the regenerate path leaves the name
        // alone and says why, rather than clearing it into a state nothing fills.
        $answered = $this->press($onCurrent, ['r', 'backspace', 'backspace', 'backspace', 'backspace', 'backspace', 'enter']);

        $this->assertSame('First', $this->store->getSession('s1')['name']);
        $this->assertStringContainsString('No title model', (string) $answered->sessionPicker()?->notice());
    }

    public function testRenamingTheCurrentSessionRenamesItOnScreenToo(): void
    {
        $open = $this->open();
        $onCurrent = $this->press($open, ['down', 'down']);
        $this->assertSame('s1', $onCurrent->sessionPicker()?->selectedSession()['sessionId'] ?? null);

        $saved = $this->press($onCurrent, ['r', '!', 'enter']);

        $this->assertSame('First!', $this->store->getSession('s1')['name']);
        $this->assertSame('First!', $saved->currentSessionName());
        $this->assertSame(\SugarCraft\Code\Session\TitleSource::User, $saved->currentSessionTitleSource(), 'latched as the user\'s name');
    }

    public function testARenameReachesTheTabOfEveryRenamedSession(): void
    {
        $tabs = (new SessionTabs(['s1' => new SessionTab(id: 's1', sessionName: 'First', isActive: true)], ['s1']))
            ->openTab('s3', 'Third')->setActiveTab('s1');
        $chat = (new Chat(backend: new EchoBackend(), sessionStore: $this->store, currentSessionId: 's1', currentSessionName: 'First', tabState: new SessionTabState(tabs: $tabs)))
            ->withSize(100, 30);
        $names = static fn (Chat $c): array => array_column($c->openTabs()->tabs(), 'sessionName', 'id');

        $other = $this->press($this->open($chat), ['r', '!', 'enter']);
        $this->assertSame(['s1' => 'First', 's3' => 'Third!'], $names($other), 'another open session, renamed from the list');

        // The session on screen: its tab must keep the new name once another
        // session is in front, so the tab itself is renamed.
        $own = $this->press($other, ['down', 'down', 'r', '+', 'enter']);
        $this->assertSame(['s1' => 'First+', 's3' => 'Third!'], $names($own));
        $this->assertSame(['s1' => '', 's3' => 'Third!'], $names($own->withCurrentSessionName(null)), 'a cleared name does not linger');
    }

    public function testSwitchingSessionsLoadsWhoNamedTheResumedSession(): void
    {
        $this->store->clearSessionName('s2');
        $this->store->renameSession('s2', 'Generated', \SugarCraft\Code\Session\TitleSource::Auto);
        $this->store->renameSession('s3', 'Mine', \SugarCraft\Code\Session\TitleSource::User);

        $onAuto = $this->press($this->open(), ['down', 'enter']);
        $this->assertSame('s2', $onAuto->currentSessionId());
        $this->assertSame(\SugarCraft\Code\Session\TitleSource::Auto, $onAuto->currentSessionTitleSource());

        $onUser = $this->press($this->open($onAuto, null), ['enter']);
        $this->assertSame('s3', $onUser->currentSessionId());
        $this->assertSame(\SugarCraft\Code\Session\TitleSource::User, $onUser->currentSessionTitleSource());
    }

    public function testEnterOnTheSessionOnScreenOnlyClosesTheList(): void
    {
        $chat = $this->press($this->open(), ['down', 'enter']);
        [$chat] = $chat->runCommand('/theme dracula');
        $open = $this->open($chat, null);
        for ($i = 0; $i < 5 && $open->sessionPicker()?->selectedSession()['sessionId'] !== 's2'; $i++) {
            $open = $this->press($open, ['down']);
        }
        $this->assertSame('s2', $open->sessionPicker()?->selectedSession()['sessionId'] ?? null, 'fixture');

        $after = $this->press($open, ['enter']);

        $this->assertNull($after->sessionPicker());
        $this->assertSame($open->history, $after->history, 'not even loaded again');
    }

    public function testTitlesAreSanitizedBeforeTheyAreStored(): void
    {
        $saved = $this->press($this->open(), ['r', "\u{E000}", 'enter']);
        $this->assertNotNull($saved->sessionPicker());

        $this->assertStringNotContainsString("\u{E000}", (string) $this->store->getSession('s3')['name']);
    }

    /**
     * m54: committing an inline rename INTO the reserved 'agent:' prefix
     * refuses through the handler's outer catch — the editor stays open with
     * the refusal notice, and the row keeps its stored name.
     */
    public function testInlineRenameIntoTheReservedAgentPrefixIsRefused(): void
    {
        $refused = $this->press($this->open(), [
            'r',
            'backspace', 'backspace', 'backspace', 'backspace', 'backspace',
            'a', 'g', 'e', 'n', 't', ':', 'x',
            'enter',
        ]);

        $this->assertStringContainsString('reserved for bridge channel policy', (string) $refused->sessionPicker()?->notice());
        $this->assertSame('Third', $this->store->getSession('s3')['name'], 'the row keeps its stored name');
        $this->assertTrue($refused->sessionPicker()?->isRenaming(), 'the editor stays open on refusal');
    }

    // ── delete ───────────────────────────────────────────────────────────

    public function testDeleteNeedsTwoPresses(): void
    {
        $armed = $this->press($this->open(), ['d']);
        $this->assertSame('s3', $armed->sessionPicker()?->armedDeleteId());
        $this->assertNotNull($this->store->getSession('s3'), 'one press deletes nothing');

        $deleted = $this->press($armed, ['d']);
        $this->assertNull($this->store->getSession('s3'));
        $this->assertSame(['s2', 's1'], self::ids($deleted), 'and the list is re-read');
        $this->assertStringContainsString('Deleted', (string) $deleted->sessionPicker()?->notice());
    }

    public function testAnyOtherKeyStandsTheDeleteDown(): void
    {
        $disarmed = $this->press($this->open(), ['d', 'down', 'd']);

        $this->assertNotNull($this->store->getSession('s3'));
        $this->assertSame('s2', $disarmed->sessionPicker()?->armedDeleteId(), 'the second d armed the new row instead');
        $this->assertNotNull($this->store->getSession('s2'));
    }

    public function testTheCurrentSessionCannotBeDeleted(): void
    {
        $refused = $this->press($this->open(), ['down', 'down', 'd', 'd']);

        $this->assertNotNull($this->store->getSession('s1'));
        $this->assertNull($refused->sessionPicker()?->armedDeleteId());
        $this->assertStringContainsString('session on screen', (string) $refused->sessionPicker()?->notice());
    }

    public function testDeleteTakesSubAgentChildrenAndDetachesBranches(): void
    {
        $sub = $this->store->createChildSession('s3', SessionKind::Subagent, 'explore', 'call-1', 'p', 'm');
        $branch = $this->store->forkSession('s3');
        $open = $this->press($this->open(null, $branch), ['down']);
        $this->assertSame('s3', $open->sessionPicker()?->selectedSession()['sessionId'] ?? null, 'fixture: the branch is newest');

        $this->press($open, ['d', 'd']);

        $this->assertNull($this->store->getSession('s3'));
        $this->assertNull($this->store->getSession($sub), 'a sub-agent child goes with its parent');
        $this->assertNotNull($this->store->getSession($branch), 'a branch is a conversation of its own and stays');
        $this->assertNull($this->store->getSession($branch)['parent_id'], 'detached');
    }

    public function testDeletingASessionThatHasATabClosesTheTab(): void
    {
        // ISS-102 (rv5-a): the picker took the row out of the store and the
        // tab strip kept pointing at the corpse — the header still read the
        // stale name, and switching to it resurrected a session the store no
        // longer has. One down lands on s2 (list is s3, s2, s1), dd deletes
        // it, and the s2 tab must go with it.
        $tab = new SessionTab(id: 's1', sessionName: 'First', isActive: true);
        $tabs = (new SessionTabs(['s1' => $tab], ['s1']))->openTab('s2', 'Second');
        $chat = (new Chat(
            history: [Message::user('hi')],
            backend: new EchoBackend(),
            sessionStore: $this->store,
            currentSessionId: 's1',
            tabState: new SessionTabState(tabs: $tabs),
        ))->withSize(100, 30);
        $this->assertSame(['s1', 's2'], array_column($chat->openTabs()->tabs(), 'id'), 'fixture: two tabs open');

        $after = $this->press($this->open($chat), ['down', 'd', 'd']);

        $this->assertNull($this->store->getSession('s2'), 'fixture: the store row is gone');
        $this->assertSame(['s1'], array_column($after->openTabs()->tabs(), 'id'), 'the dead sessions tab is gone with it');
        $this->assertStringContainsString('Deleted', (string) $after->sessionPicker()?->notice(), 'the same press still carries the notice');
    }

    public function testShiftDDeletesTheBranchesToo(): void
    {
        $branch = $this->store->forkSession('s3');
        $open = $this->press($this->open(null, $branch), ['down']);

        $this->press($open, ['d', 'D']);

        $this->assertNull($this->store->getSession('s3'));
        $this->assertNull($this->store->getSession($branch));
    }

    // ── pin, archive, fork ───────────────────────────────────────────────

    public function testPinMovesTheRowIntoThePinnedGroupAndTheHighlightFollows(): void
    {
        $open = $this->press($this->open(), ['down']);
        $this->assertSame('s2', $open->sessionPicker()?->selectedSession()['sessionId'] ?? null);

        $pinned = $this->press($open, ['p']);

        $this->assertSame(1, (int) $this->store->getSession('s2')['pinned']);
        $this->assertSame('s2', self::ids($pinned)[0], 'pinned rows list first');
        $this->assertSame('s2', $pinned->sessionPicker()?->selectedSession()['sessionId'] ?? null);
        $this->assertStringContainsString('Pinned', $pinned->sessionPicker()?->render(76, 24, Theme::byName('dark')) ?? '');

        $this->press($pinned, ['p']);
        $this->assertSame(0, (int) $this->store->getSession('s2')['pinned'], 'and p again unpins');
    }

    public function testArchiveHidesTheRowAndUBringsItBack(): void
    {
        $archived = $this->press($this->open(), ['x']);
        $this->assertNotNull($this->store->getSession('s3')['archived_at']);
        $this->assertNotContains('s3', self::ids($archived));

        $shown = $this->press($archived, ['a']);
        $this->assertTrue($shown->sessionPicker()?->showsArchived());
        $this->assertSame('s3', array_reverse(self::ids($shown))[0], 'archived rows list last, in their own group');

        $onIt = $this->press($shown, ['down', 'down']);
        $this->assertSame('s3', $onIt->sessionPicker()?->selectedSession()['sessionId'] ?? null);
        $this->press($onIt, ['u']);
        $this->assertNull($this->store->getSession('s3')['archived_at']);
    }

    public function testTheCurrentSessionCannotBeArchived(): void
    {
        $refused = $this->press($this->open(), ['down', 'down', 'x']);

        $this->assertNull($this->store->getSession('s1')['archived_at']);
        $this->assertStringContainsString('session on screen', (string) $refused->sessionPicker()?->notice());
    }

    public function testForkSwitchesToABranchOfTheHighlightedSession(): void
    {
        $forked = $this->press($this->open(), ['f']);

        $this->assertNull($forked->sessionPicker());
        $id = $forked->currentSessionId();
        $this->assertNotNull($id);
        $this->assertNotContains($id, ['s1', 's2', 's3']);
        $row = $this->store->getSession($id);
        $this->assertSame('s3', $row['parent_id']);
        $this->assertSame('branch', $row['kind']);
        $this->assertSame('Third (branch)', $forked->currentSessionName());
    }

    public function testForkIsRefusedMidTurn(): void
    {
        $chat = (new Chat(history: [Message::user('hi')], backend: new EchoBackend(), sessionStore: $this->store, currentSessionId: 's1', inFlight: true))
            ->withSize(100, 30);
        $refused = $this->press($this->open($chat), ['f']);

        $this->assertSame('s1', $refused->currentSessionId());
        $this->assertCount(3, $this->store->listSessions());
    }

    // ── children, preview, resume ────────────────────────────────────────

    public function testTabShowsSubAgentRowsAndEnterOnOneOpensItsAgentViewInsteadOfSwitching(): void
    {
        $sub = $this->store->createChildSession('s3', SessionKind::Subagent, 'explore', 'call-1', 'p', 'm', 'Map the flow');
        $shown = $this->press($this->open(), ['tab']);
        $this->assertSame(['s3', $sub, 's2', 's1'], self::ids($shown));

        $moved = $this->press($shown, ['down']);
        [$entered, $cmd] = $moved->update(self::key('enter'));

        $this->assertSame('s1', $entered->currentSessionId(), 'a sub-agent record is not switched to');
        $this->assertNull($entered->sessionPicker(), 'the picker gives way to the Agent View');
        // Roadmap P-C2: the shell opens the read-only Agent View on it.
        $this->assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        $this->assertInstanceOf(\SugarCraft\Code\App\OpenAgentViewMsg::class, $msg);
        $this->assertSame($sub, $msg->childSessionId);
        $this->assertSame('explore', $msg->name);
    }

    public function testSpaceLoadsTheLastMessagesIntoTheFooter(): void
    {
        $dir = sys_get_temp_dir() . '/crush_picker_preview_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        try {
            $store = new EnhancedSessionStore($dir . '/s.db');
            $store->createSession('old', 'p', 'm', null, 'Old');
            $store->saveTranscript('old', [
                ['role' => 'user', 'content' => "first\nquestion"],
                ['role' => 'user', 'content' => "<turn-context>\nbranch: main\n</turn-context>", 'userVisible' => false],
                // The model's prose before a tool call, on its hidden step
                // record: part of the conversation, so it previews.
                ['role' => 'assistant', 'content' => 'Reading it first.', 'userVisible' => false, 'stepId' => 's_p_1'],
                // The same, on a step compaction marked UI-only: still painted,
                // so still previewed. An app's own UI-only note is not.
                ['role' => 'assistant', 'content' => 'Then the tests.', 'userVisible' => false, 'stepId' => 's_p_2', 'uiOnly' => true],
                ['role' => 'assistant', 'content' => 'a local note', 'uiOnly' => true],
                ['role' => 'assistant', 'content' => "an \x1b[31manswer"],
            ]);
            $store->createSession('now', 'p', 'm', null, 'Now');
            $chat = (new Chat(history: [Message::user('hi')], sessionStore: $store, currentSessionId: 'now'))->withSize(100, 30);
            [$open] = $chat->update(new KeyMsg(KeyType::Char, 'r', ctrl: true));
            $open = $this->press($open, ['down']);
            $this->assertSame('old', $open->sessionPicker()?->selectedSession()['sessionId'] ?? null);

            $previewed = $this->press($open, ['space']);

            $this->assertSame(['you: first question', 'ai:  Reading it first.', 'ai:  Then the tests.', 'ai:  an answer'], $previewed->sessionPicker()?->preview()['lines'] ?? null);
            $plain = (string) preg_replace('/\x1b\[[0-9;:]*[A-Za-z]/', '', $previewed->sessionPicker()->render(76, 24, Theme::byName('dark')));
            $this->assertStringContainsString('you: first question', $plain);

            $moved = $this->press($previewed, ['k']);
            $this->assertNull($moved->sessionPicker()?->preview(), 'the preview belongs to its row');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testResumeReadsTheStoredNameNotTheDisplayLabel(): void
    {
        $this->store->createSession('s4', 'p', 'm');
        $resumed = $this->press($this->open(null, 's4'), ['enter']);
        $this->assertSame('s4', $resumed->currentSessionId());
        $this->assertNull($resumed->currentSessionName(), 'an unnamed row shows "(untitled …)" but stays unnamed');
    }

    // ── the branch filter reads HEAD once ───────────────────────────────

    public function testCtrlBFiltersToTheBranchReadWhenThePickerOpened(): void
    {
        $repo = sys_get_temp_dir() . '/crush_picker_branch_' . bin2hex(random_bytes(4));
        mkdir($repo . '/.git', 0700, true);
        file_put_contents($repo . '/.git/HEAD', "ref: refs/heads/feat/x\n");
        try {
            $this->store->createSession('on-x', 'p', 'm', null, 'On x', $repo, 'feat/x');
            $chat = (new Chat(history: [Message::user('hi')], sessionStore: $this->store, currentSessionId: 's1', projectRoot: $repo))
                ->withSize(100, 30);
            [$open] = $chat->update(new KeyMsg(KeyType::Char, 'r', ctrl: true));
            $this->assertSame('feat/x', $open->sessionPicker()?->currentBranch());

            // Switching branches after the picker opened changes nothing: the
            // answer was read once, so Ctrl+B runs no git and reads no file.
            file_put_contents($repo . '/.git/HEAD', "ref: refs/heads/other\n");
            [$filtered] = $open->update(new KeyMsg(KeyType::Char, 'b', ctrl: true));

            $this->assertSame('feat/x', $filtered->sessionPicker()?->branchFilter());
            $this->assertSame(['on-x'], self::ids($filtered));
        } finally {
            @unlink($repo . '/.git/HEAD');
            @rmdir($repo . '/.git');
            @rmdir($repo);
        }
    }

    public function testCtrlBOutsideAGitBranchSaysSo(): void
    {
        $chat = (new Chat(history: [Message::user('hi')], sessionStore: $this->store, currentSessionId: 's1', projectRoot: sys_get_temp_dir()))
            ->withSize(100, 30);
        [$open] = $chat->update(new KeyMsg(KeyType::Char, 'r', ctrl: true));
        $this->assertNull($open->sessionPicker()?->currentBranch(), 'fixture: the temp dir is not a work tree');

        [$after] = $open->update(new KeyMsg(KeyType::Char, 'b', ctrl: true));

        $this->assertNull($after->sessionPicker()?->branchFilter());
        $this->assertStringContainsString('git branch', (string) $after->sessionPicker()?->notice());
    }

    // ── mouse ────────────────────────────────────────────────────────────

    public function testClickingTheClusterRunsTheSameActionsAsTheKeys(): void
    {
        $open = $this->open();

        $pinned = $this->click($open, Renderer::SESSION_ACT_ZONE_PREFIX . '0:pin');
        $this->assertSame(1, (int) $this->store->getSession('s3')['pinned']);

        $row = $pinned->sessionPicker()?->selectedIndex();
        $armed = $this->click($pinned, Renderer::SESSION_ACT_ZONE_PREFIX . $row . ':delete');
        $this->assertSame('s3', $armed->sessionPicker()?->armedDeleteId(), 'the first ✕ arms');
        $deleted = $this->click($armed, Renderer::SESSION_ACT_ZONE_PREFIX . $row . ':delete');
        $this->assertNull($this->store->getSession('s3'), 'and the second deletes');
        $this->assertNotNull($deleted->sessionPicker());
    }

    public function testOnlyTheHighlightedRowCarriesTheCluster(): void
    {
        Renderer::render($this->open());

        $this->assertInstanceOf(Zone::class, Renderer::scanner()->get(Renderer::SESSION_ACT_ZONE_PREFIX . '0:rename'));
        $this->assertNull(Renderer::scanner()->get(Renderer::SESSION_ACT_ZONE_PREFIX . '1:rename'));
    }

    private function click(Chat $chat, string $zoneId): Chat
    {
        Renderer::render($chat);
        $zone = Renderer::scanner()->get($zoneId);
        $this->assertInstanceOf(Zone::class, $zone, "no '{$zoneId}' zone in the frame");

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$released] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        return $released;
    }
}
