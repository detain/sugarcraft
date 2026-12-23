<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * What one person's turns may do. It can only restrict: a tool it names still goes
 * through the host's rules and approval prompts.
 *
 * An empty `tools` list means no tool at all, not "no limit". `deny` always wins.
 */
final class AccessPolicy
{
    private const COMMAND = '/^(?:[a-z0-9][a-z0-9_-]*:)?[a-z0-9][a-z0-9_-]*(?:\/[a-z0-9][a-z0-9_-]*)*$/D';

    /**
     * @param list<string> $tools    tool patterns, see {@see ToolPattern}
     * @param list<string> $deny     tool patterns
     * @param list<string> $commands command names in lower case, without the leading slash
     *
     * @throws InvalidShapeException
     */
    public function __construct(
        public readonly array $tools,
        public readonly array $deny,
        public readonly ModeCeiling $modeCeiling,
        public readonly array $commands,
        public readonly ApproveLevel $approve,
    ) {
        self::requirePatterns($tools, 'tools');
        self::requirePatterns($deny, 'deny');
        self::requireCommands($commands, 'commands');
    }

    /** @return array{tools: list<string>, deny: list<string>, modeCeiling: string, commands: list<string>, approve: string} */
    public function toArray(): array
    {
        return [
            'tools' => $this->tools,
            'deny' => $this->deny,
            'modeCeiling' => $this->modeCeiling->value,
            'commands' => $this->commands,
            'approve' => $this->approve->value,
        ];
    }

    /**
     * Exactly the shape {@see toArray()} writes: every key present, no other key.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidShapeException
     */
    public static function fromArray(array $data): self
    {
        $in = StrictReader::object($data, '', ['tools', 'deny', 'modeCeiling', 'commands', 'approve']);

        return new self(
            $in->strings('tools'),
            $in->strings('deny'),
            $in->enum('modeCeiling', ModeCeiling::class),
            $in->strings('commands'),
            $in->enum('approve', ApproveLevel::class),
        );
    }

    /** Whether both allow the same things; the order of a list does not matter. */
    public function equals(self $other): bool
    {
        return self::canonical($this) === self::canonical($other);
    }

    /**
     * @param array<array-key, mixed> $patterns
     *
     * @throws InvalidShapeException
     */
    public static function requirePatterns(array $patterns, string $path): void
    {
        self::requireEach($patterns, $path, ToolPattern::problem(...));
    }

    /**
     * @param array<array-key, mixed> $commands
     *
     * @throws InvalidShapeException
     */
    public static function requireCommands(array $commands, string $path): void
    {
        self::requireEach($commands, $path, static fn (string $name): ?string => \preg_match(self::COMMAND, $name) === 1
            ? null
            : 'must be a command name in lower case, without the leading slash');
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param \Closure(string): ?string $problem
     */
    private static function requireEach(array $entries, string $path, \Closure $problem): void
    {
        if (!\array_is_list($entries)) {
            throw new InvalidShapeException($path, 'must be a list');
        }
        foreach ($entries as $i => $entry) {
            $why = \is_string($entry) ? $problem($entry) : 'must be a non-empty string';
            if ($why !== null) {
                throw new InvalidShapeException("{$path}[{$i}]", $why);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function canonical(self $policy): array
    {
        $data = $policy->toArray();
        foreach (['tools', 'deny', 'commands'] as $key) {
            $data[$key] = \array_values(\array_unique($data[$key]));
            \sort($data[$key], \SORT_STRING);
        }

        return $data;
    }
}
