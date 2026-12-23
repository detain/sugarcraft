<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use SugarCraft\Code\Permissions\PermissionRule;

/**
 * Which tool names a launch leaves in its tool set: `allowedTools` and
 * `disabledTools` of a config, and the restricted mode. By name, so it also
 * answers for a tool the launch never built.
 */
final class LaunchToolFilter
{
    /**
     * @param list<mixed> $allow every name passes when it is empty
     * @param list<mixed> $deny
     */
    private function __construct(
        private readonly array $allow,
        private readonly array $deny,
        private readonly bool $restricted,
    ) {
    }

    /**
     * What $config says alone, without the restricted mode.
     *
     * @param array<string, mixed> $config
     */
    public static function of(array $config): self
    {
        return new self(self::patterns($config, 'allowedTools'), self::patterns($config, 'disabledTools'), false);
    }

    /** What holds for this process now. */
    public static function current(): self
    {
        $filter = self::of(Bootstrap::readUserConfig());

        return new self($filter->allow, $filter->deny, Bootstrap::restricted());
    }

    public function offers(string $name): bool
    {
        return ($this->allow === [] || self::matches($this->allow, $name))
            && !self::matches($this->deny, $name)
            && !($this->restricted && RestrictedTools::runsCode($name));
    }

    /**
     * An entry that is no string matches nothing, yet a list of such entries
     * is still a list, so they are kept for {@see offers()} to count.
     *
     * @param array<string, mixed> $config
     * @return list<mixed>
     */
    private static function patterns(array $config, string $key): array
    {
        return \is_array($config[$key] ?? null) ? array_values($config[$key]) : [];
    }

    /** @param list<mixed> $patterns */
    private static function matches(array $patterns, string $name): bool
    {
        foreach ($patterns as $pattern) {
            if (\is_string($pattern) && PermissionRule::matchesToolName($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
