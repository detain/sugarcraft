<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Db;

use SugarCraft\Sql\Lang;

/**
 * Typed ingestion record for one statement's answer (P4-5).
 *
 * The drivers' query() contract answers a SELECT with a list of assoc rows
 * and a DML statement with the pseudo-row {@see self::AFFECTED_KEY} marker
 * (DatabaseInterface::query). Before this VO the App treated both shapes as
 * plain rows, so an UPDATE that touched two hundred rows reported "1 row" —
 * the affected count the DML path promises lived nowhere in the model.
 * QueryResult parses the wire shape once at ingestion (parse-don't-validate)
 * and carries the answer either as rows with their columns, or as a count.
 *
 * The shape is genuinely ambiguous for the exotic SELECT that projects a
 * single column literally named "affected" — it reads as DML here, exactly
 * as the driver wire cannot tell them apart. The ambiguity is a property of
 * the contract, not of this class; it is pinned as a declared boundary.
 */
final class QueryResult
{
    /** Pseudo-column every driver uses for the DML answer shape. */
    public const AFFECTED_KEY = 'affected';

    /** @param list<array<string,mixed>> $rows SELECT rows; empty for DML */
    private function __construct(
        public readonly array $rows,
        public readonly bool $isDml,
        public readonly int $affected,
    ) {
    }

    /**
     * Parse the driver answer shape into the typed record.
     *
     * @param list<array<string,mixed>> $rows
     */
    public static function fromAnswer(array $rows): self
    {
        if (count($rows) === 1 && array_keys($rows[0]) === [self::AFFECTED_KEY]) {
            return new self([], true, (int) $rows[0][self::AFFECTED_KEY]);
        }

        return new self($rows, false, 0);
    }

    /**
     * Column names of the SELECT answer, in wire order; empty for DML.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->rows === [] ? [] : array_keys($this->rows[0]);
    }

    /**
     * The count-aware status copy for the result pane (D-M25 wording rules:
     * one row reads "1 row", not "1 rows"; DML reads as affected rows).
     */
    public function summary(): string
    {
        if ($this->isDml) {
            return $this->affected === 1
                ? Lang::t('status.affected_one')
                : Lang::t('status.affected', ['count' => $this->affected]);
        }

        return count($this->rows) === 1
            ? Lang::t('status.row_one')
            : Lang::t('status.rows', ['count' => count($this->rows)]);
    }
}
