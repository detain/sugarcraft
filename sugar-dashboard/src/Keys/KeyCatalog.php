<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

/**
 * An instance-scoped catalog of key bindings.
 *
 * The catalog behind {@see KeyRegistry}: one object per UI, per
 * sub-session, or per test, so two hosts embedded in one PHP process
 * stop sharing one table (finding sugar-dashboard-075). A fresh
 * catalog starts empty — isolation is by construction, and no
 * reset() dance is owed to embedders.
 *
 * Catalog policies (finding sugar-dashboard-223), decided and pinned:
 * re-registering an id REPLACES its binding — the last registration
 * wins — and the id stays exactly once in its category row and once in
 * each keystroke bucket, so the catalogs cannot accumulate shadow
 * rows. Two different ids sharing one keystroke is legal
 * (context-dependent dispatch, the same posture sugar-core's
 * KeyBindings takes); match() answers the FIRST of them, mirroring
 * KeyMap's first-wins routing.
 *
 * Mirrors the teautils KeyRegistry pattern.
 */
final class KeyCatalog
{
    /** @var array<string, KeyMeta> */
    private array $bindings = [];

    /** @var array<string, list<string>> */
    private array $byCategory = [];

    /**
     * Per-keystroke bucket: normalized Key::toString() spelling => ids
     * registered for it, in registration order. This is the index match()
     * consults instead of scanning every binding per keystroke.
     *
     * @var array<string, list<string>>
     */
    private array $byKeystroke = [];

    /**
     * Register a key binding.
     *
     * @param KeyIdentifier $id Unique identifier for this binding
     * @param Key $key Key combination
     * @param string $description Human-readable description
     * @param string $category Category (e.g., 'navigation', 'editing')
     */
    public function register(KeyIdentifier $id, Key $key, string $description, string $category = 'general'): void
    {
        $previous = $this->bindings[$id->value] ?? null;
        if ($previous !== null) {
            // Last-wins replace (documented policy): the stale index legs
            // go first so the id appears once in its category row and once
            // per keystroke bucket, never twice.
            $this->unindex($previous);
        }

        $meta = new KeyMeta($id, $key, $description, $category);
        $this->bindings[$id->value] = $meta;

        $this->byCategory[$category][] = $id->value;
        $this->byKeystroke[$key->toString()][] = $id->value;
    }

    /**
     * Drop one binding's id from the category and keystroke indexes,
     * pruning rows that go empty so categories() never lists a ghost.
     */
    private function unindex(KeyMeta $meta): void
    {
        $row = $meta->category;
        $this->byCategory[$row] = array_values(array_filter(
            $this->byCategory[$row] ?? [],
            fn(string $id) => $id !== $meta->id->value,
        ));
        if ($this->byCategory[$row] === []) {
            unset($this->byCategory[$row]);
        }

        $stroke = $meta->key->toString();
        $this->byKeystroke[$stroke] = array_values(array_filter(
            $this->byKeystroke[$stroke] ?? [],
            fn(string $id) => $id !== $meta->id->value,
        ));
        if ($this->byKeystroke[$stroke] === []) {
            unset($this->byKeystroke[$stroke]);
        }
    }

    /**
     * Get a binding by ID.
     */
    public function get(KeyIdentifier|string $id): ?KeyMeta
    {
        $idValue = $id instanceof KeyIdentifier ? $id->value : $id;
        return $this->bindings[$idValue] ?? null;
    }

    /**
     * Get all bindings for a category.
     *
     * @return list<KeyMeta>
     */
    public function byCategory(string $category): array
    {
        $ids = $this->byCategory[$category] ?? [];
        return array_map(fn($id) => $this->bindings[$id], $ids);
    }

    /**
     * Get all registered categories.
     *
     * @return list<string>
     */
    public function categories(): array
    {
        return array_keys($this->byCategory);
    }

    /**
     * Check if a key matches any registered binding.
     *
     * O(1) base-key bucket lookup (finding sugar-dashboard-223): the old
     * scan walked every binding per keystroke and compared raw base
     * spellings, so a roster registered as Key('Tab') silently missed a
     * decoded KeyMsg carrying 'tab'. Key::toString() is the normalized
     * display grammar both sides canonize through — the same string the
     * hints print — and the first id in the bucket answers, mirroring
     * KeyMap's documented first-wins routing.
     */
    public function match(Key $key): ?KeyMeta
    {
        $ids = $this->byKeystroke[$key->toString()] ?? [];

        return $ids === [] ? null : $this->bindings[$ids[0]];
    }

    /**
     * Clear this catalog back to empty.
     *
     * Embedders should not need this — isolation is by construction,
     * one catalog per UI — it exists so the deprecated process-wide
     * facade's reset() has a door to delegate to, and for tests that
     * reuse one instance.
     */
    public function reset(): void
    {
        $this->bindings = [];
        $this->byCategory = [];
        $this->byKeystroke = [];
    }
}
