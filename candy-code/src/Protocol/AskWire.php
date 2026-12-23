<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Backend\PendingAsk;

/**
 * One open question as every client is sent it: the data of
 * `permission.requested` and `permission.asked`, a row of `permission.pending`
 * and of a snapshot's `pendingAsks`.
 *
 * One method for all of them, because a client draws the same card from any of
 * them: a field only the live event had was missing from the card of whoever
 * loaded the page after the question was put.
 */
final class AskWire
{
    private function __construct()
    {
    }

    /**
     * $ask as the `PendingAsk` of the protocol schema. An optional field the
     * question has no value for is left out, never sent empty.
     *
     * @return array<string, mixed>
     */
    public static function data(PendingAsk $ask): array
    {
        $choices = $ask->choices();
        $askedAt = $ask->askedAt();
        $origin = $ask->askedBy();

        return [
            'askId' => $ask->askId,
            'toolCallId' => $ask->toolCallId,
            'tool' => $ask->tool,
            'arguments' => $ask->arguments,
            'reason' => $ask->reason,
            'source' => $ask->source,
            'mode' => $ask->mode,
            'options' => $ask->suggestions,
            'alwaysScope' => $ask->alwaysScope,
        ] + ($origin === null ? [] : ['origin' => $origin->toArray()])
            + ($ask->principalId() === null ? [] : ['principalId' => $ask->principalId()])
            // The diff the server computed against the real files.
            + ($ask->diff === null ? [] : ['diff' => $ask->diff])
            // AskUser's own choices, read off the typed accessor, so a hook's
            // ask about an AskUser call carries none.
            + ($choices === [] ? [] : ['choices' => $choices])
            // What an `always` can be given for, so a client names the paths
            // it grants instead of offering a grant it cannot describe.
            + ($ask->policyScope === null ? [] : ['policyScope' => $ask->policyScope])
            + ($ask->alwaysAsks === '' ? [] : ['alwaysAsks' => $ask->alwaysAsks])
            + ($askedAt === null ? [] : ['askedAt' => $askedAt, 'expiresAt' => $askedAt + PendingAsk::EXPIRY_SECONDS]);
    }

    /**
     * {@see data()} for an answer that is encoded as it is: an empty map
     * stays `{}`, where an empty PHP array would become `[]`.
     *
     * @return array<string, mixed>
     */
    public static function row(PendingAsk $ask): array
    {
        $data = self::data($ask);
        foreach (['arguments', 'alwaysScope'] as $map) {
            if ($data[$map] === []) {
                $data[$map] = new \stdClass();
            }
        }

        return $data;
    }
}
