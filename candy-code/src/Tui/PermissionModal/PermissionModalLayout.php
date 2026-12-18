<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Permissions\ShellSubjectTools;
use SugarCraft\Code\Theme;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The permission modal for a question about a CALL (and `PlanExit`'s plan
 * approval): what is being asked for, why it was stopped, and how to answer.
 *
 * Top to bottom: the title row (`🔒 Bash`); the subject — the exact shell
 * text, the decoded keystrokes, the argument dump, or for the file tools a
 * one-row header over the diff the call would produce; the agent's own note
 * about its call; the hook's question; the rule that decided the ask; and,
 * pinned at the bottom, the answer rows ({@see PermissionAnswers}). The
 * answer keys are spelled out because this modal is the ONLY place they
 * appear: while a prompt is up none of the status bar's keys do what it says.
 *
 * WHICH keys is a function of the prompt's stage
 * ({@see \SugarCraft\Code\Chat::permissionStage()}), because the same letters
 * do different things in each. That is not decoration: a prompt disarmed by a
 * stray keystroke looks identical to a live one, so without the
 * {@see PermissionAnswers::DISARMED_NOTICE} half a user would press `y`,
 * watch nothing happen, and have no way to find out that Enter is the way
 * back.
 *
 * `v` is the full view, and keeps its label's promise: collapsed, the diff,
 * the command, the argument dump and the hook's message carry row caps and
 * the file tools show a header instead of their raw `old_string` / `content`
 * (the diff below shows the same text, once); expanded, every cap is lifted,
 * the full argument dump comes back, and the body scrolls
 * ({@see PermissionModalFrame}) instead of being cut.
 *
 * Every row goes through {@see PermissionText}: nothing here is stripped,
 * every byte shows as visible text (audit 15b-19).
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class PermissionModalLayout
{
    /** Lead of the modal's title row, before the tool name. */
    public const TITLE_ICON = '🔒 ';

    /**
     * The argument a file tool's preview diff is computed from, by tool: the
     * diff shows exactly this text, so the collapsed modal does not print it a
     * second time as a raw dump.
     */
    private const DIFF_REPRESENTED = [
        'Edit' => ['old_string', 'new_string', 'edits'],
        'Write' => ['content'],
        'ApplyPatch' => ['patch'],
    ];

    /** The path argument a file tool's one-row header leads with. */
    private const PATH_ARGUMENT = 'file_path';

    /** The rows the modal paints for $chat's pending prompt, fitted to its pane. */
    public static function view(Chat $chat, Theme $theme): PermissionModalView
    {
        $request = $chat->pendingPermission();
        if ($request === null) {
            return new PermissionModalView([]);
        }

        $call = $request->toolCall;
        $expanded = $chat->isToolOutputExpanded($call->id);
        $stage = $chat->permissionStage();
        $question = $request->pendingAsk?->question();
        $answers = PermissionAnswers::for(
            $stage,
            $question,
            $request->pendingAsk?->choices() ?? [],
            $chat->permissionAlwaysScope(),
            $chat->permissionEditableScope() !== null,
            $chat->permissionPersistScope(),
            $chat->permissionPolicyScope(),
            $chat->permissionPolicyDirArmed(),
            $chat->permissionRelayed(),
        );

        $arguments = $call->arguments;
        $caption = $arguments['description'] ?? null;
        if (\is_string($caption)) {
            unset($arguments['description']);
        }
        $caption = \is_string($caption) ? trim((string) preg_replace('/\s+/u', ' ', PermissionText::visibleOneLine($caption))) : '';
        $preview = self::preview($call, $arguments, $chat->projectRoot());

        $matched = $chat->permissionMatchedRule();
        $matchedText = $matched === null ? '' : Lang::t('tui.permission.matched_rule', [
            'pattern' => PermissionText::visibleOneLine($matched->pattern),
            'action' => $matched->action->value,
            'source' => PermissionText::visibleOneLine($matched->source->value . ($matched->file === null ? '' : ' · ' . $matched->file)),
        ]);
        // A question that is put every time says so, with why, instead of
        // offering an `a` that could not remember it.
        $alwaysAsks = $stage === PermissionPromptStage::Armed ? $chat->permissionAlwaysAsks() : null;
        $alwaysAsksText = $alwaysAsks === null ? '' : Lang::t('tui.permission.always_asks', ['reason' => PermissionText::visibleOneLine($alwaysAsks)]);
        // Which mode asked, and how to change it, for a question about a call
        // (not the model's own questions).
        $mode = $question === null ? self::modeName($chat) : null;

        $geometry = PermissionModalGeometry::for($chat->cols(), $chat->rows(), max(
            Width::of(self::TITLE_ICON) + PermissionText::naturalWidth($call->name),
            self::subjectNatural($call, $arguments, $preview, $expanded),
            PermissionText::naturalWidth($caption === '' ? '' : Lang::t('tui.permission.agent_note', ['note' => $caption]), true),
            PermissionText::naturalWidth($request->prompt, true),
            PermissionText::naturalWidth($matchedText, true),
            PermissionText::naturalWidth($alwaysAsksText, true),
            self::answersNatural($answers),
            $mode === null ? 0 : PermissionText::naturalWidth(Lang::t('tui.permission.mode_hint', ['mode' => $mode]), true),
        ));
        $inner = $geometry->inner();
        $prose = min($inner, PermissionModalGeometry::PROSE_MEASURE);
        $cap = $expanded ? null : PermissionText::PROMPT_MAX_ROWS;

        $top = self::paint(
            Style::new()->foreground($theme->userLabel)->bold(),
            self::TITLE_ICON . PermissionText::title($call->name, $inner - Width::of(self::TITLE_ICON)),
        );

        // CC-UXD-09: a gate that reads "Run this command?" twice, once as the
        // renderer's header and once as the ask's message, asks nothing new
        // the second time.
        $prompt = PermissionText::wrap($request->prompt, $prose, $cap);
        $sections = self::subjectSections($call, $arguments, $preview, $inner, $theme, $expanded, $prompt !== '');

        if ($caption !== '') {
            $rows = explode("\n", Width::wrap(Lang::t('tui.permission.agent_note', ['note' => $caption]), max(2, $prose)));
            if (!$expanded && \count($rows) > 2) {
                $rows = [$rows[0], Width::truncate($rows[1], max(1, $prose - 1)) . '…'];
            }
            $sections[] = new BodySection(self::paint(Style::new()->foreground($theme->systemLabel)->faint(), implode("\n", $rows)), SectionShrink::Drop, 1, true);
        }
        $sections[] = new BodySection(self::paint(Style::new()->foreground($theme->systemLabel), $prompt), SectionShrink::Tail, 4, true);
        // Which rule decided this ask, and where it was written, so the user
        // can see what an "always" would be added beside and what to edit to
        // change it. Absent when no rule speaks (the gate is asking by default).
        $sections[] = new BodySection(self::paint(Style::new()->foreground($theme->systemLabel), PermissionText::wrap($matchedText, $prose, $cap)), SectionShrink::Tail, 5);
        $sections[] = new BodySection(self::paint(Style::new()->foreground($theme->systemLabel), PermissionText::wrap($alwaysAsksText, $prose, $cap)), SectionShrink::Tail, 6, true);

        $bottom = [...self::interactionRows($chat, $theme, $inner, $question), '', ...self::answerRows($answers, $theme, $inner)];

        // ISS-003: the view-only key, offered on every armed prompt. `v`
        // toggles the full view — it rides the transcript's existing expansion
        // map, so no second expansion mechanism was minted, and it answers
        // nothing: no grant, no refusal, no disarm.
        if ($stage === PermissionPromptStage::Armed) {
            $bottom = [...$bottom, ...self::keyRow('v', Lang::t('tui.permission.expand_view'), $theme, $inner)];
        }

        // One faint row, the short form on a narrow box, ellipsised with the
        // shared clip rather than wrapped.
        if ($mode !== null) {
            $hint = Lang::t('tui.permission.mode_hint', ['mode' => $mode]);
            if (Width::of($hint) > $inner) {
                $hint = Lang::t('tui.permission.mode_hint_short', ['mode' => $mode]);
            }
            $bottom[] = '';
            $bottom[] = Style::new()->foreground($theme->systemLabel)->faint()->render(PermissionText::clip($hint, $inner));
        }

        $budget = $geometry->rowBudget();
        if (!$expanded) {
            $sections = PermissionModalFrame::shrink($sections, $budget - \count($top) - \count($bottom), $theme, $inner);
        }

        return PermissionModalFrame::compose(
            $top,
            PermissionModalFrame::flatten($sections),
            $bottom,
            $budget,
            $chat->permissionScroll(),
            $theme,
            $inner,
        );
    }

    /**
     * The modal's subject sections for $call: for the shell tools (`Bash`,
     * `PtyRun` — both carry their command under `command`), the question and
     * the COMMAND itself ({@see PermissionText::commandBlock()}); for any
     * other tool, the call with its arguments. A `PtyRun` that also TYPES
     * keystrokes shows them below the command, one visible-control block per
     * step (ISS-001): approving only the launched program would be approving
     * half of the call — `vim` says nothing, `:!/bin/sh` is the point.
     *
     * For the three file-changing tools the read-only preview diff the call
     * would produce follows (ISS-003), and while it is collapsed the argument
     * dump above it shrinks to one header row (`Edit big.php`, plus any
     * argument the diff does not show): the raw `old_string` / `new_string` /
     * `content` is the same text the diff shows, and printing it twice cost
     * the diff its rows. $expanded (the `v` key) brings the full dump back
     * and lifts every row cap; a null preview degrades to the argument view.
     * $askStated (CC-UXD-09) means the request already carries its own
     * question line, so the shell header — whose text is itself a question —
     * is suppressed and the `$ ` gutter marks the block as the subject.
     *
     * The model's `description` is a caption it wrote about its own call, so
     * it is never shown INSTEAD of the call — {@see Message::describeToolCall()}
     * prefers it, which is right for a transcript row and wrong for a gate —
     * only beneath it, faint, as the agent's note; $arguments arrives without
     * it.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<BodySection>
     */
    public static function subjectSections(ToolCall $call, array $arguments, ?string $preview, int $inner, Theme $theme, bool $expanded = false, bool $askStated = false): array
    {
        $header = Style::new()->foreground($theme->userLabel)->bold();
        $subject = Style::new()->foreground($theme->assistantLabel);
        $sections = [];

        // Both shell tools carry their command line under `command`; show it
        // as a `$ …` block so the human approves the exact shell text either way.
        $isShell = ShellSubjectTools::covers($call->name);
        $command = $isShell ? ($arguments['command'] ?? null) : null;
        if (\is_string($command) && trim($command) !== '') {
            $sections[] = new BodySection([
                ...($askStated ? [] : self::paint($header, PermissionText::wrap(Lang::t('tui.permission.run_command'), $inner))),
                ...self::paint($subject, PermissionText::commandBlock($command, $inner, '$ ', !$expanded)),
            ], SectionShrink::Middle, 2);
        } elseif ($preview !== null && !$expanded) {
            $sections[] = new BodySection(self::paint($subject, PermissionText::wrap(self::fileHeader($call, $arguments), $inner)), SectionShrink::Keep);
        } else {
            // Detailed (ISS-003): the approval view never head-cuts the thing
            // it asks you to approve; absurd values keep both ends.
            $sections[] = new BodySection(self::paint($subject, PermissionText::wrap(
                Message::describeToolCall(new ToolCall($call->name, $arguments, $call->id), false),
                $inner,
                $expanded ? null : PermissionText::PROMPT_MAX_ROWS,
            )), SectionShrink::Middle, 2);
        }

        // Typed keystrokes, decoded exactly as the driver will send them, each
        // behind a `> ` gutter. Control bytes ride through the visible
        // transform, so an ESC-sequence step reads as `<Esc>` rather than
        // vanishing.
        $steps = [];
        foreach (ShellSubjectTools::stepTexts($call->name, $arguments) as $index => $step) {
            if ($index === 0) {
                $steps = self::paint($header, PermissionText::wrap(Lang::t('tui.permission.type_steps'), $inner));
            }
            array_push($steps, ...self::paint($subject, PermissionText::commandBlock($step, $inner, '> ', !$expanded)));
        }
        if ($steps !== []) {
            $sections[] = new BodySection($steps, SectionShrink::Middle, 2);
        }

        if ($preview !== null) {
            $lead = self::paint($header, PermissionText::wrap(Lang::t('tui.permission.proposed_changes'), $inner));
            $diff = static fn (int $maxRows): array => [
                ...$lead,
                ...array_map(
                    static fn (string $row): string => $row === '' ? '' : $subject->render($row),
                    PermissionText::diffRows($preview, $inner, $expanded, max(1, $maxRows - \count($lead))),
                ),
            ];
            // ISS-003: a short pane shrinks the diff's context, never the
            // changed lines being approved, so the section re-lays itself.
            $sections[] = new BodySection($diff(PermissionText::COMMAND_MAX_ROWS + \count($lead)), SectionShrink::Middle, 3, refit: $diff);
        }

        return $sections;
    }

    /**
     * The read-only diff the three file-changing tools would produce
     * (ISS-003), or null — an unreadable file, a refused match, no change —
     * which degrades to the argument view rather than an empty or wrong diff.
     *
     * @param array<string, mixed> $arguments
     */
    public static function preview(ToolCall $call, array $arguments, string $root): ?string
    {
        $preview = match ($call->name) {
            'Edit' => \SugarCraft\Code\Tools\BuiltIn\Edit::previewDiff($root, $arguments),
            'Write' => \SugarCraft\Code\Tools\BuiltIn\Write::previewDiff($root, $arguments),
            'ApplyPatch' => \SugarCraft\Code\Tools\BuiltIn\ApplyPatch::previewDiff($root, $arguments)
                ?? (\is_string($arguments['patch'] ?? null) ? (string) $arguments['patch'] : null),
            default => null,
        };

        return $preview === null || trim($preview) === '' ? null : $preview;
    }

    /**
     * The rows the prompt's current stage adds above the answers: the scope
     * being edited and why Enter refused it, the note being typed (both in the
     * modal itself, since the draft box they are typed into sits under the
     * overlay; a long draft keeps its end in view, where the typing is), or
     * the notice that a disarmed prompt is not listening.
     *
     * @return list<string>
     */
    public static function interactionRows(Chat $chat, Theme $theme, int $inner, ?string $question): array
    {
        $lead = Style::new()->foreground($theme->userLabel)->bold();

        return match ($chat->permissionStage()) {
            PermissionPromptStage::EditingScope => [
                '',
                ...self::paint($lead, PermissionText::wrapTail(
                    Lang::t('tui.permission.scope_lead', ['tool' => PermissionText::visibleOneLine((string) $chat->pendingPermission()?->toolCall->name)])
                        . ' ' . self::draft($chat, Lang::t('tui.permission.type_a_scope')),
                    $inner,
                )),
                ...self::paint(Style::new()->foreground($theme->systemLabel)->bold(), PermissionText::wrap((string) $chat->permissionScopeError(), $inner)),
            ],
            PermissionPromptStage::WritingNote => [
                '',
                ...self::paint($lead, PermissionText::wrapTail(match ($question) {
                    AskUserTool::NAME => Lang::t('tui.permission.lead_answer'),
                    PlanExitTool::NAME => Lang::t('tui.permission.lead_feedback'),
                    default => Lang::t('tui.permission.lead_refusal'),
                } . ' ' . self::draft($chat, Lang::t('tui.permission.type_a_note')), $inner)),
            ],
            PermissionPromptStage::Disarmed => [
                '',
                ...self::paint(Style::new()->foreground($theme->systemLabel)->bold(), PermissionText::wrap(Lang::t(PermissionAnswers::DISARMED_NOTICE), $inner)),
            ],
            PermissionPromptStage::Armed => [],
        };
    }

    /**
     * One row per answer: its keys, then what it does, wrapped beside them.
     *
     * C-TUI-6.j: the rows carry their position under screen-reader mode
     * ('1/3'), so a reader can say which option the list is on; the letter key
     * stays the answer either way, so nothing is selected-state here and
     * menuRow() is asked only for the position. With the mode off menuRow()
     * returns the label untouched — byte-identical rows.
     *
     * @param list<PermissionAnswer> $answers
     *
     * @return list<string>
     */
    public static function answerRows(array $answers, Theme $theme, int $inner): array
    {
        $rows = [];
        $count = \count($answers);
        foreach ($answers as $index => $answer) {
            // The wrap budget reserves the room the row paint adds around the
            // label — measured FROM menuRow() itself on an empty label, so a
            // format change in the helper re-sizes the reserve by itself.
            $overhead = \strlen(ScreenReaderMode::menuRow($index + 1, $count, '', false));
            $painted = ScreenReaderMode::menuRow(
                $index + 1,
                $count,
                implode("\n", self::keyRow($answer->keys, $answer->text(), $theme, $inner - $overhead)),
                false,
            );
            array_push($rows, ...explode("\n", $painted));
        }

        return $rows;
    }

    /**
     * `$keys` bold, then `$label` faint, wrapped in the room left beside the
     * keys.
     *
     * @return list<string>
     */
    public static function keyRow(string $keys, string $label, Theme $theme, int $inner): array
    {
        return explode("\n", Style::new()->foreground($theme->userLabel)->bold()->render($keys)
            . ' ' . Style::new()->foreground($theme->systemLabel)->faint()
                ->render(PermissionText::wrap($label, max(1, $inner - Width::string($keys) - 1))));
    }

    /**
     * $text painted with $style as one entry per terminal row; nothing for
     * empty text.
     *
     * @return list<string>
     */
    public static function paint(Style $style, string $text): array
    {
        return $text === '' ? [] : explode("\n", $style->render($text));
    }

    /**
     * The widest row $call's subject would want unwrapped.
     *
     * @param array<string, mixed> $arguments
     */
    private static function subjectNatural(ToolCall $call, array $arguments, ?string $preview, bool $expanded): int
    {
        $widest = 0;
        $command = $arguments['command'] ?? null;
        if (ShellSubjectTools::covers($call->name) && \is_string($command)) {
            $widest = PermissionText::naturalWidth($command) + 2;
        } elseif ($preview !== null && !$expanded) {
            $widest = PermissionText::naturalWidth(self::fileHeader($call, $arguments), true);
        } else {
            $widest = PermissionText::naturalWidth(Message::describeToolCall(new ToolCall($call->name, $arguments, $call->id), false), true);
        }
        foreach (ShellSubjectTools::stepTexts($call->name, $arguments) as $step) {
            $widest = max($widest, PermissionText::naturalWidth($step) + 2);
        }

        return $preview === null ? $widest : max($widest, PermissionText::naturalWidth($preview));
    }

    /** @param list<PermissionAnswer> $answers */
    private static function answersNatural(array $answers): int
    {
        $widest = 0;
        foreach ($answers as $answer) {
            $widest = max($widest, Width::string($answer->keys) + 1 + PermissionText::naturalWidth($answer->text(), true));
        }

        return $widest;
    }

    /**
     * A file tool's collapsed subject: the tool and its path, then every
     * argument the diff below does not itself show (`replace_all: true`).
     *
     * @param array<string, mixed> $arguments
     */
    private static function fileHeader(ToolCall $call, array $arguments): string
    {
        $path = $arguments[self::PATH_ARGUMENT] ?? null;
        $rest = array_diff_key($arguments, array_flip([self::PATH_ARGUMENT, ...(self::DIFF_REPRESENTED[$call->name] ?? [])]));
        $header = $call->name . (\is_string($path) && $path !== '' ? ' ' . $path : '');
        if ($rest === []) {
            return $header;
        }

        // describeToolCall() owns how an argument value is quoted and bounded;
        // only its "Name(" … ")" frame is dropped here.
        $described = Message::describeToolCall(new ToolCall($call->name, $rest, $call->id), false);
        $frame = $call->name . '(';
        if (str_starts_with($described, $frame) && str_ends_with($described, ')')) {
            $described = substr($described, \strlen($frame), -1);
        }

        return $header . ' · ' . $described;
    }

    /** The draft box's text as one visible row, or $placeholder when it is empty. */
    private static function draft(Chat $chat, string $placeholder): string
    {
        $draft = trim((string) preg_replace('/\s+/u', ' ', PermissionText::visibleOneLine($chat->inputBuf)));

        return $draft === '' ? $placeholder : $draft;
    }

    /**
     * The permission mode the question on screen was asked under — the
     * engine ask's own `mode`, else the session gate's — or null without one.
     */
    private static function modeName(Chat $chat): ?string
    {
        $mode = $chat->pendingPermission()?->pendingAsk->mode ?? '';
        if ($mode === '') {
            $mode = $chat->currentPermissionMode()->value ?? '';
        }
        $mode = PermissionText::visibleOneLine($mode);

        return $mode === '' ? null : $mode;
    }
}
