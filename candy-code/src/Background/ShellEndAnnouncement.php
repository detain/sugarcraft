<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

/**
 * What the model is told when one of its background shells ends: a
 * user-role turn, the same door a settled background session's
 * {@see BackgroundSession::announcement()} takes. The human's one-line
 * transcript notice is {@see \SugarCraft\Code\Chat\ShellEndNotice}.
 *
 * WHY THE MODEL IS TOLD AT ALL. Bash's `run_in_background` answers a shell id
 * and returns; before this, nothing ever came back, so an orchestrating model
 * that detached a long job either polled `ShellOutput` (spending turns) or
 * said "I'll be woken when it exits" and never was. The rows come from
 * {@see BackgroundShellRegistry::takeEnded()}, which hands each ended shell
 * over once and never one `ShellStop` ended.
 *
 * English on purpose, like every model-facing frame in this namespace.
 */
final class ShellEndAnnouncement
{
    private function __construct()
    {
    }

    /**
     * The model-facing text for one ended shell: outcome, label, age, each
     * stream's tail and size, and how to read the rest.
     *
     * @param array<string, mixed> $row a {@see BackgroundShellRegistry::takeEnded()} row
     */
    public static function text(array $row): string
    {
        $id = (string) ($row['id'] ?? '?');
        $label = trim((string) ($row['label'] ?? ''));
        $lines = [sprintf(
            '[Background shell %s%s %s (started %s ago)]',
            $id,
            $label === '' ? '' : sprintf(" ('%s')", $label),
            self::outcome($row),
            self::age((float) ($row['ageSeconds'] ?? 0.0)),
        )];
        if (\is_string($row['exitNote'] ?? null) && $row['exitNote'] !== '') {
            $lines[] = 'Note: ' . $row['exitNote'];
        }
        foreach (['stdout', 'stderr'] as $stream) {
            $lines[] = self::streamBlock($stream, (string) ($row[$stream . 'Tail'] ?? ''), (int) ($row[$stream . 'Bytes'] ?? 0));
        }
        $lines[] = sprintf('Read its whole output with ShellOutput {shell_id: "%s", cursor: "0.0"}.', $id);

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $row */
    private static function outcome(array $row): string
    {
        $code = $row['exitCode'] ?? null;
        if (($row['expired'] ?? false) === true) {
            return sprintf(
                'was killed at its %d s lifetime wall%s',
                (int) ($row['lifetimeSeconds'] ?? BackgroundShellRegistry::MAX_LIFETIME_SECONDS),
                \is_int($code) ? sprintf(' (exit code %d)', $code) : '',
            );
        }

        return \is_int($code) ? sprintf('exited with code %d', $code) : 'ended (exit code unknown)';
    }

    private static function streamBlock(string $stream, string $tail, int $bytes): string
    {
        if ($bytes <= 0) {
            return $stream . ': (empty)';
        }
        $shown = \strlen($tail);
        $head = $shown < $bytes
            ? sprintf('%s (%d bytes, last %d shown):', $stream, $bytes, $shown)
            : sprintf('%s (%d bytes):', $stream, $bytes);

        return $head . "\n" . rtrim($tail);
    }

    private static function age(float $seconds): string
    {
        $total = (int) \max(0, round($seconds));
        $h = intdiv($total, 3600);
        $m = intdiv($total % 3600, 60);
        $s = $total % 60;

        return match (true) {
            $h > 0 => sprintf('%dh %02dm', $h, $m),
            $m > 0 => sprintf('%dm %02ds', $m, $s),
            default => sprintf('%ds', $s),
        };
    }
}
