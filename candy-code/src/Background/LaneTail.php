<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\ToolSummary;
use SugarCraft\Code\Agents\WorktreeManager;

/**
 * What a background `Task` run was doing when it was cut off, read back from
 * its own transcript log, for the announcement of a run that timed out or was
 * stopped.
 *
 * WHY. Such a run has no final answer: its turn was killed mid-step, so the
 * daemon's buffer holds no output, and the announcement used to say only
 * `Output: (none)`. The agent that started the run then could not tell a run
 * that nearly finished from one that never began, and re-dispatched it
 * blind. The transcript the run kept while it worked
 * (`~/.candy-code/subagents/<session>/<run>.jsonl`) still holds its last
 * words and its last tool calls; this reads the end of it once, when the run
 * settles.
 *
 * Model-facing text: English by G-13, like the rest of the announcement.
 */
final class LaneTail
{
    /** The most of the run's last assistant text quoted, the size a cancelled run's partial output is cut to. */
    public const MAX_TEXT_CHARS = 12_288;

    /** How many of the run's last tool calls are named, one line each. */
    public const MAX_TOOL_CALLS = 3;

    /** How much of the log's end is read; a run's last step fits in far less. */
    public const READ_BYTES = 262_144;

    private function __construct()
    {
    }

    /**
     * The tail of $session's run as announcement lines, or null when the
     * session kept no transcript (a `/bg` prompt, a run that never started)
     * or nothing in it could be read.
     *
     * @param string|null $logRoot where transcripts live; null is {@see SubAgentTranscriptLog::defaultRoot()}
     */
    public static function of(BackgroundSession $session, ?string $logRoot = null): ?string
    {
        // A `/fork` session's turn runs as the fork it continues, so the
        // transcripts its runs write are filed under the fork's id.
        $path = self::logOf($session->forkedSessionId() ?? $session->id, $logRoot);
        if ($path === null) {
            return null;
        }
        $entries = self::lastEntries($path);
        if ($entries === []) {
            return null;
        }

        $text = null;
        $thinking = null;
        $calls = [];
        foreach ($entries as $entry) {
            $value = \is_string($entry['text'] ?? null) ? trim($entry['text']) : '';
            switch ($entry['t'] ?? null) {
                case SubAgentTranscriptLog::T_ASSISTANT:
                    if ($value !== '') {
                        $text = $value;
                    }
                    break;
                case SubAgentTranscriptLog::T_THINKING:
                    if ($value !== '') {
                        $thinking = $value;
                    }
                    break;
                case SubAgentTranscriptLog::T_TOOL_CALL:
                    if (\is_string($entry['tool'] ?? null) && $entry['tool'] !== '') {
                        $summary = ToolSummary::of($entry['tool'], \is_array($entry['args'] ?? null) ? $entry['args'] : []);
                        $calls[] = trim($entry['tool'] . ' ' . $summary);
                    }
                    break;
            }
        }

        $lines = [];
        $calls = \array_slice($calls, -self::MAX_TOOL_CALLS);
        if ($calls !== []) {
            $lines[] = 'Its last tool calls, oldest first:';
            foreach ($calls as $call) {
                $lines[] = '- ' . self::oneLine($call);
            }
        }
        $said = $text ?? $thinking;
        if ($said !== null) {
            $lines[] = sprintf(
                'Its last %s (the last %d characters at most):',
                $text !== null ? 'message' : 'reasoning',
                self::MAX_TEXT_CHARS,
            );
            $lines[] = mb_strlen($said, 'UTF-8') > self::MAX_TEXT_CHARS
                ? '…' . mb_substr($said, -self::MAX_TEXT_CHARS, null, 'UTF-8')
                : $said;
        }
        if ($lines === []) {
            $lines[] = 'Its transcript records no message or tool call yet.';
        }
        if (!\SugarCraft\Code\Cli\LaunchContext::incognito()) {
            // Of an incognito launch it is gone by the time this is read ({@see \SugarCraft\Code\Agents\Live\UnkeptRuns}).
            $lines[] = 'Its transcript: ' . $path;
        }
        $lines[] = self::resumability($session, basename($path, '.jsonl'));

        return implode("\n", $lines);
    }

    /**
     * The transcript of session $id's run: the first log in its directory,
     * the same pick the live view makes, so the tail and the view agree.
     */
    private static function logOf(string $id, ?string $logRoot): ?string
    {
        $logRoot ??= SubAgentTranscriptLog::defaultRoot();
        if ($logRoot === null || preg_match('/^[A-Za-z0-9._-]+$/', $id) !== 1) {
            return null;
        }
        $logs = glob(rtrim($logRoot, '/') . '/' . $id . '/*.jsonl') ?: [];
        sort($logs);
        if ($logs === [] || !SubAgentTranscriptLog::isLogPath($logs[0], $logRoot) || is_link($logs[0])) {
            return null;
        }

        return $logs[0];
    }

    /**
     * The whole items in the last {@see READ_BYTES} of $path, oldest first;
     * a line cut by the read's start is dropped, an unreadable one skipped.
     *
     * @return list<array<string, mixed>>
     */
    private static function lastEntries(string $path): array
    {
        $size = @filesize($path);
        $handle = $size === false ? false : @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }
        try {
            $from = max(0, $size - self::READ_BYTES);
            if ($from > 0) {
                fseek($handle, $from);
            }
            $bytes = (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        $lines = explode("\n", $bytes);
        if ($from > 0) {
            array_shift($lines);
        }
        $entries = [];
        foreach ($lines as $line) {
            $entry = $line === '' ? null : json_decode($line, true);
            if (\is_array($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Whether the run can be continued. A killed run saved no resume point,
     * so it cannot; what it changed in an isolated worktree is still there,
     * and naming that tree is what lets the next run pick the work up.
     */
    private static function resumability(BackgroundSession $session, string $runId): string
    {
        $fork = $session->forkedSessionId();
        if ($fork !== null) {
            // The conversation it forked is stored and continues; only the
            // step that was cut off is lost with the turn.
            return sprintf(
                'Resumable: yes, as a conversation: `candy-code --resume %s` continues the session it forked, though'
                    . ' this turn\'s unfinished step was not saved; ask there for what is left.',
                $fork,
            );
        }
        $line = 'Resumable: no. The run was cut off mid-step and saved no resume point; start a new Task with what is left to do.';
        if ($session->workingDirectory === '' || !is_dir($session->workingDirectory)) {
            return $line;
        }
        try {
            $manager = WorktreeManager::new($session->workingDirectory);
            $branch = $manager->branchOf($runId);
            if ($branch === null) {
                return $line;
            }
            $path = $manager->worktreePath($runId);
        } catch (\Throwable) {
            return $line;
        }

        return $line . sprintf(' Its worktree %s (branch %s) keeps what it changed.', $path, $branch);
    }

    private static function oneLine(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text, 'UTF-8') > 200 ? rtrim(mb_substr($text, 0, 199, 'UTF-8')) . '…' : $text;
    }
}
