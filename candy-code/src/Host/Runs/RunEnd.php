<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

/** Whether a run can still read a message: what {@see SentMessages} asks of each run the user wrote to. */
enum RunEnd
{
    case Going;
    case Over;
    /** A workflow's run that stopped before its end: resumed, it hands on what its agents had not read. */
    case Resumable;
}
