<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** Where a message was written: alone with the bot, or where others read along. */
enum Place: string
{
    case Dm = 'dm';
    case Room = 'room';
}
