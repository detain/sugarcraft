<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

/**
 * The key-handling half of the policy answer, kept out of Chat: which press
 * arms the directory question, which commits it, and where an abandoned
 * arming must be forgotten.
 *
 * `d` is only ever meaningful on a `protect-files` policy question, and it
 * takes two presses — the first arms (the modal row rewrites itself into the
 * confirmation), the second commits. Any other key disarms: the flag lives on
 * PermissionFlow and every path that is not the second press clears it, so a
 * stray `d` followed by typing can never leave a directory grant one
 * muscle-memory keystroke away.
 */
final class PolicyGrantKeys
{
    /** The mark written when the first `d` arms the directory answer. */
    public const ARMED = 'armed';

    private function __construct()
    {
    }

    /**
     * Did this key press land on a policy question's `d`? The caller has
     * already checked the question is a policy one; this answers whether the
     * press commits the armed directory answer or merely arms it.
     */
    public static function commits(?string $pending): bool
    {
        return $pending === self::ARMED;
    }

    /** The flag value a first `d` writes; the second `d` clears it by answering. */
    public static function arm(): string
    {
        return self::ARMED;
    }

    /**
     * What one key press does on a policy question whose subjects are
     * $policyScope: the scope word to answer with (`file` for `a`, `dir` for
     * the committing second `d`), {@see ARMED} for a first `d`, or null when
     * the key is not an answer here — so the arm rule disarms on it like any
     * other stray key.
     *
     * `a` answers only when the question HAS files: on a glob-only question
     * the modal shows no `a` row, and a live `a` there used to fall through
     * to a directory grant in one keystroke — exactly what the deliberate
     * double-press exists to prevent. `d` likewise needs a root to name.
     *
     * @param array{files?: list<string>, dirs?: list<string>} $policyScope
     */
    public static function press(string $rune, ?string $pending, array $policyScope): ?string
    {
        return match (true) {
            $rune === 'a' => ($policyScope['files'] ?? []) === [] ? null : self::scopeFor(false),
            $rune === 'd' && ($policyScope['dirs'] ?? []) !== [] => self::commits($pending) ? self::scopeFor(true) : self::ARMED,
            default => null,
        };
    }

    /**
     * The scope word `answerPermission` receives for a policy answer: `dir`
     * when the commit came from the second `d`, `file` otherwise. It is only
     * ever consulted for policy questions — an ordinary question's `always`
     * keeps its pattern meaning whatever this returns.
     */
    public static function scopeFor(bool $committedFromArm): string
    {
        return $committedFromArm ? 'dir' : 'file';
    }

    /**
     * The scope a settling answer carries. Policy questions record the kind
     * the human chose — `file` by default, `dir` for a committed second `d`;
     * every other answer settles with the empty string, so an ordinary row
     * can never read like a path answer. Mirrors the served runtime's
     * normalization in {@see \SugarCraft\Code\Host\SessionHost::answer()}.
     */
    public static function normalizeScope(bool $isPolicyAsk, ?string $scope, bool $isAlways): string
    {
        if (! $isPolicyAsk || ! $isAlways) {
            return '';
        }

        return $scope ?? '';
    }

    /** The transcript row a policy `always` leaves: a session grant, never saved. */
    public static function policyNotice(?string $remembered): array
    {
        if ($remembered === null) {
            return [];
        }

        return [\SugarCraft\Code\Message::notice(\SugarCraft\Code\Lang::t('chat.permission.remembered_path', ['scope' => $remembered]))];
    }
}
