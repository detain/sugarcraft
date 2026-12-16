<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

/**
 * Ask the App to take every finished agent run off the window strip and the
 * agent strip at once — the palette's "Dismiss finished agents", the bulk
 * form of a finished chip's `×` ({@see App::dismissFinishedAgents()}).
 */
final class DismissFinishedAgentsMsg implements Msg
{
}
