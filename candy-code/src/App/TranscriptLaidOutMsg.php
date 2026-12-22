<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;

/**
 * More of a long transcript is laid out, and the chat is scrolled further up
 * than the frame on screen could show
 * ({@see \SugarCraft\Code\Tui\Transcript\TranscriptFill}).
 *
 * Payload-free, and no route answers it: all it does is have the next frame
 * drawn.
 */
final class TranscriptLaidOutMsg implements Msg
{
}
