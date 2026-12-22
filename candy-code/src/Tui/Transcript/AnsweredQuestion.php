<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Code\Lang;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;

/**
 * The transcript row of a question the agent asked and the user answered:
 * `❓ Which store? → SQLite`.
 *
 * What the user decided is part of the conversation, not output to hide, so
 * the row is not folded into a group of tool calls ({@see ActivityRuns}) and
 * the answer is on it whole without opening anything. Only the question gives
 * way when the pane is narrow, with a `…`; opening the row shows all of it,
 * and its choices.
 *
 * The answer is read back from the result the model got
 * ({@see AskUserTool::answerIn()}), so the row says what the model was told,
 * also after a reload, and carries whatever redaction the result carries.
 *
 * Mirrors no upstream file: charmbracelet's agents ask no such question.
 */
final readonly class AnsweredQuestion
{
    private const PREFIX = '❓ ';

    private const ARROW = '→ ';

    /** Cells of the question that stay beside the answer; with fewer the answer gets rows of its own. */
    private const MIN_QUESTION_CELLS = 24;

    /**
     * @param string       $head   the question, on the row's click zone
     * @param string       $answer the answer beside it, '' when it does not fit there
     * @param list<string> $below  the answer's own rows when it does not
     */
    private function __construct(
        public string $head,
        public string $answer,
        public array $below,
    ) {
    }

    /** Whether $result is the user's answer to a question, so that {@see of()} has a row for it. */
    public static function isOne(ToolResult $result): bool
    {
        return self::question($result) !== '' && AskUserTool::answerIn($result->result) !== null;
    }

    /** The row for $result at $width cells; null when it is not an answered question. */
    public static function of(ToolResult $result, int $width): ?self
    {
        $given = self::isOne($result) ? AskUserTool::answerIn($result->result) : null;
        if ($given === null) {
            return null;
        }

        $question = PaneLabel::of(self::clean(self::question($result)));
        $answer = $given === '' ? Lang::t('tui.tool.question_declined') : trim(self::clean($given));
        $room = $width - Width::of(self::PREFIX);
        $beside = $room - Width::of(self::ARROW . $answer) - 1;
        if (!str_contains($answer, "\n") && $beside >= min(Width::of($question), self::MIN_QUESTION_CELLS)) {
            return new self(self::PREFIX . self::cut($question, $beside), self::ARROW . $answer, []);
        }

        $indent = Width::of(self::PREFIX);
        $below = [];
        foreach (explode("\n", Width::wrap($answer, max(1, $room - Width::of(self::ARROW)))) as $i => $row) {
            $below[] = str_repeat(' ', $indent) . ($i === 0 ? self::ARROW : str_repeat(' ', Width::of(self::ARROW))) . $row;
        }

        return new self(self::PREFIX . self::cut($question, max(1, $room)), '', $below);
    }

    private static function question(ToolResult $result): string
    {
        $question = $result->name === AskUserTool::NAME && !$result->isError() ? $result->arguments['question'] ?? '' : '';

        return \is_string($question) ? trim($question) : '';
    }

    private static function cut(string $text, int $cells): string
    {
        return Width::of($text) <= $cells ? $text : rtrim(Width::truncate($text, max(0, $cells - 1))) . '…';
    }

    private static function clean(string $text): string
    {
        return str_replace("\t", '    ', Sanitize::stripZoneSentinels(Sanitize::untrustedForDisplay($text)));
    }
}
