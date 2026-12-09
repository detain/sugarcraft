<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * The parsed shape of `self-update [--check] [--rollback] [--allow-unsigned]
 * [--channel=stable|latest]`, free of any CLI framework: the host parses its own
 * argv and hands the engine this.
 *
 * {@see validate()} states the usage laws once (flags exclusivity, channel
 * names, no operands) as translation keys the engine reports with exit 2.
 */
final class UpdateOptions
{
    public const CHANNEL_STABLE = 'stable';

    public const CHANNEL_LATEST = 'latest';

    /** @param list<string> $operands */
    private function __construct(
        public readonly bool $check,
        public readonly bool $rollback,
        public readonly bool $allowUnsigned,
        public readonly ?string $channel,
        public readonly array $operands,
    ) {
    }

    public static function new(): self
    {
        return new self(false, false, false, null, []);
    }

    /**
     * Parse a raw argv tail (candy-top's inline loop, P3-8, adopted as the
     * shared grammar): `--check`, `--rollback` and `--allow-unsigned` are
     * exact bare tokens; the channel token is the `--channel=VALUE`
     * equals-form ONLY (a bare `--channel` is an operand, like any unknown
     * token). The LAST valid channel value wins, but the FIRST invalid one
     * is what {@see validate()} reports — even when a valid token followed
     * it — so a mistyped channel can never be quietly overridden.
     *
     * @param list<string> $argv tokens after the verb name
     */
    public static function fromArgvList(array $argv): self
    {
        $options = self::new();
        $channel = null;
        $invalidChannel = null;
        foreach ($argv as $token) {
            if ($token === '--check') {
                $options = $options->withCheck();
                continue;
            }
            if ($token === '--rollback') {
                $options = $options->withRollback();
                continue;
            }
            if ($token === '--allow-unsigned') {
                $options = $options->withAllowUnsigned();
                continue;
            }
            if (str_starts_with($token, '--channel=')) {
                $value = substr($token, strlen('--channel='));
                if ($value === self::CHANNEL_STABLE || $value === self::CHANNEL_LATEST) {
                    $channel = $value;
                } else {
                    $invalidChannel ??= $value;
                }
                continue;
            }
            $options = $options->withOperands([...$options->operands, $token]);
        }

        return $options->withChannel($invalidChannel ?? $channel);
    }

    public function withCheck(bool $check = true): self
    {
        return new self($check, $this->rollback, $this->allowUnsigned, $this->channel, $this->operands);
    }

    public function withRollback(bool $rollback = true): self
    {
        return new self($this->check, $rollback, $this->allowUnsigned, $this->channel, $this->operands);
    }

    public function withAllowUnsigned(bool $allowUnsigned = true): self
    {
        return new self($this->check, $this->rollback, $allowUnsigned, $this->channel, $this->operands);
    }

    /** null = default channel from the current version. Validity is {@see validate()}'s call. */
    public function withChannel(?string $channel): self
    {
        return new self($this->check, $this->rollback, $this->allowUnsigned, $channel, $this->operands);
    }

    /** @param list<string> $operands */
    public function withOperands(array $operands): self
    {
        return new self($this->check, $this->rollback, $this->allowUnsigned, $this->channel, \array_values($operands));
    }

    /**
     * The first usage violation as [translation key, params], or null when the
     * options are runnable. Order is the original verb's: exclusivity, channel,
     * operands.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public function validate(): ?array
    {
        if ($this->check && ($this->rollback || $this->allowUnsigned)) {
            return ['selfupdate.flags_exclusive', []];
        }
        if ($this->channel !== null && $this->channel !== self::CHANNEL_STABLE && $this->channel !== self::CHANNEL_LATEST) {
            return ['selfupdate.channel_invalid', ['value' => $this->channel]];
        }
        if ($this->operands !== []) {
            return ['selfupdate.unexpected_operand', ['operand' => $this->operands[0]]];
        }

        return null;
    }
}
