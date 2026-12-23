<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Permissions\PermissionPrompt;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;

/**
 * The answers the permission modal advertises for one prompt — what
 * `Chat::handlePermissionKey()` accepts in the prompt's current stage.
 *
 * Deliberately tables rather than formatted string literals: they have to
 * stay in lockstep with `Chat::handlePermissionKey()`'s arms, and a list of
 * the exact accepted keys is far easier to check against those arms than
 * prose is. Only keys that DO something in a stage are listed - every other
 * key disarms the prompt rather than answering it, so advertising it would
 * promise an answer that never arrives.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class PermissionAnswers
{
    /**
     * The answer keys of an ARMED prompt about a call, as `[keys, label]`.
     *
     * `a` names what it remembers (`always allow Bash(git status *)`) and
     * answers at once; `e` edits that before it is remembered. Both rows are
     * left out for a question nothing can remember, and `e` for a tool whose
     * only scope is the tool itself. `p` is `a` written down — the same scope
     * saved to `permissionRules` so it outlives the session — and is left out
     * when no configured rule reproduces that scope
     * ({@see \SugarCraft\Code\Chat::permissionPersistScope()}).
     */
    public const OPTIONS = [
        ['y', 'tui.permission.allow_once'],
        ['a', 'tui.permission.always_scope'],
        ['p', 'tui.permission.persist_scope'],
        ['e', 'tui.permission.edit_scope'],
        ['n / Esc', 'tui.permission.reject'],
        ['r', 'tui.permission.reject_with_note'],
        ['x', 'tui.permission.reject_and_stop'],
    ];

    /**
     * The rejection note's own keys, shown while `r` has the user typing it
     * ({@see PermissionPromptStage::WritingNote}). The note itself is typed
     * into the draft box and painted above these.
     */
    public const NOTE_OPTIONS = [
        ['Enter', 'tui.permission.send_note'],
        ['Esc', 'tui.permission.back_to_question'],
    ];

    /**
     * The scope editor's own keys, shown while `e` has the user editing what
     * `a` would remember ({@see PermissionPromptStage::EditingScope}). The
     * scope itself is typed into the draft box and painted above these.
     */
    public const SCOPE_OPTIONS = [
        ['Enter', 'tui.permission.save_scope'],
        ['Esc', 'tui.permission.scope_back'],
    ];

    /**
     * What a DISARMED prompt advertises: the two keys that still do something,
     * and by omission the fact that the answer letters do not.
     *
     * A prompt that silently ate keys would be a worse defect than the one the
     * arm rule closes, so the state is on screen rather than only in the model
     * ({@see DISARMED_NOTICE} carries the "why nothing is happening" half).
     */
    public const DISARMED_OPTIONS = [
        ['Enter', 'tui.permission.rearm'],
        ['Esc', 'tui.permission.reject_live'],
    ];

    /**
     * The line that tells a user their keystrokes are going nowhere, painted
     * above {@see DISARMED_OPTIONS}.
     */
    public const DISARMED_NOTICE = 'tui.permission.disarmed';

    /** The labels that say how long an `always` holds, each with the one for a single run. */
    private const RUN_LABELS = [
        'tui.permission.always_scope' => 'tui.permission.always_scope_run',
        'tui.permission.always_file' => 'tui.permission.always_file_run',
        'tui.permission.always_dir' => 'tui.permission.always_dir_run',
        PermissionAnswer::DIR_CONFIRM => PermissionAnswer::DIR_CONFIRM_RUN,
        'tui.permission.save_scope' => 'tui.permission.save_scope_run',
    ];

    /**
     * The answers for $stage — question-aware (roadmap 5.7-2). A question the
     * model put itself ($question, from
     * {@see \SugarCraft\Code\Backend\PendingAsk::question()}) keeps the same
     * letters, worded as an answer to a question rather than a verdict on a
     * call, with no `a` (there is no call to allow for the session);
     * `AskUser`'s $choices lead with their number keys, and `PlanExit`'s read
     * approve / feedback / refuse.
     *
     * The `a` row names what it would remember ($alwaysScope, from
     * {@see \SugarCraft\Code\Chat::permissionAlwaysScope()}) — `Bash(git status *)`,
     * `this exact command` — and answers at once; `e` ($editable) edits that
     * scope first. A question that cannot be remembered (null) offers
     * neither: the modal says why above the keys.
     *
     * A `protect-files` policy question ($policyScope) answers per file or per
     * matched protected directory instead: `a` allows the named file for the
     * session, and `d` - pressed twice, the first press arming and rewriting
     * this row ($dirArm) - allows everything under the named directory.
     * Neither is ever written to disk, so there is no `p`, and nothing to
     * edit, so no `e`. The letters match the arms of
     * {@see \SugarCraft\Code\Chat::handlePermissionKey()}.
     *
     * A relayed background question ($relayed) keeps its `x`, worded as
     * stopping THAT background run: the foreground turn never asked it.
     *
     * @param list<string> $choices
     * @param ?array{files: list<string>, dirs: list<string>} $policyScope
     * @param bool $dirArm Whether the first `d` has already been pressed
     * @param bool $relayed Whether the question came from a background run
     * @param bool $runOnly Whether an `always` holds for that run alone, which its rows then say
     *
     * @return list<PermissionAnswer>
     */
    public static function for(
        PermissionPromptStage $stage,
        ?string $question,
        array $choices,
        ?string $alwaysScope = null,
        bool $editable = false,
        ?string $persistScope = null,
        ?array $policyScope = null,
        bool $dirArm = false,
        bool $relayed = false,
        bool $runOnly = false,
    ): array {
        $rows = match ($stage) {
            PermissionPromptStage::EditingScope => self::SCOPE_OPTIONS,
            PermissionPromptStage::Disarmed => self::DISARMED_OPTIONS,
            PermissionPromptStage::WritingNote => match ($question) {
                AskUserTool::NAME => [['Enter', 'tui.permission.send_answer'], self::NOTE_OPTIONS[1]],
                PlanExitTool::NAME => [['Enter', 'tui.permission.send_feedback'], self::NOTE_OPTIONS[1]],
                default => self::NOTE_OPTIONS,
            },
            PermissionPromptStage::Armed => match (true) {
                $question === PlanExitTool::NAME => [
                    ['y', 'tui.permission.plan_approve'],
                    ['r', 'tui.permission.plan_feedback'],
                    ['n / Esc', 'tui.permission.plan_refuse'],
                    ['x', 'tui.permission.plan_refuse_stop'],
                ],
                $question === AskUserTool::NAME && $choices !== [] => [
                    [\count($choices) === 1 ? '1' : '1–' . \count($choices), 'tui.permission.ask_pick'],
                    ['y', 'tui.permission.ask_recommended'],
                    ['r', 'tui.permission.ask_own_words'],
                    ['n / Esc', 'tui.permission.ask_decline'],
                    ['x', 'tui.permission.ask_decline_stop'],
                ],
                $question === AskUserTool::NAME => [
                    ['y', 'tui.permission.ask_yes'],
                    ['n / Esc', 'tui.permission.ask_no'],
                    ['r', 'tui.permission.ask_own_words'],
                    ['x', 'tui.permission.ask_decline_stop'],
                ],
                $policyScope !== null => self::policyOptions($policyScope, $dirArm),
                default => self::callOptions($alwaysScope, $editable, $persistScope),
            },
        };

        return array_values(array_map(
            static fn (array $row): PermissionAnswer => new PermissionAnswer(
                $row[0],
                match (true) {
                    $relayed && $row[1] === 'tui.permission.reject_and_stop' => 'tui.permission.reject_and_stop_run',
                    $runOnly => self::RUN_LABELS[$row[1]] ?? $row[1],
                    default => $row[1],
                },
                $row[2] ?? [],
            ),
            $rows,
        ));
    }

    /**
     * The policy-question rows: the same reject letters, with `a` naming the
     * files and `d` naming the directories — the confirmation wording
     * replacing the offer once the first press has armed it. Each row names
     * EVERY subject its answer records ({@see PermissionPrompt::policyLabel()}),
     * never just the first: a grant may not reach a path the row hid.
     *
     * @param array{files: list<string>, dirs: list<string>} $policyScope
     *
     * @return list<array{0: string, 1: string, 2?: array<string, string>}>
     */
    private static function policyOptions(array $policyScope, bool $dirArm): array
    {
        $file = PermissionPrompt::policyLabel($policyScope['files']);
        $dir = PermissionPrompt::policyLabel($policyScope['dirs']);

        $rows = [['y', 'tui.permission.allow_once']];

        if (is_string($file)) {
            $rows[] = ['a', 'tui.permission.always_file', ['path' => PermissionText::visibleOneLine($file, TextKind::Exact)]];
        }

        if (is_string($dir)) {
            $rows[] = ['d', $dirArm ? 'tui.permission.dir_confirm' : 'tui.permission.always_dir', ['dir' => PermissionText::visibleOneLine($dir, TextKind::Exact)]];
        }

        $rows[] = ['n / Esc', 'tui.permission.reject'];
        $rows[] = ['r', 'tui.permission.reject_with_note'];
        $rows[] = ['x', 'tui.permission.reject_and_stop'];

        return $rows;
    }

    /**
     * {@see OPTIONS} for an armed prompt about a call: a question that cannot
     * be remembered offers no `a`, `p` or `e` at all (the modal says why above
     * the keys instead); otherwise `a` and `p` carry the scope they name.
     *
     * @return list<array{0: string, 1: string, 2?: array<string, int|string>}>
     */
    private static function callOptions(?string $alwaysScope, bool $editable, ?string $persistScope): array
    {
        if ($alwaysScope === null) {
            return array_values(array_filter(
                self::OPTIONS,
                static fn (array $row): bool => $row[0] !== 'a' && $row[0] !== 'p' && $row[0] !== 'e',
            ));
        }

        return array_values(array_map(
            static fn (array $row): array => match ($row[0]) {
                'a' => ['a', 'tui.permission.always_scope', ['scope' => PermissionText::visibleOneLine($alwaysScope, TextKind::Exact)]],
                'p' => ['p', 'tui.permission.persist_scope', ['scope' => PermissionText::visibleOneLine((string) $persistScope, TextKind::Exact)]],
                default => $row,
            },
            array_filter(
                self::OPTIONS,
                static fn (array $row): bool => ($editable || $row[0] !== 'e')
                    && ($persistScope !== null || $row[0] !== 'p'),
            ),
        ));
    }
}
