<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

use SugarCraft\Dashboard\Keys\Key;

/**
 * Central registry for key bindings.
 *
 * Provides a single source of truth for key-to-action mappings
 * across the application. Used for status bar display, help modals,
 * and global shortcut handling.
 *
 * Catalog policies (finding sugar-dashboard-223), decided and pinned:
 * re-registering an id REPLACES its binding — the last registration wins
 * — and the id stays exactly once in its category row and once in each
 * keystroke bucket, so the catalogs cannot accumulate shadow rows. Two
 * different ids sharing one keystroke is legal (context-dependent
 * dispatch, the same posture sugar-core's KeyBindings takes); match()
 * answers the FIRST of them, mirroring KeyMap's first-wins routing.
 *
 * Mirrors the teautils KeyRegistry pattern.
 */
final class KeyRegistry
{
    /** @var array<string, KeyMeta> */
    private static array $bindings = [];

    /** @var array<string, list<string>> */
    private static array $byCategory = [];

    /**
     * Per-keystroke bucket: normalized Key::toString() spelling => ids
     * registered for it, in registration order. This is the index match()
     * consults instead of scanning every binding per keystroke.
     *
     * @var array<string, list<string>>
     */
    private static array $byKeystroke = [];

    /**
     * Register a key binding.
     *
     * @param KeyIdentifier $id Unique identifier for this binding
     * @param Key $key Key combination
     * @param string $description Human-readable description
     * @param string $category Category (e.g., 'navigation', 'editing')
     */
    public static function register(KeyIdentifier $id, Key $key, string $description, string $category = 'general'): void
    {
        $previous = self::$bindings[$id->value] ?? null;
        if ($previous !== null) {
            // Last-wins replace (documented policy): the stale index legs
            // go first so the id appears once in its category row and once
            // per keystroke bucket, never twice.
            self::unindex($previous);
        }

        $meta = new KeyMeta($id, $key, $description, $category);
        self::$bindings[$id->value] = $meta;

        self::$byCategory[$category][] = $id->value;
        self::$byKeystroke[$key->toString()][] = $id->value;
    }

    /**
     * Drop one binding's id from the category and keystroke indexes,
     * pruning rows that go empty so categories() never lists a ghost.
     */
    private static function unindex(KeyMeta $meta): void
    {
        $row = $meta->category;
        self::$byCategory[$row] = array_values(array_filter(
            self::$byCategory[$row] ?? [],
            fn(string $id) => $id !== $meta->id->value,
        ));
        if (self::$byCategory[$row] === []) {
            unset(self::$byCategory[$row]);
        }

        $stroke = $meta->key->toString();
        self::$byKeystroke[$stroke] = array_values(array_filter(
            self::$byKeystroke[$stroke] ?? [],
            fn(string $id) => $id !== $meta->id->value,
        ));
        if (self::$byKeystroke[$stroke] === []) {
            unset(self::$byKeystroke[$stroke]);
        }
    }

    /**
     * Get a binding by ID.
     */
    public static function get(KeyIdentifier|string $id): ?KeyMeta
    {
        $idValue = $id instanceof KeyIdentifier ? $id->value : $id;
        return self::$bindings[$idValue] ?? null;
    }

    /**
     * Get all bindings for a category.
     *
     * @return list<KeyMeta>
     */
    public static function byCategory(string $category): array
    {
        $ids = self::$byCategory[$category] ?? [];
        return array_map(fn($id) => self::$bindings[$id], $ids);
    }

    /**
     * Get all registered categories.
     *
     * @return list<string>
     */
    public static function categories(): array
    {
        return array_keys(self::$byCategory);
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
    public static function match(Key $key): ?KeyMeta
    {
        $ids = self::$byKeystroke[$key->toString()] ?? [];

        return $ids === [] ? null : self::$bindings[$ids[0]];
    }

    /**
     * Reset the registry (useful for testing).
     */
    public static function reset(): void
    {
        self::$bindings = [];
        self::$byCategory = [];
        self::$byKeystroke = [];
    }
}
