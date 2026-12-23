<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use SugarCraft\Core\I18n\Lang as BaseLang;

/**
 * Translations of this library's own command line tools (`lang/`).
 *
 * Not to be confused with {@see \SugarCraft\Plugins\Lang}, the base that plugins
 * extend for their catalogs; that one refuses the namespace used here.
 */
final class Lang extends BaseLang
{
    protected const NAMESPACE = 'plugins';
    protected const DIR = __DIR__ . '/../../lang';
}
