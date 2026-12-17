<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Lang;

/**
 * One answer the permission modal advertises: the keys that give it and what
 * it does, as a `lang/` key plus its placeholders.
 *
 * The modal paints a LIST of these ({@see PermissionAnswers::for()}), one row
 * each on an ordinary prompt and joined into a compact footer on the agent's
 * own question, so a new answer is one more element in that list rather than
 * one more hand-built line in the renderer.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final readonly class PermissionAnswer
{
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

    /** The label in the active locale. */
    public function text(): string
    {
        return Lang::t($this->label, $this->params);
    }
}
