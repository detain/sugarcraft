<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * The stamp a built phar carries, parsed once by one grammar.
 *
 * Every shipped phar in this fleet stamps itself at build time
 * (`--version="dev-<short-sha>"` on the rolling dev train, the `<app>/vX.Y.Z`
 * tag on the stable train, and the `dev-build` fallback when the builder
 * could not name a commit). Before this class, five apps kept hand-copied
 * `Support/Version.php` readers for exactly those shapes, and the copies had
 * already drifted into two grammars — a lenient one that reports any
 * non-empty string, and the strict producer contract that
 * `<app>/tools/build-phar.php` itself validates stamps against. This is the
 * strict contract, canonicalized: {@see normalizeStamp()} is the same rule
 * the build script enforces, so a stamp that could be written is a stamp
 * that can be read, and anything else is a null (the fallback), never a
 * surprise string reaching a `--version` line.
 *
 * The value object answers the whole accessor set the game copies used to
 * hand-roll — {@see current()}, {@see isDev()}, {@see isDevBuild()},
 * {@see devSha()}, {@see comparable()}, {@see isComparable()},
 * {@see line()} — with the archive resolved by {@see hostArchive()} or
 * pinned by {@see withPharPath()}.
 *
 * Stamp-grammar asymmetry, stated once (G5-F3): the {@see DEV} grammar here
 * is the NARROW one — 7-to-40 hex — and it is the truth for what the build
 * gate may stamp, because `tools/build-phar.php` validates stamps against
 * exactly this rule. The dev-stamp READERS are deliberately wider at 4-to-40
 * hex ({@see Version::devShaOf()} in this lib, and the per-host
 * `Support/Version.php` copies that predate P3-8c — including
 * `candy-code/src/Support/Version.php`): read tolerance for hand-stamped or
 * short-truncated archives, not a claim that the gate ever writes a 4-to-6
 * hex stamp. The roles are single-owned each — one stamping grammar, one
 * reading grammar — and the adjudication lives in `docs/engine-parity.md`
 * row 12.
 *
 * Mirrors the fleet stamping contract in `.github/workflows/phar-latest.yml`
 * and `release-app-phar.yml`; the ordering half ({@see parse()},
 * {@see compare()}) is the shared truth {@see Version::compare()} delegates
 * to, so the engine's semver order and the reported version never disagree.
 */
final class PharVersion
{
    /** Bare comparable release: three dot-separated integers, no prefix, no `v`. */
    public const COMPARABLE = '/^\d+\.\d+\.\d+$/';

    /** Dev stamp: `dev-` plus a 7-to-40-hex locate (GitHub's shortest useful sha) or the `build` sentinel. */
    public const DEV = '/^dev-(?:[0-9a-f]{7,40}|build)$/';

    /**
     * The dev-prefix truth lives in {@see Version::DEV_PREFIX} (the single
     * spelling); this alias keeps host-side reads on the same bytes.
     */
    public const DEV_PREFIX = Version::DEV_PREFIX;

    private function __construct(
        private readonly string $tagPrefix,
        private readonly string $fallback,
        private readonly string $app,
        private readonly ?string $pharPath,
    ) {
    }

    /**
     * @param string $tagPrefix the release-tag family, e.g. `candy-tetris/`
     * @param string $fallback  what to report when no archive stamp resolves (a repo checkout reports this)
     * @param string $app       display name for {@see line()}
     */
    public static function new(string $tagPrefix, string $fallback, string $app = ''): self
    {
        return new self($tagPrefix, $fallback, $app, null);
    }

    /** Pin the archive to read instead of asking the runtime where it lives. */
    public function withPharPath(?string $pharPath): self
    {
        return new self($this->tagPrefix, $this->fallback, $this->app, $pharPath);
    }

    /**
     * The version this install reports: the archive's stamped release value,
     * or the fallback when there is no readable stamp (source checkout,
     * un-stamped build).
     */
    public function current(): string
    {
        $stamped = self::fromPharMetadata(
            $this->tagPrefix,
            self::readMetadata($this->pharPath ?? self::hostArchive()),
        );

        return $stamped ?? $this->fallback;
    }

    /** The dev-family shape of {@see current()}. */
    public function isDev(): bool
    {
        return Version::isDev($this->current());
    }

    /** The `dev-build` sentinel: dev in kind, but naming no commit. */
    public function isDevBuild(): bool
    {
        return \strtolower(\trim($this->current())) === 'dev-build';
    }

    /** The located commit of a dev stamp (lowercased), or null when nothing locatable is stamped. */
    public function devSha(): ?string
    {
        return Version::devShaOf($this->current());
    }

    /** The bare `X.Y.Z` value when the reported version is orderable, null for dev shapes and junk. */
    public function comparable(): ?string
    {
        $value = $this->current();

        return self::isComparable($value) ? $value : null;
    }

    /** The `--version` line: `{app} {current}` plus its newline. */
    public function line(): string
    {
        return $this->app . ' ' . $this->current() . "\n";
    }

    /**
     * The producer contract, verbatim: a release tag body (`candy-x/v1.2.3`
     * or `1.2.3`) normalizes to the bare `1.2.3`; a dev stamp
     * (`dev-<7..40 hex>` or `dev-build`) passes through untouched; anything
     * else is null — never reportable, never stampable.
     */
    public static function normalizeStamp(string $tagPrefix, string $stamp): ?string
    {
        $value = \trim($stamp);
        if ($tagPrefix !== '' && \str_starts_with($value, $tagPrefix)) {
            $value = \substr($value, \strlen($tagPrefix));
        }
        if (\str_starts_with($value, 'v')) {
            $value = \substr($value, 1);
        }
        if (\preg_match(self::COMPARABLE, $value) === 1 || \preg_match(self::DEV, $value) === 1) {
            return $value;
        }

        return null;
    }

    /** Would {@see normalizeStamp()} accept this as a build stamp? The build script's gate. */
    public static function isStampable(string $tagPrefix, string $stamp): bool
    {
        return self::normalizeStamp($tagPrefix, $stamp) !== null;
    }

    /**
     * Read a stamped version out of phar metadata (the array
     * `build-phar.php` embeds as `['version' => ...]`): the normalized stamp
     * when the shape answers, null for every other shape — including
     * metadata from a build that never stamped.
     */
    public static function fromPharMetadata(string $tagPrefix, mixed $metadata): ?string
    {
        if (!\is_array($metadata)) {
            return null;
        }
        $stamp = $metadata['version'] ?? null;
        if (!\is_string($stamp)) {
            return null;
        }

        return self::normalizeStamp($tagPrefix, $stamp);
    }

    /**
     * Open the archive at `$path` and answer its raw metadata, or null when
     * there is no archive, it cannot be opened, or its metadata is unreadable
     * data. The two-identity law the game copies carried: in archive-loaded
     * code the runtime names the running phar; in a stub context the
     * enclosing `.phar`-suffixed directory IS the archive; in a source
     * checkout neither answers and the caller falls back.
     */
    public static function readMetadata(string $path): mixed
    {
        if ($path === '' || !\is_file($path)) {
            return null;
        }
        try {
            return (new \Phar($path))->getMetadata();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The running archive's path under the two-identity law ('' outside any phar). */
    public static function hostArchive(): string
    {
        $running = \Phar::running(false);
        if ($running !== '') {
            return $running;
        }
        $dir = __DIR__;

        return \str_ends_with($dir, '.phar') ? $dir : '';
    }

    /** Parse a bare or `v`-prefixed `X.Y.Z` into its three integers, or null. */
    public static function parse(string $version): ?array
    {
        if (\preg_match('/^v?(\d+)\.(\d+)\.(\d+)$/', \trim($version), $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) $m[2], (int) $m[3]];
    }

    /** -1 / 0 / 1 when both sides parse as `X.Y.Z`; null (unorderable) otherwise. */
    public static function compare(string $left, string $right): ?int
    {
        $a = self::parse($left);
        $b = self::parse($right);
        if ($a === null || $b === null) {
            return null;
        }

        return $a <=> $b;
    }

    /** Is this value an orderable release (bare or `v`-prefixed `X.Y.Z`)? */
    public static function isComparable(string $version): bool
    {
        return self::parse($version) !== null;
    }
}
