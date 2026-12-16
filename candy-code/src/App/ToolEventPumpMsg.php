<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;
use SugarCraft\Code\Chat;

/**
 * Wake-up telling {@see Chat} to drain its live tool-event inbox, as much
 * of it as one update's time budget allows (§1 E1).
 *
 * Deliberately payload-free. The events themselves live in the single shared
 * queue {@see Chat} hands its backend's `$onEvent` callback, and carrying them
 * in the Msg instead would create a SECOND ordering authority: a tick that
 * drained the queue while an earlier batch was still walking back through
 * `Cmd::send()` could apply a later event first, and a {@see
 * \SugarCraft\Code\Events\ToolFinished} landing before its own {@see \SugarCraft\Code\Events\ToolStarted} appends
 * a result with no placeholder to replace.
 *
 * Emitted from two places: {@see Chat::subscriptions()}'s poll (the edge that
 * notices the backend queued something) and {@see Chat::update()} itself
 * (which re-sends one when its budget left entries behind, so a backlog
 * drains a budget per frame rather than one entry per tick).
 *
 * Distinct from {@see BackendToolEventsMsg}, which carries the events that
 * were STILL unpumped when the turn's promise resolved, together with the
 * turn's final reply.
 */
final class ToolEventPumpMsg implements Msg
{
}
