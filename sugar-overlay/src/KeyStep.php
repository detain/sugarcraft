<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

/**
 * What one keystroke did to a modal: keep it (replaced by `$next`) or close
 * it, plus an optional command for the host to run.
 *
 * This VO replaces the interface's `array{0: ?Modal, 1: ?\Closure}` return
 * (sugar-overlay-047). The two `handleKey()` doors were positionally
 * opposite: here slot 0 was the nullable modal (null meaning "close"), while
 * {@see ModalStack::handleKey()} led with a never-null stack — glue that
 * destructured one door's tuple into the other's shape swapped meanings no
 * static analysis could catch. The states are now named at the construction
 * site (`keep()`/`close()`) and read through `closed()`, and the stack door
 * answers a different type ({@see StackStep}), so the two can no longer be
 * confused for each other.
 */
final readonly class KeyStep
{
    private function __construct(
        public ?Modal $next,
        public ?\Closure $cmd,
    ) {
    }

    /** Keep the modal on top, replacing it with $modal; $cmd runs on the host. */
    public static function keep(Modal $modal, ?\Closure $cmd = null): self
    {
        return new self($modal, $cmd);
    }

    /** Close this modal (the stack pops it); $cmd still reaches the host. */
    public static function close(?\Closure $cmd = null): self
    {
        return new self(null, $cmd);
    }

    /** True when the modal asked to be popped — the named state of close(). */
    public function closed(): bool
    {
        return $this->next === null;
    }
}
