<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Ui;

/**
 * A custom-board shape refusal that names the axis which broke.
 *
 * The interactive door reads {@see $blame} to park the form's editing
 * cursor on the failing field — the player edits the text the refusal
 * blamed instead of re-walking the form — while the CLI door never
 * reads it and keeps catching the plain {@see \InvalidArgumentException}
 * contract unchanged. The class carries refusals, it adds none: every
 * throw site stays {@see CustomDifficulty::fromInput()}'s own law.
 *
 * `blame` speaks the validator's vocabulary — 'rows', 'cols', 'mines',
 * or 'area' for the joint sub-10-cell floor — never a form field id:
 * the rows↔height / cols↔width translation belongs to
 * {@see CustomForm}, beside the one {@see CustomForm::submit()} already
 * performs.
 */
final class CustomDifficultyException extends \InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly string $blame = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
