<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

use function strlen;

/**
 * What one {@see Clipboard::write()} actually did.
 *
 * The escape bytes sit beside the fallback attempts and the terminal's own
 * verdict, because "copied" is a three-way question now: did the terminal
 * accept OSC 52 (credible support), did a native tool run and exit 0 (an
 * attempt succeeded), and how much of the text survived (clipped). Nothing
 * here decides user-facing prose — {@see via()} names the winning route and
 * {@see succeeded()} folds the verdict; the application picks the words.
 *
 * Immutable value object: built once by the façade, read-only afterwards.
 */
final class Outcome
{
    /**
     * @param list<Attempt> $attempts
     */
    private function __construct(
        private string $bytes,
        private bool $clipped,
        private int $originalBytes,
        private Support $support,
        private array $attempts,
    ) {
    }

    /**
     * @param list<Attempt> $attempts
     */
    public static function new(
        string $bytes,
        bool $clipped,
        int $originalBytes,
        Support $support,
        array $attempts,
    ): self {
        if ($originalBytes < 0) {
            throw new \InvalidArgumentException('the original byte count cannot be negative; got ' . $originalBytes);
        }

        foreach ($attempts as $attempt) {
            if (!$attempt instanceof Attempt) {
                throw new \InvalidArgumentException('every fallback outcome must be an Attempt');
            }
        }

        return new self($bytes, $clipped, $originalBytes, $support, array_values($attempts));
    }

    /**
     * The exact OSC 52 frame to hand to an escape writer.
     */
    public function bytes(): string
    {
        return $this->bytes;
    }

    /**
     * True when the OSC 52 leg carried less than the full text — the byte or
     * character ceiling trimmed it. The native tools saw the full text; this
     * only describes what the terminal received.
     */
    public function clipped(): bool
    {
        return $this->clipped;
    }

    /**
     * The length of the text as handed in, so an application can announce
     * "copied 4,000 of 9,000,000 bytes" without re-measuring.
     */
    public function originalBytes(): int
    {
        return $this->originalBytes;
    }

    /**
     * The terminal's own OSC 52 verdict at write time.
     */
    public function support(): Support
    {
        return $this->support;
    }

    /**
     * @return list<Attempt>
     */
    public function attempts(): array
    {
        return $this->attempts;
    }

    /**
     * The copy landed if the terminal credibly takes OSC 52 OR some native
     * tool exited 0. Two honest routes, no double-counting: a Conditional or
     * Unknown terminal with a successful tool is a success; an Accepted
     * terminal needs no tool at all.
     */
    public function succeeded(): bool
    {
        return $this->support->credible() || Chain::succeeded($this->attempts);
    }

    /**
     * Which route carried it: the first succeeding tool's mechanism, else
     * 'osc52' when the terminal is credible, else null. Drives the
     * announcement and any debug log without the caller re-walking attempts.
     */
    public function via(): ?string
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->succeeded()) {
                return $attempt->mechanism();
            }
        }

        return $this->support->credible() ? 'osc52' : null;
    }

    /**
     * Write the frame to a caller-owned stream (default: stdout) and report
     * how many bytes landed. Tests pass a php://memory handle and compare the
     * drained buffer against {@see bytes()}; the library never opens stdout
     * itself, so a caller can route the escape through a buffered writer.
     *
     * @param resource $stream
     */
    public function emit($stream = STDOUT): int
    {
        $written = fwrite($stream, $this->bytes);

        return $written === false ? 0 : $written;
    }
}
