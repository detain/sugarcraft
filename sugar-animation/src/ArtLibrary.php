<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

use InvalidArgumentException;
use RuntimeException;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Catalog over a directory of candy-top logo `.ansi` files, named
 * `logo-<slug>[-skinny][-anim]-<16|256|tc>-<WxH>.ansi`.
 *
 * Entries are grouped by slug WITHOUT the `-skinny`/`-anim` suffixes so all
 * variants of one design resolve through one name; the manifest
 * (`logos.jsonl`) is keyed by FILENAME when merging because its `slug`
 * field carries an '-anim' suffix on animated rows and would otherwise
 * split a design in two.
 *
 * Two pieces of state move after construction, both deliberate and
 * documented: {@see withManifest()} enriches the description/tags sidecar (a
 * catalog enrichment, not artwork state) and does it on a COPY, and
 * {@see pick()} memoises parsed art per path for the process lifetime — art
 * files are immutable documents, so a cached parse can never go stale under
 * this library. The one in-place survivor is the `@deprecated`
 * {@see mergeManifest()} alias, kept byte-identical for its existing callers
 * until 1.0.0.
 *
 * Mirrors nothing upstream — original SugarCraft work (2026-12-21).
 */
final class ArtLibrary
{
    /**
     * Depth fallback order when the requested rung is absent: ADJACENT-FIRST
     * on the 16 → 256 → tc color-depth line. Consumers paint each cell's SGR
     * string verbatim (candy-top's Surface::put writes the stored prefix
     * unchanged), so a request that cannot be met exactly should drift one
     * rung away, not jump two — a 16-color terminal handed raw tc art prints
     * wrong, while the curated 256 downgrade still lands. From the middle rung
     * either neighbour is one step away; the richer 256→tc leg goes first
     * because up-grading never breaks a terminal that already speaks 256.
     */
    private const DEPTH_CASCADE = [
        'tc' => ['256', '16'],
        '256' => ['tc', '16'],
        '16' => ['256', 'tc'],
    ];

    /**
     * The door every public depth-tagged entry point passes through before
     * any index walk (sugar-animation-001's stringly family): an unknown tag
     * is a caller bug, refused eagerly with the house message rather than
     * discovered deep inside {@see self::cascadePath()} — where it used to
     * surface only after the whole cascade had been assembled.
     */
    private static function requireDepthTag(string $depthTag): void
    {
        if (!isset(self::DEPTH_CASCADE[$depthTag])) {
            throw new InvalidArgumentException(Lang::t('artlibrary.unknown_depth', ['tag' => $depthTag]));
        }
    }

    /**
     * SA-X2 (audit 032): hard size gate for the manifest read.
     * A logos.jsonl row is a few hundred bytes; 4 MiB covers hundreds of
     * thousands of slugs, orders of magnitude beyond any real corpus. The
     * optional-metadata contract means an oversize manifest is SKIPPED,
     * never thrown on — the gate mirrors Decoder::MAX_INPUT_BYTES discipline
     * with the smaller bound its own input class deserves.
     */
    private const MAX_MANIFEST_BYTES = 4 * 1024 * 1024;

    private const FILE_PATTERN =
        '/^logo-(?<slug>.+?)(?<skinny>-skinny)?(?<anim>-anim)?-(?<depth>16|256|tc)-(?<w>\d+)x(?<h>\d+)\.ansi$/';

    /**
     * @phpstan-type Meta array{description:string,tags:list<string>}
     */

    /** @var list<LibraryEntry> sorted by path for a deterministic surface */
    private array $entries = [];

    /** @var array<string, LibraryEntry> "slug|skinny|depth|anim|static" => variant */
    private array $index = [];

    /** @var array<string, Meta> per-slug manifest enrichment, first matching row wins */
    private array $meta = [];

    /** @var array<string, AnsiArt> process-lifetime parse memo, keyed by path */
    private array $parsed = [];

    private function __construct()
    {
    }

    /**
     * Index every matching art file in `$dir`. Unparsable names are skipped
     * silently — a logo directory accumulates scratch files, and the catalog
     * should degrade to the valid subset rather than fail the whole app.
     *
     * @throws RuntimeException when the directory cannot be listed
     */
    public static function fromDir(string $dir, bool $includeSkinny = false): self
    {
        if (!is_dir($dir)) {
            throw new RuntimeException(Lang::t('artlibrary.not_a_directory', ['dir' => $dir]));
        }
        $names = scandir($dir);
        if ($names === false) {
            throw new RuntimeException(Lang::t('artlibrary.cannot_list', ['dir' => $dir]));
        }

        $library = new self();
        sort($names);
        foreach ($names as $name) {
            if (preg_match(self::FILE_PATTERN, $name, $m) !== 1) {
                continue;
            }
            if ($m['skinny'] !== '' && !$includeSkinny) {
                continue;
            }
            $animated = $m['anim'] !== '';
            $skinny = $m['skinny'] !== '';
            $entry = LibraryEntry::new(
                $m['slug'],
                rtrim($dir, '/') . '/' . $name,
                $m['depth'],
                $animated,
                $skinny,
                (int) $m['w'],
                (int) $m['h'],
            );
            $library->entries[] = $entry;
            // The skinny axis is part of the key: a skinny and a wide render of
            // the same (slug, depth, kind) are different artworks and must
            // never overwrite each other in the index.
            $library->index[$library->key($m['slug'], $skinny, $m['depth'], $animated)] = $entry;
        }

        return $library;
    }

    /**
     * Map a detected terminal color profile onto this corpus's depth tags.
     *
     * The parameter type binds sugar-core's `@deprecated` CP-22 projection
     * enum by design; CALIBER_LEARNINGS.md `[rider:cp22-projection-bind]`
     * records the bind, the public-API break class, and the retirement-day
     * migration path — read it before changing this signature.
     */
    public static function profileTag(ColorProfile $profile): string
    {
        return match ($profile) {
            ColorProfile::TrueColor => 'tc',
            ColorProfile::Ansi256 => '256',
            default => '16', // Ansi, Ascii and NoTty all fall back to the 16-color renders
        };
    }

    /**
     * Attach per-slug description/tags from a `logos.jsonl` manifest to a
     * COPY of this catalog.
     *
     * The clone-mint is the house immutable-fluent shape (sugar-animation-048):
     * `mergeManifest()` below mutated `$this` and handed it back, which made
     * `$b = $a->mergeManifest($m)` and `$a->mergeManifest($m)` observably
     * different programs — the one place in the lib where the chaining idiom
     * lied about aliasing. Here the copy's `$meta` is the only array that
     * diverges: `$entries`, `$index` and the `$parsed` memo are value-copied
     * (PHP arrays are copy-on-write) and the memo's `AnsiArt` objects are
     * shared, which is safe precisely because a parsed artwork is immutable
     * and the memo is keyed by an immutable path.
     *
     * Tolerant by design, exactly as the alias was: a missing/unreadable file
     * or malformed rows is a no-op, because the manifest is optional human
     * metadata shipped alongside the corpus, never a load-bearing dependency.
     * The tolerance is paid with a bound — the read is capped at
     * MAX_MANIFEST_BYTES, and a manifest beyond the gate is skipped exactly
     * like an absent one (no throw, no partial enrichment, no unbounded
     * slurp of a file we were going to distrust anyway).
     */
    public function withManifest(string $jsonlPath): self
    {
        $minted = clone $this;
        $minted->applyManifest($jsonlPath);

        return $minted;
    }

    /**
     * Attach per-slug description/tags from a `logos.jsonl` manifest to THIS
     * catalog, in place.
     *
     * @deprecated sugar-animation-048 (2026-12-21): the in-place shape is the
     *             lib's last observable aliasing — `$b = $a->mergeManifest($m)`
     *             and `$a->mergeManifest($m)` are the same program with
     *             different effects, which is exactly what the immutable-fluent
     *             law forbids. Use {@see self::withManifest()}, the clone-mint
     *             twin. Kept rather than deleted: the silent-no-op semantics
     *             (absent file, unreadable file, oversize file, malformed rows
     *             all leave the catalog untouched) are byte-identical here, and
     *             the in-tree consumer pins the in-place return. Removal is a
     *             1.0.0 event, and `ArtLibraryTest` pins the alias equivalence
     *             so the two doors cannot drift while both are live.
     *
     * @return $this for chaining
     */
    public function mergeManifest(string $jsonlPath): self
    {
        $this->applyManifest($jsonlPath);

        return $this;
    }

    /**
     * The manifest walk both doors share. Mutates the receiver's `$meta`
     * only — never `$entries`, `$index` or `$parsed` — which is what makes
     * {@see self::withManifest()}'s shallow clone a sound mint.
     */
    private function applyManifest(string $jsonlPath): void
    {
        if (!is_file($jsonlPath) || !is_readable($jsonlPath)) {
            return;
        }
        // SA-X2: bounded read instead of file()'s unbounded slurp — at most
        // MAX_MANIFEST_BYTES + 1 bytes ever enter memory here, so both the
        // stat-visible and the grow-after-stat oversize outcomes skip
        // honestly (the +1 byte is the race witness; same door discipline
        // as Decoder's capped stream_get_contents).
        $handle = fopen($jsonlPath, 'rb');
        if ($handle === false) {
            return;
        }
        $raw = fread($handle, self::MAX_MANIFEST_BYTES + 1);
        fclose($handle);
        if ($raw === false || strlen($raw) > self::MAX_MANIFEST_BYTES) {
            return;
        }
        $lines = explode("\n", $raw);

        // Filename => entry slug, so the manifest's '-anim'-suffixed slug
        // field is never trusted for grouping.
        $byName = [];
        foreach ($this->entries as $entry) {
            $byName[basename($entry->path)] = $entry->slug;
        }

        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['filename']) || !is_string($row['filename'])) {
                continue;
            }
            $slug = $byName[$row['filename']] ?? null;
            if ($slug === null || isset($this->meta[$slug])) {
                continue; // unknown file (e.g. skinny variant excluded) or already enriched
            }
            $tags = [];
            if (isset($row['tags']) && is_array($row['tags'])) {
                foreach ($row['tags'] as $tag) {
                    if (is_string($tag)) {
                        $tags[] = $tag;
                    }
                }
            }
            $this->meta[$slug] = [
                'description' => isset($row['description']) && is_string($row['description'])
                    ? $row['description']
                    : '',
                'tags' => $tags,
            ];
        }
    }

    /** @return list<string> unique slugs, sorted */
    public function slugs(): array
    {
        $slugs = [];
        foreach ($this->entries as $entry) {
            $slugs[$entry->slug] = true;
        }
        $list = array_keys($slugs);
        sort($list);

        return $list;
    }

    /**
     * The catalogued variants, sorted by path.
     *
     * `LibraryEntry` objects since sugar-animation-049 — the raw
     * `array{slug,path,depth,...}` this returned was the lib's one
     * array-shape leak: its keys were documented nowhere but the docblock,
     * and `pickFitting()` reads two of them. The lib is pre-1.0, so the
     * shape flipped rather than a second accessor being minted beside it;
     * the only in-tree consumer (candy-top) reads none of these fields.
     *
     * @return list<LibraryEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    public function description(string $slug): string
    {
        return $this->meta[$slug]['description'] ?? '';
    }

    /** @return list<string> */
    public function tags(string $slug): array
    {
        return $this->meta[$slug]['tags'] ?? [];
    }

    /**
     * Resolve a slug at a depth with the cascade:
     * preferred-kind@depth -> other-kind@depth ->
     * preferred-kind@adjacent-first other depth -> other-kind@same,
     * completing every rung of the wide render before the skinny axis is
     * consulted (a slug present in both forms always prefers NON-skinny;
     * the depth cascade never crosses the skinny axis).
     * "preferred kind" is animation when `$preferAnimated`, else static.
     *
     * ## Miss polarity (sugar-animation-058)
     *
     * The depth leg is TOTAL — every rung's cascade names the other two
     * depths — so a slug that is in the index at all ALWAYS resolves, at
     * every tag. That leaves exactly one null reason per door, and the doors
     * are what tell the reasons apart; no reason channel is minted because
     * there is never more than one reason behind a given door's null:
     *
     * | Door           | null means                       | throws (never null)                 |
     * |----------------|----------------------------------|-------------------------------------|
     * | `pick()`       | slug absent from the catalog     | unknown depth tag                   |
     * | `randomSlug()` | catalog holds no cascaded slug   | unknown depth tag; rng out of range |
     * | `pickRandom()` | catalog holds no cascaded slug   | unknown depth tag; rng out of range |
     *
     * `pickFitting()` is the one door with two null reasons — see its
     * docblock for the tell that separates them.
     *
     * @return AnsiArt|null null when the slug is unknown entirely
     */
    public function pick(string $slug, string $depthTag, bool $preferAnimated = true): ?AnsiArt
    {
        self::requireDepthTag($depthTag);
        $path = $this->cascadePath($slug, $depthTag, $preferAnimated);
        if ($path === null) {
            return null;
        }

        return $this->parsed[$path] ??= AnsiArt::fromFile($path);
    }

    /**
     * Size-aware variant of {@see self::pick()}: the first rung the cascade
     * reaches that paints inside a `$maxW` x `$maxH` box.
     *
     * The gate is the file name's own `WxH` leg — carried on
     * {@see LibraryEntry}, already in the index — so the fit test costs no
     * parse, and a rung that is too big is skipped rather than returned and
     * clipped by the caller. The cascade order is unchanged: the fit door is
     * consulted per rung, so a slug whose exact-depth art is too wide falls
     * to the next rung the same way `pick()` would, only now it lands on
     * something the host can actually paint (sugar-animation-049).
     *
     * Two null reasons, and `pick()` is the tell that separates them:
     * null here with `pick($slug, $depthTag)` non-null means the design
     * exists but nothing of it fits the box; null in both means the slug is
     * unknown. A non-positive budget fits nothing by construction — every
     * indexed variant is at least 1x1 — and is answered with null, not a
     * throw, because "no room for a logo" is a real layout state the caller
     * has to handle anyway.
     */
    public function pickFitting(string $slug, string $depthTag, int $maxW, int $maxH, bool $preferAnimated = true): ?AnsiArt
    {
        self::requireDepthTag($depthTag);
        $path = $this->cascadePath($slug, $depthTag, $preferAnimated, $maxW, $maxH);
        if ($path === null) {
            return null;
        }

        return $this->parsed[$path] ??= AnsiArt::fromFile($path);
    }

    /**
     * Uniform over slugs that have ANY cascaded entry at the depth family.
     *
     * Null means the catalog holds no cascaded slug at all — an empty (or
     * junk-only) directory. The depth tag cannot cause the miss: the cascade
     * is total, so any indexed slug is a candidate at any tag. An unknown
     * tag and an out-of-range rng result throw. See the polarity table on
     * {@see self::pick()}.
     *
     * @param (callable(int):int)|null $rng picks an index in 0..n-1; injectable so callers/tests are deterministic
     */
    public function randomSlug(string $depthTag, bool $preferAnimated = true, ?callable $rng = null): ?string
    {
        self::requireDepthTag($depthTag);
        $candidates = [];
        foreach ($this->slugs() as $slug) {
            if ($this->cascadePath($slug, $depthTag, $preferAnimated) !== null) {
                $candidates[] = $slug;
            }
        }
        if ($candidates === []) {
            return null;
        }

        $rng ??= static fn (int $n): int => random_int(0, $n - 1);
        $index = $rng(count($candidates));
        if (!is_int($index) || $index < 0 || $index >= count($candidates)) {
            throw new InvalidArgumentException(Lang::t('artlibrary.rng_range', ['max' => (string) (count($candidates) - 1)]));
        }

        return $candidates[$index];
    }

    /**
     * One draw plus its cascade resolve. Same null meaning as
     * {@see self::randomSlug()} — an empty catalog — since a slug that drew
     * is by construction one that cascades; see the polarity table on
     * {@see self::pick()}.
     *
     * @see randomSlug for the $rng contract
     */
    public function pickRandom(string $depthTag, bool $preferAnimated = true, ?callable $rng = null): ?AnsiArt
    {
        $slug = $this->randomSlug($depthTag, $preferAnimated, $rng);

        return $slug === null ? null : $this->pick($slug, $depthTag, $preferAnimated);
    }

    private function key(string $slug, bool $skinny, string $depth, bool $animated): string
    {
        return $slug . '|' . ($skinny ? 'skinny' : 'wide') . '|' . $depth . '|' . ($animated ? 'anim' : 'static');
    }

    /**
     * @return string|null path of the first cascade hit, null when the slug
     *                      has no entries — or none that clear the fit door
     *                      when `$maxW`/`$maxH` are given
     */
    private function cascadePath(string $slug, string $depthTag, bool $preferAnimated, int $maxW = PHP_INT_MAX, int $maxH = PHP_INT_MAX): ?string
    {
        self::requireDepthTag($depthTag);
        $kinds = $preferAnimated ? [true, false] : [false, true];

        // Skinny axis LAST and never interleaved: the wide render is the
        // canonical form of a design, so any wide entry (or its depth cascade)
        // beats the narrow variant, which exists only for tight layouts. A
        // skinny-only slug still resolves — via the second pass below.
        foreach ([false, true] as $skinny) {
            // Exact depth first, per kind...
            foreach ($kinds as $animated) {
                $entry = $this->index[$this->key($slug, $skinny, $depthTag, $animated)] ?? null;
                if ($entry !== null && $entry->fits($maxW, $maxH)) {
                    return $entry->path;
                }
            }
            // ...then the remaining depths adjacent-first, per kind, staying
            // inside this skinny axis (a wide request never lands on skinny
            // art merely because it was closer in depth).
            foreach ($kinds as $animated) {
                foreach (self::DEPTH_CASCADE[$depthTag] as $depth) {
                    $entry = $this->index[$this->key($slug, $skinny, $depth, $animated)] ?? null;
                    if ($entry !== null && $entry->fits($maxW, $maxH)) {
                        return $entry->path;
                    }
                }
            }
        }

        return null;
    }
}
