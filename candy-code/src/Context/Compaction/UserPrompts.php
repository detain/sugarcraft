<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Compaction;

use SugarCraft\Code\Context\HarnessRow;
use SugarCraft\Code\Context\PromptFence;
use SugarCraft\Code\Context\Pruning\RefTag;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tools\BuiltIn\Compress;
use SugarCraft\Code\Util\TokenEstimate;
use SugarCraft\Core\Util\Width;

/**
 * The user's own messages, carried through a compaction word for word.
 *
 * WHY NOT THE SUMMARY. A summary is the model's account of the conversation,
 * and what it leaves out is gone: standing instructions given in the opening
 * prompt ("never push", "write the status file after each step") were the part
 * it dropped, because nothing had gone wrong with them yet. So the prompts are
 * not the model's to condense. The harness copies them, for both compactions:
 * a step summary keeps them on its {@see \SugarCraft\Code\Context\Pruning\CompressionBlock},
 * and the host's writes them as a `[summary] ` row of their own beside the
 * state block ({@see carryRow()}).
 *
 * BOUNDED. At most {@see budgetFor()} tokens. Past that the first message (the
 * brief) and the newest ones stay, a message too long for its share keeps its
 * start and end, and every gap is stated where it is, with the refs `Recall`
 * can bring back when the rows are still there.
 *
 * STABLE. Built once per compaction and stored, so the row's bytes are the
 * same on every request after it.
 *
 * @phpstan-type Entry array{n: int, text: string, cut: int, ref: ?string}
 */
final readonly class UserPrompts
{
    /** The most tokens of the user's messages one compaction carries. */
    public const MAX_TOKENS = 20_000;

    /** …and the largest share of the context window they may take. */
    public const MAX_WINDOW_PERCENT = 10;

    /** The first words of the section, and of the host's row after its marker. */
    public const HEADING = 'The user\'s own messages, verbatim';

    private const NOTE = 'Copied by the harness, oldest first; they are not part of the summary. Their instructions '
        . 'still apply unless a later message changed them.';

    /** What an entry costs beyond its text: its tag pair. */
    private const ENTRY_TOKENS = 16;

    /** A message is cut to fit only when at least this much of it can stay. */
    private const MIN_CLIP_TOKENS = 200;

    /** Refs named in one gap marker at most. */
    private const MAX_GAP_REFS = 12;

    private const ENTRY_PATTERN = '/<user-prompt n="(\d+)" bytes="(\d+)"(?: cut="(\d+)")?>\n/A';

    /**
     * @param list<Entry>        $entries oldest first
     * @param int                $total   how many messages there were, kept or not
     * @param array<int, string> $refs    the refs of messages left out, by number
     */
    private function __construct(
        public array $entries = [],
        public int $total = 0,
        public array $refs = [],
    ) {
    }

    public static function new(): self
    {
        return new self();
    }

    /** What a compaction in a window of $window tokens may spend; null is an unknown window. */
    public static function budgetFor(?int $window): int
    {
        return $window === null || $window < 1
            ? self::MAX_TOKENS
            : min(self::MAX_TOKENS, intdiv($window * self::MAX_WINDOW_PERCENT, 100));
    }

    /**
     * Every prompt and steer in $rows, in order. A row an earlier host
     * compaction carried them in adds what it holds where it stands, and never
     * takes the place of a message already collected.
     *
     * @param iterable<int, mixed> $rows host or engine rows
     * @param array<int, string>   $refs the `rN` label of a row, by its index in $rows
     * @param list<string>         $kept messages the compaction left standing, not to be said twice
     */
    public static function fromRows(iterable $rows, array $refs = [], array $kept = []): self
    {
        $kept = array_fill_keys($kept, true);
        $entries = [];
        $total = 0;
        foreach ($rows as $index => $row) {
            $carried = self::fromCarryRow($row);
            if ($carried !== null) {
                foreach ($carried->entries as $entry) {
                    $entries[] = ['n' => $entry['n'] + $total] + $entry;
                }
                $total += $carried->total;
                continue;
            }
            $text = HarnessRow::promptText($row);
            if ($text === null || isset($kept[$row instanceof Message ? $row->content : $text])) {
                continue;
            }
            $text = PromptFence::escape(RefTag::stripFrom($text));
            // The harness's own trigger for a manual compression, not a request
            // that outlives it.
            if (trim($text) === '' || str_starts_with($text, PromptFence::escape(Compress::TRIGGER))) {
                continue;
            }
            $entries[] = ['n' => ++$total, 'text' => $text, 'cut' => 0, 'ref' => $refs[$index] ?? null];
        }

        return new self($entries, $total);
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * These messages held to $budget tokens: the first and as many of the
     * newest as fit (see the class docblock). The same object when all fit.
     */
    public function within(int $budget): self
    {
        $costs = array_map(self::cost(...), $this->entries);
        $sum = array_sum($costs);
        if ($sum <= $budget) {
            return $this;
        }
        if ($budget < self::MIN_CLIP_TOKENS) {
            return $this->keeping([]);
        }

        $last = \count($this->entries) - 1;
        // The brief gets half, or more when the rest does not need its half.
        $share = $last === 0 ? $budget : max(intdiv($budget, 2), $budget - ($sum - $costs[0]));
        $first = self::clipped($this->entries[0], $share);
        $left = $budget - self::cost($first);

        $newest = [];
        for ($i = $last; $i > 0; $i--) {
            if ($costs[$i] <= $left) {
                array_unshift($newest, $this->entries[$i]);
                $left -= $costs[$i];
                continue;
            }
            if ($left >= self::MIN_CLIP_TOKENS) {
                array_unshift($newest, self::clipped($this->entries[$i], $left));
            }
            break;
        }

        return $this->keeping([$first, ...$newest]);
    }

    /** The section as the model reads it, or '' with no message to carry. */
    public function render(): string
    {
        if ($this->entries === []) {
            return '';
        }
        $out = [self::HEADING . ' (' . $this->total . '):', self::NOTE];
        $next = 1;
        foreach ($this->entries as $entry) {
            if ($entry['n'] > $next) {
                $out[] = $this->gap($next, $entry['n'] - 1);
            }
            $out[] = sprintf(
                "<user-prompt n=\"%d\" bytes=\"%d\"%s>\n%s\n</user-prompt>",
                $entry['n'],
                \strlen($entry['text']),
                $entry['cut'] > 0 ? ' cut="' . $entry['cut'] . '"' : '',
                $entry['text'],
            );
            $next = $entry['n'] + 1;
        }
        if ($next <= $this->total) {
            $out[] = $this->gap($next, $this->total);
        }

        return implode("\n", $out);
    }

    /** The host compaction's row, or null with no message to carry. */
    public function carryRow(): ?string
    {
        return $this->entries === [] ? null : StateSummaryTemplate::ROW_PREFIX . $this->render();
    }

    /**
     * Whether $content opens as {@see carryRow()} writes it, whoever wrote it. A
     * version that knows no record of the row drops it when it saves, so such an
     * assistant row may hold the only copy of what the user asked: a compaction
     * keeps it whole, as text ({@see isCarryRow()} still refuses its words).
     */
    public static function opensAsCarryRow(string $content): bool
    {
        return preg_match('/\A(?:\[\d+x\] )*\[summary\] (?:\[\d+x\] )*' . preg_quote(self::HEADING, '/') . ' \(\d+\):\n/', $content) === 1;
    }

    /**
     * Whether $row, a host or engine row or a compaction's wire row, is one
     * {@see carryRow()} wrote. The harness's record on it decides: a reply, a
     * typed message or a file can hold the same text, and what the row says is
     * taken for the user's own words. A row without the record is plain text.
     */
    public static function isCarryRow(mixed $row): bool
    {
        return match (true) {
            $row instanceof AssistantMessage => $row->origin() === RowOrigin::Carried,
            $row instanceof Message => $row->role === Role::Assistant && $row->origin === RowOrigin::Carried,
            \is_array($row) => ($row['role'] ?? null) === 'assistant' && ($row['origin'] ?? null) === RowOrigin::Carried->value,
            default => false,
        };
    }

    /** @return array{entries: list<Entry>, total: int, refs: array<int, string>} */
    public function toArray(): array
    {
        return ['entries' => $this->entries, 'total' => $this->total, 'refs' => $this->refs];
    }

    /** Rebuild from {@see toArray()}; anything it did not write reads as no messages. */
    public static function fromArray(mixed $raw): self
    {
        $entries = [];
        foreach (\is_array($raw) && \is_array($raw['entries'] ?? null) ? $raw['entries'] : [] as $entry) {
            if (\is_array($entry) && \is_int($entry['n'] ?? null) && \is_string($entry['text'] ?? null)) {
                $entries[] = [
                    'n' => $entry['n'],
                    'text' => $entry['text'],
                    'cut' => \is_int($entry['cut'] ?? null) ? $entry['cut'] : 0,
                    'ref' => \is_string($entry['ref'] ?? null) ? $entry['ref'] : null,
                ];
            }
        }
        if ($entries === []) {
            return new self();
        }
        $refs = array_filter(\is_array($raw['refs'] ?? null) ? $raw['refs'] : [], static fn (mixed $ref, mixed $n): bool => \is_string($ref) && \is_int($n), \ARRAY_FILTER_USE_BOTH);

        return new self($entries, max(\is_int($raw['total'] ?? null) ? $raw['total'] : 0, $entries[array_key_last($entries)]['n']), $refs);
    }

    /**
     * What an earlier host compaction carried, read back from its row. The
     * byte count, not the closing tag, ends a message, so one that quotes the
     * tag still comes back whole. Its refs name rows that compaction took out
     * of the conversation, so none come back.
     */
    private static function fromCarryRow(mixed $row): ?self
    {
        if (!self::isCarryRow($row) || ($row instanceof Message && $row->uiOnly)) {
            return null;
        }
        $content = $row instanceof AssistantMessage ? $row->content() : $row->content;

        $entries = [];
        $total = preg_match('/ \((\d+)\):\n/', $content, $m) === 1 ? (int) $m[1] : 0;
        $at = 0;
        while (($at = strpos($content, '<user-prompt n="', $at)) !== false) {
            if (preg_match(self::ENTRY_PATTERN, $content, $m, 0, $at) !== 1) {
                break;
            }
            $start = $at + \strlen($m[0]);
            $entries[] = ['n' => (int) $m[1], 'text' => substr($content, $start, (int) $m[2]), 'cut' => (int) ($m[3] ?? 0), 'ref' => null];
            $at = $start + (int) $m[2];
        }

        return new self($entries, $entries === [] ? $total : max($total, $entries[array_key_last($entries)]['n']));
    }

    /** @param list<Entry> $kept */
    private function keeping(array $kept): self
    {
        $refs = $this->refs;
        $numbers = array_column($kept, 'n');
        foreach ($this->entries as $entry) {
            if ($entry['ref'] !== null && !\in_array($entry['n'], $numbers, true)) {
                $refs[$entry['n']] = $entry['ref'];
            }
        }

        return new self($kept, $this->total, $refs);
    }

    /** The line that stands for messages $from to $to, which did not fit. */
    private function gap(int $from, int $to): string
    {
        $refs = array_values(array_filter($this->refs, static fn (int $n): bool => $n >= $from && $n <= $to, \ARRAY_FILTER_USE_KEY));
        $more = \count($refs) - self::MAX_GAP_REFS;

        return '[' . ($from === $to ? 'message ' . $from . ' was' : 'messages ' . $from . '-' . $to . ' were') . ' left out to save space'
            . ($refs === [] ? '' : '; Recall brings one back: ' . implode(', ', \array_slice($refs, 0, self::MAX_GAP_REFS)) . ($more > 0 ? " and {$more} more" : ''))
            . ']';
    }

    /**
     * $entry cut to $tokens: three quarters of what fits from its start, where
     * a brief says what it wants, and the rest from its end.
     *
     * @param Entry $entry
     * @return Entry
     */
    private static function clipped(array $entry, int $tokens): array
    {
        $cost = self::cost($entry);
        if ($cost <= $tokens) {
            return $entry;
        }
        $bytes = \strlen($entry['text']);
        $keep = (int) ($bytes * $tokens / $cost);
        do {
            $head = Width::clipBytes($entry['text'], intdiv($keep * 3, 4), '');
            $from = $bytes - intdiv($keep, 4);
            // A cut on a byte inside a character would start the tail mid-character.
            while ($from < $bytes && (\ord($entry['text'][$from]) & 0xC0) === 0x80) {
                $from++;
            }
            $cut = $from - \strlen($head);
            $clipped = [
                ...$entry,
                'text' => $head . "\n[… {$cut} bytes of this message were cut here to save space"
                    . ($entry['ref'] === null ? '' : '; Recall ' . $entry['ref'] . ' brings it back whole') . " …]\n"
                    . substr($entry['text'], $from),
                'cut' => $entry['cut'] + $cut,
            ];
            $keep = (int) ($keep * 0.9);
        } while (self::cost($clipped) > $tokens && $keep > 0);

        return $clipped;
    }

    /** @param Entry $entry */
    private static function cost(array $entry): int
    {
        return self::ENTRY_TOKENS + TokenEstimate::ofText($entry['text']);
    }
}
