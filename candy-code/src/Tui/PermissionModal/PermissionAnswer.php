<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Lang;
use SugarCraft\Core\Util\Width;

/**
 * One answer the permission modal advertises: the keys that give it and what
 * it does, as a `lang/` key plus its placeholders.
 *
 * The modal paints a LIST of these ({@see PermissionAnswers::for()}), one row
 * each on an ordinary prompt and joined into a compact footer on the agent's
 * own question and on a short pane, so a new answer is one more element in that
 * list rather than one more hand-built line in the renderer.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final readonly class PermissionAnswer
{
    /** The label of an answer that waits for its key a second time. */
    public const DIR_CONFIRM = 'tui.permission.dir_confirm';
    public const DIR_CONFIRM_RUN = 'tui.permission.dir_confirm_run';

    /**
     * The wording of each label in the compact footer ({@see AnswerFooter}),
     * and, for a label that names a scope or a path, the wording that says
     * where the name is when it does not fit in one row: it is never cut,
     * since it is what the answer grants. A label that is not here is short
     * enough as it is.
     */
    private const SHORT = [
        'tui.permission.allow_once' => ['tui.permission.short.once', null],
        'tui.permission.always_scope' => ['tui.permission.short.always', 'tui.permission.short.always_below'],
        'tui.permission.always_file' => ['tui.permission.short.always_file', 'tui.permission.short.always_below'],
        'tui.permission.always_dir' => ['tui.permission.short.always_dir', 'tui.permission.short.always_dir_below'],
        'tui.permission.always_scope_run' => ['tui.permission.short.always', 'tui.permission.short.always_below'],
        'tui.permission.always_file_run' => ['tui.permission.short.always_file', 'tui.permission.short.always_below'],
        'tui.permission.always_dir_run' => ['tui.permission.short.always_dir', 'tui.permission.short.always_dir_below'],
        self::DIR_CONFIRM_RUN => ['tui.permission.short.dir_confirm', 'tui.permission.short.dir_confirm_below'],
        self::DIR_CONFIRM => ['tui.permission.short.dir_confirm', 'tui.permission.short.dir_confirm_below'],
        'tui.permission.persist_scope' => ['tui.permission.short.persist', null],
        'tui.permission.edit_scope' => ['tui.permission.short.edit_scope', null],
        'tui.permission.reject_with_note' => ['tui.permission.short.reject_with_note', null],
        'tui.permission.reject_and_stop' => ['tui.permission.short.reject_and_stop', null],
        'tui.permission.reject_and_stop_run' => ['tui.permission.short.reject_and_stop_run', null],
        'tui.permission.plan_approve' => ['tui.permission.short.plan_approve', null],
        'tui.permission.expand_view' => ['tui.permission.short.expand_view', null],
    ];

    /**
     * @param string                    $keys   the keys as printed (`y`, `n / Esc`, `1–4`)
     * @param string                    $label  a `lang/en.php` key naming what the answer does
     * @param array<string, int|string> $params the label's placeholders
     */
    public function __construct(
        public string $keys,
        public string $label,
        public array $params = [],
    ) {
    }

    /** Whether pressing the key now grants what a first press only offered. */
    public function awaitsConfirmation(): bool
    {
        return $this->label === self::DIR_CONFIRM || $this->label === self::DIR_CONFIRM_RUN;
    }

    /** The label in the active locale. */
    public function text(): string
    {
        return Lang::t($this->label, $this->params);
    }

    /** The compact footer's wording, for a row of $inner cells. */
    public function shortText(int $inner): string
    {
        [$short, $below] = self::SHORT[$this->label] ?? [$this->label, null];
        $text = Lang::t($short, $this->params);

        return $below !== null && Width::of(AnswerFooter::segment($this->keys, $text)) > $inner ? Lang::t($below) : $text;
    }
}
