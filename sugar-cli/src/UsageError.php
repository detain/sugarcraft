<?php

declare(strict_types=1);

namespace SugarCraft\Cli;

use SugarCraft\Cli\Internal\SafeText;

/**
 * The result of a {@see CommandSpec::parse()} that broke a rule: which rule
 * ({@see kind()}), the values involved ({@see params()}), the command path it
 * was raised in, and a ready English {@see message()}.
 *
 * A value, not an exception: a usage error is the expected answer to bad
 * input, and the caller decides how to print it and what to exit with.
 * sugar-cli ships no language catalog, so a localized CLI renders its own
 * text from the kind and params; the English message is the default.
 *
 * Original work: no charmbracelet upstream parses argv.
 */
final class UsageError
{
    /**
     * @param array<string, mixed> $params
     * @param list<string> $command
     * @param list<UsageError> $others  the errors after this one, in collect-errors mode
     */
    private function __construct(
        private readonly UsageErrorKind $kind,
        private readonly array $params,
        private readonly array $command,
        private readonly array $others = [],
        private readonly ?ParsedArgs $partial = null,
        private readonly ?int $position = null,
    ) {}

    /**
     * @param array<string, mixed> $params  see each {@see UsageErrorKind} case for its keys
     * @param list<string> $command  command path, root first
     * @param int|null $position  argv index of the token the error is about
     *        (see {@see position()}); null when no single token is
     */
    public static function new(UsageErrorKind $kind, array $params, array $command, ?int $position = null): self
    {
        return new self($kind, $params, array_values($command), [], null, $position);
    }

    /**
     * The result of a collect-errors parse ({@see ParseOptions::withCollectErrors()}):
     * the first error, carrying every error and the values that did parse.
     *
     * @param list<UsageError> $errors  every error in the order found; at least one
     * @throws \InvalidArgumentException when `$errors` is empty
     */
    public static function collected(array $errors, ParsedArgs $partial): self
    {
        $errors = array_values($errors);
        if ($errors === []) {
            throw new \InvalidArgumentException('A collected usage error needs at least one error.');
        }
        $first = $errors[0];
        $others = array_map(
            static fn (UsageError $error): UsageError => new self($error->kind, $error->params, $error->command, [], null, $error->position),
            array_slice($errors, 1),
        );
        return new self($first->kind, $first->params, $first->command, $others, $partial, $first->position);
    }

    public function kind(): UsageErrorKind
    {
        return $this->kind;
    }

    /** @return array<string, mixed> */
    public function params(): array
    {
        return $this->params;
    }

    /**
     * Command path the error was raised in, root first (`['git', 'remote']`).
     *
     * @return list<string>
     */
    public function command(): array
    {
        return $this->command;
    }

    /**
     * The option the error is about as `--name` (an unknown short option
     * keeps its `-x` spelling), or null for a command or argument error.
     */
    public function option(): ?string
    {
        $option = $this->params['option'] ?? null;
        return is_string($option) ? $option : null;
    }

    /**
     * The option's long name without dashes, or null when the error is about
     * no declared option. Set only under {@see ParseOptions::withTypedErrors()}.
     */
    public function optionName(): ?string
    {
        $name = $this->params['name'] ?? null;
        return is_string($name) ? $name : null;
    }

    /**
     * The option as argv typed it (`-m`, `--model`), or null when argv did
     * not type it. Set only under {@see ParseOptions::withTypedErrors()}.
     */
    public function spelling(): ?string
    {
        $spelling = $this->params['spelling'] ?? null;
        return is_string($spelling) ? $spelling : null;
    }

    /**
     * The whole argv token an unknown option came from, as typed
     * (`--bogus=1`, or `-vxz` for its unknown letter `-x`), or null for any
     * other error. Set only under {@see ParseOptions::withRawUnknownTokens()}.
     */
    public function token(): ?string
    {
        $token = $this->params['token'] ?? null;
        return is_string($token) ? $token : null;
    }

    /**
     * The argv index of the token this error is about, counted like
     * {@see ParsedArgs::argumentPositions()} (0 is the first element of the
     * `$argv` handed to {@see CommandSpec::parse()}), or null when no single
     * argv token is: an error from an environment variable, a required
     * option nobody gave, or too few positionals. Too many positionals
     * point at the first extra one.
     *
     * An error about an option occurrence points at the option's own token,
     * not at a value that followed it: `--model` for a missing value,
     * `--max-turns` in `--max-turns abc` for an invalid one, the group `-vxz`
     * for its unknown letter `-x`. An unknown command points at the
     * positional that named it. A conflict or a requirement points at the
     * first argv occurrence of the option it names first, or is null when
     * that option came from its variable. Every parse records it, whatever
     * the modes; {@see params()} and every other accessor answer as they
     * would without it. Each entry of {@see errors()} carries its own, so a
     * collect-errors caller can merge these errors with its own in argv
     * order.
     */
    public function position(): ?int
    {
        return $this->position;
    }

    /**
     * Every error of the parse, this one first. A default parse stops at
     * the first error, so this is `[$this]`; a collect-errors parse
     * ({@see ParseOptions::withCollectErrors()}) lists all of them in the
     * order found.
     *
     * @return list<UsageError>
     */
    public function errors(): array
    {
        return [$this, ...$this->others];
    }

    /**
     * What a collect-errors parse resolved despite its errors: the command
     * path, the options that parsed and the positionals. Null for a default
     * parse, which stops at the first error.
     */
    public function partial(): ?ParsedArgs
    {
        return $this->partial;
    }

    /** The did-you-mean candidate, or null when nothing was close enough. */
    public function suggestion(): ?string
    {
        $suggestion = $this->params['suggestion'] ?? null;
        return is_string($suggestion) ? $suggestion : null;
    }

    /**
     * One-line English description of the error, without a trailing period.
     *
     * The interpolated values come from argv and the environment, so each
     * string is passed through {@see SafeText::line()}: an escape sequence or
     * control byte in a bad value must not reach the terminal the caller
     * prints this to, and a newline must not split the line. {@see params()}
     * keeps the raw values.
     */
    public function message(): string
    {
        $p = self::safe($this->params);
        $from = isset($p['env']) && is_string($p['env']) ? sprintf(' (from %s)', $p['env']) : '';
        $message = match ($this->kind) {
            UsageErrorKind::UnknownOption => sprintf('unknown option "%s"', $p['option']),
            UsageErrorKind::UnknownCommand => sprintf('unknown command "%s" for "%s"', $p['given'], $p['command']),
            UsageErrorKind::MissingValue => sprintf('option "%s" needs a value', $p['option']),
            UsageErrorKind::EmptyValue => sprintf('option "%s" needs a non-empty value', $p['option']),
            UsageErrorKind::UnexpectedValue => sprintf('option "%s" does not take a value', $p['option']),
            UsageErrorKind::InvalidValue => sprintf(
                'invalid value "%s" for option "%s"%s: expected %s',
                $p['value'],
                $p['option'],
                $from,
                $p['expected'],
            ),
            UsageErrorKind::InvalidChoice => sprintf(
                'invalid value "%s" for option "%s"%s: expected one of %s',
                $p['value'],
                $p['option'],
                $from,
                implode(', ', $p['choices']),
            ),
            UsageErrorKind::MissingOption => isset($p['env']) && is_string($p['env'])
                ? sprintf('required option "%s" is missing (or set %s)', $p['option'], $p['env'])
                : sprintf('required option "%s" is missing', $p['option']),
            UsageErrorKind::MissingRequirement => sprintf('option "%s"%s requires "%s"', $p['option'], $from, $p['requires']),
            UsageErrorKind::ConflictingOptions => sprintf(
                'options "%s"%s and "%s"%s cannot be used together',
                $p['option'],
                $from,
                $p['other'],
                isset($p['otherEnv']) && is_string($p['otherEnv']) ? sprintf(' (from %s)', $p['otherEnv']) : '',
            ),
            UsageErrorKind::TooFewArguments => sprintf(
                '"%s" expects at least %d %s, got %d',
                $p['command'],
                $p['min'],
                $p['min'] === 1 ? 'argument' : 'arguments',
                $p['given'],
            ),
            UsageErrorKind::TooManyArguments => $p['max'] === 0
                ? sprintf('"%s" takes no arguments, got %d', $p['command'], $p['given'])
                : sprintf(
                    '"%s" expects at most %d %s, got %d',
                    $p['command'],
                    $p['max'],
                    $p['max'] === 1 ? 'argument' : 'arguments',
                    $p['given'],
                ),
        };
        $suggestion = $this->suggestion();
        return $suggestion === null
            ? $message
            : sprintf('%s (did you mean "%s"?)', $message, SafeText::line($suggestion));
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    private static function safe(array $params): array
    {
        foreach ($params as $key => $value) {
            if (is_string($value)) {
                $params[$key] = SafeText::line($value);
            } elseif (is_array($value)) {
                $params[$key] = self::safe($value);
            }
        }
        return $params;
    }
}
