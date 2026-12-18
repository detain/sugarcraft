<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The permission modal for a question the model put itself (`AskUser`, and
 * the MCP elicitations that ride the same ask): the question once, then every
 * option in full, then a compact key line.
 *
 * Built from the ask's structured data — the `question` argument and
 * {@see \SugarCraft\Code\Backend\PendingAsk::offered()} — not from the prompt
 * string, which also travels to the web card and `-p` runs. Treating the
 * question as an ordinary call drew it three times (the argument dump, the
 * "Agent's note" caption, the prompt) and pushed the options, which come
 * last, through the 8-row cap that exists for hostile hook messages: the box
 * asked the user to "pick 1–4" from a list it never drew (owner report
 * 2026-12-17). So there is no title row, no argument dump and no note here;
 * the border's own title says who is asking.
 *
 * The OPTIONS are pinned and never cut: each is a numbered row wrapped under
 * a hanging indent, with option 1 marked recommended. The question takes the
 * rows that are left and scrolls when it needs more
 * ({@see PermissionModalFrame::compose()}). Only on a terminal too short for
 * the options themselves do they join the question in the scrolled body,
 * still whole. While the user types an answer after `r`, the options stay on
 * screen above the note, so `2` can be typed while reading option 2.
 *
 * Everything here is model-authored and goes through {@see PermissionText}:
 * the question and its options are shown, never stripped.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class QuestionFormLayout
{
    /** Between a footer key segment and the next. */
    private const SEGMENT_SEPARATOR = ' · ';

    /** Choices a single digit key can pick: 1 to 9. */
    private const DIGIT_KEYS = 9;

    /** The rows the modal paints for $chat's pending question, fitted to its pane. */
    public static function view(Chat $chat, Theme $theme): PermissionModalView
    {
        $request = $chat->pendingPermission();
        if ($request === null) {
            return new PermissionModalView([]);
        }

        $stage = $chat->permissionStage();
        $choices = $request->pendingAsk?->offered() ?? [];
        $question = $request->toolCall->arguments['question'] ?? null;
        $question = \is_string($question) && trim($question) !== '' ? $question : $request->prompt;
        // A digit key picks one of the first nine; an MCP elicitation's longer
        // list is still drawn whole, its tail answered by typing the number.
        $answers = PermissionAnswers::for($stage, AskUserTool::NAME, \array_slice($choices, 0, self::DIGIT_KEYS));

        // The key line wraps between its segments, so it asks only for its
        // widest segment: it must not stretch a yes/no question's box.
        $natural = PermissionText::naturalWidth($question, true);
        foreach ($answers as $answer) {
            $natural = max($natural, PermissionText::naturalWidth(self::segmentText($answer), true));
        }
        foreach ($choices as $index => $choice) {
            $natural = max($natural, Width::of(self::number($index)) + PermissionText::naturalWidth(self::choiceText($index, $choice)));
        }
        $geometry = PermissionModalGeometry::for($chat->cols(), $chat->rows(), $natural);
        $inner = $geometry->inner();
        $budget = $geometry->rowBudget();

        $body = PermissionModalLayout::paint(
            Style::new()->foreground($theme->assistantLabel),
            PermissionText::wrap($question, min($inner, PermissionModalGeometry::PROSE_MEASURE), null),
        );
        $options = self::optionRows($choices, $theme, $inner);
        if (\count($choices) > self::DIGIT_KEYS) {
            $options[] = Style::new()->foreground($theme->systemLabel)->faint()->render(PermissionText::clip(
                Lang::t('tui.permission.ask_type_number', ['from' => self::DIGIT_KEYS + 1, 'to' => \count($choices)]),
                $inner,
            ));
        }
        $tail = [
            ...PermissionModalLayout::interactionRows($chat, $theme, $inner, AskUserTool::NAME),
            '',
            ...self::footer($answers, $theme, $inner),
        ];

        // The options are pinned while they leave the question a row and the
        // scroll line; on a shorter pane they scroll with it, whole. When even
        // the answer footer cannot be pinned within that room, it scrolls too:
        // no row of a question is ever unreachable.
        $pinned = $options === [] ? $tail : ['', ...$options, ...$tail];
        if ($options !== [] && $body !== [] && \count($pinned) + 2 > $budget) {
            $body = [...$body, '', ...$options];
            $pinned = $tail;
        }
        if ($body !== [] && \count($pinned) + 2 > $budget) {
            $body = [...$body, ...$pinned];
            $pinned = [];
        }

        return PermissionModalFrame::compose([], $body, $pinned, $budget, $chat->permissionScroll(), $theme, $inner);
    }

    /**
     * One numbered row per choice, wrapped under a hanging indent the width of
     * its number, never cut. Under screen-reader mode each carries its
     * position ('2/4'), which is where a list position belongs.
     *
     * @param list<string> $choices
     *
     * @return list<string>
     */
    private static function optionRows(array $choices, Theme $theme, int $inner): array
    {
        $rows = [];
        $count = \count($choices);
        foreach ($choices as $index => $choice) {
            $number = self::number($index);
            $overhead = \strlen(ScreenReaderMode::menuRow($index + 1, $count, '', false));
            $room = max(1, $inner - Width::of($number) - $overhead);
            $wrapped = explode("\n", PermissionText::wrap(self::choiceText($index, $choice), $room, null));
            $indent = str_repeat(' ', Width::of($number));
            foreach ($wrapped as $part => $text) {
                $row = ($part === 0 ? Style::new()->foreground($theme->userLabel)->bold()->render($number) : $indent) . $text;
                $rows[] = $part === 0 ? ScreenReaderMode::menuRow($index + 1, $count, $row, false) : $row;
            }
        }

        return $rows;
    }

    /**
     * The answer keys as one line of `keys label` segments, wrapped between
     * segments: one or two rows where five full rows were spent before, read
     * linearly by a screen reader. A segment too wide for a row on its own
     * gets rows of its own, its label wrapped beside its keys.
     *
     * @param list<PermissionAnswer> $answers
     *
     * @return list<string>
     */
    private static function footer(array $answers, Theme $theme, int $inner): array
    {
        $keys = Style::new()->foreground($theme->userLabel)->bold();
        $label = Style::new()->foreground($theme->systemLabel)->faint();
        $separator = $label->render(self::SEGMENT_SEPARATOR);

        $rows = [];
        $row = '';
        $width = 0;
        foreach ($answers as $answer) {
            $cells = Width::of(self::segmentText($answer));
            if ($cells > $inner) {
                if ($row !== '') {
                    $rows[] = $row;
                    $row = '';
                    $width = 0;
                }
                array_push($rows, ...PermissionModalLayout::keyRow($answer->keys, $answer->text(), $theme, $inner));
                continue;
            }
            $gap = $row === '' ? 0 : Width::of(self::SEGMENT_SEPARATOR);
            if ($width + $gap + $cells > $inner) {
                $rows[] = $row;
                $row = '';
                $width = 0;
                $gap = 0;
            }
            $row .= ($gap > 0 ? $separator : '') . $keys->render($answer->keys) . ' ' . $label->render(PermissionText::visibleOneLine($answer->text()));
            $width += $gap + $cells;
        }
        if ($row !== '') {
            $rows[] = $row;
        }

        return $rows;
    }

    private static function segmentText(PermissionAnswer $answer): string
    {
        return $answer->keys . ' ' . PermissionText::visibleOneLine($answer->text());
    }

    /** The number gutter of choice $index (0-based): `1. `. */
    private static function number(int $index): string
    {
        return ($index + 1) . '. ';
    }

    /** Choice $index's text, option 1 marked as the one the agent recommends. */
    private static function choiceText(int $index, string $choice): string
    {
        return $index === 0 ? $choice . ' ' . Lang::t('tui.permission.recommended') : $choice;
    }
}
