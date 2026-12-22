<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\LineFeedMsg;

/**
 * Reads the line feed byte as the Ctrl+J it is typed with, so that a plain
 * terminal and one with the Kitty protocol press the same key. Both doors of
 * the UI call it before anything looks at the key: an Enter arm that saw the
 * line feed first would send the draft.
 */
final class CtrlJ
{
    public static function of(Msg $msg): Msg
    {
        return $msg instanceof LineFeedMsg && !$msg->alt
            ? new KeyMsg(KeyType::Char, 'j', ctrl: true)
            : $msg;
    }
}
