<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Reads one decoded JSON object whose keys are all known, and throws with the
 * key's path on anything unexpected.
 *
 * A misspelled key in an access rule must stop the reader, because skipping it
 * leaves an operator believing in a limit that is not there. Values are never
 * repeated in a message, see {@see InvalidShapeException}.
 *
 * @internal shared by the readers of this namespace
 */
final class StrictReader
{
    /** @param array<string, mixed> $data */
    private function __construct(
        #[\SensitiveParameter] private readonly array $data,
        private readonly string $path,
    ) {
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     */
    public static function object(
        #[\SensitiveParameter] mixed $value,
        string $path,
        array $required,
        array $optional = [],
    ): self {
        $data = self::objectAt($value, $path);
        foreach (\array_keys($data) as $key) {
            if (!\in_array($key, $required, true) && !\in_array($key, $optional, true)) {
                throw new InvalidShapeException(self::join($path, (string) $key), 'is not a known key');
            }
        }
        foreach ($required as $key) {
            if (!\array_key_exists($key, $data)) {
                throw new InvalidShapeException(self::join($path, $key), 'is missing');
            }
        }

        return new self($data, $path);
    }

    /**
     * Decodes one JSON object in which no object repeats a key. The decoder's own
     * message is not repeated: it is harmless today, but nothing promises that it
     * never quotes the input.
     *
     * @param list<string> $within in a file that others own too, the keys that lead to
     *                             our part; only there, or on the way, a repeated key counts
     *
     * @return array<string, mixed>
     */
    public static function decode(#[\SensitiveParameter] string $json, string $path, array $within = []): array
    {
        $value = \json_decode($json, true, $within === [] ? 16 : 512);
        if (\json_last_error() !== \JSON_ERROR_NONE) {
            throw new InvalidShapeException($path, 'is not valid JSON');
        }
        // `[]` and `{}` decode alike, so the first character has to tell them apart.
        if (!\is_array($value) || (\ltrim($json)[0] ?? '') !== '{') {
            throw new InvalidShapeException($path, 'must be a JSON object');
        }
        $repeated = RepeatedKey::find($json, $within);
        if ($repeated !== null) {
            throw new InvalidShapeException($path === '' ? $repeated : "{$path}.{$repeated}", 'is there more than once');
        }

        return $value;
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->data);
    }

    public function at(string $key): string
    {
        return self::join($this->path, $key);
    }

    public function raw(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /** A non-empty string. */
    public function string(string $key): string
    {
        $value = $this->raw($key);
        if (!\is_string($value) || $value === '') {
            throw new InvalidShapeException($this->at($key), 'must be a non-empty string');
        }

        return $value;
    }

    /** A string that names something: see {@see Identifier}. */
    public function identifier(string $key): string
    {
        return Identifier::check($this->string($key), $this->at($key));
    }

    public function bool(string $key): bool
    {
        $value = $this->raw($key);
        if (!\is_bool($value)) {
            throw new InvalidShapeException($this->at($key), 'must be true or false');
        }

        return $value;
    }

    public function int(string $key, int $min, int $max): int
    {
        $value = $this->raw($key);
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new InvalidShapeException($this->at($key), "must be a whole number from {$min} to {$max}");
        }

        return $value;
    }

    /** A positive number of seconds, whole or not, up to $max. */
    public function seconds(string $key, float $max): float
    {
        $value = $this->raw($key);
        if ((!\is_int($value) && !\is_float($value)) || !($value > 0) || $value > $max) {
            throw new InvalidShapeException($this->at($key), "must be a number of seconds above 0 and at most {$max}");
        }

        return (float) $value;
    }

    /**
     * One of an enum's values.
     *
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T
     */
    public function enum(string $key, string $enum): \BackedEnum
    {
        $value = $this->raw($key);
        $case = \is_string($value) ? $enum::tryFrom($value) : null;
        if ($case === null) {
            $allowed = \implode(', ', \array_map(static fn (\BackedEnum $c): string => (string) $c->value, $enum::cases()));

            throw new InvalidShapeException($this->at($key), "must be one of: {$allowed}");
        }

        return $case;
    }

    /** @return list<mixed> */
    public function list(string $key): array
    {
        $value = $this->raw($key);
        if (!\is_array($value) || !\array_is_list($value)) {
            throw new InvalidShapeException($this->at($key), 'must be a list');
        }

        return $value;
    }

    /**
     * A list of non-empty strings.
     *
     * @return list<string>
     */
    public function strings(string $key): array
    {
        $list = $this->list($key);
        foreach ($list as $i => $entry) {
            if (!\is_string($entry) || $entry === '') {
                throw new InvalidShapeException($this->at($key) . "[{$i}]", 'must be a non-empty string');
            }
        }

        return $list;
    }

    /**
     * An object whose keys are names the writer chose.
     *
     * @return array<array-key, mixed>
     */
    public function map(string $key): array
    {
        return self::objectAt($this->raw($key), $this->at($key));
    }

    /** `parent.key`, with a key that is not a plain word left out of the message. */
    public static function join(string $path, string $key): string
    {
        $shown = \preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $key) === 1 ? $key : '(unprintable key)';

        return $path === '' ? $shown : "{$path}.{$shown}";
    }

    /** @return array<array-key, mixed> */
    private static function objectAt(#[\SensitiveParameter] mixed $value, string $path): array
    {
        if (!\is_array($value) || ($value !== [] && \array_is_list($value))) {
            throw new InvalidShapeException($path, 'must be an object');
        }

        return $value;
    }
}
