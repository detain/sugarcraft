<?php

declare(strict_types=1);

namespace SugarCraft\Table;

/**
 * The Table's answer to one input message.
 *
 * Mirrors the {menu} shape of sugar-widgets' MenuStep: the model slot carries
 * the (possibly new) table, cmd the optional effect, and the two flags let a
 * host distinguish "the table handled that" from "that passed right through".
 * consumed means the Table recognized the message and dispatched it — even
 * when clamping left the state identical. changed reports whether a NEW Table
 * value came out; the engine's withers clone on dispatch, so a consumed
 * intent at a boundary can change state none and still mint a value — compare
 * observable state (not identity) to decide whether a re-render is owed. cmd
 * carries the one effect the table announces: a consumed transition that
 * moves the selection emits RowSelectedMsg through it; every other dispatch
 * — scrolls, sorts that leave the cursor alone, refused zone traffic —
 * answers with cmd() null.
 *
 * Original SugarCraft work.
 */
final class TableStep
{
    private function __construct(
        private readonly Table $table,
        private readonly ?\Closure $cmd,
        private readonly bool $consumed,
        private readonly bool $changed,
    ) {
    }

    public static function new(Table $table, ?\Closure $cmd, bool $consumed, bool $changed): self
    {
        return new self($table, $cmd, $consumed, $changed);
    }

    /**
     * @return self the "this message passed through" answer
     */
    public static function untouched(Table $table): self
    {
        return new self($table, null, false, false);
    }

    /**
     * The dispatch answer: consumed, and changed only when the transition
     * minted a new table value. A selection-moving dispatch passes the
     * RowSelectedMsg Cmd here; everything else leaves it null.
     */
    public static function dispatched(Table $before, Table $after, ?\Closure $cmd = null): self
    {
        return new self($after, $cmd, true, $after !== $before);
    }

    public function table(): Table
    {
        return $this->table;
    }

    public function cmd(): ?\Closure
    {
        return $this->cmd;
    }

    public function consumed(): bool
    {
        return $this->consumed;
    }

    public function changed(): bool
    {
        return $this->changed;
    }
}
