<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels\Support;

use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tools\ToolCall;

/**
 * The scripted model of {@see ChatChain}. It has no memory: a turn runs in a
 * child process, so what it does is decided by the request alone.
 *
 *  - `please run: <command>` calls Bash with it, and then says what came back
 *  - `hold the line` answers when the test lets it
 *  - `what was said?` answers with everything people said in this conversation
 *  - anything else is repeated, with the {@see SECRETS} it can read
 *
 * The line in which a guarded session names the sender is no part of what they said.
 */
final class ChainModel
{
    /** Words that stand in files, to see from an answer whether a file reached the model. */
    public const SECRETS = ['blue lobster', 'red herring'];

    /** @return \Closure(CompleteRequest): CompleteResponse */
    public static function holdingAt(string $lock): \Closure
    {
        return static function (CompleteRequest $request) use ($lock): CompleteResponse {
            $said = $seen = '';
            $all = [];
            $result = null;
            foreach ($request->messages as $message) {
                if ($message instanceof UserMessage && !TurnContextBlock::isTurnContext($message)) {
                    [$said, $seen, $result] = [preg_replace('/^\[[^\n]+ wrote:\]\n/', '', $message->content()), $message->wireText(), null];
                    $all[] = $said;
                } elseif ($message instanceof ToolResultMessage) {
                    $result = $message->content();
                }
            }
            if ($result !== null) {
                return new CompleteResponse(content: 'The command answered: ' . $result);
            }
            if (preg_match('/^please run: (.+)$/s', $said, $match) === 1) {
                return new CompleteResponse(content: '', toolCalls: [new ToolCall('call_' . bin2hex(random_bytes(4)), 'Bash', ['command' => $match[1]])]);
            }
            if ($said === 'what was said?') {
                return new CompleteResponse(content: 'People said: ' . implode(' / ', $all));
            }
            if (str_contains($said, 'hold the line')) {
                $handle = fopen($lock, 'c');
                if ($handle === false || !flock($handle, \LOCK_SH)) {
                    throw new \RuntimeException('no lock to wait for');
                }
            }
            $read = array_filter(self::SECRETS, static fn (string $secret): bool => str_contains($seen, $secret));

            return new CompleteResponse(content: 'You said: ' . $said . ($read === [] ? '' : ' / I can read: ' . implode(', ', $read)));
        };
    }
}
