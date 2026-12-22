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
 * ({@see PermissionModalFrame::compose()}); blank rows give way before it
 * does. Only on a terminal too short for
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
    /** Rows of a longer question that stay in view before the options scroll with it. */
    private const MIN_QUESTION_ROWS = 3;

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
        $natural = PermissionText::naturalWidth($question, true, TextKind::Prose);
        foreach ($answers as $answer) {
            $natural = max($natural, PermissionText::naturalWidth(AnswerFooter::segment($answer->keys, $answer->text()), true));
        }
        foreach ($choices as $index => $choice) {
            $natural = max($natural, Width::of(self::number($index)) + PermissionText::naturalWidth(self::choiceText($index, $choice), kind: TextKind::Prose));
        }
        $geometry = PermissionModalGeometry::for($chat->cols(), $chat->rows(), $natural);
        $inner = $geometry->inner();

        $body = PermissionModalLayout::paint(
            Style::new()->foreground($theme->assistantLabel),
            PermissionText::wrap($question, min($inner, PermissionModalGeometry::PROSE_MEASURE), null, TextKind::Prose),
        );
        $options = self::optionRows($choices, $theme, $inner);
        if (\count($choices) > self::DIGIT_KEYS) {
            $options[] = Style::new()->foreground($theme->systemLabel)->faint()->render(PermissionText::clip(
                Lang::t('tui.permission.ask_type_number', ['from' => self::DIGIT_KEYS + 1, 'to' => \count($choices)]),
                $inner,
            ));
        }
        $state = PermissionModalLayout::interactionRows($chat, $theme, $inner, AskUserTool::NAME);
        $footer = AnswerFooter::rows(
            array_map(static fn (PermissionAnswer $answer): array => [$answer->keys, $answer->text()], $answers),
            $theme,
            $inner,
        );

        $budget = $geometry->rowBudget();
        $pinned = [...($options === [] ? [] : ['', ...$options]), ...$state, '', ...$footer];
        if (\count($body) + \count($pinned) <= $budget) {
            return new PermissionModalView([...$body, ...$pinned], inner: $inner);
        }

        // It does not fit, so no row is spent on being blank: the box's
        // padding and the spacers between the blocks go to the question.
        $budget = $geometry->tightRowBudget();
        $state = \array_slice(PermissionModalLayout::interactionRows($chat, $theme, $inner, AskUserTool::NAME, max(1, min(PermissionText::PROMPT_MAX_ROWS, intdiv($budget, 3)))), 1);
        $pinned = [...$options, ...$state, ...$footer];
        $spare = $budget - \count($body) - \count($pinned);
        if ($spare >= 0) {
            $gap = static fn (bool $spared): array => $spared ? [''] : [];

            return new PermissionModalView(
                [...$body, ...$gap($spare >= 1), ...$options, ...$state, ...$gap($spare >= 2 && $options !== []), ...$footer],
                inner: $inner,
                padded: false,
            );
        }
        $enough = min(\count($body), self::MIN_QUESTION_ROWS);

        // The options are pinned while they leave the question its rows and
        // the scroll line; on a shorter pane they scroll with it, whole. When
        // even the answer footer cannot be pinned within that room, it scrolls
        // too: no row of a question is ever unreachable.
        if ($options !== [] && \count($pinned) + $enough + 1 > $budget) {
            $body = [...$body, ...$options];
            $pinned = [...$state, ...$footer];
        }
        if ($body !== [] && \count($pinned) + 3 > $budget) {
            // Whoever is typing sees the row they type on; the rows above it
            // lead the scrolled body.
            $answers = \array_slice($pinned, \count($state));
            $typed = PermissionModalLayout::typedRows($chat, $theme, $inner, AskUserTool::NAME);
            $pinned = \array_slice($typed, -1);
            $body = [...($typed === [] ? $state : \array_slice($typed, 0, -1)), ...$body, ...$answers];
        }

        return PermissionModalFrame::compose([], $body, $pinned, $budget, $chat->permissionScroll(), $theme, $inner, false);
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
            $wrapped = explode("\n", PermissionText::wrap(self::choiceText($index, $choice), $room, null, TextKind::Prose));
            $indent = str_repeat(' ', Width::of($number));
            foreach ($wrapped as $part => $text) {
                $row = ($part === 0 ? Style::new()->foreground($theme->userLabel)->bold()->render($number) : $indent) . $text;
                $rows[] = $part === 0 ? ScreenReaderMode::menuRow($index + 1, $count, $row, false) : $row;
            }
        }

        return $rows;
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
