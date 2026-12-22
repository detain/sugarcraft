<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

/** The wheel turned over the open run list: its selection moves by $rows, down when positive. */
final readonly class ScrollRunListMsg implements Msg
{
    public function __construct(public int $rows)
    {
    }
}
