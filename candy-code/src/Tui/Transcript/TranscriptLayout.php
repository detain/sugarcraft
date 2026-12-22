<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Core\SgrState;
use SugarCraft\Core\Util\Parser;

/**
 * The last windowed frame's transcript, block by block, so the next frame
 * can take every block above the first one whose inputs changed without
 * visiting it.
 *
 * {@see TranscriptBlockCache} made a settled block cheap to serve, but a
 * frame still asked the cache for every block (its record's inputs re-asked,
 * its frame writes replayed) and fitted, counted and registered every one:
 * about seven times the work of a 200-row frame at 4,000 rows. This keeps
 * what that walk produced last time: per block, the message it was painted
 * for, its bytes, its fitted rows and their count, the style state it left
 * open, and where the frame's head and click-zone registries stood before
 * it; per frame, every input a block can read. The renderer compares the
 * frame-wide inputs, works out the first block an append or a replaced row
 * can reach (the activity run that grew, the Ctrl+O group that moved), and
 * re-asks only the blocks whose own inputs changed, through the indexes
 * below. Everything above the first changed block is taken from here; the
 * registries are cut back to where they stood before it.
 *
 * Mutable by design and owned by one {@see TranscriptBlockCache}, so it goes
 * when the cache does. Only {@see \SugarCraft\Code\Renderer} reads or fills
 * it; the fields are public as that renderer's storage, like
 * {@see \SugarCraft\Code\RenderFrame}'s registries.
 *
 * Block kinds: `k` a block kept in the cache, `i` a tool row with a picture
 * (painted again each frame, in order, for the frame's image layer), `l` a
 * live block (a running call or group, a row read from the clock), `s` a
 * compressed-section marker and `p` the compaction rule, both a pure
 * function of the frame-wide inputs.
 */
final class TranscriptLayout
{
    /** Whether the fields below describe a frame at all. */
    public bool $valid = false;

    /** @var array<int, \SugarCraft\Code\Message> the whole history last painted */
    public array $history = [];

    /** @var array<int, int> each visible history key => its position among the visible rows */
    public array $positions = [];

    /** @var array<int, ActivityRun> each grouped member's run, last frame */
    public array $runOf = [];

    public ?string $ctrlOGroup = null;

    public ?int $lastBoundary = null;

    /** @var array<int, list<object>> the compressed sections, by the history key they open at */
    public array $sections = [];

    public bool $forChat = false;

    public string $context = '';

    public ?object $ledger = null;

    public ?object $agents = null;

    /** @var array<string, bool> */
    public array $expanded = [];

    /** @var list<string> */
    public array $focused = [];

    public ?string $ctrlOKey = null;

    /** @var list<int> the visible history key each settled block was painted for */
    public array $keys = [];

    /** @var list<string> each block's kind, see the class docblock */
    public array $kinds = [];

    /** @var list<string> each block's bytes */
    public array $texts = [];

    /**
     * The fitted body's pieces up to the last settled block, block and gap
     * row alternating as {@see \SugarCraft\Code\Renderer::fitPieces()} lays
     * them out, and each piece's row count.
     *
     * @var list<string>
     */
    public array $pieces = [];

    /** @var list<int> */
    public array $pieceLines = [];

    /** @var list<SgrState> the style state each block leaves open */
    public array $exits = [];

    /** @var array<int, Parser> a block that ends inside an unfinished escape => the parser holding it */
    public array $exitParsers = [];

    /** @var array<int, true> blocks with an over-wide row, whose fit reads the frame's set of heads */
    public array $headSensitive = [];

    /** @var list<array{0: int, 1: int}> tool-call and agent-line zones recorded before each block, plus one entry past the last */
    public array $zoneMarks = [];

    /** @var list<int> tool-row heads recorded before each block, plus one entry past the last */
    public array $headMarks = [];

    /** @var list<string> the frame's tool-row heads */
    public array $heads = [];

    /** @var list<string> each head's expansion key */
    public array $headKeys = [];

    /** @var array<array-key, array{id: string, label: string}> */
    public array $toolZones = [];

    /** @var list<array{id: string, label: string}> */
    public array $agentZones = [];

    /** @var array<string, array<int, true>> expansion id => blocks whose render asked whether it is expanded */
    public array $expandIndex = [];

    /** @var array<string, array<int, true>> row key => blocks that asked whether it has the row cursor */
    public array $focusIndex = [];

    /** @var array<string, array<int, true>> thought key => blocks that asked whether it is the Ctrl+O target */
    public array $ctrlOIndex = [];

    /** @var array<int, list<array{0: \SugarCraft\Code\ToolResult, 1: ?string}>> block => the ledger badges it read */
    public array $badgeIndex = [];

    /** @var array<string, array<int, true>> Task call id => blocks that read the runs under it */
    public array $runIndex = [];

    /** @var array<string, list<object>> Task call id => the runs under it as last read */
    public array $runsRead = [];

    /** @var array<string, array<int, true>> activity run key => its summary blocks (a key can repeat) */
    public array $groupIndex = [];

    /** @var array<int, true> blocks of kind `i` */
    public array $pictures = [];

    /** The first block of kind `l`, or the block count when there is none. */
    public int $firstLive = 0;

    /** How many rows the fitted body had, live blocks included. */
    public int $bodyRows = 0;

    public ZoneLabelSearch $toolSearch;

    public ZoneLabelSearch $agentSearch;

    public function __construct()
    {
        $this->toolSearch = new ZoneLabelSearch();
        $this->agentSearch = new ZoneLabelSearch();
    }

    /** Drop the frame: the next one walks every block. */
    public function invalidate(): void
    {
        $this->valid = false;
        $this->toolSearch->reset();
        $this->agentSearch->reset();
    }

    /** How many settled blocks the frame had. */
    public function count(): int
    {
        return \count($this->keys);
    }
}
