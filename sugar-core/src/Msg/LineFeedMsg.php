<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\KeyType;

/**
 * A line feed byte (0x0a) read from the terminal.
 *
 * It is an Enter key press in every respect: type, label and modifiers are the
 * ones of a plain Enter, so `enter` bindings and Enter arms answer it without
 * knowing this class. In raw mode the Enter key itself sends a carriage return,
 * though, so on a terminal without the Kitty keyboard protocol this byte is a
 * typed Ctrl+J. An app that wants the two apart asks `instanceof LineFeedMsg`
 * before its Enter arm.
 */
final class LineFeedMsg extends KeyMsg
{
    public function __construct(bool $alt = false)
    {
        parent::__construct(KeyType::Enter, alt: $alt);
    }
}
