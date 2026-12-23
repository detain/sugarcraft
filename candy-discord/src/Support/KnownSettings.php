<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

use SugarCraft\Plugins\Support\UnknownSettings;

/**
 * Every key the bundle reads from `channels.discord`, so the channel can name the others at start.
 * A key that gets a reader belongs here too, or its first user is told it does nothing.
 */
final class KnownSettings
{
    private const GUILD_ROWS = ['*' => ['policy' => true, 'allowChannels' => true, 'requireMention' => true]];

    private const MEDIA = ['maxMb' => true, 'maxTotalMb' => true, 'images' => true, 'documents' => true];

    /** An account's row names what a face takes, which is flatter than the tree around it. */
    private const ACCOUNT = [
        'dmPolicy' => true,
        'dmScope' => true,
        'allowFrom' => true,
        'allowBots' => true,
        'ignoreOtherMentions' => true,
        'respondWithoutMention' => true,
        'groupPolicy' => true,
        'guilds' => self::GUILD_ROWS,
        'typing' => true,
        'suppressEmbeds' => true,
        'outbound' => ['textChunkLimit' => true, 'maxLinesPerMessage' => true],
        'media' => self::MEDIA,
        // Who may answer is one list for the whole channel; it can't differ by account.
        'approvals' => ['ttlMinutes' => true],
        'approvalRoster' => true,
        'appCommands' => true,
        'slashEphemeral' => true,
    ];

    private const TREE = [
        'enabled' => true,
        'transport' => ['apiBaseUrl' => true, 'gatewayUrl' => true, 'insecureLoopbackProxy' => true],
        'intents' => ['messageContent' => true],
        'access' => [
            'dmPolicy' => true,
            'dmScope' => true,
            'allowFrom' => true,
            'allowBots' => true,
            'ignoreOtherMentions' => true,
            'respondWithoutMention' => true,
            // Read beside the top-level `accounts`, which wins.
            'accounts' => ['*' => self::ACCOUNT],
        ],
        'guilds' => ['groupPolicy' => true, 'rows' => self::GUILD_ROWS],
        'threads' => ['enabled' => true, 'idleHours' => true],
        'queue' => ['mode' => true, 'debounceMs' => true, 'maxPending' => true],
        'outbound' => ['typing' => true, 'suppressEmbeds' => true, 'textChunkLimit' => true, 'maxLinesPerMessage' => true],
        'media' => self::MEDIA,
        'approvals' => [
            'enabled' => true,
            'open' => true,
            'target' => true,
            'approvers' => true,
            'ttlMinutes' => true,
            'sessionFilter' => true,
            'agentFilter' => true,
        ],
        'slash' => ['deploy' => true, 'ephemeral' => true],
        'accounts' => ['*' => self::ACCOUNT],
    ];

    /**
     * @param array<mixed> $settings the `channels.discord` section
     *
     * @return list<string> the dotted names in it that nothing reads
     */
    public static function unknownIn(array $settings): array
    {
        return UnknownSettings::names($settings, self::TREE);
    }
}
