<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Core\Util\Width;

/**
 * Writes a run's streamed prose and reasoning into its
 * {@see SubAgentTranscriptLog} while the run works.
 *
 * WHY. The deltas arrive a few characters at a time, and a line per delta
 * would make a log nobody could read. So they are gathered, and written as one
 * item when the step says something else: a tool call, the next step, the end.
 * A step that only thinks can take many minutes, and a view opened in the
 * middle of it used to be empty, so what has gathered is also written at the
 * first delta that finds it older than {@see FLUSH_SECONDS} or larger than
 * {@see FLUSH_BYTES}. There is no timer: a model that stops in mid-sentence
 * leaves its last words unwritten until it goes on or the step ends. Such an
 * item is unfinished, and the one that goes on with it carries `cont: true`. A
 * reader joins them ({@see AgentTranscriptTail::messages()}); one that does
 * not know `cont` shows two paragraphs. A text too long for one line is split the same way.
 *
 * Mutable, one per run, used by the process that runs it.
 */
final class TranscriptRecorder
{
    /** Gathered text is written at the first delta after this long. */
    public const FLUSH_SECONDS = 2.0;

    /** Gathered text is written once there is this much of it. */
    public const FLUSH_BYTES = 4096;

    /**
     * The most text one item carries. Escaping can grow it, and a line past
     * {@see SubAgentTranscriptLog::MAX_LINE_BYTES} would lose its end.
     */
    private const ITEM_BYTES = 8192;

    private string $prose = '';

    private string $thought = '';

    /** Whether the open item of each kind has a written part already. */
    private bool $proseOpen = false;

    private bool $thoughtOpen = false;

    /** What the current step said so far, written or not. */
    private string $said = '';

    private ?float $since = null;

    /** @param \Closure(): float $clock */
    private function __construct(
        private readonly SubAgentTranscriptLog $log,
        private readonly \Closure $clock,
    ) {
    }

    /** @param ?\Closure(): float $clock seconds; null is the real clock */
    public static function to(SubAgentTranscriptLog $log, ?\Closure $clock = null): self
    {
        return new self($log, $clock ?? static fn (): float => microtime(true));
    }

    public function prose(string $delta): void
    {
        $this->prose .= $delta;
        $this->said .= $delta;
        $this->gathered($delta);
    }

    public function thinking(string $delta): void
    {
        $this->thought .= $delta;
        $this->gathered($delta);
    }

    /** The step is over, or turns to a tool: what follows is a new item. */
    public function close(): void
    {
        $this->flush();
        $this->proseOpen = $this->thoughtOpen = false;
        $this->said = '';
    }

    /**
     * The run ended with $output. It is written unless the last step's prose
     * was already it; notes added behind that prose are written alone.
     */
    public function finish(string $output): void
    {
        $output = trim($output);
        $said = trim($this->said);
        if ($output !== '' && $said !== '' && str_starts_with($output, $said)) {
            $this->prose .= substr($output, \strlen($said));
        } elseif ($output !== '') {
            $this->close();
            $this->prose = $output;
        }
        $this->close();
    }

    private function gathered(string $delta): void
    {
        if ($delta === '') {
            return;
        }
        $now = ($this->clock)();
        $this->since ??= $now;
        if ($now - $this->since >= self::FLUSH_SECONDS || \strlen($this->prose) + \strlen($this->thought) >= self::FLUSH_BYTES) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        $this->since = null;
        // The thought first: it is what led to the prose.
        $this->thoughtOpen = $this->write(SubAgentTranscriptLog::T_THINKING, $this->thought, $this->thoughtOpen);
        $this->proseOpen = $this->write(SubAgentTranscriptLog::T_ASSISTANT, $this->prose, $this->proseOpen);
        $this->thought = $this->prose = '';
    }

    /** @return bool whether the item has a written part now */
    private function write(string $type, string $text, bool $open): bool
    {
        // Blank text alone is no item, but inside one it is a paragraph break.
        if ($text === '' || (!$open && trim($text) === '')) {
            return $open;
        }
        for ($at = 0; $at < \strlen($text); $at += \strlen($part)) {
            $rest = substr($text, $at);
            $part = Width::clipBytes($rest, self::ITEM_BYTES, '');
            if ($part === '') {
                // Bytes that are no text at all have no boundary to cut at.
                $part = substr($rest, 0, self::ITEM_BYTES);
            }
            $this->log->append($type, ['text' => $part] + ($open ? ['cont' => true] : []));
            $open = true;
        }

        return $open;
    }
}
