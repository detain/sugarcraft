<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Role;
use SugarCraft\Core\Model;

/**
 * The last lines a TUI that failed leaves on the terminal: why it ended, where
 * the details are, and the command that brings the session back.
 */
final class FatalExit
{
    private function __construct()
    {
    }

    /** The Chat $model is or hosts. */
    public static function chatOf(?Model $model): ?Chat
    {
        return match (true) {
            $model instanceof App => $model->chat,
            $model instanceof Chat => $model,
            default => null,
        };
    }

    /**
     * The whole message, one fact per line. Lines end in `\r\n`: after a fatal
     * error the terminal can still be in raw mode, where `\n` alone does not
     * return the carriage.
     */
    public static function message(string $reason, ?string $log, ?Chat $chat): string
    {
        $lines = ['candy-code: ' . Lang::t('tui.fatal.reason', ['reason' => $reason])];
        if ($log !== null) {
            $lines[] = Lang::t('tui.fatal.log', ['log' => $log]);
        }
        $resume = self::resumeCommand($chat);
        if ($resume !== null) {
            $lines[] = Lang::t('tui.fatal.resume', ['command' => $resume]);
        }

        return "\r\n" . implode("\r\n", $lines) . "\r\n";
    }

    /** The command that reopens $chat's session, or null when nothing of it was kept. */
    public static function resumeCommand(?Chat $chat): ?string
    {
        $id = $chat?->currentSessionId();
        if ($chat === null || $id === null || $chat->incognito() || $chat->sessionStore() === null) {
            return null;
        }
        foreach ($chat->history as $message) {
            if ($message->role === Role::User) {
                $root = $chat->projectRoot();
                $elsewhere = $root !== '' && realpath($root) !== realpath((string) getcwd());

                return 'candy-code ' . ($elsewhere ? '--root ' . escapeshellarg($root) . ' ' : '') . '--resume ' . $id;
            }
        }

        return null;
    }
}
