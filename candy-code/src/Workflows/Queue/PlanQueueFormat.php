<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\Queue;

/**
 * Reading and writing the two board shapes a plan queue arrives in: a TSV
 * with a header row (id, est_min, prereqs, locks, status; step_id and target
 * ride as aliases, extra columns belong to the row) and a JSONL file of one
 * object per line. Writes are cell-level: a compare-and-swap rewrite replaces
 * ONLY the status cells it was asked to replace and forwards every other
 * byte, including line endings, untouched — a board is a human document too,
 * and a claim must not reflow it.
 */
final class PlanQueueFormat
{
    /**
     * @return list<PlanQueueRow>
     */
    public static function parse(string $file): array
    {
        $raw = self::read($file);

        return self::isJsonl($file, $raw) ? self::parseJsonl($raw) : self::parseTsv($raw);
    }

    public static function read(string $file): string
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException("The plan queue file {$file} could not be read.");
        }

        return $raw;
    }

    /**
     * True when the board should be written back line-by-line as objects.
     */
    public static function isJsonl(string $file, string $raw): bool
    {
        if (str_ends_with(strtolower($file), '.jsonl') || str_ends_with(strtolower($file), '.ndjson')) {
            return true;
        }

        foreach (explode("\n", $raw) as $line) {
            if (trim($line) === '') {
                continue;
            }

            return str_starts_with(trim($line), '{');
        }

        return false;
    }

    /**
     * @return list<PlanQueueRow>
     */
    public static function parseTsv(string $raw): array
    {
        $lines = preg_split('/\r\n|\n|\r/', rtrim($raw, "\r\n")) ?: [];
        $header = null;
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = explode("\t", $line);
            if ($header === null) {
                $header = array_map(static fn (string $cell): string => trim($cell), $cells);
                continue;
            }
            $assoc = [];
            foreach ($header as $index => $name) {
                $assoc[$name] = $cells[$index] ?? '';
            }
            $rows[] = PlanQueueRow::fromArray($assoc);
        }

        if ($header === null) {
            throw new \InvalidArgumentException('The plan queue board is empty: a tsv board needs a header row.');
        }

        return $rows;
    }

    /**
     * @return list<PlanQueueRow>
     */
    public static function parseJsonl(string $raw): array
    {
        $rows = [];
        $number = 0;
        foreach (explode("\n", $raw) as $line) {
            $number++;
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode(trim($line), true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException("The plan queue board has a malformed jsonl line (line {$number}).");
            }
            $rows[] = PlanQueueRow::fromArray($decoded);
        }

        return $rows;
    }

    /**
     * Rewrite ONLY the status cells named by $updates (id => full cell).
     * Anything that is not a targeted row is forwarded byte-for-byte,
     * terminators included.
     *
     * @param array<string,string> $updates
     */
    public static function rewriteStatusCells(string $raw, bool $jsonl, array $updates): string
    {
        if ($updates === []) {
            return $raw;
        }

        return $jsonl ? self::rewriteJsonl($raw, $updates) : self::rewriteTsv($raw, $updates);
    }

    /**
     * @param array<string,string> $updates
     */
    private static function rewriteTsv(string $raw, array $updates): string
    {
        $parts = preg_split('/(\r\n|\n|\r)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $header = null;
        $statusAt = -1;
        $idAt = -1;
        $out = '';
        $pending = '';
        foreach ($parts as $chunk) {
            if ($chunk === "\r\n" || $chunk === "\n" || $chunk === "\r") {
                $out .= self::rewriteTsvLine($pending, $header, $statusAt, $idAt, $updates) . $chunk;
                if ($header === null && trim($pending) !== '') {
                    $header = array_map('trim', explode("\t", $pending));
                    $statusAt = array_search('status', $header, true);
                    $idAt = array_search('id', $header, true);
                    if ($idAt === false) {
                        $idAt = array_search('step_id', $header, true);
                    }
                    $statusAt = $statusAt === false ? -1 : (int) $statusAt;
                    $idAt = $idAt === false ? -1 : (int) $idAt;
                }
                $pending = '';
                continue;
            }
            $pending .= $chunk;
        }
        if ($pending !== '') {
            $out .= self::rewriteTsvLine($pending, $header, $statusAt, $idAt, $updates);
        }

        return $out;
    }

    /**
     * @param list<string>|null    $header
     * @param array<string,string> $updates
     */
    private static function rewriteTsvLine(string $line, ?array $header, int $statusAt, int $idAt, array $updates): string
    {
        if ($header === null || trim($line) === '' || $statusAt < 0 || $idAt < 0) {
            return $line;
        }
        $cells = explode("\t", $line);
        if ($line === implode("\t", $header) || array_map('trim', $cells) === $header) {
            return $line; // the header row itself
        }
        $id = trim($cells[$idAt] ?? '');
        if ($id === '' || !array_key_exists($id, $updates)) {
            return $line;
        }
        $cells[$statusAt] = $updates[$id];

        return implode("\t", $cells);
    }

    /**
     * @param array<string,string> $updates
     */
    private static function rewriteJsonl(string $raw, array $updates): string
    {
        $parts = preg_split('/(\r\n|\n|\r)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = '';
        $pending = '';
        foreach ($parts as $chunk) {
            if ($chunk === "\r\n" || $chunk === "\n" || $chunk === "\r") {
                $out .= self::rewriteJsonlLine($pending, $updates) . $chunk;
                $pending = '';
                continue;
            }
            $pending .= $chunk;
        }
        if ($pending !== '') {
            $out .= self::rewriteJsonlLine($pending, $updates);
        }

        return $out;
    }

    /**
     * @param array<string,string> $updates
     */
    private static function rewriteJsonlLine(string $line, array $updates): string
    {
        if (trim($line) === '') {
            return $line;
        }
        $decoded = json_decode(trim($line), true);
        if (!is_array($decoded)) {
            return $line;
        }
        $id = trim((string) ($decoded['id'] ?? $decoded['step_id'] ?? ''));
        if ($id === '' || !array_key_exists($id, $updates)) {
            return $line;
        }
        $decoded['status'] = $updates[$id];

        return json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
