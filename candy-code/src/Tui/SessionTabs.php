<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use DateTimeImmutable;

/**
 * Immutable collection of session tabs with focus management and keybinding support.
 *
 * Manages a list of open sessions as tabs, each with its own identity,
 * scrollback, agent-view state, and input focus. Tab switching is driven
 * by CTRL+TAB / CTRL+SHIFT+TAB key events.
 *
 * Mirrors charmbracelet/crush SessionTabs.
 *
 * CC2-TABS note: the strip's RENDER half now lives in
 * {@see SessionTabStrip} (sugar-widgets Tabs, drawn by Renderer::
 * renderSessionTabStrip). This class keeps the domain ledger — the open-tab
 * ring, richer per-tab state (summary/attention/detach/activity) the widget
 * bar has no concept of — and the raw-byte chord tables below, which are a
 * wire-decode service for {@see \SugarCraft\Code\App\Tabs\SessionDeck}'s
 * cycle and raw-byte callers; sugar-widgets Binding matches KeyMsg objects,
 * not byte strings, so the contract deliberately stays here.
 */
final class SessionTabs
{
    /** Key code for Ctrl+Tab (forward tab cycle). */
    public const CTRL_TAB = "\x1b[1;5I";

    /** Key code for Ctrl+Shift+Tab (backward tab cycle). */
    public const CTRL_SHIFT_TAB = "\x1b[1;6I";

    /**
     * Every byte sequence that means Ctrl+Tab. The synthetic CTRL_TAB comes
     * first; the rest are the encodings the repo's decoders name for Tab with
     * the Ctrl modifier (mod field 5 = 1 + CTRL):
     *   - kitty CSI-u `CSI 9;5u`: sugar-core/src/InputReader.php
     *     (decodeKittyKey, code 9 => Tab) and sugar-input/src/EscapeDecoder.php
     *     (kittyKeyCodeToName, code 9 => 'Tab'). The live path already decodes
     *     this form to KeyMsg(Tab, ctrl) before handleKey() sees anything, so
     *     this entry serves callers that pass raw bytes.
     *   - xterm modifyOtherKeys `CSI 27;5;9~`: sugar-input/src/EscapeDecoder.php
     *     (the `^27;(\d+);(\d+)~$` arm and modifyOtherKeysName, keysym 9 =>
     *     'Tab'). sugar-core's InputReader decodes this form too
     *     (decodeModifyOtherKeys), so the live path delivers KeyMsg(Tab, ctrl)
     *     to handleKey() and this entry serves raw-byte callers as well.
     *     App::init() negotiates kitty DISAMBIGUATE and deliberately not
     *     modifyOtherKeys (candy-code/src/App/App.php, the CSI > 1 u push), so
     *     this app does not ask a terminal for the xterm form; a terminal that
     *     sends it anyway still reaches the tab switch.
     *
     * @var list<string>
     */
    private const CTRL_TAB_KEYS = [self::CTRL_TAB, "\x1b[9;5u", "\x1b[27;5;9~"];

    /**
     * Every byte sequence that means Ctrl+Shift+Tab. Same decoders as
     * CTRL_TAB_KEYS with mod field 6 (1 + SHIFT + CTRL).
     *
     * @var list<string>
     */
    private const CTRL_SHIFT_TAB_KEYS = [self::CTRL_SHIFT_TAB, "\x1b[9;6u", "\x1b[27;6;9~"];

    /** @var array<string, SessionTab> Tab lookup by id */
    private readonly array $tabsById;

    /** @var list<string> Ordered list of tab ids */
    private readonly array $tabIds;

    /**
     * Initialize with one default "main" tab.
     */
    public function __construct(
        array $tabsById = [],
        array $tabIds = [],
    ) {
        if ($tabsById === [] && $tabIds === []) {
            $mainTab = new SessionTab(
                id: $this->generateId(),
                sessionName: 'main',
                isActive: true,
                lastActivityAt: new DateTimeImmutable(),
                agentSummary: null,
                isDetached: false,
            );

            $this->tabsById = [$mainTab->id => $mainTab];
            $this->tabIds = [$mainTab->id];
        } else {
            $this->tabsById = $tabsById;
            $this->tabIds = $tabIds;
        }
    }

    /**
     * Private method for building new instances from existing state.
     * Follows the standard mutate() pattern.
     *
     * @param array<string, SessionTab> $tabsById
     * @param list<string>               $tabIds
     */
    private function mutate(array $changes): static
    {
        $state = [
            'tabsById' => $this->tabsById,
            'tabIds' => $this->tabIds,
        ];

        return new self(...array_merge($state, $changes));
    }

    /**
     * Return all tabs in creation order.
     *
     * @return array<SessionTab>
     */
    public function tabs(): array
    {
        $result = [];
        foreach ($this->tabIds as $id) {
            $result[] = $this->tabsById[$id];
        }

        return $result;
    }

    /**
     * Return the currently focused tab or null if none.
     */
    public function activeTab(): ?SessionTab
    {
        foreach ($this->tabsById as $tab) {
            if ($tab->isActive) {
                return $tab;
            }
        }

        return null;
    }

    /**
     * Open a new tab and return a new SessionTabs instance.
     *
     * The new tab becomes active; the previously active tab loses focus.
     */
    public function openTab(string $sessionId, string $sessionName): self
    {
        // Deactivate current active tab
        $updatedTabs = [];
        foreach ($this->tabsById as $id => $tab) {
            $updatedTabs[$id] = $tab->isActive
                ? $tab->withActive(false)
                : $tab;
        }

        $newTab = new SessionTab(
            id: $sessionId,
            sessionName: $sessionName,
            isActive: true,
            lastActivityAt: new DateTimeImmutable(),
            agentSummary: null,
            isDetached: false,
        );

        $updatedTabs[$sessionId] = $newTab;

        return $this->mutate(['tabsById' => $updatedTabs, 'tabIds' => [...$this->tabIds, $sessionId]]);
    }

    /**
     * Close a tab by id and return a new SessionTabs instance.
     *
     * If the closing tab is active, the next available tab becomes active.
     * At least one tab is always kept — closing the last tab is a no-op.
     */
    public function closeTab(string $id): self
    {
        // Cannot close the last tab
        if (count($this->tabIds) <= 1) {
            return $this;
        }

        if (!isset($this->tabsById[$id])) {
            return $this;
        }

        $wasActive = $this->tabsById[$id]->isActive;

        // Build new tabsById without the closed tab
        $newTabsById = array_filter(
            $this->tabsById,
            static fn(SessionTab $tab): bool => $tab->id !== $id,
        );

        $newTabIds = array_values(array_filter(
            $this->tabIds,
            static fn(string $tabId): bool => $tabId !== $id,
        ));

        // If we closed the active tab, activate the next one in order
        if ($wasActive && count($newTabIds) > 0) {
            $closedIndex = array_search($id, $this->tabIds, true);
            // Middle tab: successor is at $closedIndex in new array (shifted left)
            // Last tab: no successor, so activate predecessor at $closedIndex - 1
            $nextIndex = $closedIndex < count($newTabIds)
                ? $closedIndex
                : $closedIndex - 1;
            $nextActiveId = $newTabIds[$nextIndex];
            $newTabsById[$nextActiveId] = $newTabsById[$nextActiveId]->withActive(true);
        }

        return $this->mutate(['tabsById' => $newTabsById, 'tabIds' => $newTabIds]);
    }

    /**
     * Switch input focus to the specified tab and return a new instance.
     */
    public function setActiveTab(string $id): self
    {
        if (!isset($this->tabsById[$id])) {
            return $this;
        }

        $updatedTabs = [];
        foreach ($this->tabsById as $tabId => $tab) {
            $updatedTabs[$tabId] = $tab->withActive($tabId === $id);
        }

        return $this->mutate(['tabsById' => $updatedTabs, 'tabIds' => $this->tabIds]);
    }

    /**
     * Mark a tab as detached (background session) and return a new instance.
     */
    public function detachTab(string $id): self
    {
        if (!isset($this->tabsById[$id])) {
            return $this;
        }

        $tab = $this->tabsById[$id];

        return $this->mutate(['tabsById' => [...$this->tabsById, $id => $tab->withDetached(true)], 'tabIds' => $this->tabIds]);
    }

    /**
     * Mark a tab as re-attached and return a new instance.
     */
    public function reattachTab(string $id): self
    {
        if (!isset($this->tabsById[$id])) {
            return $this;
        }

        $tab = $this->tabsById[$id];

        return $this->mutate(['tabsById' => [...$this->tabsById, $id => $tab->withDetached(false)], 'tabIds' => $this->tabIds]);
    }

    /**
     * Rename a tab's session and return a new instance.
     */
    public function renameTab(string $id, string $sessionName): self
    {
        $tab = $this->tabsById[$id] ?? null;
        if ($tab === null || $tab->sessionName === $sessionName) {
            return $this;
        }

        return $this->mutate(['tabsById' => [...$this->tabsById, $id => $tab->withName($sessionName)], 'tabIds' => $this->tabIds]);
    }

    /**
     * Update the agent summary text for a tab and return a new instance.
     */
    public function updateTabSummary(string $id, string $summary): self
    {
        if (!isset($this->tabsById[$id])) {
            return $this;
        }

        $tab = $this->tabsById[$id];

        return $this->mutate(['tabsById' => [...$this->tabsById, $id => $tab->withSummary($summary)], 'tabIds' => $this->tabIds]);
    }

    /**
     * Write a tab's background attention state and return a new instance.
     *
     * Lives next to detach/reattach: the deck sets a state when work
     * lands on a tab the user is not looking at, and the renderer reads
     * it off {@see SessionTab::$attention}.
     */
    public function updateTabAttention(string $id, string $attention): self
    {
        if (!isset($this->tabsById[$id])) {
            return $this;
        }

        $tab = $this->tabsById[$id];

        return $this->mutate(['tabsById' => [...$this->tabsById, $id => $tab->withAttention($attention)], 'tabIds' => $this->tabIds]);
    }

    /**
     * Return the number of open tabs.
     */
    public function count(): int
    {
        return count($this->tabIds);
    }

    /**
     * Process a key event for tab switching.
     *
     * Returns a new SessionTabs instance if the key triggered a tab switch,
     * or null if the key was not recognized as a tab navigation key.
     */
    public function handleKey(string $key): ?self
    {
        if (\in_array($key, self::CTRL_TAB_KEYS, true)) {
            return $this->cycleForward();
        }

        if (\in_array($key, self::CTRL_SHIFT_TAB_KEYS, true)) {
            return $this->cycleBackward();
        }

        return null;
    }

    /**
     * Cycle focus to the next tab (wraps around).
     */
    private function cycleForward(): self
    {
        $activeId = $this->activeTab()?->id;

        if ($activeId === null || count($this->tabIds) <= 1) {
            return $this;
        }

        $currentIndex = array_search($activeId, $this->tabIds, true);
        $nextIndex = ($currentIndex + 1) % count($this->tabIds);
        $nextId = $this->tabIds[$nextIndex];

        return $this->setActiveTab($nextId);
    }

    /**
     * Cycle focus to the previous tab (wraps around).
     */
    private function cycleBackward(): self
    {
        $activeId = $this->activeTab()?->id;

        if ($activeId === null || count($this->tabIds) <= 1) {
            return $this;
        }

        $currentIndex = array_search($activeId, $this->tabIds, true);
        $prevIndex = ($currentIndex - 1 + count($this->tabIds)) % count($this->tabIds);
        $prevId = $this->tabIds[$prevIndex];

        return $this->setActiveTab($prevId);
    }

    /**
     * Generate a unique id for a new tab.
     */
    private function generateId(): string
    {
        return 'tab_' . bin2hex(random_bytes(8));
    }
}
