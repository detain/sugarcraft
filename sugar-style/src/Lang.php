<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Core\I18n\Lang as BaseLang;

/**
 * Per-library translation facade for sugar-style.
 *
 * Original — no upstream counterpart: the per-lib `Lang` facade is a
 * SugarCraft i18n convention, and lipgloss ships no strings of its own.
 *
 * Wraps the shared {@see \SugarCraft\Core\I18n\T} registry with the
 * `'style'` namespace baked in. Translated strings live in
 * {@see ../lang/en.php}.
 *
 * @extends BaseLang
 */
final class Lang extends BaseLang
{
    protected const NAMESPACE = 'style';
    protected const DIR = __DIR__ . '/../lang';
}
