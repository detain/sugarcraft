<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

/**
 * A click on the status bar's permission-mode badge, sent by the hosted
 * chat to the shell: open the list of modes above the badge. No payload —
 * the shell reads the badge's position off the frame that was clicked, and
 * the modes off the session's own gate.
 */
final readonly class OpenPermissionModeMenuMsg implements Msg
{
}
