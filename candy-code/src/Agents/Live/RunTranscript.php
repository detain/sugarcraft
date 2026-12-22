<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

/**
 * A run's log as a view on screen follows it: how far it was read and the
 * rows it gave so far. {@see refresh()} reads one window of what the log
 * gained and projects only that ({@see TranscriptRows}), so an update costs
 * what is new and a frame costs nothing.
 *
 * A value: {@see refresh()} answers with the same instance when the log stood still.
 */
final readonly class RunTranscript
{
    /**
     * Windows read at once by {@see open()}, so a finished run's whole
     * transcript (up to 4 MB) is on screen at once instead of over the ticks.
     */
    private const OPEN_READS = 64;

    /** The most rows a view keeps; a longer run's oldest ones are in its log only. */
    public const MAX_ROWS = 4000;

    private function __construct(
        private AgentTranscriptTail $tail,
        private TranscriptRows $projected,
    ) {
    }

    /**
     * The log at $path, read from its start. It need not exist yet.
     *
     * @param ?string $shown how the user is to read the path; null shows it as it is
     */
    public static function open(string $path, ?string $shown = null, int $maxRows = self::MAX_ROWS): self
    {
        $transcript = new self(AgentTranscriptTail::of($path), TranscriptRows::none()->limitedTo($maxRows, $shown ?? $path));
        for ($read = 0; $read < self::OPEN_READS; $read++) {
            $next = $transcript->refresh();
            if ($next === $transcript) {
                break;
            }
            $transcript = $next;
        }

        return $transcript;
    }

    /** With one more window of the log read, or this instance when it gained no whole line. */
    public function refresh(): self
    {
        [$items, $tail] = $this->tail->next();

        return $items === [] && $tail->offset() === $this->tail->offset() ? $this : new self($tail, $this->projected->with($items));
    }

    public function path(): string
    {
        return $this->tail->path();
    }

    /** @return list<\SugarCraft\Code\Message> */
    public function rows(): array
    {
        return $this->projected->rows();
    }

    /** Whether the log says the run read message $msgId. */
    public function delivered(string $msgId): bool
    {
        return $this->projected->delivered($msgId);
    }
}
