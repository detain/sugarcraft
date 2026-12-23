<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** One named set of rights from the configuration, before profiles are merged. */
final class Profile
{
    /**
     * @param list<string> $tools
     * @param list<string> $deny
     * @param list<string> $commands on top of {@see ProfileMap::DEFAULT_COMMANDS}
     * @param bool $dmOnly           the profile does not count in rooms
     */
    private function __construct(
        public readonly array $tools,
        public readonly array $deny,
        public readonly ModeCeiling $modeCeiling,
        public readonly array $commands,
        public readonly ApproveLevel $approve,
        public readonly bool $dmOnly,
    ) {
    }

    /** @throws InvalidShapeException */
    public static function fromArray(mixed $data, string $path): self
    {
        $in = StrictReader::object($data, $path, [], ['tools', 'deny', 'modeCeiling', 'commands', 'approve', 'dmOnly']);
        $lists = [];
        foreach (['tools', 'deny', 'commands'] as $key) {
            $lists[$key] = $in->has($key) ? $in->strings($key) : [];
        }
        AccessPolicy::requirePatterns($lists['tools'], $in->at('tools'));
        AccessPolicy::requirePatterns($lists['deny'], $in->at('deny'));
        AccessPolicy::requireCommands($lists['commands'], $in->at('commands'));

        return new self(
            $lists['tools'],
            $lists['deny'],
            $in->has('modeCeiling') ? $in->enum('modeCeiling', ModeCeiling::class) : ModeCeiling::Default,
            $lists['commands'],
            $in->has('approve') ? $in->enum('approve', ApproveLevel::class) : ApproveLevel::None,
            $in->has('dmOnly') && $in->bool('dmOnly'),
        );
    }
}
