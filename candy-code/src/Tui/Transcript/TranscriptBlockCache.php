<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

/**
 * Rendered transcript blocks, kept per message so a frame can take a block's
 * bytes without rendering it again.
 *
 * The fitted-block memo ({@see FittedBlockMemo}) is keyed by a block's bytes,
 * so a frame still had to render every block to find them: about 90 ms of a
 * warm frame at 4,000 rows, nearly all of it for rows off screen. This cache
 * is keyed by STRUCTURE instead: the message the block belongs to, a slot
 * naming which of its blocks it is, and a context string the renderer builds
 * from every frame-wide input that changes a block's bytes (theme, width,
 * locale, settings, the row's own flags). A message is immutable, so its
 * identity stands for its content; the map holds it weakly, so an entry
 * goes when the message leaves the history.
 *
 * Inputs that differ from block to block and cannot be folded into the
 * context cheaply (whether a row is expanded or focused, the Ctrl+O target,
 * a ledger badge, the delegated runs under a Task row) are recorded as
 * the render reads them, with the answer it got. The renderer re-asks each
 * one before it serves an entry; any changed answer means the block is
 * rendered again. A block whose bytes depend on something that changes from
 * frame to frame (a running tool, a live agent line, a picture whose marker
 * id depends on the pictures above it) is never stored at all.
 *
 * An entry also keeps the layout writes the block made to the frame (tool
 * row heads and click zones, see {@see \SugarCraft\Code\RenderFrame::replay()}),
 * so a served block leaves the frame's registries as a render would.
 *
 * The last frame's layout is kept per frame context, for the last
 * {@see LAYOUTS_KEPT} contexts ({@see useContext()}). A layout holds only
 * while the frame-wide inputs stand, and the band's width moves all day: the
 * live-agent column opens and closes, a pane docks, a divider is dragged and
 * dragged back. With one layout every such move refitted the whole session,
 * about 0.3 s back to a width already seen on a long one. A context seen
 * lately now finds its own layout and catches up from where it left off.
 */
final class TranscriptBlockCache
{
    /** How many frame contexts keep their last layout, the current one included. */
    public const LAYOUTS_KEPT = 3;

    /** @var \WeakMap<object, array<string, TranscriptBlockRecord>> */
    private \WeakMap $records;

    private TranscriptLayout $layout;

    /** @var array<string, TranscriptLayout> frame context => its last layout, least recently used first */
    private array $layouts = [];

    public function __construct()
    {
        $this->records = new \WeakMap();
        $this->layout = new TranscriptLayout();
    }

    /**
     * The last frame painted from this cache under the context last given to
     * {@see useContext()}, block by block: the windowed transcript takes the
     * blocks above the first changed one from it. Kept here so that a fresh
     * cache starts from a fresh walk.
     */
    public function layout(): TranscriptLayout
    {
        return $this->layout;
    }

    /**
     * Make $context's layout the one {@see layout()} answers with: the one
     * last painted under it while it is among the {@see LAYOUTS_KEPT} most
     * recent, else a fresh one, dropping the least recently used.
     */
    public function useContext(string $context): void
    {
        $layout = $this->layouts[$context] ?? null;
        unset($this->layouts[$context]);
        $this->layouts[$context] = $this->layout = $layout ?? new TranscriptLayout();
        while (\count($this->layouts) > self::LAYOUTS_KEPT) {
            unset($this->layouts[array_key_first($this->layouts)]);
        }
    }

    /** The record for $owner's block in $slot, or null when none was kept. */
    public function get(object $owner, string $slot): ?TranscriptBlockRecord
    {
        return $this->records[$owner][$slot] ?? null;
    }

    public function put(object $owner, string $slot, TranscriptBlockRecord $record): void
    {
        $slots = $this->records[$owner] ?? [];
        $slots[$slot] = $record;
        $this->records[$owner] = $slots;
    }

    public function forget(object $owner, string $slot): void
    {
        if (!isset($this->records[$owner][$slot])) {
            return;
        }
        $slots = $this->records[$owner];
        unset($slots[$slot]);
        $this->records[$owner] = $slots;
    }

    /** How many records are kept, over every message still alive. */
    public function count(): int
    {
        $count = 0;
        foreach ($this->records as $slots) {
            $count += \count($slots);
        }

        return $count;
    }
}
