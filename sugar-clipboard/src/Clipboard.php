<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

use Closure;

/**
 * The one clipboard surface an application binds to.
 *
 * A configured, immutable value object: selection, terminator, ceilings,
 * terminal model, fallback chain, fallback policy. Every {@code with*()}
 * returns a new instance, so a command handler can narrow a shared default
 * (say, to the PRIMARY selection with a belt-and-braces fallback) without
 * mutating the program's baseline.
 *
 * The law this façade encodes — and the order is the whole point:
 *
 * 1. OSC 52 is built first, always valid, bounded. If the terminal is
 *    listening (or will be, once the user flips tmux's gate), this leg
 *    delivers; it is pure byte construction and can never fail.
 * 2. The fallback chain runs per policy. {@see Fallback::Always} implements
 *    the law candy-code actually shipped: OSC 52 goes out regardless, the
 *    native tool rides alongside, and the tool's failure means "not copied
 *    by this route", never "nothing was copied". {@see Fallback::WhenUnsupported}
 *    (the default) conserves spawns on terminals that demonstrably accept
 *    OSC 52 and stays honest about unknowns: Unknown classifies as
 *    unsupported, so the chain runs.
 * 3. The Outcome carries both legs. Callers announce from {@see
 *    Outcome::via()} instead of guessing.
 *
 * Nothing in the write path ever throws for content reasons: oversized text
 * is clipped and flagged ({@see Outcome::clipped()}), never rejected — the
 * escape stream is synchronous and hostile-size payloads ride it like a
 * flood. Construction-time errors (ungrammatical selection, negative
 * ceilings) throw immediately: they are programming bugs, not data.
 */
final class Clipboard
{
    private function __construct(
        private string $selection,
        private Terminator $terminator,
        private int $maxChars,
        private int $maxBytes,
        private Terminal $terminal,
        private Chain $chain,
        private Fallback $fallback,
    ) {
    }

    public static function new(
        string $selection = Selection::CLIPBOARD,
        Terminator $terminator = Terminator::Bel,
        int $maxChars = Osc52::MAX_CHARS,
        int $maxBytes = Osc52::MAX_BYTES,
        ?Terminal $terminal = null,
        ?Chain $chain = null,
        Fallback $fallback = Fallback::WhenUnsupported,
    ): self {
        $normalized = Selection::normalize($selection);
        if ($maxChars < 0) {
            throw new \InvalidArgumentException('the OSC 52 character ceiling cannot be negative; got ' . $maxChars);
        }

        if ($maxBytes < 0) {
            throw new \InvalidArgumentException('the OSC 52 byte ceiling cannot be negative; got ' . $maxBytes);
        }

        return new self(
            $normalized,
            $terminator,
            $maxChars,
            $maxBytes,
            $terminal ?? Terminal::new(),
            $chain ?? Chain::new(),
            $fallback,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function copyWith(array $overrides): self
    {
        $pick = static fn (string $key, mixed $current): mixed => array_key_exists($key, $overrides) ? $overrides[$key] : $current;

        return new self(
            Selection::normalize((string) $pick('selection', $this->selection)),
            $pick('terminator', $this->terminator),
            (int) $pick('maxChars', $this->maxChars),
            (int) $pick('maxBytes', $this->maxBytes),
            $pick('terminal', $this->terminal),
            $pick('chain', $this->chain),
            $pick('fallback', $this->fallback),
        );
    }

    public function withSelection(string $selection): self
    {
        return $this->copyWith(['selection' => $selection]);
    }

    public function withTerminator(Terminator $terminator): self
    {
        return $this->copyWith(['terminator' => $terminator]);
    }

    public function withMaxChars(int $maxChars): self
    {
        if ($maxChars < 0) {
            throw new \InvalidArgumentException('the OSC 52 character ceiling cannot be negative; got ' . $maxChars);
        }

        return $this->copyWith(['maxChars' => $maxChars]);
    }

    public function withMaxBytes(int $maxBytes): self
    {
        if ($maxBytes < 0) {
            throw new \InvalidArgumentException('the OSC 52 byte ceiling cannot be negative; got ' . $maxBytes);
        }

        return $this->copyWith(['maxBytes' => $maxBytes]);
    }

    public function withTerminal(Terminal $terminal): self
    {
        return $this->copyWith(['terminal' => $terminal]);
    }

    public function withChain(Chain $chain): self
    {
        return $this->copyWith(['chain' => $chain]);
    }

    public function withFallback(Fallback $fallback): self
    {
        return $this->copyWith(['fallback' => $fallback]);
    }

    public function selection(): string
    {
        return $this->selection;
    }

    public function terminator(): Terminator
    {
        return $this->terminator;
    }

    public function maxChars(): int
    {
        return $this->maxChars;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function terminal(): Terminal
    {
        return $this->terminal;
    }

    public function chain(): Chain
    {
        return $this->chain;
    }

    public function fallback(): Fallback
    {
        return $this->fallback;
    }

    /**
     * Build the OSC 52 set sequence only — no chain, no emission. This is
     * what a caller hands to an escape-writer channel (sugar-core's Cmd or a
     * raw frame write); sugar-core's Ansi::setClipboard produces the exact
     * same bytes for the same text, selection and terminator.
     */
    public function sequence(string $text): string
    {
        [$clip] = Osc52::clip($text, $this->maxChars, $this->maxBytes);

        return Osc52::OSC . '52;' . $this->selection . ';' . base64_encode($clip) . $this->terminator->bytes();
    }

    /**
     * Copy: build the OSC 52 leg, run the fallback per policy, report both.
     *
     * The chain receives the FULL original text — native tools are bounded
     * by their own hosts, not by the escape-stream ceiling, so a clipped
     * OSC 52 leg never truncates what pbcopy/wl-copy actually carry.
     */
    public function write(string $text): Outcome
    {
        [$clip, $wasClipped] = Osc52::clip($text, $this->maxChars, $this->maxBytes);
        $bytes = Osc52::OSC . '52;' . $this->selection . ';' . base64_encode($clip) . $this->terminator->bytes();

        $support = $this->terminal->detect();
        $attempts = match ($this->fallback) {
            Fallback::Always => $this->chain->copy($text),
            Fallback::WhenUnsupported => $support->credible() ? [] : $this->chain->copy($text),
            Fallback::Never => [],
        };

        return Outcome::new($bytes, $wasClipped, strlen($text), $support, $attempts);
    }

    /**
     * The OSC 52 query frame for this clipboard's selection/terminator: a
     * terminal that answers pastes a write-shaped frame back at stdin,
     * {@see parse()} reads it.
     */
    public function query(): string
    {
        return Osc52::query($this->selection, $this->terminator);
    }

    /**
     * @return array{kind: string, selection: string, data: string|null}|null
     */
    public static function parse(string $frame): ?array
    {
        return Osc52::parse($frame);
    }

    /**
     * Answer a terminal's own OSC 52 read query: a reply IS a set-shaped
     * body (git-server's buildReadResponse law), so this is just set().
     */
    public static function answer(string $plainText, string $selection = Selection::CLIPBOARD): string
    {
        return Osc52::set($plainText, $selection);
    }
}
