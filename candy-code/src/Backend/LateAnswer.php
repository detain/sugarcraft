<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Protocol\RpcError;

/**
 * How a question of a turn on a server was settled when the answer that
 * counted is not the one given at this terminal.
 *
 * The server takes the first answer of any client. A terminal whose own came
 * later has already taken its prompt down, and would go on as if it had been
 * obeyed: the person would believe a call ran that somebody else refused. So
 * the settlement it reports is the server's, with a sentence for the
 * transcript that says so ({@see PermissionResolved::$notice}).
 */
final class LateAnswer
{
    private function __construct()
    {
    }

    /**
     * The settlement in $data: the data of `permission.resolved`, and the
     * `resolved` of an `already_resolved` refusal.
     *
     * @param array<string, mixed> $data
     */
    public static function settlement(string $askId, string $tool, array $data): PermissionResolved
    {
        $reply = PermissionReply::tryFrom(\is_string($data['reply'] ?? null) ? $data['reply'] : '');
        $note = \is_string($data['note'] ?? null) ? $data['note'] : '';
        if ($reply === null || ($data['cancelled'] ?? false) === true) {
            return PermissionResolved::cancelled($askId, $note);
        }
        $scope = \in_array($data['scope'] ?? null, ['file', 'dir'], true) ? (string) $data['scope'] : '';

        $answer = match (true) {
            $reply === PermissionReply::Always => Lang::t('chat.permission.answer.always'),
            $reply === PermissionReply::Once => Lang::t('chat.permission.answer.once'),
            $note === '' => Lang::t('chat.permission.answer.refused'),
            default => Lang::t('chat.permission.answer.refused_note', ['note' => $note]),
        };

        return PermissionResolved::replied($askId, $reply, $note, $scope, ($data['byUser'] ?? null) === true)
            ->withNotice(Lang::t('chat.permission.answered_elsewhere', ['tool' => $tool, 'answer' => $answer]));
    }

    /**
     * What became of the question $given answered, when the server refused
     * that answer with $error. Unless somebody else answered it, nobody has:
     * it aged out, its turn ended, or this terminal may not answer.
     */
    public static function refused(PermissionResolved $given, string $tool, \Throwable $error): PermissionResolved
    {
        if ($error instanceof RpcError && $error->kind === 'already_resolved' && \is_array($error->data['resolved'] ?? null)) {
            $settled = self::settlement($given->askId, $tool, $error->data['resolved']);
            if (!$settled->cancelled) {
                return $settled;
            }
        }
        $settled = PermissionResolved::cancelled($given->askId, $error->getMessage());
        // A refusal the program sent for a turn nobody waits for anymore is
        // no news to anyone when it comes too late.
        if ($given->reply === PermissionReply::Reject && !$given->byUser) {
            return $settled;
        }

        return $settled->withNotice(Lang::t('chat.permission.answer_not_counted', ['tool' => $tool, 'reason' => $error->getMessage()]));
    }
}
