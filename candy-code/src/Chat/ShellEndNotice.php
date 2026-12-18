<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

use SugarCraft\Code\Lang;

/**
 * The transcript line the human sees when one of the session's background
 * shells ends, in the user's language. The model's own message is
 * {@see \SugarCraft\Code\Background\ShellEndAnnouncement}; this is its
 * one-line twin, written beside it by
 * {@see \SugarCraft\Code\Chat\Handlers\HandlesShellEnds::takeShellEnds()}.
 */
final class ShellEndNotice
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $row a {@see \SugarCraft\Code\Background\BackgroundShellRegistry::takeEnded()} row
     */
    public static function line(array $row): string
    {
        $label = trim((string) ($row['label'] ?? ''));
        $shell = (string) ($row['id'] ?? '?') . ($label === '' ? '' : sprintf(" ('%s')", $label));
        $code = $row['exitCode'] ?? null;

        return match (true) {
            ($row['expired'] ?? false) === true => Lang::t('chat.background.shell.expired', ['shell' => $shell]),
            \is_int($code) => Lang::t('chat.background.shell.exited', ['shell' => $shell, 'code' => (string) $code]),
            default => Lang::t('chat.background.shell.ended', ['shell' => $shell]),
        };
    }
}
