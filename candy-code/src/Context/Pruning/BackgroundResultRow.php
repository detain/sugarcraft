<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Pruning;

use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Background\BackgroundSession;

/**
 * A user-role row that carries settled background results rather than
 * anything a person typed: one or more {@see BackgroundSession::announcement()}s,
 * sent as a turn of their own or read by a running turn at a step boundary
 * ({@see BackgroundResultInbox::PREFIX}).
 *
 * WHY IT IS PRUNABLE. Prompts are never pruned: they are the user's word.
 * These rows are harness output, and each quotes a lane's whole report (up
 * to {@see BackgroundSession::ANNOUNCE_OUTPUT_MAX_CHARS} characters), so a
 * fleet conversation collects hundreds of them, and an agent that has acted
 * on a report needs only its gist. `Prune` therefore treats such a row like
 * a tool output: it can be replaced by a placeholder or a distillation, and
 * `Recall` brings it back word for word.
 */
final class BackgroundResultRow
{
    /** What a pruned row's placeholder names in the place of a tool. */
    public const TOOL = 'background result';

    private function __construct()
    {
    }

    /** Whether $content is a background-result row (its ref tag ignored). */
    public static function isOne(string $content): bool
    {
        $content = ltrim(RefTag::stripFrom($content));

        return str_starts_with($content, BackgroundResultInbox::PREFIX) || BackgroundSession::isAnnouncement($content);
    }

    /**
     * The stand-in "arguments" its placeholder names: the first session it
     * reports and how that one ended, the way a tool's placeholder names the
     * file it read.
     *
     * @return array{description?: string}
     */
    public static function arguments(string $content): array
    {
        return preg_match("/\\[Background session (\\S+) \\('[^\\n]*?'\\) ([^\\]\\n]+)\\]/", $content, $m) === 1
            ? ['description' => $m[1] . ' ' . $m[2]]
            : [];
    }
}
