<?php

declare(strict_types=1);

namespace SugarCraft\Core;

/**
 * Internal sentinel produced by {@see Cmd::sequence()}. The Program
 * unpacks the inner Cmds and runs them strictly in order, one Cmd per
 * loop tick — each Cmd's Msg is dispatched (and processed by
 * `update()`) before the next Cmd starts, and the sequence never
 * completes inside a single dispatch. Contrast with {@see BatchMsg},
 * which is also ordered and not concurrent, but fires every member
 * back-to-back on a single next tick instead of yielding between steps.
 *
 * Models never see this directly — the runtime intercepts it during
 * dispatch.
 */
final class SequenceMsg implements Msg
{
    /** @param list<\Closure> $cmds */
    public function __construct(public readonly array $cmds)
    {
    }
}
