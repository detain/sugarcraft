<?php

declare(strict_types=1);

namespace ChannelBridge;

/**
 * The bridge's config file: enablement and policy ONLY (owner ruling D4 —
 * credentials live in `channels.json`, never here).
 *
 * The reader parses at the boundary: every getter returns a typed value
 * with a documented default, so internal code never re-validates. Keys are
 * dot-paths into the decoded JSON — `policy.dedupeKeepDays` walks the
 * nested `"policy"` object the shipped sample carries — so the documented
 * shape and the read shape are one shape.
 */
final class Config
{
    /** @param array<string, mixed> $data */
    private function __construct(
        public readonly array $data,
        public readonly string $dir,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, string $dir = '.'): self
    {
        return new self($data, $dir);
    }

    public static function readFile(string $path): self
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("config not readable: {$path}");
        }
        try {
            $data = \json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("config is not valid JSON ({$path}): {$e->getMessage()}", 0, $e);
        }
        if (!\is_array($data)) {
            throw new \RuntimeException("config must hold a JSON object: {$path}");
        }

        return new self($data, \dirname((string) \realpath($path)));
    }

    /**
     * `~`-expanded, absolute-or-home-anchored path values resolve relative
     * to the config file's directory (so a sample config is drop-in).
     *
     * A present-but-empty value throws naming the key instead of warning:
     * the raw offset read this replaced emitted "Uninitialized string
     * offset" on every read of `"log": ""` and fell through to
     * `configDir . '/'` — a directory path with the wrong name, the exact
     * fail-silent shape Fail-Fast hunts.
     */
    public function path(string $key, string $default): string
    {
        $value = (string) ($this->value($key) ?? $default);
        $expanded = self::expandHome($value);
        if ($expanded === '') {
            throw new \RuntimeException("config path value is empty: {$key}");
        }
        if ($expanded[0] === '/') {
            return $expanded;
        }

        return \dirname($expanded) === '.' ? $this->dir . '/' . $expanded : $expanded;
    }

    public function string(string $key, string $default): string
    {
        $value = $this->value($key);

        return \is_string($value) ? self::expandHome($value) : $default;
    }

    public function int(string $key, int $default): int
    {
        $value = $this->value($key);

        return \is_int($value) ? $value : (\is_numeric($value) ? (int) $value : $default);
    }

    public function bool(string $key, bool $default): bool
    {
        $value = $this->value($key);
        if (\is_bool($value)) {
            return $value;
        }

        return $default;
    }

    /** @return array<string, mixed> */
    public function section(string $key): array
    {
        $value = $this->value($key);

        return \is_array($value) ? $value : [];
    }

    /** @return list<string> */
    public function stringList(string $key): array
    {
        $value = $this->value($key);
        if (!\is_array($value)) {
            return [];
        }

        return \array_values(\array_filter($value, static fn (mixed $v): bool => \is_string($v)));
    }

    /**
     * One dot-path read into the decoded tree: every segment walks one
     * level, so `policy.dedupeKeepDays` resolves to
     * `$data['policy']['dedupeKeepDays']`. A missing key, or a segment that
     * is not an array, returns null — every getter's "not configured"
     * signal — so the documented default still wins exactly as before. A
     * key with no dot is the one-segment case: the old flat lookup.
     */
    private function value(string $key): mixed
    {
        $node = $this->data;
        foreach (\explode('.', $key) as $segment) {
            if (!\is_array($node) || !\array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    private static function expandHome(string $path): string
    {
        if ($path === '' || $path[0] !== '~') {
            return $path;
        }
        $home = (string) (\getenv('HOME') ?: \sys_get_temp_dir());

        return $home . \substr($path, 1);
    }

    /**
     * The bridge's state home: `~/.channel-bridge/` (tooling-022, STEP-21).
     *
     * The daemon's log and sidecar DEFAULT to living here, not inside the
     * checkout: a weeks-long process must not dirty every `git status` of
     * the tree it was launched from, and two clones sharing a path must not
     * contend on one sqlite file. Relative config values still anchor at
     * the config dir (the drop-in sample law); this is the default HOME,
     * not a re-anchoring rule.
     *
     * The HOME-unset fallback mirrors `CredentialStore::defaultPath`'s
     * current shape (sys_get_temp_dir()); tooling-STEP-32 owns turning
     * that pair into a loud refusal, and it lands HERE so every default
     * path shares one home decision — this method is that ONE decision.
     */
    public static function stateHome(): string
    {
        return \rtrim((string) (\getenv('HOME') ?: \sys_get_temp_dir()), '/') . '/.channel-bridge';
    }
}
