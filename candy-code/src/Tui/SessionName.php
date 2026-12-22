<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Core\Model;

/**
 * What an open session is called on screen: one source, one fallback.
 *
 * The name lives on the session's own Chat ({@see Chat::currentSessionName()}),
 * which `/rename`, the title editor and the automatic title all write. The
 * tab strip, the Sessions pane and the desktop notices read it from there
 * through {@see ofTab()}, so none of them keeps a copy that goes stale. The
 * name a {@see SessionTab} was opened with counts only while no Chat stands
 * behind the tab.
 */
final class SessionName
{
    private function __construct()
    {
    }

    /** The display name of the tab $model runs in, opened as $tab. */
    public static function ofTab(?Model $model, ?SessionTab $tab): string
    {
        return self::shown($model instanceof Chat ? $model->currentSessionName() : $tab?->sessionName);
    }

    /** $name made safe for a row, or the one word every surface has for a session nobody named yet. */
    public static function shown(?string $name): string
    {
        $safe = PaneLabel::safe($name ?? '');

        return $safe === '' ? Lang::t('tabs.name_new') : $safe;
    }
}
