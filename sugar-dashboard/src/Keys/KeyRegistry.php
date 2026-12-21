<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

/**
 * Process-wide static facade over a shared {@see KeyCatalog}.
 *
 * The catalog itself is instance-scoped now (finding sugar-dashboard-075):
 * embedders mint one {@see KeyCatalog} per UI, so two hosts in one PHP
 * process no longer share one table and a fresh catalog needs no reset.
 * This facade keeps the old static spelling working as the default
 * surface over {@see self::shared()}; its mutators carry a dated
 * deprecation of the process-wide posture, and the read doors stay as
 * the preserved facade.
 *
 * Mirrors the teautils KeyRegistry pattern.
 */
final class KeyRegistry
{
    private static ?KeyCatalog $shared = null;

    /**
     * The catalog the static facade reads and writes. Hosts that want
     * the one-table posture explicitly — or want to hand the registry
     * to code that speaks instances — pass this object around.
     */
    public static function shared(): KeyCatalog
    {
        return self::$shared ??= new KeyCatalog();
    }

    /**
     * Register a key binding on the shared catalog.
     *
     * @param KeyIdentifier $id Unique identifier for this binding
     * @param Key $key Key combination
     * @param string $description Human-readable description
     * @param string $category Category (e.g., 'navigation', 'editing')
     *
     * @deprecated 2026-12-21 (sugar-dashboard-STEP-95, finding
     *             sugar-dashboard-075) — process-wide mutability is the
     *             defect: every UI, sub-session and test in the PHP
     *             process shares this table, and isolation required
     *             remembering reset(). Register on an instance-scoped
     *             catalog instead: `new KeyCatalog()` for a per-UI
     *             roster, or {@see self::shared()} to keep the
     *             one-table posture honestly. Same-behaviour
     *             delegation, pinned by KeyRegistryTest and removable
     *             one release after this lands. Docblock-only notice,
     *             no runtime E_USER_DEPRECATED (the house in-lib
     *             window precedent).
     */
    public static function register(KeyIdentifier $id, Key $key, string $description, string $category = 'general'): void
    {
        self::shared()->register($id, $key, $description, $category);
    }

    /**
     * Get a binding by ID from the shared catalog.
     */
    public static function get(KeyIdentifier|string $id): ?KeyMeta
    {
        return self::shared()->get($id);
    }

    /**
     * Get all bindings for a category of the shared catalog.
     *
     * @return list<KeyMeta>
     */
    public static function byCategory(string $category): array
    {
        return self::shared()->byCategory($category);
    }

    /**
     * Get all registered categories of the shared catalog.
     *
     * @return list<string>
     */
    public static function categories(): array
    {
        return self::shared()->categories();
    }

    /**
     * Check if a key matches any binding in the shared catalog.
     *
     * The first id in the normalized keystroke bucket answers,
     * mirroring KeyMap's first-wins routing — see
     * {@see KeyCatalog::match()}.
     */
    public static function match(Key $key): ?KeyMeta
    {
        return self::shared()->match($key);
    }

    /**
     * Reset the shared catalog (useful for testing).
     *
     * @deprecated 2026-12-21 (sugar-dashboard-STEP-95, finding
     *             sugar-dashboard-075) — the process-wide reset() this
     *             needs is exactly the defect; embedders get an empty
     *             catalog by constructing a `new KeyCatalog()`, not by
     *             clearing a shared one. This door clears
     *             {@see self::shared()} for legacy hosts and tests that
     *             reuse the facade, and is removable one release after
     *             this lands.
     */
    public static function reset(): void
    {
        self::shared()->reset();
    }
}
