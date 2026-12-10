<?php

declare(strict_types=1);

namespace SugarCraft\Video\Msg;

use SugarCraft\Core\Msg;
use SugarCraft\Video\Decode\RgbFrame;

/**
 * The async thumbnail answer (P3-3): one requested second, one delivered
 * frame — or null when any soft outcome refused it.
 *
 * Produced by {@see \SugarCraft\Video\Player::frameAtCmd()} riding a
 * {@see \SugarCraft\Video\Decode\AsyncDecoder::thumbnailAsync()} promise. The
 * Player folds it into the frameAt memo on update(), so the synchronous
 * {@see \SugarCraft\Video\Player::frameAt()} sees the async win without ever
 * blocking on it. Null is ORDINARY: a refused peek is a fact about the
 * source, not an error about the session (SV-M25/025 law).
 *
 * Message structs get a plain public constructor — the dated factory
 * exemption (sc-26/sugar-core-039/DX-19) makes `new <Msg>(...)` the faithful
 * mirror here, so there is deliberately no ::new().
 */
final class FrameReadyMsg implements Msg
{
    public function __construct(
        public readonly float $sec,
        public readonly ?RgbFrame $frame,
    ) {
    }
}
