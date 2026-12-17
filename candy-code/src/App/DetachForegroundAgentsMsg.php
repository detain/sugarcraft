<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

/**
 * Ask the App to send every foreground sub-agent of the running turn to the
 * background — the palette's **Detach foreground agents**, the row twin
 * of `Ctrl+B` ({@see DetachForegroundAgents}).
 */
final class DetachForegroundAgentsMsg implements Msg
{
}
