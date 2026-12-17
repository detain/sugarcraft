<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

/**
 * Fitted transcript blocks, keyed by the block's bytes and the pane width,
 * least recently used first.
 *
 * Every frame used to send the WHOLE transcript through the pane fitter:
 * `Width::of()` (ICU grapheme segmentation) on every line, a wrap of every
 * over-wide line, and an SGR re-balance of every row. MEASURED on a real
 * 31,216-row session that was about 2 s of a 3 s warm frame, more than 99%
 * of it for rows off screen. A settled block fits the same way frame after
 * frame, so each one is fitted once per distinct (bytes, width) and read back
 * after that.
 *
 * WHY THE KEY IS THE BLOCK'S BYTES. The fitted rows are a pure function of
 * the block text and the width, apart from the two inputs handled below.
 * Everything else a block's look depends on (theme, expanded rows, focus,
 * locale, the compaction boundary, the ledger's badges) is already in its
 * bytes, so hashing them cannot miss an input that a hand-built key would.
 *
 * The two inputs that are NOT in the bytes:
 *
 *  - The style state a block starts in. The fitter carries one SGR state
 *    across the whole body, so a block's rows inherit what the block above
 *    left open. Entries are only made, and only served, for a block that
 *    starts in the default state with no escape cut off mid-row; the caller
 *    fits any other block the slow way. {@see FittedBlock::$exit} carries the
 *    state the block leaves behind.
 *  - Which over-wide rows are tool-call rows. The fitter cuts such a row
 *    instead of wrapping it, and it decides by whether the row contains the
 *    styled head of ANY tool row in the frame, from any block. So an entry
 *    keeps its over-wide rows and, for each, the ids of the heads it
 *    contains, and is checked again whenever the frame's set of heads
 *    changes. Every distinct head gets an id in a registry; an entry records
 *    that it was checked against every id below {@see $heads}' size at the
 *    time, so a later check only scans the heads registered since. A block
 *    with no over-wide row skips all of this.
 *
 * Bounded by entry count and by bytes. The registry of heads is reset when it
 * grows well past the frame's own head count; entries checked against the old
 * registry are then checked again in full the next time they are read.
 */
final class FittedBlockMemo
{
    /**
     * Entries kept. Larger than the visible blocks of a long session, because
     * the whole transcript is still fitted oldest block first on each frame,
     * and an LRU smaller than that evicts each entry just before it is read.
     */
    public const MAX_ENTRIES = 8192;

    /** Bytes of fitted text and kept rows the entries may hold together. */
    public const MAX_BYTES = 32 * 1024 * 1024;

    /** Registry size the reset rule never goes below. */
    private const HEAD_REGISTRY_FLOOR = 4096;

    /**
     * @var array<string, array{
     *     fitted: FittedBlock,
     *     rows: list<string>,
     *     ids: list<list<int>>,
     *     bits: list<bool>,
     *     below: int,
     *     epoch: int,
     *     generation: int,
     *     bytes: int,
     * }>
     */
    private array $entries = [];

    private int $bytes = 0;

    /** @var array<string, int> head bytes => registry id */
    private array $headIds = [];

    /** @var list<string> the registry, by id */
    private array $heads = [];

    /** @var array<int, true> the ids of the current frame's heads */
    private array $frameIds = [];

    private string $frameSignature = '';

    /** @var list<string>|null the heads {@see beginFrame()} was last given */
    private ?array $frameHeads = null;

    /** Bumped whenever the frame's set of heads differs from the last frame's. */
    private int $generation = 0;

    /** Bumped when the registry is reset, which renumbers every head. */
    private int $epoch = 0;

    /**
     * Note the styled heads of the tool rows in the frame about to be fitted
     * (the frame's `toolRowHeads()`). Call once per frame, before
     * {@see lookup()}.
     *
     * @param list<string> $heads
     */
    public function beginFrame(array $heads): void
    {
        // A frame with the very heads of the frame before (every warm frame
        // of a settled transcript) registers nothing and changes nothing.
        if ($this->frameHeads === $heads) {
            return;
        }
        $this->frameHeads = $heads;
        $ids = $this->register($heads);
        if (\count($this->heads) > max(self::HEAD_REGISTRY_FLOOR, 4 * \count($ids))) {
            $this->headIds = [];
            $this->heads = [];
            $this->epoch++;
            $ids = $this->register($heads);
        }
        ksort($ids);
        $signature = $this->epoch . ':' . implode(',', array_keys($ids));
        if ($signature !== $this->frameSignature) {
            $this->frameSignature = $signature;
            $this->generation++;
        }
        $this->frameIds = $ids;
    }

    /**
     * The fitted form of $block at $width, or null when it has to be fitted
     * (never seen, evicted, or a tool-row decision that no longer holds).
     * Only valid for a block that starts in the default style state.
     */
    public function lookup(string $block, int $width): ?FittedBlock
    {
        $key = self::key($block, $width);
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        unset($this->entries[$key]);
        if ($entry['generation'] !== $this->generation && $entry['rows'] !== []) {
            $ids = $entry['epoch'] === $this->epoch ? $entry['ids'] : array_fill(0, \count($entry['rows']), []);
            $from = $entry['epoch'] === $this->epoch ? $entry['below'] : 0;
            $registered = \count($this->heads);
            for ($id = $from; $id < $registered; $id++) {
                foreach ($entry['rows'] as $r => $row) {
                    if (str_contains($row, $this->heads[$id])) {
                        $ids[$r][] = $id;
                    }
                }
            }
            foreach ($entry['bits'] as $r => $bit) {
                if ($this->live($ids[$r]) !== $bit) {
                    $this->bytes -= $entry['bytes'];

                    return null;
                }
            }
            $entry['ids'] = $ids;
            $entry['below'] = $registered;
            $entry['epoch'] = $this->epoch;
        }
        $entry['generation'] = $this->generation;
        // Re-inserted at the most recently used end.
        $this->entries[$key] = $entry;

        return $entry['fitted'];
    }

    /**
     * The registry ids of every head $row contains. The fitter calls this for
     * each over-wide row of a block it is about to {@see store()}, and hands
     * the answer to {@see live()} to decide cut or wrap.
     *
     * @return list<int>
     */
    public function headMatches(string $row): array
    {
        $ids = [];
        foreach ($this->heads as $id => $head) {
            if (str_contains($row, $head)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether any of $ids is a head in the current frame: the fitter's
     * "this is a tool-call row" answer for a row with those matches.
     *
     * @param list<int> $ids
     */
    public function live(array $ids): bool
    {
        foreach ($ids as $id) {
            if (isset($this->frameIds[$id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep $fitted as the fitted form of $block at $width.
     *
     * @param list<array{0: string, 1: list<int>}> $overWide each over-wide row
     *        of the block with its {@see headMatches()}, in order
     */
    public function store(string $block, int $width, FittedBlock $fitted, array $overWide): void
    {
        $key = self::key($block, $width);
        if (isset($this->entries[$key])) {
            $this->bytes -= $this->entries[$key]['bytes'];
            unset($this->entries[$key]);
        }

        $rows = [];
        $ids = [];
        $bits = [];
        $bytes = \strlen($key) + \strlen($fitted->text);
        foreach ($overWide as [$row, $matches]) {
            $rows[] = $row;
            $ids[] = $matches;
            $bits[] = $this->live($matches);
            $bytes += \strlen($row);
        }
        // One block too large to share the budget is fitted every frame, as
        // it was before this memo, rather than flushing every other entry.
        if ($bytes > self::MAX_BYTES >> 1) {
            return;
        }

        $this->entries[$key] = [
            'fitted' => $fitted,
            'rows' => $rows,
            'ids' => $ids,
            'bits' => $bits,
            'below' => \count($this->heads),
            'epoch' => $this->epoch,
            'generation' => $this->generation,
            'bytes' => $bytes,
        ];
        $this->bytes += $bytes;
        while (\count($this->entries) > self::MAX_ENTRIES || $this->bytes > self::MAX_BYTES) {
            $oldest = array_key_first($this->entries);
            $this->bytes -= $this->entries[$oldest]['bytes'];
            unset($this->entries[$oldest]);
        }
    }

    /** How many blocks are kept. */
    public function count(): int
    {
        return \count($this->entries);
    }

    /** Bytes the kept entries hold, as counted against {@see MAX_BYTES}. */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * Give every head in $heads a registry id, and return the set of them.
     *
     * @param  list<string>     $heads
     * @return array<int, true>
     */
    private function register(array $heads): array
    {
        $ids = [];
        foreach ($heads as $head) {
            $id = $this->headIds[$head] ?? null;
            if ($id === null) {
                $id = \count($this->heads);
                $this->heads[] = $head;
                $this->headIds[$head] = $id;
            }
            $ids[$id] = true;
        }

        return $ids;
    }

    /**
     * Length plus a 128-bit hash, so a key costs O(1) memory however long the
     * block is, as the renderer's other content-addressed memos do it.
     */
    private static function key(string $block, int $width): string
    {
        return $width . ':' . \strlen($block) . ':' . hash('xxh128', $block);
    }
}
