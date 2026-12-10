<?php

declare(strict_types=1);

namespace SugarCraft\Files\Msg;

use SugarCraft\Core\Msg;

/**
 * Fired once per polling generation of an armed directory watch.
 *
 * Implements the {@see Msg} marker because sugar-core's Program pumps
 * timer resolutions through a `?Msg`-typed callback
 * ({@see \SugarCraft\Core\Program}): a class that is not a Msg turns the
 * resolution into an "Unhandled promise rejection" TypeError, so the
 * Model never learns a generation came due. The Manager dispatches it by
 * instanceof — the house Msg family carries no id constants.
 *
 * No upstream — house pattern (candy-files P4-7, G11 residual).
 */
final readonly class DirectoryWatchTickMsg implements Msg
{
}
