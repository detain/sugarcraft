<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Code\Message;

/**
 * Whether a transcript holds a row of some kind, asked once per transcript.
 *
 * A side pane is asked for its first row several times a frame, and in a
 * session that has none the answer costs a walk of every row. It is a pure
 * function of the rows, so it is kept while they are the same objects.
 *
 * Mirrors no upstream file: charmbracelet has no pane shell.
 */
final class TranscriptScan
{
    /** Transcripts kept: a few tabs' worth, so switching between them does not walk again. */
    private const KEPT_MAX = 4;

    /** @var list<array{history: list<Message>, holds: bool}> */
    private array $kept = [];

    /** Test seam, see {@see observeWalksForTesting()}. */
    private static ?\Closure $walkObserver = null;

    /**
     * @param \Closure(Message): bool $isOne whether a row is of the kind this scan looks for
     */
    private function __construct(private readonly \Closure $isOne)
    {
    }

    /** @param \Closure(Message): bool $isOne */
    public static function new(\Closure $isOne): self
    {
        return new self($isOne);
    }

    /**
     * Whether one of $history's rows is of this kind, newest looked at first.
     *
     * @param list<Message> $history
     */
    public function holds(array $history): bool
    {
        foreach ($this->kept as $kept) {
            if ($kept['history'] === $history) {
                return $kept['holds'];
            }
        }

        if (self::$walkObserver !== null) {
            (self::$walkObserver)();
        }
        $holds = false;
        for ($i = \count($history) - 1; $i >= 0 && !$holds; --$i) {
            $holds = ($this->isOne)($history[$i]);
        }

        $this->kept[] = ['history' => $history, 'holds' => $holds];
        if (\count($this->kept) > self::KEPT_MAX) {
            array_shift($this->kept);
        }

        return $holds;
    }

    /** Test seam: arm (or disarm with null) an observer fired once per walk of a transcript. */
    public static function observeWalksForTesting(?\Closure $observer): void
    {
        self::$walkObserver = $observer;
    }
}
