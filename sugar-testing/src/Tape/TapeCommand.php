<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tape;

/**
 * One parsed line of a VHS tape file.
 *
 * The read-side twin of TapeRecorder's emit vocabulary: every command the
 * recorder writes comes back as a matching kind, and anything the recorder
 * never emits (CI-executed vocabulary such as `Shell`, `Copy`, `Wait`, or a
 * `Type {{ .Env.X }}` substitution) is preserved verbatim as a `directive`
 * row so a parser round-trip loses nothing. Directives are DATA — the parser
 * never executes or interprets them.
 *
 * Immutable value object: construction is by named factory only.
 */
final class TapeCommand
{
    public const KIND_SET = 'set';
    public const KIND_TYPE = 'type';
    public const KIND_ENTER = 'enter';
    public const KIND_SLEEP = 'sleep';
    public const KIND_COMMENT = 'comment';
    public const KIND_BLANK = 'blank';
    public const KIND_DIRECTIVE = 'directive';

    private function __construct(
        public readonly string $kind,
        public readonly string $name = '',
        public readonly string $value = '',
        public readonly string $text = '',
        public readonly ?float $seconds = null,
        public readonly string $raw = '',
        public readonly bool $quoted = false,
        public readonly bool $spaced = true,
    ) {
    }

    public static function set(string $name, string $value, bool $quoted = false): self
    {
        return new self(self::KIND_SET, name: $name, value: $value, quoted: $quoted);
    }

    public static function type(string $text): self
    {
        return new self(self::KIND_TYPE, text: $text);
    }

    public static function enter(): self
    {
        return new self(self::KIND_ENTER);
    }

    public static function sleep(float $seconds): self
    {
        return new self(self::KIND_SLEEP, seconds: $seconds);
    }

    public static function comment(string $text, bool $spaced = true): self
    {
        return new self(self::KIND_COMMENT, text: $text, spaced: $spaced);
    }

    public static function blank(): self
    {
        return new self(self::KIND_BLANK);
    }

    public static function directive(string $raw): self
    {
        return new self(self::KIND_DIRECTIVE, raw: $raw);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function text(): string
    {
        return $this->text;
    }

    public function seconds(): ?float
    {
        return $this->seconds;
    }

    public function raw(): string
    {
        return $this->raw;
    }

    public function quoted(): bool
    {
        return $this->quoted;
    }

    public function spaced(): bool
    {
        return $this->spaced;
    }
}
