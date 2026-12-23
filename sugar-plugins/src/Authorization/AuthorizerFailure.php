<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** Why a lookup gave no answer. The values are words for a log line. */
enum AuthorizerFailure: string
{
    case NotStarted = 'not-started';
    case Busy = 'busy';
    case TimedOut = 'timed-out';
    case Failed = 'failed';
    case TooLong = 'too-long';
    case Malformed = 'malformed';
    case LeftProcesses = 'left-processes';
    case Outdated = 'outdated';
    case Stopped = 'stopped';

    public function describe(): string
    {
        return match ($this) {
            self::NotStarted => 'the authorizer could not be started or reached',
            self::Busy => 'too many lookups are waiting',
            self::TimedOut => 'the authorizer did not answer in time',
            self::Failed => 'the authorizer reported an error',
            self::TooLong => 'the answer of the authorizer is too long',
            self::Malformed => 'the answer of the authorizer does not have the documented shape',
            self::LeftProcesses => 'the authorizer exited but left a process holding its output open',
            self::Outdated => 'the address or guest status of this person changed during the lookup',
            self::Stopped => 'the lookup was stopped before it had an answer',
        };
    }
}
