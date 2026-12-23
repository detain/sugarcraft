<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * The `authorization` section of a channel's settings.
 *
 * Reading it is strict: an unknown key, a wrong type, a bad pattern or a profile
 * that does not exist throws with the key's path, and a channel that gets such an
 * error must not start. A section that is switched off is checked the same way, so
 * that `"enabeld": true` cannot pass for "off", but it need not be complete.
 */
final class AuthorizationConfig
{
    public const DEFAULT_CACHE_SECONDS = 300;
    private const MAX_CACHE_SECONDS = 86_400;

    /**
     * @param null|AuthorizerSettings $authorizer null only while disabled
     * @param list<string> $emailDomains in lower case; empty for any domain
     * @param bool $replyWhenRefused     `onRefused` is `reply` and not `silent`
     */
    private function __construct(
        public readonly bool $enabled,
        public readonly ?AuthorizerSettings $authorizer,
        public readonly bool $allowGuests,
        public readonly array $emailDomains,
        public readonly int $cacheSeconds,
        public readonly bool $replyWhenRefused,
        public readonly ModeCeiling $roomCeiling,
        public readonly ProfileMap $profiles,
    ) {
    }

    /**
     * @param mixed $section the decoded section, or null when there is none
     *
     * @throws InvalidShapeException
     */
    public static function fromArray(#[\SensitiveParameter] mixed $section, string $path = 'authorization'): self
    {
        $in = StrictReader::object($section ?? ['enabled' => false], $path, ['enabled'], [
            'authorizer', 'identity', 'cacheSeconds', 'onRefused', 'rooms', 'profiles', 'defaultProfile', 'assign',
        ]);
        $enabled = $in->bool('enabled');
        foreach ($enabled ? ['authorizer', 'profiles'] : [] as $key) {
            if (!$in->has($key)) {
                throw new InvalidShapeException($in->at($key), 'is missing');
            }
        }

        $allowGuests = false;
        $domains = [];
        if ($in->has('identity')) {
            $identity = StrictReader::object($in->raw('identity'), $in->at('identity'), [], ['allowGuests', 'emailDomains']);
            $allowGuests = $identity->has('allowGuests') && $identity->bool('allowGuests');
            foreach ($identity->has('emailDomains') ? $identity->strings('emailDomains') : [] as $i => $domain) {
                if (!EmailAddress::isDomain($domain)) {
                    throw new InvalidShapeException($identity->at('emailDomains') . "[{$i}]", 'must be a domain such as example.com');
                }
                $domains[] = \strtolower($domain);
            }
        }

        $onRefused = $in->has('onRefused') ? $in->string('onRefused') : 'reply';
        if (!\in_array($onRefused, ['reply', 'silent'], true)) {
            throw new InvalidShapeException($in->at('onRefused'), 'must be one of: reply, silent');
        }

        $roomCeiling = ModeCeiling::Default;
        if ($in->has('rooms')) {
            $rooms = StrictReader::object($in->raw('rooms'), $in->at('rooms'), [], ['modeCeiling']);
            $roomCeiling = $rooms->has('modeCeiling') ? $rooms->enum('modeCeiling', ModeCeiling::class) : $roomCeiling;
        }

        return new self(
            $enabled,
            $in->has('authorizer') ? AuthorizerSettings::fromArray($in->raw('authorizer'), $in->at('authorizer')) : null,
            $allowGuests,
            $domains,
            $in->has('cacheSeconds') ? $in->int('cacheSeconds', 1, self::MAX_CACHE_SECONDS) : self::DEFAULT_CACHE_SECONDS,
            $onRefused === 'reply',
            $roomCeiling,
            self::profileMap($in, $roomCeiling, $enabled),
        );
    }

    /** Why this person is refused before the directory is asked, or null. */
    public function identityRefusal(PersonIdentity $person): ?AccessReason
    {
        return match (true) {
            $person->guest && !$this->allowGuests => AccessReason::Guest,
            $person->email === null => AccessReason::NoEmail,
            $this->emailDomains !== []
                && !\in_array(EmailAddress::domain($person->email), $this->emailDomains, true) => AccessReason::EmailDomain,
            default => null,
        };
    }

    private static function profileMap(StrictReader $in, ModeCeiling $roomCeiling, bool $enabled): ProfileMap
    {
        $profiles = [];
        foreach ($in->has('profiles') ? $in->map('profiles') : [] as $name => $raw) {
            $at = StrictReader::join($in->at('profiles'), (string) $name);
            if (\preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', (string) $name) !== 1) {
                throw new InvalidShapeException($at, 'must be named with letters, digits, - and _');
            }
            $profiles[$name] = Profile::fromArray($raw, $at);
        }

        $assign = [];
        foreach ($in->has('assign') ? $in->list('assign') : [] as $i => $raw) {
            $rule = StrictReader::object($raw, $in->at('assign') . "[{$i}]", ['grant', 'profile']);
            $assign[] = ['grant' => $rule->identifier('grant'), 'profile' => self::known($rule, 'profile', $profiles)];
        }
        $default = $in->has('defaultProfile') ? self::known($in, 'defaultProfile', $profiles) : null;
        if ($enabled && $assign === [] && $default === null) {
            throw new InvalidShapeException($in->at('assign'), 'must assign a profile, or nobody can be allowed');
        }

        return new ProfileMap($profiles, $assign, $default, $roomCeiling);
    }

    /** @param array<array-key, Profile> $profiles */
    private static function known(StrictReader $in, string $key, array $profiles): string
    {
        $name = $in->string($key);
        if (!isset($profiles[$name])) {
            throw new InvalidShapeException($in->at($key), 'names a profile that does not exist');
        }

        return $name;
    }
}
