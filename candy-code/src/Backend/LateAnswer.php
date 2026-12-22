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

        return PermissionResolved::replied($askId, $reply, $note, $scope, ($data['byUser'] ?? null) === true)
            ->withNotice(Lang::t('chat.permission.answered_elsewhere', ['tool' => $tool, 'answer' => self::inWords($reply, $note)]));
    }

    private static function inWords(PermissionReply $reply, string $note): string
    {
        return match (true) {
            $reply === PermissionReply::Always => Lang::t('chat.permission.answer.always'),
            $reply === PermissionReply::Once => Lang::t('chat.permission.answer.once'),
            $note === '' => Lang::t('chat.permission.answer.refused'),
            default => Lang::t('chat.permission.answer.refused_note', ['note' => $note]),
        };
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
     * it aged out, its turn ended, or this terminal may not answer. An error
     * that is not the server's word says nothing of the kind: the connection
     * was cut, and the answer may have counted.
     */
    public static function refused(PermissionResolved $given, string $tool, \Throwable $error): PermissionResolved
    {
        if (!$error instanceof RpcError) {
            return self::open($given, 'chat.permission.answer_unknown', $tool);
        }
        if ($error->kind === 'already_resolved' && \is_array($error->data['resolved'] ?? null)) {
            $settled = self::settlement($given->askId, $tool, $error->data['resolved']);
            if (!$settled->cancelled) {
                return $settled;
            }
        }
        $settled = PermissionResolved::cancelled($given->askId, $error->getMessage());
        if (self::isTheProgramsOwn($given)) {
            return $settled;
        }

        return $settled->withNotice(Lang::t('chat.permission.answer_not_counted', ['tool' => $tool, 'reason' => $error->getMessage()]));
    }

    /** $given was not sent: the connection is down. */
    public static function unsent(PermissionResolved $given, string $tool): PermissionResolved
    {
        return self::open($given, 'chat.permission.answer_unsent', $tool);
    }

    /** $given was cut off with the connection, and the server still has the question open. */
    public static function lost(PermissionResolved $given, string $tool): PermissionResolved
    {
        return self::open($given, 'chat.permission.answer_lost', $tool);
    }

    /**
     * The outcome of an answer of which nothing was known for a while: $settled
     * is its settlement by {@see counted()}, which has no words for an answer
     * that did just what it was pressed for.
     */
    public static function arrived(PermissionResolved $settled, string $tool): PermissionResolved
    {
        return $settled->notice !== '' || $settled->reply === null || self::isTheProgramsOwn($settled) ? $settled
            : $settled->withNotice(Lang::t('chat.permission.answer_arrived', ['tool' => $tool, 'answer' => self::inWords($settled->reply, $settled->note)]));
    }

    /**
     * The question is closed and the server refused to say more ($error):
     * $data is what it told every client when it was settled, if that was heard.
     *
     * @param array<string, mixed>|null $data
     */
    public static function closed(PermissionResolved $given, string $tool, \Throwable $error, ?array $data): PermissionResolved
    {
        if ($error instanceof RpcError && $error->kind === 'already_resolved') {
            return self::refused($given, $tool, $error);
        }

        return $data !== null && ($data['cancelled'] ?? false) !== true && !self::isTheProgramsOwn($given)
            ? self::settlement($given->askId, $tool, $data)->withNotice(Lang::t('chat.permission.answer_closed_as', [
                'tool' => $tool,
                'answer' => self::inWords(PermissionReply::tryFrom((string) ($data['reply'] ?? '')) ?? PermissionReply::Reject, (string) ($data['note'] ?? '')),
            ]))
            : self::open($given, 'chat.permission.answer_closed', $tool);
    }

    /** A question that was up here was closed while the connection was down, and nothing says how. */
    public static function closedUnseen(string $askId, string $tool): PermissionResolved
    {
        return PermissionResolved::cancelled($askId)->withNotice(Lang::t('chat.permission.answer_closed', ['tool' => $tool]));
    }

    /** Nothing is decided as far as this terminal knows; $key says why, to a person who answered. */
    private static function open(PermissionResolved $given, string $key, string $tool): PermissionResolved
    {
        $settled = PermissionResolved::cancelled($given->askId, $given->note);

        return self::isTheProgramsOwn($given) ? $settled : $settled->withNotice(Lang::t($key, ['tool' => $tool]));
    }

    /**
     * A refusal the program sent for a turn nobody waits for anymore: what
     * became of it is no news to anyone.
     */
    private static function isTheProgramsOwn(PermissionResolved $given): bool
    {
        return $given->reply === PermissionReply::Reject && !$given->byUser;
    }
}
