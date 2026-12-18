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

    /**
     * Whether $content is a background-result row (its ref tag ignored).
     *
     * Detection is structural, not a text prefix: the WHOLE row must be
     * announcement blocks the harness itself wrote — each opening with the
     * header and task echo and closing on its own stats line or live count.
     * A prompt that merely OPENS with a copied notice header, the owner's
     * question following the pasted report, stays a prompt and unprunable.
     */
    public static function isOne(string $content): bool
    {
        $text = trim(RefTag::stripFrom($content));
        if ($text === '') {
            return false;
        }
        if (str_starts_with($text, BackgroundResultInbox::PREFIX)) {
            $text = trim(substr($text, strlen(BackgroundResultInbox::PREFIX)));
            if ($text === '') {
                return false;
            }
        }

        $blocks = preg_split("/\n\n(?=\[Background session )/", $text);
        if ($blocks === false || $blocks === []) {
            return false;
        }
        foreach ($blocks as $block) {
            if (!self::isCompleteAnnouncement($block)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $block is one whole announcement: the header, the task echo
     * beneath it, and the harness's own last line (its stats, or the live
     * count that closes a running set). The answer is quoted verbatim, so
     * anything sitting AFTER a block's last line, or a header with no stats
     * line to end on, is not the harness's row.
     */
    private static function isCompleteAnnouncement(string $block): bool
    {
        if (preg_match(BackgroundSession::ANNOUNCEMENT_HEADER, $block) !== 1) {
            return false;
        }
        $lines = explode("\n", $block);
        if (($lines[1] ?? '') === '' || !str_starts_with($lines[1], 'Task: ')) {
            return false;
        }
        $last = $lines[count($lines) - 1];

        return str_starts_with($last, 'Stats: ')
            || preg_match('/^Background agents still running for this conversation: \d+\.$/', $last) === 1;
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
