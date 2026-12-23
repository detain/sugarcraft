<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

use SugarCraft\Plugins\Support\UnknownSettings;

/**
 * Every key the bundle reads from `channels.msteams`, so the channel can name the others at start.
 * A key that gets a reader belongs here too, or its first user is told it does nothing.
 */
final class KnownSettings
{
    private const AMBIENT = ['enabled' => true, 'maxMessages' => true, 'maxChars' => true, 'maxAgeSeconds' => true];

    private const THREAD_CONTEXT = ['enabled' => true];

    private const GROUP_ROWS = ['*' => ['policy' => true, 'requireMention' => true, 'allowFrom' => true]];

    private const OUTBOUND = ['typing' => true, 'textChunkLimit' => true, 'maxLinesPerMessage' => true];

    private const MEDIA = ['maxMb' => true];

    /** An account's row names what a face takes, which is flatter than the tree around it. */
    private const ACCOUNT = [
        'dmPolicy' => true,
        'dmScope' => true,
        'allowFrom' => true,
        'allowBots' => true,
        'ignoreOtherMentions' => true,
        'respondWithoutMention' => true,
        'botName' => true,
        'groupPolicy' => true,
        'groups' => self::GROUP_ROWS,
        'degraded' => true,
        'typing' => true,
        'outbound' => ['textChunkLimit' => true, 'maxLinesPerMessage' => true],
        'media' => self::MEDIA,
        // Who may answer is one list for the whole channel; it can't differ by account.
        'approvals' => ['ttlMinutes' => true],
        'streamReplies' => true,
        'ambient' => self::AMBIENT,
        'threadContext' => self::THREAD_CONTEXT,
    ];

    private const TREE = [
        'enabled' => true,
        'transport' => ['webhookPath' => true, 'authBaseUrl' => true, 'jwksUrl' => true, 'insecureLoopbackProxy' => true],
        'access' => [
            'dmPolicy' => true,
            'dmScope' => true,
            'allowFrom' => true,
            'allowBots' => true,
            'ignoreOtherMentions' => true,
            'respondWithoutMention' => true,
            'botName' => true,
        ],
        'groups' => ['groupPolicy' => true, 'rows' => self::GROUP_ROWS, 'degraded' => true],
        'outbound' => self::OUTBOUND,
        'media' => self::MEDIA,
        'approvals' => [
            'enabled' => true,
            'target' => true,
            'approvers' => true,
            'ttlMinutes' => true,
            'sessionFilter' => true,
            'agentFilter' => true,
        ],
        'queue' => ['mode' => true, 'debounceMs' => true, 'maxPending' => true],
        'streamReplies' => true,
        'ambient' => self::AMBIENT,
        'threadContext' => self::THREAD_CONTEXT,
        'accounts' => ['*' => self::ACCOUNT],
        // Access control reads its section itself; an unknown key in it keeps the channel from starting.
        'authorization' => true,
    ];

    /**
     * @param array<mixed> $settings the `channels.msteams` section
     *
     * @return list<string> the dotted names in it that nothing reads
     */
    public static function unknownIn(array $settings): array
    {
        return UnknownSettings::names($settings, self::TREE);
    }
}
