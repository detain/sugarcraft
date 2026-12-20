<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Channel\Msg;

use SugarCraft\SshServer\Channel\ChannelMsg;
use SugarCraft\SshServer\Session;

/**
 * PTY request channel message.
 *
 * Emitted when the SSH client requests a pseudo-terminal (`wantPty` = true)
 * or releases it (`wantPty` = false).
 */
final class PtyReqMsg extends ChannelMsg
{
    public function __construct(
        public readonly bool $wantPty,
        public readonly string $term = '',
        public readonly int $cols = Session::DEFAULT_COLS,
        public readonly int $rows = Session::DEFAULT_ROWS,
        public readonly int $widthPx = 0,
        public readonly int $heightPx = 0,
    ) {}
}
