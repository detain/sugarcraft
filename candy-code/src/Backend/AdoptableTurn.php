<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Host\SessionEvent;

/**
 * A turn a `command.exec` started on the server (`/init`, `/review`, …), kept
 * for the window that typed the command: it follows that turn as its own,
 * though it never sent the prompt. Or the workflow run it started there, which
 * holds the session as a turn does but has no turn id ({@see asRun()}).
 *
 * The server writes the turn's first events — a question among them — before
 * the answer that names it, so what the session says is kept from before the
 * command goes out until {@see RemoteBackend} takes the turn over.
 *
 * MUTABLE ON PURPOSE: it is a listener with what it heard.
 */
final class AdoptableTurn
{
    /** @var list<array<string, mixed>> */
    private array $heard = [];

    private ?\Closure $detach;

    /** @var array<string, mixed> */
    private array $admission = [];

    private string $prompt = '';

    private bool $isRun = false;

    private function __construct(RemoteSessionHost $host)
    {
        $sessionId = $host->sessionId();
        $this->detach = $host->onEvent(function (array $envelope) use ($sessionId): void {
            if (($envelope['sessionId'] ?? null) === $sessionId) {
                $this->hear($envelope);
            }
        });
    }

    /** Listen to $host's session from now on. */
    public static function listen(RemoteSessionHost $host): self
    {
        return new self($host);
    }

    /** @param array<string, mixed> $envelope */
    private function hear(array $envelope): void
    {
        $this->heard[] = $envelope;
        // Its turn is over: what comes after belongs to nobody here.
        if (($envelope['type'] ?? null) === SessionEvent::TURN_COMPLETED && ($envelope['turnId'] ?? null) === $this->turnId() && $this->turnId() !== null) {
            $this->forget();
        }
    }

    /**
     * The command's answer: $admission is what the server did with the prompt
     * it submitted, in `session.send`'s words.
     *
     * @param array<string, mixed> $admission
     */
    public function admitted(array $admission, string $prompt): void
    {
        $this->admission = $admission;
        $this->prompt = $prompt;
    }

    /** The command's answer: it started a run that holds the session, and there is no prompt. */
    public function asRun(): void
    {
        $this->isRun = true;
    }

    public function isRun(): bool
    {
        return $this->isRun;
    }

    /** @return array<string, mixed> */
    public function admission(): array
    {
        return $this->admission;
    }

    public function prompt(): string
    {
        return $this->prompt;
    }

    public function turnId(): ?string
    {
        return \is_string($this->admission['turnId'] ?? null) ? $this->admission['turnId'] : null;
    }

    /**
     * Stop listening and hand over what was heard, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function take(): array
    {
        $this->forget();
        $heard = $this->heard;
        $this->heard = [];

        return $heard;
    }

    private function forget(): void
    {
        if ($this->detach !== null) {
            ($this->detach)();
            $this->detach = null;
        }
    }
}
