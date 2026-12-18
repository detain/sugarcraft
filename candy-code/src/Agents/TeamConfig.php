<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * Configuration for team behavior in candy-code.
 *
 * Controls team size limits, task assignment strategy, and messaging between
 * teammates. All values are immutable after construction — use with*()
 * methods to produce derived instances. The on-disk location of the team
 * mailboxes is owned by {@see Team} (which builds {@see Mailbox}), not by
 * this config.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final readonly class TeamConfig
{
    public function __construct(
        /**
         * Maximum number of teammates allowed in a team (excluding the lead),
         * or null for no cap — the default. A team the model sizes itself
         * (`max_teammates` on the Team tool's `create`) is the operator's
         * stated limit; nothing is imposed when none was stated.
         */
        public ?int $maxTeammates = null,

        /**
         * How long, in seconds, a teammate may hold a claimed task before
         * the claim reads as overdue ({@see TeamManager::overdueSeconds()}).
         * Nothing is failed or stopped automatically: the Team tool's `list`
         * marks the claim overdue, and the lead may `release` it. `0` never
         * marks one. The name is historical — it marks a held claim, and it
         * has nothing to do with the per-agent wall-clock bounds, which no
         * longer carry any default (an agent without a `timeout:` runs
         * unbounded).
         */
        public int $defaultTimeoutSeconds = 600,

        /**
         * When true, teammates can send messages to each other directly.
         * When false, all communication must go through the team lead.
         */
        public bool $allowPeerMessaging = true,

        /**
         * When true, an idle teammate is handed the next unblocked task on
         * the board. When false, tasks stay pending on the board until a
         * teammate claims one by name.
         */
        public bool $autoAssignTasks = true,
    ) {}

    /**
     * Create a new config with a different maxTeammates value.
     */
    public function withMaxTeammates(?int $maxTeammates): self
    {
        return new self(
            maxTeammates: $maxTeammates,
            defaultTimeoutSeconds: $this->defaultTimeoutSeconds,
            allowPeerMessaging: $this->allowPeerMessaging,
            autoAssignTasks: $this->autoAssignTasks,

        );
    }

    /**
     * Create a new config with a different defaultTimeoutSeconds value.
     */
    public function withDefaultTimeoutSeconds(int $defaultTimeoutSeconds): self
    {
        return new self(
            maxTeammates: $this->maxTeammates,
            defaultTimeoutSeconds: $defaultTimeoutSeconds,
            allowPeerMessaging: $this->allowPeerMessaging,
            autoAssignTasks: $this->autoAssignTasks,

        );
    }

    /**
     * Create a new config with a different allowPeerMessaging value.
     */
    public function withAllowPeerMessaging(bool $allowPeerMessaging): self
    {
        return new self(
            maxTeammates: $this->maxTeammates,
            defaultTimeoutSeconds: $this->defaultTimeoutSeconds,
            allowPeerMessaging: $allowPeerMessaging,
            autoAssignTasks: $this->autoAssignTasks,

        );
    }

    /**
     * Create a new config with a different autoAssignTasks value.
     */
    public function withAutoAssignTasks(bool $autoAssignTasks): self
    {
        return new self(
            maxTeammates: $this->maxTeammates,
            defaultTimeoutSeconds: $this->defaultTimeoutSeconds,
            allowPeerMessaging: $this->allowPeerMessaging,
            autoAssignTasks: $autoAssignTasks,

        );
    }

}
