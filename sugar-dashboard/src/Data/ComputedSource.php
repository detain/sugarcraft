<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Data;

/**
 * A derived reading: fetches its inputs, then folds them with a combine callable.
 *
 * Composition is the point — a ComputedSource may list other ComputedSources as
 * inputs, and the fold only ever sees plain values. The combine callable receives
 * the fetched values as one list, in input order.
 */
final class ComputedSource implements DataSource
{
    /** @var list<DataSource> */
    private readonly array $sources;

    /** @var callable(list<mixed>): mixed */
    private $combine;

    /**
     * @param list<DataSource> $sources
     * @param callable(list<mixed>): mixed $combine
     */
    public function __construct(array $sources, callable $combine)
    {
        $this->sources = array_values($sources);
        $this->combine = $combine;
    }

    /**
     * @param list<DataSource> $sources
     * @param callable(list<mixed>): mixed $combine
     */
    public static function new(array $sources, callable $combine): self
    {
        return new self($sources, $combine);
    }

    public function fetch(): mixed
    {
        $values = [];
        foreach ($this->sources as $source) {
            $values[] = $source->fetch();
        }

        return ($this->combine)($values);
    }

    /** @return list<DataSource> */
    public function sources(): array
    {
        return $this->sources;
    }
}
