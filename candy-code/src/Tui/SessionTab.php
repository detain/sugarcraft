<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use DateTimeImmutable;

/**
 * Immutable value object representing a single session tab.
 *
 * Each tab tracks its own session metadata including identity,
 * active state, detach/reattach lifecycle, agent summary text, and the
 * background attention state it advertises while parked.
 *
 * Mirrors charmbracelet/crush Tab.
 */
final class SessionTab
{
    /**
     * @param string                 $id            Unique tab identifier.
     * @param string                 $sessionName   Human-readable session name.
     * @param bool                   $isActive      Whether this tab currently has input focus.
     * @param DateTimeImmutable      $lastActivityAt Timestamp of last user or agent activity.
     * @param string|null            $agentSummary  Current agent summary text or null.
     * @param bool                   $isDetached    Whether the session is running in background.
     * @param string                 $attention     Background attention state while the tab is parked.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $sessionName,
        public readonly bool $isActive = false,
        public readonly DateTimeImmutable $lastActivityAt = new DateTimeImmutable(),
        public readonly ?string $agentSummary = null,
        public readonly bool $isDetached = false,
        public readonly string $attention = 'idle',
    ) {
    }

    /**
     * Create a new SessionTab with updated active state.
     */
    public function withActive(bool $isActive): self
    {
        return $this->mutate(['isActive' => $isActive]);
    }

    /**
     * Create a new SessionTab with updated detached state.
     */
    public function withDetached(bool $isDetached): self
    {
        return $this->mutate(['isDetached' => $isDetached]);
    }

    /**
     * Create a new SessionTab under a new session name.
     */
    public function withName(string $sessionName): self
    {
        return $this->mutate(['sessionName' => $sessionName]);
    }

    /**
     * Create a new SessionTab with updated agent summary.
     */
    public function withSummary(string $summary): self
    {
        return $this->mutate(['agentSummary' => $summary]);
    }

    /**
     * Create a new SessionTab with updated last activity timestamp.
     */
    public function withLastActivity(DateTimeImmutable $lastActivityAt): self
    {
        return $this->mutate(['lastActivityAt' => $lastActivityAt]);
    }

    /**
     * Create a new SessionTab carrying a background attention state.
     *
     * The value comes from SessionDeck's attention vocabulary; the tab
     * stores it verbatim because the renderer, not the value object,
     * decides what each state looks like.
     */
    public function withAttention(string $attention): self
    {
        return $this->mutate(['attention' => $attention]);
    }

    /**
     * Create a new instance with the given changes merged in.
     *
     * Mirrors the repo-wide immutable+fluent `mutate()` convention (see
     * sugar-style/src/Style.php, sugar-cellbuffer/src/Style.php) so every
     * `with*()` builds through a single point instead of hand-listing all
     * constructor params.
     *
     * @param array<string, mixed> $changes Key-value pairs to change
     */
    private function mutate(array $changes): static
    {
        return new static(...array_merge([
            'id' => $this->id,
            'sessionName' => $this->sessionName,
            'isActive' => $this->isActive,
            'lastActivityAt' => $this->lastActivityAt,
            'agentSummary' => $this->agentSummary,
            'isDetached' => $this->isDetached,
            'attention' => $this->attention,
        ], $changes));
    }

    /**
     * Return the tab id.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Return whether the tab is detached.
     */
    public function isDetached(): bool
    {
        return $this->isDetached;
    }

    /**
     * Return the agent summary.
     */
    public function agentSummary(): ?string
    {
        return $this->agentSummary;
    }

    /**
     * Return the session name.
     */
    public function sessionName(): string
    {
        return $this->sessionName;
    }

    /**
     * Return whether the tab is active.
     */
    public function isActive(): bool
    {
        return $this->isActive;
    }

    /**
     * Return the tab's background attention state.
     */
    public function attention(): string
    {
        return $this->attention;
    }
}
