<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Bridge;

use SugarCraft\Plugins\Bridge\ProgressLine;

/** What the message behind an open placeholder waits for. */
enum AwaitedReply
{
    /** The reply of its turn. */
    case Turn;

    /** The answer of a command. Text that only looks like one can still start a turn. */
    case Answer;

    /** Its turn, which has not begun: the host can still refuse it. */
    case Admission;

    /** What the host says to a prompt it took ("admitted"), which looked like $this before that. */
    public function admittedAs(string $admitted): self
    {
        return match ($admitted) {
            'started', 'steered' => self::Turn,
            'queued', 'pending' => $this === self::Turn ? self::Admission : $this,
            default => $this,
        };
    }

    /** Whether a text for $line may take over a placeholder that waits for this. */
    public function yieldsTo(ProgressLine $line): bool
    {
        return match ($line) {
            ProgressLine::Any => true,
            ProgressLine::OfACommand => $this === self::Answer,
            ProgressLine::WithoutATurn => $this !== self::Turn,
        };
    }
}
