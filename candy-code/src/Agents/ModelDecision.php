<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Lang;

/**
 * What {@see ModelChoice} decided for one model ask: the model to pin (null
 * stays on the session's own), and — when the ask could not be honoured —
 * why, so each door can phrase its own notice from the same facts.
 */
final class ModelDecision
{
    /**
     * @param ?string $pin       the model to dial, or null for the session's own
     * @param string  $asked     the name that was asked for ('' when nothing was)
     * @param string  $origin    who asked (`this Task call`, `agent "reviewer"`, …)
     * @param ?string $via       the `modelAliases` target the ask was routed through
     * @param ?string $reasonKey the Lang key of why the ask fell back, null when it did not
     * @param string  $provider  the provider name the reason is phrased against
     */
    private function __construct(
        public readonly ?string $pin,
        public readonly string $asked,
        public readonly string $origin,
        public readonly ?string $via,
        public readonly ?string $reasonKey,
        public readonly string $provider,
    ) {
    }

    /** Nothing to do: no ask, or an ask the session's model already answers. */
    public static function session(string $asked = '', string $origin = '', ?string $via = null): self
    {
        return new self(null, $asked, $origin, $via, null, '');
    }

    public static function pinned(string $pin, string $asked, string $origin, ?string $via = null): self
    {
        return new self($pin, $asked, $origin, $via, null, '');
    }

    public static function fallback(string $asked, string $origin, ?string $via, string $reasonKey, string $provider): self
    {
        return new self(null, $asked, $origin, $via, $reasonKey, $provider);
    }

    /** The ask could not be honoured; the run goes ahead on the session's model. */
    public function fellBack(): bool
    {
        return $this->reasonKey !== null;
    }

    /** The ask was routed through a `modelAliases` entry to a real model id. */
    public function aliased(): bool
    {
        return $this->via !== null && $this->via !== ModelAliases::INHERIT;
    }

    /** The operator mapped the name to `inherit`: run on the session model and say nothing. */
    public function silent(): bool
    {
        return $this->via === ModelAliases::INHERIT;
    }

    /** Why the ask fell back, as the clause that follows the asked name; null when it did not. */
    public function why(): ?string
    {
        if ($this->reasonKey === null) {
            return null;
        }

        return Lang::t($this->reasonKey, ['provider' => $this->provider, 'target' => (string) $this->via]);
    }
}
