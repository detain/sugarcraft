<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

/**
 * Who a verified activity says it is from, and where Teams can be asked about them.
 *
 * Only a directory object id names a person. `from.id` is the bot's own handle for
 * them and stands for nobody in a directory, so it never fills in for a missing one.
 */
final class Sender
{
    private const OBJECT_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private function __construct(
        /** The Entra object id, in lower case: Teams does not promise one spelling. */
        public readonly string $objectId,
        /** `from.id`, which is what the member lookup takes. */
        public readonly string $teamsId,
        public readonly string $serviceUrl,
        /** The conversation or team whose members include this person. */
        public readonly string $memberOf,
    ) {
    }

    /**
     * Null when the activity does not say enough to look anybody up. Such a sender is
     * refused.
     *
     * @param array<mixed> $activity
     */
    public static function of(array $activity): ?self
    {
        $objectId = self::text($activity, 'from', 'aadObjectId');
        $teamsId = self::text($activity, 'from', 'id');
        $serviceUrl = \trim(self::text($activity, 'serviceUrl'));
        // A channel is asked about through its team, as Microsoft's own SDK does. Where
        // no team is named, a thread's id minus the thread is its channel.
        $memberOf = self::text($activity, 'channelData', 'team', 'id');
        if ($memberOf === '') {
            $memberOf = \explode(';messageid=', self::text($activity, 'conversation', 'id'), 2)[0];
        }
        if (\preg_match(self::OBJECT_ID, $objectId) !== 1 || $teamsId === '' || $serviceUrl === '' || $memberOf === '') {
            return null;
        }

        return new self(\strtolower($objectId), $teamsId, $serviceUrl, $memberOf);
    }

    /** @param array<mixed> $activity */
    private static function text(array $activity, string ...$path): string
    {
        $value = $activity;
        foreach ($path as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return \is_string($value) ? $value : '';
    }
}
