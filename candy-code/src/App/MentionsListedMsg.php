<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;

/**
 * The project's files have been listed again for the `@` popup
 * ({@see \SugarCraft\Code\Chat\MentionRefresh}).
 *
 * Payload-free, and no route answers it: the popup reads its rows from
 * {@see \SugarCraft\Code\Attachments\MentionIndex} on every frame, so all this
 * does is have the next frame drawn.
 */
final class MentionsListedMsg implements Msg
{
}
