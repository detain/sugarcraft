<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Host\Commands\PermissionsCommand;
use SugarCraft\Code\Lang;

/**
 * An agent's `tools` list names something no tool of this build answers to.
 *
 * A RuntimeException, which every delegating caller already turns into a
 * refused run; its own type so the surfaces that switch a session's primary
 * agent can name the agent and the entry to fix in the user's language
 * instead of printing the developer-facing message.
 */
final class AgentGrantRefused extends \RuntimeException
{
    /** @param list<string> $declarations the entries that match nothing */
    public function __construct(
        public readonly string $agent,
        public readonly array $declarations,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** Why $agent cannot run, for a transcript row: this refusal's own words, or the message of any other. */
    public static function reason(\Throwable $refusal): string
    {
        return $refusal instanceof self
            ? Lang::t('host.agents.unknown_tools', [
                'tools' => implode(', ', array_map(PermissionsCommand::reportField(...), $refusal->declarations)),
            ])
            : PermissionsCommand::reportField($refusal->getMessage());
    }
}
