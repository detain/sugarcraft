<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

use React\Promise\PromiseInterface;
use SugarCraft\Code\App\MentionsListedMsg;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Code\Chat;
use SugarCraft\Core\Cmd;

use function React\Promise\resolve;

/**
 * Lists the project's files again, off the event loop, once somebody types an
 * `@` after a turn that may have changed them.
 */
final class MentionRefresh
{
    private function __construct()
    {
    }

    /**
     * $cmd, with a refresh beside it when the list held for $chat's project is
     * stale and the caret is in a mention.
     */
    public static function beside(?\Closure $cmd, Chat $chat): ?\Closure
    {
        $root = $chat->projectRoot();
        if (!MentionIndex::wantsRefresh($root) || !$chat->mentionOwnsTab()) {
            return $cmd;
        }

        $refresh = Cmd::promise(static fn (): PromiseInterface => (MentionIndex::refresh($root) ?? resolve(null))
            ->then(static fn (): MentionsListedMsg => new MentionsListedMsg()));

        return $cmd === null ? $refresh : Cmd::batch($cmd, $refresh);
    }
}
