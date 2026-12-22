<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionPrompt;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Protocol\RpcError;

/**
 * How a question of a turn on a server was settled, whichever answer counted.
 *
 * The server takes the first answer of any client. A terminal whose own came
 * later has already taken its prompt down, and would go on as if it had been
 * obeyed: the person would believe a call ran that somebody else refused. So
 * the settlement it reports is the server's, with a sentence for the
 * transcript that says so ({@see PermissionResolved::$notice}). What an
 * `always` granted is said here too, and only once the server has granted it:
 * the grant is the server's, and the terminal keeps none.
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
     * The settlement when $given is the answer that counted, by the server's
     * $result: for an `always`, with what the server says it granted, or what
     * became of saving it.
     *
     * @param array<string, mixed> $result the answer to `permission.respond`
     */
    public static function counted(PermissionResolved $given, ?PendingAsk $ask, array $result): PermissionResolved
    {
        if ($given->reply !== PermissionReply::Always) {
            return $given;
        }
        $saved = $given->save && \is_string($result['saved'] ?? null) ? $result['saved'] : '';
        // Granted at the strength the server says: a question it could not
        // remember was allowed once, and no row may promise more.
        if ((PermissionReply::tryFrom((string) ($result['reply'] ?? '')) ?? $given->reply) !== PermissionReply::Always) {
            return PermissionResolved::replied($given->askId, PermissionReply::Once, $given->note)->withNotice($saved);
        }

        $files = $ask?->isPolicyAsk() === true;
        // A server that does not name what it granted granted what it offered.
        $granted = \is_string($result['granted'] ?? null) ? $result['granted'] : (string) ($files
            ? PermissionPrompt::policyLabel($ask->policyScope[$given->scope === 'dir' ? 'dirs' : 'files'] ?? [])
            : ($ask?->alwaysScope['pattern'] ?? ''));
        $allowed = match (true) {
            $saved !== '' => $saved,
            $granted === '' => '',
            $files => Lang::t('chat.permission.remembered_path', ['scope' => $granted]),
            default => Lang::t('chat.permission.remembered', ['scope' => $granted]),
        };

        return $given->withNotice(\implode("\n", \array_filter([$allowed, $given->notice], static fn (string $line): bool => $line !== '')));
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
