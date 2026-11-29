<?php

declare(strict_types=1);

namespace SugarCraft\Cli;

/**
 * The successful result of {@see CommandSpec::parse()}: the selected command
 * path, the resolved value and source of every option in that command's
 * parse, and the positional arguments.
 *
 * The parse holds the selected command's own options and its ancestors'
 * persistent ones; a non-persistent ancestor option never joins it, even when
 * argv typed it at its own command's level, before the subcommand. Every
 * option in the parse has an entry, so {@see value()} needs no fallback at the
 * call site: one nobody supplied reports its default, or the kind's empty
 * value (`false` or `0` for a flag, `null` or `[]` for a value option). Any
 * other name, a non-persistent ancestor option included, throws.
 *
 * A parse also records where argv placed each positional
 * ({@see argumentPositions()}) and each subcommand ({@see commandPositions()},
 * {@see verbPosition()}), so a caller can tell `foo doctor bar` from
 * `foo bar doctor` under {@see ParseOptions::withVerbsAnywhere()}, or a
 * positional typed before an option from one typed after it. It records
 * each option occurrence too ({@see optionPositions()}): its argv index, its
 * long name and its token, so `-p --version` is told from `--version -p`.
 * The positions are additive: every other accessor answers as it would
 * without them.
 *
 * Original work: no charmbracelet upstream parses argv.
 */
final class ParsedArgs
{
    /**
     * @param list<string> $command
     * @param array<string, mixed> $values
     * @param array<string, ValueSource> $sources
     * @param list<string> $arguments
     * @param array<array-key, list<mixed>> $spellings
     * @param list<int> $argumentPositions
     * @param list<int> $commandPositions
     * @param list<array{index: int, name: string, token: string}> $optionPositions
     */
    private function __construct(
        private readonly array $command,
        private readonly array $values,
        private readonly array $sources,
        private readonly array $arguments,
        private readonly array $spellings,
        private readonly array $argumentPositions,
        private readonly array $commandPositions,
        private readonly array $optionPositions,
    ) {}

    /**
     * @param list<string> $command  command path, root first
     * @param array<string, mixed> $values  long name => resolved value, for every option in the command's parse
     * @param array<string, ValueSource> $sources  long name => source, for options that resolved one
     * @param list<string> $arguments  positionals in order
     * @param array<array-key, list<mixed>> $spellings  typed spelling => values in argv order (see {@see spellings()})
     * @param list<int>|null $argumentPositions  argv index of each positional, one per argument; null when unknown
     * @param list<int>|null $commandPositions  argv index of each subcommand, one per command after the root; null when unknown
     * @param list<array{index: int, name: string, token: string}>|null $optionPositions  each option occurrence in argv order
     *        (see {@see optionPositions()}); null when unknown
     * @throws \InvalidArgumentException when a position list does not have one entry per argument or per subcommand,
     *         or an option position is not an int index with string name and token
     */
    public static function new(
        array $command,
        array $values,
        array $sources,
        array $arguments,
        array $spellings = [],
        ?array $argumentPositions = null,
        ?array $commandPositions = null,
        ?array $optionPositions = null,
    ): self {
        $command = array_values($command);
        $arguments = array_values($arguments);
        if ($argumentPositions !== null && count($argumentPositions) !== count($arguments)) {
            throw new \InvalidArgumentException(sprintf(
                'Expected %d argument positions, got %d.',
                count($arguments),
                count($argumentPositions),
            ));
        }
        if ($commandPositions !== null && count($commandPositions) !== max(0, count($command) - 1)) {
            throw new \InvalidArgumentException(sprintf(
                'Expected %d command positions, got %d.',
                max(0, count($command) - 1),
                count($commandPositions),
            ));
        }
        $occurrences = [];
        foreach ($optionPositions ?? [] as $entry) {
            if (
                !is_array($entry)
                || !is_int($entry['index'] ?? null)
                || !is_string($entry['name'] ?? null)
                || !is_string($entry['token'] ?? null)
            ) {
                throw new \InvalidArgumentException('Each option position needs an int "index" and a string "name" and "token".');
            }
            $occurrences[] = ['index' => $entry['index'], 'name' => $entry['name'], 'token' => $entry['token']];
        }
        return new self(
            $command,
            $values,
            $sources,
            $arguments,
            $spellings,
            array_values($argumentPositions ?? []),
            array_values($commandPositions ?? []),
            $occurrences,
        );
    }

    /**
     * Selected command path, root first (`['git', 'remote', 'add']`).
     *
     * @return list<string>
     */
    public function command(): array
    {
        return $this->command;
    }

    /** True when the option came from argv or its env variable (a default does not count). */
    public function has(string $name): bool
    {
        $this->assertKnown($name);
        $source = $this->sources[$name] ?? null;
        return $source === ValueSource::Argv || $source === ValueSource::Env;
    }

    /**
     * Resolved value of an option by long name.
     *
     * @throws \InvalidArgumentException when no option of that name is part of this command's parse
     *         (its own options and its ancestors' persistent ones)
     */
    public function value(string $name): mixed
    {
        $this->assertKnown($name);
        return $this->values[$name];
    }

    /** Where the value came from, or null when nothing (not even a default) supplied one. */
    public function source(string $name): ?ValueSource
    {
        $this->assertKnown($name);
        return $this->sources[$name] ?? null;
    }

    /**
     * Resolved value of every option in this command's parse (see the class
     * docblock), keyed by long name. PHP turns
     * an all-digit name such as `5` into an int key; cast it with
     * `(string)` before passing it on as a name.
     *
     * @return array<array-key, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Positional arguments in order, including everything after `--`.
     *
     * @return list<string>
     */
    public function arguments(): array
    {
        return $this->arguments;
    }

    /**
     * The spellings argv typed, recorded only under
     * {@see ParseOptions::withKeptSpellings()} (empty otherwise): typed
     * spelling (`-n`, `--dry-run`) => the values it gave, in argv order (a
     * flag records true, or its switch word's bool; an optional value given
     * bare records null). Two spellings of one option stay distinct keys.
     * Only options in this command's parse are listed. PHP turns a digit
     * short spelling such as `-5` into an int key; cast it with `(string)`.
     *
     * @return array<array-key, list<mixed>>
     */
    public function spellings(): array
    {
        return $this->spellings;
    }

    /**
     * The argv index of each positional, in the order of {@see arguments()}:
     * entry `k` is where `arguments()[k]` stood in the `$argv` handed to
     * {@see CommandSpec::parse()} (0 is its first element; a positional
     * after `--` counts the `--` too). Empty for a result built by
     * {@see new()} without positions.
     *
     * @return list<int>
     */
    public function argumentPositions(): array
    {
        return $this->argumentPositions;
    }

    /**
     * The argv index of each subcommand on the selected path, root excluded:
     * entry `k` is where `command()[k + 1]` stood in argv. Empty when the
     * root command was selected, or for a result built by {@see new()}
     * without positions.
     *
     * @return list<int>
     */
    public function commandPositions(): array
    {
        return $this->commandPositions;
    }

    /**
     * The argv index of the selected subcommand (the verb), or null when the
     * root command was selected or the result was built without positions.
     */
    public function verbPosition(): ?int
    {
        return $this->commandPositions === [] ? null : $this->commandPositions[count($this->commandPositions) - 1];
    }

    /**
     * Every option occurrence the parse accepted, in argv order: `index` is
     * the argv index of the option's token, counted like
     * {@see argumentPositions()}; `name` is the option's long name without
     * dashes, whatever spelling argv used; `token` is the whole argv token as
     * typed (`--model=gpt`, `-m`, or `-vm` for each of its two letters). A
     * value given in the next token is not an occurrence of its own: the
     * entry points at the option before it.
     *
     * Unlike {@see spellings()} this is recorded by every parse, whatever the
     * modes, and lists every command level: an ancestor option typed before
     * the subcommand is listed even when it takes no part in the
     * subcommand's parse, so a caller can tell `-p x doctor` from
     * `doctor -p x`. An occurrence that failed (a missing or invalid value,
     * an unknown option) is not listed; its {@see UsageError::position()}
     * says where it stood. Empty for a result built by {@see new()} without
     * option positions.
     *
     * @return list<array{index: int, name: string, token: string}>
     */
    public function optionPositions(): array
    {
        return $this->optionPositions;
    }

    private function assertKnown(string $name): void
    {
        if (!array_key_exists($name, $this->values)) {
            throw new \InvalidArgumentException(sprintf('No option "--%s" is declared on this command.', $name));
        }
    }
}
