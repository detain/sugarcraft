<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\GridTable;

/**
 * Filter state and logic for data grid tables.
 *
 * Tracks active filters per column.
 */
final class Filter
{
    public function __construct(
        private readonly array $filters = [],
    ) {}

    public static function none(): self
    {
        return new self(filters: []);
    }

    /**
     * @param array<string, string> $filters Map of column key to filter value
     */
    public static function fromArray(array $filters): self
    {
        return new self(filters: $filters);
    }

    /**
     * @return array<string, string>
     */
    public function filters(): array
    {
        return $this->filters;
    }

    public function filter(string $column): ?string
    {
        return $this->filters[$column] ?? null;
    }

    public function hasFilter(string $column): bool
    {
        return isset($this->filters[$column]) && $this->filters[$column] !== '';
    }

    /**
     * The single activity truth: a filter entry counts only when its value
     * is non-empty, matching {@see self::hasFilter()} polarity exactly.
     * Storing '' via withFilter() is a neutral entry — kept for transport,
     * never treated as active.
     */
    public function isActive(): bool
    {
        foreach ($this->filters as $value) {
            if ($value !== '') {
                return true;
            }
        }

        return false;
    }

    public function withFilter(string $column, string $value): self
    {
        $filters = $this->filters;
        $filters[$column] = $value;
        return new self(filters: $filters);
    }

    public function withoutFilter(string $column): self
    {
        $filters = $this->filters;
        unset($filters[$column]);
        return new self(filters: $filters);
    }

    public function clear(): self
    {
        return new self(filters: []);
    }
}
