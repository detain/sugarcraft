<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Lang;

/** A message the user sent a run that nobody read, as {@see SentMessages} found it. */
final readonly class LostMessage
{
    private const QUOTED = 200;

    public function __construct(
        public string $msgId,
        /** The run or workflow step it was for. */
        public string $runId,
        public string $name,
        /** The conversation the user sent it from. */
        public string $sessionId,
        public string $text,
        /** Whether the run is a workflow's that can be resumed, and hands the message on when it is. */
        public bool $keptForResume = false,
    ) {
    }

    /** What the user is told, on one line. */
    public function notice(): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($this->text, 'UTF-8')));

        return Lang::t($this->keptForResume ? 'host.runs.message_kept' : 'host.runs.message_lost', [
            'name' => $this->name,
            'text' => mb_strlen($text, 'UTF-8') > self::QUOTED ? mb_substr($text, 0, self::QUOTED, 'UTF-8') . '…' : $text,
        ]);
    }

    /** The same beside the message itself, as the reason it failed. */
    public function reason(): string
    {
        return Lang::t('host.runs.message_unread');
    }
}
